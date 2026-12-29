// Cap (fw.palv.org) gate for abuse-prone actions only: sign-in,
// price alert, favorite write, visual search. Visible card, solves
// automatically with no tap; checkbox fallback only if auto fails.
// Fail-open by Pietro's order: fw down returns "" and action proceeds;
// server still rejects an invalid token with 403 while fw is healthy.
const FW_HOST = "fw.src.promo";
const ENDPOINT = `https://${FW_HOST}/${import.meta.env.VITE_CAP_SITE_KEY || ""}/`;
let scriptPromise: Promise<void> | null = null;
function loadScript(): Promise<void> {
  if ((window as any).Cap) return Promise.resolve();
  scriptPromise ??= new Promise((resolve, reject) => {
    const s = document.createElement("script");
    s.src = "https://cdn.jsdelivr.net/npm/cap-widget@0.1.69";
    s.onload = () => resolve(); s.onerror = () => reject(new Error("cap script"));
    document.head.appendChild(s);
  });
  return scriptPromise;
}
async function fwHealthy(): Promise<boolean> {
  try {
    const ctl = new AbortController(); setTimeout(() => ctl.abort(), 2500);
    const r = await fetch(`https://${FW_HOST}/health`, { signal: ctl.signal, cache: "no-store" });
    return r.ok;
  } catch { return false; }
}
// Preload: solve in background on idle so the click does not wait.
// Token cached, renewed before expiry, consumed once then re-warmed.
let cached: { token: string; at: number } | null = null;
let warming: Promise<void> | null = null;
const TOKEN_TTL = 4 * 60 * 1000;
async function solveQuiet(): Promise<string> {
  if (!(await fwHealthy())) return "";
  await loadScript();
  const Cap = (window as any).Cap;
  const r: any = await Promise.race([new Cap({ apiEndpoint: ENDPOINT }).solve(),
    new Promise((_, rej) => setTimeout(() => rej(new Error("timeout")), 12000))]);
  return r?.token || "";
}
export function warmCap(): void {
  if (warming || (cached && Date.now() - cached.at < TOKEN_TTL)) return;
  warming = (async () => {
    try { const t = await solveQuiet(); if (t) cached = { token: t, at: Date.now() }; } catch {}
    warming = null;
    setTimeout(warmCap, TOKEN_TTL);
  })();
}
export function preloadCap(): void {
  const idle = (window as any).requestIdleCallback as ((cb: () => void, o?: object) => void) | undefined;
  if (idle) idle(() => warmCap(), { timeout: 9000 }); else setTimeout(warmCap, 6000);
}
export async function capToken(action: string): Promise<string> {
  if (cached && Date.now() - cached.at < TOKEN_TTL) {
    const t = cached.token; cached = null; warmCap(); return t;
  }
  if (!(await fwHealthy())) return ""; // fail-open
  const overlay = document.createElement("div");
  overlay.setAttribute("role", "dialog"); overlay.setAttribute("aria-live", "polite");
  overlay.style.cssText = "position:fixed;inset:0;z-index:9999;display:grid;place-items:center;background:rgba(8,8,12,.72);backdrop-filter:blur(6px);padding:20px";
  overlay.innerHTML = `<div style="width:min(400px,100%);background:#17171d;border:1px solid #34343a;border-radius:20px;padding:26px 22px;text-align:center;color:#f4f4f5;font-family:system-ui,sans-serif">
    <div style="font-size:24px;font-weight:800">palv<span style="color:#a78bfa">.</span></div>
    <p id="palv-cap-status" style="color:#a1a1aa;font-size:14px;line-height:1.5">Verifying you are human — this happens automatically, no tap needed.</p>
    <div id="palv-cap-box"></div></div>`;
  document.body.appendChild(overlay);
  const status = overlay.querySelector("#palv-cap-status") as HTMLElement;
  try {
    await loadScript();
    const Cap = (window as any).Cap;
    const solve = new Cap({ apiEndpoint: ENDPOINT }).solve();
    const timeout = new Promise((_, rej) => setTimeout(() => rej(new Error("timeout")), 12000));
    const r: any = await Promise.race([solve, timeout]);
    if (r?.token) { status.textContent = "Verified."; return r.token as string; }
    throw new Error("no token");
  } catch {
    // Checkbox fallback, visible, only when automatic solving failed.
    if (!(await fwHealthy())) return ""; // fw died mid-check: fail-open
    status.textContent = "Tap the checkbox to continue.";
    return await new Promise<string>((resolve) => {
      const box = document.createElement("cap-widget") as HTMLElement;
      box.setAttribute("data-cap-theme", "dark");
      box.setAttribute("data-cap-api-endpoint", ENDPOINT);
      box.addEventListener("solve", (e: any) => resolve(e.detail?.token || ""));
      box.addEventListener("error", () => resolve(""));
      overlay.querySelector("#palv-cap-box")?.appendChild(box);
      setTimeout(() => resolve(""), 60000);
    });
  } finally {
    setTimeout(() => overlay.remove(), 350);
  }
}
export const capHeaders = async (action: string): Promise<Record<string, string>> => {
  const t = await capToken(action);
  return t ? { "X-Cap-Token": t } : {};
};

// Checkout gate (Pietro 2026-12-27): click buy -> animated
// "Encrypting your session" screen -> visible Cap solving -> checkout.
// Fail-open: Cap down/failing shows the step and moves on, never blocks the purchase.
let gateStyle = false;
function ensureGateStyle(): void {
  if (gateStyle) return; gateStyle = true;
  const s = document.createElement("style");
  s.textContent = `
@keyframes srcGateIn{from{opacity:0;transform:translateY(14px) scale(.97)}to{opacity:1;transform:none}}
@keyframes srcGateRing{to{transform:rotate(360deg)}}
@keyframes srcGatePulse{0%,100%{transform:scale(1)}50%{transform:scale(1.08)}}
@keyframes srcGateShimmer{from{background-position:200% 0}to{background-position:-200% 0}}
@keyframes srcGateDot{0%,80%,100%{opacity:.25;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}
@keyframes srcGateBar{from{width:4%}to{width:92%}}
@keyframes srcGateCheck{from{stroke-dashoffset:60}to{stroke-dashoffset:0}}
.src-gate{position:fixed;inset:0;z-index:10000;display:grid;place-items:center;padding:20px;background:rgba(0,0,0,.78);backdrop-filter:blur(10px) saturate(1.2)}
.src-gate-card{width:min(420px,100%);background:linear-gradient(160deg,#161618,#0a0a0b 60%);border:1px solid rgba(255,255,255,.16);border-radius:28px;padding:34px 28px 28px;text-align:center;color:#f5f5f7;font-family:system-ui,-apple-system,sans-serif;box-shadow:0 40px 100px rgba(0,0,0,.7),inset 0 1px 0 rgba(255,255,255,.12);animation:srcGateIn .45s cubic-bezier(.2,.9,.25,1.2)}
.src-gate-lock{position:relative;width:92px;height:92px;margin:0 auto 18px;display:grid;place-items:center}
.src-gate-lock::before,.src-gate-lock::after{content:"";position:absolute;inset:0;border-radius:50%;border:1.5px solid transparent}
.src-gate-lock::before{border-top-color:#fff;border-right-color:rgba(255,255,255,.35);animation:srcGateRing 1.1s linear infinite}
.src-gate-lock::after{inset:9px;border-bottom-color:rgba(255,255,255,.8);border-left-color:rgba(255,255,255,.25);animation:srcGateRing 1.7s linear infinite reverse}
.src-gate-lock svg{animation:srcGatePulse 1.6s ease-in-out infinite}
.src-gate h2{margin:0 0 8px;font-size:24px;font-weight:800;letter-spacing:-.02em;background:linear-gradient(100deg,#fff 40%,#8e8e93 50%,#fff 60%);background-size:200% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;animation:srcGateShimmer 2.2s linear infinite}
.src-gate p{margin:0;color:#a1a1a6;font-size:14px;line-height:1.55}
.src-gate-dots span{display:inline-block;width:6px;height:6px;margin:14px 3px 0;border-radius:50%;background:#fff;animation:srcGateDot 1.2s infinite}
.src-gate-dots span:nth-child(2){animation-delay:.15s}.src-gate-dots span:nth-child(3){animation-delay:.3s}
.src-gate-bar{height:4px;border-radius:99px;background:rgba(255,255,255,.14);margin:20px 0 4px;overflow:hidden}
.src-gate-bar i{display:block;height:100%;border-radius:99px;background:#fff;animation:srcGateBar 2.6s cubic-bezier(.2,.7,.3,1) forwards}
.src-gate-steps{display:flex;justify-content:space-between;margin-top:14px;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:#6e6e73}
.src-gate-steps b{color:#fff;font-weight:700}
.src-gate-cap{margin-top:18px;display:grid;place-items:center;min-height:0}
.src-gate.done .src-gate-lock::before,.src-gate.done .src-gate-lock::after{animation:none;border-color:rgba(255,255,255,.25)}
.src-gate-check path{stroke-dasharray:60;animation:srcGateCheck .5s ease forwards}
@media (prefers-reduced-motion:reduce){.src-gate *{animation-duration:.01s!important;animation-iteration-count:1!important}}`;
  document.head.appendChild(s);
}
const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));
export async function encryptSessionGate(): Promise<string> {
  ensureGateStyle();
  const overlay = document.createElement("div");
  overlay.className = "src-gate"; overlay.setAttribute("role", "dialog");
  overlay.setAttribute("aria-live", "polite"); overlay.setAttribute("aria-label", "Encrypting your session");
  overlay.innerHTML = `<div class="src-gate-card"><img src="https://static.palv.org/shop/src-logo.svg" alt="SRC" style="height:26px;margin:0 auto 18px;display:block;filter:invert(1)"/>
    <div class="src-gate-lock"><svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="4" y="10" width="16" height="10" rx="2.5"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><circle cx="12" cy="15" r="1.6" fill="#fff" stroke="none"/></svg></div>
    <h2>Encrypting your session</h2>
    <p id="src-gate-status">Securing your connection before checkout opens.</p>
    <div class="src-gate-dots" aria-hidden="true"><span></span><span></span><span></span></div>
    <div class="src-gate-bar"><i></i></div>
    <div class="src-gate-cap" id="src-gate-cap"></div>
    <div class="src-gate-steps"><b>Encrypt</b><span>Verify</span><span>Checkout</span></div>
  </div>`;
  document.body.appendChild(overlay);
  const status = overlay.querySelector("#src-gate-status") as HTMLElement;
  const steps = overlay.querySelectorAll(".src-gate-steps > *");
  const started = Date.now();
  let token = "";
  try {
    if (!(await fwHealthy())) {
      status.textContent = "Verification service is busy — securing your session…";
      await wait(1600);
    } else {
      steps[0].removeAttribute("style"); steps[1].innerHTML = "<b>Verify</b>";
      status.textContent = "One quick human check, then your checkout opens.";
      await loadScript();
      // Cap visible on screen while it solves on its own; if it fails, the
      // widget stays for a tap. Whoever delivers a token first wins.
      const box = document.createElement("cap-widget") as HTMLElement;
      box.setAttribute("data-cap-theme", "dark");
      box.setAttribute("data-cap-api-endpoint", ENDPOINT);
      overlay.querySelector("#src-gate-cap")?.appendChild(box);
      token = await new Promise<string>((resolve) => {
        let done = false; const finish = (t: string) => { if (!done) { done = true; resolve(t); } };
        box.addEventListener("solve", (e: any) => finish(e.detail?.token || ""));
        box.addEventListener("error", () => {});
        const Cap = (window as any).Cap;
        new Cap({ apiEndpoint: ENDPOINT }).solve()
          .then((r: any) => { if (r?.token) finish(r.token); })
          .catch(() => {});
        setTimeout(() => finish(""), 20000); // fail-open, never blocks
      });
    }
  } catch { token = ""; }
  // Closes with an animated check, minimum total time to build trust.
  const elapsed = Date.now() - started;
  if (elapsed < 2600) await wait(2600 - elapsed);
  overlay.classList.add("done");
  steps[2].innerHTML = "<b>Checkout</b>";
  status.textContent = "Session secured. Opening checkout…";
  const lock = overlay.querySelector(".src-gate-lock") as HTMLElement;
  lock.innerHTML = `<svg class="src-gate-check" width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12.5 9.5 18 20 6.5"/></svg>`;
  await wait(650);
  overlay.style.transition = "opacity .3s"; overlay.style.opacity = "0";
  setTimeout(() => overlay.remove(), 320);
  return token;
}
