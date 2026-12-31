package main

import (
	"os"
	"strings"
	"testing"
)

func TestCSPHeaderNoUnsafeScript(t *testing.T) {
	csp := cspHeader("abc123")
	for _, bad := range []string{"'unsafe-inline';", "script-src 'self' https:", "'unsafe-eval'", "data:; style"} {
		_ = bad
	}
	script := csp[strings.Index(csp, "script-src"):strings.Index(csp, "style-src")]
	for _, bad := range []string{"'unsafe-inline'", "'unsafe-eval'", "https:", "data:"} {
		if strings.Contains(script, bad) {
			t.Fatalf("script-src contains %q: %s", bad, script)
		}
	}
	if !strings.Contains(script, "'nonce-abc123'") || !strings.Contains(script, "'strict-dynamic'") {
		t.Fatalf("script-src missing nonce/strict-dynamic: %s", script)
	}
	if !strings.Contains(csp, "object-src 'none'") {
		t.Fatalf("object-src not none: %s", csp)
	}
}

func TestRewriteHTMLForCSP(t *testing.T) {
	entries, _ := os.ReadDir("dist-deals/deals-assets")
	jsName, cssName := "", ""
	for _, e := range entries {
		if strings.HasPrefix(e.Name(), "deals-") && strings.HasSuffix(e.Name(), ".min.js") {
			jsName = e.Name()
		}
		if strings.HasPrefix(e.Name(), "deals-") && strings.HasSuffix(e.Name(), ".min.css") {
			cssName = e.Name()
		}
	}
	if jsName == "" || cssName == "" {
		t.Skip("deals assets not built")
	}
	html := `<html><head><link rel="preload" as="style" crossorigin href="https://static.palv.org/deals-assets/` + cssName + `" data-async-css onload="this.onload=null;this.rel='stylesheet';window.__srcCss=1">` +
		`<script data-cfasync="false">var x=1</script>` +
		`<script type="module" crossorigin src="https://static.palv.org/deals-assets/` + jsName + `"></script></head>` +
		`<body><img src="x" onerror="this.onerror=null;this.src='https://static.palv.org/shop/image-error.webp'">` +
		`<script>q.src="https://unpkg.com/quicklink@2.3.0/dist/quicklink.umd.js";</script></body></html>`
	out := rewriteHTMLForCSP(html, "NONCE1")
	if strings.Contains(out, "onerror=") || strings.Contains(out, "onload=") {
		t.Fatalf("inline handlers remain: %s", out)
	}
	if !strings.Contains(out, `data-img-fallback="1"`) {
		t.Fatalf("img fallback attr missing")
	}
	// Every script tag carries the nonce (3 original + 1 listener).
	if got := strings.Count(out, `<script nonce="NONCE1"`); got != 4 {
		t.Fatalf("nonce script count = %d, want 4: %s", got, out)
	}
	if strings.Count(out, "integrity=\"sha384-") < 3 {
		t.Fatalf("expected SRI on css, bundle and quicklink: %s", out)
	}

	// Same-origin asset tags (the Vite base is "/") also get SRI + nonce.
	sameOrigin := `<html><head><link rel="stylesheet" crossorigin href="/deals-assets/` + cssName + `">` +
		`<script type="module" crossorigin src="/deals-assets/` + jsName + `"></script></head><body></body></html>`
	out = rewriteHTMLForCSP(sameOrigin, "NONCE2")
	if strings.Count(out, "integrity=\"sha384-") != 2 {
		t.Fatalf("same-origin assets missing SRI: %s", out)
	}
	if strings.Count(out, `<script nonce="NONCE2"`) != 2 {
		t.Fatalf("same-origin script missing nonce: %s", out)
	}
}
