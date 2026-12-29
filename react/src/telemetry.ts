import { analyticsAllowed } from "./personalization";

// First-party aggregate telemetry (Pietro 2026-12-27), our own way:
// Web Vitals, JS/resource/promise errors, consented usage, light A/B,
// slow-connection detection and a small beacon batch. Nothing is sent
// without analytics consent; GPC/opt-out stop everything (checked via
// analyticsAllowed on every flush). No query text, no user id, no
// personal data ever leaves the browser.
type Ev = { t: string; n: string; v?: number; l?: string };
const queue: Ev[] = [];
let started = false;
let variant = "a";

export function abVariant(): string { return variant; }

function push(e: Ev) {
  if (queue.length < 80) queue.push(e);
}
function flush() {
  if (!queue.length) return;
  if (!analyticsAllowed()) { queue.length = 0; return; }
  const body = JSON.stringify({ events: queue.splice(0, 50) });
  try {
    if (navigator.sendBeacon?.("/api/telemetry", new Blob([body], { type: "application/json" }))) return;
  } catch {}
  fetch("/api/telemetry", { method: "POST", headers: { "Content-Type": "application/json" }, body, keepalive: true }).catch(() => {});
}

function cleanLabel(s: string): string {
  return s.replace(/https?:\/\/\S+/g, "").replace(/[^\w .:/-]/g, " ").trim().slice(0, 40) || "other";
}

function initVitals() {
  try {
    const nav = performance.getEntriesByType("navigation")[0] as PerformanceNavigationTiming | undefined;
    if (nav) push({ t: "vital", n: "ttfb", v: Math.round(nav.responseStart) });
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) {
        if (e.entryType === "paint" && e.name === "first-contentful-paint")
          push({ t: "vital", n: "fcp", v: Math.round(e.startTime) });
        if (e.entryType === "largest-contentful-paint")
          push({ t: "vital", n: "lcp", v: Math.round(e.startTime) });
        if (e.entryType === "layout-shift" && !(e as PerformanceEntry & { hadRecentInput?: boolean }).hadRecentInput)
          push({ t: "vital", n: "cls", v: Math.round(((e as PerformanceEntry & { value?: number }).value || 0) * 1000) });
        if (e.entryType === "event" && e.duration >= 40)
          push({ t: "vital", n: "inp", v: Math.round(e.duration) });
        if (e.entryType === "longtask")
          push({ t: "vital", n: "longtask", v: Math.round(e.duration) });
      }
    }).observe({ type: "paint", buffered: true } as PerformanceObserverInit);
    for (const type of ["largest-contentful-paint", "layout-shift", "longtask"])
      try { new PerformanceObserver((l) => { for (const e of l.getEntries()) {
        if (type === "largest-contentful-paint") push({ t: "vital", n: "lcp", v: Math.round(e.startTime) });
        if (type === "layout-shift" && !(e as PerformanceEntry & { hadRecentInput?: boolean }).hadRecentInput)
          push({ t: "vital", n: "cls", v: Math.round(((e as PerformanceEntry & { value?: number }).value || 0) * 1000) });
        if (type === "longtask") push({ t: "vital", n: "longtask", v: Math.round(e.duration) });
      } }).observe({ type, buffered: true } as PerformanceObserverInit); } catch {}
    try { new PerformanceObserver((l) => { for (const e of l.getEntries()) if (e.duration >= 40) push({ t: "vital", n: "inp", v: Math.round(e.duration) }); })
      .observe({ type: "event", buffered: true, durationThreshold: 40 } as PerformanceObserverInit); } catch {}
  } catch {}
}

function initErrors() {
  window.addEventListener("error", (e) => {
    const target = e.target as HTMLElement | null;
    if (target && target !== (window as unknown as HTMLElement) && "tagName" in target) {
      push({ t: "error", n: "resource", l: cleanLabel(target.tagName.toLowerCase()) });
      return;
    }
    push({ t: "error", n: "js", l: cleanLabel(String(e.message || "error")) });
  }, true);
  window.addEventListener("unhandledrejection", (e) => {
    push({ t: "error", n: "promise", l: cleanLabel(String((e.reason as Error)?.message || e.reason || "rejection")) });
  });
}

function initUsage() {
  document.addEventListener("click", (e) => {
    const a = (e.target as Element | null)?.closest?.("a[href]") as HTMLAnchorElement | null;
    if (!a) return;
    const url = new URL(a.href, location.href);
    if (url.pathname === "/go" || url.pathname.startsWith("/go/")) push({ t: "usage", n: "outbound" });
    else if (/\/offer\//.test(url.pathname)) push({ t: "usage", n: "offer_click" });
    else if (url.origin !== location.origin) push({ t: "usage", n: "external" });
  }, true);
  document.addEventListener("submit", (e) => {
    const form = e.target as HTMLFormElement;
    if (form.getAttribute("role") === "search" || /\/search/.test(form.action || "")) {
      const q = String(new FormData(form).get("q") || "");
      push({ t: "usage", n: "search", l: q.length <= 3 ? "short" : q.length <= 20 ? "medium" : "long" });
    }
  }, true);
  document.addEventListener("change", (e) => {
    const el = e.target as HTMLSelectElement;
    if (el.tagName === "SELECT") push({ t: "usage", n: "filter", l: cleanLabel(el.getAttribute("aria-label") || el.name || "select") });
  }, true);
}

function initConnectionAndAB() {
  const conn = (navigator as Navigator & { connection?: { saveData?: boolean; effectiveType?: string; downlink?: number } }).connection;
  const slow = !!conn && (conn.saveData === true || /2g|3g/.test(conn.effectiveType || "") || (conn.downlink ?? 10) < 1.5);
  document.documentElement.dataset.connection = slow ? "slow" : "fast";
  if (slow) document.documentElement.classList.add("palv-slow-conn");
  push({ t: "conn", n: "effective", l: cleanLabel(conn?.effectiveType || "unknown") });
  // Light A/B: stable variant only with consent, default "a" otherwise.
  try {
    if (analyticsAllowed()) {
      let v = localStorage.getItem("palv-ab-home") || "";
      if (v !== "a" && v !== "b") { v = Math.random() < 0.5 ? "a" : "b"; localStorage.setItem("palv-ab-home", v); }
      variant = v;
    } else localStorage.removeItem("palv-ab-home");
  } catch {}
  document.documentElement.dataset.abHome = variant;
  push({ t: "ab", n: "home", l: variant });
}

export function initTelemetry() {
  if (started || typeof window === "undefined") return;
  started = true;
  initConnectionAndAB();
  initVitals();
  initErrors();
  initUsage();
  setInterval(flush, 10000);
  document.addEventListener("visibilitychange", () => { if (document.visibilityState === "hidden") flush(); });
  window.addEventListener("pagehide", flush);
  window.addEventListener("palv-consent", () => setTimeout(flush, 100));
  // Service worker: cache/offline, registered in idle time.
  if ("serviceWorker" in navigator) {
    const register = () => navigator.serviceWorker.register("/sw.js", { scope: "/" }).catch(() => {});
    if ("requestIdleCallback" in window) requestIdleCallback(register, { timeout: 5000 });
    else setTimeout(register, 2500);
  }
}
