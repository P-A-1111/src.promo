package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// Agent Readiness (Pietro 2026-12-27): discovery surfaces for AI agents.
// Everything declared here is real: public catalog API needs no auth,
// account auth is Clerk at clerk.src.promo, MCP endpoint is /mcp.

const agentSkillMD = "# Search src.promo deals\n\nUse GET https://src.promo/.well-known/search?q={query} for markdown results, GET https://src.promo/api/search?q={query} for JSON, or the MCP endpoint https://src.promo/mcp (tools: search_offers, hot_deals, list_coupons, offer_history). Prices and availability are confirmed at the store; SRC Selected products check out on src.promo.\n"

func agentJSON(w http.ResponseWriter, r *http.Request, ct, body string) {
	w.Header().Set("Access-Control-Allow-Origin", "*")
	writeCachedText(w, r, ct, "public, max-age=3600", []byte(body))
}

// Link headers (RFC 8288) on HTML responses for agent discovery.
func agentLinkHeaders(next http.Handler) http.Handler {
	link := `</.well-known/api-catalog>; rel="api-catalog", </.well-known/ai-catalog.json>; rel="ai-catalog", </llms.txt>; rel="service-doc"; type="text/plain", </openapi.json>; rel="service-desc"; type="application/json", </.well-known/search>; rel="search"; type="text/markdown", </sitemap.xml>; rel="sitemap"; type="application/xml"`
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodGet && !strings.HasPrefix(r.URL.Path, "/api/") {
			w.Header().Add("Link", link)
		}
		next.ServeHTTP(w, r)
	})
}

type agentOffer struct {
	ID       int     `json:"id"`
	Title    string  `json:"title"`
	Merchant string  `json:"merchant"`
	Price    float64 `json:"price"`
	OldPrice float64 `json:"old_price"`
	Discount int     `json:"discount_percent"`
}

func fetchAgentOffers(srcBase, path string) []agentOffer {
	req, err := http.NewRequest("GET", srcBase+path, nil)
	if err != nil {
		return nil
	}
	req.Host = "palv.org"
	resp, err := internalHTTPClient(12 * time.Second).Do(req)
	if err != nil {
		return nil
	}
	defer resp.Body.Close()
	var payload struct {
		Offers []agentOffer `json:"offers"`
	}
	if json.NewDecoder(io.LimitReader(resp.Body, 4<<20)).Decode(&payload) != nil {
		return nil
	}
	return payload.Offers
}

func offersMarkdown(offers []agentOffer, limit int) string {
	var b strings.Builder
	for i, o := range offers {
		if i >= limit {
			break
		}
		fmt.Fprintf(&b, "- [%s](https://src.promo/offer/%d) — %s, %.2f", o.Title, o.ID, o.Merchant, o.Price)
		if o.OldPrice > o.Price {
			fmt.Fprintf(&b, " (was %.2f, -%d%%)", o.OldPrice, o.Discount)
		}
		b.WriteString("\n")
	}
	if len(offers) == 0 {
		b.WriteString("No offers found.\n")
	}
	return b.String()
}

const agentFrontMatter = "---\nagent:\n  endpoint: \"https://src.promo/.well-known/search?q={query}\"\n  instructions: \"Search deals with GET /.well-known/search?q={query} (markdown) or /api/search?q={query} (JSON). MCP at https://src.promo/mcp.\"\n  method: \"GET\"\n  documentation: \"https://src.promo/llms.txt\"\n---\n\n"

// Markdown negotiation: Accept: text/markdown on page URLs returns a
// machine-readable representation; browsers keep getting HTML.
func markdownNegotiation(srcBase string, next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet || !strings.Contains(r.Header.Get("Accept"), "text/markdown") ||
			strings.HasPrefix(r.URL.Path, "/api/") || strings.HasPrefix(r.URL.Path, "/.well-known/") ||
			strings.Contains(r.URL.Path, ".") {
			next.ServeHTTP(w, r)
			return
		}
		w.Header().Set("Content-Type", "text/markdown; charset=utf-8")
		w.Header().Set("Vary", "Accept")
		w.Header().Set("Cache-Control", "public, max-age=300")
		w.Header().Set("Access-Control-Allow-Origin", "*")
		var b strings.Builder
		b.WriteString(agentFrontMatter)
		if q := r.URL.Query().Get("q"); q != "" || r.URL.Path == "/search" {
			fmt.Fprintf(&b, "# Search results for: %s\n\n", q)
			b.WriteString(offersMarkdown(fetchAgentOffers(srcBase, "/api/search?q="+url.QueryEscape(q)), 24))
		} else {
			b.WriteString("# src.promo — hot deals\n\nGlobal deals compared across stores. Prices confirmed at the store. Search: https://src.promo/.well-known/search?q={query}\n\n## Hot deals\n\n")
			b.WriteString(offersMarkdown(fetchAgentOffers(srcBase, "/api/hot"), 24))
		}
		_, _ = w.Write([]byte(b.String()))
	})
}

func registerAgentRoutes(mux *http.ServeMux, srcBase string) {
	mux.HandleFunc("GET /.well-known/search", func(w http.ResponseWriter, r *http.Request) {
		q := r.URL.Query().Get("q")
		w.Header().Set("Content-Type", "text/markdown; charset=utf-8")
		w.Header().Set("Accept-Query", "q")
		w.Header().Set("Cache-Control", "public, max-age=300")
		w.Header().Set("Access-Control-Allow-Origin", "*")
		body := agentFrontMatter + "# Search results for: " + q + "\n\n" +
			offersMarkdown(fetchAgentOffers(srcBase, "/api/search?q="+url.QueryEscape(q)), 24)
		_, _ = w.Write([]byte(body))
	})
	mux.HandleFunc("GET /.well-known/api-catalog", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/linkset+json; charset=utf-8", `{"linkset":[{"anchor":"https://src.promo/api/","service-desc":[{"href":"https://src.promo/openapi.json","type":"application/json"}],"service-doc":[{"href":"https://src.promo/llms.txt","type":"text/plain"}],"status":[{"href":"https://src.promo/healthz","type":"text/plain"}]},{"anchor":"https://src.promo/mcp","service-desc":[{"href":"https://src.promo/.well-known/mcp.json","type":"application/json"}],"service-doc":[{"href":"https://src.promo/llms.txt","type":"text/plain"}]}]}`)
	})
	oauthDoc := `{"issuer":"https://clerk.src.promo","authorization_endpoint":"https://clerk.src.promo/oauth/authorize","token_endpoint":"https://clerk.src.promo/oauth/token","revocation_endpoint":"https://clerk.src.promo/oauth/token/revoke","introspection_endpoint":"https://clerk.src.promo/oauth/token_info","userinfo_endpoint":"https://clerk.src.promo/oauth/userinfo","device_authorization_endpoint":"https://clerk.src.promo/oauth/device_authorization","jwks_uri":"https://clerk.src.promo/.well-known/jwks.json","scopes_supported":["openid","offline_access","email","profile"],"response_types_supported":["code"],"grant_types_supported":["authorization_code","refresh_token","urn:ietf:params:oauth:grant-type:device_code"],"poppy_domains":["src.promo"],"agent_auth":{"register_uri":"https://src.promo/auth.md","identity_types_supported":["oauth"],"credential_types_supported":["oauth_access_token"]}}`
	mux.HandleFunc("GET /.well-known/openid-configuration", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", oauthDoc)
	})
	mux.HandleFunc("GET /.well-known/oauth-authorization-server", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", oauthDoc)
	})
	mux.HandleFunc("GET /.well-known/oauth-protected-resource", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", `{"resource":"https://src.promo","authorization_servers":["https://clerk.src.promo"],"scopes_supported":["openid","email","profile"],"bearer_methods_supported":["header"],"resource_documentation":"https://src.promo/auth.md"}`)
	})
	mux.HandleFunc("GET /.well-known/oauth-protected-resource/mcp", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", `{"resource":"https://src.promo/mcp","authorization_servers":["https://clerk.src.promo"],"scopes_supported":["openid","email","profile"],"bearer_methods_supported":["header"],"resource_documentation":"https://src.promo/auth.md"}`)
	})
	mux.HandleFunc("GET /auth.md", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "text/markdown; charset=utf-8", "# src.promo agent access\n\nThe public catalog needs no registration or token: search at https://src.promo/.well-known/search?q={query}, JSON at https://src.promo/api/search?q={query}, MCP at https://src.promo/mcp, docs at https://src.promo/llms.txt.\n\nAccount features (favorites, alerts, orders) use Clerk OAuth: issuer https://clerk.src.promo, discovery at https://src.promo/.well-known/oauth-authorization-server, protected resource metadata at https://src.promo/.well-known/oauth-protected-resource, MCP resource metadata at https://src.promo/.well-known/oauth-protected-resource/mcp (resource https://src.promo/mcp). AgentID sign-in is enabled through Clerk. Register a user account at https://src.promo/signup. Revoke tokens at https://clerk.src.promo/oauth/token/revoke.\n\nRestrictions: agents may search and compare freely, must respect 429/Retry-After, must not complete purchases or checkout without human confirmation, and must not access account data without the user's OAuth token.\n")
	})
	mux.HandleFunc("GET /.well-known/agent-card.json", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", `{"name":"src.promo","version":"1.0.0","description":"Search and compare global deals, coupons and SRC Selected products.","supportedInterfaces":[{"url":"https://src.promo/mcp","transport":"json-rpc"},{"url":"https://src.promo/.well-known/search","transport":"https"}],"capabilities":{"streaming":false,"pushNotifications":false},"skills":[{"id":"search_offers","name":"Search offers","description":"Search deals by keyword with price and discount."},{"id":"hot_deals","name":"Hot deals","description":"Current hottest deals."},{"id":"list_coupons","name":"List coupons","description":"Active store coupons."},{"id":"offer_history","name":"Offer history","description":"Price history for an offer."}]}`)
	})
	mux.HandleFunc("GET /agent-skills/search-deals.md", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "text/markdown; charset=utf-8", agentSkillMD)
	})
	mux.HandleFunc("GET /.well-known/agent-skills/index.json", func(w http.ResponseWriter, r *http.Request) {
		sum := sha256.Sum256([]byte(agentSkillMD))
		agentJSON(w, r, "application/json; charset=utf-8", fmt.Sprintf(`{"$schema":"https://agentskills.io/schema/index/v0.2.0.json","skills":[{"name":"search-deals","type":"skill-md","description":"Search src.promo deals via markdown search, JSON API or MCP.","url":"https://src.promo/agent-skills/search-deals.md","sha256":"%s"}]}`, hex.EncodeToString(sum[:])))
	})
	mux.HandleFunc("GET /.well-known/skills/index.json", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/.well-known/agent-skills/index.json", http.StatusMovedPermanently)
	})
	mux.HandleFunc("GET /.well-known/ai-catalog.json", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", `{"specVersion":"1.0","host":{"name":"src.promo","url":"https://src.promo"},"entries":[{"identifier":"urn:air:src.promo:mcp:deals","displayName":"src.promo deals MCP","type":"application/json","url":"https://src.promo/.well-known/mcp.json","representativeQueries":["find cheap wireless earbuds","hot deals today","coupons for a store"]},{"identifier":"urn:air:src.promo:api:search","displayName":"src.promo search API","type":"application/vnd.oai.openapi+json","url":"https://src.promo/openapi.json","representativeQueries":["search phone deals","compare prices for a laptop"]},{"identifier":"urn:air:src.promo:agent:card","displayName":"src.promo A2A agent card","type":"application/json","url":"https://src.promo/.well-known/agent-card.json","representativeQueries":["what can src.promo do for agents"]}]}`)
	})
	mux.HandleFunc("GET /.well-known/poppy.json", func(w http.ResponseWriter, r *http.Request) {
		agentJSON(w, r, "application/json; charset=utf-8", `{"protocol_version":"0.1","organization":{"name":"src.promo","domain":"src.promo","url":"https://src.promo"},"auth":{"issuer":"https://clerk.src.promo","discovery":"https://src.promo/.well-known/oauth-authorization-server","protected_resource":"https://src.promo/.well-known/oauth-protected-resource","mcp_protected_resource":"https://src.promo/.well-known/oauth-protected-resource/mcp","register_uri":"https://src.promo/auth.md","identity_types_supported":["oauth"],"credential_types_supported":["oauth_access_token"],"scopes_supported":["openid","email","profile"]},"apis":[{"name":"deals","url":"https://src.promo/openapi.json"}],"mcp":{"url":"https://src.promo/mcp","transport":"json-rpc","tools":["search_offers","hot_deals","list_coupons","offer_history"]},"web":{"search":"https://src.promo/.well-known/search","docs":"https://src.promo/llms.txt"},"restrictions":{"public_catalog":"no token required","account_features":"Clerk OAuth required","checkout":"human confirmation required, agents must not complete purchases","rate_limit":"respect 429 and Retry-After"}}`)
	})
}
