import { gpc, readConsent } from "./consent-state";
import { matomoEvent, matomoVisitorId } from "./matomo";

// Personalization is first-party and consent-gated: no anonymous ID is
// created, no interest is stored and no event is sent unless the
// FastCMP (TCF) analytics purposes are accepted, with no opt-out and no GPC.
const UID_KEY = "palv-anon-id";
const INTEREST_KEY = "palv-interest";
const INTEREST_WORDS = ["earbuds", "headphones", "smartwatch", "watch", "laptop", "smartphone", "tablet", "camera", "drone", "vacuum", "perfume", "sneakers", "controller", "speaker", "keyboard", "monitor", "bicycle", "guitar"];

export function analyticsAllowed(): boolean {
  try {
    if (gpc() || localStorage.getItem("palv-optout") === "1") return false;
  } catch {}
  const consent = readConsent();
  return !!consent && consent.analytics;
}

export function anonymousId(create = false): string {
  if (!analyticsAllowed()) return "";
  try {
    let uid = localStorage.getItem(UID_KEY) || "";
    if (!/^[A-Za-z0-9_-]{16,80}$/.test(uid)) {
      if (!create) return "";
      const bytes = new Uint8Array(18);
      crypto.getRandomValues(bytes);
      uid = [...bytes].map((b) => b.toString(16).padStart(2, "0")).join("");
      localStorage.setItem(UID_KEY, uid);
    }
    return uid;
  } catch {
    return "";
  }
}

// Personalization identifiers travel in headers, never in the URL:
// query strings land in access logs, proxies and Referer headers.
// Backend coordination: /api/hot and /api/recommendations should read
// X-Palv-Uid / X-Palv-Cats / X-Palv-Seen (falling back to the old query
// params server-side during transition is fine; the client no longer
// sends them). Until then these requests simply rank unpersonalized.
export function personalizationHeaders(): Record<string, string> {
  const uid = anonymousId(false);
  if (!uid) return {};
  const headers: Record<string, string> = { "X-Palv-Uid": uid };
  const cats = interestCats();
  if (cats.length) headers["X-Palv-Cats"] = cats.join(",");
  const seen = seenHotIds();
  if (seen.length) headers["X-Palv-Seen"] = seen.join(",");
  return headers;
}

export function trackEvent(type: "view" | "click" | "search" | "favorite", data: { offer_id?: number; query?: string } = {}) {
  const uid = anonymousId(true);
  if (!uid) return;
  // Minimized payload: only the fields the ranking uses, query capped
  // and never a pasted URL.
  const clean: { offer_id?: number; query?: string } = {};
  if (Number.isInteger(data.offer_id)) clean.offer_id = data.offer_id;
  if (data.query && !/^https?:\/\//i.test(data.query.trim())) {
    clean.query = data.query.trim().slice(0, 80);
  }
  const body = JSON.stringify({ uid, type, ...clean });
  try {
    if (navigator.sendBeacon?.("/api/events", new Blob([body], { type: "application/json" }))) return;
  } catch {}
  fetch("/api/events", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body,
    keepalive: true,
  }).catch(() => {});
}

export function rememberInterestWords(words: string[]) {
  if (!analyticsAllowed()) {
    try { localStorage.removeItem(INTEREST_KEY); } catch {}
    return;
  }
  try {
    // Only the fixed interest vocabulary is ever stored (no free text).
    const allowed = new Set(INTEREST_WORDS);
    const prev: string[] = JSON.parse(localStorage.getItem(INTEREST_KEY) || "[]");
    const next = [...new Set([...words, ...(Array.isArray(prev) ? prev : [])]
      .filter((w) => typeof w === "string" && allowed.has(w)))].slice(0, 6);
    localStorage.setItem(INTEREST_KEY, JSON.stringify(next));
  } catch {}
}

export function interestCats(): string[] {
  if (!analyticsAllowed()) {
    try { localStorage.removeItem(INTEREST_KEY); } catch {}
    return [];
  }
  try {
    const cats = JSON.parse(localStorage.getItem(INTEREST_KEY) || "[]");
    const allowed = new Set(INTEREST_WORDS);
    return Array.isArray(cats) ? cats.filter((c) => typeof c === "string" && allowed.has(c)).slice(0, 6) : [];
  } catch {
    return [];
  }
}

function forgetIfConsentWithdrawn() {
  if (analyticsAllowed()) return;
  let uid = "";
  try {
    uid = localStorage.getItem(UID_KEY) || "";
    localStorage.removeItem(UID_KEY);
    localStorage.removeItem(INTEREST_KEY);
    localStorage.removeItem(HOT_SEEN_KEY);
    localStorage.removeItem("palv-profile-at");
  } catch {}
  if (/^[A-Za-z0-9_-]{16,80}$/.test(uid)) {
    fetch("/api/events", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ uid, type: "forget" }),
      keepalive: true,
    }).catch(() => {});
  }
}

let initialized = false;
export function initPersonalization() {
  if (initialized || typeof window === "undefined") return;
  initialized = true;
  forgetIfConsentWithdrawn();
  window.addEventListener("palv-consent", forgetIfConsentWithdrawn);
  document.addEventListener("palv-tcf-consent", () => setTimeout(forgetIfConsentWithdrawn, 80));
  // Affiliate clicks are the strongest taste signal. Capture only the
  // offer id from palv's own /go?id={id} redirect (legacy /go/{id} too); no page history, no
  // referrer, no fingerprint.
  captureOrigin();
  document.addEventListener("click", (event) => {
    const target = event.target as Element | null;
    const anchor = target?.closest?.("a[href]") as HTMLAnchorElement | null;
    if (!anchor) return;
    const url = new URL(anchor.href, location.href);
    const legacy = url.pathname.match(/^\/go\/(\d+)$/);
    const offerId = legacy ? legacy[1] : url.pathname === "/go" && /^\d+$/.test(url.searchParams.get("id") || "") ? url.searchParams.get("id")! : null;
    if (!offerId) return;
    trackEvent("click", { offer_id: Number(offerId) });
    if (analyticsAllowed()) {
      const clickId = newClickId();
      const origin = readOrigin();
      url.searchParams.set("c", clickId);
      const mv = matomoVisitorId(); if (mv) url.searchParams.set("mv", mv);
      matomoEvent("Affiliate", "go_click", offerId);
      const block = anchor.closest("[data-block]")?.getAttribute("data-block");
      if (block) url.searchParams.set("b", block.slice(0, 40));
      for (const k of ["utm_source", "utm_medium", "utm_campaign"] as const)
        if (origin[k]) url.searchParams.set(k, origin[k]!);
      if (origin.referrer_host) url.searchParams.set("rh", origin.referrer_host);
      if (origin.landing) url.searchParams.set("lp", origin.landing);
      anchor.href = url.toString();
      dataLayerEvent("outbound_click", { offer_id: Number(offerId), click_id: clickId, block: block || undefined });
      dataLayerEvent("select_item", { offer_id: Number(offerId), click_id: clickId });
    }
  }, true);
}

const HOT_SEEN_KEY = "palv-hot-seen";
// Ids already shown in Hot deals, only with analytics consent, so the
// server can demote them and the row varies instead of repeating.
export function seenHotIds(): number[] {
  if (!analyticsAllowed()) {
    try { localStorage.removeItem(HOT_SEEN_KEY); } catch {}
    return [];
  }
  try {
    const ids = JSON.parse(localStorage.getItem(HOT_SEEN_KEY) || "[]");
    return Array.isArray(ids) ? ids.filter((x) => Number.isInteger(x)).slice(0, 30) : [];
  } catch { return []; }
}
export function rememberHotIds(ids: number[]) {
  if (!analyticsAllowed()) return;
  try {
    const prev: number[] = JSON.parse(localStorage.getItem(HOT_SEEN_KEY) || "[]");
    const next = [...new Set([...ids, ...(Array.isArray(prev) ? prev : [])].filter((x) => Number.isInteger(x) && x > 0))].slice(0, 30);
    localStorage.setItem(HOT_SEEN_KEY, JSON.stringify(next));
  } catch {}
}

// --- Origin + outbound attribution (consent-gated) ---
// UTM/referrer/landing are kept only in sessionStorage and only when
// analytics consent is on; refusal/GPC/opt-out stores nothing and no
// click_id is created. dataLayer events are clean ecommerce-shaped
// payloads ready for a future pixel; purchase is never fired here
// (palv has no checkout - purchase only exists via network postback).
const ORIGIN_KEY = "palv-origin";
type Origin = { utm_source?: string; utm_medium?: string; utm_campaign?: string; referrer_host?: string; landing?: string };
export function captureOrigin() {
  if (!analyticsAllowed()) { try { sessionStorage.removeItem(ORIGIN_KEY); } catch {} return; }
  try {
    if (sessionStorage.getItem(ORIGIN_KEY)) return;
    const q = new URLSearchParams(location.search);
    const clean = (v: string | null) => (v || "").replace(/[^A-Za-z0-9._/-]/g, "").slice(0, 80) || undefined;
    let rh: string | undefined;
    try { rh = document.referrer ? new URL(document.referrer).host : undefined; } catch {}
    const origin: Origin = {
      utm_source: clean(q.get("utm_source")), utm_medium: clean(q.get("utm_medium")),
      utm_campaign: clean(q.get("utm_campaign")), referrer_host: rh,
      landing: location.pathname.slice(0, 160),
    };
    sessionStorage.setItem(ORIGIN_KEY, JSON.stringify(origin));
  } catch {}
}
function readOrigin(): Origin {
  if (!analyticsAllowed()) return {};
  try { return JSON.parse(sessionStorage.getItem(ORIGIN_KEY) || "{}"); } catch { return {}; }
}
export function dataLayerEvent(event: string, data: Record<string, unknown> = {}) {
  if (!analyticsAllowed()) return;
  const w = window as unknown as { dataLayer?: unknown[] };
  w.dataLayer = w.dataLayer || [];
  w.dataLayer.push({ event, ...readOrigin(), ...data });
}
function newClickId(): string {
  const bytes = new Uint8Array(12);
  crypto.getRandomValues(bytes);
  return "palv" + [...bytes].map((b) => b.toString(16).padStart(2, "0")).join("");
}
