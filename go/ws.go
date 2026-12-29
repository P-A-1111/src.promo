package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"net/url"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

// Live channel: one WebSocket per visitor, tagged JSON messages.
// Events are real server data only: price/discount changes detected by
// polling the catalog API, new hot offers, and anonymous aggregate
// telemetry (connections online, per-offer view counts sent by clients
// that consented). No personal data is stored or broadcast.

type wsMsg struct {
	Type string          `json:"type"`
	Data json.RawMessage `json:"data,omitempty"`
}

type wsClient struct {
	conn *websocket.Conn
	send chan []byte
	mu   sync.Mutex
	sub  *wsSub
}

type wsHub struct {
	mu      sync.Mutex
	clients map[*wsClient]bool
	views   map[int64]int64
	groups  map[string]*wsGroup
}

const wsMaxClients = 2000
const wsMaxGroups = 64

var hub = &wsHub{clients: map[*wsClient]bool{}, views: map[int64]int64{}, groups: map[string]*wsGroup{}}
var wsUpstream string

var wsUpgrader = websocket.Upgrader{
	ReadBufferSize:  1024,
	WriteBufferSize: 4096,
	CheckOrigin: func(r *http.Request) bool {
		o := r.Header.Get("Origin")
		return o == "" || o == "https://src.promo" || o == "https://www.src.promo" || o == "https://shop.src.promo"
	},
}

func (h *wsHub) broadcast(typ string, data any) {
	raw, err := json.Marshal(data)
	if err != nil {
		return
	}
	b, err := json.Marshal(wsMsg{Type: typ, Data: raw})
	if err != nil {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	for c := range h.clients {
		select {
		case c.send <- b:
		default: // slow client: drop message, never block the hub
		}
	}
}

func (c *wsClient) enqueue(typ string, data any) {
	raw, err := json.Marshal(data)
	if err != nil {
		return
	}
	b, err := json.Marshal(wsMsg{Type: typ, Data: raw})
	if err != nil {
		return
	}
	select {
	case c.send <- b:
	default: // slow client: drop, never block
	}
}

func (h *wsHub) online() int {
	h.mu.Lock()
	defer h.mu.Unlock()
	return len(h.clients)
}

func wsHandler(w http.ResponseWriter, r *http.Request) {
	hub.mu.Lock()
	if len(hub.clients) >= wsMaxClients {
		hub.mu.Unlock()
		http.Error(w, "busy", http.StatusServiceUnavailable)
		return
	}
	hub.mu.Unlock()
	conn, err := wsUpgrader.Upgrade(w, r, nil)
	if err != nil {
		return
	}
	c := &wsClient{conn: conn, send: make(chan []byte, 128)}
	hub.mu.Lock()
	hub.clients[c] = true
	online := len(hub.clients)
	hub.mu.Unlock()
	hub.broadcast("telemetry", map[string]any{"online": online})

	go func() { // writer + ping
		tick := time.NewTicker(30 * time.Second)
		defer tick.Stop()
		for {
			select {
			case b, ok := <-c.send:
				if !ok {
					return
				}
				conn.SetWriteDeadline(time.Now().Add(10 * time.Second))
				if err := conn.WriteMessage(websocket.TextMessage, b); err != nil {
					return
				}
			case <-tick.C:
				conn.SetWriteDeadline(time.Now().Add(10 * time.Second))
				if err := conn.WriteMessage(websocket.PingMessage, nil); err != nil {
					return
				}
			}
		}
	}()

	conn.SetReadLimit(16384)
	conn.SetReadDeadline(time.Now().Add(75 * time.Second))
	conn.SetPongHandler(func(string) error {
		conn.SetReadDeadline(time.Now().Add(75 * time.Second))
		return nil
	})
	for {
		_, raw, err := conn.ReadMessage()
		if err != nil {
			break
		}
		var m struct {
			Type     string            `json:"type"`
			OfferID  int64             `json:"offer_id"`
			Country  string            `json:"country"`
			Lang     string            `json:"lang"`
			Seed     int64             `json:"seed"`
			Sections []string          `json:"sections"`
			Personal map[string]string `json:"personal"`
			PingID   int64             `json:"ping_id"`
		}
		if json.Unmarshal(raw, &m) == nil && m.Type == "ping" {
			c.enqueue("pong", map[string]any{"ping_id": m.PingID})
		} else if json.Unmarshal(raw, &m) == nil && m.Type == "subscribe" {
			wsSubscribe(c, m.Country, m.Lang, m.Seed, m.Sections, m.Personal)
		} else if json.Unmarshal(raw, &m) == nil && m.Type == "view" && m.OfferID > 0 {
			// Aggregate anonymous view count; client only sends this
			// with analytics consent and no opt-out.
			hub.mu.Lock()
			hub.views[m.OfferID]++
			n := hub.views[m.OfferID]
			hub.mu.Unlock()
			hub.broadcast("telemetry", map[string]any{"online": hub.online(), "offer_id": m.OfferID, "views": n})
		}
	}
	wsDetach(c)
	hub.mu.Lock()
	delete(hub.clients, c)
	online = len(hub.clients)
	hub.mu.Unlock()
	close(c.send)
	conn.Close()
	hub.broadcast("telemetry", map[string]any{"online": online})
}

type liveOffer struct {
	ID              int64    `json:"id"`
	Price           *float64 `json:"price"`
	OldPrice        *float64 `json:"old_price"`
	DiscountPercent int      `json:"discount_percent"`
	Currency        string   `json:"currency"`
	Title           string   `json:"title"`
}

// Poll the catalog API (selected + hot) and broadcast real changes.
func startLivePoller(upstream string) {
	wsUpstream = upstream
	go func() {
		seen := map[int64]liveOffer{}
		hotSeen := map[int64]bool{}
		first := true
		for {
			for _, path := range []string{"/api/offers?fulfillment=dropship&sort=recent&limit=24", "/api/hot?limit=50"} {
				req, err := http.NewRequest("GET", upstream+path, nil)
				if err != nil {
					continue
				}
				req.Host = "palv.org"
				resp, err := internalHTTPClient(15 * time.Second).Do(req)
				if err != nil {
					continue
				}
				var body struct {
					Offers []liveOffer `json:"offers"`
				}
				err = json.NewDecoder(resp.Body).Decode(&body)
				resp.Body.Close()
				if err != nil {
					continue
				}
				isHot := path == "/api/hot?limit=50"
				for _, o := range body.Offers {
					if prev, ok := seen[o.ID]; ok && !first {
						if !samePrice(prev.Price, o.Price) || !samePrice(prev.OldPrice, o.OldPrice) || prev.DiscountPercent != o.DiscountPercent {
							hub.broadcast("price_update", o)
						}
					}
					seen[o.ID] = o
					if isHot && !first && !hotSeen[o.ID] {
						hub.broadcast("hot_new", map[string]any{"id": o.ID, "title": o.Title, "price": o.Price, "currency": o.Currency, "discount_percent": o.DiscountPercent})
					}
					if isHot {
						hotSeen[o.ID] = true
					}
				}
			}
			if first {
				log.Printf("live poller primed: %d offers", len(seen))
				first = false
			}
			time.Sleep(30 * time.Second)
		}
	}()
}

func samePrice(a, b *float64) bool {
	if a == nil || b == nil {
		return a == b
	}
	return *a == *b
}

// ---- Live sections: items chosen server-side in real time ----
// The client subscribes with country/lang/visit seed (and personalization
// headers only when it already has analytics consent). Clients sharing
// country/lang/personalization share one upstream pool fetch; the rotation
// algorithm (same rotatePick the home used) runs per client seed here, and
// each client receives a snapshot then tagged insert/remove/update diffs
// per section: selected, hot, recommended, category:<slug>.

type poolOffer struct {
	ID    int64
	Title string
	Raw   json.RawMessage
}

type catPool struct {
	Slug   string
	Label  string
	Href   string
	Offers []poolOffer
}

type wsPools struct {
	hot, reco, selected []poolOffer
	cats                []catPool
}

type sectionState struct {
	Label  string
	Href   string
	Offers []poolOffer
}

type wsSub struct {
	group    *wsGroup
	seed     int64
	sections map[string]bool
	last     map[string]sectionState
}

type wsGroup struct {
	key      string
	country  string
	lang     string
	personal map[string]string
	mu       sync.Mutex
	clients  map[*wsClient]bool
	pools    *wsPools
	fetching bool
}

var (
	wsCountryRe  = regexp.MustCompile(`^[A-Z]{2}$`)
	wsLangOK     = map[string]bool{"en": true, "pt": true, "es": true, "fr": true, "de": true, "it": true, "ja": true, "ko": true, "zh": true, "ar": true, "hi": true, "ru": true, "tr": true, "nl": true, "pl": true}
	wsSectionOK  = map[string]bool{"selected": true, "hot": true, "recommended": true, "categories": true}
	wsPersonalOK = map[string]bool{"X-Palv-Uid": true, "X-Palv-Cats": true, "X-Palv-Seen": true}
	wsPersonalRe = regexp.MustCompile(`^[A-Za-z0-9_,.\-]{1,512}$`)
)

func wsSubscribe(c *wsClient, country, lang string, seed int64, sections []string, personal map[string]string) {
	country = strings.ToUpper(strings.TrimSpace(country))
	if !wsCountryRe.MatchString(country) {
		country = "US"
	}
	if !wsLangOK[lang] {
		lang = "en"
	}
	want := map[string]bool{}
	for _, s := range sections {
		if wsSectionOK[s] {
			want[s] = true
		}
	}
	if len(want) == 0 {
		want = map[string]bool{"selected": true, "hot": true, "recommended": true, "categories": true}
	}
	clean := map[string]string{}
	for k, v := range personal {
		if wsPersonalOK[k] && wsPersonalRe.MatchString(v) {
			clean[k] = v
		}
	}
	ph := sha256.Sum256([]byte(fmt.Sprintf("%v", clean)))
	key := country + "|" + lang + "|" + hex.EncodeToString(ph[:8])

	wsDetach(c)
	hub.mu.Lock()
	g := hub.groups[key]
	if g == nil {
		if len(hub.groups) >= wsMaxGroups {
			hub.mu.Unlock()
			c.enqueue("section_error", map[string]any{"reason": "busy"})
			return
		}
		g = &wsGroup{key: key, country: country, lang: lang, personal: clean, clients: map[*wsClient]bool{}}
		hub.groups[key] = g
		go g.loop()
	}
	hub.mu.Unlock()

	c.mu.Lock()
	c.sub = &wsSub{group: g, seed: seed, sections: want}
	c.mu.Unlock()
	g.mu.Lock()
	g.clients[c] = true
	pools := g.pools
	g.mu.Unlock()
	if pools != nil {
		g.pushTo(c, pools)
	} else {
		g.refresh()
	}
}

func wsDetach(c *wsClient) {
	c.mu.Lock()
	sub := c.sub
	c.sub = nil
	c.mu.Unlock()
	if sub == nil {
		return
	}
	g := sub.group
	g.mu.Lock()
	delete(g.clients, c)
	empty := len(g.clients) == 0
	g.mu.Unlock()
	if empty {
		hub.mu.Lock()
		if hub.groups[g.key] == g {
			delete(hub.groups, g.key)
		}
		hub.mu.Unlock()
	}
}

func (g *wsGroup) loop() {
	for {
		time.Sleep(40 * time.Second)
		g.mu.Lock()
		empty := len(g.clients) == 0
		g.mu.Unlock()
		if empty {
			hub.mu.Lock()
			if hub.groups[g.key] == g {
				delete(hub.groups, g.key)
			}
			hub.mu.Unlock()
			return
		}
		g.refresh()
	}
}

func (g *wsGroup) fetch(path string) json.RawMessage {
	u := wsUpstream + path
	if g.lang != "en" {
		sep := "?"
		if strings.Contains(path, "?") {
			sep = "&"
		}
		u += sep + "lang=" + url.QueryEscape(g.lang)
	}
	req, err := http.NewRequest("GET", u, nil)
	if err != nil {
		return nil
	}
	req.Host = "palv.org"
	for k, v := range g.personal {
		req.Header.Set(k, v)
	}
	resp, err := internalHTTPClient(15 * time.Second).Do(req)
	if err != nil {
		return nil
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return nil
	}
	var raw json.RawMessage
	if json.NewDecoder(resp.Body).Decode(&raw) != nil {
		return nil
	}
	return raw
}

func parseOffers(raw json.RawMessage) []poolOffer {
	var body struct {
		Offers []json.RawMessage `json:"offers"`
	}
	if raw == nil || json.Unmarshal(raw, &body) != nil {
		return nil
	}
	out := make([]poolOffer, 0, len(body.Offers))
	for _, r := range body.Offers {
		var meta struct {
			ID    int64  `json:"id"`
			Title string `json:"title"`
		}
		if json.Unmarshal(r, &meta) == nil && meta.ID > 0 {
			out = append(out, poolOffer{ID: meta.ID, Title: meta.Title, Raw: r})
		}
	}
	return out
}

func (g *wsGroup) refresh() {
	g.mu.Lock()
	if g.fetching {
		g.mu.Unlock()
		return
	}
	g.fetching = true
	g.mu.Unlock()
	go func() {
		defer func() {
			g.mu.Lock()
			g.fetching = false
			g.mu.Unlock()
		}()
		var wg sync.WaitGroup
		var hot, reco, selected []poolOffer
		var cats []catPool
		wg.Add(4)
		go func() {
			defer wg.Done()
			hot = parseOffers(g.fetch("/api/hot?limit=50&ship_country=" + g.country))
		}()
		go func() {
			defer wg.Done()
			reco = parseOffers(g.fetch("/api/recommendations?limit=24&ship_country=" + g.country))
		}()
		go func() {
			defer wg.Done()
			selected = parseOffers(g.fetch("/api/offers?fulfillment=dropship&sort=recent&limit=24&ship_country=" + g.country))
		}()
		go func() {
			defer wg.Done()
			raw := g.fetch("/api/home-categories?ship_country=" + g.country)
			var body struct {
				Categories []struct {
					Slug   string            `json:"slug"`
					Label  string            `json:"label"`
					Href   string            `json:"href"`
					Offers []json.RawMessage `json:"offers"`
				} `json:"categories"`
			}
			if raw != nil && json.Unmarshal(raw, &body) == nil {
				for _, c := range body.Categories {
					offers := parseOffers(mustJSON(map[string]any{"offers": c.Offers}))
					if len(offers) >= 4 && c.Slug != "" {
						cats = append(cats, catPool{Slug: c.Slug, Label: c.Label, Href: c.Href, Offers: offers})
					}
				}
			}
		}()
		wg.Wait()
		if hot == nil && reco == nil && selected == nil && cats == nil {
			return // upstream hiccup: keep last pools, no empty wipe
		}
		g.mu.Lock()
		prev := g.pools
		pools := &wsPools{hot: hot, reco: reco, selected: selected, cats: cats}
		if prev != nil { // keep last good section on partial failure
			if pools.hot == nil {
				pools.hot = prev.hot
			}
			if pools.reco == nil {
				pools.reco = prev.reco
			}
			if pools.selected == nil {
				pools.selected = prev.selected
			}
			if pools.cats == nil {
				pools.cats = prev.cats
			}
		}
		g.pools = pools
		clients := make([]*wsClient, 0, len(g.clients))
		for c := range g.clients {
			clients = append(clients, c)
		}
		g.mu.Unlock()
		for _, c := range clients {
			g.pushTo(c, pools)
		}
	}()
}

func mustJSON(v any) json.RawMessage {
	b, _ := json.Marshal(v)
	return b
}

var wsTitleRe = regexp.MustCompile(`[^a-z0-9]+`)

// Same rotation the home applied client-side, now server-side per seed.
func rotatePickWS(offers []poolOffer, seed int64, count int, exclude map[int64]bool) []poolOffer {
	seen := map[int64]bool{}
	titles := map[string]bool{}
	pool := []poolOffer{}
	for _, o := range offers {
		title := wsTitleRe.ReplaceAllString(strings.ToLower(o.Title), "")
		if len(title) > 70 {
			title = title[:70]
		}
		if exclude[o.ID] || seen[o.ID] || (title != "" && titles[title]) {
			continue
		}
		seen[o.ID] = true
		if title != "" {
			titles[title] = true
		}
		pool = append(pool, o)
	}
	if len(pool) == 0 {
		return nil
	}
	start := int(seed % int64(len(pool)))
	if start < 0 {
		start = -start
	}
	rotated := append(append([]poolOffer{}, pool[start:]...), pool[:start]...)
	if len(rotated) > count {
		rotated = rotated[:count]
	}
	return rotated
}

func chooseSections(p *wsPools, seed int64, want map[string]bool) map[string]sectionState {
	out := map[string]sectionState{}
	used := map[int64]bool{}
	if want["selected"] && len(p.selected) > 0 {
		out["selected"] = sectionState{Offers: p.selected}
	}
	if want["hot"] {
		hot := rotatePickWS(p.hot, seed, 24, map[int64]bool{})
		for _, o := range hot {
			used[o.ID] = true
		}
		out["hot"] = sectionState{Offers: hot}
	}
	if want["recommended"] {
		reco := rotatePickWS(p.reco, seed+17, 12, used)
		for _, o := range reco {
			used[o.ID] = true
		}
		out["recommended"] = sectionState{Offers: reco}
	}
	if want["categories"] && len(p.cats) > 0 {
		start := int(seed % int64(len(p.cats)))
		if start < 0 {
			start = -start
		}
		rotated := append(append([]catPool{}, p.cats[start:]...), p.cats[:start]...)
		if len(rotated) > 3 {
			rotated = rotated[:3]
		}
		for i, c := range rotated {
			offers := rotatePickWS(c.Offers, seed+31+int64(i*13), 12, used)
			for _, o := range offers {
				used[o.ID] = true
			}
			if len(offers) >= 4 {
				out["category:"+c.Slug] = sectionState{Label: c.Label, Href: c.Href, Offers: offers}
			}
		}
	}
	return out
}

func offerRaws(offers []poolOffer) []json.RawMessage {
	out := make([]json.RawMessage, 0, len(offers))
	for _, o := range offers {
		out = append(out, o.Raw)
	}
	return out
}

func (g *wsGroup) pushTo(c *wsClient, pools *wsPools) {
	c.mu.Lock()
	sub := c.sub
	if sub == nil || sub.group != g {
		c.mu.Unlock()
		return
	}
	chosen := chooseSections(pools, sub.seed, sub.sections)
	prev := sub.last
	sub.last = chosen
	c.mu.Unlock()

	names := make([]string, 0, len(chosen))
	for name := range chosen {
		names = append(names, name)
	}
	sort.Strings(names)
	for _, name := range names {
		cur := chosen[name]
		old, existed := prev[name]
		if prev == nil || !existed {
			c.enqueue("section_snapshot", map[string]any{
				"section": name, "label": cur.Label, "href": cur.Href,
				"offers": offerRaws(cur.Offers),
			})
			continue
		}
		oldByID := map[int64]poolOffer{}
		for _, o := range old.Offers {
			oldByID[o.ID] = o
		}
		curIDs := map[int64]bool{}
		var added, updated []poolOffer
		order := make([]int64, 0, len(cur.Offers))
		for _, o := range cur.Offers {
			curIDs[o.ID] = true
			order = append(order, o.ID)
			if prevOffer, ok := oldByID[o.ID]; !ok {
				added = append(added, o)
			} else if string(prevOffer.Raw) != string(o.Raw) {
				updated = append(updated, o)
			}
		}
		var removed []int64
		for _, o := range old.Offers {
			if !curIDs[o.ID] {
				removed = append(removed, o.ID)
			}
		}
		sameOrder := len(order) == len(old.Offers)
		if sameOrder {
			for i, o := range old.Offers {
				if order[i] != o.ID {
					sameOrder = false
					break
				}
			}
		}
		if len(added) == 0 && len(removed) == 0 && len(updated) == 0 && sameOrder {
			continue
		}
		if added == nil {
			added = []poolOffer{}
		}
		if updated == nil {
			updated = []poolOffer{}
		}
		if removed == nil {
			removed = []int64{}
		}
		c.enqueue("section_update", map[string]any{
			"section": name, "label": cur.Label, "href": cur.Href,
			"added": offerRaws(added), "removed": removed,
			"updated": offerRaws(updated), "order": order,
		})
	}
	for name := range prev {
		if _, ok := chosen[name]; !ok {
			c.enqueue("section_remove", map[string]any{"section": name})
		}
	}
}
