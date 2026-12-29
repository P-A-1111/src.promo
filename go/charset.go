package main

// Charset marker (Amazon-style __mk_ field): the search form carries a
// hidden value full of non-ASCII characters for the page language. If it
// arrives mangled, the browser/proxy submitted the form in the wrong
// encoding, so the query likely arrived mangled too: log it and try to
// repair classic UTF-8-as-Latin1 mojibake before searching. Never block.

import (
	"log"
	"net/http"
	"strings"
	"unicode/utf8"
)

var charsetMarkers = map[string]string{
	"en": "café résumé naïve",
	"pt": "coração manhã açaí",
	"es": "niño mañana corazón",
	"fr": "forêt hôtel café",
	"de": "straße grün frühstück",
	"it": "città perché caffè",
	"ja": "桜 寿司 東京",
	"ko": "바다 하늘 커피",
	"zh": "月亮 咖啡 山水",
	"ar": "قهوة بحر شمس",
	"hi": "चाय बारिश किताब",
	"ru": "море кофе зима",
	"tr": "ağaç güneş kahve",
	"nl": "café ideeën zee",
	"pl": "żaba łódź gęś",
}

func charsetMarker(lang string) (name, value string) {
	v, ok := charsetMarkers[lang]
	if !ok {
		lang, v = "en", charsetMarkers["en"]
	}
	return "__mk_" + lang, v
}

func charsetMarkerField(lang string) string {
	name, value := charsetMarker(lang)
	return `<input type="hidden" name="` + name + `" value="` + value + `">`
}

// repairMojibake reinterprets runes <= U+00FF as raw bytes; if that yields
// valid UTF-8 different from the input, the input was UTF-8 decoded as
// Latin-1 somewhere along the way.
func repairMojibake(s string) string {
	if !strings.ContainsAny(s, "ÃÂ�") {
		return s
	}
	b := make([]byte, 0, len(s))
	for _, r := range s {
		if r > 0xFF {
			return s
		}
		b = append(b, byte(r))
	}
	if utf8.Valid(b) && string(b) != s {
		return string(b)
	}
	return strings.ReplaceAll(s, "�", "")
}

// fixSearchCharset checks the marker on a search request, logs a broken
// submission, strips marker params, and returns the (possibly repaired)
// query. Safe to call when no marker is present.
func fixSearchCharset(r *http.Request) string {
	q := r.URL.Query()
	broken := false
	for key, vals := range q {
		if !strings.HasPrefix(key, "__mk_") {
			continue
		}
		lang := strings.TrimPrefix(key, "__mk_")
		if want, ok := charsetMarkers[lang]; !ok || len(vals) == 0 || vals[0] != want {
			broken = true
		}
		q.Del(key)
	}
	query := q.Get("q")
	if broken || !utf8.ValidString(query) {
		fixed := repairMojibake(query)
		log.Printf("charset marker broken path=%s repaired=%v", r.URL.Path, fixed != query)
		query = fixed
		q.Set("q", query)
	}
	r.URL.RawQuery = q.Encode()
	return query
}
