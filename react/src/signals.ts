// Unified visitor profile signals (Pietro 2026-12-27): FingerprintJS
// (open source, MIT) + advanced device signals in the CreepJS spirit
// (WebGL/canvas/audio/fonts/headless-lies, implemented first-party —
// CreepJS itself ships only as a full-page demo script, not an
// importable library) + ipinfo.zip /api/me network/geo data. All three
// merge server-side into one profile per anonymous uid, used as Gorse
// user labels for recommendations.
//
// Consent: everything here is analytics-gated through
// analyticsAllowed() — EEA/UK fail-closed until the person accepts
// analytics, outside the zone functional by default, opt-out/GPC
// always off. Collection is lazy (idle time, seconds after load),
// once per week per browser, skipped on Save-Data/2g, and every step
// has a timeout so a slow signal never blocks the page or mobile UI.
// The raw IP address is never sent to our server: ipinfo.zip already
// sees it (that is how /api/me works), we forward only the derived
// country/city/ASN/flags.
import { analyticsAllowed, anonymousId } from "./personalization";

const DONE_KEY = "palv-profile-at";
const WEEK = 7 * 24 * 3600 * 1000;

type Profile = Record<string, string | number | boolean | string[]>;

const clip = (v: unknown, n = 80): string =>
  typeof v === "string" ? v.replace(/[\u0000-\u001f\u007f]/g, "").slice(0, n) : "";

async function sha16(text: string): Promise<string> {
  try {
    const buf = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(text));
    return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, "0")).join("").slice(0, 16);
  } catch { return ""; }
}

function withTimeout<T>(p: Promise<T>, ms: number): Promise<T | null> {
  return Promise.race([p, new Promise<null>((r) => setTimeout(() => r(null), ms))]);
}

// --- FingerprintJS: stable visitor id + component summary ---
async function fingerprintSignals(p: Profile) {
  try {
    const FingerprintJS = (await import("@fingerprintjs/fingerprintjs")).default;
    const agent = await withTimeout(FingerprintJS.load({ monitoring: false }), 6000);
    if (!agent) return;
    const result = await withTimeout(agent.get(), 6000);
    if (!result) return;
    p.fp_id = clip(result.visitorId, 64);
    const c = result.components as Record<string, { value?: unknown }>;
    const val = (k: string) => c[k]?.value;
    if (typeof val("platform") === "string") p.platform = clip(val("platform"), 40);
    if (typeof val("timezone") === "string") p.timezone = clip(val("timezone"), 60);
    if (Array.isArray(val("languages"))) p.languages = (val("languages") as unknown[]).flat().slice(0, 5).map((x) => clip(x, 20)).filter(Boolean);
    const screen = val("screenResolution");
    if (Array.isArray(screen)) p.screen = `${screen[0]}x${screen[1]}`;
    if (typeof val("hardwareConcurrency") === "number") p.cores = val("hardwareConcurrency") as number;
    if (typeof val("deviceMemory") === "number") p.memory_gb = val("deviceMemory") as number;
    if (typeof val("touchSupport") === "object" && val("touchSupport"))
      p.touch_points = Number((val("touchSupport") as { maxTouchPoints?: number }).maxTouchPoints || 0);
    if (typeof val("colorDepth") === "number") p.color_depth = val("colorDepth") as number;
    if (typeof val("vendor") === "string") p.vendor = clip(val("vendor"), 40);
    if (typeof val("colorGamut") === "string") p.color_gamut = clip(val("colorGamut"), 20);
    if (typeof val("hdr") === "boolean") p.hdr = val("hdr") as boolean;
    if (typeof val("contrast") === "string") p.contrast = clip(val("contrast"), 20);
    if (typeof val("reducedMotion") === "boolean") p.reduced_motion = val("reducedMotion") as boolean;
    if (typeof val("forcedColors") === "boolean") p.forced_colors = val("forcedColors") as boolean;
    if (typeof val("monochrome") === "number") p.monochrome = val("monochrome") as number;
    if (Array.isArray(val("fontPreferences")))
      p.font_prefs = (val("fontPreferences") as unknown[]).slice(0, 6).map((x) => String(x)).join(",");
    const math = val("math");
    if (math && typeof math === "object") p.math_hash = await sha16(JSON.stringify(math));
  } catch { /* fingerprint is best-effort */ }
}

// --- Advanced device signals (CreepJS-style, first-party) ---
async function advancedSignals(p: Profile) {
  try {
    const nav = navigator as Navigator & { deviceMemory?: number; connection?: { effectiveType?: string; saveData?: boolean; downlink?: number; rtt?: number } };
    p.ua_brands = clip(((navigator as unknown as { userAgentData?: { brands?: { brand: string }[] } }).userAgentData?.brands || [])
      .map((b) => b.brand).join(","), 80);
    p.mobile_hint = !!(navigator as unknown as { userAgentData?: { mobile?: boolean } }).userAgentData?.mobile;
    if (nav.connection?.effectiveType) p.connection = clip(nav.connection.effectiveType, 10);
    if (typeof nav.connection?.downlink === "number") p.downlink = nav.connection.downlink;
    p.dpr = Math.round((window.devicePixelRatio || 1) * 100) / 100;
    p.viewport = `${innerWidth}x${innerHeight}`;
    p.pointer = matchMedia("(pointer: coarse)").matches ? "coarse" : "fine";
    p.hover = matchMedia("(hover: hover)").matches;
    p.dark_mode = matchMedia("(prefers-color-scheme: dark)").matches;
    // Lies / headless checks: cheap inconsistencies, counted not judged.
    let lies = 0;
    if ((navigator as unknown as { webdriver?: boolean }).webdriver) lies++;
    if (!navigator.languages?.length) lies++;
    if (navigator.plugins && navigator.plugins.length === 0 && !/Mobile|Android|iPhone/i.test(navigator.userAgent)) lies++;
    if (/HeadlessChrome/.test(navigator.userAgent)) lies++;
    p.lies = lies;
    // WebGL renderer (GPU model is a strong device-tier signal).
    try {
      const canvas = document.createElement("canvas");
      const gl = canvas.getContext("webgl") as WebGLRenderingContext | null;
      if (gl) {
        const ext = gl.getExtension("WEBGL_debug_renderer_info");
        if (ext) {
          p.gpu_vendor = clip(String(gl.getParameter(ext.UNMASKED_VENDOR_WEBGL)), 60);
          p.gpu_renderer = clip(String(gl.getParameter(ext.UNMASKED_RENDERER_WEBGL)), 80);
        }
        p.webgl_hash = await sha16([
          gl.getParameter(gl.VERSION), gl.getParameter(gl.SHADING_LANGUAGE_VERSION),
          gl.getParameter(gl.MAX_TEXTURE_SIZE), gl.getSupportedExtensions()?.length || 0,
        ].join("|"));
      }
    } catch {}
    // Canvas hash on a tiny offscreen canvas (no layout, no paint).
    try {
      const canvas = document.createElement("canvas");
      canvas.width = 120; canvas.height = 30;
      const ctx = canvas.getContext("2d");
      if (ctx) {
        ctx.textBaseline = "top";
        ctx.font = "14px Arial";
        ctx.fillStyle = "#f60"; ctx.fillRect(0, 0, 60, 20);
        ctx.fillStyle = "#069"; ctx.fillText("src.promo", 2, 4);
        p.canvas_hash = await sha16(canvas.toDataURL());
      }
    } catch {}
    // Audio hash via a short offline render (no sound, no permission).
    try {
      const Offline = window.OfflineAudioContext || (window as unknown as { webkitOfflineAudioContext?: typeof OfflineAudioContext }).webkitOfflineAudioContext;
      if (Offline) {
        const ctx = new Offline(1, 4410, 44100);
        const osc = ctx.createOscillator();
        osc.type = "triangle"; osc.frequency.value = 10000;
        const comp = ctx.createDynamicsCompressor();
        osc.connect(comp); comp.connect(ctx.destination);
        osc.start(0);
        const buf = await withTimeout(ctx.startRendering(), 2500);
        if (buf) {
          const data = buf.getChannelData(0);
          let sum = 0;
          for (let i = 0; i < data.length; i += 100) sum += Math.abs(data[i]);
          p.audio_hash = await sha16(sum.toFixed(6));
        }
      }
    } catch {}
    // Font probe: count of a fixed list actually present (width diff).
    try {
      const fonts = ["Arial", "Verdana", "Georgia", "Times New Roman", "Courier New", "Comic Sans MS", "Impact", "Tahoma", "Trebuchet MS", "Segoe UI", "Roboto", "Helvetica Neue", "Menlo", "Consolas", "Noto Sans"];
      const canvas = document.createElement("canvas");
      const ctx = canvas.getContext("2d");
      if (ctx) {
        const base = "mmmmmmmmmmlli";
        ctx.font = "72px monospace";
        const baseWidth = ctx.measureText(base).width;
        const present = fonts.filter((f) => {
          ctx.font = `72px "${f}", monospace`;
          return ctx.measureText(base).width !== baseWidth;
        });
        p.fonts = present.slice(0, 15);
      }
    } catch {}
  } catch { /* best-effort */ }
}

// --- ipinfo.zip: network/geo derived from the visitor IP ---
async function ipSignals(p: Profile) {
  try {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 4500);
    const res = await fetch("https://ipinfo.zip/api/me", {
      signal: ctrl.signal, credentials: "omit", referrerPolicy: "no-referrer",
      headers: { Accept: "application/json" },
    }).finally(() => clearTimeout(timer));
    if (!res.ok) return;
    const d = (await res.json()) as Record<string, unknown>;
    const loc = (d.location || {}) as Record<string, unknown>;
    const asn = (d.asn || {}) as Record<string, unknown>;
    // Derived fields only — the raw IP (d.ip) is never forwarded.
    if (typeof loc.country_code === "string") p.ip_country = clip(loc.country_code, 2);
    if (typeof loc.city === "string") p.ip_city = clip(loc.city, 60);
    if (typeof loc.state === "string") p.ip_region = clip(loc.state, 60);
    if (typeof loc.continent === "string") p.ip_continent = clip(loc.continent, 20);
    if (typeof loc.currency_code === "string") p.ip_currency = clip(loc.currency_code, 8);
    if (typeof d.isp === "string") p.isp = clip(d.isp, 60);
    if (typeof asn.asn === "number") p.asn = asn.asn;
    if (typeof asn.org === "string") p.asn_org = clip(asn.org, 60);
    if (typeof d.usage_type === "string") p.usage_type = clip(d.usage_type, 30);
    if (typeof d.connection_type === "string") p.connection_type = clip(d.connection_type, 30);
    for (const flag of ["is_vpn", "is_proxy", "is_tor", "is_mobile", "is_datacenter", "is_anonymous", "is_relay"] as const)
      if (typeof d[flag] === "boolean") p[flag] = d[flag] as boolean;
    const threat = d.threat as { score?: number; level?: string } | undefined;
    if (typeof threat?.score === "number") p.threat_score = threat.score;
  } catch { /* best-effort */ }
}

let started = false;
export function initSignals() {
  if (started || typeof window === "undefined") return;
  started = true;
  const run = async () => {
    if (!analyticsAllowed()) return;
    try {
      const last = Number(localStorage.getItem(DONE_KEY) || 0);
      if (Date.now() - last < WEEK) return;
      const conn = (navigator as Navigator & { connection?: { saveData?: boolean; effectiveType?: string } }).connection;
      if (conn?.saveData || /(^|-)2g$/.test(conn?.effectiveType || "")) return;
    } catch {}
    const uid = anonymousId(true);
    if (!uid) return;
    const profile: Profile = { v: 1 };
    // Sequential and idle: never competes with first paint or taps.
    await fingerprintSignals(profile);
    if (!analyticsAllowed()) return;
    await advancedSignals(profile);
    if (!analyticsAllowed()) return;
    await ipSignals(profile);
    if (!analyticsAllowed()) return;
    try {
      const res = await fetch("/api/events", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ uid, type: "profile", profile }),
        keepalive: true,
      });
      if (res.ok) localStorage.setItem(DONE_KEY, String(Date.now()));
    } catch {}
  };
  const schedule = () => {
    if ("requestIdleCallback" in window) requestIdleCallback(() => void run(), { timeout: 8000 });
    else setTimeout(() => void run(), 3500);
  };
  // Consent may arrive after load (EEA banner): collect then, once.
  if (analyticsAllowed()) setTimeout(schedule, 3500);
  window.addEventListener("palv-consent", () => { if (analyticsAllowed()) schedule(); });
  document.addEventListener("palv-tcf-consent", () => setTimeout(() => { if (analyticsAllowed()) schedule(); }, 120));
}
