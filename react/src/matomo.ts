import { gpc, readConsent } from "./consent-state";

// Matomo On-Premise self-hosted at track.palv.org (Pietro 2026-12-23).
// No Matomo request before affirmative FastCMP (TCF) analytics consent
// (audit 2026-12-25): requireCookieConsent only blocks cookies, not
// the tracking request, so aggregate pre-consent hits contradicted
// the public privacy policy. Refusal or GPC also sends nothing.
const TRACK_HOST = "track.src.promo";
const TRACKER = `https://${TRACK_HOST}/matomo.php`;
const SCRIPT = `https://${TRACK_HOST}/matomo.js`;
const SITE_ID = "1";

type Paq = unknown[][];
const paq = (): Paq => {
  const w = window as unknown as { _paq?: Paq };
  w._paq = w._paq || [];
  return w._paq;
};
export const matomoAllowed = () => {
  if (gpc()) return false; // optout is ads/sale only, never analytics
  const c = readConsent();
  return !!c && c.analytics;
};
export const matomoAggregate = () => false;
const matomoAny = () => matomoAllowed();
// Combined analytics: every Matomo event also goes to GTM dataLayer
// with the same name, only under analytics consent. Metrika stays a
// separate panel (Webvisor), it cannot stream events into Matomo.
export function dataLayerPush(event: string, params: Record<string, unknown> = {}) {
  if (!matomoAllowed()) return;
  const w = window as unknown as { dataLayer?: unknown[] };
  w.dataLayer = w.dataLayer || [];
  w.dataLayer.push({ event, ...params });
}
const clean = (v: unknown, n = 100) =>
  String(v ?? "").replace(/[\u0000-\u001f<>]/g, "").trim().slice(0, n);
export function priceBand(price?: number | null): string {
  if (price == null || !isFinite(price)) return "";
  if (price < 10) return "0-10";
  if (price < 25) return "10-25";
  if (price < 50) return "25-50";
  if (price < 100) return "50-100";
  if (price < 250) return "100-250";
  if (price < 500) return "250-500";
  return "500+";
}
export type OfferDims = {
  category?: string; brand?: string; store?: string; network?: string;
  country?: string; promoter?: string; price?: number | null;
};
function setDims(d: OfferDims = {}) {
  const q = paq();
  const action: [number, string][] = [
    [101, clean(d.category)], [102, clean(d.brand)], [103, clean(d.store)],
    [104, clean(d.network)], [105, clean(d.country, 8)], [106, clean(d.promoter, 40)],
    [107, priceBand(d.price)],
  ];
  for (const [i, v] of action) if (v) q.push(["setCustomDimension", i, v]);
  const visit: [number, string][] = [
    [201, clean(d.category)], [202, clean(d.brand)], [203, clean(d.promoter, 40)],
    [204, clean(d.country, 8)], [205, priceBand(d.price)],
  ];
  for (const [i, v] of visit) if (v) q.push(["setCustomDimension", i, v]);
}
let started = false;
let userIdSet = "";
async function identify() {
  if (!matomoAllowed()) return;
  try {
    // ClerkJS is lazy by design: only identify when it is already
    // loaded by an account action, never load auth on a page view.
    const id = (window as unknown as { Clerk?: { user?: { id?: string } } }).Clerk?.user?.id;
    if (!id || userIdSet === id) return;
    const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode("palv:" + id));
    const pseudo = "u_" + [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, "0")).join("").slice(0, 32);
    userIdSet = id;
    paq().push(["setUserId", pseudo]);
    paq().push(["trackEvent", "Account", "login_recognized"]);
  } catch {}
}
export function initMatomo() {
  if (typeof window === "undefined") return;
  if (!matomoAny()) { revokeMatomo(); return; }
  if (!started) {
    started = true;
    const q = paq();
    q.push(["requireCookieConsent"]);
    q.push(["rememberCookieConsentGiven"]);
    q.push(["setTrackerUrl", TRACKER]);
    q.push(["setSiteId", SITE_ID]);
    q.push(["setCookieDomain", "*.src.promo"]);
    q.push(["setDomains", ["*.src.promo"]]);
    q.push(["setDoNotTrack", true]);
    q.push(["disableCampaignParameters"]);
    q.push(["disableBrowserFeatureDetection"]); // no fingerprint features
    q.push(["enableHeartBeatTimer", 15]);
    const s = document.createElement("script");
    s.async = true; s.src = SCRIPT; s.referrerPolicy = "strict-origin-when-cross-origin";
    document.head.appendChild(s);
  } else {
    paq().push(["rememberCookieConsentGiven"]);
  }
  void identify();
}
export function revokeMatomo() {
  if (typeof window === "undefined") return;
  try {
    const q = (window as unknown as { _paq?: Paq })._paq;
    if (q) { q.push(["forgetCookieConsentGiven"]); q.push(["deleteCookies"]); q.push(["resetUserId"]); }
    for (const part of document.cookie.split(";")) {
      const name = part.split("=")[0].trim();
      if (name.startsWith("_pk_") || name.startsWith("mtm_")) {
        document.cookie = `${name}=; Max-Age=0; Path=/; Domain=.src.promo; Secure; SameSite=Lax`;
        document.cookie = `${name}=; Max-Age=0; Path=/; Secure; SameSite=Lax`;
      }
    }
  } catch {}
  started = false; userIdSet = "";
}
let pageViewPath = "";
export function matomoPageView(dims: OfferDims = {}) {
  if (!matomoAny()) return;
  const full = true;
  if (pageViewPath === location.pathname) return;
  pageViewPath = location.pathname;
  initMatomo();
  const ref = full ? (new URLSearchParams(location.search).get("ref") || new URLSearchParams(location.search).get("promoter") || "") : "";
  setDims({ ...dims, promoter: dims.promoter || ref });
  const q = paq();
  if (ref) q.push(["trackEvent", "ShortLink", "landing", clean(ref, 60)]);
  q.push(["setCustomUrl", location.origin + location.pathname]);
  q.push(["setDocumentTitle", document.title.slice(0, 160)]);
  q.push(["trackPageView"]);
  q.push(["enableLinkTracking"]); dataLayerPush("page_view", { page_path: location.pathname });
}
let lastSearch = { term: "", at: 0 };
export function matomoSearch(term: string, results?: number) {
  if (!matomoAny()) return;
  initMatomo();
  const t = clean(term, 80);
  if (!t || /^https?:\/\//i.test(t)) return;
  if (lastSearch.term === t.toLowerCase() && Date.now() - lastSearch.at < 15000) return;
  lastSearch = { term: t.toLowerCase(), at: Date.now() };
  paq().push(["trackSiteSearch", t, false, results ?? false]);
  dataLayerPush("search", { search_term: t, results: results ?? undefined });
}
export function matomoOfferView(offer: {
  id: number; title?: string; category?: string; brand?: string;
  merchant?: string; source?: string; country?: string; price?: number | null;
}) {
  if (!matomoAny()) return;
  initMatomo();
  setDims({ category: offer.category, brand: offer.brand, store: offer.merchant, network: offer.source, country: offer.country, price: offer.price });
  const q = paq();
  q.push(["setEcommerceView", String(offer.id), clean(offer.title, 120), clean(offer.category) || false, offer.price ?? false]);
  q.push(["trackEvent", "Offer", "view", String(offer.id), offer.price ?? undefined]);
  dataLayerPush("offer_view", { offer_id: offer.id, merchant: offer.merchant, price: offer.price ?? undefined });
}
export function matomoEvent(category: string, action: string, name?: string, value?: number, dims: OfferDims = {}) {
  if (!matomoAny()) return;
  initMatomo(); setDims(dims);
  paq().push(["trackEvent", clean(category, 60), clean(action, 60), name ? clean(name, 120) : undefined, value]);
  dataLayerPush(`${clean(category, 60).toLowerCase()}_${clean(action, 60)}`, { name: name ? clean(name, 120) : undefined, value });
}
export function matomoVisitorId(): string {
  if (!matomoAllowed()) return "";
  const m = document.cookie.match(/(?:^|;\s*)_pk_id\.\d+\.[^=]+=([a-f0-9]{16})\./i);
  return m ? m[1].toLowerCase() : "";
}
if (typeof window !== "undefined") {
  initMatomo();
  const initial = readConsent();
  let consentSig = initial ? `${initial.analytics ? 1 : 0}${initial.ads ? 1 : 0}` : "";
  window.addEventListener("palv-consent", (e) => {
    const c = (e as CustomEvent).detail as { analytics?: boolean; ads?: boolean } | null;
    const sig = c ? `${c.analytics ? 1 : 0}${c.ads ? 1 : 0}` : "";
    const changed = sig !== consentSig;
    consentSig = sig;
    if (!matomoAny()) { revokeMatomo(); pageViewPath = ""; return; }
    initMatomo();
    matomoPageView();
    if (changed && c?.analytics) matomoEvent("Consent", "consent_accept", sig);
  });
}
