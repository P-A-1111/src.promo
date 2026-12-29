package main

// CSP + SRI hardening (Mozilla Observatory was grade B: SRI -5 and
// CSP unsafe-inline / unsafe-eval / broad https: in script-src).
//
// script-src is now nonce + 'strict-dynamic': every script tag we
// serve gets a per-response nonce, and scripts those trusted scripts
// insert dynamically (Clerk, Lkz/AdSense loaders, Whop pixel,
// GetYourGuide, Cap widget, quicklink) inherit trust, so ads,
// checkout and login keep working without 'unsafe-inline',
// 'unsafe-eval', data: or a broad https: source. object-src stays
// 'none'. Inline event handlers we used to emit (img onerror
// fallback, async-CSS onload) are rewritten to data attributes and
// handled by one nonce'd capture listener injected at the top of
// <head>, because inline handlers are blocked without unsafe-inline.
//
// SRI: script/style/modulepreload tags pointing at our own
// static.palv.org assets get a sha384 integrity computed from the
// embedded copy of the same file, and the pinned CDN scripts we
// insert from inline code (quicklink, flying-pages) plus the Cap
// prefetch get pinned integrity values. Loaders whose bytes change
// per request/instance (Clerk per-instance bundles, Lkz, AdSense,
// Whop pixel) cannot carry SRI; strict-dynamic is their gate.

import (
	"bytes"
	"compress/gzip"
	"crypto/rand"
	"crypto/sha512"
	"encoding/base64"
	"io"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"sync"
)

func cspNonce() string {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		// rand.Read failing is effectively impossible; a fixed nonce
		// would be worse than none, so fall back to a long constant
		// only as a last resort to keep the page functional.
		return "palv-fallback-nonce"
	}
	return base64.RawURLEncoding.EncodeToString(b[:])
}

func cspHeader(nonce string) string {
	return "default-src 'self'; " +
		"script-src 'nonce-" + nonce + "' 'strict-dynamic' 'wasm-unsafe-eval' blob:; " +
		"style-src 'self' https: 'unsafe-inline'; " +
		"img-src 'self' https: data: blob:; " +
		"media-src 'self' https: data: blob:; " +
		"font-src 'self' https: data:; " +
		"connect-src 'self' https: wss: blob: data:; " +
		"frame-src 'self' https: blob:; " +
		"worker-src 'self' blob:; " +
		"manifest-src 'self'; object-src 'none'; base-uri 'self'; " +
		"form-action 'self' https:; frame-ancestors 'self'; " +
		"upgrade-insecure-requests"
}

var (
	scriptTagRe   = regexp.MustCompile(`<script([\s>])`)
	imgOnerrorRe  = regexp.MustCompile(` onerror="[^"]*image-error[^"]*"`)
	asyncCSSRe    = regexp.MustCompile(` onload="this\.onload=null;this\.rel='stylesheet';window\.__palvCss=1"`)
	headOpenRe    = regexp.MustCompile(`<head[^>]*>`)
	tagRe         = regexp.MustCompile(`<(?:script|link)\b[^>]*>`)
	staticAssetRe = regexp.MustCompile(`https://static\.palv\.org/(deals-assets|assets)/([A-Za-z0-9][A-Za-z0-9._-]{0,200})`)
)

var sriCache sync.Map // asset path -> integrity string ("" if unknown)

func sriForStaticAsset(dir, name string) string {
	key := dir + "/" + name
	if v, ok := sriCache.Load(key); ok {
		return v.(string)
	}
	var body []byte
	var err error
	if dir == "deals-assets" {
		body, err = dealsAssetsFS.ReadFile("dist-deals/deals-assets/" + name)
	} else {
		body, err = assetsFS.ReadFile("dist/assets/" + name)
	}
	integrity := ""
	if err == nil {
		sum := sha512.Sum384(body)
		integrity = "sha384-" + base64.StdEncoding.EncodeToString(sum[:])
	}
	sriCache.Store(key, integrity)
	return integrity
}

// Pinned CDN scripts inserted by our inline loaders. Hashes computed
// 2026-12-28 from the exact pinned files.
const (
	quicklinkSRI   = "sha384-aD7FsuQkS1ohgFKY41fJfeA+Wd/QRNnrOd9Bs58K3FzKdJJv8yPnYU8Tnp5z1agS"
	flyingPagesSRI = "sha384-S7rBKnJRE3uk4KzoCvcd4B+ygqH4Rb6AoCgkrw2CoVPSirnwZu5KtZnM0Q0/P5RT"
	capWidgetSRI   = "sha384-rUhgADsCWGL/OZbESx5emY1HFSQQ0XjeitUhXJi7xgRGT5u0tKKQ3jaxc3Lnfwq8"
)

func rewriteHTMLForCSP(html, nonce string) string {
	// Inline handlers -> data attributes + capture listener below.
	html = imgOnerrorRe.ReplaceAllString(html, ` data-img-fallback="1"`)
	html = asyncCSSRe.ReplaceAllString(html, ``)
	// SRI + pinning for the CDN scripts our inline code inserts.
	html = strings.Replace(html,
		`q.src="https://unpkg.com/quicklink@2.3.0/dist/quicklink.umd.js"`,
		`q.src="https://unpkg.com/quicklink@2.3.0/dist/quicklink.umd.js";q.integrity="`+quicklinkSRI+`";q.crossOrigin="anonymous"`, 1)
	html = strings.Replace(html,
		`f.src="https://cdn.jsdelivr.net/npm/flying-pages@2/flying-pages.min.js"`,
		`f.src="https://cdn.jsdelivr.net/npm/flying-pages@2.0.6/flying-pages.min.js";f.integrity="`+flyingPagesSRI+`";f.crossOrigin="anonymous"`, 1)
	html = strings.Replace(html,
		`<link rel="prefetch" as="script" href="https://cdn.jsdelivr.net/npm/cap-widget@0.1.69">`,
		`<link rel="prefetch" as="script" crossorigin integrity="`+capWidgetSRI+`" href="https://cdn.jsdelivr.net/npm/cap-widget@0.1.69">`, 1)
	// SRI on our own static script/style/modulepreload tags.
	html = tagRe.ReplaceAllStringFunc(html, func(tag string) string {
		if strings.Contains(tag, "integrity=") {
			return tag
		}
		m := staticAssetRe.FindStringSubmatch(tag)
		if m == nil {
			return tag
		}
		isScript := strings.HasPrefix(tag, "<script")
		isStyle := strings.Contains(tag, `rel="stylesheet"`) ||
			strings.Contains(tag, `rel="modulepreload"`) ||
			(strings.Contains(tag, `rel="preload"`) && strings.Contains(tag, `as="style"`))
		if !isScript && !isStyle {
			return tag
		}
		integrity := sriForStaticAsset(m[1], m[2])
		if integrity == "" {
			return tag
		}
		return strings.TrimSuffix(tag, ">") + ` integrity="` + integrity + `">`
	})
	// Nonce every script tag we serve.
	html = scriptTagRe.ReplaceAllString(html, `<script nonce="`+nonce+`"$1`)
	// Capture listener for the rewritten inline handlers, registered
	// before any body img or the async-CSS link can fire.
	// Cap widget instrumentation runs in a srcdoc iframe that inherits
	// this CSP; without the nonce its inline script is blocked and the
	// widget shows "Blocked by this site" (prova navegador 2026-12-28).
	// The widget reads window.CAP_SCRIPT_NONCE and stamps it on the
	// srcdoc script, so publish the per-response nonce before anything.
	listener := `<script nonce="` + nonce + `">` +
		`window.CAP_SCRIPT_NONCE="` + nonce + `";window.CAP_CSS_NONCE="` + nonce + `";` +
		`document.addEventListener('error',function(e){var t=e.target;` +
		`if(t&&t.tagName==='IMG'&&t.dataset&&t.dataset.imgFallback&&!t.dataset.imgErr){` +
		`t.dataset.imgErr='1';t.removeAttribute('srcset');` +
		`t.src='https://static.palv.org/shop/image-error.webp';` +
		`t.style.objectFit='contain';t.style.padding='16%';t.style.boxSizing='border-box'}},true);` +
		`document.addEventListener('load',function(e){var t=e.target;` +
		`if(t&&t.tagName==='LINK'&&t.hasAttribute&&t.hasAttribute('data-async-css')){` +
		`t.rel='stylesheet';window.__palvCss=1}},true);</script>`
	if loc := headOpenRe.FindStringIndex(html); loc != nil {
		html = html[:loc[1]] + listener + html[loc[1]:]
	}
	return html
}

func securityHeaders(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if len(r.URL.RequestURI()) > 16384 {
			http.Error(w, "uri too long", http.StatusRequestURITooLong)
			return
		}
		nonce := cspNonce()
		h := w.Header()
		h.Set("Content-Security-Policy", cspHeader(nonce))
		h.Set("X-Frame-Options", "SAMEORIGIN")
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("X-XSS-Protection", "0")
		// No COEP on offer pages: the floating Whop Elements checkout
		// mounts a cdn.whop.com iframe there, and COEP credentialless
		// strips its credentials/storage, leaving the modal blank.
		if !isOfferPagePath(r.URL.Path) {
			h.Set("Cross-Origin-Embedder-Policy", "credentialless")
		}
		h.Set("Referrer-Policy", "strict-origin-when-cross-origin")
		h.Set("Permissions-Policy", "camera=(), microphone=(), geolocation=(), payment=(self \"https://cdn.whop.com\" \"https://whop.com\"), usb=(), serial=(), hid=(), bluetooth=(), interest-cohort=(), browsing-topics=()")
		h.Set("X-Permitted-Cross-Domain-Policies", "none")
		h.Set("Cross-Origin-Opener-Policy", "same-origin-allow-popups")
		h.Set("Cross-Origin-Resource-Policy", "cross-origin")
		h.Set("Strict-Transport-Security", "max-age=31536000; includeSubDomains; preload")

		// Buffer HTML page responses so script tags can carry the
		// nonce matching the CSP header. Everything else (API, WS,
		// assets, video, sitemaps) streams through untouched.
		bufferable := (r.Method == http.MethodGet || r.Method == http.MethodHead) &&
			r.URL.Path != "/ws" &&
			!strings.HasPrefix(r.URL.Path, "/api/") &&
			!strings.HasPrefix(r.URL.Path, "/assets/") &&
			!strings.HasPrefix(r.URL.Path, "/deals-assets/") &&
			!strings.HasPrefix(r.URL.Path, "/video/") &&
			!strings.HasPrefix(r.URL.Path, "/emoji/") &&
			!strings.HasPrefix(r.URL.Path, "/anim/") &&
			!strings.HasSuffix(r.URL.Path, ".xml") &&
			!strings.HasSuffix(r.URL.Path, ".xml.gz") &&
			!strings.HasSuffix(r.URL.Path, ".txt") &&
			!strings.HasSuffix(r.URL.Path, ".json")
		if !bufferable {
			next.ServeHTTP(w, r)
			return
		}
		cw := &captureWriter{ResponseWriter: w}
		next.ServeHTTP(cw, r)
		body := cw.body.Bytes()
		status := cw.status
		if status == 0 {
			status = http.StatusOK
		}
		ct := cw.Header().Get("Content-Type")
		if strings.Contains(ct, "text/html") && len(body) > 0 && len(body) <= 16<<20 {
			plain := body
			gzipped := strings.Contains(cw.Header().Get("Content-Encoding"), "gzip") &&
				len(body) > 2 && body[0] == 0x1f && body[1] == 0x8b
			if gzipped {
				if zr, err := gzip.NewReader(bytes.NewReader(body)); err == nil {
					if dec, err := io.ReadAll(io.LimitReader(zr, 32<<20)); err == nil {
						plain = dec
					} else {
						gzipped = false
					}
					zr.Close()
				} else {
					gzipped = false
				}
			}
			rewritten := []byte(rewriteHTMLForCSP(string(plain), nonce))
			if gzipped {
				var buf bytes.Buffer
				zw, _ := gzip.NewWriterLevel(&buf, gzip.DefaultCompression)
				_, _ = zw.Write(rewritten)
				_ = zw.Close()
				body = buf.Bytes()
			} else {
				body = rewritten
			}
			// Body changed (nonce): cached validators no longer apply.
			cw.Header().Del("ETag")
			cw.Header().Set("Content-Length", strconv.Itoa(len(body)))
		}
		w.WriteHeader(status)
		if r.Method != http.MethodHead && len(body) > 0 {
			_, _ = w.Write(body)
		}
	})
}
