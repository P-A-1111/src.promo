# Security policy

## Reporting a vulnerability

Please report security issues privately, not in a public issue:

- Email: contact@src.promo
- Or use GitHub's private vulnerability reporting on this repository
  (Security tab → Report a vulnerability), if enabled.

Include what you found, where (URL or file), and how to reproduce it.
Please do not access other people's data, degrade the service, or run
automated scans that generate heavy traffic while testing.

We will acknowledge the report, investigate, and fix confirmed issues.
There is no paid bug-bounty program; credit is given in the fix commit
or release notes if you want it.

## Scope

In scope: this codebase (Go server, React front end, PHP engine) and
the production site it powers. Out of scope: third-party services the
site integrates with (auth, checkout, analytics, affiliate networks) —
report those to their owners — and social-engineering or physical
attacks.

## Hardening already in place

- Strict CSP with per-response nonce and `strict-dynamic`, SRI on
  first-party static assets, `object-src 'none'`.
- No secrets in the repo: every credential, feed URL and partner id is
  an environment variable (`.env.example` lists names only).
- Consent-gated ads/analytics in the EEA/UK; opt-out and Global Privacy
  Control honored everywhere.
- Bot verification (Cap) on sensitive actions; checkout requires human
  confirmation and agents must never complete purchases.
- Dependabot weekly updates with auto-merge on green checks, CodeRabbit
  review on pull requests, protected `main` branch.

## Supported versions

Only the current `main` branch and the deployed site are supported.
