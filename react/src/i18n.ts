import { lookupOwn } from "./lib/security";
import en from "./locales/en.json";

// UI translations live in ./locales/<lang>.json — one JSON file per
// language, same keys everywhere. To add or fix a translation, edit the
// JSON file; missing keys fall back to English at runtime via t().

export const LANGS = [
  ["en", "English"], ["pt", "Português"], ["es", "Español"], ["fr", "Français"],
  ["de", "Deutsch"], ["it", "Italiano"], ["ja", "日本語"], ["ko", "한국어"],
  ["zh", "中文"], ["ar", "العربية"], ["hi", "हिन्दी"], ["ru", "Русский"],
  ["tr", "Türkçe"], ["nl", "Nederlands"], ["pl", "Polski"],
] as const;
export type Lang = (typeof LANGS)[number][0];
export const LANG_CODES = LANGS.map(([c]) => c) as Lang[];
export function langFromPath(path = typeof location === "undefined" ? "/" : location.pathname): Lang {
  const first = path.split("/").filter(Boolean)[0] as Lang;
  return LANG_CODES.includes(first) && first !== "en" ? first : "en";
}
export function stripLang(path = typeof location === "undefined" ? "/" : location.pathname): string {
  const lang = langFromPath(path);
  if (lang === "en") return path || "/";
  const rest = path.slice(lang.length + 1);
  return rest || "/";
}
export function langPath(lang: Lang, path: string): string {
  const safe: Lang = LANG_CODES.includes(lang) ? lang : "en";
  const clean = path.startsWith("/") ? path : `/${path}`;
  return safe === "en" ? clean : `/${safe}${clean === "/" ? "/" : clean}`;
}
export function currentLangPath(path: string): string {
  return langPath(langFromPath(), path);
}

export type MsgKey = keyof typeof en;
type Dict = Record<MsgKey, string>;

export const DICTS: Partial<Record<Lang, Dict>> = { en };
const loaders: Record<string, () => Promise<{ default: Dict }>> = {
  pt: () => import("./locales/pt.json"), es: () => import("./locales/es.json"),
  fr: () => import("./locales/fr.json"), de: () => import("./locales/de.json"),
  it: () => import("./locales/it.json"), ja: () => import("./locales/ja.json"),
  ko: () => import("./locales/ko.json"), zh: () => import("./locales/zh.json"),
  ar: () => import("./locales/ar.json"), hi: () => import("./locales/hi.json"),
  ru: () => import("./locales/ru.json"), tr: () => import("./locales/tr.json"),
  nl: () => import("./locales/nl.json"), pl: () => import("./locales/pl.json"),
};
export async function loadDict(lang: Lang): Promise<void> {
  if (DICTS[lang] || !loaders[lang]) return;
  try { DICTS[lang] = (await loaders[lang]()).default; } catch {}
}
if (typeof location !== "undefined") { void loadDict(langFromPath()); }
export function t(lang: Lang, key: MsgKey): string {
  return lookupOwn(DICTS, lang)?.[key] || en[key];
}
