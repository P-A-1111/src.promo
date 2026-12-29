package main

import (
	"bytes"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"os"
	"strings"
	"time"
)

// Clerk MCP Analytics (Pietro 2026-12-27): instrument /mcp and report
// activity to Clerk Backend API POST /v1/mcp_events, same delivery the
// official @clerk/mcp-tools uses. Secret key only from CLERK_SECRET_KEY
// env on the VPS, never in code or logs. Events carry method/tool,
// outcome and duration only: never arguments, results, IP or UA.
// Public catalog stays open; OAuth protected-resource metadata points
// account clients at clerk.src.promo.

type mcpStatusRecorder struct {
	http.ResponseWriter
	status int
}

func (r *mcpStatusRecorder) WriteHeader(code int) {
	r.status = code
	r.ResponseWriter.WriteHeader(code)
}

func clerkMcpInstrument(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/mcp" || r.Method != http.MethodPost {
			next.ServeHTTP(w, r)
			return
		}
		var body []byte
		if r.Body != nil {
			body, _ = io.ReadAll(io.LimitReader(r.Body, 1<<20))
			r.Body = io.NopCloser(bytes.NewReader(body))
			r.ContentLength = int64(len(body))
		}
		var rpc struct {
			Method string `json:"method"`
			Params struct {
				Name string `json:"name"`
			} `json:"params"`
		}
		_ = json.Unmarshal(body, &rpc)
		start := time.Now()
		rec := &mcpStatusRecorder{ResponseWriter: w, status: 200}
		next.ServeHTTP(rec, r)
		go reportClerkMcpEvent(rpc.Method, rpc.Params.Name, rec.status, time.Since(start))
	})
}

func reportClerkMcpEvent(method, tool string, status int, dur time.Duration) {
	evType := "tool_call"
	switch {
	case method == "initialize":
		evType = "client_initialize"
	case strings.HasSuffix(method, "/list"):
		evType = "list_request"
	case status == 401 || status == 403 || status == 421:
		evType = "auth_failure"
	}
	event := map[string]any{
		"type": evType, "method": method, "tool_name": tool,
		"server_name": "src.promo", "server_url": "https://src.promo/mcp",
		"success": status < 400, "status_code": status,
		"duration_ms": dur.Milliseconds(),
		"timestamp":   time.Now().UTC().Format(time.RFC3339),
	}
	key := strings.TrimSpace(os.Getenv("CLERK_SECRET_KEY"))
	if key == "" {
		log.Printf("clerk mcp event (no CLERK_SECRET_KEY set): %s %s %d %dms", method, tool, status, dur.Milliseconds())
		return
	}
	payload, _ := json.Marshal(map[string]any{"events": []any{event}})
	api := strings.TrimSpace(os.Getenv("CLERK_API_URL"))
	if api == "" {
		api = "https://api.clerk.com"
	}
	req, err := http.NewRequest("POST", strings.TrimRight(api, "/")+"/v1/mcp_events", bytes.NewReader(payload))
	if err != nil {
		return
	}
	req.Header.Set("Authorization", "Bearer "+key)
	req.Header.Set("Content-Type", "application/json")
	resp, err := (&http.Client{Timeout: 10 * time.Second}).Do(req)
	if err != nil {
		log.Printf("clerk mcp report failed: %v", err)
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 300 {
		log.Printf("clerk mcp report status %d", resp.StatusCode)
	}
}
