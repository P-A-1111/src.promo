// Shared frontend hardening helpers: HTML sanitization for the static
// institutional pages, URL validation for feed/third-party data, and
// prototype-safe lookups. No DOM dependency, so SSR prerendering gets
// exactly the same sanitized output as the browser.

export function safeDecode(value: string, fallback = ""): string {
  try { return decodeURIComponent(value); } catch { return fallback; }
}

const FORBIDDEN_KEYS = new Set(["__proto__", "constructor", "prototype"]);
export function lookupOwn<T>(obj: Record<string, T> | null | undefined, key: string): T | undefined {
  if (!obj || FORBIDDEN_KEYS.has(key)) return undefined;
  return Object.prototype.hasOwnProperty.call(obj, key) ? obj[key] : undefined;
}
export function hasOwnKey(obj: object | null | undefined, key: string): boolean {
  return !!obj && !FORBIDDEN_KEYS.has(key) && Object.prototype.hasOwnProperty.call(obj, key);
}

function isPrivateHost(hostname: string): boolean {
  const h = hostname.toLowerCase().replace(/^\[|\]$/g, "");
  if (h === "localhost" || h.endsWith(".localhost") || h.endsWith(".local") || h.endsWith(".internal")) return true;
  if (h === "::1" || h.startsWith("fe80:") || h.startsWith("fc") && h.includes(":") || h.startsWith("fd") && h.includes(":")) return true;
  const m = h.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
  if (m) {
    const [a, b] = [Number(m[1]), Number(m[2])];
    return a === 0 || a === 10 || a === 127 || (a === 169 && b === 254) ||
      (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || a >= 224;
  }
  return false;
}

// Absolute https URL on a public host, no embedded credentials.
// Returns the normalized URL or "" when it must not be used.
export function safeHttpsUrl(value: unknown): string {
  if (typeof value !== "string" || !value || value.length > 4096) return "";
  try {
    const u = new URL(value.trim());
    if (u.protocol !== "https:" || u.username || u.password || isPrivateHost(u.hostname)) return "";
    return u.href;
  } catch { return ""; }
}

// Same-origin relative path ("/go/123", "/search?q=x") or public https.
// Rejects javascript:/data:/protocol-relative and backslash tricks.
export function safeLinkUrl(value: unknown, fallback = "#"): string {
  if (typeof value !== "string" || !value || value.length > 4096) return fallback;
  const v = value.trim();
  if (v.startsWith("/") && !v.startsWith("//") && !v.includes("\\")) return v;
  if (v.startsWith("#")) return v;
  if (/^(mailto|tel):/i.test(v)) return v;
  return safeHttpsUrl(v) || fallback;
}

// Feed image: public https, or a same-origin relative path. The fly
// proxy form (https://fly.palv.org/...?url=<encoded>) stays as-is;
// unwrapping ?url= is only allowed from a src.promo host (below).
export function safeImageUrl(value: unknown): string {
  if (typeof value !== "string" || !value) return "";
  const v = value.trim();
  if (v.startsWith("/") && !v.startsWith("//") && !v.includes("\\")) return v;
  const u = safeHttpsUrl(v);
  if (!u) return "";
  // Shopinfo migrated VTEX -> Shopify; the old VTEX image account is
  // inactive ("Conta Inativa", 400 on every photo), so feed photos on
  // that host are dead. Treat as no photo instead of a broken image.
  try {
    const parsed = new URL(u);
    const inner = parsed.searchParams.get("url") || "";
    if (parsed.hostname.toLowerCase() === "shopinfo.vteximg.com.br" || /shopinfo\.vteximg\.com\.br/i.test(inner)) return "";
  } catch { /* keep u */ }
  return u;
}

// Every raster image is served as WebP through our converter
// pass through untouched.
export function webpImageUrl(value: unknown, w: number, h: number, fit: "cover" | "contain" = "cover"): string {
  const u = safeImageUrl(value);
  if (!u || u.startsWith("/") || /\.svg(\?|$)/i.test(u)) return u;
  // The API already delivers a signed converter photo (p.palv.org) at the
  // right size (card 360, offer 900). Wrapping it again created a cold
  // cache key and, worse, unwrapping above 720px produced a URL without a
  // signature that the converter rejects with 403: the offer's main
  // through as they came, at any size.
  try {
    const host = new URL(u).hostname.toLowerCase();
    if (host === "p.palv.org" || host === "fly.palv.org") return u;
  } catch { /* fall through to the normal flow */ }
  return `https://p.palv.org/?url=${encodeURIComponent(u)}&w=${w}&h=${h}&fit=${fit}&output=webp`;
}
export function webpSrcSet(value: unknown, widths: number[]): string {
  return widths.map((w) => `${webpImageUrl(value, w, w)} ${w}w`).join(", ");
}

// Fallback when the proxy image fails: only unwrap ?url= when the outer
// URL is on src.promo (our own proxy) and the inner one is public https.
// An arbitrary feed host must not be able to bounce the browser to an
// attacker-chosen URL through this parameter.
export function unwrapProxyImageUrl(value: string): string {
  try {
    const outer = new URL(value);
    const host = outer.hostname.toLowerCase();
    if (outer.protocol !== "https:" || (host !== "src.promo" && !host.endsWith(".src.promo") && !host.endsWith(".palv.org"))) return "";
    const inner = outer.searchParams.get("url");
    return inner ? safeHttpsUrl(inner) : "";
  } catch { return ""; }
}

// Video/media from the feed: public https or same-origin relative only.
export const safeMediaUrl = safeImageUrl;

// --- HTML sanitizer (allowlist rebuild) ---------------------------------
const ALLOWED_TAGS = new Set([
  "a", "abbr", "article", "b", "blockquote", "br", "caption", "cite", "code",
  "dd", "div", "dl", "dt", "em", "h1", "h2", "h3", "h4", "h5", "h6", "hr",
  "i", "img", "li", "nav", "ol", "p", "pre", "section", "small", "span",
  "strong", "sub", "sup", "table", "tbody", "td", "tfoot", "th", "thead",
  "tr", "u", "ul",
]);
// Tags whose *contents* are dropped too, not just the tag itself.
const DROP_CONTENT_TAGS = new Set([
  "script", "style", "iframe", "object", "embed", "form", "button", "input",
  "textarea", "select", "option", "svg", "math", "template", "noscript",
  "title", "head", "link", "meta", "base", "frame", "frameset", "applet",
  "audio", "video", "source", "track", "canvas",
]);
const VOID_TAGS = new Set(["br", "hr", "img"]);
const ALLOWED_ATTRS = new Set([
  "id", "class", "title", "lang", "dir", "scope", "colspan", "rowspan",
  "width", "height", "alt",
]);

function escapeAttr(v: string): string {
  return v.replace(/&/g, "&amp;").replace(/"/g, "&quot;")
    .replace(/</g, "&lt;").replace(/>/g, "&gt;");
}
function escapeText(v: string): string {
  // Text nodes: escape angle brackets; keep existing entities (&amp; etc.)
  // intact by not touching ampersands that form a valid entity.
  return v.replace(/</g, "&lt;").replace(/>/g, "&gt;")
    .replace(/&(?!(?:amp|lt|gt|quot|apos|#\d+|#x[0-9a-fA-F]+);)/g, "&amp;");
}

export function sanitizeHtml(html: string): string {
  if (!html) return "";
  const input = html.replace(/<!--[\s\S]*?-->/g, "");
  const tokenRe = /<\/?[a-zA-Z][^<>]*>|[^<]+|</g;
  let out = "";
  let dropDepth = 0;
  let dropTag = "";
  let m: RegExpExecArray | null;
  while ((m = tokenRe.exec(input)) !== null) {
    const tok = m[0];
    if (!tok.startsWith("<") || tok === "<") {
      if (!dropDepth) out += escapeText(tok);
      continue;
    }
    const tagMatch = tok.match(/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)([\s\S]*?)\/?>$/);
    if (!tagMatch) { if (!dropDepth) out += escapeText(tok); continue; }
    const closing = tagMatch[1] === "/";
    const tag = tagMatch[2].toLowerCase();
    if (dropDepth) {
      if (tag === dropTag) dropDepth += closing ? -1 : 1;
      continue;
    }
    if (DROP_CONTENT_TAGS.has(tag)) {
      if (!closing && !VOID_TAGS.has(tag)) { dropDepth = 1; dropTag = tag; }
      continue;
    }
    if (!ALLOWED_TAGS.has(tag)) continue; // strip tag, keep its text
    if (closing) {
      if (!VOID_TAGS.has(tag)) out += `</${tag}>`;
      continue;
    }
    // Parse attributes (quoted, single-quoted or bare).
    const attrSrc = tagMatch[3];
    const attrs: string[] = [];
    const attrRe = /([a-zA-Z][a-zA-Z0-9-]*)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'`=<>]+)))?/g;
    let am: RegExpExecArray | null;
    let href = "";
    let src = "";
    while ((am = attrRe.exec(attrSrc)) !== null) {
      const name = am[1].toLowerCase();
      const value = am[2] ?? am[3] ?? am[4] ?? "";
      if (name.startsWith("on") || name === "style" || name === "srcdoc" ||
          name === "formaction" || name === "xlink:href") continue;
      if (tag === "a" && name === "href") { href = safeLinkUrl(value, ""); continue; }
      if (tag === "img" && name === "src") { src = safeImageUrl(value); continue; }
      if (ALLOWED_ATTRS.has(name) || name.startsWith("aria-")) {
        if (value) attrs.push(`${name}="${escapeAttr(value)}"`);
      }
    }
    if (tag === "a") {
      if (href) attrs.push(`href="${escapeAttr(href)}"`);
      if (/^https:\/\//i.test(href)) attrs.push(`rel="noopener noreferrer"`);
    }
    if (tag === "img") {
      if (!src) continue; // image without a safe source is dropped
      attrs.push(`src="${escapeAttr(src)}"`, `loading="lazy"`,
        `decoding="async"`, `referrerpolicy="no-referrer"`);
    }
    out += `<${tag}${attrs.length ? " " + attrs.join(" ") : ""}>`;
  }
  return out;
}

// Third-party script injection allowlist. Dynamic partner scripts
// (FastCMP/GTM/AdSense/...) cannot carry SRI because the vendor serves
// a changing bundle per account; the mitigation is that only these exact
// https hosts may ever be injected by our code, with no credentials in
// the URL and a strict referrer policy.
export const THIRD_PARTY_SCRIPT_HOSTS = new Set([
  "clerk.src.promo",
  "www.googletagmanager.com",
  "pagead2.googlesyndication.com",
  "mc.yandex.ru",
  "widget.getyourguide.com",
  "widget.brambles.ai",
  "a.magsrv.com",
  "imasdk.googleapis.com",
  "cdn.jsdelivr.net",
  "viralvikings.com",
]);

export function isAllowedScriptUrl(value: string): boolean {
  try {
    const u = new URL(value);
    return u.protocol === "https:" && !u.username && !u.password &&
      THIRD_PARTY_SCRIPT_HOSTS.has(u.hostname.toLowerCase());
  } catch { return false; }
}
