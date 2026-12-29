# src.promo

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
