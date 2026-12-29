// Live channel: one WebSocket, tagged messages from the server.
// price_update / hot_new carry real catalog data; telemetry is anonymous
// aggregate only. View pings are sent only with analytics consent.
import { readConsent, gpc } from "./consent-state";

export type LivePrice = { id: number; price: number | null; old_price: number | null; discount_percent: number; currency: string };

// Live sections: the server chooses items in real time (rotation algorithm
// per visit seed) and streams tagged snapshot/insert/remove/update diffs.
export type LiveSectionEvent =
  | { type: "section_snapshot"; section: string; label?: string; href?: string; offers: any[] }
  | { type: "section_update"; section: string; label?: string; href?: string; added: any[]; removed: number[]; updated: any[]; order: number[] }
  | { type: "section_remove"; section: string }
  | { type: "section_error"; reason?: string };

type SectionSub = {
  payload: Record<string, unknown>;
  handler: (ev: LiveSectionEvent) => void;
};
const sectionSubs = new Set<SectionSub>();

const prices = new Map<number, LivePrice>();
const listeners = new Set<() => void>();
let online = 0;
let started = false;
let socket: WebSocket | null = null;
let connected = false;
let pingMs: number | null = null;
let pingSeq = 0;
let pingTimer: ReturnType<typeof setInterval> | null = null;
const pingSent = new Map<number, number>();

export function livePrice(id: number): LivePrice | undefined { return prices.get(id); }
export function liveOnline(): number { return online; }
export function liveConnected(): boolean { return connected; }
export function livePing(): number | null { return pingMs; }
function sendPing() {
  if (socket?.readyState !== WebSocket.OPEN) return;
  // Drop pings older than 10s; if the newest is stale, force reconnect.
  const now = performance.now();
  pingSent.forEach((t, id) => { if (now - t > 10000) pingSent.delete(id); });
  const id = ++pingSeq;
  pingSent.set(id, performance.now());
  try { socket.send(JSON.stringify({ type: "ping", ping_id: id })); } catch { pingSent.delete(id); }
}
export function onLive(fn: () => void): () => void { listeners.add(fn); return () => listeners.delete(fn); }
function emit() { listeners.forEach((f) => { try { f(); } catch {} }); }

export function startLive() {
  if (started || typeof window === "undefined") return;
  started = true;
  const connect = () => {
    try {
      socket = new WebSocket(`wss://${location.host}/ws`);
    } catch { return; }
    socket.onopen = () => {
      connected = true; emit();
      sendPing();
      if (pingTimer) clearInterval(pingTimer);
      pingTimer = setInterval(sendPing, 5000);
      // (Re)subscribe every live section after connect/reconnect.
      sectionSubs.forEach((s) => { try { socket?.send(JSON.stringify(s.payload)); } catch {} });
    };
    socket.onmessage = (ev) => {
      try {
        const m = JSON.parse(String(ev.data)) as { type: string; data: any };
        if (m.type === "pong" && typeof m.data?.ping_id === "number") {
          const sent = pingSent.get(m.data.ping_id);
          if (sent != null) { pingSent.delete(m.data.ping_id); pingMs = Math.max(1, Math.round(performance.now() - sent)); connected = true; emit(); }
        }
        else if (m.type === "price_update" && m.data?.id) { prices.set(m.data.id, m.data); emit(); }
        else if (m.type === "telemetry" && typeof m.data?.online === "number") { online = m.data.online; emit(); }
        else if (m.type === "hot_new") { window.dispatchEvent(new CustomEvent("src-hot-new", { detail: m.data })); }
        else if (m.type.startsWith("section_")) {
          const event = { type: m.type, ...(m.data || {}) } as LiveSectionEvent;
          sectionSubs.forEach((s) => { try { s.handler(event); } catch {} });
        }
      } catch {}
    };
    socket.onclose = () => { socket = null; connected = false; pingMs = null; pingSent.clear(); if (pingTimer) clearInterval(pingTimer); pingTimer = null; emit(); setTimeout(connect, 2000); };
    socket.onerror = () => { try { socket?.close(); } catch {} };
  };
  connect();
}

// Anonymous aggregate view ping, consent-gated (TCF analytics + no opt-out/GPC).
export function liveView(offerId: number) {
  try {
    if (gpc() || localStorage.getItem("palv-optout") === "1") return;
    const c = readConsent() as any;
    const ok = c?.analytics === true || c?.purposes?.["1"] === true;
    if (!ok) return;
    if (socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ type: "view", offer_id: offerId }));
  } catch {}
}

// Subscribe to server-chosen live sections. Personalization headers are
// passed through only when the caller already has them (consent-gated
// upstream in personalizationHeaders()); currency conversion stays local.
export function subscribeSections(
  opts: { country: string; lang: string; seed: number; sections?: string[]; personal?: Record<string, string> },
  handler: (ev: LiveSectionEvent) => void,
): () => void {
  const sub: SectionSub = {
    payload: {
      type: "subscribe",
      country: opts.country,
      lang: opts.lang,
      seed: opts.seed,
      sections: opts.sections || ["selected", "hot", "recommended", "categories"],
      personal: opts.personal || {},
    },
    handler,
  };
  sectionSubs.add(sub);
  startLive();
  if (socket?.readyState === WebSocket.OPEN) {
    try { socket.send(JSON.stringify(sub.payload)); } catch {}
  }
  return () => { sectionSubs.delete(sub); };
}
