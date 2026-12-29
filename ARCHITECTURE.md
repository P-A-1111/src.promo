# Architecture

src.promo is a price-comparison and deals site. Three parts, one repo:

## Go server (`go/`)

The public face. Server-side rendering for SEO (titles, canonical,
hreflang for 15 languages, Product/Offer/VideoObject schema only from
real feed data), sitemaps (offers in batches, coupons, images, videos),
`robots.txt`, `llms.txt`, and an MCP endpoint (`/mcp`) plus agent
discovery files so AI agents can search the catalog without scraping.
Live sections (hot deals, recommendations, categories, price updates)
stream over one WebSocket per visitor with HTTP fallback. Strict CSP
with nonce + `strict-dynamic` and SRI on first-party assets. Expired
offers return `410 Gone`.

## React front end (`react/`)

Two Vite apps: the deals app (`src/deals/`) and the institutional site.
HeroUI + React Aria + Untitled UI components, MapLibre for travel maps,
ONNX Runtime Web (MobileCLIP/DINOv2) for in-browser photo search — the
photo never leaves the device. UI translations are JSON files in
`src/locales/`, one per language. JS/CSS are served from a static host
with long cache; product images go through a WebP converter cached at
the edge, never stored on the origin.

## PHP engine (`php/`)

The catalog brain: affiliate feed import and normalization, search
(Typesense), recommendations (Gorse) with consent-gated device/IP
signals, translation cache (LibreTranslate), travel search, Google
Merchant sync (only rich, valid listings with real shipping), account
endpoints and price history, all on SQLite. Every credential, feed URL
and partner id comes from environment variables.

## Product rules baked into the code

- No invented prices, ratings, shipping or stock — unknown means empty.
- Dropshipping "Selected" products are hand-picked, sold by SRC with an
  embedded, human-confirmed checkout; everything else is an affiliate
  link confirmed at the store.
- Consent: EEA/UK visitors get a real opt-in before ads/analytics;
  elsewhere they run as part of the free service with an always-on
  opt-out (Privacy Choices, Global Privacy Control).
- The brand is not open source: AGPL covers code, `TRADEMARK.md` covers
  the SRC name and identity. Forks rebrand.

## Open source

Built on React, Vite, TypeScript, Tailwind CSS, HeroUI, React Aria,
Untitled UI, MapLibre, ONNX Runtime Web, Vidstack, Go, Gorilla
WebSocket, PHP, SQLite, Typesense, Gorse, Matomo and LibreTranslate —
full credits with licenses in the README.
