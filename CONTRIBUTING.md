# Contributing to src.promo

Thanks for helping. This repo is the code behind a price-comparison and
deals site: a Go server (SSR, SEO, WebSocket live sections, MCP
endpoint), a React/Vite front end, and a PHP catalog engine.

## Before you start

- The code is AGPL-3.0-only. By contributing you agree your contribution
  is licensed under the same terms.
- The SRC name, logo and visual identity are **not** part of the license.
  See `TRADEMARK.md`. Forks and deployments must rebrand.
- Never commit secrets. Credentials, feed URLs with tokens, partner ids
  and API keys belong in `.env` (see `.env.example`), never in code,
  tests, screenshots or commit messages.

## Ways to contribute

- **Translations** — UI strings live in `react/src/locales/<lang>.json`,
  one file per language, same keys everywhere. Fix or add a language by
  editing/adding a JSON file and registering it in `react/src/i18n.ts`.
- **Bug reports** — use the issue template; include the page URL,
  language/country/currency selected, browser and what you expected.
- **Code** — small, focused pull requests. One change per PR.

## Development setup

1. Copy `.env.example` to `.env` and fill your own values. Everything is
   optional: with no feeds configured the site runs with an empty
   catalog instead of inventing offers.
2. Front end: `cd react && npm install && npm run build:deals`
   (institutional pages: `npm run build`).
3. Server: `cd go && go run .` (listens on `PORT`, default 9450).
4. PHP engine: `php/` expects PHP with SQLite; it reads all credentials
   and feed URLs from environment variables.

## Rules that keep the site honest

These are product rules, not style preferences. PRs that break them will
be asked to change:

- **No invented data.** Prices, discounts, ratings, shipping, stock and
  order counts only come from a real feed or API. If a value is unknown,
  show nothing or an honest empty state — never a plausible guess.
- **Merchant/Shopping feeds only get rich, valid data** (real price,
  currency, image and shipping where required). The site catalog can be
  broader; the feed cannot.
- **Expired offers are gone.** Out-of-stock/stale offers return
  `410 Gone`, they are not kept alive for SEO.
- **Consent is geo-scoped.** In the EEA/UK, ads and analytics stay off
  until the visitor accepts; outside, they run as part of the free
  service with an opt-out (Privacy Choices / Global Privacy Control)
  that is always honored. Do not weaken either side.
- **Checkout stays embedded and human-confirmed.** Agents and automation
  must never complete a purchase.
- **Components, not hand-rolled primitives.** UI uses HeroUI, React Aria
  and Untitled UI components already in the stack, including small
  buttons and links.

## Pull requests

- Keep the diff scoped; explain *why* in the PR description.
- `go test ./...` in `go/` and a front-end build must pass.
- Dependabot PRs auto-merge when checks are green; human PRs need one
  approval (branch protection on `main`).
- Comments and commit messages in English. No personal names or dates
  in code comments.
