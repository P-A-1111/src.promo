package main

// Server-side prerender for bots and first paint: the deals React app
// replaces #root on mount, but crawlers without JS (and link previews)
// need real products, prices and schema in the initial HTML. Content
// comes live from the PHP API upstream, cached briefly in memory so
// prices never go stale for long. Same HTML for every user agent.

import (
	"encoding/json"
	"fmt"
	"html"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode/utf8"
)

type ssrOffer struct {
	ID              int     `json:"id"`
	Title           string  `json:"title"`
	Type            string  `json:"type"`
	Category        string  `json:"category"`
	Merchant        string  `json:"merchant"`
	Price           float64 `json:"price"`
	OldPrice        float64 `json:"old_price"`
	DiscountPercent int     `json:"discount_percent"`
	Currency        string  `json:"currency"`
	Image           string  `json:"image"`
	URL             string  `json:"url"`
	GoURL           string  `json:"go_url"`
	UpdatedAt       string  `json:"updated_at"`
	PriceSignal     *struct {
		Label string `json:"label"`
	} `json:"price_signal"`
	Rating *struct {
		Label   string  `json:"label"`
		Quality float64 `json:"quality"`
		Kind    string  `json:"kind"`
		Count   int     `json:"count"`
		Reviews int     `json:"reviews"`
	} `json:"rating"`
	Fulfillment       string            `json:"fulfillment"`
	IsSrcStore        bool              `json:"is_src_store"`
	Country           string            `json:"country"`
	ShipCountry       string            `json:"ship_country"`
	Orders            *int              `json:"orders"`
	Availability      *string           `json:"availability"`
	Brand             string            `json:"brand"`
	Description       string            `json:"description"`
	DescriptionSource string            `json:"description_source"`
	Images            []string          `json:"images"`
	Specs             map[string]string `json:"specs"`
	HasVideo          bool              `json:"has_video"`
	Video             *string           `json:"video"`
	VideoHLS          *string           `json:"video_hls"`
	VideoDuration     *float64          `json:"video_duration"`
	DurationSeconds   *float64          `json:"duration_seconds"`
}

var (
	ssrCacheMu    sync.Mutex
	ssrCache      = map[string]ssrEntry{}
	ssrCacheBytes int
	ssrRefreshing = map[string]bool{}
	ssrLastTry    = map[string]time.Time{}
	ssrRefreshSem = make(chan struct{}, 6)
)

const (
	ssrCacheMaxEntries = 2048
	ssrCacheMaxBytes   = 48 << 20
)

func ssrCacheStore(path string, body []byte) {
	ssrCacheMu.Lock()
	defer ssrCacheMu.Unlock()
	if old, ok := ssrCache[path]; ok {
		ssrCacheBytes -= len(old.body)
	}
	ssrCache[path] = ssrEntry{body, time.Now()}
	ssrCacheBytes += len(body)
	now := time.Now()
	for len(ssrCache) > ssrCacheMaxEntries || ssrCacheBytes > ssrCacheMaxBytes {
		oldestKey := ""
		var oldestAt time.Time
		for k, e := range ssrCache {
			if k == path {
				continue
			}
			if now.Sub(e.at) > 30*time.Minute {
				oldestKey = k
				break
			}
			if oldestKey == "" || e.at.Before(oldestAt) {
				oldestKey, oldestAt = k, e.at
			}
		}
		if oldestKey == "" {
			break
		}
		ssrCacheBytes -= len(ssrCache[oldestKey].body)
		delete(ssrCache, oldestKey)
	}
	if len(ssrLastTry) > 1024 {
		for k, at := range ssrLastTry {
			if now.Sub(at) > 2*time.Minute {
				delete(ssrLastTry, k)
			}
		}
	}
}

type ssrEntry struct {
	body []byte
	at   time.Time
}

// The PHP API can take several seconds cold (measured ~6s for
// response wait out the old 4s timeout and still ship an empty SSR
// section (TTFB ~4.8s). Stale-while-revalidate instead: the page
// never waits on upstream. Fresh (<5m) is served as-is, stale
// (<30m) is served while one background refresh runs, and a cold
// miss serves the shell immediately and warms the cache in the
// background (prewarm below covers the home hot list at boot, so
// crawlers still get real offers). Background fetches get a long
// timeout so a slow-but-alive API actually populates the cache;
// failed refreshes back off for a minute instead of stampeding.
var ssrClient = internalHTTPClient(20 * time.Second)

func ssrFetch(upstream, path string) []byte {
	if len(path) > 2048 {
		return nil
	}
	ssrCacheMu.Lock()
	e, ok := ssrCache[path]
	age := time.Since(e.at)
	if !ok || age >= 5*time.Minute {
		if !ssrRefreshing[path] && time.Since(ssrLastTry[path]) >= time.Minute {
			select {
			case ssrRefreshSem <- struct{}{}:
				ssrRefreshing[path] = true
				ssrLastTry[path] = time.Now()
				go ssrRefresh(upstream, path)
			default:
				// Refresh pool saturated: back off instead of
				// spawning unbounded upstream fetches.
				ssrLastTry[path] = time.Now()
			}
		}
	}
	ssrCacheMu.Unlock()
	if ok && age < 30*time.Minute {
		return e.body
	}
	return nil
}

func ssrRefresh(upstream, path string) {
	defer func() {
		<-ssrRefreshSem
		ssrCacheMu.Lock()
		delete(ssrRefreshing, path)
		ssrCacheMu.Unlock()
	}()
	req, err := http.NewRequest("GET", upstream+path, nil)
	if err != nil {
		return
	}
	req.Host = "src.promo"
	req.Header.Set("Accept", "application/json")
	resp, err := ssrClient.Do(req)
	if err != nil {
		return
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, (2<<20)+1))
	if err != nil || len(body) == 0 || len(body) > 2<<20 {
		return
	}
	ssrCacheStore(path, body)
}

// ssrFetchSync is the offer-page path: an existing offer must never
// render the generic home shell because the API was cold. Serve fresh
// or stale cache when present, otherwise wait for upstream (bounded)
// and report the real status so the handler can answer 404/503
// honestly instead of a soft-404 home with canonical /.
func ssrFetchSync(upstream, path string) ([]byte, int) {
	if len(path) > 2048 {
		return nil, 0
	}
	ssrCacheMu.Lock()
	e, ok := ssrCache[path]
	ssrCacheMu.Unlock()
	if ok && time.Since(e.at) < 30*time.Minute {
		if time.Since(e.at) >= 5*time.Minute {
			ssrFetch(upstream, path) // background refresh
		}
		return e.body, 200
	}
	req, err := http.NewRequest("GET", upstream+path, nil)
	if err != nil {
		return nil, 0
	}
	req.Host = "src.promo"
	req.Header.Set("Accept", "application/json")
	client := internalHTTPClient(20 * time.Second)
	resp, err := client.Do(req)
	if err != nil {
		if ok {
			return e.body, 200 // stale beats an error page
		}
		return nil, 0
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(io.LimitReader(resp.Body, (2<<20)+1))
	if err != nil || len(body) > 2<<20 {
		return nil, 0
	}
	if resp.StatusCode == 200 && len(body) > 0 {
		ssrCacheStore(path, body)
		return body, 200
	}
	return nil, resp.StatusCode
}

func ssrOffers(upstream, path string) []ssrOffer {
	body := ssrFetch(upstream, path)
	if body == nil {
		return nil
	}
	var d struct {
		Offers []ssrOffer `json:"offers"`
	}
	if json.Unmarshal(body, &d) != nil {
		return nil
	}
	return d.Offers
}

// safeCurrency accepts only ISO-4217-shaped codes; anything else from
// a feed row becomes USD instead of reaching HTML.
func safeCurrency(cur string) string {
	cur = strings.ToUpper(strings.TrimSpace(cur))
	if len(cur) != 3 {
		return "USD"
	}
	for _, c := range cur {
		if c < 'A' || c > 'Z' {
			return "USD"
		}
	}
	return cur
}

// safeURL is the scheme allowlist for every feed-supplied URL rendered
// into href/src/schema: https/http absolute (no userinfo) or a
// same-site relative path. javascript:/data:/vbscript: and friends
// become "" and callers drop or fall back.
func safeURL(raw string) string {
	raw = strings.TrimSpace(raw)
	if raw == "" || len(raw) > 4096 || strings.ContainsAny(raw, " \t\r\n\\<>\"") {
		return ""
	}
	if strings.HasPrefix(raw, "//") {
		raw = "https:" + raw
	}
	if strings.HasPrefix(raw, "/") {
		return raw
	}
	u, err := url.Parse(raw)
	if err != nil || u.Host == "" || u.User != nil {
		return ""
	}
	if u.Scheme != "https" && u.Scheme != "http" {
		return ""
	}
	return u.String()
}

func safeHref(raw, fallback string) string {
	if u := safeURL(raw); u != "" {
		return u
	}
	return fallback
}

func truncateRunes(s string, max int) string {
	s = strings.Map(func(r rune) rune {
		if r < 0x20 && r != '\n' && r != '\t' {
			return -1
		}
		return r
	}, s)
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	return string([]rune(s)[:max])
}

// canonicalURL builds an encoded src.promo URL for a localized path
// (path/query are escaped, never interpolated raw).
func trimMeta(s string, max int) string {
	s = strings.Join(strings.Fields(s), " ")
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	r := []rune(s)[:max]
	// LastIndex returns a byte offset; convert to rune index or
	// multibyte titles (Cyrillic etc.) panic with slice out of range.
	if i := strings.LastIndex(string(r), " "); i > 0 {
		if ri := utf8.RuneCountInString(string(r)[:i]); ri > max/2 {
			r = r[:ri]
		}
	}
	return strings.TrimRight(string(r), " ,;:-") + "…"
}
func canonicalURL(lang, path, query string) string {
	u := url.URL{Scheme: "https", Host: "src.promo", Path: localizedPath(lang, path)}
	if query != "" {
		u.RawQuery = url.Values{"q": {query}}.Encode()
	}
	return u.String()
}

var slugRe = regexp.MustCompile(`^[A-Za-z0-9]+(?:[-_][A-Za-z0-9]+)*$`)

func slugify(s string) string {
	s = strings.ToLower(strings.TrimSpace(s))
	var b strings.Builder
	lastDash := true
	for _, r := range s {
		if (r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') {
			b.WriteRune(r)
			lastDash = false
		} else if !lastDash {
			b.WriteByte('-')
			lastDash = true
		}
		if b.Len() >= 80 {
			break
		}
	}
	return strings.Trim(b.String(), "-")
}

func money(v float64, cur string) string {
	cur = safeCurrency(cur)
	sym := map[string]string{"USD": "$", "EUR": "€", "GBP": "£", "BRL": "R$"}[cur]
	if sym != "" {
		return fmt.Sprintf("%s%.2f", sym, v)
	}
	return fmt.Sprintf("%.2f %s", v, cur)
}

// langCurrency is the display currency of each language edition, so
// SSR cards show one consistent currency per page instead of mixing
// raw feed currencies (USD next to JPY 4666) in the same grid.
var langCurrency = map[string]string{
	"en": "USD", "pt": "BRL", "es": "EUR", "fr": "EUR", "de": "EUR",
	"it": "EUR", "ja": "JPY", "ko": "KRW", "zh": "CNY", "ar": "AED",
	"hi": "INR", "ru": "RUB", "tr": "TRY", "nl": "EUR", "pl": "PLN",
}

// ssrFXRates reads the same real ECB/Frankfurter rates the React app
// uses from /api/locale (cached by ssrFetch). Nil when unavailable:
// cards then keep the original feed currency, never an invented rate.
func ssrFXRates(upstream string) map[string]float64 {
	body := ssrFetch(upstream, "/api/locale")
	if body == nil {
		return nil
	}
	var d struct {
		FX struct {
			Rates map[string]float64 `json:"rates"`
		} `json:"fx"`
	}
	if json.Unmarshal(body, &d) != nil || len(d.FX.Rates) == 0 {
		return nil
	}
	return d.FX.Rates
}

func moneyConverted(upstream, lang string, v float64, cur string) string {
	cur = safeCurrency(cur)
	target := langCurrency[lang]
	if target == "" {
		target = "USD"
	}
	if cur == target {
		return money(v, cur)
	}
	rates := ssrFXRates(upstream)
	srcRate, srcOK := rates[cur]
	tgtRate, tgtOK := rates[target]
	if !srcOK || !tgtOK || srcRate <= 0 || tgtRate <= 0 {
		return money(v, cur)
	}
	return money(v*tgtRate/srcRate, target)
}

func webpURL(u string, w int) string {
	if u == "" || strings.HasPrefix(u, "/") || strings.Contains(u, ".svg") {
		return u
	}
	// Shopinfo migrated VTEX -> Shopify; the old VTEX image account is
	// inactive (400 "Conta Inativa" on every photo). Emit no image instead
	// of a broken converter URL or a red error placeholder.
	if deadImage(u) {
		return ""
	}
	// API already returns signed p.palv.org URLs; wrapping those again
	// (p.palv.org -> p.palv.org -> origin) broke product photos
	// (offer 1875 red exclamation). Unwrap to the original first.
	if parsed, err := url.Parse(u); err == nil && parsed.Host == "p.palv.org" {
		if orig := parsed.Query().Get("url"); orig != "" {
			u = orig
		}
	}
	return "https://p.palv.org/?url=" + url.QueryEscape(u) + "&w=" + strconv.Itoa(w) + "&h=" + strconv.Itoa(w) + "&fit=cover&output=webp"
}
func deadImage(u string) bool { return strings.Contains(u, "shopinfo.vteximg.com.br") }
func webpSrcSet(u string, widths ...int) string {
	parts := make([]string, 0, len(widths))
	for _, w := range widths {
		if v := webpURL(u, w); v != "" {
			parts = append(parts, v+" "+strconv.Itoa(w)+"w")
		}
	}
	return strings.Join(parts, ", ")
}

func offerCard(upstream, lang string, o ssrOffer) string { return offerCardEager(upstream, lang, o, false) }
func offerCardEager(upstream, lang string, o ssrOffer, eager bool) string {
	var b strings.Builder
	b.WriteString(`<article><a href="`)
	b.WriteString(html.EscapeString(safeHref(o.URL, "/")))
	b.WriteString(`">`)
	if img := safeURL(o.Image); img != "" && !deadImage(img) {
		b.WriteString(`<img src="`)
		b.WriteString(html.EscapeString(webpURL(img, 360)))
		b.WriteString(`" srcset="`)
		b.WriteString(html.EscapeString(webpSrcSet(img, 180, 240, 360, 480)))
		b.WriteString(`" sizes="(max-width: 640px) 45vw, 270px" alt="`)
		b.WriteString(html.EscapeString(truncateRunes(o.Title, 300)))
		if eager {
			b.WriteString(`" width="360" height="360" loading="eager" fetchpriority="high" decoding="async" onerror=`)
		} else {
			b.WriteString(`" width="360" height="360" loading="lazy" decoding="async" onerror=`)
		}
		b.WriteString(`"this.onerror=null;this.removeAttribute('srcset');this.src='https://static.palv.org/shop/image-error.webp';this.style.objectFit='contain';this.style.padding='16%';this.style.boxSizing='border-box'">`)
	}
	b.WriteString(`<h3>`)
	b.WriteString(html.EscapeString(truncateRunes(o.Title, 500)))
	b.WriteString(`</h3></a><p>`)
	b.WriteString(html.EscapeString(truncateRunes(o.Merchant, 200)))
	if o.Category != "" {
		b.WriteString(" · " + html.EscapeString(truncateRunes(o.Category, 200)))
	}
	b.WriteString(`</p><p><strong>`)
	b.WriteString(moneyConverted(upstream, lang, o.Price, o.Currency))
	b.WriteString(`</strong>`)
	if o.OldPrice > o.Price && o.DiscountPercent > 0 {
		b.WriteString(" <s>" + moneyConverted(upstream, lang, o.OldPrice, o.Currency) + "</s> " + strconv.Itoa(o.DiscountPercent) + "% off (store list price)")
	}
	if o.PriceSignal != nil && o.PriceSignal.Label != "" {
		b.WriteString(" · " + html.EscapeString(truncateRunes(strings.NewReplacer(" (SRC history)", "", " (src history)", "").Replace(o.PriceSignal.Label), 200)))
	}
	b.WriteString(`</p></article>`)
	return b.String()
}

func offerList(upstream, lang string, offers []ssrOffer, limit int) string {
	var b strings.Builder
	for i, o := range offers {
		if i >= limit {
			break
		}
		b.WriteString(offerCardEager(upstream, lang, o, i < 2))
	}
	return b.String()
}

func priceUSDApprox(v float64, cur string) float64 {
	rates := map[string]float64{"USD": 1, "BRL": 0.18, "EUR": 1.08, "GBP": 1.27, "CAD": 0.72, "AUD": 0.65, "MXN": 0.055, "INR": 0.012, "JPY": 0.0065, "CNY": 0.14, "KRW": 0.00072, "CHF": 1.13}
	if r, ok := rates[strings.ToUpper(cur)]; ok {
		return v * r
	}
	return v
}

// comparisonOffers: current offer + same product in other stores,
// cheapest first by approximate USD so BRL/EUR rows sort honestly.
func comparisonOffers(o ssrOffer, same []ssrOffer) []ssrOffer {
	seen := map[string]bool{strings.ToLower(strings.TrimSpace(o.Merchant)): true}
	out := []ssrOffer{o}
	for _, r := range same {
		m := strings.ToLower(strings.TrimSpace(r.Merchant))
		if r.ID == o.ID || r.Price <= 0 || m == "" || seen[m] {
			continue
		}
		seen[m] = true
		out = append(out, r)
	}
	sort.SliceStable(out, func(i, j int) bool {
		return priceUSDApprox(out[i].Price, out[i].Currency) < priceUSDApprox(out[j].Price, out[j].Currency)
	})
	return out
}

// offerDead: feed says the offer is gone (out of stock / discontinued /
// the handler answers 410 Gone with no canonical/hreflang, and the
// sitemap already excludes them (availability_where_sql in PHP).
func offerDead(o ssrOffer) bool {
	if o.Availability == nil {
		return false
	}
	switch strings.ToLower(*o.Availability) {
	case "out_of_stock", "discontinued", "stale":
		return true
	}
	return false
}

// titleScriptLangs returns the site languages whose script matches the
// feed title, or nil when the title is Latin (cannot tell apart, keep
// the full hreflang set). A Cyrillic Ukrainian title declared in 15
// hreflangs made Google show it to Brazil; now only matching-script
// versions (plus en/x-default) are declared, other localized copies
// noindex instead of pretending to be translated.
func titleScriptLangs(title string) []string {
	var cyr, han, kana, hangul, arab, deva int
	for _, r := range title {
		switch {
		case r >= 0x0400 && r <= 0x04FF:
			cyr++
		case r >= 0x4E00 && r <= 0x9FFF:
			han++
		case (r >= 0x3040 && r <= 0x30FF):
			kana++
		case r >= 0xAC00 && r <= 0xD7AF:
			hangul++
		case r >= 0x0600 && r <= 0x06FF:
			arab++
		case r >= 0x0900 && r <= 0x097F:
			deva++
		}
	}
	switch {
	case kana > 0:
		return []string{"ja"}
	case hangul > 0:
		return []string{"ko"}
	case han > 2:
		return []string{"zh", "ja"}
	case cyr > 2:
		return []string{"ru"}
	case arab > 2:
		return []string{"ar"}
	case deva > 2:
		return []string{"hi"}
	}
	return nil
}

// schemaAvailability maps the feed-stated availability enum from the
// API to schema.org. Empty when the source said nothing: stock is
// never assumed for an affiliate listing.
func schemaAvailability(o ssrOffer) string {
	raw := ""
	if o.Availability != nil {
		raw = *o.Availability
	}
	if strings.TrimSpace(raw) == "" {
		raw = specVal(o, "availability", "stock status", "estoque")
	}
	switch strings.ToLower(strings.TrimSpace(strings.ReplaceAll(raw, " ", "_"))) {
	case "in_stock":
		return "https://schema.org/InStock"
	case "out_of_stock":
		return "https://schema.org/OutOfStock"
	case "pre_order":
		return "https://schema.org/PreOrder"
	case "back_order":
		return "https://schema.org/BackOrder"
	case "limited", "limited_availability", "low_stock":
		return "https://schema.org/LimitedAvailability"
	case "discontinued", "stale":
		return "https://schema.org/OutOfStock"
	case "available", "instock":
		return "https://schema.org/InStock"
	case "sold_out", "unavailable":
		return "https://schema.org/OutOfStock"
	case "preorder":
		return "https://schema.org/PreOrder"
	case "backorder":
		return "https://schema.org/BackOrder"
	}
	return ""
}

func specVal(o ssrOffer, names ...string) string {
	for k, v := range o.Specs {
		for _, n := range names {
			if strings.EqualFold(strings.TrimSpace(k), n) && strings.TrimSpace(v) != "" {
				return strings.TrimSpace(v)
			}
		}
	}
	return ""
}

// schemaImage: large WebP for rich results. Already-converted signed
// p.palv.org URLs stay as-is (Googlebot has no referer for unsigned
// third-party hosts); static/other raster goes through the converter.
func schemaImage(u string) string {
	u = safeURL(u)
	if strings.Contains(u, "shopinfo.vteximg.com.br") {
		return "" // dead VTEX account; omit instead of broken OG/schema image
	}
	if u == "" || strings.Contains(u, "p.palv.org/") {
		return u
	}
	return webpURL(u, 1200)
}

// validGTIN accepts only digit strings of GTIN length whose check
// digit verifies. Feed barcodes that fail are omitted, never emitted
// as an invalid gtin.
func validGTIN(raw string) string {
	d := strings.NewReplacer(" ", "", "-", "", ".", "").Replace(strings.TrimSpace(raw))
	if len(d) != 8 && len(d) != 12 && len(d) != 13 && len(d) != 14 {
		return ""
	}
	sum := 0
	for i := 0; i < len(d)-1; i++ {
		c := d[len(d)-2-i]
		if c < '0' || c > '9' {
			return ""
		}
		n := int(c - '0')
		if i%2 == 0 {
			n *= 3
		}
		sum += n
	}
	last := d[len(d)-1]
	if last < '0' || last > '9' || (10-sum%10)%10 != int(last-'0') {
		return ""
	}
	return d
}

func validISBN(raw string) string {
	d := strings.NewReplacer(" ", "", "-", "").Replace(strings.TrimSpace(raw))
	if len(d) == 13 {
		if validGTIN(d) != "" && (strings.HasPrefix(d, "978") || strings.HasPrefix(d, "979")) {
			return d
		}
		return ""
	}
	if len(d) != 10 {
		return ""
	}
	sum := 0
	for i := 0; i < 9; i++ {
		if d[i] < '0' || d[i] > '9' {
			return ""
		}
		sum += (10 - i) * int(d[i]-'0')
	}
	check := 0
	if d[9] == 'X' || d[9] == 'x' {
		check = 10
	} else if d[9] >= '0' && d[9] <= '9' {
		check = int(d[9] - '0')
	} else {
		return ""
	}
	if (sum+check)%11 != 0 {
		return ""
	}
	return strings.ToUpper(d)
}

// schemaCategory cleans a feed category path into a taxonomy-style
// path and drops placeholder buckets that Google flags as invalid.
func schemaCategory(raw string) string {
	c := strings.TrimSpace(raw)
	if c == "" || strings.Contains(c, "://") {
		return ""
	}
	switch strings.ToLower(c) {
	case "general", "search", "hot deals", "deals", "product", "products", "unknown", "other", "uncategorized", "sem categoria":
		return ""
	}
	parts := regexp.MustCompile(`\s*(?:>|/|\\|\||,)\s*`).Split(c, -1)
	clean := []string{}
	seen := map[string]bool{}
	for _, p := range parts {
		p = strings.Join(strings.Fields(strings.ReplaceAll(p, "&", "and")), " ")
		if p == "" || seen[strings.ToLower(p)] {
			continue
		}
		seen[strings.ToLower(p)] = true
		clean = append(clean, p)
		if len(clean) == 5 {
			break
		}
	}
	out := strings.Join(clean, " > ")
	if len([]rune(out)) < 3 {
		return ""
	}
	return truncateRunes(out, 200)
}

var (
	reShipTo    = regexp.MustCompile(`(?i)\b(?:to|para)\s+([A-Z]{2})\b`)
	reShipMoney = regexp.MustCompile(`(?i)(USD|EUR|GBP|BRL|CAD|AUD|JPY|CHF|PLN|MXN|R\$|US\$|\$|€|£)\s*([0-9]+(?:[.,][0-9]{1,2})?)|([0-9]+(?:[.,][0-9]{1,2})?)\s*(USD|EUR|GBP|BRL|CAD|AUD|JPY|CHF|PLN|MXN)`)
	reDaysRange = regexp.MustCompile(`(?i)(\d{1,3})\s*(?:-|–|to|a)\s*(\d{1,3})\s*(?:business\s+)?(?:days?|dias?|d)\b`)
	reDaysOne   = regexp.MustCompile(`(?i)(?:est\.?\s*)?(\d{1,3})\s*(?:business\s+)?(?:days?|dias?)\b`)
	reReturnDay = regexp.MustCompile(`(?i)(\d{1,3})\s*(?:days?|dias?)\b`)
)

func shipDestination(o ssrOffer, specText string) string {
	if m := reShipTo.FindStringSubmatch(specText); m != nil {
		return strings.ToUpper(m[1])
	}
	dest := strings.ToUpper(strings.TrimSpace(o.ShipCountry))
	if len(dest) != 2 {
		dest = strings.ToUpper(strings.TrimSpace(o.Country))
	}
	if len(dest) == 2 && dest != "GL" && dest[0] >= 'A' && dest[0] <= 'Z' && dest[1] >= 'A' && dest[1] <= 'Z' {
		return dest
	}
	return ""
}

func deliveryTimeSchema(text string) map[string]any {
	minD, maxD := 0, 0
	if m := reDaysRange.FindStringSubmatch(text); m != nil {
		minD, _ = strconv.Atoi(m[1])
		maxD, _ = strconv.Atoi(m[2])
	} else if m := reDaysOne.FindStringSubmatch(text); m != nil {
		maxD, _ = strconv.Atoi(m[1])
		minD = maxD
	}
	if maxD <= 0 || maxD > 180 || minD < 0 || minD > maxD {
		return nil
	}
	return map[string]any{"@type": "ShippingDeliveryTime",
		"transitTime": map[string]any{"@type": "QuantitativeValue", "minValue": minD, "maxValue": maxD, "unitCode": "DAY"}}
}

// shippingDetailsSchema emits only feed-stated rate and/or transit
// time. SRC Selected uses its published policy (US, 3-8 business
// days after dispatch); its rate is not published, so none is claimed.
func shippingDetailsSchema(o ssrOffer) map[string]any {
	if o.IsSrcStore {
		sd := map[string]any{"@type": "OfferShippingDetails",
			"shippingDestination": map[string]any{"@type": "DefinedRegion", "addressCountry": "US"},
			"deliveryTime":        deliveryTimeSchema("3 to 8 business days")}
		return sd
	}
	raw := specVal(o, "shipping cost", "shipping", "delivery cost", "shipping fee", "shipping price", "freight", "postage", "frete", "delivery")
	rateText := specVal(o, "shipping rate")
	if rateText != "" {
		raw = strings.TrimSpace(raw + " " + rateText)
	}
	timeText := specVal(o, "delivery time", "delivery days", "estimated delivery", "shipping time", "transit time", "prazo de entrega", "delivery estimate")
	if raw == "" && timeText == "" {
		return nil
	}
	sd := map[string]any{"@type": "OfferShippingDetails"}
	lower := strings.ToLower(raw)
	free := strings.Contains(lower, "free shipping") || strings.Contains(lower, "free delivery") ||
		strings.Contains(lower, "frete grátis") || strings.Contains(lower, "frete gratis") || lower == "free" || lower == "grátis" || lower == "gratis"
	if free {
		cur := specVal(o, "shipping currency")
		if cur == "" {
			cur = o.Currency
		}
		sd["shippingRate"] = map[string]any{"@type": "MonetaryAmount", "value": "0.00", "currency": safeCurrency(cur)}
	} else if cost, err := strconv.ParseFloat(strings.ReplaceAll(strings.TrimSpace(raw), ",", "."), 64); err == nil && cost >= 0 && raw != "" {
		cur := specVal(o, "shipping currency")
		if cur == "" {
			cur = o.Currency
		}
		sd["shippingRate"] = map[string]any{"@type": "MonetaryAmount", "value": strconv.FormatFloat(cost, 'f', 2, 64), "currency": safeCurrency(cur)}
	} else if m := reShipMoney.FindStringSubmatch(raw); m != nil {
		cur, amt := m[1], m[2]
		if amt == "" {
			amt, cur = m[3], m[4]
		}
		switch cur {
		case "R$":
			cur = "BRL"
		case "US$", "$":
			cur = "USD"
		case "€":
			cur = "EUR"
		case "£":
			cur = "GBP"
		}
		if cost, err := strconv.ParseFloat(strings.ReplaceAll(amt, ",", "."), 64); err == nil && cost >= 0 {
			sd["shippingRate"] = map[string]any{"@type": "MonetaryAmount", "value": strconv.FormatFloat(cost, 'f', 2, 64), "currency": safeCurrency(strings.ToUpper(cur))}
		}
	}
	if dt := deliveryTimeSchema(timeText + " " + raw); dt != nil {
		sd["deliveryTime"] = dt
	}
	if _, hasRate := sd["shippingRate"]; !hasRate {
		if _, hasTime := sd["deliveryTime"]; !hasTime {
			return nil
		}
	}
	if dest := shipDestination(o, raw+" "+timeText); dest != "" {
		sd["shippingDestination"] = map[string]any{"@type": "DefinedRegion", "addressCountry": dest}
	}
	return sd
}

// returnPolicySchema: SRC Selected uses its published policy
// (14-day change-of-mind window, buyer pays return shipping;
// defective returns are covered separately on the refunds page).
// Affiliate offers only with a feed-stated return window.
func returnPolicySchema(o ssrOffer) map[string]any {
	if o.IsSrcStore {
		return map[string]any{
			"@type":                "MerchantReturnPolicy",
			"applicableCountry":    "US",
			"returnPolicyCategory": "https://schema.org/MerchantReturnFiniteReturnWindow",
			"merchantReturnDays":   14,
			"returnMethod":         "https://schema.org/ReturnByMail",
			"returnFees":           "https://schema.org/ReturnShippingFees",
			"url":                  "https://src.promo/refunds",
		}
	}
	raw := specVal(o, "return days", "return window", "returns", "return policy", "devoluções", "devolucoes")
	if raw == "" {
		return nil
	}
	m := reReturnDay.FindStringSubmatch(raw)
	if m == nil {
		return nil
	}
	days, _ := strconv.Atoi(m[1])
	if days <= 0 || days > 365 {
		return nil
	}
	p := map[string]any{"@type": "MerchantReturnPolicy",
		"returnPolicyCategory": "https://schema.org/MerchantReturnFiniteReturnWindow",
		"merchantReturnDays":   days,
		"returnMethod":         "https://schema.org/ReturnByMail"}
	if dest := shipDestination(o, ""); dest != "" {
		p["applicableCountry"] = dest
	}
	lower := strings.ToLower(raw)
	if strings.Contains(lower, "free return") || strings.Contains(lower, "free returns") || strings.Contains(lower, "devolução grátis") {
		p["returnFees"] = "https://schema.org/FreeReturn"
	} else if strings.Contains(lower, "buyer pays") || strings.Contains(lower, "return shipping fees") {
		p["returnFees"] = "https://schema.org/ReturnShippingFees"
	}
	return p
}

func offerSchema(o ssrOffer) map[string]any {
	m := map[string]any{
		"@type":         "Offer",
		"url":           safeHref(o.URL, "https://src.promo/"),
		"price":         strconv.FormatFloat(o.Price, 'f', 2, 64),
		"priceCurrency": safeCurrency(o.Currency),
		"seller":        map[string]any{"@type": "Organization", "name": truncateRunes(o.Merchant, 200)},
	}
	if av := schemaAvailability(o); av != "" {
		m["availability"] = av
	}
	// Condition only when the feed states it, or for SRC Selected
	// products sold new by SRC itself.
	cond := strings.ToLower(specVal(o, "condition", "item condition", "product condition"))
	switch {
	case strings.Contains(cond, "refurb"):
		m["itemCondition"] = "https://schema.org/RefurbishedCondition"
	case strings.Contains(cond, "used") || strings.Contains(cond, "pre-owned"):
		m["itemCondition"] = "https://schema.org/UsedCondition"
	case strings.Contains(cond, "new") || o.IsSrcStore:
		m["itemCondition"] = "https://schema.org/NewCondition"
	}
	if sd := shippingDetailsSchema(o); sd != nil {
		m["shippingDetails"] = sd
	}
	if rp := returnPolicySchema(o); rp != nil {
		m["hasMerchantReturnPolicy"] = rp
	}
	return m
}

var reRatingLabel = regexp.MustCompile(`^([0-9]+(?:\.[0-9]+)?)/([0-9]+)$`)

// aggregateRatingSchema only for a real PRODUCT rating on a numeric
// scale (e.g. "4.8/5"). Store positive-feedback percentages are not
// product stars and never become aggregateRating; orders are not a
// review count and are never used as ratingCount.
func aggregateRatingSchema(o ssrOffer) map[string]any {
	if o.Rating == nil || o.Rating.Kind != "product" {
		return nil
	}
	m := reRatingLabel.FindStringSubmatch(strings.TrimSpace(o.Rating.Label))
	if m == nil {
		return nil
	}
	value, err1 := strconv.ParseFloat(m[1], 64)
	best, err2 := strconv.ParseFloat(m[2], 64)
	if err1 != nil || err2 != nil || value <= 0 || best <= 0 || value > best {
		return nil
	}
	count := o.Rating.Count
	if count <= 0 {
		count = o.Rating.Reviews
	}
	if count <= 0 {
		return nil // Google requires ratingCount/reviewCount; orders are not reviews
	}
	return map[string]any{
		"@type":       "AggregateRating",
		"ratingValue": strconv.FormatFloat(value, 'f', -1, 64),
		"bestRating":  strconv.FormatFloat(best, 'f', -1, 64),
		"worstRating": "0",
		"ratingCount": count,
	}
}

// Product schema for a comparison page. SRC is not the seller and has
// no checkout: seller is always the partner store, availability only
// appears when the feed itself stated it, rating only for a real
// product rating, and AggregateOffer only appears with 2+ distinct
// stores in one currency (low/high price would lie across currencies).
func productSchema(o ssrOffer, same []ssrOffer) string {
	comp := comparisonOffers(o, same)
	s := map[string]any{
		"@context": "https://schema.org",
		"@type":    "Product",
		"name":     truncateRunes(o.Title, 500),
		"url":      safeHref(o.URL, "https://src.promo/"),
		"sku":      strconv.Itoa(o.ID),
	}
	if len(comp) >= 2 {
		offers := []any{}
		sameCur := true
		low, high := comp[0].Price, comp[0].Price
		for _, r := range comp {
			offers = append(offers, offerSchema(r))
			if !strings.EqualFold(r.Currency, o.Currency) {
				sameCur = false
			}
			if r.Price < low {
				low = r.Price
			}
			if r.Price > high {
				high = r.Price
			}
		}
		agg := map[string]any{"@type": "AggregateOffer", "offerCount": len(comp), "offers": offers}
		if sameCur {
			agg["lowPrice"] = strconv.FormatFloat(low, 'f', 2, 64)
			agg["highPrice"] = strconv.FormatFloat(high, 'f', 2, 64)
			agg["priceCurrency"] = safeCurrency(o.Currency)
		}
		s["offers"] = agg
	} else {
		s["offers"] = offerSchema(o)
	}
	images := []any{}
	seenImg := map[string]bool{}
	for _, img := range append([]string{o.Image}, o.Images...) {
		if u := schemaImage(img); u != "" && !seenImg[u] && len(images) < 12 {
			seenImg[u] = true
			images = append(images, map[string]any{"@type": "ImageObject", "contentUrl": u, "url": u, "caption": truncateRunes(o.Title, 300)})
		}
	}
	if len(images) > 0 {
		s["image"] = images
	}
	// VideoObject only for a real feed video (never invented). Direct
	// file first: Google indexes mp4 contentUrl; HLS is the fallback.
	videoURL := ""
	if o.Video != nil && safeURL(*o.Video) != "" {
		videoURL = *o.Video
	} else if o.VideoHLS != nil && safeURL(*o.VideoHLS) != "" {
		videoURL = *o.VideoHLS
	}
	var videoSchema string
	if o.HasVideo && videoURL != "" {
		vo := map[string]any{"@context": "https://schema.org", "@type": "VideoObject", "name": truncateRunes(o.Title, 300),
			"description": truncateRunes(o.Description, 1000), "contentUrl": videoURL,
			"embedUrl": safeHref(o.URL, "https://src.promo/")}
		if vo["description"] == "" {
			vo["description"] = truncateRunes(o.Title, 300) + " at " + truncateRunes(o.Merchant, 100)
		}
		if thumb := schemaImage(o.Image); thumb != "" {
			vo["thumbnailUrl"] = []string{thumb}
		}
		if ud := uploadDateISO(o.UpdatedAt); ud != "" {
			vo["uploadDate"] = ud
		}
		if d := videoDurationISO(o); d != "" {
			vo["duration"] = d
		}
		s["video"] = vo
		vj, _ := json.Marshal(vo)
		videoSchema = `<script type="application/ld+json">` + string(vj) + `</script>`
	}
	if gtin := validGTIN(specVal(o, "gtin", "gtin13", "gtin14", "gtin12", "gtin8", "ean", "upc", "barcode")); gtin != "" {
		s["gtin"] = gtin
	}
	if isbn := validISBN(specVal(o, "isbn", "isbn13", "isbn10")); isbn != "" {
		s["isbn"] = isbn
	}
	if mpn := specVal(o, "mpn", "model number", "manufacturer part number", "part number"); mpn != "" {
		s["mpn"] = truncateRunes(mpn, 100)
	}
	if sku := specVal(o, "sku", "sku id", "product sku"); sku != "" {
		s["sku"] = truncateRunes(sku, 100)
	}
	if o.Description != "" {
		s["description"] = truncateRunes(o.Description, 5000)
	}
	brand := strings.TrimSpace(o.Brand)
	if brand == "" {
		if specBrand := specVal(o, "brand", "manufacturer", "brand name"); !strings.EqualFold(specBrand, o.Merchant) {
			brand = specBrand
		}
	}
	if brand != "" {
		s["brand"] = map[string]any{"@type": "Brand", "name": truncateRunes(brand, 200)}
	}
	if cat := schemaCategory(o.Category); cat != "" {
		s["category"] = cat
	} else if cat := schemaCategory(specVal(o, "category", "primary category")); cat != "" {
		s["category"] = cat
	}
	if ar := aggregateRatingSchema(o); ar != nil {
		s["aggregateRating"] = ar
	}
	if len(o.Specs) > 0 {
		keys := make([]string, 0, len(o.Specs))
		for k := range o.Specs {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		props := []any{}
		for _, k := range keys {
			if len(props) >= 50 {
				break
			}
			switch strings.ToLower(strings.TrimSpace(k)) {
			case "availability", "category", "primary category", "brand", "manufacturer", "gtin", "gtin13", "gtin14", "ean", "upc", "isbn", "barcode", "mpn", "sku", "sku id":
				continue
			}
			props = append(props, map[string]any{"@type": "PropertyValue", "name": truncateRunes(k, 100), "value": truncateRunes(o.Specs[k], 1000)})
		}
		s["additionalProperty"] = props
	}
	j, _ := json.Marshal(s)
	return `<script type="application/ld+json">` + string(j) + `</script>` + videoSchema
}

func uploadDateISO(v string) string {
	v = strings.TrimSpace(v)
	for _, layout := range []string{time.RFC3339, "2006-01-02 15:04:05", "2006-01-02T15:04:05", "2006-01-02"} {
		if t, err := time.Parse(layout, v); err == nil {
			return t.UTC().Format(time.RFC3339)
		}
	}
	return ""
}

func videoDurationISO(o ssrOffer) string {
	sec := 0.0
	if o.VideoDuration != nil {
		sec = *o.VideoDuration
	} else if o.DurationSeconds != nil {
		sec = *o.DurationSeconds
	}
	if sec <= 0 {
		return ""
	}
	total := int(sec + 0.5)
	return fmt.Sprintf("PT%dM%dS", total/60, total%60)
}

func itemListSchema(offers []ssrOffer, limit int) string {
	items := []any{}
	for i, o := range offers {
		if i >= limit {
			break
		}
		items = append(items, map[string]any{
			"@type":    "ListItem",
			"position": i + 1,
			"url":      safeHref(o.URL, "https://src.promo/"),
			"name":     truncateRunes(o.Title, 500),
		})
	}
	if len(items) == 0 {
		return ""
	}
	j, _ := json.Marshal(map[string]any{
		"@context":        "https://schema.org",
		"@type":           "ItemList",
		"numberOfItems":   len(items),
		"itemListOrder":   "https://schema.org/ItemListOrderDescending",
		"itemListElement": items,
	})
	return `<script type="application/ld+json">` + string(j) + `</script>`
}

var (
	reTitle   = regexp.MustCompile(`(?s)<title>.*?</title>`)
	reMetaD   = regexp.MustCompile(`<meta name="description" content="[^"]*">`)
	reCanon   = regexp.MustCompile(`<link rel="canonical" href="[^"]*">`)
	reOGTitle = regexp.MustCompile(`<meta property="og:title" content="[^"]*">`)
	reOGDesc  = regexp.MustCompile(`<meta property="og:description" content="[^"]*">`)
	reOGURL   = regexp.MustCompile(`<meta property="og:url" content="[^"]*">`)
	reOGImage = regexp.MustCompile(`<meta property="og:image" content="[^"]*">`)
)

func setHead(page, title, desc, canonical, image string) string {
	esc := html.EscapeString
	title = trimMeta(title, 70)
	desc = trimMeta(desc, 165)
	canonical = safeHref(canonical, "https://src.promo/")
	image = safeURL(image)
	page = reTitle.ReplaceAllLiteralString(page, "<title>"+esc(title)+"</title>")
	page = reMetaD.ReplaceAllLiteralString(page, `<meta name="description" content="`+esc(desc)+`">`)
	page = reCanon.ReplaceAllLiteralString(page, `<link rel="canonical" href="`+esc(canonical)+`">`)
	page = reOGTitle.ReplaceAllLiteralString(page, `<meta property="og:title" content="`+esc(title)+`">`)
	page = reOGDesc.ReplaceAllLiteralString(page, `<meta property="og:description" content="`+esc(desc)+`">`)
	page = reOGURL.ReplaceAllLiteralString(page, `<meta property="og:url" content="`+esc(canonical)+`">`)
	if image != "" {
		meta := `<meta property="og:image" content="` + esc(image) + `">`
		if reOGImage.MatchString(page) {
			page = reOGImage.ReplaceAllLiteralString(page, meta)
		} else {
			page = strings.Replace(page, "</head>", meta+"</head>", 1)
		}
	}
	page = regexp.MustCompile(`<meta name="twitter:card" content="[^"]*">`).ReplaceAllString(page, "")
	extra := `<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">` +
		`<meta property="og:locale" content="en_US"><meta name="twitter:title" content="` + esc(title) + `">` +
		`<meta name="twitter:description" content="` + esc(desc) + `">` +
		`<link rel="alternate" hreflang="en" href="` + esc(canonical) + `"><link rel="alternate" hreflang="x-default" href="` + esc(canonical) + `">`
	if image != "" {
		extra += `<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="` + esc(image) + `"><meta name="twitter:image:alt" content="` + esc(title) + `"><meta property="og:image:alt" content="` + esc(title) + `"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="1200">`
	} else {
		extra += `<meta name="twitter:card" content="summary">`
	}
	return strings.Replace(page, "</head>", extra+"</head>", 1)
}

func breadcrumbSchema(items [][2]string) string {
	list := []any{}
	for i, it := range items {
		list = append(list, map[string]any{"@type": "ListItem", "position": i + 1, "name": it[0], "item": it[1]})
	}
	j, _ := json.Marshal(map[string]any{"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": list})
	return `<script type="application/ld+json">` + string(j) + `</script>`
}

func siteNavigationSchema(lang string) string {
	items := [][2]string{{"Deals", "/"}, {"Tech deals", "/deals/tech"}, {"Gaming deals", "/deals/gaming"}, {"Travel", "/travel"}, {"Flights", "/flights"}, {"Hotels", "/hotels"}, {"Coupons", "/coupons"}, {"About src.promo", "/about"}}
	list := []any{}
	for i, it := range items {
		list = append(list, map[string]any{"@type": "SiteNavigationElement", "position": i + 1, "name": it[0], "url": "https://src.promo" + localizedPath(lang, it[1])})
	}
	j, _ := json.Marshal(map[string]any{"@context": "https://schema.org", "@graph": list})
	return `<script type="application/ld+json">` + string(j) + `</script>`
}

func collectionSchema(name, desc, canonical string, offers []ssrOffer) string {
	j, _ := json.Marshal(map[string]any{"@context": "https://schema.org", "@type": "CollectionPage", "name": name, "description": desc, "url": canonical, "isPartOf": map[string]any{"@type": "WebSite", "name": "src.promo", "url": "https://src.promo/"}})
	return `<script type="application/ld+json">` + string(j) + `</script>` + itemListSchema(offers, 24)
}

func setProductMeta(page string, o ssrOffer) string {
	meta := `<meta property="og:type" content="product">` +
		`<meta property="product:price:amount" content="` + strconv.FormatFloat(o.Price, 'f', 2, 64) + `">` +
		`<meta property="product:price:currency" content="` + safeCurrency(o.Currency) + `">` +
		`<meta name="twitter:card" content="summary_large_image">`
	if i := strings.Index(page, `<meta property="og:type"`); i >= 0 {
		if j := strings.Index(page[i:], ">"); j >= 0 {
			page = page[:i] + page[i+j+1:]
		}
	}
	return strings.Replace(page, "</head>", meta+"</head>", 1)
}

func titleCase(s string) string {
	words := strings.Fields(strings.ReplaceAll(s, "-", " "))
	for i, w := range words {
		if len(w) > 0 {
			words[i] = strings.ToUpper(w[:1]) + w[1:]
		}
	}
	return strings.Join(words, " ")
}

// headerHTML is the header in the prerendered HTML (FOUC): without it the page
// opened with no header and "fixed itself" when React mounted. The inline
// critical CSS (.ssr) paints the same as the app on first paint.
const headerHTML = `<header class="topnav"><a class="brand" href="/" aria-label="SRC home"><span class="src-brand"><img class="src-logo-img" src="/src-logo.svg" alt="SRC" width="86" height="20"></span></a><nav class="nav-links" aria-label="Site"><a class="nav-link" href="/">Deals</a><a class="nav-link" href="/travel">Travel</a><a class="nav-link" href="/flights">Flights</a><a class="nav-link" href="/hotels">Hotels</a><a class="nav-link" href="/cars">Cars</a><a class="nav-link" href="/tours">Tours</a><a class="nav-link" href="/coupons">Coupons</a></nav></header>`

// React component src/components/Footer.tsx. Without it, if JS fails or
// is slow on the device, the page is left with no footer.
const footerHTML = `<footer class="footer"><p class="disclosure"><svg class="foot-info-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="8" r=".6" fill="currentColor"/></svg>Affiliate links: src.promo may earn a commission at no extra cost to you. Price and terms are confirmed at the store. <a href="/disclosure">Full disclosure</a></p><div class="foot-grid"><div class="foot-stack"><nav class="foot-links" aria-label="Company"><a href="https://src.promo/about">About</a><a href="https://src.promo/contact">Contact</a><a href="https://src.promo/credits">Credits</a><a href="https://src.promo/sustainability">Sustainability</a><a href="https://src.promo/accessibility">Accessibility</a></nav><nav class="foot-links" aria-label="Legal"><a href="https://src.promo/privacy">Privacy</a><a href="https://src.promo/terms">Terms</a><a href="https://src.promo/returns">Returns</a><a href="https://src.promo/shipping">Shipping</a><a href="https://src.promo/refunds">Refunds</a><a href="https://src.promo/warranty">Warranty</a><a href="https://src.promo/selected">SRC Selected</a><a href="https://src.promo/cookies">Cookies</a><a href="https://src.promo/dmca">DMCA</a><a href="https://src.promo/advertising">Advertising</a><a href="/ad-choices"><img class="adchoices seal-adchoices" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fadchoices.png&amp;w=42&amp;h=45&amp;fit=contain&amp;output=webp" alt="AdChoices" width="14" height="15">AdChoices</a><a href="/privacy-choices"><img class="privacychoices seal-privacy" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fprivacy-choices.svg&amp;w=78&amp;h=39&amp;fit=contain&amp;output=webp" alt="Privacy Choices" width="26" height="13">Privacy Choices</a></nav></div><div class="foot-brand"><a class="brand" href="/" aria-label="SRC home"><span class="src-brand"><img class="src-logo-img" src="/src-logo.svg" alt="SRC" width="86" height="20"></span></a></div></div><nav class="foot-legal" aria-label="Site files"><a href="/sitemap.xml"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="3" width="6" height="5" rx="1"/></svg>Sitemap</a><a href="/llms.txt">llms.txt</a><a href="/llms-full.txt">llms-full.txt</a></nav><div class="foot-bar"><p class="foot-copy copy">© src.promo. <a href="/trademarks">Trademark information</a>.</p></div><p class="foot-realtime" role="status" aria-label="Realtime catalog connection status">[Realtime Catalog | Live --MS]</p></footer>`

func headerHTMLFor(lang string) string {
	lp := func(path string) string { return localizedPath(lang, path) }
	return `<header class="topnav"><a class="brand" href="` + lp("/") + `" aria-label="SRC home"><span class="src-brand"><img class="src-logo-img" src="/src-logo.svg" alt="SRC" width="86" height="20"></span></a><nav class="nav-links" aria-label="Site"><a class="nav-link" href="` + lp("/") + `">` + tGo(lang, "deals") + `</a><a class="nav-link" href="` + lp("/travel") + `">` + tGo(lang, "travel") + `</a><a class="nav-link" href="` + lp("/flights") + `">` + tGo(lang, "flights") + `</a><a class="nav-link" href="` + lp("/hotels") + `">` + tGo(lang, "hotels") + `</a><a class="nav-link" href="` + lp("/cars") + `">` + tGo(lang, "cars") + `</a><a class="nav-link" href="` + lp("/tours") + `">` + tGo(lang, "tours") + `</a><a class="nav-link" href="` + lp("/coupons") + `">` + tGo(lang, "coupons") + `</a></nav></header>`
}
func footerHTMLFor(lang string) string {
	if lang == "en" {
		return footerHTML
	}
	lp := func(path string) string { return localizedPath(lang, path) }
	link := func(href, label string) string { return `<a href="` + href + `">` + label + `</a>` }
	return `<footer class="footer"><p class="disclosure"><svg class="foot-info-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="8" r=".6" fill="currentColor"/></svg>` + tGo(lang, "disclosure") + ` <a href="` + lp("/disclosure") + `">` + tGo(lang, "fullDisclosure") + `</a></p><div class="foot-grid"><div class="foot-stack"><nav class="foot-links" aria-label="` + tGo(lang, "company") + `">` +
		link("https://src.promo/about", tGo(lang, "about")) + link("https://src.promo/contact", tGo(lang, "contact")) + link("https://src.promo/credits", tGo(lang, "credits")) + link("https://src.promo/sustainability", tGo(lang, "sustainability")) + link("https://src.promo/accessibility", tGo(lang, "accessibility")) +
		`</nav><nav class="foot-links" aria-label="` + tGo(lang, "legal") + `">` +
		link("https://src.promo/privacy", tGo(lang, "privacy")) + link("https://src.promo/terms", tGo(lang, "terms")) + link("https://src.promo/returns", tGo(lang, "returns")) + link("https://src.promo/cookies", tGo(lang, "cookies")) + link("https://src.promo/dmca", "DMCA") + link("https://src.promo/advertising", "Advertising") +
		`<a href="/ad-choices"><img class="adchoices seal-adchoices" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fadchoices.png&amp;w=42&amp;h=45&amp;fit=contain&amp;output=webp" alt="AdChoices" width="14" height="15">AdChoices</a><a href="/privacy-choices"><img class="privacychoices seal-privacy" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fprivacy-choices.svg&amp;w=78&amp;h=39&amp;fit=contain&amp;output=webp" alt="Privacy Choices" width="26" height="13">Privacy Choices</a></nav></div><div class="foot-brand"><a class="brand" href="` + lp("/") + `" aria-label="SRC home"><span class="src-brand"><img class="src-logo-img" src="/src-logo.svg" alt="SRC" width="86" height="20"></span></a></div></div><nav class="foot-legal" aria-label="Site files"><a href="/sitemap.xml"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="3" width="6" height="5" rx="1"/></svg>Sitemap</a><a href="/llms.txt">llms.txt</a><a href="/llms-full.txt">llms-full.txt</a></nav><div class="foot-bar"><p class="foot-copy copy">© src.promo. <a href="/trademarks">Trademark information</a>.</p></div><p class="foot-realtime" role="status" aria-label="Realtime catalog connection status">[Realtime Catalog | Live --MS]</p></footer>`
}

var reHreflang = regexp.MustCompile(`<link rel="alternate" hreflang="[^"]*" href="[^"]*">`)
var reAppScript = regexp.MustCompile(`<script[^>]*type="module"[^>]*></script>`)
var reModulePreload = regexp.MustCompile(`<link rel="modulepreload"[^>]*>`)

func localizeHead(page, lang, cleanPath, query, canonPath string, pageNum int) string {
	page = strings.Replace(page, `<html lang="en"`, `<html lang="`+lang+`"`, 1)
	if lang == "ar" {
		page = strings.Replace(page, `<html lang="ar"`, `<html lang="ar" dir="rtl"`, 1)
	}
	page = strings.Replace(page, `<meta property="og:locale" content="en_US">`, `<meta property="og:locale" content="`+ogLocales[lang]+`">`, 1)
	q := ""
	if cleanPath == "/search" {
		q = query
	}
	if canonPath == "" {
		canonPath = cleanPath
	}
	canonical := canonicalURL(lang, canonPath, q)
	if cleanPath == "/search" && pageNum > 1 && q != "" {
		canonical += "&page=" + strconv.Itoa(pageNum)
	}
	page = reCanon.ReplaceAllLiteralString(page, `<link rel="canonical" href="`+html.EscapeString(canonical)+`">`)
	page = reOGURL.ReplaceAllLiteralString(page, `<meta property="og:url" content="`+html.EscapeString(canonical)+`">`)
	page = reHreflang.ReplaceAllString(page, "")
	var b strings.Builder
	for _, l := range srcLangs {
		b.WriteString(`<link rel="alternate" hreflang="` + l + `" href="` + html.EscapeString(canonicalURL(l, canonPath, q)) + `">`)
		if l == "pt" {
			b.WriteString(`<link rel="alternate" hreflang="pt-BR" href="` + html.EscapeString(canonicalURL("pt", canonPath, q)) + `">`)
		}
	}
	b.WriteString(`<link rel="alternate" hreflang="x-default" href="` + html.EscapeString(canonicalURL("en", canonPath, q)) + `">`)
	return strings.Replace(page, "</head>", b.String()+"</head>", 1)
}
func validOfferID(id string) bool {
	if id == "" || len(id) > 12 {
		return false
	}
	for _, c := range id {
		if c < '0' || c > '9' {
			return false
		}
	}
	return id != "0"
}

// ssrDealsHandler serves the deals shell with real catalog content
// injected into #root and per-page head/schema. React replaces it.
func ssrDealsHandler(upstream string, shell []byte) http.HandlerFunc {
	// Warm the home hot list at boot so the first crawler/visitor
	// after a deploy already gets SSR offers, not an empty section.
	ssrFetch(upstream, "/api/hot?limit=24")
	base := newAsset("text/html;charset=UTF-8", htmlCache, shell)
	return func(w http.ResponseWriter, r *http.Request) {
		lang, path := langFromPath(r.URL.Path)
		page := string(shell)
		var content, schema, canonPath string
		var hreflangOnly []string
		noindex := false
		writeError := func(status int, title, msg string) {
			p := setHead(page, title+" | src.promo", msg, "https://src.promo/", "")
			p = strings.Replace(p, `<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">`, `<meta name="robots" content="noindex,follow">`, 1)
			p = reCanon.ReplaceAllString(p, "")
			p = reHreflang.ReplaceAllString(p, "")
			// No app bundle on error pages: React would refetch the
			// offer from the API and resurrect a page that must be gone.
			p = reAppScript.ReplaceAllString(p, "")
			p = reModulePreload.ReplaceAllString(p, "")
			body := `<main><h1>` + html.EscapeString(title) + `</h1><p>` + html.EscapeString(msg) + `</p><p><a href="/">Browse current deals</a> · <a href="/search">Search src.promo</a></p></main>`
			p = strings.Replace(p, `<div id="root"></div>`, `<div id="root"><div class="wrap ssr">`+headerHTMLFor(lang)+body+footerHTMLFor(lang)+`</div></div>`, 1)
			w.Header().Set("Content-Type", "text/html;charset=UTF-8")
			w.Header().Set("Cache-Control", "no-store")
			w.Header().Set("X-Robots-Tag", "noindex, follow")
			if status == http.StatusServiceUnavailable {
				w.Header().Set("Retry-After", "60")
			}
			w.WriteHeader(status)
			_, _ = w.Write([]byte(p))
		}

		switch {
		case path == "/":
			hot := ssrOffers(upstream, apiLangPath("/api/hot?limit=24", lang))
			content = `<main class="sr-only"><h1>` + html.EscapeString(tGo(lang, "heroTitle")) + `</h1><p>` + html.EscapeString(tGo(lang, "heroText")) + `</p><form role="search" action="` + localizedPath(lang, "/search") + `" method="get" accept-charset="UTF-8">` + charsetMarkerField(lang) + `<label for="site-search">` + html.EscapeString(tGo(lang, "searchDeals")) + `</label><input id="site-search" type="search" name="q" placeholder="` + html.EscapeString(tGo(lang, "searchDeals")) + `"><button type="submit">` + html.EscapeString(tGo(lang, "searchDeals")) + `</button></form><section><h2>How src.promo compares deals</h2><p>src.promo collects offers from partner stores and marketplaces, normalizes titles, prices, currencies, shipping signals and availability, and ranks the same product by the real price a shopper can verify at the store. Discounts are checked against price history when history exists, so an inflated list price does not automatically win the ranking. Each offer page shows the store, current price, previous price when the feed provides one, rating and order signals when available, and links to the same product in other stores so the cheapest option is visible before checkout.</p><p>The catalog covers electronics, home, fashion, beauty, sports, travel, hotels, cars, tours and coupons across multiple countries and languages. Prices can change or expire at the merchant, and shipping, taxes and final terms are always confirmed on the store page before payment. src.promo is not the seller for affiliate offers; when a product is sold directly by the SRC Store, that is labeled on the offer. Affiliate links may earn src.promo a commission at no extra cost to the shopper, and ranking is based on price, discount quality, availability and feed signals rather than commission alone.</p><p>Use search to find a product, open an offer to compare stores, and check the price history and specifications before buying. Store pages group current offers and coupons by merchant, category pages group the strongest current discounts, and travel pages compare partner fares and stays. Editorial and legal pages explain ranking, advertising, privacy, cookies, returns and contact options, and the support team can be reached from the contact page.</p></section><nav aria-label="Popular categories"><h2>Browse by category</h2><a href="/deals/tech">Tech deals</a> <a href="/deals/gaming">Gaming deals</a> <a href="/deals/home">Home deals</a> <a href="/deals/beauty">Beauty deals</a> <a href="/deals/sports">Sports deals</a> <a href="/deals/audio">Audio deals</a> <a href="/stores">All stores</a> <a href="/coupons">Coupons</a></nav><section><h2>` + html.EscapeString(tGo(lang, "hot")) + `</h2>` + offerList(upstream, lang, hot, 24) + `</section></main>`
			schema = itemListSchema(hot, 24) + siteNavigationSchema(lang) + `<script type="application/ld+json">{"@context":"https://schema.org","@type":"WebSite","name":"src.promo","alternateName":"SRC","url":"https://src.promo/","inLanguage":"` + lang + `","publisher":{"@type":"Organization","name":"src.promo","url":"https://src.promo","logo":{"@type":"ImageObject","url":"https://src.promo/src-logo.svg"},"contactPoint":{"@type":"ContactPoint","email":"support@src.promo","contactType":"customer support","url":"https://src.promo/contact"}},"potentialAction":{"@type":"SearchAction","target":"https://src.promo/search?q={search_term_string}","query-input":"required name=search_term_string"}}</script>`
			page = setHead(page, "src.promo — "+tGo(lang, "hot"), tGo(lang, "heroText"), canonicalURL(lang, "/", ""), "")
		case strings.HasPrefix(path, "/offer/"):
			rest := strings.TrimPrefix(path, "/offer/")
			idStr := strings.SplitN(rest, "-", 2)[0]
			if !validOfferID(idStr) {
				writeError(http.StatusNotFound, "Offer not found", "This offer does not exist or is no longer listed on src.promo.")
				return
			}
			body, status := ssrFetchSync(upstream, apiLangPath("/api/offer/"+idStr, lang))
			if status == http.StatusNotFound {
				writeError(http.StatusNotFound, "Offer not found", "This offer does not exist or is no longer listed on src.promo.")
				return
			}
			var d struct {
				Offer ssrOffer `json:"offer"`
			}
			if body == nil || json.Unmarshal(body, &d) != nil || d.Offer.ID == 0 {
				writeError(http.StatusServiceUnavailable, "Offer temporarily unavailable", "src.promo could not load this offer right now. Please retry in a minute.")
				return
			}
			if offerDead(d.Offer) {
				writeError(http.StatusGone, "Offer gone", "This offer is gone or expired and is no longer listed on src.promo.")
				return
			}
			if true {
				o := d.Offer
				if u, err := url.Parse(o.URL); err == nil && u.Path != "" {
					canonPath = u.Path
					if lang != "en" {
						canonPath = strings.TrimPrefix(canonPath, "/"+lang)
					}
					if r.URL.Path != u.Path {
						target := u.Path
						if r.URL.RawQuery != "" {
							target += "?" + r.URL.RawQuery
						}
						http.Redirect(w, r, target, http.StatusMovedPermanently)
						return
					}
				}
				var sim struct {
					Offers      []ssrOffer `json:"offers"`
					SameProduct []ssrOffer `json:"same_product"`
				}
				if sb := ssrFetch(upstream, apiLangPath("/api/offer/"+idStr+"/similar?limit=12", lang)); sb != nil {
					_ = json.Unmarshal(sb, &sim)
				}
				similar := sim.Offers
				comp := comparisonOffers(o, sim.SameProduct)
				if langs := titleScriptLangs(o.Title); langs != nil {
					hreflangOnly = append([]string{"en"}, langs...)
					match := lang == "en"
					for _, l := range langs {
						if l == lang {
							match = true
						}
					}
					if !match {
						noindex = true // untranslated copy in wrong language
					}
				}
				var b strings.Builder
				b.WriteString(`<main><article><h1>` + html.EscapeString(truncateRunes(o.Title, 500)) + `</h1>`)
				if o.HasVideo {
					vsrc := ""
					if o.Video != nil && safeURL(*o.Video) != "" {
						vsrc = *o.Video
					} else if o.VideoHLS != nil && safeURL(*o.VideoHLS) != "" {
						vsrc = *o.VideoHLS
					}
					if vsrc != "" {
						poster := schemaImage(o.Image)
						b.WriteString(`<video controls preload="metadata" playsinline width="720" height="405" poster="` + html.EscapeString(poster) + `" src="` + html.EscapeString(vsrc) + `" aria-label="` + html.EscapeString(truncateRunes(o.Title, 300)) + ` — product video"></video>`)
					}
				}
				gallery := o.Images
				if len(gallery) == 0 && o.Image != "" {
					gallery = []string{o.Image}
				}
				shown := 0
				for _, src := range gallery {
					u := safeURL(src)
					if u == "" || shown >= 12 || deadImage(u) {
						continue
					}
					shown++
					alt := truncateRunes(o.Title, 300) + " — product photo from " + truncateRunes(o.Merchant, 100)
					if len(gallery) > 1 {
						alt += " (" + strconv.Itoa(shown) + ")"
					}
					b.WriteString(`<img src="` + html.EscapeString(webpURL(u, 900)) + `" srcset="` + html.EscapeString(webpSrcSet(u, 360, 540, 720, 900)) + `" sizes="(max-width: 900px) 100vw, 560px" alt="` + html.EscapeString(alt) + `" width="900" height="900" decoding="async" onerror="this.onerror=null;this.removeAttribute('srcset');this.src='https://static.palv.org/shop/image-error.webp';this.style.objectFit='contain';this.style.padding='16%';this.style.boxSizing='border-box'">`)
				}
				b.WriteString(`<p>` + html.EscapeString(truncateRunes(o.Merchant, 200)))
				if o.Category != "" {
					b.WriteString(" · " + html.EscapeString(truncateRunes(o.Category, 200)))
				}
				b.WriteString(`</p><p><strong>` + money(o.Price, langCurrency[lang]) + `</strong>`)
				if o.OldPrice > o.Price && o.DiscountPercent > 0 {
					b.WriteString(" <s>" + moneyConverted(upstream, lang, o.OldPrice, o.Currency) + "</s> " + strconv.Itoa(o.DiscountPercent) + "% off (store list price)")
				}
				b.WriteString(`</p>`)
				// Visible partner-provided signals, matching the schema:
				// rating/availability only when the feed stated them.
				var signals []string
				if o.Rating != nil && o.Rating.Label != "" {
					kind := "Store rating"
					if o.Rating.Kind == "product" {
						kind = "Product rating"
					}
					signals = append(signals, kind+" "+html.EscapeString(truncateRunes(o.Rating.Label, 20))+" (partner-provided)")
				}
				if o.Orders != nil && *o.Orders > 0 {
					signals = append(signals, strconv.Itoa(*o.Orders)+" orders at the store")
				}
				switch schemaAvailability(o) {
				case "https://schema.org/InStock":
					signals = append(signals, "In stock at "+html.EscapeString(truncateRunes(o.Merchant, 200))+" (partner-provided)")
				case "https://schema.org/OutOfStock":
					signals = append(signals, "Out of stock at "+html.EscapeString(truncateRunes(o.Merchant, 200))+" (partner-provided)")
				case "https://schema.org/PreOrder":
					signals = append(signals, "Pre-order at "+html.EscapeString(truncateRunes(o.Merchant, 200))+" (partner-provided)")
				case "https://schema.org/BackOrder":
					signals = append(signals, "Back order at "+html.EscapeString(truncateRunes(o.Merchant, 200))+" (partner-provided)")
				case "https://schema.org/LimitedAvailability":
					signals = append(signals, "Limited availability at "+html.EscapeString(truncateRunes(o.Merchant, 200))+" (partner-provided)")
				}
				if len(signals) > 0 {
					b.WriteString(`<p>` + strings.Join(signals, " · ") + `</p>`)
				}
				if o.Description != "" {
					b.WriteString(`<section><h2>` + html.EscapeString(tGo(lang, "aboutProduct")) + `</h2>`)
					for _, para := range strings.Split(truncateRunes(o.Description, 10000), "\n") {
						if strings.TrimSpace(para) != "" {
							b.WriteString(`<p>` + html.EscapeString(para) + `</p>`)
						}
					}
					if o.DescriptionSource == "store" {
						b.WriteString(`<p>Description and photos provided by ` + html.EscapeString(truncateRunes(o.Merchant, 200)) + `.</p>`)
					}
					b.WriteString(`</section>`)
				}
				if len(o.Specs) > 0 {
					b.WriteString(`<section><h2>` + html.EscapeString(tGo(lang, "specifications")) + `</h2><dl>`)
					specKeys := make([]string, 0, len(o.Specs))
					for k := range o.Specs {
						specKeys = append(specKeys, k)
					}
					sort.Strings(specKeys)
					for i, k := range specKeys {
						if i >= 50 {
							break
						}
						b.WriteString(`<dt>` + html.EscapeString(truncateRunes(k, 100)) + `</dt><dd>` + html.EscapeString(truncateRunes(o.Specs[k], 1000)) + `</dd>`)
					}
					b.WriteString(`</dl></section>`)
				}
				b.WriteString(`<p>Price and availability are confirmed at the store before payment.</p>`)
				b.WriteString(`<p><a href="` + html.EscapeString(safeHref(o.GoURL, safeHref(o.URL, "/"))) + `" rel="nofollow sponsored noopener">` + html.EscapeString(tGo(lang, "viewDeal")) + ` — ` + html.EscapeString(truncateRunes(o.Merchant, 200)) + `</a></p></article>`)
				if len(comp) >= 2 {
					b.WriteString(`<section><h2>Compare prices across stores</h2><p>Same product in ` + strconv.Itoa(len(comp)) + ` stores, cheapest first. src.promo compares partner-store prices; checkout, shipping and returns happen at the store.</p><table><thead><tr><th>Store</th><th>Price</th><th></th></tr></thead><tbody>`)
					for _, r := range comp {
						cur := ""
						if r.ID == o.ID {
							cur = " (this offer)"
						}
						b.WriteString(`<tr><td><a href="` + html.EscapeString(safeHref(r.URL, "/")) + `">` + html.EscapeString(truncateRunes(r.Merchant, 200)) + `</a>` + cur + `</td><td>` + money(r.Price, r.Currency) + `</td><td><a href="` + html.EscapeString(safeHref(r.GoURL, safeHref(r.URL, "/"))) + `" rel="nofollow sponsored noopener">View deal</a></td></tr>`)
					}
					b.WriteString(`</tbody></table></section>`)
				}
				if len(similar) > 0 {
					b.WriteString(`<section><h2>` + html.EscapeString(tGo(lang, "similar")) + `</h2>` + offerList(upstream, lang, similar, 12) + `</section>`)
				}
				b.WriteString(`</main>`)
				content = b.String()
				crumbs := [][2]string{{"Home", canonicalURL(lang, "/", "")}}
				if slugify(o.Category) != "" {
					crumbs = append(crumbs, [2]string{truncateRunes(o.Category, 200), canonicalURL(lang, "/deals/"+slugify(o.Category), "")})
				}
				crumbs = append(crumbs, [2]string{truncateRunes(o.Title, 500), safeHref(o.URL, canonicalURL(lang, path, ""))})
				schema = productSchema(o, sim.SameProduct) + breadcrumbSchema(crumbs)
				desc := truncateRunes(o.Description, 300)
				if titleScriptLangs(o.Title) != nil && lang != "en" {
					desc = ""
				}
				if desc == "" {
					desc = truncateRunes(o.Title, 200) + " — " + money(o.Price, langCurrency[lang]) + " · " + truncateRunes(o.Merchant, 100) + " · src.promo"
				}
				page = setProductMeta(setHead(page, truncateRunes(o.Title, 300)+" — "+money(o.Price, langCurrency[lang])+" | src.promo", desc, safeHref(o.URL, canonicalURL(lang, path, "")), schemaImage(o.Image)), o)
			}

		case path == "/visual-search":
			noindex = true
			content = `<main><h1>Search by photo or link</h1><p>Upload a product photo to find visually similar offers, or paste a product link and src.promo reads its title, brand and model to search live matches. Photos are processed in memory and never stored.</p></main>`
			page = setHead(page, "Search by photo or link | src.promo", "Find similar deals from a product photo or a pasted product link on src.promo.", "https://src.promo/visual-search", "")
		case path == "/deals" || path == "/products":
			if path == "/products" {
				target := canonicalURL(lang, "/deals", "")
				if r.URL.RawQuery != "" {
					target += "?" + r.URL.RawQuery
				}
				http.Redirect(w, r, target, http.StatusMovedPermanently)
				return
			}
			hot := ssrOffers(upstream, apiLangPath("/api/hot?limit=50", lang))
			content = `<main><h1>Hot deals on SRC</h1><p>Current offers from partner stores on src.promo, ranked by real price drops, feed orders and discount. Prices and availability are confirmed at the store.</p><nav aria-label="Deal categories"><a href="/deals/tech">Tech deals</a> <a href="/deals/gaming">Gaming deals</a> <a href="/deals/home">Home deals</a> <a href="/deals/fashion">Fashion deals</a> <a href="/stores">All stores</a></nav><section><h2>Hot right now</h2>` + offerList(upstream, lang, hot, 50) + `</section></main>`
			schema = collectionSchema("Hot deals on SRC", "Current hot deals from partner stores on src.promo, ranked by real price drops and discount.", canonicalURL(lang, "/deals", ""), hot) + breadcrumbSchema([][2]string{{"Home", canonicalURL(lang, "/", "")}, {"Deals", canonicalURL(lang, "/deals", "")}})
			page = setHead(page, "Hot deals & best offers | SRC src.promo", "Today's hot deals from partner stores, ranked by real price drops, orders and discount. Prices confirmed at the store.", canonicalURL(lang, "/deals", ""), "")
		case path == "/stores":
			var sd struct {
				Stores []struct {
					Name   string `json:"name"`
					Slug   string `json:"slug"`
					Offers int    `json:"offers"`
				} `json:"stores"`
			}
			if body := ssrFetch(upstream, apiLangPath("/api/stores?limit=200", lang)); body != nil {
				_ = json.Unmarshal(body, &sd)
			}
			var b strings.Builder
			b.WriteString(`<main><h1>Stores on src.promo</h1><p>Partner stores on SRC. Open a store to see its current offers, biggest discounts and coupons. Prices are confirmed at the store.</p><ul>`)
			shown := 0
			for _, st := range sd.Stores {
				if shown >= 200 || !slugRe.MatchString(st.Slug) || len(st.Slug) > 100 || st.Name == "" {
					continue
				}
				shown++
				b.WriteString(`<li><a href="/stores/` + html.EscapeString(st.Slug) + `">` + html.EscapeString(truncateRunes(st.Name, 200)) + ` deals</a>`)
				if st.Offers > 0 {
					b.WriteString(` — ` + strconv.Itoa(st.Offers) + ` offers`)
				}
				b.WriteString(`</li>`)
			}
			b.WriteString(`</ul></main>`)
			if shown == 0 {
				noindex = true
			}
			content = b.String()
			schema = breadcrumbSchema([][2]string{{"Home", canonicalURL(lang, "/", "")}, {"Stores", canonicalURL(lang, "/stores", "")}})
			page = setHead(page, "Stores, deals & coupons | SRC src.promo", "Browse partner stores on SRC: current offers, biggest discounts and coupons by store. Prices confirmed at the store.", canonicalURL(lang, "/stores", ""), "")
		case strings.HasPrefix(path, "/stores/"):
			slug := strings.Trim(strings.TrimPrefix(path, "/stores/"), "/")
			var d struct {
				Store struct {
					Name               string `json:"name"`
					Offers             int    `json:"offers"`
					MaxDiscountPercent int    `json:"max_discount_percent"`
					Trending           int    `json:"trending"`
					Categories         []struct {
						Slug   string `json:"slug"`
						Label  string `json:"label"`
						Offers int    `json:"offers"`
					} `json:"categories"`
				} `json:"store"`
				Event *struct {
					Name     string `json:"name"`
					StartsAt string `json:"starts_at"`
					Live     bool   `json:"live"`
				} `json:"event"`
				Coupons []struct {
					Title     string `json:"title"`
					Code      string `json:"code"`
					ExpiresAt string `json:"expires_at"`
				} `json:"coupons"`
				Best             []ssrOffer `json:"best"`
				BiggestDiscounts []ssrOffer `json:"biggest_discounts"`
				TrendingOffers   []ssrOffer `json:"trending_offers"`
				Offers           []ssrOffer `json:"offers"`
			}
			if slugRe.MatchString(slug) && len(slug) <= 100 {
				if body := ssrFetch(upstream, apiLangPath("/api/store/"+url.PathEscape(slug)+"?limit=24", lang)); body != nil {
					_ = json.Unmarshal(body, &d)
				}
			}
			if d.Store.Name == "" {
				noindex = true // unknown store: never an indexable soft 404
			}
			name := truncateRunes(d.Store.Name, 200)
			if name == "" {
				name = titleCase(truncateRunes(slug, 100))
			}
			var b strings.Builder
			b.WriteString(`<main><h1>` + html.EscapeString(name) + ` deals</h1><p>Best ` + html.EscapeString(name) + ` offers right now on src.promo, ranked by real price drops, feed orders and discount. Prices confirmed at the store.</p>`)
			if d.Store.Offers > 0 {
				b.WriteString(`<p>` + strconv.Itoa(d.Store.Offers) + ` offers`)
				if d.Store.MaxDiscountPercent > 0 {
					b.WriteString(`, up to ` + strconv.Itoa(d.Store.MaxDiscountPercent) + `% off versus the store list price`)
				}
				if d.Store.Trending > 0 {
					b.WriteString(`, ` + strconv.Itoa(d.Store.Trending) + ` trending (1,000+ feed orders)`)
				}
				b.WriteString(`.</p>`)
			}
			if d.Event != nil {
				if d.Event.Live {
					b.WriteString(`<p>` + html.EscapeString(truncateRunes(d.Event.Name, 200)) + ` is live today (` + html.EscapeString(truncateRunes(d.Event.StartsAt, 100)) + `).</p>`)
				} else {
					b.WriteString(`<p>` + html.EscapeString(truncateRunes(d.Event.Name, 200)) + ` starts ` + html.EscapeString(truncateRunes(d.Event.StartsAt, 100)) + `.</p>`)
				}
			}
			if len(d.Store.Categories) > 0 {
				b.WriteString(`<nav aria-label="Categories">`)
				for i, c := range d.Store.Categories {
					if i >= 50 || !slugRe.MatchString(c.Slug) || len(c.Slug) > 100 {
						continue
					}
					b.WriteString(`<a href="/deals/` + html.EscapeString(c.Slug) + `">` + html.EscapeString(truncateRunes(c.Label, 200)) + `</a> `)
				}
				b.WriteString(`</nav>`)
			}
			if len(d.Coupons) > 0 {
				b.WriteString(`<section><h2>` + html.EscapeString(name) + ` coupons</h2>`)
				for i, c := range d.Coupons {
					if i >= 50 {
						break
					}
					b.WriteString(`<article><h3>` + html.EscapeString(truncateRunes(c.Title, 300)) + `</h3><p>Code: <code>` + html.EscapeString(truncateRunes(c.Code, 100)) + `</code>`)
					if c.ExpiresAt != "" {
						b.WriteString(` · valid until ` + html.EscapeString(truncateRunes(c.ExpiresAt, 100)))
					}
					b.WriteString(`</p></article>`)
				}
				b.WriteString(`</section>`)
			}
			if len(d.Best) > 0 {
				b.WriteString(`<section><h2>Best ` + html.EscapeString(name) + ` deals right now</h2>` + offerList(upstream, lang, d.Best, 12) + `</section>`)
			}
			if len(d.BiggestDiscounts) > 0 {
				b.WriteString(`<section><h2>Biggest discounts</h2>` + offerList(upstream, lang, d.BiggestDiscounts, 12) + `</section>`)
			}
			if len(d.TrendingOffers) > 0 {
				b.WriteString(`<section><h2>Trending at this store</h2>` + offerList(upstream, lang, d.TrendingOffers, 12) + `</section>`)
			}
			b.WriteString(`</main>`)
			content = b.String()
			desc := "Best " + name + " deals, biggest discounts, trending offers and coupons on src.promo. Prices confirmed at the store."
			if d.Store.Offers > 0 {
				desc = strconv.Itoa(d.Store.Offers) + " " + name + " offers on SRC — best deals, biggest discounts, trending products and coupons. Prices confirmed at the store."
			}
			schema = collectionSchema(name+" deals", desc, canonicalURL(lang, path, ""), d.Best) + breadcrumbSchema([][2]string{{"Home", canonicalURL(lang, "/", "")}, {name + " deals", canonicalURL(lang, path, "")}})
			page = setHead(page, name+" deals, coupons & best offers | src.promo", desc, canonicalURL(lang, path, ""), "")
		case path == "/deals" || path == "/deals/hot" || path == "/deals/recommended":
			// Full section listing behind the home "Show all" links.
			// Same ranking as the home carousel, paged in React; SSR
			// ships the first block. Noindex: it duplicates the home
			// ranking, the offer pages are the indexable surface.
			noindex = true
			api := "/api/hot?limit=50"
			name := "Hot deals"
			if path == "/deals/recommended" {
				api = "/api/recommendations?limit=50"
				name = "Recommended deals"
			}
			offers := ssrOffers(upstream, apiLangPath(api, lang))
			content = `<main><h1>` + name + `</h1><p>Current offers from partner stores, biggest real discount first. Prices confirmed at the store.</p>` + offerList(upstream, lang, offers, 50) + `</main>`
			schema = itemListSchema(offers, 50)
			page = setHead(page, name+" | src.promo", name+" from partner stores on src.promo, biggest real discount first. Prices confirmed at the store.", canonicalURL(lang, path, ""), "")
		case strings.HasPrefix(path, "/deals/") || strings.HasPrefix(path, "/products/"):
			topic := truncateRunes(strings.Trim(strings.TrimPrefix(strings.TrimPrefix(path, "/deals/"), "/products/"), "/"), 100)
			q := strings.ReplaceAll(topic, "-", " ")
			offers := ssrOffers(upstream, apiLangPath("/api/search?q="+url.QueryEscape(q)+"&limit=50", lang))
			if len(offers) == 0 {
				noindex = true // empty topic: no indexable soft 404
			}
			name := titleCase(topic)
			kindLabel := "deals"
			if strings.HasPrefix(path, "/stores/") {
				kindLabel = "store deals"
			}
			content = `<main><h1>` + html.EscapeString(name) + ` ` + kindLabel + `</h1><p>Best offers for ` + html.EscapeString(name) + ` from partner stores, biggest real discount first. Prices confirmed at the store.</p>` + offerList(upstream, lang, offers, 50) + `</main>`
			schema = collectionSchema(name+" "+kindLabel+" on SRC", "Best "+name+" offers, prices and discounts from partner stores on src.promo.", canonicalURL(lang, path, ""), offers) + breadcrumbSchema([][2]string{{"Home", canonicalURL(lang, "/", "")}, {name, canonicalURL(lang, path, "")}})
			page = setHead(page, name+" "+kindLabel+" & best offers | SRC src.promo", "Best "+name+" offers today: prices and discounts from partner stores, biggest real discount first. Prices confirmed at the store.", canonicalURL(lang, path, ""), "")
		case path == "/search":
			noindex = true
			q := truncateRunes(strings.TrimSpace(fixSearchCharset(r)), 200)
			if q != "" {
				offers := ssrOffers(upstream, apiLangPath("/api/search?q="+url.QueryEscape(q)+"&limit=50", lang))
				content = `<main><h1>Results for ` + html.EscapeString(q) + `</h1>` + offerList(upstream, lang, offers, 50) + `</main>`
				schema = itemListSchema(offers, 50)
				page = setHead(page, q+" deals & best offers | SRC src.promo", "Best offers for "+q+" from partner stores on SRC, ranked by real discount.", canonicalURL(lang, "/search", q), "")
			} else {
				content = `<main><h1>Search deals</h1><p>Search products, travel, hotels, cars and coupons from partner stores.</p></main>`
			}
		case path == "/coupons" || strings.HasPrefix(path, "/coupons/"):
			storeSlug := strings.Trim(strings.TrimPrefix(path, "/coupons/"), "/")
			if storeSlug != "" && slugRe.MatchString(storeSlug) && len(storeSlug) <= 100 {
				var sd struct {
					Store struct {
						Name string `json:"name"`
					} `json:"store"`
					Coupons []struct {
						Title     string `json:"title"`
						Code      string `json:"code"`
						ExpiresAt string `json:"expires_at"`
					} `json:"coupons"`
					Best []ssrOffer `json:"best"`
				}
				if body := ssrFetch(upstream, apiLangPath("/api/store/"+url.PathEscape(storeSlug)+"?limit=24", lang)); body != nil {
					_ = json.Unmarshal(body, &sd)
				}
				name := truncateRunes(sd.Store.Name, 200)
				if name == "" {
					noindex = true
					name = titleCase(storeSlug)
				}
				var b strings.Builder
				b.WriteString(`<main><h1>` + html.EscapeString(name) + ` coupons and promotions</h1>`)
				for i, c := range sd.Coupons {
					if i >= 50 {
						break
					}
					b.WriteString(`<article><h2>` + html.EscapeString(truncateRunes(c.Title, 300)) + `</h2><p>Code: <code>` + html.EscapeString(truncateRunes(c.Code, 100)) + `</code></p></article>`)
				}
				if len(sd.Best) > 0 {
					b.WriteString(`<section><h2>Best ` + html.EscapeString(name) + ` deals</h2>` + offerList(upstream, lang, sd.Best, 12) + `</section>`)
				}
				b.WriteString(`</main>`)
				content = b.String()
				schema = itemListSchema(sd.Best, 12)
				page = setHead(page, name+" coupons and promotions | src.promo", "Current "+name+" coupons, promotions and best deals on src.promo. Prices confirmed at the store.", canonicalURL(lang, path, ""), "")
			} else {
				hot := ssrOffers(upstream, apiLangPath("/api/hot?limit=8", lang))
				content = `<main><h1>Coupons and promotions</h1><p>Current promotions and discounted offers from partner stores.</p>` + offerList(upstream, lang, hot, 8) + `</main>`
				schema = itemListSchema(hot, 8)
				page = setHead(page, "Coupons and promotions | src.promo", "Coupons, promotions and discounted offers from partner stores on src.promo.", "https://src.promo/coupons", "")
			}
		default:
			if kind0 := strings.Trim(path, "/"); kind0 == "account" || strings.HasPrefix(path, "/account/") || kind0 == "login" || kind0 == "signup" || kind0 == "sign-up" {
				noindex = true
				content = `<main><h1>` + html.EscapeString(titleCase(strings.ReplaceAll(kind0, "-", " "))) + `</h1><p>Your src.promo account: favorites, purchases, tracking, reviews and support.</p></main>`
				page = setHead(page, titleCase(strings.ReplaceAll(kind0, "-", " "))+" | src.promo", "Your src.promo account: favorites, purchases, tracking, reviews and support.", canonicalURL(lang, path, ""), "")
				break
			}
			// travel, flights, hotels, cars, tours, disclosure
			section := strings.Trim(path, "/")
			parts := strings.SplitN(section, "/", 2)
			kind := parts[0]
			place := ""
			if len(parts) > 1 {
				place = titleCase(truncateRunes(parts[1], 100))
			}
			apiKinds := map[string]string{"travel": "travel", "flights": "travel", "hotels": "hotels", "cars": "cars", "tours": "tours"}
			var offers []ssrOffer
			if apiKind, ok := apiKinds[kind]; ok {
				offers = ssrOffers(upstream, apiLangPath("/api/"+apiKind+"?limit=12", lang))
			}
			if _, known := apiKinds[kind]; !known && kind != "disclosure" {
				noindex = true
			}
			name := titleCase(kind)
			if place != "" {
				name += " in " + place
			}
			secTitle, secDesc := name+" deals & best offers | SRC src.promo", "Best "+strings.ToLower(name)+" offers from partner stores on SRC, ranked by real discount. Prices confirmed at the store."
			switch kind {
			case "travel":
				secTitle, secDesc = "Travel deals: flights, hotels & tours | SRC src.promo", "Travel offers from partner sites: flights, hotels, car rental and tours with real discounts. Prices confirmed at booking."
			case "flights":
				secTitle, secDesc = "Cheap flights & airfare deals | SRC src.promo", "Flight offers from partner sites, ranked by real discount. Final fare and baggage confirmed at booking."
			case "hotels":
				secTitle, secDesc = "Hotel deals & cheap stays | SRC src.promo", "Hotel offers from partner sites with real discounts. Final price, taxes and cancellation confirmed at booking."
			case "cars":
				secTitle, secDesc = "Car rental deals | SRC src.promo", "Car rental offers from partner sites, ranked by real discount. Final price and terms confirmed at booking."
			case "tours":
				secTitle, secDesc = "Tours & activities deals | SRC src.promo", "Tour and activity offers from partner sites with real discounts. Availability confirmed at booking."
			case "disclosure":
				secTitle, secDesc = "Affiliate disclosure | SRC src.promo", "How SRC earns affiliate commission at no extra cost to you, and how deal ranking stays independent of commission."
			}
			if place != "" && kind != "disclosure" {
				secTitle = name + " deals & best offers | SRC src.promo"
			}
			if lang != "en" {
				secTitle = tGo(lang, kind) + " | SRC src.promo"
				if kind == "disclosure" {
					secTitle = tGo(lang, "fullDisclosure") + " | SRC src.promo"
				}
				if place != "" {
					secTitle = tGo(lang, kind) + " — " + place + " | SRC src.promo"
				}
				secDesc = tGo(lang, "heroText")
			}
			content = `<main><h1>` + html.EscapeString(name) + `</h1><p>` + html.EscapeString(secDesc) + `</p>` + offerList(upstream, lang, offers, 12) + `</main>`
			schema = itemListSchema(offers, 12)
			page = setHead(page, secTitle, secDesc, canonicalURL(lang, path, ""), "")
		}

		if content == "" {
			base.handler()(w, r)
			return
		}
		page = strings.Replace(page, `<div id="root"></div>`, `<div id="root"><div class="wrap ssr">`+headerHTMLFor(lang)+content+footerHTMLFor(lang)+`</div></div>`, 1)
		pageNum, _ := strconv.Atoi(r.URL.Query().Get("page"))
		page = localizeHead(page, lang, path, truncateRunes(strings.TrimSpace(r.URL.Query().Get("q")), 200), canonPath, pageNum)
		if noindex {
			page = strings.Replace(page, `<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">`, `<meta name="robots" content="noindex,follow">`, 1)
			page = reCanon.ReplaceAllString(page, "")
			page = reHreflang.ReplaceAllString(page, "")
		} else if hreflangOnly != nil {
			page = reHreflang.ReplaceAllString(page, "")
			var hb strings.Builder
			for _, l := range hreflangOnly {
				hb.WriteString(`<link rel="alternate" hreflang="` + l + `" href="` + html.EscapeString(canonicalURL(l, canonPath, "")) + `">`)
			}
			hb.WriteString(`<link rel="alternate" hreflang="x-default" href="` + html.EscapeString(canonicalURL("en", canonPath, "")) + `">`)
			page = strings.Replace(page, "</head>", hb.String()+"</head>", 1)
		}
		if schema != "" {
			page = strings.Replace(page, "</head>", schema+"</head>", 1)
		}
		// Short edge cache: prices refresh, bots still get fast HTML.
		newAsset("text/html;charset=UTF-8", htmlCache, []byte(page)).handler()(w, r)
	}
}
