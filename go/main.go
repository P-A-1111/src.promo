// Brand rule: palv.svg and p.svg load from static.palv.org/brand;
// AdChoices/Privacy Choices icons load as WebP via p.palv.org.
// never from palv.org or any other site domain.
package main

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"
)

//go:embed dist/index.html
var index []byte

//go:embed dist/assets/*
var assetsFS embed.FS

//go:embed dist/*.html
var pages embed.FS

// HeroUI deals frontend (React + @heroui/react), built from
// ../react/src/deals. PHP keeps API, imports, redirects, sitemaps.
//
//go:embed dist-deals/deals.html
var dealsIndex []byte

//go:embed dist-deals/deals-assets/*
var dealsAssetsFS embed.FS

//go:embed brand/*
var brandFS embed.FS

type asset struct {
	contentType string
	cache       string
	body        []byte
	gz          []byte
	etag        string
}

func newAsset(contentType, cache string, body []byte) asset {
	// Minify HTML: drop whitespace-only gaps between tags (no <pre> content
	// relies on it) — CSS/JS in these pages is already single-line.
	if strings.HasPrefix(contentType, "text/html") {
		// Rocket Loader must never defer/reorder the app bundle: that
		// left pages blank or unstyled on reload. Opt our scripts out.
		text := string(body)
		text = strings.ReplaceAll(text, `<script type="module"`, `<script data-cfasync="false" type="module"`)
		text = strings.ReplaceAll(text, `<script src="/assets/`, `<script data-cfasync="false" src="/assets/`)
		text = strings.ReplaceAll(text, `<script src="/deals-assets/`, `<script data-cfasync="false" src="/deals-assets/`)
		text = headCSSFirst(text)
		body = []byte(strings.ReplaceAll(text, "__YEAR__", strconv.Itoa(time.Now().Year())))
		body = minifyHTML(body)
	}
	var gz []byte
	if len(body) >= 512 {
		var buf bytes.Buffer
		zw, _ := gzip.NewWriterLevel(&buf, gzip.DefaultCompression)
		_, _ = zw.Write(body)
		_ = zw.Close()
		if buf.Len() < len(body) {
			gz = buf.Bytes()
		}
	}
	sum := sha256.Sum256(body)
	return asset{contentType, cache, body, gz, `"` + hex.EncodeToString(sum[:16]) + `"`}
}

// headCSSFirst kills FOUC ordering: Vite emits the module script before
// the stylesheet link. Move the (render-blocking) CSS ahead of the
// script and preload the latin fonts from static so first paint is
// already styled, with font-display:swap in the bundle CSS.
//
// Deals pages are the exception: their main CSS is deliberately async
// (preload + onload swap, critical CSS inline, #root revealed only
// after CSS+React). The only plain stylesheet link left there is the
// <noscript> fallback; re-adding it as render-blocking (the old
// behaviour) silently undid the async CSS and shipped the same
// stylesheet twice. For those pages only the font preloads go in.
func headCSSFirst(text string) string {
	preload := `<link rel="preload" as="font" type="font/woff2" crossorigin href="https://static.palv.org/fonts/inter-latin-var.woff2">`
	if strings.Contains(text, preload) {
		preload = ""
	}
	if strings.Contains(text, "data-async-css") {
		if k := strings.Index(text, `<script data-cfasync="false" type="module"`); k >= 0 {
			return text[:k] + preload + text[k:]
		}
		if k := strings.Index(text, "</head>"); k >= 0 {
			return text[:k] + preload + text[k:]
		}
		return text
	}
	const linkOpen = `<link rel="stylesheet" crossorigin href="`
	i := strings.Index(text, linkOpen)
	if i < 0 {
		return text
	}
	j := strings.Index(text[i:], `">`)
	if j < 0 {
		return text
	}
	end := i + j + 2
	href := text[i+len(linkOpen) : i+j]
	link := `<link rel="stylesheet" crossorigin fetchpriority="high" href="` + href + `">`
	text = text[:i] + text[end:]
	if k := strings.Index(text, `<script data-cfasync="false" type="module"`); k >= 0 {
		return text[:k] + preload + link + text[k:]
	}
	if k := strings.Index(text, "</head>"); k >= 0 {
		return text[:k] + preload + link + text[k:]
	}
	return text
}

func minifyHTML(b []byte) []byte {
	var out bytes.Buffer
	out.Grow(len(b))
	for i := 0; i < len(b); i++ {
		if b[i] == '>' {
			out.WriteByte('>')
			j := i + 1
			for j < len(b) && (b[j] == '\n' || b[j] == '\r' || b[j] == '\t') {
				j++
			}
			if j < len(b) && b[j] == '<' && j > i+1 {
				i = j - 1
			}
			continue
		}
		out.WriteByte(b[i])
	}
	return out.Bytes()
}

func acceptsGzip(r *http.Request) bool {
	for _, part := range strings.Split(r.Header.Get("Accept-Encoding"), ",") {
		part = strings.TrimSpace(part)
		name, params, _ := strings.Cut(part, ";")
		if !strings.EqualFold(strings.TrimSpace(name), "gzip") && strings.TrimSpace(name) != "*" {
			continue
		}
		if strings.Contains(strings.ReplaceAll(params, " ", ""), "q=0") {
			continue
		}
		return true
	}
	return false
}

func etagMatches(r *http.Request, etag string) bool {
	for _, part := range strings.Split(r.Header.Get("If-None-Match"), ",") {
		part = strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(part), "W/"))
		if part == "*" || part == etag {
			return true
		}
	}
	return false
}

func (a asset) handler() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("Content-Type", a.contentType)
		h.Set("Cache-Control", a.cache)
		h.Set("Vary", "Accept-Encoding")
		h.Set("X-Content-Type-Options", "nosniff")
		if strings.HasPrefix(a.contentType, "image/svg+xml") {
			// A directly-navigated SVG must not script in palv origin.
			h.Set("Content-Security-Policy", "default-src 'none'; sandbox")
		}
		body := a.body
		etag := a.etag
		if a.gz != nil && acceptsGzip(r) {
			h.Set("Content-Encoding", "gzip")
			body = a.gz
			etag = strings.TrimSuffix(a.etag, `"`) + `-gz"`
		}
		h.Set("ETag", etag)
		if etagMatches(r, etag) {
			w.WriteHeader(http.StatusNotModified)
			return
		}
		h.Set("Content-Length", strconv.Itoa(len(body)))
		if r.Method == http.MethodHead {
			return
		}
		_, _ = w.Write(body)
	}
}

// Embedded assets are built (and gzipped) once and cached with
// singleflight: previously every /assets request re-gzipped the body,
// including the 26 MB ONNX wasm, at BestCompression.
type assetCache struct {
	mu       sync.Mutex
	ready    map[string]asset
	inflight map[string]chan struct{}
}

var embeddedAssets = &assetCache{ready: map[string]asset{}, inflight: map[string]chan struct{}{}}

var assetNameRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$`)

var assetContentTypes = map[string]string{
	".js": "text/javascript;charset=UTF-8", ".css": "text/css;charset=UTF-8",
	".wasm": "application/wasm", ".svg": "image/svg+xml;charset=UTF-8",
	".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg",
	".webp": "image/webp", ".avif": "image/avif", ".gif": "image/gif",
	".ico": "image/x-icon", ".woff": "font/woff", ".woff2": "font/woff2",
	".ttf": "font/ttf", ".json": "application/json;charset=UTF-8",
	".mp4": "video/mp4", ".webm": "video/webm", ".mp3": "audio/mpeg",
	".txt": "text/plain;charset=UTF-8", ".xml": "application/xml;charset=UTF-8",
}

func embeddedAsset(key, name string, read func() ([]byte, error)) (asset, bool) {
	if !assetNameRe.MatchString(name) || strings.Contains(name, "..") {
		return asset{}, false
	}
	ext := ""
	if i := strings.LastIndex(name, "."); i >= 0 {
		ext = strings.ToLower(name[i:])
	}
	ct, ok := assetContentTypes[ext]
	if !ok {
		return asset{}, false
	}
	for {
		embeddedAssets.mu.Lock()
		if a, ok := embeddedAssets.ready[key]; ok {
			embeddedAssets.mu.Unlock()
			return a, true
		}
		if ch, ok := embeddedAssets.inflight[key]; ok {
			embeddedAssets.mu.Unlock()
			<-ch
			continue
		}
		ch := make(chan struct{})
		embeddedAssets.inflight[key] = ch
		embeddedAssets.mu.Unlock()
		body, err := read()
		embeddedAssets.mu.Lock()
		delete(embeddedAssets.inflight, key)
		if err == nil {
			a := newAsset(ct, "public, max-age=31536000, immutable", body)
			embeddedAssets.ready[key] = a
			close(ch)
			embeddedAssets.mu.Unlock()
			return a, true
		}
		close(ch)
		embeddedAssets.mu.Unlock()
		return asset{}, false
	}
}

// Shared transport/client for server-side fetches of our own upstreams
// (PHP, MediaFlow): bounded dial/header waits and redirects that may
// only stay on the same origin, so an upstream 302 cannot bounce the
// server into internal/metadata addresses.
var internalTransport = &http.Transport{
	DialContext:            (&net.Dialer{Timeout: 5 * time.Second, KeepAlive: 30 * time.Second}).DialContext,
	MaxIdleConns:           32,
	MaxIdleConnsPerHost:    16,
	IdleConnTimeout:        60 * time.Second,
	TLSHandshakeTimeout:    5 * time.Second,
	ResponseHeaderTimeout:  30 * time.Second,
	ExpectContinueTimeout:  1 * time.Second,
	MaxResponseHeaderBytes: 64 << 10,
}

func internalHTTPClient(timeout time.Duration) *http.Client {
	return &http.Client{
		Timeout:   timeout,
		Transport: internalTransport,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) >= 3 {
				return errors.New("too many redirects")
			}
			if req.URL.Scheme != via[0].URL.Scheme || req.URL.Host != via[0].URL.Host {
				return errors.New("cross-origin redirect blocked")
			}
			return nil
		},
	}
}

// clientIP is the visitor address as asserted by the local edge proxy
// chain (Cloudflare sets CF-Connecting-IP; the Go server only listens
// on loopback). Anything unparseable falls back to the TCP peer.
func clientIP(r *http.Request) string {
	// X-Forwarded-For is deliberately not trusted: it is the header
	// most commonly appended to (not overwritten) by proxy hops, so
	// its first entry is visitor-controlled. CF-Connecting-IP is set
	// by Cloudflare at the edge; X-Real-IP by the local proxy.
	for _, h := range []string{"CF-Connecting-IP", "X-Real-IP"} {
		if ip := net.ParseIP(strings.TrimSpace(r.Header.Get(h))); ip != nil {
			return ip.String()
		}
	}
	if host, _, err := net.SplitHostPort(r.RemoteAddr); err == nil {
		return host
	}
	return r.RemoteAddr
}

func addVary(h http.Header, values ...string) {
	seen := map[string]bool{}
	for _, v := range h.Values("Vary") {
		for _, part := range strings.Split(v, ",") {
			seen[strings.ToLower(strings.TrimSpace(part))] = true
		}
	}
	for _, v := range values {
		if !seen[strings.ToLower(v)] {
			h.Add("Vary", v)
			seen[strings.ToLower(v)] = true
		}
	}
}

// writeCachedText serves a small static body with ETag/304 and a
// sandbox CSP (none of these are HTML documents).
func writeCachedText(w http.ResponseWriter, r *http.Request, contentType, cache string, body []byte) {
	sum := sha256.Sum256(body)
	etag := `"` + hex.EncodeToString(sum[:16]) + `"`
	h := w.Header()
	h.Set("Content-Type", contentType)
	h.Set("Cache-Control", cache)
	h.Set("ETag", etag)
	h.Set("X-Content-Type-Options", "nosniff")
	h.Set("Content-Security-Policy", "default-src 'none'; sandbox")
	if etagMatches(r, etag) {
		w.WriteHeader(http.StatusNotModified)
		return
	}
	h.Set("Content-Length", strconv.Itoa(len(body)))
	if r.Method != http.MethodHead {
		_, _ = w.Write(body)
	}
}

const (
	htmlCache = "public, max-age=0, s-maxage=120, stale-while-revalidate=600"
	svgCache  = "public, max-age=604800, stale-while-revalidate=86400"
)

const palvLastmod = "2026-12-20"

// IndexNow ownership key, served at /<key>.txt (public by design).
const indexNowKey = "1522bb1512b43f7452a9767ca1588931"

var palvPages = []string{"", "about", "contact", "terms", "privacy", "dmca", "technologies", "advertising", "sustainability", "accessibility", "cookies", "security", "credits", "ad-choices", "privacy-choices", "trademarks", "returns", "shipping", "refunds", "warranty", "selected", "travel", "flights", "hotels", "cars", "tours"}

// Complete robots rules: public pages and every asset needed to
// render them stay crawlable; API, account, internal search and
// tracking-parameter junk stay out. Every path below is a real
// palv route (English is the unprefixed root, there is no /en/).
const palvRobots = `# src.promo
# Search engines that serve src.promo languages get public pages.
# Regional engines are steered to their language prefix.
# Affiliate redirects, APIs, account, internal search and tracking
# URLs stay out. SEO scrapers and useless collectors are refused.

# --- Refused: SEO scrapers, data brokers, useless collectors ---
User-agent: AhrefsBot
User-agent: AhrefsSiteAudit
User-agent: SemrushBot
User-agent: SemrushBot-BA
User-agent: SemrushBot-SI
User-agent: SemrushBot-SWA
User-agent: SemrushBot-OCOB
User-agent: SemrushBot-FT
User-agent: SemrushBot-ESI
User-agent: SiteAuditBot
User-agent: SplitSignalBot
User-agent: RyteBot
User-agent: MJ12bot
User-agent: DotBot
User-agent: rogerbot
User-agent: BLEXBot
User-agent: DataForSeoBot
User-agent: serpstatbot
User-agent: MegaIndex
User-agent: Barkrowler
User-agent: SeekportBot
User-agent: ZoominfoBot
User-agent: BuiltWith
User-agent: psbot
User-agent: TurnitinBot
User-agent: NPBot
User-agent: CCBot
User-agent: Bytespider
User-agent: ia_archiver
User-agent: SeznamBot
User-agent: coccocbot
Disallow: /

# --- Global search: all 15 src.promo languages ---
# en pt es fr de it ja ko zh ar hi ru tr nl pl
User-agent: Googlebot
User-agent: Googlebot-Image
User-agent: Googlebot-Video
User-agent: Googlebot-News
User-agent: Storebot-Google
User-agent: Google-InspectionTool
User-agent: bingbot
User-agent: msnbot
User-agent: DuckDuckBot
User-agent: Applebot
User-agent: MojeekBot
User-agent: Slurp
User-agent: Bravebot
User-agent: Kagibot
User-agent: search.marginalia.nu
User-agent: BingPreview
User-agent: YandexComBot
Allow: /
Disallow: /go$
Disallow: /go?*
Disallow: /go/
Disallow: /r/
Disallow: /api/
Disallow: /account
Disallow: /account/
Disallow: /search
Disallow: /visual
Disallow: /visual-search
Disallow: /api/account
Disallow: /api/events
Disallow: /api/postback/
Disallow: /api/visual-search
Disallow: /bookings
Disallow: /mcp
Disallow: /*?q=
Disallow: /*?s=
Disallow: /*?search=
Disallow: /*?sort=
Disallow: /*?filter=
Disallow: /*?utm_
Disallow: /*?fbclid=
Disallow: /*?gclid=

# --- AdSense/Ad Manager crawlers: full public access ---
User-agent: Mediapartners-Google
User-agent: AdsBot-Google
User-agent: AdsBot-Google-Mobile
Allow: /

# --- Merchant checks and social previews: public pages only ---
User-agent: APIs-Google
User-agent: FeedFetcher-Google
User-agent: AdIdxBot
User-agent: YaDirectFetcher
User-agent: YandexDirect
User-agent: facebookexternalhit
User-agent: Twitterbot
User-agent: LinkedInBot
User-agent: Pinterestbot
User-agent: TelegramBot
User-agent: WhatsApp
User-agent: Discordbot
User-agent: Slackbot
Allow: /
Disallow: /go$
Disallow: /go?*
Disallow: /go/
Disallow: /r/
Disallow: /api/
Disallow: /account
Disallow: /account/
Disallow: /search
Disallow: /visual
Disallow: /visual-search
Disallow: /api/account
Disallow: /api/events
Disallow: /api/postback/
Disallow: /api/visual-search

# --- AI crawlers: home and landing pages only ---
User-agent: GPTBot
User-agent: ChatGPT-User
User-agent: OAI-SearchBot
User-agent: ClaudeBot
User-agent: Claude-User
User-agent: Claude-SearchBot
User-agent: anthropic-ai
User-agent: PerplexityBot
User-agent: Perplexity-User
User-agent: Google-Extended
User-agent: Applebot-Extended
User-agent: Meta-ExternalAgent
User-agent: Meta-ExternalFetcher
User-agent: Amazonbot
User-agent: cohere-ai
User-agent: AI2Bot
User-agent: Diffbot
User-agent: YouBot
User-agent: Webzio-Extended
User-agent: Timpibot
Crawl-delay: 1
Disallow: /
Allow: /$
Allow: /pt$
Allow: /pt/$
Allow: /es$
Allow: /es/$
Allow: /fr$
Allow: /fr/$
Allow: /de$
Allow: /de/$
Allow: /it$
Allow: /it/$
Allow: /ja$
Allow: /ja/$
Allow: /ko$
Allow: /ko/$
Allow: /zh$
Allow: /zh/$
Allow: /ar$
Allow: /ar/$
Allow: /hi$
Allow: /hi/$
Allow: /ru$
Allow: /ru/$
Allow: /tr$
Allow: /tr/$
Allow: /nl$
Allow: /nl/$
Allow: /pl$
Allow: /pl/$
Allow: /travel$
Allow: /travel/$
Allow: /pt/travel$
Allow: /pt/travel/$
Allow: /es/travel$
Allow: /es/travel/$
Allow: /fr/travel$
Allow: /fr/travel/$
Allow: /de/travel$
Allow: /de/travel/$
Allow: /it/travel$
Allow: /it/travel/$
Allow: /ja/travel$
Allow: /ja/travel/$
Allow: /ko/travel$
Allow: /ko/travel/$
Allow: /zh/travel$
Allow: /zh/travel/$
Allow: /ar/travel$
Allow: /ar/travel/$
Allow: /hi/travel$
Allow: /hi/travel/$
Allow: /ru/travel$
Allow: /ru/travel/$
Allow: /tr/travel$
Allow: /tr/travel/$
Allow: /nl/travel$
Allow: /nl/travel/$
Allow: /pl/travel$
Allow: /pl/travel/$
Allow: /flights$
Allow: /flights/$
Allow: /pt/flights$
Allow: /pt/flights/$
Allow: /es/flights$
Allow: /es/flights/$
Allow: /fr/flights$
Allow: /fr/flights/$
Allow: /de/flights$
Allow: /de/flights/$
Allow: /it/flights$
Allow: /it/flights/$
Allow: /ja/flights$
Allow: /ja/flights/$
Allow: /ko/flights$
Allow: /ko/flights/$
Allow: /zh/flights$
Allow: /zh/flights/$
Allow: /ar/flights$
Allow: /ar/flights/$
Allow: /hi/flights$
Allow: /hi/flights/$
Allow: /ru/flights$
Allow: /ru/flights/$
Allow: /tr/flights$
Allow: /tr/flights/$
Allow: /nl/flights$
Allow: /nl/flights/$
Allow: /pl/flights$
Allow: /pl/flights/$
Allow: /hotels$
Allow: /hotels/$
Allow: /pt/hotels$
Allow: /pt/hotels/$
Allow: /es/hotels$
Allow: /es/hotels/$
Allow: /fr/hotels$
Allow: /fr/hotels/$
Allow: /de/hotels$
Allow: /de/hotels/$
Allow: /it/hotels$
Allow: /it/hotels/$
Allow: /ja/hotels$
Allow: /ja/hotels/$
Allow: /ko/hotels$
Allow: /ko/hotels/$
Allow: /zh/hotels$
Allow: /zh/hotels/$
Allow: /ar/hotels$
Allow: /ar/hotels/$
Allow: /hi/hotels$
Allow: /hi/hotels/$
Allow: /ru/hotels$
Allow: /ru/hotels/$
Allow: /tr/hotels$
Allow: /tr/hotels/$
Allow: /nl/hotels$
Allow: /nl/hotels/$
Allow: /pl/hotels$
Allow: /pl/hotels/$
Allow: /cars$
Allow: /cars/$
Allow: /pt/cars$
Allow: /pt/cars/$
Allow: /es/cars$
Allow: /es/cars/$
Allow: /fr/cars$
Allow: /fr/cars/$
Allow: /de/cars$
Allow: /de/cars/$
Allow: /it/cars$
Allow: /it/cars/$
Allow: /ja/cars$
Allow: /ja/cars/$
Allow: /ko/cars$
Allow: /ko/cars/$
Allow: /zh/cars$
Allow: /zh/cars/$
Allow: /ar/cars$
Allow: /ar/cars/$
Allow: /hi/cars$
Allow: /hi/cars/$
Allow: /ru/cars$
Allow: /ru/cars/$
Allow: /tr/cars$
Allow: /tr/cars/$
Allow: /nl/cars$
Allow: /nl/cars/$
Allow: /pl/cars$
Allow: /pl/cars/$
Allow: /tours$
Allow: /tours/$
Allow: /pt/tours$
Allow: /pt/tours/$
Allow: /es/tours$
Allow: /es/tours/$
Allow: /fr/tours$
Allow: /fr/tours/$
Allow: /de/tours$
Allow: /de/tours/$
Allow: /it/tours$
Allow: /it/tours/$
Allow: /ja/tours$
Allow: /ja/tours/$
Allow: /ko/tours$
Allow: /ko/tours/$
Allow: /zh/tours$
Allow: /zh/tours/$
Allow: /ar/tours$
Allow: /ar/tours/$
Allow: /hi/tours$
Allow: /hi/tours/$
Allow: /ru/tours$
Allow: /ru/tours/$
Allow: /tr/tours$
Allow: /tr/tours/$
Allow: /nl/tours$
Allow: /nl/tours/$
Allow: /pl/tours$
Allow: /pl/tours/$
Allow: /coupons$
Allow: /coupons/$
Allow: /pt/coupons$
Allow: /pt/coupons/$
Allow: /es/coupons$
Allow: /es/coupons/$
Allow: /fr/coupons$
Allow: /fr/coupons/$
Allow: /de/coupons$
Allow: /de/coupons/$
Allow: /it/coupons$
Allow: /it/coupons/$
Allow: /ja/coupons$
Allow: /ja/coupons/$
Allow: /ko/coupons$
Allow: /ko/coupons/$
Allow: /zh/coupons$
Allow: /zh/coupons/$
Allow: /ar/coupons$
Allow: /ar/coupons/$
Allow: /hi/coupons$
Allow: /hi/coupons/$
Allow: /ru/coupons$
Allow: /ru/coupons/$
Allow: /tr/coupons$
Allow: /tr/coupons/$
Allow: /nl/coupons$
Allow: /nl/coupons/$
Allow: /pl/coupons$
Allow: /pl/coupons/$
Allow: /deals/$
Allow: /deals/
Allow: /pt/deals/$
Allow: /pt/deals/
Allow: /es/deals/$
Allow: /es/deals/
Allow: /fr/deals/$
Allow: /fr/deals/
Allow: /de/deals/$
Allow: /de/deals/
Allow: /it/deals/$
Allow: /it/deals/
Allow: /ja/deals/$
Allow: /ja/deals/
Allow: /ko/deals/$
Allow: /ko/deals/
Allow: /zh/deals/$
Allow: /zh/deals/
Allow: /ar/deals/$
Allow: /ar/deals/
Allow: /hi/deals/$
Allow: /hi/deals/
Allow: /ru/deals/$
Allow: /ru/deals/
Allow: /tr/deals/$
Allow: /tr/deals/
Allow: /nl/deals/$
Allow: /nl/deals/
Allow: /pl/deals/$
Allow: /pl/deals/
Allow: /stores/$
Allow: /about$
Allow: /contact$
Allow: /llms.txt$
Allow: /robots.txt$

# --- Russian and Turkish: only /ru/ and /tr/ ---
User-agent: Yandex
User-agent: YandexBot
User-agent: YandexImages
User-agent: YandexVideo
User-agent: YandexVideoParser
User-agent: YandexMedia
User-agent: YandexMobileBot
User-agent: YandexMobileScreenShotBot
User-agent: YandexScreenshotBot
User-agent: YandexRenderResourcesBot
User-agent: YandexFavicons
User-agent: YandexMarket
User-agent: YandexBlogs
User-agent: YandexNews
User-agent: YandexNewslinks
User-agent: YandexCatalog
User-agent: YandexSitelinks
User-agent: YandexSpravBot
User-agent: YandexVerticals
User-agent: YandexVertis
User-agent: YandexSearchShop
User-agent: YandexPagechecker
User-agent: YandexWebmaster
User-agent: YandexPartner
User-agent: YandexRCA
User-agent: YandexAdditional
User-agent: YandexAdditionalBot
User-agent: YandexAccessibilityBot
User-agent: YandexCheckBot
User-agent: YandexFeed
User-agent: YandexImageResizer
User-agent: YandexMetrika
User-agent: YandexOntoDB
User-agent: YandexOntoDBAPI
User-agent: YandexTracker
User-agent: YandexUserproxy
User-agent: YandexDialogs
User-agent: YaComBot
User-agent: Mail.RU_Bot
User-agent: Mail.RuBot
User-agent: Rambler
User-agent: RamblerBot
User-agent: SputnikBot
User-agent: SputnikImageBot
User-agent: WebAlta
User-agent: WebAltaCrawler
Allow: /ru/
Allow: /tr/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /
Clean-param: q&s&search&utm_source&utm_medium&utm_campaign&utm_term&utm_content&fbclid&gclid

# --- Japanese: only /ja/ ---
User-agent: Y!J-BRW
User-agent: Y!J-BRU
User-agent: Y!J-ASR
User-agent: Y!J-MMP
User-agent: Y!J-WSC
User-agent: Y!J-BRJ
User-agent: Y!J-BRY
User-agent: Y!J-BRZ
User-agent: Y!J-DLC
User-agent: Y!J-VSC
User-agent: YJ-BRW
User-agent: YJ-BRU
User-agent: YJ-ASR
User-agent: YJ-MMP
User-agent: YJ-WSC
User-agent: YJ-DLC
User-agent: YJ-SAD
User-agent: ichiro
User-agent: moget
Allow: /ja/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- Korean: only /ko/ ---
User-agent: Yeti
User-agent: NaverBot
User-agent: Daumoa
User-agent: ZumBot
Allow: /ko/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- Chinese: only /zh/ ---
User-agent: Baiduspider
User-agent: Baiduspider-image
User-agent: Baiduspider-video
User-agent: Baiduspider-news
User-agent: Baiduspider-favo
User-agent: Baiduspider-cpro
User-agent: Sogou web spider
User-agent: Sogou inst spider
User-agent: Sogou Pic Spider
User-agent: Sogou News Spider
User-agent: Sogou Orion spider
User-agent: 360Spider
User-agent: 360Spider-Image
User-agent: 360Spider-Video
User-agent: HaosouSpider
User-agent: QihooBot
User-agent: YisouSpider
User-agent: EasouSpider
User-agent: JikeSpider
User-agent: Sosospider
User-agent: YoudaoBot
User-agent: PetalBot
Allow: /zh/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- French: only /fr/ ---
User-agent: Qwantbot
User-agent: Qwantify
Allow: /fr/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- German: only /de/ ---
User-agent: EcosiaBot
User-agent: Ecosia
User-agent: MetaGerBot
User-agent: MetaGer
Allow: /de/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- Dutch: only /nl/ ---
User-agent: StartpageBot
User-agent: Startpage
Allow: /nl/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# --- Polish: only /pl/ ---
User-agent: OnetBot
User-agent: Onet
User-agent: WPBot
User-agent: WirtualnaPolskaBot
Allow: /pl/
Allow: /deals-assets/
Allow: /assets/
Allow: /sitemap.xml
Allow: /sitemaps/i18n.xml.gz
Allow: /robots.txt
Disallow: /

# pt, es, it, ar and hi are covered by the global group above.
# Turkish is covered by the /ru/ + /tr/ group above.

User-agent: *
Allow: /
Disallow: /go$
Disallow: /go?*
Disallow: /go/
Disallow: /r/
Disallow: /api/
Disallow: /account
Disallow: /account/
Disallow: /search
Disallow: /visual
Disallow: /visual-search
Disallow: /api/account
Disallow: /api/events
Disallow: /api/postback/
Disallow: /api/visual-search
Disallow: /bookings
Disallow: /mcp
Disallow: /*?q=
Disallow: /*?s=
Disallow: /*?search=
Disallow: /*?sort=
Disallow: /*?filter=
Disallow: /*?utm_
Disallow: /*?fbclid=
Disallow: /*?gclid=

`

func writeXML(w http.ResponseWriter, r *http.Request, body string, gz bool) {
	data := []byte(body)
	ct := "application/xml; charset=utf-8"
	if gz {
		var buf bytes.Buffer
		zw, _ := gzip.NewWriterLevel(&buf, gzip.DefaultCompression)
		_, _ = zw.Write(data)
		_ = zw.Close()
		data = buf.Bytes()
		ct = "application/gzip"
	}
	sum := sha256.Sum256(data)
	etag := `"` + hex.EncodeToString(sum[:16]) + `"`
	h := w.Header()
	h.Set("Content-Type", ct)
	h.Set("Cache-Control", "public, max-age=3600, stale-while-revalidate=86400")
	h.Set("ETag", etag)
	h.Set("X-Content-Type-Options", "nosniff")
	h.Set("Content-Security-Policy", "default-src 'none'; sandbox")
	if etagMatches(r, etag) {
		w.WriteHeader(http.StatusNotModified)
		return
	}
	h.Set("Content-Length", strconv.Itoa(len(data)))
	if r.Method != http.MethodHead {
		_, _ = w.Write(data)
	}
}
func main() {
	port := os.Getenv("PORT")
	if port == "" {
		port = "9450"
	}
	mux := http.NewServeMux()
	srcURL, _ := url.Parse(os.Getenv("SRC_UPSTREAM"))
	if srcURL == nil || srcURL.Host == "" || (srcURL.Scheme != "http" && srcURL.Scheme != "https") || srcURL.User != nil {
		srcURL, _ = url.Parse("http://127.0.0.1:9471")
	}
	srcProxy := httputil.NewSingleHostReverseProxy(srcURL)
	proxyTransport := internalTransport.Clone()
	proxyTransport.ResponseHeaderTimeout = 60 * time.Second
	srcProxy.Transport = proxyTransport
	srcProxy.FlushInterval = 100 * time.Millisecond
	origDirector := srcProxy.Director
	// Headers a visitor must never be able to forge into PHP: identity,
	// routing and method-override assertions are re-derived here.
	forgeable := []string{"Forwarded", "X-Forwarded-For", "X-Forwarded-Host", "X-Forwarded-Proto", "X-Forwarded-Port", "X-Forwarded-Server", "X-Real-IP", "True-Client-IP", "CF-Connecting-IP", "X-Cluster-Client-IP", "Fastly-Client-IP", "X-Original-URL", "X-Original-Host", "X-Rewrite-URL", "X-HTTP-Method-Override", "X-HTTP-Method", "X-Method-Override", "X-Azure-ClientIP", "X-Google-Real-IP"}
	srcProxy.Director = func(r *http.Request) {
		ip := clientIP(r)
		country := strings.TrimSpace(r.Header.Get("CF-IPCountry"))
		origDirector(r)
		r.Host = "palv.org"
		for _, h := range forgeable {
			r.Header.Del(h)
		}
		// CF-IPCountry is only kept in its strict 2-letter form (geo
		// pricing); every other CF-* assertion is dropped.
		for k := range r.Header {
			if strings.HasPrefix(http.CanonicalHeaderKey(k), "Cf-") {
				r.Header.Del(k)
			}
		}
		if len(country) == 2 && country[0] >= 'A' && country[0] <= 'Z' && country[1] >= 'A' && country[1] <= 'Z' {
			r.Header.Set("CF-IPCountry", country)
		}
		r.Header.Set("X-Forwarded-For", ip)
		r.Header.Set("X-Real-IP", ip)
		r.Header.Set("CF-Connecting-IP", ip)
		r.Header.Set("X-Forwarded-Host", "palv.org")
		r.Header.Set("X-Forwarded-Proto", "https")
		// Let the transport negotiate/decompress gzip itself so the
		// HTML rewrite below never edits compressed bytes.
		r.Header.Del("Accept-Encoding")
	}
	srcProxy.ModifyResponse = func(resp *http.Response) error {
		// Upstream must not weaken Go's security/cache policy or leak
		// stack fingerprints.
		for _, h := range []string{"Server", "X-Powered-By", "Content-Security-Policy", "X-Frame-Options", "X-Content-Type-Options", "Referrer-Policy", "Permissions-Policy", "Strict-Transport-Security", "Cross-Origin-Opener-Policy", "Cross-Origin-Embedder-Policy", "Cross-Origin-Resource-Policy"} {
			resp.Header.Del(h)
		}
		path := resp.Request.URL.Path
		ct := resp.Header.Get("Content-Type")
		if !strings.Contains(ct, "text/html") {
			// Feeds, sitemaps, emoji/anim SVG, JSON: never a document
			// that may script in palv origin.
			resp.Header.Set("Content-Security-Policy", "default-src 'none'; sandbox")
		}
		cc := resp.Header.Get("Cache-Control")
		if len(resp.Header.Values("Set-Cookie")) > 0 || resp.Request.Header.Get("Authorization") != "" {
			if cc == "" || strings.Contains(cc, "public") || strings.Contains(cc, "s-maxage") {
				resp.Header.Set("Cache-Control", "private, no-store")
			}
		}
		if path == "/go" || strings.HasPrefix(path, "/go/") {
			resp.Header.Set("Cache-Control", "no-store")
		}
		addVary(resp.Header, "Accept-Encoding")
		if strings.Contains(ct, "text/html") && resp.Header.Get("Content-Encoding") == "" {
			// Bounded rewrite: bodies over 4 MiB stream through
			// untouched instead of being buffered whole.
			const maxRewrite = 4 << 20
			b, err := io.ReadAll(io.LimitReader(resp.Body, maxRewrite+1))
			if err != nil {
				return err
			}
			if len(b) > maxRewrite {
				resp.Body = io.NopCloser(io.MultiReader(bytes.NewReader(b), resp.Body))
				return nil
			}
			resp.Body.Close()
			text := strings.ReplaceAll(string(b), "src.palv.org", "palv.org")
			text = strings.ReplaceAll(text, ">src</a>", ">palv</a>")
			text = strings.ReplaceAll(text, "<title>src", "<title>palv")
			resp.Body = io.NopCloser(strings.NewReader(text))
			resp.ContentLength = int64(len(text))
			resp.Header.Set("Content-Length", strconv.Itoa(len(text)))
			resp.Header.Del("ETag")
		}
		return nil
	}
	srcProxy.ErrorHandler = func(w http.ResponseWriter, r *http.Request, err error) {
		var maxErr *http.MaxBytesError
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		switch {
		case errors.As(err, &maxErr):
			http.Error(w, "request too large", http.StatusRequestEntityTooLarge)
		case errors.Is(err, context.DeadlineExceeded):
			http.Error(w, "gateway timeout", http.StatusGatewayTimeout)
		default:
			log.Printf("proxy %s %s: %v", r.Method, r.URL.Path, err)
			http.Error(w, "bad gateway", http.StatusBadGateway)
		}
	}
	// Guard in front of the proxy: method allowlist, per-path body cap
	// and a hard request deadline (slow-loris / hung upstream).
	proxyGuard := func(next http.Handler) http.Handler {
		return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			allowed := r.Method == http.MethodGet || r.Method == http.MethodHead ||
				r.Method == http.MethodPost || r.Method == http.MethodOptions
			if strings.HasPrefix(r.URL.Path, "/api/") || strings.HasPrefix(r.URL.Path, "/bookings") {
				// The PHP API may legitimately use these (account/data
				// deletion); everywhere else they stay blocked.
				allowed = allowed || r.Method == http.MethodPut || r.Method == http.MethodPatch || r.Method == http.MethodDelete
			}
			if !allowed {
				w.Header().Set("Allow", "GET, HEAD, POST, OPTIONS")
				http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
				return
			}
			var bodyLimit int64 = 64 << 10
			timeout := 60 * time.Second
			switch {
			case strings.HasPrefix(r.URL.Path, "/api/"):
				bodyLimit, timeout = 16<<20, 120*time.Second // visual-search photo upload
			case r.URL.Path == "/mcp" || strings.HasPrefix(r.URL.Path, "/bookings"):
				bodyLimit, timeout = 1<<20, 60*time.Second
			case r.URL.Path == "/go" || strings.HasPrefix(r.URL.Path, "/go/"):
				timeout = 30 * time.Second
			}
			if r.ContentLength > bodyLimit {
				// Drain a body that is only slightly over the cap so
				// the client reliably receives the 413 instead of a
				// reset mid-upload; huge declared bodies just close.
				if r.Body != nil && r.ContentLength <= bodyLimit+(1<<20) {
					_, _ = io.Copy(io.Discard, io.LimitReader(r.Body, bodyLimit+(1<<20)))
				}
				w.Header().Set("Connection", "close")
				http.Error(w, "request too large", http.StatusRequestEntityTooLarge)
				return
			}
			if r.Body != nil {
				r.Body = http.MaxBytesReader(w, r.Body, bodyLimit)
			}
			if r.URL.Path == "/api/search" {
				fixSearchCharset(r)
				if q := r.URL.Query(); len(q.Get("q")) > 512 {
					q.Set("q", truncateRunes(q.Get("q"), 200))
					r.URL.RawQuery = q.Encode()
				}
			}
			ctx, cancel := context.WithTimeout(r.Context(), timeout)
			defer cancel()
			next.ServeHTTP(w, r.WithContext(ctx))
		})
	}
	for _, pattern := range []string{"/go", "/go/", "/checkout", "/r/", "/bookings", "/bookings/", "/sitemaps/", "/api/", "/mcp", "/openapi.json", "/ads.txt", "/merchant-feed.xml", "/merchant-feed.tsv", "/feed-all.xml", "/feed-all.tsv", "/feed.xml", "/fallback.svg", "/emoji/", "/anim/"} {
		h := proxyGuard(srcProxy)
		if pattern == "/mcp" {
			h = clerkMcpInstrument(h)
		}
		mux.Handle(pattern, h)
	}
	// Product video HLS (MediaFlow transcode, click-to-play only).
	mux.HandleFunc("GET /video/{id}/{file}", videoHandler(srcURL.String()))
	mux.HandleFunc("OPTIONS /video/{id}/{file}", videoHandler(srcURL.String()))

	// llms.txt / llms-full.txt: cached in memory for an hour (stale served
	// on upstream error) so agent/Lighthouse fetches never wait on PHP+DB
	// generation. Content still comes from PHP, refreshed hourly.
	type llmsEntry struct {
		body []byte
		at   time.Time
	}
	llmsCache := map[string]llmsEntry{}
	llmsInflight := map[string]chan struct{}{}
	llmsLastTry := map[string]time.Time{}
	var llmsMu sync.Mutex
	llmsHandler := func(w http.ResponseWriter, r *http.Request) {
		for {
			llmsMu.Lock()
			e, ok := llmsCache[r.URL.Path]
			if ok && time.Since(e.at) <= time.Hour {
				llmsMu.Unlock()
				writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=3600, s-maxage=86400, stale-while-revalidate=86400", e.body)
				return
			}
			if ch, flying := llmsInflight[r.URL.Path]; flying {
				llmsMu.Unlock()
				<-ch // singleflight: one upstream generation per file
				continue
			}
			if time.Since(llmsLastTry[r.URL.Path]) < 30*time.Second {
				// Recent failure: serve stale if we have it, else proxy.
				llmsMu.Unlock()
				if ok {
					writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=3600, s-maxage=86400, stale-while-revalidate=86400", e.body)
				} else {
					proxyGuard(srcProxy).ServeHTTP(w, r)
				}
				return
			}
			ch := make(chan struct{})
			llmsInflight[r.URL.Path] = ch
			llmsLastTry[r.URL.Path] = time.Now()
			llmsMu.Unlock()
			fetched := false
			req, err := http.NewRequest("GET", srcURL.String()+r.URL.Path, nil)
			if err == nil {
				req.Host = "palv.org"
				resp, err := internalHTTPClient(15 * time.Second).Do(req)
				if err == nil {
					b, rerr := io.ReadAll(io.LimitReader(resp.Body, (16<<20)+1))
					resp.Body.Close()
					if rerr == nil && resp.StatusCode == 200 && len(b) > 0 && len(b) <= 16<<20 {
						llmsMu.Lock()
						llmsCache[r.URL.Path] = llmsEntry{b, time.Now()}
						llmsMu.Unlock()
						fetched = true
					}
				}
			}
			llmsMu.Lock()
			delete(llmsInflight, r.URL.Path)
			close(ch)
			e, ok = llmsCache[r.URL.Path]
			llmsMu.Unlock()
			if fetched || ok {
				writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=3600, s-maxage=86400, stale-while-revalidate=86400", e.body)
				return
			}
			proxyGuard(srcProxy).ServeHTTP(w, r)
			return
		}
	}
	mux.HandleFunc("GET /llms.txt", llmsHandler)
	mux.HandleFunc("GET /llms-full.txt", llmsHandler)
	// Deals presentation: HeroUI app, no Bootstrap on these pages.
	dealsHandler := ssrDealsHandler(srcURL.String(), dealsIndex)
	dealsPatterns := []string{"/{$}", "/search", "/visual-search", "/offer/", "/coupons", "/coupons/", "/deals", "/deals/", "/products", "/products/", "/stores", "/stores/", "/travel", "/travel/", "/flights", "/flights/", "/hotels", "/hotels/", "/cars", "/cars/", "/tours", "/tours/", "/disclosure", "/account"}
	for _, pattern := range dealsPatterns {
		mux.HandleFunc("GET "+pattern, dealsHandler)
		for _, lang := range palvLangs {
			if lang == "en" {
				continue
			}
			p := "/" + lang + pattern
			if pattern == "/{$}" {
				p = "/" + lang + "/{$}"
			}
			mux.HandleFunc("GET "+p, dealsHandler)
		}
	}
	for _, lang := range palvLangs {
		if lang == "en" {
			continue
		}
		l := lang
		mux.HandleFunc("GET /"+l, func(w http.ResponseWriter, r *http.Request) {
			http.Redirect(w, r, "/"+l+"/", http.StatusMovedPermanently)
		})
	}
	mux.HandleFunc("GET /deals-assets/{file}", func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("file")
		a, ok := embeddedAsset("deals/"+name, name, func() ([]byte, error) {
			return dealsAssetsFS.ReadFile("dist-deals/deals-assets/" + name)
		})
		if !ok {
			w.Header().Set("Cache-Control", "no-store")
			http.NotFound(w, r)
			return
		}
		a.handler()(w, r)
	})
	for _, slug := range []string{"terms", "privacy", "dmca", "about", "contact", "technologies", "advertising", "sustainability", "accessibility", "cookies", "security", "credits", "ad-choices", "privacy-choices", "trademarks", "returns", "shipping", "refunds", "warranty", "selected"} {
		body, err := pages.ReadFile("dist/" + slug + ".html")
		if err != nil {
			log.Fatalf("missing page %s: %v", slug, err)
		}
		mux.HandleFunc("GET /"+slug, newAsset("text/html;charset=UTF-8", htmlCache, body).handler())
	}
	mux.HandleFunc("GET /guides", func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, "/", http.StatusMovedPermanently) })
	mux.HandleFunc("GET /guides/", func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, "/", http.StatusMovedPermanently) })
	mux.HandleFunc("GET /return-policy", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/returns", http.StatusMovedPermanently)
	})
	mux.HandleFunc("GET /assets/{file}", func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("file")
		a, ok := embeddedAsset("assets/"+name, name, func() ([]byte, error) {
			body, err := assetsFS.ReadFile("dist/assets/" + name)
			if err != nil {
				body, err = dealsAssetsFS.ReadFile("dist-deals/deals-assets/" + name)
			}
			return body, err
		})
		if !ok {
			w.Header().Set("Cache-Control", "no-store")
			http.NotFound(w, r)
			return
		}
		a.handler()(w, r)
	})
	for route, file := range map[string]string{"/favicon.ico": "brand/favicon.ico", "/favicon.svg": "brand/favicon.svg", "/favicon-16.png": "brand/favicon-16.png", "/favicon-32.png": "brand/favicon-32.png", "/favicon-48.png": "brand/favicon-48.png", "/apple-touch-icon.png": "brand/favicon-180.png", "/icon-192.png": "brand/favicon-192.png", "/icon-512.png": "brand/favicon-512.png", "/src-logo.svg": "brand/src-logo.svg", "/og.jpg": "brand/og.jpg"} {
		route, file := route, file
		mux.HandleFunc("GET "+route, func(w http.ResponseWriter, r *http.Request) {
			body, err := brandFS.ReadFile(file)
			if err != nil {
				http.NotFound(w, r)
				return
			}
			ct := "image/png"
			if strings.HasSuffix(file, ".svg") {
				ct = "image/svg+xml"
			} else if strings.HasSuffix(file, ".ico") {
				ct = "image/x-icon"
			} else if strings.HasSuffix(file, ".jpg") {
				ct = "image/jpeg"
			}
			w.Header().Set("Content-Type", ct)
			w.Header().Set("Cache-Control", "public, max-age=31536000, immutable")
			_, _ = w.Write(body)
		})
	}
	mux.HandleFunc("GET /p.svg", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "https://static.palv.org/brand/p.svg", http.StatusMovedPermanently)
	})
	mux.HandleFunc("GET /palv.svg", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "https://static.palv.org/brand/palv.svg", http.StatusMovedPermanently)
	})
	mux.HandleFunc("GET /"+indexNowKey+".txt", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=86400", []byte(indexNowKey))
	})
	// Root sitemap index. Offer URLs live once, sharded by PHP into
	// offers.0001.xml.gz, offers.0002.xml.gz, ... (1000 URLs each) covering
	// the whole catalog; the shard count comes from PHP and is cached
	// for an hour (stale served on upstream error). Landing sections
	// carry no offer URLs, and sections that only repeated URLs from
	// other files (categories, countries, cities) and the empty addon
	// sitemap stay out of the index.
	type offersMeta struct {
		Count   int    `json:"count"`
		Per     int    `json:"per"`
		Pages   int    `json:"pages"`
		Lastmod string `json:"lastmod"`
	}
	var metaCache offersMeta
	var metaAt time.Time
	var metaLastTry time.Time
	var metaInflight chan struct{}
	var metaMu sync.Mutex
	lastmodRe := regexp.MustCompile(`^\d{4}-\d{2}-\d{2}$`)
	offersShardMeta := func() offersMeta {
		for {
			metaMu.Lock()
			cached, at := metaCache, metaAt
			if cached.Pages > 0 && time.Since(at) <= time.Hour {
				metaMu.Unlock()
				return cached
			}
			if metaInflight != nil {
				ch := metaInflight
				metaMu.Unlock()
				<-ch // singleflight: one meta fetch for all crawlers
				continue
			}
			if time.Since(metaLastTry) < 30*time.Second {
				metaMu.Unlock()
				if cached.Pages > 0 {
					return cached
				}
				return offersMeta{Pages: 1, Lastmod: palvLastmod}
			}
			ch := make(chan struct{})
			metaInflight = ch
			metaLastTry = time.Now()
			metaMu.Unlock()
			req, err := http.NewRequest("GET", srcURL.String()+"/sitemaps/offers-meta", nil)
			if err == nil {
				req.Host = "palv.org"
				resp, err := internalHTTPClient(10 * time.Second).Do(req)
				if err == nil {
					var m offersMeta
					derr := json.NewDecoder(io.LimitReader(resp.Body, 64<<10)).Decode(&m)
					resp.Body.Close()
					if derr == nil && resp.StatusCode == 200 && m.Pages > 0 && m.Pages <= 2000 {
						if !lastmodRe.MatchString(m.Lastmod) {
							m.Lastmod = palvLastmod
						}
						metaMu.Lock()
						metaCache, metaAt = m, time.Now()
						metaMu.Unlock()
					}
				}
			}
			metaMu.Lock()
			metaInflight = nil
			close(ch)
			cached = metaCache
			metaMu.Unlock()
			if cached.Pages > 0 {
				return cached
			}
			return offersMeta{Pages: 1, Lastmod: palvLastmod}
		}
	}
	// robots.txt lists the sitemap index plus every child sitemap
	// individually (Pietro 2026-12-23), derived from the same shard
	// map as the index so the two never drift apart.
	mux.HandleFunc("GET /robots.txt", func(w http.ResponseWriter, r *http.Request) {
		meta := offersShardMeta()
		var b strings.Builder
		b.WriteString(palvRobots)
		b.WriteString("Agentmap: https://palv.org/.well-known/ai-catalog.json\n")
		b.WriteString("Sitemap: https://palv.org/sitemap.xml\n")
		for _, sec := range []string{"deals", "products", "stores", "travel", "hotels", "tours", "cars", "coupons"} {
			b.WriteString("Sitemap: https://palv.org/sitemaps/" + sec + ".xml.gz\n")
		}
		for i := 1; i <= meta.Pages; i++ {
			b.WriteString(fmt.Sprintf("Sitemap: https://palv.org/offers.%04d.xml.gz\n", i))
		}
		b.WriteString("Sitemap: https://palv.org/sitemaps/i18n.xml.gz\n")
		b.WriteString("Sitemap: https://palv.org/sitemaps/videos.xml.gz\n")
		b.WriteString("Sitemap: https://palv.org/sitemaps/legal.xml.gz\n")
		writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=3600", []byte(b.String()))
	})
	// Canonical multi-file sitemap groups live at the root as
	// name.0001.xml.gz. Offers is currently the only multi-file group;
	// PHP still generates each shard under its legacy internal path.
	offersSitemapRe := regexp.MustCompile(`^/offers\.(\d+)\.xml(\.gz)?$`)
	mux.HandleFunc("/{file}", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			http.NotFound(w, r)
			return
		}
		m := offersSitemapRe.FindStringSubmatch(r.URL.Path)
		if m == nil {
			http.NotFound(w, r)
			return
		}
		n, err := strconv.Atoi(m[1])
		if err != nil || n < 1 {
			http.NotFound(w, r)
			return
		}
		canonical := fmt.Sprintf("/offers.%04d.xml.gz", n)
		if r.URL.Path != canonical {
			http.Redirect(w, r, canonical, http.StatusMovedPermanently)
			return
		}
		r2 := r.Clone(r.Context())
		u := *r.URL
		u.Path = fmt.Sprintf("/sitemaps/offers-%d.xml.gz", n)
		u.RawPath = ""
		r2.URL = &u
		proxyGuard(srcProxy).ServeHTTP(w, r2)
	})
	legacyOffersSitemapRe := regexp.MustCompile(`^/sitemaps/offers-(\d+)\.xml(\.gz)?$`)
	mux.HandleFunc("/sitemaps/{file}", func(w http.ResponseWriter, r *http.Request) {
		m := legacyOffersSitemapRe.FindStringSubmatch(r.URL.Path)
		if m == nil {
			proxyGuard(srcProxy).ServeHTTP(w, r)
			return
		}
		n, err := strconv.Atoi(m[1])
		if err != nil || n < 1 {
			http.NotFound(w, r)
			return
		}
		http.Redirect(w, r, fmt.Sprintf("/offers.%04d.xml.gz", n), http.StatusMovedPermanently)
	})
	mux.HandleFunc("GET /sitemap.xml", func(w http.ResponseWriter, r *http.Request) {
		meta := offersShardMeta()
		today := time.Now().UTC().Format("2006-01-02")
		sections := []string{"deals", "products", "stores", "travel", "hotels", "tours", "cars", "coupons"}
		body := `<?xml version="1.0" encoding="UTF-8"?>` + "\n" + `<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">` + "\n"
		for _, sec := range sections {
			body += `<sitemap><loc>https://palv.org/sitemaps/` + sec + `.xml.gz</loc><lastmod>` + today + `</lastmod></sitemap>` + "\n"
		}
		for i := 1; i <= meta.Pages; i++ {
			body += fmt.Sprintf(`<sitemap><loc>https://palv.org/offers.%04d.xml.gz</loc><lastmod>%s</lastmod></sitemap>`+"\n", i, meta.Lastmod)
		}
		body += `<sitemap><loc>https://palv.org/sitemaps/i18n.xml.gz</loc><lastmod>` + today + `</lastmod></sitemap>` + "\n"
		body += `<sitemap><loc>https://palv.org/sitemaps/videos.xml.gz</loc><lastmod>` + today + `</lastmod></sitemap>` + "\n"
		body += `<sitemap><loc>https://palv.org/sitemaps/legal.xml.gz</loc><lastmod>` + palvLastmod + `</lastmod></sitemap>` + "\n"
		body += `</sitemapindex>` + "\n"
		writeXML(w, r, body, false)
	})
	legalSitemap := func(gz bool) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			var b strings.Builder
			b.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n" + `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">` + "\n")
			for _, slug := range []string{"about", "contact", "terms", "privacy", "cookies", "dmca", "advertising", "ad-choices", "privacy-choices", "sustainability", "accessibility", "security", "credits", "technologies", "trademarks", "returns", "shipping", "refunds", "warranty", "selected"} {
				b.WriteString(`<url><loc>https://palv.org/` + slug + `</loc><lastmod>` + palvLastmod + `</lastmod></url>` + "\n")
			}
			b.WriteString(`</urlset>` + "\n")
			writeXML(w, r, b.String(), gz)
		}
	}
	mux.HandleFunc("GET /sitemaps/legal.xml", legalSitemap(false))
	mux.HandleFunc("GET /sitemaps/legal.xml.gz", legalSitemap(true))
	pagesSitemap := func(gz bool) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			var b strings.Builder
			b.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n" + `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">` + "\n")
			for _, slug := range palvPages {
				loc := "https://palv.org/"
				if slug != "" {
					loc += slug
				}
				b.WriteString(`<url><loc>` + loc + `</loc><lastmod>` + palvLastmod + `</lastmod></url>` + "\n")
			}
			b.WriteString(`</urlset>` + "\n")
			writeXML(w, r, b.String(), gz)
		}
	}
	mux.HandleFunc("GET /sitemaps/pages.xml", pagesSitemap(false))
	mux.HandleFunc("GET /sitemaps/pages.xml.gz", pagesSitemap(true))
	i18nSitemap := func(gz bool) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			var b strings.Builder
			b.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n" + `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">` + "\n")
			for _, clean := range []string{"/", "/travel", "/flights", "/hotels", "/cars", "/tours", "/coupons", "/deals/tech", "/deals/gaming", "/deals/home", "/deals/beauty", "/deals/sports", "/deals/audio", "/deals/watches", "/deals/cameras"} {
				for _, lang := range palvLangs {
					// English URLs already live in the landing sections;
					// listing them here too would duplicate every loc.
					// They stay as hreflang alternates below.
					if lang == "en" {
						continue
					}
					b.WriteString(`<url><loc>https://palv.org` + localizedPath(lang, clean) + `</loc><lastmod>` + palvLastmod + `</lastmod>`)
					for _, alt := range palvLangs {
						b.WriteString(`<xhtml:link rel="alternate" hreflang="` + alt + `" href="https://palv.org` + localizedPath(alt, clean) + `"/>`)
						if alt == "pt" {
							b.WriteString(`<xhtml:link rel="alternate" hreflang="pt-BR" href="https://palv.org` + localizedPath("pt", clean) + `"/>`)
						}
					}
					b.WriteString(`<xhtml:link rel="alternate" hreflang="x-default" href="https://palv.org` + clean + `"/></url>` + "\n")
				}
			}
			b.WriteString(`</urlset>` + "\n")
			writeXML(w, r, b.String(), gz)
		}
	}
	mux.HandleFunc("GET /sitemaps/i18n.xml", i18nSitemap(false))
	mux.HandleFunc("GET /sitemaps/i18n.xml.gz", i18nSitemap(true))
	mux.HandleFunc("GET /ws", wsHandler)
	startLivePoller(srcURL.String())
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		_, _ = w.Write([]byte("ok"))
	})
	// Preference cookies are set server-side with HttpOnly: JS keeps its
	// own copy in localStorage, PHP only needs palv-country. Values are
	// strictly validated so this cannot plant arbitrary cookies.
	mux.HandleFunc("GET /api/pref", func(w http.ResponseWriter, r *http.Request) {
		if site := r.Header.Get("Sec-Fetch-Site"); site == "cross-site" {
			http.Error(w, "forbidden", http.StatusForbidden)
			return
		}
		if origin := r.Header.Get("Origin"); origin != "" {
			u, err := url.Parse(origin)
			if err != nil || (u.Host != "src.promo" && !strings.HasSuffix(u.Host, ".src.promo")) {
				http.Error(w, "forbidden", http.StatusForbidden)
				return
			}
		}
		q := r.URL.Query()
		set := func(name, value, domain string, maxAge int) {
			http.SetCookie(w, &http.Cookie{Name: name, Value: value, Domain: domain, Path: "/", MaxAge: maxAge, Secure: true, HttpOnly: true, SameSite: http.SameSiteLaxMode})
		}
		if c := q.Get("country"); len(c) == 2 && c[0] >= 'A' && c[0] <= 'Z' && c[1] >= 'A' && c[1] <= 'Z' {
			set("palv-country", c, "", 31536000)
			set("palv-country-manual", "1", "", 31536000)
		}
		if c := q.Get("currency"); len(c) == 3 && c[0] >= 'A' && c[0] <= 'Z' && c[1] >= 'A' && c[1] <= 'Z' && c[2] >= 'A' && c[2] <= 'Z' {
			set("palv-currency", c, "", 31536000)
			set("palv-currency-manual", "1", "", 31536000)
		}
		if l := q.Get("lang"); len(l) == 2 {
			for _, allowed := range palvLangs {
				if l == allowed {
					set("palv-lang", l, "", 31536000)
					set("palv-lang-manual", "1", "", 31536000)
				}
			}
		}
		if o := q.Get("optout"); o == "1" {
			set("palv-optout", "1", ".src.promo", 180*86400)
		} else if o == "0" {
			set("palv-optout", "", ".src.promo", -1)
		}
		w.Header().Set("Content-Type", "application/json")
		w.Header().Set("Cache-Control", "no-store")
		_, _ = w.Write([]byte(`{"ok":true}`))
	})
	mux.HandleFunc("GET /humans.txt", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=86400", []byte("/* TEAM */\nSite: src.promo\nContact: contact@palv.org\n\n/* SITE */\nStandards: HTML5, CSS3\nComponents: React, Go, PHP, Typesense, Qdrant, Gorse\nLanguages: en, pt, es, fr, de, it, ja, ko, zh, ar, hi, ru, tr, nl, pl\n"))
	})
	mux.HandleFunc("GET /manifest.webmanifest", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "application/manifest+json; charset=utf-8", "public, max-age=86400", []byte(`{"name":"src.promo","short_name":"SRC","description":"Global deals, compared.","start_url":"/","scope":"/","display":"standalone","background_color":"#000000","theme_color":"#000000","icons":[{"src":"/favicon.svg","type":"image/svg+xml","sizes":"any","purpose":"any"},{"src":"/icon-192.png","type":"image/png","sizes":"192x192","purpose":"any"},{"src":"/icon-512.png","type":"image/png","sizes":"512x512","purpose":"any"}]}`))
	})
	mux.HandleFunc("GET /opensearch.xml", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "application/opensearchdescription+xml; charset=utf-8", "public, max-age=86400", []byte(`<?xml version="1.0" encoding="UTF-8"?><OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/"><ShortName>src.promo</ShortName><Description>Search deals on src.promo</Description><InputEncoding>UTF-8</InputEncoding><Url type="text/html" template="https://src.promo/search?q={searchTerms}"/><Url type="application/json" template="https://src.promo/api/search?q={searchTerms}"/></OpenSearchDescription>`))
	})
	mux.HandleFunc("GET /.well-known/mcp.json", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "application/json; charset=utf-8", "public, max-age=86400", []byte(`{"name":"src.promo","description":"Search src.promo deals, coupons and price history.","endpoint":"https://src.promo/mcp","transport":"json-rpc","tools":["search_offers","hot_deals","list_coupons","offer_history"],"openapi":"https://src.promo/openapi.json","llms":"https://src.promo/llms.txt"}`))
	})
	mux.HandleFunc("GET /.well-known/apple-developer-merchantid-domain-association", func(w http.ResponseWriter, r *http.Request) {
		body, err := brandFS.ReadFile("brand/apple-developer-merchantid-domain-association")
		if err != nil {
			http.NotFound(w, r)
			return
		}
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		w.Header().Set("Cache-Control", "public, max-age=86400")
		_, _ = w.Write(body)
	})
	mux.HandleFunc("GET /.well-known/change-password", func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, "/account", http.StatusFound) })
	registerAgentRoutes(mux, srcURL.String())
	registerTelemetryRoutes(mux)
	mux.HandleFunc("GET /.well-known/security.txt", func(w http.ResponseWriter, r *http.Request) {
		writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=86400", []byte("Contact: mailto:contact@palv.org\nExpires: 2027-12-20T00:00:00.000Z\nPreferred-Languages: en, pt\nCanonical: https://src.promo/.well-known/security.txt\nPolicy: https://src.promo/security\n"))
	})
	srv := &http.Server{
		Addr:              "127.0.0.1:" + port,
		Handler:           securityHeaders(agentLinkHeaders(shopHostDispatch(canonicalSrcHost(markdownNegotiation(srcURL.String(), srcPromoRewrite(videoHostDispatch(mux, srcURL.String()))))))),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       120 * time.Second,
		WriteTimeout:      180 * time.Second,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    64 << 10,
	}
	log.Printf("palv-lp listening on 127.0.0.1:%s", port)
	log.Fatal(srv.ListenAndServe())
}

// canonicalSrcHost: the affiliate site lives only on src.promo
// (Pietro 2026-12-25). Apex/www palv.org redirect there preserving
// path+query; palv subdomains (mail, addon, tools, static...) and
// email are untouched because this handler only sees apex hosts.
func canonicalSrcHost(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		host := strings.ToLower(r.Host)
		// Asia EdgeOne chain arrives with origin Host palv.org; redirecting
		// it to src.promo loops through the Worker (ERR_TOO_MANY_REDIRECTS).
		if r.Header.Get("x-palv-asia-edge") == "1" {
			next.ServeHTTP(w, r)
			return
		}
		if host == "palv.org" || host == "www.palv.org" || host == "www.src.promo" {
			status := http.StatusMovedPermanently
			if r.Method != http.MethodGet && r.Method != http.MethodHead {
				status = http.StatusPermanentRedirect
			}
			http.Redirect(w, r, "https://src.promo"+r.URL.RequestURI(), status)
			return
		}
		next.ServeHTTP(w, r)
	})
}

// srcPromoRewrite: on the src.promo host,
// apex palv.org URLs in documents/feeds (canonical, hreflang, sitemap,
// robots, llms, schema, internal links) become src.promo, and the
// migrated subs (fw/track) plus p.palv.org (ex-fly) follow. Subdomains
// that stay on palv.org (static, tools, clerk, mail...) are untouched.
type captureWriter struct {
	http.ResponseWriter
	status int
	body   bytes.Buffer
}

func (c *captureWriter) WriteHeader(status int) { c.status = status }
func (c *captureWriter) Write(b []byte) (int, error) {
	if c.status == 0 {
		c.status = http.StatusOK
	}
	return c.body.Write(b)
}

func srcPromoRewrite(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		host := strings.ToLower(r.Host)
		if host != "src.promo" && host != "www.src.promo" {
			next.ServeHTTP(w, r)
			return
		}
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			next.ServeHTTP(w, r)
			return
		}
		if r.URL.Path == "/ws" { // WebSocket upgrade needs the raw writer (Hijacker)
			next.ServeHTTP(w, r)
			return
		}
		for _, p := range []string{"/assets/", "/deals-assets/", "/video/", "/emoji/", "/anim/"} {
			if strings.HasPrefix(r.URL.Path, p) {
				next.ServeHTTP(w, r)
				return
			}
		}
		// Identity encoding so the rewrite never edits compressed bytes;
		// Cloudflare re-compresses at the edge.
		r2 := r.Clone(r.Context())
		r2.Header.Del("Accept-Encoding")
		r2.Header.Del("If-None-Match")
		r2.Header.Del("If-Modified-Since")
		cw := &captureWriter{ResponseWriter: w}
		next.ServeHTTP(cw, r2)
		body := cw.body.Bytes()
		ct := cw.Header().Get("Content-Type")
		rewritable := cw.status == http.StatusOK && len(body) <= 16<<20 &&
			(strings.Contains(ct, "text/html") || strings.Contains(ct, "xml") ||
				strings.Contains(ct, "text/plain") || strings.Contains(ct, "application/json") ||
				strings.Contains(ct, "application/gzip"))
		if rewritable && len(body) > 0 {
			gzipped := len(body) > 2 && body[0] == 0x1f && body[1] == 0x8b
			plain := body
			if gzipped {
				zr, err := gzip.NewReader(bytes.NewReader(body))
				if err == nil {
					if dec, err := io.ReadAll(io.LimitReader(zr, 32<<20)); err == nil {
						plain = dec
					}
					zr.Close()
				}
			}
			text := string(plain)
			text = strings.ReplaceAll(text, "https://www.palv.org/", "https://src.promo/")
			text = strings.ReplaceAll(text, "https://palv.org/", "https://src.promo/")
			text = strings.ReplaceAll(text, `https://palv.org"`, `https://src.promo"`)
			text = strings.ReplaceAll(text, "https://palv.org'", "https://src.promo'")
			text = strings.ReplaceAll(text, "https://palv.org<", "https://src.promo<")
			text = strings.ReplaceAll(text, "https://palv.org ", "https://src.promo ")
			text = strings.ReplaceAll(text, "https://palv.org\n", "https://src.promo\n")
			text = strings.ReplaceAll(text, "fly.palv.org", "p.palv.org")
			text = strings.ReplaceAll(text, "fw.palv.org", "fw.src.promo")
			text = strings.ReplaceAll(text, "track.palv.org", "track.src.promo")
			if r.URL.Path == "/llms.txt" || r.URL.Path == "/llms-full.txt" {
				text = strings.ReplaceAll(text, "# palv\n", "# src.promo\n")
				text = strings.ReplaceAll(text, " palv is ", " src.promo is ")
				text = strings.ReplaceAll(text, "earn palv ", "earn src.promo ")
				text = strings.ReplaceAll(text, "tools.palv.org", "")
				if !strings.Contains(text, "## Legal and company") {
					text = strings.TrimRight(text, "\n") + `

## Categories
- Deals: https://src.promo/deals
- Audio: https://src.promo/deals/audio
- Electronics: https://src.promo/deals/electronics
- Gaming: https://src.promo/deals/gaming
- Home: https://src.promo/deals/home
- Beauty: https://src.promo/deals/beauty
- Sports: https://src.promo/deals/sports
- Watches: https://src.promo/deals/watches
- Cameras and drones: https://src.promo/deals/cameras-drones
- Coupons: https://src.promo/coupons
- Travel: https://src.promo/travel
- Flights: https://src.promo/flights
- Hotels: https://src.promo/hotels
- Cars: https://src.promo/cars
- Tours: https://src.promo/tours

## Stores
- Store index: https://src.promo/stores
- Store pages: https://src.promo/stores/{store}
- Store API: https://src.promo/api/stores and https://src.promo/api/store/{store}

## API details
- OpenAPI: https://src.promo/openapi.json
- MCP: https://src.promo/mcp (JSON-RPC 2.0; search_offers, hot_deals, list_coupons, offer_history)
- Search offers: GET https://src.promo/api/search?q={query}&limit={limit}
- Hot deals: GET https://src.promo/api/hot?limit={limit}&ship_country={ISO2}
- Recommendations: GET https://src.promo/api/recommendations?limit={limit}&ship_country={ISO2}
- Offer: GET https://src.promo/api/offer/{id}
- Similar offers: GET https://src.promo/api/offer/{id}/similar
- Price history: GET https://src.promo/api/offer/{id}/history
- Categories: GET https://src.promo/api/categories
- Home categories: GET https://src.promo/api/home-categories?ship_country={ISO2}
- Coupons: GET https://src.promo/api/coupons
- Locale: GET https://src.promo/api/locale
- Public rate limit: 120 requests/minute/IP. Do not crawl account, affiliate redirect, event, postback or visual-search endpoints.

## Legal and company
- About: https://src.promo/about
- Contact: https://src.promo/contact
- Affiliate disclosure: https://src.promo/disclosure
- Advertising: https://src.promo/advertising
- Privacy: https://src.promo/privacy
- Terms: https://src.promo/terms
- Cookies: https://src.promo/cookies
- Returns: https://src.promo/returns
- Shipping and tracking: https://src.promo/shipping
- Refunds, cancellations and returns: https://src.promo/refunds
- Warranty: https://src.promo/warranty
- SRC Selected policy: https://src.promo/selected
- DMCA: https://src.promo/dmca
- AdChoices: https://src.promo/ad-choices
- Privacy Choices: https://src.promo/privacy-choices
- Accessibility: https://src.promo/accessibility
- Sustainability: https://src.promo/sustainability
- Security: https://src.promo/security
- Credits: https://src.promo/credits
- Technologies: https://src.promo/technologies
- Trademarks: https://src.promo/trademarks

## Crawling notes
- Index public home, deals, categories, stores, offers, coupons, travel and legal pages.
- Do not index /account, /search, /visual, /visual-search, /go, /r/, /mcp or sensitive /api/ endpoints.
- Prices, stock, shipping, taxes and final terms are confirmed at the partner store before payment.
`
				}
			}
			if r.URL.Path == "/ads.txt" && !strings.Contains(text, "pub-3004687625185855") {
				text = strings.TrimRight(text, "\n") + "\n\n# Google Ad Manager src.promo\ngoogle.com, pub-3004687625185855, DIRECT, f08c47fec0942fa0\n"
			}
			if gzipped {
				var buf bytes.Buffer
				zw, _ := gzip.NewWriterLevel(&buf, gzip.DefaultCompression)
				_, _ = zw.Write([]byte(text))
				_ = zw.Close()
				body = buf.Bytes()
			} else {
				body = []byte(text)
			}
			cw.Header().Del("ETag")
			cw.Header().Set("Content-Length", strconv.Itoa(len(body)))
			addVary(cw.Header(), "Host")
		}
		if loc := cw.Header().Get("Location"); strings.HasPrefix(loc, "https://palv.org/") || loc == "https://palv.org" {
			cw.Header().Set("Location", "https://src.promo"+strings.TrimPrefix(strings.TrimPrefix(loc, "https://palv.org"), ""))
		}
		if cw.status == 0 {
			cw.status = http.StatusOK
		}
		w.WriteHeader(cw.status)
		if r.Method != http.MethodHead {
			_, _ = w.Write(body)
		}
	})
}

// isOfferPagePath reports whether path is a deals offer page, with or
// without a language prefix (/offer/... or /pt/offer/...). Those are
// the only pages that mount the Whop Elements checkout iframe.
func isOfferPagePath(path string) bool {
	if strings.HasPrefix(path, "/offer/") {
		return true
	}
	for _, lang := range palvLangs {
		if lang != "en" && strings.HasPrefix(path, "/"+lang+"/offer/") {
			return true
		}
	}
	return false
}

// securityHeaders lives in csp.go (nonce + strict-dynamic CSP, SRI).

// videoHostDispatch: v.palv.org serves only MediaFlow HLS paths
// /{offerId}/playlist.m3u8|segment.mp4|init.mp4 (plus robots.txt);
// everything else on that host is 404, never a duplicate of the site.
// A mux pattern /{id}/{file} would conflict with /go/ etc., so the
// host dispatch runs before the mux and sets the path values the
// video handler reads.
func videoHostDispatch(next http.Handler, srcBase string) http.Handler {
	video := videoHandler(srcBase)
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !strings.EqualFold(r.Host, "v.palv.org") {
			next.ServeHTTP(w, r)
			return
		}
		if r.URL.Path == "/robots.txt" {
			writeCachedText(w, r, "text/plain; charset=utf-8", "public, max-age=3600", []byte("User-agent: *\nAllow: /\n"))
			return
		}
		parts := strings.Split(strings.Trim(r.URL.Path, "/"), "/")
		if len(parts) != 2 || (r.Method != "GET" && r.Method != "HEAD" && r.Method != "OPTIONS") {
			http.NotFound(w, r)
			return
		}
		r2 := r.Clone(r.Context())
		r2.SetPathValue("id", parts[0])
		r2.SetPathValue("file", parts[1])
		video(w, r2)
	})
}
