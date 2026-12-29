// Whop Pixel funnel events. The pixel itself only loads after
// FastCMP (TCF) analytics consent (head snippet), so events fired before
// consent stay in memory and flush only if consent is granted on this
// page; without consent nothing is sent.
type WhopFn = { track: (name: string, params?: Record<string, unknown>) => void };
const pending: [string, Record<string, unknown>][] = [];
let listening = false;
function flush() {
  const w = (window as unknown as { whop?: WhopFn }).whop;
  if (!w) return;
  while (pending.length) {
    const [name, params] = pending.shift()!;
    try { w.track(name, params); } catch {}
  }
}
export function whopTrack(name: string, params: Record<string, unknown> = {}) {
  try {
    const w = (window as unknown as { whop?: WhopFn }).whop;
    if (w) { w.track(name, params); return; }
    pending.push([name, params]);
    if (!listening) {
      listening = true;
      document.addEventListener("palv-tcf-consent", () => setTimeout(flush, 150));
    }
  } catch {}
}
export function whopOnce(key: string, name: string, params: Record<string, unknown> = {}) {
  try {
    const k = "whop-once:" + key;
    if (sessionStorage.getItem(k)) return;
    sessionStorage.setItem(k, "1");
  } catch {}
  whopTrack(name, params);
}
