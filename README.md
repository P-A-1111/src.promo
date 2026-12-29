# src.promo

[![License: AGPL-3.0](https://img.shields.io/github/license/P-A-1111/src.promo)](LICENSE)
[![Stars](https://img.shields.io/github/stars/P-A-1111/src.promo?style=flat)](https://github.com/P-A-1111/src.promo/stargazers)
[![Forks](https://img.shields.io/github/forks/P-A-1111/src.promo?style=flat)](https://github.com/P-A-1111/src.promo/forks)
[![Issues](https://img.shields.io/github/issues/P-A-1111/src.promo)](https://github.com/P-A-1111/src.promo/issues)
[![Last commit](https://img.shields.io/github/last-commit/P-A-1111/src.promo)](https://github.com/P-A-1111/src.promo/commits/main)
[![Repo size](https://img.shields.io/github/repo-size/P-A-1111/src.promo)](https://github.com/P-A-1111/src.promo)
[![Top language](https://img.shields.io/github/languages/top/P-A-1111/src.promo)](https://github.com/P-A-1111/src.promo)
[![Website](https://img.shields.io/website?url=https%3A%2F%2Fsrc.promo&label=src.promo)](https://src.promo)


Price-comparison and deals site: Go server (SSR, SEO, WebSocket live
sections, MCP endpoint) plus a React/Vite front end (HeroUI, React Aria,
Untitled UI components, MapLibre, ONNX Runtime Web visual search).

## Layout
- `go/` — Go server, embedded dist, CSP, sitemaps, schema, WebSocket.
- `react/` — Vite apps: institutional site and deals app (`src/deals/`).

## Run locally
1. Copy `.env.example` to `.env` and fill your own values. No real
   secrets, feed URLs with tokens, or credentials are in this repo.
2. Front end: `cd react && npm install && npm run build:deals`
3. Server: `cd go && go run .` (listens on `PORT`, default 9450).

Affiliate feeds, checkout, auth and analytics are optional integrations
configured only through environment variables.

- `php/` — PHP site engine: catalog import, affiliate feeds, search,
  recommendations, travel, Merchant sync and account endpoints. All
  credentials, feed URLs and partner ids come from environment variables
  (see `.env.example`); none are committed.

## License

AGPL-3.0-only. If you run a modified version as a network service, you
must offer its source code to its users. See `LICENSE`.

- `assets/brand/` — logo and brand source files. Runtime copies served by
  the Go server live in `go/brand/` (the Apple merchantid association file
  there is intentionally blank; fill it only on your own deployment).

## Maintenance

Dependabot opens weekly dependency update pull requests. The
`Dependabot auto-merge` workflow approves and squash-merges them once
every other check on the pull request is green; if a check fails, the
pull request stays open. The default branch is protected by a ruleset
(pull request with one approval, no force pushes or deletion), with a
bypass for repository admins so maintainers can still push directly.

## Trademark

The AGPL-3.0 license covers the code only and grants no trademark rights.
SRC, src.promo, the SRC logo and the service's visual identity are the
exclusive property of the owner and may not be used commercially, or as
the name or branding of any fork or deployment, without the owner's prior
written authorization. Forks must rebrand. See `TRADEMARK.md`.

## Translations

UI strings live in `react/src/locales/<lang>.json` — one JSON file per
language (en, pt, es, fr, de, it, ja, ko, zh, ar, hi, ru, tr, nl, pl),
all with the same keys. To improve or add a translation, edit the JSON
file for that language; `react/src/i18n.ts` imports them and falls back
to English for any missing key. Product titles and descriptions are not
in these files — they come from partner feeds and are translated by the
PHP engine.

## Open source used

This project is built on open source software. Main pieces, each under
its own license (see `react/package.json`, `go/go.mod` and the credits
page on the site for the full list):

- [React](https://react.dev) and React DOM (MIT) — UI runtime
- [Vite](https://vite.dev) (MIT) and [TypeScript](https://www.typescriptlang.org) (Apache-2.0) — build and types
- [Tailwind CSS](https://tailwindcss.com) (MIT) — styling
- [HeroUI](https://www.heroui.com) (Apache-2.0) — component library
- [React Aria Components](https://react-spectrum.adobe.com/react-aria/) (Apache-2.0) — accessible primitives
- [Untitled UI](https://www.untitledui.com) icons and copy-in components (MIT)
- [Radix UI](https://www.radix-ui.com) Scroll Area (MIT)
- [cmdk](https://github.com/dip/cmdk) (MIT) — command/search palette
- [Motion](https://motion.dev) (MIT) — animation
- [MapLibre GL JS](https://maplibre.org) (BSD-3-Clause) — travel maps
- [ONNX Runtime Web](https://onnxruntime.ai) (MIT) — in-browser visual search (MobileCLIP/DINOv2 models)
- [Vidstack](https://www.vidstack.io) (MIT) — video player
- [vanilla-cookieconsent](https://github.com/orestbida/cookieconsent) (MIT) — consent banner
- [accessible-web-widget](https://github.com/ifrederico/accessible-web-widget) (MIT) — accessibility widget
- [FingerprintJS](https://github.com/fingerprintjs/fingerprintjs) (MIT) — device signals
- [react-infinite-calendar](https://github.com/clauderic/react-infinite-calendar) (MIT) — travel date picker
- [react-rating](https://github.com/smastrom/react-rating) (MIT), [clsx](https://github.com/lukeed/clsx) (MIT), [tailwind-merge](https://github.com/dcastil/tailwind-merge) (MIT)
- [Go](https://go.dev) (BSD-3-Clause) and [Gorilla WebSocket](https://github.com/gorilla/websocket) (BSD-2-Clause) — server
- [PHP](https://www.php.net) (PHP License) and [SQLite](https://www.sqlite.org) (public domain) — catalog engine and database
- [Typesense](https://typesense.org) (GPL-3.0), [Gorse](https://gorse.io) (Apache-2.0), [Matomo](https://matomo.org) (GPL-3.0) and [LibreTranslate](https://libretranslate.com) (AGPL-3.0) — search, recommendations, analytics and translation services the engine talks to
- [Inter](https://rsms.me/inter/) and other self-hosted fonts (SIL OFL 1.1)

Third-party components remain under their own licenses; the AGPL-3.0
license of this repo covers this project's code only.

## Project docs

- `ARCHITECTURE.md` — how the Go server, React front end and PHP engine
  fit together, and the product rules baked into the code (no invented
  data, expired offers return 410, geo-scoped consent).
- `CONTRIBUTING.md` — setup, translation contributions, and the rules a
  pull request must respect.
- `SECURITY.md` — how to report a vulnerability privately, scope, and
  the hardening already in place (CSP nonce + strict-dynamic, SRI, no
  secrets in repo).
- `CODE_OF_CONDUCT.md` — short version: be decent.
- `SUPPORT.md` — where site help, bugs and security reports go.
- `TRADEMARK.md` — AGPL covers the code, not the SRC brand; forks
  rebrand and commercial use of the name/logo needs prior written
  authorization from the owner.


## Contributors

[![Contributors](https://contrib.rocks/image?repo=P-A-1111/src.promo)](https://github.com/P-A-1111/src.promo/graphs/contributors)

## Star history

[![Star History Chart](https://api.star-history.com/svg?repos=P-A-1111/src.promo&type=Date)](https://star-history.com/#P-A-1111/src.promo&Date)
