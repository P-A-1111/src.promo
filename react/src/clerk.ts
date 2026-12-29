// Clerk account (login by email code / magic link / Google when enabled in
// the Clerk dashboard). ClerkJS loads lazily only when the person taps
// Account or a favorite heart — never on plain page views, so SEO, speed
// and the consent setup stay untouched. The publishable key is public by
// design; the secret key lives only in the server .env.
//
// ClerkJS v6 (Core 3) ships WITHOUT the prebuilt UI: mountSignIn /
// openSignIn silently render nothing unless the @clerk/ui bundle is loaded
// and its constructor is handed to Clerk.load({ ui: { ClerkUI } }).
// That missing bundle is what left /account empty after the v5 -> v6 bump
// (2026-12-21). Load both scripts in parallel, then load Clerk with the UI.
import { isAllowedScriptUrl } from "./lib/security";

const PUBLISHABLE_KEY = "pk_live_REPLACE_WITH_YOUR_CLERK_PUBLISHABLE_KEY";
const FRONTEND_API = "clerk.src.promo";
// Exact pins (versions Clerk's CDN was serving when audited, 2026-12-22):
// a floating @6/@1 would silently ship unreviewed auth code. Bump both
// together and re-test sign-in; SRI is not possible because Clerk serves
// per-instance bundles and lazy chunks from the same host.
const CLERK_JS_VERSION = "6.50.1";
const CLERK_UI_VERSION = "1.47.2";

declare global {
  interface Window {
    Clerk?: any;
    __internal_ClerkUICtor?: any;
  }
}

function loadScript(src: string, publishableKey = false): Promise<void> {
  if (!isAllowedScriptUrl(src)) return Promise.reject(new Error("clerk script host not allowed"));
  return new Promise((resolve, reject) => {
    const s = document.createElement("script");
    s.async = true;
    s.crossOrigin = "anonymous";
    s.referrerPolicy = "strict-origin-when-cross-origin";
    if (publishableKey) s.dataset.clerkPublishableKey = PUBLISHABLE_KEY;
    s.src = src;
    s.onload = () => resolve();
    s.onerror = () => reject(new Error(`clerk script failed: ${src}`));
    document.head.appendChild(s);
  });
}

let loading: Promise<any> | null = null;
let clerkVerified = false; // true only for the instance our pinned scripts defined
export function loadClerk(): Promise<any> {
  if (clerkVerified && window.Clerk?.loaded) return Promise.resolve(window.Clerk);
  if (loading) return loading;
  loading = (async () => {
    // A pre-existing window.Clerk / UI constructor is never trusted: any
    // earlier script (or injected markup) could have planted a fake that
    // harvests credentials or tokens. Drop it and load the pinned bundle
    // from clerk.src.promo ourselves.
    if (!clerkVerified) {
      try { delete window.Clerk; } catch { window.Clerk = undefined; }
      try { delete window.__internal_ClerkUICtor; } catch { window.__internal_ClerkUICtor = undefined; }
    }
    await Promise.all([
      loadScript(`https://${FRONTEND_API}/npm/@clerk/clerk-js@${CLERK_JS_VERSION}/dist/clerk.browser.js`, true),
      loadScript(`https://${FRONTEND_API}/npm/@clerk/ui@${CLERK_UI_VERSION}/dist/ui.browser.js`),
    ]);
    if (!window.Clerk) throw new Error("clerk load failed");
    if (!window.__internal_ClerkUICtor) throw new Error("clerk ui load failed");
    // native Clerk design, no custom appearance (Pietro 2026-12-21)
    await Promise.race([window.Clerk.load({ ui: { ClerkUI: window.__internal_ClerkUICtor } }),
      new Promise((_, rej) => setTimeout(() => rej(new Error("clerk load timeout")), 12000))]);
    clerkVerified = true;
    return window.Clerk;
  })().catch((e) => {
    loading = null; // allow a retry tap instead of caching the failure
    throw e;
  });
  return loading;
}

export async function clerkToken(): Promise<string | null> {
  const clerk = await loadClerk();
  if (!clerk.user || !clerk.session) return null;
  return clerk.session.getToken();
}

export async function accountFetch(path: string, init: RequestInit = {}): Promise<any> {
  // The Bearer token only ever goes to our own origin's /api/ paths:
  // an absolute or protocol-relative URL here would leak the session
  // token to a third party.
  let target: URL;
  try { target = new URL(path, location.origin); } catch { throw new Error("bad account path"); }
  if (target.origin !== location.origin || !target.pathname.startsWith("/api/")) {
    throw new Error("accountFetch is same-origin /api/ only");
  }
  const token = await clerkToken();
  if (!token) throw new Error("not signed in");
  const headers = new Headers(init.headers || {});
  headers.set("Content-Type", "application/json");
  headers.set("Authorization", `Bearer ${token}`); // ours wins over caller-supplied
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), 10000);
  let r: Response;
  try {
    r = await fetch(target.pathname + target.search, {
      ...init, signal: ctl.signal,
      credentials: "same-origin",
      redirect: "error",
      headers,
    });
  } finally { clearTimeout(timer); }
  if (!r.ok) throw new Error(String(r.status));
  return r.json();
}

// Favorite ids cached locally so hearts render filled without loading
// Clerk on every page; the server copy is the source of truth after login.
const FAV_KEY = "palv-favs";
const cleanFavIds = (ids: unknown): number[] =>
  Array.isArray(ids)
    ? [...new Set(ids.filter((x) => Number.isInteger(x) && (x as number) > 0))].slice(0, 500) as number[]
    : [];
export function cachedFavs(): Set<number> {
  try { return new Set(cleanFavIds(JSON.parse(localStorage.getItem(FAV_KEY) || "[]"))); } catch { return new Set(); }
}
export function cacheFavs(ids: number[]) {
  const clean = cleanFavIds(ids);
  try { localStorage.setItem(FAV_KEY, JSON.stringify(clean)); } catch {}
  window.dispatchEvent(new CustomEvent("palv-favs", { detail: clean }));
}

// Cached public profile (name + avatar URL only) so the header shows the
// person's photo immediately on return visits, before ClerkJS loads.
export type CachedProfile = { name: string; imageUrl: string; email: string };
const PROFILE_KEY = "src-profile";
export function cachedProfile(): CachedProfile | null {
  try { const v = JSON.parse(localStorage.getItem(PROFILE_KEY) || "null");
    return v && typeof v.name === "string" ? v : null; } catch { return null; }
}
export function cacheProfile(user: any) {
  try {
    if (!user) { localStorage.removeItem(PROFILE_KEY); return; }
    const email = user.primaryEmailAddress?.emailAddress || user.emailAddresses?.[0]?.emailAddress || "";
    const name = user.fullName || user.firstName || user.username || (email ? email.split("@")[0] : "");
    localStorage.setItem(PROFILE_KEY, JSON.stringify({ name, imageUrl: user.imageUrl || "", email }));
  } catch {}
}
