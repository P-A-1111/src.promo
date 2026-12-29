package main

// Product video HLS via MediaFlow Proxy Light (127.0.0.1:8888, transcode
// feature build). Public URL is https://v.palv.org/{offerId}/playlist.m3u8
// (legacy /video/{offerId}/... on palv.org still works); the
// original store CDN URL and the MediaFlow password never leave the
// server. Only catalog offer ids resolve, so this is not an open proxy.
// Playback is click-to-play in the frontend (preload="none" facade), so
// no segment is fetched until the visitor presses play. Segments are
// immutable per offer and cached hard at Cloudflare; a semaphore caps
// concurrent transcodes so a burst cannot saturate the 2 vCPU VPS.
//
// Hardening: the catalog video URL must be a public https URL (private/
// loopback/metadata targets are rejected before MediaFlow sees them),
// playlist rewriting fails closed (a line that cannot be parsed and
// stripped is dropped, never passed through with credentials), segment
// query params are allowlisted, CORS/hotlink checks restrict playback
// to palv origins while still allowing referrer-less fetches
// (Googlebot video sitemap, native players), and transcode slots are
// bounded per client with write deadlines so a slow client cannot hold
// a slot hostage. Note: Cloudflare edge cache can still serve an
// already-cached segment to a hotlinker; fully closing that needs a
// Cloudflare rule or signed URLs, which Go alone cannot enforce.

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

var (
	videoOrigCache    = map[string]videoOrigEntry{}
	videoOrigInflight = map[string]chan struct{}{}
	videoOrigMu       sync.Mutex

	videoTranscodeSem = make(chan struct{}, 2)
	videoQueueMu      sync.Mutex
	videoQueueWaiters int
	videoPerIP        = map[string]int{}

	videoPasswordOnce sync.Once
	videoPassword     string
)

const (
	videoOrigCacheMax = 1024
	videoQueueMax     = 12
	videoPerIPMax     = 3
)

type videoOrigEntry struct {
	orig string
	at   time.Time
}

func mediaflowPassword() string {
	videoPasswordOnce.Do(func() {
		if p := os.Getenv("MEDIAFLOW_PASSWORD"); p != "" {
			videoPassword = p
			return
		}
		path := os.Getenv("MEDIAFLOW_PASSWORD_FILE")
		if path == "" {
			path = "/app/mediaflow.env"
		}
		b, err := os.ReadFile(path)
		if err != nil {
			return
		}
		for _, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "APP__AUTH__API_PASSWORD=") {
				videoPassword = strings.Trim(strings.TrimPrefix(line, "APP__AUTH__API_PASSWORD="), `"'`)
			}
		}
	})
	return videoPassword
}

func mediaflowBase() string {
	if b := os.Getenv("MEDIAFLOW_URL"); b != "" {
		u, err := url.Parse(strings.TrimSuffix(b, "/"))
		if err == nil && u.Host != "" && u.User == nil && (u.Scheme == "http" || u.Scheme == "https") {
			return strings.TrimSuffix(b, "/")
		}
	}
	return "http://127.0.0.1:8888"
}

// Reserved/non-routable ranges netip does not classify as private.
var nonPublicPrefixes = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"),
	netip.MustParsePrefix("100.64.0.0/10"),
	netip.MustParsePrefix("192.0.0.0/24"),
	netip.MustParsePrefix("192.0.2.0/24"),
	netip.MustParsePrefix("198.51.100.0/24"),
	netip.MustParsePrefix("203.0.113.0/24"),
	netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("240.0.0.0/4"),
	netip.MustParsePrefix("255.255.255.255/32"),
}

func isPublicIP(ip netip.Addr) bool {
	ip = ip.Unmap()
	if !ip.IsValid() || ip.IsLoopback() || ip.IsPrivate() || ip.IsLinkLocalUnicast() ||
		ip.IsLinkLocalMulticast() || ip.IsMulticast() || ip.IsUnspecified() || !ip.IsGlobalUnicast() {
		return false
	}
	for _, p := range nonPublicPrefixes {
		if p.Contains(ip) {
			return false
		}
	}
	return true
}

// validPublicVideoURL rejects catalog URLs that would make MediaFlow
// fetch internal addresses (SSRF via a poisoned feed row): https only,
// no userinfo, standard port, public host whose DNS answers are all
// public. MediaFlow re-resolves and may follow redirects on its own,
// so this is defense-in-depth, not a complete SSRF proof.
func validPublicVideoURL(raw string) bool {
	if raw == "" || len(raw) > 4096 {
		return false
	}
	u, err := url.Parse(raw)
	if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil {
		return false
	}
	if port := u.Port(); port != "" && port != "443" {
		return false
	}
	host := strings.ToLower(u.Hostname())
	if host == "localhost" || strings.HasSuffix(host, ".localhost") ||
		strings.HasSuffix(host, ".local") || strings.HasSuffix(host, ".internal") ||
		strings.HasSuffix(host, ".home") || strings.HasSuffix(host, ".lan") ||
		!strings.Contains(host, ".") {
		return false
	}
	if ip, err := netip.ParseAddr(host); err == nil {
		return isPublicIP(ip)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	addrs, err := net.DefaultResolver.LookupIPAddr(ctx, host)
	if err != nil || len(addrs) == 0 {
		return false
	}
	for _, a := range addrs {
		ip, ok := netip.AddrFromSlice(a.IP)
		if !ok || !isPublicIP(ip) {
			return false
		}
	}
	return true
}

// offerOriginalVideo resolves a catalog offer id to its store-feed video
// URL through the PHP API (cached, bounded, singleflight). Empty when
// the offer has no usable video.
func offerOriginalVideo(srcBase, id string) string {
	if !validOfferID(id) {
		return ""
	}
	for {
		videoOrigMu.Lock()
		e, ok := videoOrigCache[id]
		ttl := time.Hour
		if e.orig == "" {
			ttl = 5 * time.Minute // negative cache, shorter
		}
		if ok && time.Since(e.at) < ttl {
			videoOrigMu.Unlock()
			return e.orig
		}
		if ch, flying := videoOrigInflight[id]; flying {
			videoOrigMu.Unlock()
			<-ch
			continue
		}
		ch := make(chan struct{})
		videoOrigInflight[id] = ch
		videoOrigMu.Unlock()

		orig := fetchOfferVideo(srcBase, id)

		videoOrigMu.Lock()
		if len(videoOrigCache) >= videoOrigCacheMax {
			oldestKey := ""
			var oldestAt time.Time
			for k, v := range videoOrigCache {
				if oldestKey == "" || v.at.Before(oldestAt) {
					oldestKey, oldestAt = k, v.at
				}
			}
			delete(videoOrigCache, oldestKey)
		}
		videoOrigCache[id] = videoOrigEntry{orig, time.Now()}
		delete(videoOrigInflight, id)
		close(ch)
		videoOrigMu.Unlock()
		return orig
	}
}

func fetchOfferVideo(srcBase, id string) string {
	req, err := http.NewRequest("GET", srcBase+"/api/offer/"+url.PathEscape(id), nil)
	if err != nil {
		return ""
	}
	req.Host = "palv.org"
	resp, err := internalHTTPClient(10 * time.Second).Do(req)
	if err != nil {
		return ""
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return ""
	}
	var payload struct {
		Offer struct {
			Video *string `json:"video"`
		} `json:"offer"`
		Video *string `json:"video"`
	}
	if json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&payload) != nil {
		return ""
	}
	orig := ""
	if payload.Offer.Video != nil {
		orig = *payload.Offer.Video
	} else if payload.Video != nil {
		orig = *payload.Video
	}
	if !validPublicVideoURL(orig) {
		return ""
	}
	return orig
}

// Segment/playlist query params that may round-trip through the public
// URL. Everything else (d, api_password, h_* headers, tokens, unknown
// MediaFlow knobs) is dropped in both directions.
var videoParamAllow = map[string]bool{
	"index": true, "segment_index": true, "seg_index": true, "chunk": true,
	"part": true, "start": true, "end": true, "duration": true,
	"start_ms": true, "end_ms": true, "duration_ms": true,
	"start_time": true, "end_time": true, "offset": true, "time": true,
	"t": true, "position": true, "quality": true, "bitrate": true,
	"max_bitrate": true, "width": true, "height": true, "resolution": true,
	"fps": true, "codec": true, "vcodec": true, "acodec": true,
	"audio_codec": true, "video_codec": true, "profile": true,
	"level": true, "preset": true, "crf": true, "format": true,
	"container": true, "audio": true, "video": true, "track": true,
	"stream": true, "variant": true, "rendition": true, "language": true,
	"lang": true, "keyframe": true, "scale": true, "resize": true,
}

var videoParamValueRe = regexp.MustCompile(`^[A-Za-z0-9._:+\-]{1,64}$`)

// filterVideoParams returns only allowlisted, sane-valued params.
func filterVideoParams(q url.Values) url.Values {
	out := url.Values{}
	for k, vs := range q {
		lk := strings.ToLower(k)
		if !videoParamAllow[lk] || len(vs) == 0 {
			continue
		}
		v := vs[0]
		if !videoParamValueRe.MatchString(v) {
			continue
		}
		// Numeric caps so a tampered segment URL cannot ask MediaFlow
		// for an 8K / unbounded transcode.
		if f, err := strconv.ParseFloat(v, 64); err == nil {
			switch lk {
			case "width":
				if f > 1920 {
					continue
				}
			case "height":
				if f > 1080 {
					continue
				}
			case "bitrate", "max_bitrate":
				if f > 20000000 {
					continue
				}
			case "fps":
				if f > 60 {
					continue
				}
			case "duration":
				if f > 3600 {
					continue
				}
			case "duration_ms":
				if f < 0 || f > 3600000 {
					continue
				}
			case "start_ms", "end_ms":
				if f < 0 || f > 86400000 {
					continue
				}
			case "start", "end", "start_time", "end_time", "offset", "time", "t", "position":
				if f < 0 || f > 86400 {
					continue
				}
			}
		}
		out.Set(lk, v)
	}
	return out
}

var (
	videoURIAttr  = regexp.MustCompile(`URI="([^"]+)"`)
	videoFileRe   = regexp.MustCompile(`^(init|segment)([._-][A-Za-z0-9]+)?\.(mp4|m4s|ts)$`)
	videoRangeRe  = regexp.MustCompile(`^bytes=(\d{0,12})-(\d{0,12})$`)
	sensitiveLine = regexp.MustCompile(`(?i)(api_password|password=|passwd|secret|token=|authorization)`)
)

// rewritePlaylistLine maps a MediaFlow segment/init URL to the public
// /video/{id}/... path. It fails closed: anything unparseable or
// outside the file allowlist returns ok=false and the line is dropped,
// so credentials can never leak through a parse failure.
func rewritePlaylistLine(line, id, prefix string) (string, bool) {
	rewrite := func(raw string) (string, bool) {
		u, err := url.Parse(strings.TrimSpace(raw))
		if err != nil || u.Path == "" {
			return "", false
		}
		base := u.Path
		if i := strings.LastIndex(base, "/"); i >= 0 {
			base = base[i+1:]
		}
		m := videoFileRe.FindStringSubmatch(strings.ToLower(base))
		if m == nil {
			// Bare "segment"/"init" without extension.
			if base != "segment" && base != "init" {
				return "", false
			}
			ext := "mp4"
			if base == "segment" {
				// MediaFlow bare segment is MPEG-TS, not fMP4: naming it
				// .mp4/video/mp4 breaks MSE players (Pietro 2026-12-25).
				ext = "ts"
			}
			m = []string{base, base, "", ext}
		}
		// .mp4 extension so Cloudflare default caching stores segments
		// (free plan cache rules are full); content is still fMP4.
		name := m[1] + ".mp4"
		if m[3] == "ts" {
			name = m[1] + ".ts"
		}
		out := prefix + "/" + id + "/" + name
		if enc := filterVideoParams(u.Query()).Encode(); enc != "" {
			out += "?" + enc
		}
		return out, true
	}
	if strings.HasPrefix(line, "#") {
		ok := true
		out := videoURIAttr.ReplaceAllStringFunc(line, func(m string) string {
			sub := videoURIAttr.FindStringSubmatch(m)
			rw, good := rewrite(sub[1])
			if !good {
				ok = false
				return m
			}
			return `URI="` + rw + `"`
		})
		if !ok || sensitiveLine.MatchString(out) {
			return "", false
		}
		return out, true
	}
	return rewrite(line)
}

var videoAllowedOrigins = map[string]bool{
	"https://src.promo":      true,
	"https://www.src.promo":  true,
	"https://tools.palv.org": true,
}

var videoAllowedRefererHosts = map[string]bool{
	"src.promo": true, "www.src.promo": true, "tools.palv.org": true, "v.palv.org": true,
}

// videoAccessCheck enforces CORS/hotlink policy. Requests with no
// Origin and no Referer stay allowed (Googlebot fetching the video
// sitemap URL, native players, direct navigation); a present-but-
// foreign Origin or Referer is rejected. A hotlinker can suppress the
// referrer to bypass this — closing that needs signed URLs/Cloudflare
// rules, noted in the file header.
func videoAccessCheck(w http.ResponseWriter, r *http.Request) bool {
	h := w.Header()
	h.Set("Vary", "Origin, Referer")
	h.Set("Content-Security-Policy", "default-src 'none'; sandbox")
	origin := strings.TrimSpace(r.Header.Get("Origin"))
	if origin != "" {
		if !videoAllowedOrigins[origin] {
			http.Error(w, "forbidden", http.StatusForbidden)
			return false
		}
		h.Set("Access-Control-Allow-Origin", origin)
		h.Set("Access-Control-Expose-Headers", "Content-Length, Content-Range, Accept-Ranges")
	}
	if ref := strings.TrimSpace(r.Header.Get("Referer")); ref != "" {
		u, err := url.Parse(ref)
		host := ""
		if err == nil {
			host = strings.ToLower(u.Hostname())
		}
		ua := strings.ToLower(r.UserAgent())
		isBot := strings.Contains(ua, "bot") || strings.Contains(ua, "crawler") || strings.Contains(ua, "spider")
		isSearch := strings.Contains(host, "google.") || strings.Contains(host, "bing.") || strings.Contains(host, "duckduckgo.")
		if !videoAllowedRefererHosts[host] && !isBot && !isSearch {
			http.Error(w, "forbidden", http.StatusForbidden)
			return false
		}
	}
	return true
}

func videoETag(id, file string, params url.Values) string {
	keys := make([]string, 0, len(params))
	for k := range params {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	var b strings.Builder
	b.WriteString(id + "/" + file)
	for _, k := range keys {
		b.WriteString("&" + k + "=" + params.Get(k))
	}
	sum := sha256.Sum256([]byte(b.String()))
	return `"` + hex.EncodeToString(sum[:16]) + `"`
}

func videoHandler(srcBase string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		id := r.PathValue("id")
		file := r.PathValue("file")
		// Root /{id}/{file} exists only on the video host; palv.org
		// keeps the legacy /video/{id}/{file} path.
		prefix := "/video"
		if !strings.HasPrefix(r.URL.Path, "/video/") {
			if !strings.EqualFold(r.Host, "v.palv.org") {
				http.NotFound(w, r)
				return
			}
			prefix = ""
		}
		if !validOfferID(id) {
			http.NotFound(w, r)
			return
		}
		if file != "playlist.m3u8" && file != "init.mp4" && file != "segment.m4s" && file != "segment.mp4" && file != "segment.ts" {
			http.NotFound(w, r)
			return
		}
		if !videoAccessCheck(w, r) {
			return
		}
		if r.Method == http.MethodOptions {
			h := w.Header()
			h.Set("Access-Control-Allow-Methods", "GET, HEAD, OPTIONS")
			h.Set("Access-Control-Allow-Headers", "Range")
			h.Set("Access-Control-Max-Age", "86400")
			h.Set("Cache-Control", "no-store")
			w.WriteHeader(http.StatusNoContent)
			return
		}
		if len(r.URL.RawQuery) > 2048 {
			http.Error(w, "uri too long", http.StatusRequestURITooLong)
			return
		}
		params := filterVideoParams(r.URL.Query())
		etag := videoETag(id, file, params)
		orig := offerOriginalVideo(srcBase, id)
		if orig == "" {
			w.Header().Set("Cache-Control", "no-store")
			http.NotFound(w, r)
			return
		}
		// Conditional hit: no transcode slot spent.
		if etagMatches(r, etag) {
			w.Header().Set("ETag", etag)
			if file == "playlist.m3u8" {
				w.Header().Set("Cache-Control", "public, max-age=300, s-maxage=3600, stale-while-revalidate=86400")
			} else {
				w.Header().Set("Cache-Control", "public, max-age=86400, s-maxage=604800, immutable")
			}
			w.WriteHeader(http.StatusNotModified)
			return
		}
		// Per-client cap first, then a bounded global queue, then the
		// transcode semaphore: one client cannot fill the queue or
		// hold both slots.
		ip := clientIP(r)
		videoQueueMu.Lock()
		if videoPerIP[ip] >= videoPerIPMax {
			videoQueueMu.Unlock()
			w.Header().Set("Retry-After", "5")
			http.Error(w, "too many requests", http.StatusTooManyRequests)
			return
		}
		videoPerIP[ip]++
		videoQueueMu.Unlock()
		defer func() {
			videoQueueMu.Lock()
			videoPerIP[ip]--
			if videoPerIP[ip] <= 0 {
				delete(videoPerIP, ip)
			}
			videoQueueMu.Unlock()
		}()
		videoQueueMu.Lock()
		if videoQueueWaiters >= videoQueueMax {
			videoQueueMu.Unlock()
			w.Header().Set("Retry-After", "5")
			http.Error(w, "busy", http.StatusServiceUnavailable)
			return
		}
		videoQueueWaiters++
		videoQueueMu.Unlock()
		select {
		case videoTranscodeSem <- struct{}{}:
			videoQueueMu.Lock()
			videoQueueWaiters--
			videoQueueMu.Unlock()
			defer func() { <-videoTranscodeSem }()
		case <-time.After(15 * time.Second):
			videoQueueMu.Lock()
			videoQueueWaiters--
			videoQueueMu.Unlock()
			w.Header().Set("Retry-After", "5")
			http.Error(w, "busy", http.StatusServiceUnavailable)
			return
		case <-r.Context().Done():
			videoQueueMu.Lock()
			videoQueueWaiters--
			videoQueueMu.Unlock()
			return
		}
		q := url.Values{}
		q.Set("d", orig)
		pw := mediaflowPassword()
		if pw != "" {
			q.Set("api_password", pw)
		}
		for k, vs := range params {
			for _, v := range vs {
				q.Add(k, v)
			}
		}
		upFile := file
		switch file {
		case "playlist.m3u8":
			upFile = "hls/playlist"
		case "segment.mp4", "segment.m4s", "segment.ts":
			upFile = "hls/segment"
		}
		upstream := mediaflowBase() + "/proxy/transcode/" + upFile + "?" + q.Encode()
		req, err := http.NewRequestWithContext(r.Context(), "GET", upstream, nil)
		if err != nil {
			http.Error(w, "bad gateway", http.StatusBadGateway)
			return
		}
		if rng := r.Header.Get("Range"); rng != "" && file != "playlist.m3u8" {
			if m := videoRangeRe.FindStringSubmatch(strings.TrimSpace(rng)); m != nil && (m[1] != "" || m[2] != "") {
				start, _ := strconv.ParseInt(m[1], 10, 64)
				end, endErr := strconv.ParseInt(m[2], 10, 64)
				if m[1] == "" || m[2] == "" || (endErr == nil && end >= start && end-start <= 32<<20) {
					req.Header.Set("Range", strings.TrimSpace(rng))
				}
			}
		}
		resp, err := internalHTTPClient(120 * time.Second).Do(req)
		if err != nil {
			http.Error(w, "bad gateway", http.StatusBadGateway)
			return
		}
		defer resp.Body.Close()
		if resp.StatusCode != 200 && resp.StatusCode != 206 {
			w.Header().Set("Cache-Control", "no-store")
			http.Error(w, "bad gateway", http.StatusBadGateway)
			return
		}
		if file == "playlist.m3u8" {
			if ct := resp.Header.Get("Content-Type"); strings.Contains(ct, "text/html") {
				http.Error(w, "bad gateway", http.StatusBadGateway)
				return
			}
			body, err := io.ReadAll(io.LimitReader(resp.Body, (1<<20)+1))
			if err != nil || len(body) > 1<<20 {
				http.Error(w, "bad gateway", http.StatusBadGateway)
				return
			}
			lines := strings.Split(string(body), "\n")
			if len(lines) > 10000 {
				http.Error(w, "bad gateway", http.StatusBadGateway)
				return
			}
			outLines := make([]string, 0, len(lines))
			seenSegment := false
			for _, line := range lines {
				trimmed := strings.TrimSpace(line)
				if trimmed == "" {
					continue
				}
				if len(trimmed) > 8192 {
					continue
				}
				rw, ok := rewritePlaylistLine(trimmed, id, prefix)
				if !ok {
					continue // fail closed: drop, never pass through
				}
				if !strings.HasPrefix(rw, "#") && strings.Contains(rw, "/segment.") {
					if seenSegment {
						// Each MediaFlow segment restarts timestamps.
						outLines = append(outLines, "#EXT-X-DISCONTINUITY")
					}
					seenSegment = true
				}
				outLines = append(outLines, rw)
			}
			out := strings.Join(outLines, "\n") + "\n"
			// Defense in depth: scrub the password and the original
			// URL (raw and escaped) from whatever survived rewriting.
			for _, secret := range []string{pw, orig} {
				if secret != "" {
					out = strings.ReplaceAll(out, secret, "")
					out = strings.ReplaceAll(out, url.QueryEscape(secret), "")
				}
			}
			if !strings.Contains(out, "#EXTM3U") {
				http.Error(w, "bad gateway", http.StatusBadGateway)
				return
			}
			w.Header().Set("Content-Type", "application/vnd.apple.mpegurl")
			w.Header().Set("Cache-Control", "public, max-age=300, s-maxage=3600, stale-while-revalidate=86400")
			w.Header().Set("ETag", etag)
			w.Header().Set("Content-Length", strconv.Itoa(len(out)))
			if r.Method != http.MethodHead {
				_, _ = io.WriteString(w, out)
			}
			return
		}
		// Force the media type by extension; an upstream text/html
		// error page must never be served as a document on v.palv.org.
		ct := "video/mp4"
		if file == "segment.ts" {
			ct = "video/MP2T"
		}
		if resp.ContentLength > 64<<20 {
			http.Error(w, "bad gateway", http.StatusBadGateway)
			return
		}
		w.Header().Set("Content-Type", ct)
		w.Header().Set("Content-Disposition", "inline")
		w.Header().Set("Cache-Control", "public, max-age=86400, s-maxage=604800, immutable")
		w.Header().Set("Accept-Ranges", "bytes")
		w.Header().Set("ETag", etag)
		for _, h := range []string{"Content-Range", "Content-Length"} {
			if v := resp.Header.Get(h); v != "" {
				w.Header().Set(h, v)
			}
		}
		w.WriteHeader(resp.StatusCode)
		if r.Method == http.MethodHead {
			return
		}
		// Bounded copy with a per-chunk write deadline: a slow client
		// frees the transcode slot instead of holding it for the full
		// upstream timeout.
		rc := http.NewResponseController(w)
		deadline := time.Now().Add(120 * time.Second)
		buf := make([]byte, 32<<10)
		var copied int64
		for {
			n, rerr := resp.Body.Read(buf)
			if n > 0 {
				copied += int64(n)
				if copied > 64<<20 {
					return
				}
				_ = rc.SetWriteDeadline(time.Now().Add(20 * time.Second))
				if _, werr := w.Write(buf[:n]); werr != nil {
					return
				}
				if time.Now().After(deadline) {
					return
				}
			}
			if rerr != nil {
				return
			}
		}
	}
}
