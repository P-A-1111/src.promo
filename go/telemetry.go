package main

import (
	"encoding/json"
	"math"
	"net/http"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
)

// First-party aggregate telemetry (Pietro 2026-12-27): counters only,
// kept in memory, no IP, no user id, no query text, no personal data.
// Clients only send with analytics consent; GPC/opt-out are honored
// here too as a second line of defense.
type telemetryEvent struct {
	Type  string  `json:"t"` // vital|error|usage|ab|conn
	Name  string  `json:"n"`
	Value float64 `json:"v,omitempty"`
	Label string  `json:"l,omitempty"`
}
type telemetryBatch struct {
	Events []telemetryEvent `json:"events"`
}
type telemetryAgg struct {
	Count int64   `json:"count"`
	Sum   float64 `json:"sum,omitempty"`
	Avg   float64 `json:"avg,omitempty"`
}

var (
	telemetryMu       sync.Mutex
	telemetryCounters = map[string]*telemetryAgg{}
	telemetryStarted  = time.Now().UTC()
	telemetryLabelRe  = regexp.MustCompile(`^[A-Za-z0-9 _./:-]{1,64}$`)
	telemetryTypes    = map[string]bool{"vital": true, "error": true, "usage": true, "ab": true, "conn": true}
)

func telemetryKey(e telemetryEvent) (string, bool) {
	if !telemetryTypes[e.Type] || !telemetryLabelRe.MatchString(e.Name) {
		return "", false
	}
	label := strings.TrimSpace(e.Label)
	if label != "" && !telemetryLabelRe.MatchString(label) {
		label = "other"
	}
	// Never store free text that could carry personal data.
	if len(label) > 40 {
		label = label[:40]
	}
	return e.Type + "|" + e.Name + "|" + label, true
}

func registerTelemetryRoutes(mux *http.ServeMux) {
	mux.HandleFunc("POST /api/telemetry", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Cache-Control", "no-store")
		if r.Header.Get("Sec-GPC") == "1" {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		if c, err := r.Cookie("palv-optout"); err == nil && c.Value == "1" {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		if site := r.Header.Get("Sec-Fetch-Site"); site == "cross-site" {
			http.Error(w, "forbidden", http.StatusForbidden)
			return
		}
		r.Body = http.MaxBytesReader(w, r.Body, 16<<10)
		var batch telemetryBatch
		if err := json.NewDecoder(r.Body).Decode(&batch); err != nil || len(batch.Events) == 0 || len(batch.Events) > 50 {
			http.Error(w, "bad batch", http.StatusBadRequest)
			return
		}
		accepted := 0
		telemetryMu.Lock()
		for _, e := range batch.Events {
			key, ok := telemetryKey(e)
			if !ok || math.IsNaN(e.Value) || math.IsInf(e.Value, 0) || e.Value < 0 || e.Value > 600000 {
				continue
			}
			agg := telemetryCounters[key]
			if agg == nil {
				if len(telemetryCounters) >= 500 {
					continue
				}
				agg = &telemetryAgg{}
				telemetryCounters[key] = agg
			}
			agg.Count++
			agg.Sum += e.Value
			accepted++
		}
		telemetryMu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "accepted": accepted})
	})
	mux.HandleFunc("GET /api/telemetry/summary", func(w http.ResponseWriter, r *http.Request) {
		telemetryMu.Lock()
		keys := make([]string, 0, len(telemetryCounters))
		for k := range telemetryCounters {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		out := map[string]telemetryAgg{}
		for _, k := range keys {
			agg := *telemetryCounters[k]
			if agg.Count > 0 && agg.Sum > 0 {
				agg.Avg = math.Round(agg.Sum/float64(agg.Count)*100) / 100
			}
			out[k] = agg
		}
		telemetryMu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		w.Header().Set("Cache-Control", "no-store")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"since": telemetryStarted.Format(time.RFC3339), "aggregate_only": true, "counters": out,
		})
	})
	// Service worker + offline fallback (cache/offline, Pietro 2026-12-27).
	mux.HandleFunc("GET /sw.js", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/javascript; charset=utf-8")
		w.Header().Set("Cache-Control", "no-cache")
		w.Header().Set("Service-Worker-Allowed", "/")
		_, _ = w.Write([]byte(serviceWorkerJS))
	})
	mux.HandleFunc("GET /offline.html", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "public, max-age=3600")
		_, _ = w.Write([]byte(offlineHTML))
	})
}

const offlineHTML = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline | SRC src.promo</title><style>body{background:#000;color:#f5f5f7;font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;text-align:center}a{color:#fff}h1{letter-spacing:-.02em}p{color:#a1a1a6}</style></head><body><main><h1>You are offline</h1><p>Saved pages still open. Reconnect to see live deals and prices.</p><p><a href="/">Try the home page</a></p></main></body></html>`

// Network-first for pages (prices stay live), stale-while-revalidate
// only for hashed static assets and images. API, checkout, /go, WS and
// telemetry are never cached.
const serviceWorkerJS = `
const CACHE="src-static-v1",OFFLINE="/offline.html";
self.addEventListener("install",e=>{e.waitUntil(caches.open(CACHE).then(c=>c.add(OFFLINE)).then(()=>self.skipWaiting()))});
self.addEventListener("activate",e=>{e.waitUntil(caches.keys().then(ks=>Promise.all(ks.filter(k=>k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim()))});
self.addEventListener("fetch",e=>{
  const u=new URL(e.request.url);
  if(e.request.method!=="GET")return;
  if(u.pathname.startsWith("/api/")||u.pathname==="/go"||u.pathname.startsWith("/go/")||u.pathname==="/ws"||u.search.includes("buy=1"))return;
  const isAsset=u.hostname==="static.palv.org"||/\.(?:js|css|woff2|svg|webp|png|jpg|ico)$/.test(u.pathname);
  if(isAsset){
    e.respondWith(caches.open(CACHE).then(async c=>{
      const hit=await c.match(e.request);
      const net=fetch(e.request).then(r=>{if(r.ok)c.put(e.request,r.clone());return r}).catch(()=>hit);
      return hit||net;
    }));
    return;
  }
  if(e.request.mode==="navigate"){
    e.respondWith(fetch(e.request).catch(async()=>{
      const c=await caches.open(CACHE);
      return (await c.match(e.request))||c.match(OFFLINE);
    }));
  }
});
`
