// Open-source CMP: vanilla-cookieconsent (MIT, self-hosted in this
// bundle; the previous third-party CMP was removed 2026-12-27 because
// it never worked without vendor approval). Granular categories
// (necessary / analytics / ads) are stored in the first-party
// cc_cookie and mapped onto the purpose flags the ad/analytics gates
// already read (ads = 1+3+4, analytics = 1+8/9/10), broadcast as
// "palv-consent" / "palv-tcf-consent" so gates react live. No choice
// stored yet = no consent (fail-closed): nothing advertising or
// analytics loads. This is not a registered IAB TCF CMP and no TC
// string is produced or claimed.
//
// Geo scope (Pietro 2026-12-27): the consent banner is required only
// in the EEA (EU + Norway, Iceland, Liechtenstein) and the UK. Geo is
// resolved per visitor from the Cloudflare trace in the HTML head
// (window.__palvConsentGeo), never from cached HTML. Outside that
// zone there is no blocking banner: analytics/ads are functional by
// default with opt-out (Privacy Choices / GPC / stored rejection)
// always honored. Unknown geo stays fail-closed with the banner.
import { useEffect, useState } from "react";
import { isAllowedScriptUrl } from "./lib/security";
import { Button } from "@heroui/react/button";
import { Link } from "@heroui/react/link";

export type Consent = { v: 2; functional?: boolean; analytics: boolean; ads: boolean; sale?: boolean; optout: boolean; ts: number };
export const gpc = () =>
  typeof navigator !== "undefined" && (navigator as Navigator & { globalPrivacyControl?: boolean }).globalPrivacyControl === true;

type Purposes = Record<string, boolean>;
let tcfPurposes: Purposes | null = null;
function purposesFromCategories(cats: string[] | null): Purposes | null {
  if (!cats) return null;
  const ads = cats.includes("ads");
  const analytics = cats.includes("analytics");
  return { 1: true, 3: ads, 4: ads, 8: analytics, 9: analytics, 10: analytics };
}
function categoriesFromCookie(): string[] | null {
  try {
    const m = document.cookie.match(/(?:^|;\s*)cc_cookie=([^;]*)/);
    if (!m) return null;
    const c = JSON.parse(decodeURIComponent(m[1])) as { categories?: unknown };
    return Array.isArray(c.categories) ? c.categories.filter((x): x is string => typeof x === "string") : null;
  } catch { return null; }
}
function syncPurposes(cats: string[] | null) {
  tcfPurposes = purposesFromCategories(cats);
  (window as unknown as { __palvTcfPurposes?: Purposes | null }).__palvTcfPurposes = tcfPurposes;
}
function tcfFromWindow(): Purposes | null {
  const p = (window as unknown as { __palvTcfPurposes?: Purposes | null }).__palvTcfPurposes;
  return p && typeof p === "object" ? p : null;
}
export type ConsentGeo = { country: string; required: boolean };
let consentGeo: ConsentGeo | null =
  typeof window !== "undefined"
    ? ((window as unknown as { __palvConsentGeo?: ConsentGeo | null }).__palvConsentGeo ?? null)
    : null;
export const readConsentGeo = () => consentGeo;
let geoPromise: Promise<ConsentGeo> | null = null;
function resolveGeo(): Promise<ConsentGeo> {
  if (consentGeo) return Promise.resolve(consentGeo);
  if (geoPromise) return geoPromise;
  geoPromise = new Promise<ConsentGeo>((resolve) => {
    const done = (g: ConsentGeo) => { consentGeo = g; resolve(g); };
    const fromWindow = (window as unknown as { __palvConsentGeo?: ConsentGeo | null }).__palvConsentGeo;
    if (fromWindow) { done(fromWindow); return; }
    const timer = setTimeout(() => done({ country: "XX", required: true }), 4000);
    document.addEventListener("palv-consent-geo", (e) => {
      clearTimeout(timer);
      done((e as CustomEvent<ConsentGeo>).detail ?? { country: "XX", required: true });
    }, { once: true });
  });
  return geoPromise;
}
// Opt-out state lives in localStorage for sync JS reads; the cookie copy
// is set server-side HttpOnly via /api/pref. Legacy JS-readable cookie is
// migrated once, then replaced by the HttpOnly one.
const localOptout = () => {
  try {
    if (localStorage.getItem("palv-optout") === "1") return true;
    if (/(?:^|;\s*)palv-optout=1/.test(document.cookie)) {
      localStorage.setItem("palv-optout", "1");
      fetch("/api/pref?optout=1").catch(() => {});
      return true;
    }
  } catch {}
  return false;
};
function setLocalOptout(on: boolean) {
  try { on ? localStorage.setItem("palv-optout", "1") : localStorage.removeItem("palv-optout"); } catch {}
  fetch(`/api/pref?optout=${on ? "1" : "0"}`).catch(() => {});
}

export function readConsent(): Consent | null {
  try {
    let purposes = tcfPurposes ?? tcfFromWindow() ?? purposesFromCategories(categoriesFromCookie());
    if (!purposes && consentGeo && !consentGeo.required) {
      // Outside EEA/UK with no stored choice: functional by default,
      // opt-out/GPC turns everything off.
      purposes = purposesFromCategories(
        localOptout() || gpc() ? ["necessary"] : ["necessary", "analytics", "ads"]);
    }
    if (!purposes) return localOptout() || gpc()
      ? { v: 2, analytics: false, ads: false, sale: false, optout: true, ts: Date.now() }
      : null;
    const ads = purposes[1] === true && purposes[3] === true && purposes[4] === true &&
      !localOptout() && !gpc();
    const analytics = purposes[1] === true &&
      (purposes[8] === true || purposes[9] === true || purposes[10] === true) &&
      !localOptout() && !gpc();
    return {
      v: 2,
      functional: purposes[1] === true,
      analytics, ads, sale: ads, optout: !ads, ts: Date.now(),
    };
  } catch { return null; }
}
// Scripts already executed cannot truly be unloaded: their globals,
// timers and beacons survive removing the <script> tag. On revocation
// we therefore (1) flip every vendor kill-switch we have, (2) remove
// the script/iframe DOM, and (3) reload the page once so the next load
// starts clean and the consent gates keep everything off.
const loadedThirdParty = new Set<string>();
function markLoaded(name: string) { loadedThirdParty.add(name); }
function revokeThirdParty(c: Consent | null) {
  const adsOff = !c || !c.ads || c.optout || gpc();
  const analyticsOff = !c || !c.analytics || gpc();
  const headFlags = window as unknown as { __palvLkzLoaded?: boolean; __palvWhopLoaded?: boolean };
  const revokeAds = adsOff && (headFlags.__palvLkzLoaded === true ||
    ["gyg", "bramble", "adsense", "admiral"].some((n) => loadedThirdParty.has(n)));
  const revokeAnalytics = analyticsOff && (headFlags.__palvWhopLoaded === true ||
    ["gtm", "yandex", "matomo"].some((n) => loadedThirdParty.has(n)));
  if (!revokeAds && !revokeAnalytics) return;
  const w = window as unknown as Record<string, unknown> & { dataLayer?: unknown[] };
  if (revokeAnalytics) {
    w[`disableYaCounter${YANDEX_METRIKA_ID}`] = true; // Yandex opt-out switch
    w.dataLayer = w.dataLayer || [];
    w.dataLayer.push({ event: "palv_consent_revoked" });
    w.dataLayer.push(["consent", "update", {
      ad_storage: "denied", ad_user_data: "denied",
      ad_personalization: "denied", analytics_storage: "denied",
    }]);
  }
  const hosts = [
    ...(revokeAds ? ["widget.getyourguide.com", "widget.brambles.ai", "pagead2.googlesyndication.com", "viralvikings.com", "yield.lkz.ai"] : []),
    ...(revokeAnalytics ? ["www.googletagmanager.com", "mc.yandex.ru", "track.palv.org", "t.whop.tw"] : []),
  ];
  document.querySelectorAll<HTMLScriptElement | HTMLIFrameElement>("script[src], iframe[src]")
    .forEach((el) => {
      try { if (hosts.includes(new URL(el.src).hostname)) el.remove(); } catch {}
    });
  loadedThirdParty.clear();
  brambleQueued = false;
  try {
    const last = Number(sessionStorage.getItem("palv-consent-reload") || 0);
    if (Date.now() - last < 15000) return; // never loop
    sessionStorage.setItem("palv-consent-reload", String(Date.now()));
  } catch {}
  location.reload();
}
function broadcast() {
  const c = readConsent();
  revokeThirdParty(c);
  loadGetYourGuideAnalytics(c);
  loadBramble(c);
  loadAdSense(c);
  loadAdmiral(c);
  loadGTM(c);
  loadYandexMetrika(c);
  window.dispatchEvent(new CustomEvent("palv-consent", { detail: c }));
  return c;
}
// Kept for the Privacy Choices opt-out button: local opt-out overrides
// advertising consent until the person accepts it again in the CMP.
export function saveConsent(c: Omit<Consent, "v" | "ts">) {
  setLocalOptout(c.optout || !c.ads);
  return broadcast() ?? { v: 2 as const, ...c, ts: Date.now() };
}

// GetYourGuide Analytics (partner id from VITE_GETYOURGUIDE_PARTNER_ID): only with advertisement consent.
const GYG_SRC = "https://widget.getyourguide.com/dist/pa.umd.production.min.js";
function loadGetYourGuideAnalytics(c: Consent | null) {
  if (!c || !c.ads || c.optout || gpc()) return;
  if (document.querySelector(`script[src="${GYG_SRC}"]`)) return;
  if (!isAllowedScriptUrl(GYG_SRC)) return;
  const s = document.createElement("script");
  s.async = true; s.defer = true; s.src = GYG_SRC;
  s.referrerPolicy = "strict-origin-when-cross-origin";
  s.dataset.gygPartnerId = import.meta.env.VITE_GETYOURGUIDE_PARTNER_ID || "";
  markLoaded("gyg");
  document.head.appendChild(s);
}
// Bramble (brambles.ai) AI shopping assistant: affiliate widget, loaded
// lazily (idle time) and only with advertisement consent, never on
// opt-out/GPC. No request to Bramble happens before consent.
const BRAMBLE_SRC = "https://widget.brambles.ai/brambles-loader.js";
let brambleQueued = false;
function loadBramble(c: Consent | null) {
  if (!c || !c.ads || c.optout || gpc() || brambleQueued) return;
  if (document.querySelector(`script[src="${BRAMBLE_SRC}"]`)) return;
  brambleQueued = true;
  const inject = () => {
    const now = readConsent();
    if (!now || !now.ads || now.optout || gpc()) { brambleQueued = false; return; }
    const st = document.createElement("style");
    st.textContent = "[data-brambles-inline]{display:none!important}";
    document.head.appendChild(st);
    if (!isAllowedScriptUrl(BRAMBLE_SRC)) return;
    const s = document.createElement("script");
    s.async = true; s.src = BRAMBLE_SRC;
    s.referrerPolicy = "strict-origin-when-cross-origin";
    markLoaded("bramble");
    s.dataset.apiKey = "REPLACE_WITH_YOUR_API_KEY";
    document.head.appendChild(s);
    // Bramble injects a white search bar at the top of every page
    // (screenshot 2026-12-20): hide the bar and duplicates, keep only the
    // floating bubble. Permanent guard (the SPA reinjects it on navigation).
    const hide = (el: HTMLElement) => { el.style.setProperty("display", "none", "important"); };
    const guard = () => {
      const seen = new Set<string>();
      document.querySelectorAll<HTMLElement>('[class*="bramble" i],[id*="bramble" i],[data-brambles-inline]').forEach((el) => {
        const r = el.getBoundingClientRect();
        // Wide, short bar near the top (below the nav counts too).
        if (r.width > innerWidth * 0.55 && r.top < 220 && r.height > 0 && r.height < 160) { hide(el); return; }
        const key = el.className + "|" + (el.textContent || "").trim().slice(0, 60);
        if (key.length > 10 && seen.has(key)) hide(el); else seen.add(key);
      });
      // The bar may come without a bramble class, in an iframe or shadow DOM:
      // match it by its text/placeholder and hide the container.
      document.querySelectorAll<HTMLElement>("body > div, body > iframe, body > section").forEach((el) => {
        const r = el.getBoundingClientRect();
        if (!r.width || r.width <= innerWidth * 0.55 || r.top >= 260 || r.height >= 180) return;
        const src = el instanceof HTMLIFrameElement ? el.src : "";
        const text = (el.textContent || "") + " " + (el.shadowRoot?.textContent || "") + " " +
          [...el.querySelectorAll("input")].map((i) => i.placeholder).join(" ");
        if (/brambles\.ai/i.test(src) || /compare deals on products/i.test(text)) hide(el);
      });
    };
    let queued = false;
    const mo = new MutationObserver(() => {
      if (queued) return; queued = true;
      requestAnimationFrame(() => { queued = false; guard(); });
    });
    mo.observe(document.body, { childList: true, subtree: true });
    guard();
  };
  if ("requestIdleCallback" in window) requestIdleCallback(inject, { timeout: 4000 });
  else setTimeout(inject, 1500);
}
// Google AdSense: script only with advertisement consent, never on
// opt-out/GPC. Ownership is verified by the google-adsense-account
// meta tag in both HTML entry points.
const ADSENSE_SRC = "https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=" + (import.meta.env.VITE_ADSENSE_CLIENT || "") + "";
function loadAdSense(c: Consent | null) {
  if (!c || !c.ads || c.optout || gpc()) return;
  if (document.querySelector(`script[src="${ADSENSE_SRC}"]`)) return;
  if (!isAllowedScriptUrl(ADSENSE_SRC)) return;
  const s = document.createElement("script");
  s.async = true; s.src = ADSENSE_SRC; s.crossOrigin = "anonymous";
  s.referrerPolicy = "strict-origin-when-cross-origin";
  markLoaded("adsense");
  document.head.appendChild(s);
}
// Admiral adblock recovery (property A-6B061E610EA271912C3AEC90-2,
// authorized by Pietro 2026-12-25): exact Install tag scripts from
// ~/workspace/palv-admiral-tag.html (both node --check clean), injected
// verbatim as inline scripts only with advertisement consent, never
// before a choice, on refusal, opt-out or GPC, and exactly once.
const ADMIRAL_TAG_SCRIPTS = [
  "!(function(h,r,Q,i,E,e){e=[],E=function(){e[e.length]=arguments},E.q=e,(E=h[r=Q(Q(r))]=h[r]||E).v=E.v||4,E.s=1+0})(window,'%61d%25%36%44%2569r%61%25%36C',decodeURI);!(function(h,r,Q,i,E,e,d,x,B,l){e=function(r,s){return r<2&&s};try{r[Q]=r[Q]||function(h){h?d[h]=!0:e()},d=r[Q]}catch(y){return void e()}x=\"https://viralvikings.com/build/qajqkd7vd/y3p\",l=E(E('%5F%5F%256%31p%254E%25%36FH%25%36F%256C%256%34')),(function T(r,Q,E,O){function c(){try{if(d[E&&E.src||Q]||d[x])return}catch(y){return void e()}E&&(E.remove(),E=null),clearTimeout(B),!r&&Q&&(Q+=(-1===Q.indexOf(\"?\")?\"?\":\"&\")+\"r=1\"),(Q=e(++r,Q))&&T(r,Q)}(E=h.createElement(i))[l]=!0,E.async=1,E.src=Q,r>0&&(E.fetchPriority=\"high\"),B=setTimeout(c.bind(),6e3+2e3*r),E.onerror=E.onload=c;try{(O=h.getElementsByTagName(i)[0]).parentNode.insertBefore(E,O)}catch(y){(h.head||h.documentElement).appendChild(E)}})(0,x)})(document,window,\"QS02QjA2MUU2MTBFQTI3MTkxMkMzQUVDOTAtMg\",\"script\",decodeURI);;",
  "!(function(h,r,Q,i,E,e,d,x,_name,B,l,y,T,O,c,v,t,S,N,p){_name=(x=function(h){return r(r(h))})('%25%361%256%34%6D%2569%2572%2561%25%36%43');try{B=h.localStorage,l=h.sessionStorage}catch(n){B=l={}}y=x('%25%35%46a%2564%6D%25%372%6C%2563k%25%37%36%70'),O=h.location;try{0===document.referrer.indexOf(O.origin)?(T=new URLSearchParams(O.search)).get(x('%25%35Fac%72%2569'))?((c=T.get(x('%5F%256%31ct')))===x('%65%257%38%257%34%65%6E%256%34')?v=[[\"ad\\u006di\\u0072\\u0061\\u006c\\u002d\\u0065x\\u0074\\u0065\\u006eded\",\"true\"||_name]]:c===x('%73%256%38%361%2570%25%36%35')&&(v=[[\"admi\\u0072al-sha\\u0070\\u0065\\u0064\",\"true\"||_name]]),v&&(l[y]=JSON.stringify(v))):v=JSON.parse(l[y]||\"[]\"):delete l[y]}catch(n){v=[]}function C(r,Q){try{r=JSON.parse(B[\"_aQS02QjA2MUU2MTBFQTI3MTkxMkMzQUVDOTAtMg\"]||\"{}\").lgk||[]}catch(n){r=[]}v&&(r=r.concat(v)),r&&r.length&&(Q=h[t][N]())&&r.forEach((function(h){h&&h[0]&&Q[p](h[0],h[1]||\"\")}))}t=x('%67%256F%25%36%46g%6C%2565t%2561%256%37'),N=x('%70%25%375%62%61%64%257%33'),p=x('%257%33e%257%34%25%354%61%257%32%25%36%37%256%35%74%25%36%39%6Eg');try{h[t]&&h[t][N]?C():(Q=(S=h[t]=h[t]||{}).cmd||(S.cmd=Q),Array.isArray(Q)?Q.unshift(C):Q.push(C))}catch(n){}})(window,decodeURI,[]);",
];
let admiralInjected = false;
function loadAdmiral(c: Consent | null) {
  if (!c || !c.ads || c.optout || gpc() || admiralInjected) return;
  if (document.querySelector('script[data-palv-admiral]')) { admiralInjected = true; return; }
  admiralInjected = true;
  markLoaded("admiral");
  for (const code of ADMIRAL_TAG_SCRIPTS) {
    const s = document.createElement("script");
    s.type = "text/javascript";
    s.dataset.palvAdmiral = "1";
    s.dataset.cfasync = "false";
    s.textContent = code;
    document.head.appendChild(s);
  }
}
// Google Tag Manager (id from VITE_GTM_ID): loads only with analytics consent,
// never on refusal, opt-out or GPC. dataLayer is created at that moment,
// so no third-party tag can fire before acceptance.
function loadGTM(c: Consent | null) {
  if (!c || !c.analytics || gpc()) return;
  if (document.querySelector('script[src*="googletagmanager.com/gtm.js"]')) return;
  const src = "https://www.googletagmanager.com/gtm.js?id=" + (import.meta.env.VITE_GTM_ID || "") + "";
  if (!isAllowedScriptUrl(src)) return;
  const w = window as unknown as { dataLayer?: unknown[] };
  w.dataLayer = w.dataLayer || [];
  // Analytics consent is not advertising consent: default every ad
  // purpose to denied before the container can fire any tag, and never
  // hand it the query string (search terms / ?url= links).
  w.dataLayer.push(["consent", "default", {
    ad_storage: "denied", ad_user_data: "denied",
    ad_personalization: "denied", analytics_storage: "granted",
  }]);
  w.dataLayer.push({
    "gtm.start": Date.now(), event: "gtm.js",
    page_location: location.origin + location.pathname,
    page_path: location.pathname,
  });
  const s = document.createElement("script");
  s.async = true;
  s.src = src;
  s.referrerPolicy = "strict-origin-when-cross-origin";
  markLoaded("gtm");
  document.head.appendChild(s);
}

// Yandex Metrika (counter 115854695, Webvisor and click map): loads
// only with analytics consent, never on refusal, opt-out or GPC. The
// noscript image pixel is deliberately omitted because it would fire
// without consent, so no request reaches Yandex before acceptance.
const YANDEX_METRIKA_ID = 115854695;
function loadYandexMetrika(c: Consent | null) {
  if (!c || !c.analytics || gpc()) return;
  if (document.querySelector('script[src*="mc.yandex.ru/metrika/tag.js"]')) return;
  const w = window as unknown as {
    ym?: ((...args: unknown[]) => void) & { a?: unknown[][]; l?: number };
  };
  w.ym = w.ym || ((...args: unknown[]) => { (w.ym!.a = w.ym!.a || []).push(args); });
  w.ym.l = Date.now();
  const src = `https://mc.yandex.ru/metrika/tag.js?id=${YANDEX_METRIKA_ID}`;
  if (!isAllowedScriptUrl(src)) return;
  // Webvisor masking: form fields and editable regions are hidden from
  // session recordings and keystrokes are not captured, now and for
  // anything the SPA renders later.
  const mask = (root: ParentNode) => root
    .querySelectorAll("input, textarea, select, [contenteditable]")
    .forEach((el) => el.classList.add("ym-hide-content", "ym-disable-keys"));
  mask(document);
  let maskQueued = false;
  new MutationObserver(() => {
    if (maskQueued) return; maskQueued = true;
    requestAnimationFrame(() => { maskQueued = false; mask(document); });
  }).observe(document.body, { childList: true, subtree: true });
  const s = document.createElement("script");
  s.async = true;
  s.src = src;
  s.referrerPolicy = "strict-origin-when-cross-origin";
  markLoaded("yandex");
  document.head.appendChild(s);
  w.ym(YANDEX_METRIKA_ID, "init", {
    ssr: true,
    webvisor: true,
    clickmap: true,
    // No ecommerce:dataLayer (would mirror GTM payloads to Yandex),
    // no query string in url/referrer, no outbound-link tracking.
    referrer: (() => { try { const r = new URL(document.referrer); return r.origin + r.pathname; } catch { return ""; } })(),
    url: location.origin + location.pathname,
    accurateTrackBounce: true,
    trackLinks: false,
  });
}

// --- Open-source CMP (vanilla-cookieconsent) ---
type CmpApi = typeof import("vanilla-cookieconsent");
let cmpApi: CmpApi | null = null;
let cmpInit: Promise<void> | null = null;
let cmpSkippedOutsideZone = false;
function initCmp(force = false): Promise<void> {
  if (cmpInit && !(force && cmpSkippedOutsideZone)) return cmpInit;
  if (force) cmpSkippedOutsideZone = false;
  cmpInit = (async () => {
    try {
      const geo = await resolveGeo();
      if (!geo.required && !force) {
        // Outside EEA/UK: no blocking banner. Default-on purposes were
        // set by the head geo script; broadcast so gates open, with
        // opt-out/GPC/stored rejection already reflected there.
        if (!categoriesFromCookie() && !localOptout() && !gpc()) {
          syncPurposes(["necessary", "analytics", "ads"]);
        }
        broadcast();
        document.dispatchEvent(new Event("palv-tcf-consent"));
        cmpSkippedOutsideZone = true;
        return;
      }
      const [api] = await Promise.all([
        import("vanilla-cookieconsent"),
        import("vanilla-cookieconsent/dist/cookieconsent.css"),
      ]);
      cmpApi = api;
      document.documentElement.classList.add("cc--darkmode");
      const style = document.createElement("style");
      style.textContent = ":root{--cc-bg:#111113;--cc-primary-color:#f5f5f7;--cc-secondary-color:#a1a1a6;--cc-btn-primary-bg:#f5f5f7;--cc-btn-primary-color:#000;--cc-btn-primary-hover-bg:#fff;--cc-btn-primary-hover-color:#000;--cc-btn-secondary-bg:#1c1c1f;--cc-btn-secondary-color:#f5f5f7;--cc-btn-secondary-hover-bg:#2a2a2e;--cc-btn-secondary-hover-color:#fff;--cc-toggle-on-bg:#f5f5f7;--cc-toggle-off-bg:#3a3a3f;--cc-toggle-readonly-bg:#2a2a2e;--cc-separator-border-color:rgba(255,255,255,.12);--cc-cookie-category-block-bg:#1c1c1f;--cc-cookie-category-block-border:rgba(255,255,255,.12);--cc-cookie-category-block-hover-bg:#232327;--cc-cookie-category-block-hover-border:rgba(255,255,255,.2);--cc-overlay-bg:rgba(0,0,0,.65);--cc-footer-bg:#0a0a0c;--cc-footer-color:#a1a1a6;--cc-footer-border-color:rgba(255,255,255,.12);--cc-link-color:#f5f5f7}";
      document.head.appendChild(style);
      const apply = (cookie: { categories?: string[] }) => {
        const cats = Array.isArray(cookie?.categories) ? cookie.categories : categoriesFromCookie();
        syncPurposes(cats);
        if (cats?.includes("ads") && !gpc()) setLocalOptout(false);
        broadcast();
        document.dispatchEvent(new Event("palv-tcf-consent"));
      };
      await api.run({
        cookie: { name: "cc_cookie", expiresAfterDays: 182, sameSite: "Lax" },
        guiOptions: {
          consentModal: { layout: "cloud inline", position: "bottom center", equalWeightButtons: true },
          preferencesModal: { layout: "box", position: "right", equalWeightButtons: true },
        },
        categories: {
          necessary: { enabled: true, readOnly: true },
          analytics: { autoClear: { cookies: [{ name: /^(_ga|_gid|_gat|_ym_|ym_|_pk_|matomo)/ }] } },
          ads: { autoClear: { cookies: [{ name: /^(_gcl_|IDE|test_cookie)/ }] } },
        },
        language: {
          default: "en",
          autoDetect: "browser",
          translations: {
            en: {
              consentModal: {
                title: "Cookies on src.promo",
                description: "We use necessary cookies to run the site. Analytics and advertising cookies only load if you accept them \u2014 nothing tracks you before you choose.",
                acceptAllBtn: "Accept all",
                acceptNecessaryBtn: "Reject all",
                showPreferencesBtn: "Manage preferences",
                footer: '<a href="/privacy">Privacy</a> \u00b7 <a href="/cookies">Cookies</a> \u00b7 <a href="/privacy-choices">Your Privacy Choices</a>',
              },
              preferencesModal: {
                title: "Cookie preferences",
                acceptAllBtn: "Accept all",
                acceptNecessaryBtn: "Reject all",
                savePreferencesBtn: "Save preferences",
                closeIconLabel: "Close",
                sections: [
                  { title: "Strictly necessary", description: "Required for security, sign-in, favorites and remembering this choice. Always on.", linkedCategory: "necessary" },
                  { title: "Analytics", description: "Anonymous usage measurement (Google Analytics, Yandex Metrika, Matomo, Whop) and personalization, only with your consent.", linkedCategory: "analytics" },
                  { title: "Advertising", description: "Ad partners (AdSense, Lkz, GetYourGuide, Bramble, Admiral) and affiliate attribution, only with your consent. Rejecting keeps contextual/house offers only.", linkedCategory: "ads" },
                  { title: "More information", description: 'See the <a href="/cookies">cookie policy</a> or write to <a href="mailto:privacy@palv.org">privacy@palv.org</a>.' },
                ],
              },
            },
            pt: {
              consentModal: {
                title: "Cookies no src.promo",
                description: "Usamos cookies necess\u00e1rios para o site funcionar. Analytics e publicidade s\u00f3 carregam se voc\u00ea aceitar \u2014 nada rastreia antes da sua escolha.",
                acceptAllBtn: "Aceitar tudo",
                acceptNecessaryBtn: "Recusar tudo",
                showPreferencesBtn: "Gerenciar prefer\u00eancias",
                footer: '<a href="/privacy">Privacidade</a> \u00b7 <a href="/cookies">Cookies</a> \u00b7 <a href="/privacy-choices">Suas escolhas</a>',
              },
              preferencesModal: {
                title: "Prefer\u00eancias de cookies",
                acceptAllBtn: "Aceitar tudo",
                acceptNecessaryBtn: "Recusar tudo",
                savePreferencesBtn: "Salvar prefer\u00eancias",
                closeIconLabel: "Fechar",
                sections: [
                  { title: "Estritamente necess\u00e1rios", description: "Seguran\u00e7a, login, favoritos e lembrar esta escolha. Sempre ligados.", linkedCategory: "necessary" },
                  { title: "Analytics", description: "Medi\u00e7\u00e3o an\u00f4nima de uso e personaliza\u00e7\u00e3o, s\u00f3 com seu consentimento.", linkedCategory: "analytics" },
                  { title: "Publicidade", description: "Parceiros de an\u00fancio e atribui\u00e7\u00e3o de afiliado, s\u00f3 com seu consentimento.", linkedCategory: "ads" },
                  { title: "Mais informa\u00e7\u00f5es", description: 'Veja a <a href="/cookies">pol\u00edtica de cookies</a> ou escreva para <a href="mailto:privacy@palv.org">privacy@palv.org</a>.' },
                ],
              },
            },
          },
        },
        onFirstConsent: ({ cookie }) => apply(cookie),
        onConsent: ({ cookie }) => apply(cookie),
        onChange: ({ cookie }) => apply(cookie),
      });
    } catch { /* CMP failed to load: gates stay fail-closed */ }
  })();
  return cmpInit;
}

if (typeof window !== "undefined") {
  syncPurposes(categoriesFromCookie());
  const initial = readConsent();
  loadGetYourGuideAnalytics(initial);
  loadBramble(initial);
  loadAdSense(initial);
  loadAdmiral(initial);
  loadGTM(initial);
  loadYandexMetrika(initial);
  void initCmp();
}

// Cookie preferences reopens the open-source CMP preferences modal.
export const openConsent = () => {
  void initCmp(true).then(() => { try { cmpApi?.showPreferences(); } catch {} });
};

export function PrivacyChoicesPanel() {
  const [state, setState] = useState<Consent | null>(null);
  const [ready, setReady] = useState(false);
  useEffect(() => {
    const sync = () => { setState(readConsent()); setReady(true); };
    sync();
    window.addEventListener("palv-consent", sync);
    document.addEventListener("palv-tcf-consent", sync);
    document.addEventListener("palv-consent-geo", sync);
    return () => {
      window.removeEventListener("palv-consent", sync);
      document.removeEventListener("palv-tcf-consent", sync);
      document.removeEventListener("palv-consent-geo", sync);
    };
  }, []);
  if (!ready) return null;
  const optedOut = gpc() || state?.optout === true || state?.ads === false;
  const status = gpc()
    ? "Opted out — Global Privacy Control signal detected and honored."
    : !state
      ? "No choice stored yet. Sale and sharing are off until you consent."
      : state.ads && !state.optout
        ? (consentGeo && !consentGeo.required && !categoriesFromCookie()
            ? "Outside the EEA/UK, targeted advertising and analytics are on by default with named active partners (Awin, AliExpress, Travelpayouts, GetYourGuide for affiliate attribution). You can opt out below at any time."
            : "Consented to targeted advertising and sale/share with named active partners (Awin, AliExpress, Travelpayouts, GetYourGuide for affiliate attribution).")
        : "Opted out. Your personal information is not sold or shared for targeted advertising.";
  return (
    <section className="privacy-panel" aria-label="Do not sell or share control">
      <h2>Do not sell or share my personal information</h2>
      <p className="privacy-status" role="status">{status}</p>
      <p>
        Analytics: <strong>{state?.analytics ? "on" : "off"}</strong> · Targeted advertising:{" "}
        <strong>{state?.ads && !optedOut ? "on" : "off"}</strong>
      </p>
      <div className="consent-actions">
        <Button variant="primary" className="consent-btn solid"
          onPress={() => setState(saveConsent({ functional: state?.functional ?? false, analytics: state?.analytics ?? false, ads: false, sale: false, optout: true }))}>
          Do not sell or share my personal information
        </Button>
        <Button variant="secondary" className="consent-btn" onPress={openConsent}>Cookie preferences</Button>
      </div>
      <p className="privacy-note">
        Cookie choices are managed in this browser by our open-source consent banner. Rights requests by email:{" "}
        <Link href="mailto:data@palv.org">data@palv.org</Link> or <Link href="mailto:privacy@palv.org">privacy@palv.org</Link>.
      </p>
    </section>
  );
}
