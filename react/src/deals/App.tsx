import { createContext, lazy, Suspense, useContext, useEffect, useMemo, useRef, useState } from "react";
const Footer = lazy(() => import("../components/Footer")); // below the fold: own chunk
const SrcWhopCheckout = lazy(() => import("./SrcWhopCheckout"));
const ExploreMap = lazy(() => import("./ExploreMap"));
const TravelCalendar = lazy(() => import("./TravelCalendar"));
const AirportCombo = lazy(() => import("./TravelFields").then((m) => ({ default: m.AirportCombo })));
const TravelSelect = lazy(() => import("./TravelFields").then((m) => ({ default: m.TravelSelect })));
const TravelNumber = lazy(() => import("./TravelFields").then((m) => ({ default: m.TravelNumber })));
const TravelText = lazy(() => import("./TravelFields").then((m) => ({ default: m.TravelText })));
let AIRLINES: Record<string, string> = {};
import("./airlines.json").then((m) => { AIRLINES = m.default as Record<string, string>; }).catch(() => {});
const airlineName = (code?: string) => code ? (AIRLINES[code.toUpperCase()] || code) : "";
const AirlineLogo = ({ code }: { code?: string }) => code && /^[A-Z0-9]{2}$/i.test(code) ? <img className="airline-logo" src={`https://pics.avs.io/200/200/${code.toUpperCase()}.png`} alt="" width="28" height="28" loading="lazy" onError={(e)=>{(e.target as HTMLImageElement).style.display="none"}} /> : null;
import { IconFlame, IconCompass, IconPlane, IconBed, IconCar, IconTicket, IconTag, IconSearch, IconChevronLeft, IconChevronRight, IconArrowRight, IconMapPin, IconCalendar, IconUsers, IconCamera, IconLink, IconSpeakerphone, IconX, IconZoomIn } from "../components/icons";
const MagnetButton = lazy(() => import("../components/kokonutui/magnet-button").then((m) => ({ default: m.MagnetButton })));
const DotField = lazy(() => import("../components/flexdots/dot-field").then((m) => ({ default: m.DotField })));
const ShineBorder = lazy(() => import("../components/magicui/shine-border").then((m) => ({ default: m.ShineBorder })));
import { AnimatedGradientText, AnimatedListItem, AuroraText, Backlight, BlurFade, BorderBeam, Dock, DockIcon, DotPattern, HeroVideoDialog, Lens, MagicCard, Marquee, NumberTicker, RainbowButton, RippleButton, ShimmerButton, TextAnimate } from "../components/magicui/magic";
const Rating = lazy(() => import("@smastrom/react-rating").then(async (m) => { await import("@smastrom/react-rating/style.css"); return { default: m.Rating }; }));
import { Button } from "@heroui/react/button";
import { Card } from "@heroui/react/card";
import { Chip } from "@heroui/react/chip";
import { Skeleton } from "@heroui/react/skeleton";
import { Tabs } from "@heroui/react/tabs";
import { Pagination } from "@heroui/react/pagination";
import { ToggleButton } from "@heroui/react/toggle-button";
import { ToggleButtonGroup } from "@heroui/react/toggle-button-group";
import { Checkbox } from "@heroui/react/checkbox";
import { CheckboxGroup } from "@heroui/react/checkbox-group";
import { ScrollShadow } from "@heroui/react/scroll-shadow";
import { Link } from "@heroui/react/link";
import { Input } from "@heroui/react/input";
import { ProgressBar } from "@heroui/react/progress-bar";
import { Button as UntitledButton } from "../components/untitledui/button";
import { BadgeWithDot as UntitledBadge } from "../components/untitledui/badges";
import { Command } from "cmdk";
import { SrcModal, SrcTip, SrcSelect, SrcAccordion, SrcCrumbs, Badge, Spinner, Toast, notify } from "../components/ui/src-primitives";
import { openConsent, readConsent, gpc, type Consent } from "../consent-state";
import { anonymousId, dataLayerEvent, initPersonalization, personalizationHeaders, rememberHotIds, rememberInterestWords, trackEvent } from "../personalization";
import { isAllowedScriptUrl, lookupOwn, safeDecode, safeHttpsUrl, safeImageUrl, safeLinkUrl, safeMediaUrl, unwrapProxyImageUrl, webpImageUrl, webpSrcSet } from "../lib/security";
import { AnimatedHighlightText } from "../components/ruixen/animated-highlight-text";
import { loadClerk, accountFetch, cachedFavs, cacheFavs, cachedProfile, cacheProfile } from "../clerk";
import { matomoEvent, matomoOfferView, matomoPageView, matomoSearch } from "../matomo";
import { capHeaders, encryptSessionGate } from "../cap";
import { whopTrack, whopOnce } from "../whop";
import { startLive, livePrice, liveOnline, onLive, liveView, subscribeSections, type LiveSectionEvent } from "../live";
import AuthButtons from "../components/AuthButtons";
import Brand from "../components/Brand";
import { LANGS, langFromPath, stripLang, langPath, currentLangPath as lp, t, type Lang } from "../i18n";
const LANG: Lang = langFromPath();
// Charset marker (Amazon-style __mk_ field): hidden non-ASCII value per
// language; the server detects a mangled submission and repairs the query.
const CHARSET_MARKERS: Record<Lang, string> = {
  en: "ÅMÅŽÕÑ", pt: "ÅMÅŽÕÑçã", es: "ÅMÅŽÕÑñ¡", fr: "ÅMÅŽÕÑçé",
  de: "ÅMÅŽÕÑßü", it: "ÅMÅŽÕÑàè", ja: "日本語テスト", ko: "한국어시험",
  zh: "中文测试", ar: "اختبار", hi: "परीक्षण", ru: "тест",
  tr: "ÅMÅŽÕÑğş", nl: "ÅMÅŽÕÑë", pl: "ÅMÅŽÕÑłż",
};
const tr = (k: Parameters<typeof t>[1]) => t(LANG, k);
const apiLang = (url: string) => LANG === "en" || !url.startsWith("/api/") ? url : url + (url.includes("?") ? "&" : "?") + "lang=" + LANG;
initPersonalization();
import("../signals").then((m) => m.initSignals()).catch(() => {});
matomoPageView();

type Offer = {
  id: number; title: string; type: string; category: string; merchant: string;
  price: number | null; old_price: number | null; discount_percent: number;
  store_discount_percent?: number;
  price_signal?: { kind: string | null; label: string | null; checks?: number; lowest_price?: number; drop_percent?: number } | null;
  visual_score?: number; orders?: number | null; trending_orders?: boolean;
  description?: string; description_source?: string; hotel_stars?: number | null;
  images?: string[]; video?: string | null; video_hls?: string | null; specs?: Record<string, string>; brand?: string;
  fulfillment?: string; is_src_store?: boolean;
  currency: string; country?: string; ship_country?: string | null; image: string; url: string; go_url: string; updated_at: string;
};

type LocaleState = { country: string; currency: string; rates: Record<string, number>; fxDate: string | null; setCountry: (c: string) => void; setCurrency: (c: string) => void };
const LocaleCtx = createContext<LocaleState>({ country: "US", currency: "USD", rates: { USD: 1 }, fxDate: null, setCountry: () => {}, setCurrency: () => {} });
const useLocale = () => useContext(LocaleCtx);
function useReducedMotion() {
  const [reduce, setReduce] = useState(() => typeof matchMedia !== "undefined" && matchMedia("(prefers-reduced-motion: reduce)").matches);
  useEffect(() => { const mq = matchMedia("(prefers-reduced-motion: reduce)"); const f = () => setReduce(mq.matches); mq.addEventListener("change", f); return () => mq.removeEventListener("change", f); }, []);
  return reduce;
}

// Hand-draggable marquee (Pietro 2026-12-22): the horizontal drag
// scrubs the CSS animation's currentTime via WAAPI; on release, play()
// resumes the normal loop from where it stopped. loopFraction = fraction
// of the track width one cycle travels (keywords 4 copies = 1/4, stores 2 = 1/2).
type MarqueeDrag = { pointerId: number; startX: number; anim: Animation | null; startTime: number; duration: number; loopPx: number; moved: boolean };
const marqueeDrags = new WeakMap<HTMLElement, MarqueeDrag>();
function marqueeDragProps(loopFraction: number) {
  const finish = (e: React.PointerEvent<HTMLDivElement>) => {
    const viewport = e.currentTarget;
    const st = marqueeDrags.get(viewport);
    if (!st || st.pointerId !== e.pointerId) return;
    marqueeDrags.delete(viewport);
    if (st.moved) {
      // Dragged: the click that comes on release must not open the link.
      const suppress = (ev: Event) => { ev.preventDefault(); ev.stopPropagation(); };
      viewport.addEventListener("click", suppress, { capture: true, once: true });
      setTimeout(() => viewport.removeEventListener("click", suppress, true), 350);
    }
    st.anim?.play();
    ((marqueeDrags as any)._anims as Animation[] | undefined)?.forEach((a) => a.play());
  };
  return {
    onPointerDown: (e: React.PointerEvent<HTMLDivElement>) => {
      if (e.pointerType === "mouse" && e.button !== 0) return;
      const tracks = e.currentTarget.querySelectorAll<HTMLElement>(".magic-marquee-track, .cat-track");
      const track = tracks[0] ?? (e.currentTarget.firstElementChild as HTMLElement | null);
      if (!track) return;
      const anims = [...tracks].flatMap((t) => t.getAnimations());
      const anim = anims.find((a) => /marquee|scroll/.test((a as CSSAnimation).animationName || "")) ?? anims[0] ?? null;
      (marqueeDrags as any)._anims = anims;
      const duration = anim?.effect?.getTiming().duration;
      marqueeDrags.set(e.currentTarget, {
        pointerId: e.pointerId, startX: e.clientX, anim,
        startTime: Number(anim?.currentTime ?? 0),
        duration: typeof duration === "number" ? duration : 0,
        loopPx: track.scrollWidth * loopFraction, moved: false,
      });
      anim?.pause();
      anims.forEach((a) => a.pause());
    },
    onPointerMove: (e: React.PointerEvent<HTMLDivElement>) => {
      const st = marqueeDrags.get(e.currentTarget);
      if (!st || st.pointerId !== e.pointerId || !st.anim || !st.duration || !st.loopPx) return;
      const dx = e.clientX - st.startX;
      if (!st.moved && Math.abs(dx) < 6) return;
      if (!st.moved) { st.moved = true; try { e.currentTarget.setPointerCapture(e.pointerId); } catch { /* noop */ } }
      const t = st.startTime - dx * (st.duration / st.loopPx);
      st.anim.currentTime = ((t % st.duration) + st.duration) % st.duration;
      ((marqueeDrags as any)._anims as Animation[] | undefined)?.forEach((a) => { a.currentTime = st.anim!.currentTime; });
    },
    onPointerUp: finish,
    onPointerCancel: finish,
    onDragStart: (e: React.DragEvent) => e.preventDefault(),
  };
}
const COUNTRIES: [string, string, string][] = [["US","United States","USD"],["CN","China","CNY"],["GB","United Kingdom","GBP"],["DE","Germany","EUR"],["JP","Japan","JPY"],["FR","France","EUR"],["CA","Canada","CAD"],["AU","Australia","AUD"],["BR","Brazil","BRL"],["IN","India","INR"],["KR","South Korea","KRW"],["ES","Spain","EUR"],["IT","Italy","EUR"],["NL","Netherlands","EUR"],["MX","Mexico","MXN"],["CH","Switzerland","CHF"],["PT","Portugal","EUR"],["PE","Peru","PEN"],["AR","Argentina","ARS"],["CL","Chile","CLP"],["CO","Colombia","COP"],["UY","Uruguay","UYU"],["PY","Paraguay","PYG"],["BO","Bolivia","BOB"],["EC","Ecuador","USD"],["AE","United Arab Emirates","AED"],["SA","Saudi Arabia","SAR"],["TR","Turkey","TRY"],["PL","Poland","PLN"],["CZ","Czech Republic","CZK"],["SE","Sweden","SEK"],["NO","Norway","NOK"],["DK","Denmark","DKK"],["FI","Finland","EUR"],["IE","Ireland","EUR"],["BE","Belgium","EUR"],["AT","Austria","EUR"],["GR","Greece","EUR"],["HU","Hungary","HUF"],["RO","Romania","RON"],["ID","Indonesia","IDR"],["TH","Thailand","THB"],["PH","Philippines","PHP"],["MY","Malaysia","MYR"],["SG","Singapore","SGD"],["HK","Hong Kong","HKD"],["NZ","New Zealand","NZD"],["ZA","South Africa","ZAR"],["IL","Israel","ILS"],["UA","Ukraine","UAH"],["GT","Guatemala","GTQ"],["CR","Costa Rica","CRC"],["PA","Panama","USD"],["DO","Dominican Republic","DOP"],["PR","Puerto Rico","USD"],["VE","Venezuela","VES"],["BG","Bulgaria","EUR"],["HR","Croatia","EUR"],["SK","Slovakia","EUR"],["SI","Slovenia","EUR"],["LT","Lithuania","EUR"],["LV","Latvia","EUR"],["EE","Estonia","EUR"],["CY","Cyprus","EUR"],["MT","Malta","EUR"],["LU","Luxembourg","EUR"],["IS","Iceland","ISK"],["RS","Serbia","RSD"],["BA","Bosnia and Herzegovina","BAM"],["AL","Albania","ALL"],["MK","North Macedonia","MKD"],["MD","Moldova","MDL"],["GE","Georgia","GEL"],["BY","Belarus","BYN"],["RU","Russia","RUB"],["TW","Taiwan","TWD"],["VN","Vietnam","VND"],["PK","Pakistan","PKR"],["BD","Bangladesh","BDT"],["LK","Sri Lanka","LKR"],["NP","Nepal","NPR"],["KH","Cambodia","KHR"],["MM","Myanmar","MMK"],["KZ","Kazakhstan","KZT"],["QA","Qatar","QAR"],["KW","Kuwait","KWD"],["OM","Oman","OMR"],["BH","Bahrain","BHD"],["EG","Egypt","EGP"],["MA","Morocco","MAD"],["TN","Tunisia","TND"],["DZ","Algeria","DZD"],["JO","Jordan","JOD"],["NG","Nigeria","NGN"],["KE","Kenya","KES"],["GH","Ghana","GHS"],["AO","Angola","AOA"],["MZ","Mozambique","MZN"],["CI","Ivory Coast","XOF"],["SN","Senegal","XOF"],["CM","Cameroon","XAF"],["ET","Ethiopia","ETB"],["TZ","Tanzania","TZS"],["UG","Uganda","UGX"]];
const CURRENCIES = ["USD","CNY","GBP","EUR","JPY","CAD","AUD","BRL","INR","KRW","MXN","CHF","PEN","ARS","CLP","COP","UYU","PYG","BOB","AED","SAR","TRY","PLN","CZK","SEK","NOK","DKK","HUF","RON","IDR","THB","PHP","MYR","SGD","HKD","NZD","ZAR","ILS","UAH","GTQ","CRC","DOP","VES","ISK","RSD","BAM","ALL","MKD","MDL","GEL","BYN","RUB","TWD","VND","PKR","BDT","LKR","NPR","KHR","MMK","KZT","QAR","KWD","OMR","BHD","EGP","MAD","TND","DZD","JOD","NGN","KES","GHS","AOA","MZN","XOF","XAF","ETB","TZS","UGX"];
const LOCALES: Record<string, string> = {en:"en-US",pt:"pt-BR",es:"es-ES",fr:"fr-FR",de:"de-DE",it:"it-IT",ja:"ja-JP",ko:"ko-KR",zh:"zh-CN",ar:"ar-EG",hi:"hi-IN",ru:"ru-RU",tr:"tr-TR",nl:"nl-NL",pl:"pl-PL"};
const validCurrency = (cur: unknown): string =>
  typeof cur === "string" && CURRENCIES.includes(cur.toUpperCase()) ? cur.toUpperCase() : "USD";
const fmtCur = (v: number, cur: string) => {
  const currency = validCurrency(cur);
  try {
    return new Intl.NumberFormat(lookupOwn(LOCALES, LANG) || "en-US", { style: "currency", currency, maximumFractionDigits: ["JPY","KRW","VND","CLP","COP","PYG","UGX","TZS","KHR","MMK","ISK","HUF"].includes(currency) ? 0 : 2 }).format(v);
  } catch { return `${currency} ${v.toFixed(2)}`; }
};
function useMoney() {
  const { currency, rates } = useLocale();
  const conv = (o: Offer, v: number | null) => {
    if (v == null) return null;
    const src = validCurrency(o.currency);
    if (src === currency) return { text: fmtCur(v, currency), original: "" };
    const rate = (k: string) => { const x = lookupOwn(rates, k); return typeof x === "number" && isFinite(x) && x > 0 ? x : undefined; };
    const r = src === "USD" ? rate(currency) : (rate(currency) && rate(src) ? rate(currency)! / rate(src)! : undefined);
    if (!r) return { text: fmtCur(v, src), original: "" };
    return { text: fmtCur(v * r, currency), original: fmtCur(v, src) };
  };
  return {
    money: (o: Offer) => conv(o, o.price)?.text ?? tr("seePrice"),
    oldMoney: (o: Offer) => conv(o, o.old_price)?.text ?? "",
    original: (o: Offer) => conv(o, o.price)?.original ?? "",
  };
}
const offerPath = (o: Offer) => {
  try {
    const u = new URL(o.url, location.origin);
    // WS/internal API may carry palv.org URLs; the path is still ours.
    if (/^\/offer\/\d+/.test(u.pathname)) return lp(u.pathname + u.search);
    const host = u.hostname.toLowerCase();
    if (u.origin === location.origin || host === "src.promo" || host.endsWith(".src.promo")) {
      return u.pathname + u.search;
    }
  } catch {}
  return lp(`/offer/${o.id}`);
};
// Must match PHP slug() (iconv transliteration + "item" fallback), or
// card links break for names like Æsop/Straße/Łódź/non-Latin stores.
const storeSlug = (m: string) => m.toLowerCase().replace(/æ/g, "ae").replace(/œ/g, "oe").replace(/ß/g, "ss").replace(/ø/g, "o").replace(/ł/g, "l").replace(/đ/g, "d").replace(/ð/g, "d").replace(/þ/g, "th").normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "") || "item";
const SHORT_CAT: Record<string,string> = { "Consumer Electronics": "Tech", "Home & Kitchen": "Home", "Sports & Outdoors": "Sports", "Sports & Entertainment": "Sports", "Beauty & Personal Care": "Beauty", "Beauty & Health": "Beauty", "Health & Beauty": "Beauty", "Health & Household": "Health", "Tools & Home Improvement": "Tools", "Clothing, Shoes & Jewelry": "Fashion", "Toys & Games": "Toys", "Toys & Hobbies": "Toys", "Automotive Parts & Accessories": "Auto", "Automobiles, Parts & Accessories": "Auto", "Home Appliances": "Home", "Computer & Office": "Computers", "Phones & Telecommunications Accessories": "Phones", "Home & Garden": "Home & garden", "Luggage & Bags": "Bags", "Industrial & Business": "Industrial", "Home Improvement": "Home" };
const shortCat = (c?: string, title = "") => {
  const t = title.toLowerCase();
  if (/earbuds?|earphones?|headphones?|headset|bluetooth speaker|soundbar|\bspeaker\b/.test(t)) return "Audio";
  if (/smart ?watch|wrist ?watch|fitness tracker|automatic watch|mechanical watch/.test(t)) return "Watches";
  if (/andaime|escada|furadeira|parafusadeira|ferramenta|esmerilhadeira|lixadeira|scaffold|power drill|angle grinder|tool kit|tool set/.test(t)) return "Tools";
  if (/game controller|gamepad|\bcontroller\b|\bhandheld\b|gaming (headset|keyboard|mouse|chair|monitor)|mouse gamer|vr headset/.test(t)) return "Gaming";
  if (/perfume|skincare|serum|makeup|lipstick|sunscreen|hair dryer|electric toothbrush/.test(t)) return "Beauty";
  if (/sneakers?|running shoes|bicycle|dumbbell|yoga mat|camping tent|fishing rod|massage gun|electric scooter|backpack|sunglasses/.test(t)) return "Sports";
  if (/action camera|mirrorless camera|digital camera|\bdrone\b|gimbal/.test(t)) return "Cameras";
  if (/robot vacuum|vacuum cleaner|air fryer|coffee maker|espresso machine|air purifier|desk lamp/.test(t)) return "Home";
  if (/laptop|smartphone|iphone|tablet|monitor|mechanical keyboard|mini pc/.test(t)) return "Electronics";
  if (/toothbrush|dental|teeth|oral care/.test(t)) return "Beauty";
  if (/oil spray|spray bottle|bbq|kitchen|cooking|pan|knife|cutting board/.test(t)) return "Kitchen";
  if (/drain|clog|plumbing|pipe cleaner|sink/.test(t)) return "Home";
  if (!c) return "";
  const mapped = lookupOwn(SHORT_CAT, c);
  if (mapped) return mapped;
  // Long feed category ("Home & Garden, Furniture / Home Storage /
  // Kitchen Storage"): show only the short final segment, never clipped.
  const parts = c.split("/").map((x) => x.trim()).filter(Boolean);
  const last = parts[parts.length - 1] || c;
  return lookupOwn(SHORT_CAT, last) || last.replace(/\s+(Storage|Accessories|Supplies)$/i, "");
};
const fmtOrders = (n?: number | null) => n == null ? "" : new Intl.NumberFormat(LANG).format(n);
// Real feed rating only: AliExpress evaluate_rate arrives as a percent in
// specs; convert to a 0-5 star value, never invent one when absent.
const offerRating = (o: Offer) => {
  const raw = lookupOwn(o.specs || {}, "Product rating") ?? lookupOwn(o.specs || {}, "Store rating") ?? lookupOwn(o.specs || {}, "Rating");
  const n = raw ? parseFloat(String(raw).replace(",", ".")) : NaN;
  if (!isFinite(n) || n <= 0) return null;
  const stars = n > 5 ? n / 20 : n;
  return stars > 0 && stars <= 5 ? Math.round(stars * 10) / 10 : null;
};

async function getJSON<T>(url: string, extraHeaders?: Record<string, string>): Promise<T> {
  const ctl = new AbortController();
  const t = setTimeout(() => ctl.abort(), 15000);
  const r = await fetch(apiLang(url), { headers: { Accept: "application/json", ...(extraHeaders || {}) }, credentials: "same-origin", signal: ctl.signal }).finally(() => clearTimeout(t));
  if (!r.ok) throw new Error(String(r.status));
  return r.json() as Promise<T>;
}
function useOffers(url: string) {
  const [offers, setOffers] = useState<Offer[] | null>(null);
  const [error, setError] = useState(false);
  useEffect(() => {
    let live = true;
    setOffers(null); setError(false);
    getJSON<{ offers: Offer[] }>(url)
      .then((d) => live && setOffers(d.offers || []))
      .catch(() => live && setError(true));
    return () => { live = false; };
  }, [url]);
  return { offers, error };
}


const STORE_ICONS: Record<string,string> = { aliexpress:"https://static.palv.org/stores/aliexpress-full.svg", alibaba:"https://static.palv.org/stores/alibaba.svg", canon:"https://static.palv.org/stores/canon.svg", huawei:"https://static.palv.org/stores/huawei.svg", diesel:"https://static.palv.org/stores/diesel.svg", gshopper:"https://static.palv.org/stores/gshopper.svg", booking:"https://static.palv.org/stores/booking.svg", travelpayouts:"https://static.palv.org/stores/travelpayouts.png", geekbuying:"https://static.palv.org/stores/geekbuying.png", chicme:"https://static.palv.org/stores/chicme.png", nadula:"https://static.palv.org/stores/nadula.svg", acer:"https://static.palv.org/stores/acer.svg", colorway:"https://static.palv.org/stores/colorway.svg", gstar:"https://static.palv.org/stores/gstar-raw.svg", joom:"https://static.palv.org/stores/joom.svg", spartoo:"https://static.palv.org/stores/spartoo.svg", harfington:"https://static.palv.org/stores/harfington.svg", italojewelry:"https://static.palv.org/stores/italojewelry.png", justfashionnow:"https://static.palv.org/stores/justfashionnow.png", noracora:"https://static.palv.org/stores/noracora.png", stylewe:"https://static.palv.org/stores/stylewe.png", woodestic:"https://static.palv.org/stores/woodestic.png", brinox:"https://static.palv.org/stores/brinox.svg", gamesporium:"https://static.palv.org/stores/gamesporium.png", kenwood:"https://static.palv.org/stores/kenwood.svg", sunsky:"https://static.palv.org/stores/sunsky.png", allpowers:"https://static.palv.org/stores/allpowers.png", yesstyle:"https://static.palv.org/stores/yesstyle-v2.webp" };
// Each logo's background decided by analyzing the real file's color
// spectrum (mean luminance, % white/black, its own background):
// "black" = a light logo goes on black; the rest (dark/colored) on white.
// YesStyle off black: the old PNG had its own black background with
// dark-gray text (unreadable, proof 2026-12-28); the v2 asset restores
// the brand's original white background, dark text on the white chip.
const STORE_BG_BLACK = new Set(["diesel","geekbuying","nadula","colorway","kenwood","spartoo","gamesporium","amoedo","candide","casasbahia","catran","funko","littleduck","lojaodosesportes","malwee","sofanacaixa","americanas","allegrak","doctorslon","icases","intertop","nazih","promofarma","aviasales"]);
const STORE_KEYS: [RegExp,string][] = [[/aliexpress/i,"aliexpress"],[/alibaba/i,"alibaba"],[/canon/i,"canon"],[/huawei/i,"huawei"],[/diesel/i,"diesel"],[/gshopper/i,"gshopper"],[/booking/i,"booking"],[/aviasales/i,"aviasales"],[/travelpayouts/i,"travelpayouts"],[/box\.co/i,"box"],[/very/i,"very"],[/wayfair/i,"wayfair"],[/ecovacs/i,"ecovacs"],[/zygo/i,"zygo"],[/discover ?cars/i,"discovercars"],[/geekbuying/i,"geekbuying"],[/chic ?me/i,"chicme"],[/nadula/i,"nadula"],[/\bacer\b/i,"acer"],[/colorway/i,"colorway"],[/g-?star/i,"gstar"],[/\bjoom\b/i,"joom"],[/spartoo/i,"spartoo"],[/harfington/i,"harfington"],[/italo/i,"italojewelry"],[/just ?fashion ?now/i,"justfashionnow"],[/noracora/i,"noracora"],[/stylewe/i,"stylewe"],[/woodestic/i,"woodestic"],[/brinox/i,"brinox"],[/gamesporium/i,"gamesporium"],[/kenwood/i,"kenwood"],[/sunsky/i,"sunsky"],[/allpowers/i,"allpowers"],[/yesstyle/i,"yesstyle"]];
const faviconLogo = (key: string) => `https://static.palv.org/stores/${key}.webp`;
Object.assign(STORE_ICONS, {
  shopinfo: faviconLogo("shopinfo"), littleduck: faviconLogo("littleduck"),
  candide: faviconLogo("candide"), soulier: faviconLogo("soulier"),
  funko: faviconLogo("funko"), lauriesporte: faviconLogo("lauriesporte"),
  catran: faviconLogo("catran"), hunterfan: faviconLogo("hunterfan"),
  toymania: faviconLogo("toymania"), anhanguera: faviconLogo("anhanguera"),
  amoedo: faviconLogo("amoedo"), sofanacaixa: faviconLogo("sofanacaixa"),
  lojaodosesportes: faviconLogo("lojaodosesportes"), malwee: faviconLogo("malwee"),
  pcyes: faviconLogo("pcyes"), kabum: faviconLogo("kabum"),
  magazineluiza: faviconLogo("magazineluiza"), amazon: faviconLogo("amazon"),
  mercadolivre: faviconLogo("mercadolivre"), shopee: faviconLogo("shopee"),
  americanas: faviconLogo("americanas"), casasbahia: faviconLogo("casasbahia"),
  pichau: faviconLogo("pichau"), terabyte: faviconLogo("terabyte"),
});
Object.assign(STORE_ICONS, {
  allegrak: faviconLogo("allegrak"), budynok: faviconLogo("budynok"),
  icases: faviconLogo("icases"), jumbo: faviconLogo("jumbo"),
  intertop: faviconLogo("intertop"), rulez: faviconLogo("rulez"),
  nazih: faviconLogo("nazih"), doctorslon: faviconLogo("doctorslon"),
  jackery: faviconLogo("jackery"), entozoo: faviconLogo("entozoo"),
  drcowans: faviconLogo("drcowans"), hoshanho: faviconLogo("hoshanho"),
  jimmyeu: faviconLogo("jimmyeu"), monvane: faviconLogo("monvane"),
  friopecas: faviconLogo("friopecas"), motobr: faviconLogo("motobr"),
  mvolo: faviconLogo("mvolo"), vapza: faviconLogo("vapza"),
  sunjoy: faviconLogo("sunjoy"), ferramentaskennedy: faviconLogo("ferramentaskennedy"),
  nutribullet: faviconLogo("nutribullet"), apeborn: faviconLogo("apeborn"),
  promofarma: faviconLogo("promofarma"), amakhaparis: faviconLogo("amakhaparis"),
  ihoverboard: faviconLogo("ihoverboard"), livrariascuritiba: faviconLogo("livrariascuritiba"),
  mundovem: faviconLogo("mundovem"), rovitex: faviconLogo("rovitex"),
  kaspersky: faviconLogo("kaspersky"), travelking: faviconLogo("travelking"),
  discovercars: faviconLogo("discovercars"),
  aviasales: "https://static.palv.org/stores/aviasales.svg",
});
STORE_KEYS.push([/allegra ?k/i,"allegrak"],[/budynok/i,"budynok"],[/icases/i,"icases"],[/jumbo/i,"jumbo"],[/intertop/i,"intertop"],[/rulez/i,"rulez"],[/nazih/i,"nazih"],[/doctorslon/i,"doctorslon"],[/jackery/i,"jackery"],[/entozoo/i,"entozoo"],[/cowan/i,"drcowans"],[/hoshanho/i,"hoshanho"],[/jimmy/i,"jimmyeu"],[/monvane/i,"monvane"],[/friope/i,"friopecas"],[/moto ?br/i,"motobr"],[/mvolo/i,"mvolo"],[/vapza/i,"vapza"],[/sunjoy/i,"sunjoy"],[/kennedy/i,"ferramentaskennedy"],[/nutribullet/i,"nutribullet"],[/ape ?born/i,"apeborn"],[/promofarma/i,"promofarma"],[/amakha/i,"amakhaparis"],[/ihoverboard/i,"ihoverboard"],[/livrarias curitiba/i,"livrariascuritiba"],[/mundo vem/i,"mundovem"],[/rovitex/i,"rovitex"],[/kaspersky/i,"kaspersky"],[/travelking/i,"travelking"]);
STORE_KEYS.push([/shopinfo/i,"shopinfo"],[/little ?duck/i,"littleduck"],[/candide/i,"candide"],[/soulier/i,"soulier"],[/funko/i,"funko"],[/lauri ?esporte/i,"lauriesporte"],[/catran/i,"catran"],[/hunter ?fan/i,"hunterfan"],[/toymania/i,"toymania"],[/anhanguera/i,"anhanguera"],[/amoedo/i,"amoedo"],[/sof[aá] na caixa/i,"sofanacaixa"],[/loj[aã]o dos esportes/i,"lojaodosesportes"],[/malwee/i,"malwee"],[/pcyes/i,"pcyes"],[/kabum/i,"kabum"],[/magazine luiza|magazineluiza/i,"magazineluiza"],[/amazon/i,"amazon"],[/mercado ?livre/i,"mercadolivre"],[/shopee/i,"shopee"],[/americanas/i,"americanas"],[/casas ?bahia/i,"casasbahia"],[/pichau/i,"pichau"],[/terabyte/i,"terabyte"]);
const isSrcStore = (o?: { is_src_store?: boolean; fulfillment?: string; merchant?: string } | null) =>
  !!o && (o.is_src_store === true || o.fulfillment === "dropship" || (o.merchant || "").trim().toUpperCase() === "SRC");
const srcStoreLabel = () => LANG === "pt" ? "Loja SRC" : "SRC Store";
const selectedLabel = () => LANG === "pt" ? "Selecionado" : "Selected";
function StoreLogo({ merchant, big = false, full = false, cube = false }: { merchant: string; big?: boolean; full?: boolean; cube?: boolean }) {
  if ((merchant || "").trim().toUpperCase() === "SRC")
    return <span className={`${big ? "store-logo big full" : "store-logo full"} src-store-logo`} aria-label="SRC"><img className="src-logo-img" src="https://static.palv.org/shop/src-logo.svg?v=2" alt="SRC" width="86" height="20" loading="lazy" decoding="async" /></span>;
  const key = STORE_KEYS.find(([re]) => re.test(merchant || ""))?.[1];
  const src = key ? lookupOwn(STORE_ICONS, key) : undefined;
  const [failed, setFailed] = useState(false);
  // Full real logo replaces the store name; no logo on static = name fallback, never invented.
  const bgClass = key && STORE_BG_BLACK.has(key) ? " logo-on-black" : " logo-on-white";
  if (full && src && !failed) return <span className={`${big ? "store-logo big full" : "store-logo full"}${bgClass}`}><img src={src} alt={merchant} width="90" height="18" loading="lazy" decoding="async" onError={() => setFailed(true)} /></span>;
  const initial = (merchant || "S").trim().charAt(0).toUpperCase() || "S";
  if (cube && (!src || failed)) return <span className="store-cube-monogram" aria-hidden="true">{initial}</span>;
  return <span className={`${big ? "store-logo big" : "store-logo"}${src && !failed ? bgClass : ""}`}>{src && !failed ? <img src={src} alt="" width="90" height="18" loading="lazy" decoding="async" onError={() => setFailed(true)} /> : <span className="store-monogram" aria-hidden="true">{initial}</span>}<span>{merchant || "Partner store"}</span></span>;
}



// An image that fails to load shows the error icon (Pietro's order 2026-12-27).
const IMG_ERROR = "https://static.palv.org/shop/image-error.webp";
function onImgError(e: any) { const t = e.currentTarget; if (t.dataset.imgErr) return; t.dataset.imgErr = "1"; t.removeAttribute("srcset"); t.src = IMG_ERROR; t.classList.add("img-error-fallback"); }

function OfferImg({ src, eager, low, primary = true }: { src: string; eager?: boolean; low?: boolean; primary?: boolean }) {
  const [stage, setStage] = useState(0);
  // Only a broken PRIMARY photo may hide the card (.offer-card:has(
  // .offer-noimg)). A broken gallery slide used to render the same
  // marker, so one failed lazy slide made the whole card vanish
  // while scrolling (Recommended, 2026-12-22). Secondary failures
  // now drop just that slide. Fly 503/timeout is often transient
  // (cold generation), so stage 2 retries the fly URL once.
  const failed = <img className="img-error-fallback" src={IMG_ERROR} alt="" width="360" height="360" loading="lazy" decoding="async" onError={onImgError} />;
  const safeSrc = safeImageUrl(src);
  if (!safeSrc || stage > 2) return failed;
  let url = safeSrc;
  if (stage === 1) {
    // ?url= fallback only unwraps our own palv.org image proxy, and
    // only to a public https URL (see unwrapProxyImageUrl).
    url = unwrapProxyImageUrl(safeSrc);
    if (!url || url === safeSrc) return failed;
  } else if (stage === 2) {
    url = safeSrc + (safeSrc.includes("?") ? "&retry=1" : "?retry=1");
  }
  return <img src={webpImageUrl(url, 360, 360)} srcSet={webpSrcSet(url, [180, 240, 360, 480])} sizes="(max-width: 640px) 45vw, 270px" alt="" referrerPolicy="no-referrer" loading={eager ? "eager" : "lazy"} fetchPriority={eager ? "high" : low ? "low" : "auto"} decoding="async" width="360" height="360" onError={() => setStage((s) => s + 1)} />;
}

function rememberInterest(o: Offer) {
  const words = (o.title + " " + o.category).toLowerCase().match(/earbuds|headphones|smartwatch|watch|laptop|smartphone|tablet|camera|drone|vacuum|perfume|sneakers|controller|speaker|keyboard|monitor|bicycle|guitar/g) || [];
  rememberInterestWords(words);
}


// Same photo, different URL (CDN size suffix, query, fragment page URL)
// must not repeat in card/gallery. Detail sequence suffixes (_1, _2)
// are different photos and stay.
function imageKey(u: string): string {
  try {
    const url = new URL(u);
    // p.palv.org converter: the real photo goes in ?url=; keying by the
    // "/" path collapsed the whole gallery into a single photo (1/1).
    if (url.hostname === "p.palv.org" || url.hostname === "fly.palv.org") {
      const inner = url.searchParams.get("url");
      if (inner) return imageKey(inner);
    }
    let path = decodeURIComponent(url.pathname).toLowerCase();
    path = path.replace(/(\.(?:jpe?g|png|webp))_\d+x\d+(\.(?:jpe?g|png|webp))$/, "$1");
    path = path.replace(/[_-]\d{2,4}x\d{2,4}(?=\.(?:jpe?g|png|webp)$)/, "");
    path = path.replace(/\/(?:resize|thumb|thumbnail)\/\d+x\d+\//, "/");
    // fly proxy URLs carry the source in the path; key on the tail file.
    const tail = path.split("/").filter(Boolean).pop() || path;
    return (url.hostname.includes("fly.palv.org") ? tail : url.hostname.replace(/^www\./, "") + path);
  } catch { return u.toLowerCase(); }
}
function dedupeImages(list: (string | null | undefined)[]): string[] {
  const seen = new Set<string>(); const out: string[] = [];
  for (const raw of list) {
    const u = safeImageUrl(raw || "");
    if (!u) continue;
    try { if (new URL(u).hash) continue; } catch { continue; }
    const k = imageKey(u);
    if (seen.has(k)) continue;
    seen.add(k); out.push(u);
  }
  return out;
}

function CardMedia({ o, eager = false }: { o: Offer; eager?: boolean }) {
  const allImgs = dedupeImages([o.image, ...(o.images || [])]);
  // Video slide already shows the first photo as its poster; starting
  // the photo slides at the second image avoids the same photo twice.
  const imgs = (o.video ? allImgs.slice(1) : allImgs).slice(0, 5);
  const slides = (o.video ? 1 : 0) + imgs.length;
  // No card autoplay: video bytes only flow after play on the offer page.
  if (slides <= 1 && !o.video) {
    return <Link className="offer-media" href={offerPath(o)} aria-label={o.title} onPress={() => rememberInterest(o)}><OfferImg src={o.image} eager={eager} /></Link>;
  }
  return (
    <div className="offer-media swipe">
      {o.video && (
        <Link className="swipe-slide" href={offerPath(o)} aria-label={`${o.title} — product video`} onPress={() => rememberInterest(o)}>
          <OfferImg src={o.image} eager={eager} primary />
        </Link>
      )}
      {imgs.map((src, i) => (
        <Link key={i} className="swipe-slide" href={offerPath(o)} aria-label={o.title} onPress={() => rememberInterest(o)}>
          <OfferImg src={src} eager={eager && i === 0} low={i > 0} primary={i === 0 && !o.video} />
        </Link>
      ))}
    </div>
  );
}


function FavButton({ o }: { o: Offer }) {
  const [on, setOn] = useState(() => cachedFavs().has(o.id));
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    const h = (e: Event) => setOn(new Set((e as CustomEvent).detail as number[]).has(o.id));
    window.addEventListener("palv-favs", h);
    return () => window.removeEventListener("palv-favs", h);
  }, [o.id]);
  const toggle = async (e: React.MouseEvent) => {
    e.preventDefault(); e.stopPropagation();
    if (busy) return; setBusy(true);
    try {
      const clerk = await loadClerk();
      if (!clerk.user) { await capHeaders("signin"); clerk.openSignIn({ fallbackRedirectUrl: location.href }); return; }
      const r = await accountFetch("/api/account/favorite", { method: "POST", headers: await capHeaders("favorite"), body: JSON.stringify({ offer_id: o.id }) });
      const ids = cachedFavs();
      if (r.favorite) { ids.add(o.id); rememberInterest(o); trackEvent("favorite", { offer_id: o.id }); matomoEvent("Offer", "favorite_add", String(o.id), o.price ?? undefined, { category: o.category, brand: o.brand, store: o.merchant, country: o.country, price: o.price }); whopTrack("lead", { value: o.price ?? undefined, currency: o.currency, event_id: "favorite-" + o.id + "-" + Date.now() }); whopTrack("favorite_add", { offer_id: o.id, merchant: o.merchant }); } else { ids.delete(o.id); matomoEvent("Offer", "favorite_remove", String(o.id)); }
      cacheFavs([...ids]); setOn(!!r.favorite); notify(r.favorite ? "Saved to favorites" : "Removed from favorites");
    } catch {} finally { setBusy(false); }
  };
  return (
    <ToggleButton isSelected={on} className={`fav-btn${on ? " on" : ""}`} onPress={() => toggle({ preventDefault() {}, stopPropagation() {} } as any)} isDisabled={busy}
      aria-label={on ? "Remove from favorites" : "Save to favorites"}>
      <svg viewBox="0 0 24 24" fill={on ? "currentColor" : "none"} stroke="currentColor" strokeWidth="2" strokeLinejoin="round" aria-hidden="true"><path d="M12 20.5C7 16.5 3.5 13.2 3.5 9.3 3.5 6.4 5.7 4.5 8.2 4.5c1.5 0 3 .8 3.8 2 .8-1.2 2.3-2 3.8-2 2.5 0 4.7 1.9 4.7 4.8 0 3.9-3.5 7.2-8.5 11.2z"/></svg>
    </ToggleButton>
  );
}

function OfferCard({ o: orig, topDiscount = false, eager = false }: { o: Offer; topDiscount?: boolean; eager?: boolean }) {
  const [, setLiveTick] = useState(0);
  useEffect(() => onLive(() => setLiveTick((n) => n + 1)), []);
  const lpv = livePrice(orig.id);
  const o: Offer = lpv && lpv.currency === orig.currency ? { ...orig, price: lpv.price, old_price: lpv.old_price, discount_percent: lpv.discount_percent } : orig;
  const [badgeOpen, setBadgeOpen] = useState<string | null>(null);
  const reduce = useReducedMotion();
  const { money, oldMoney, original } = useMoney();
  // Card price stays one compact line: no trailing .00.
  const cardPrice = money(o).replace(/\.00$/, "");
  const cardOld = oldMoney(o).replace(/\.00$/, "");
  // Meta fallback never repeats what the card already shows: the discount
  // badge on the photo, the store logo/name, or the category next to it.
  const norm = (v?: string | null) => (v || "").toLowerCase().replace(/[^a-z0-9]/g, "");
  const brand = o.brand && norm(o.brand) !== norm(o.merchant) && norm(o.brand) !== norm(shortCat(o.category, o.title)) ? o.brand : null;
  const metaFallback = brand || null;
  const showMeta = o.orders != null || offerRating(o) != null || (o.hotel_stars != null && o.hotel_stars >= 1 && o.hotel_stars <= 5) || !!metaFallback;
  const card = (
    <Card variant="secondary" className={`${reduce ? "offer-card" : "offer-card card-in"}${isSrcStore(o) ? " src-store-card" : ""}`}>
      {isSrcStore(o) && <BorderBeam size={90} duration={9} colorFrom="#d4af37" colorTo="#1677ff" />}
      <div className={`offer-media-wrap${o.trending_orders ? " has-trending" : ""}`}>
        <CardMedia o={o} eager={eager} />
        <span className="badge-row">
          {isSrcStore(o) && <SrcTip label={selectedLabel()}><img className="verified-gold-img" src="https://static.palv.org/shop/verified.svg?v=3" alt={selectedLabel()} title={selectedLabel()} width="34" height="34" loading="lazy" decoding="async" /></SrcTip>}
          {o.trending_orders && <ToggleButton isSelected={badgeOpen === "trending"} className={`icon-badge trending-badge${badgeOpen === "trending" ? " open" : ""}`} aria-label={tr("trending")} onPress={() => setBadgeOpen(badgeOpen === "trending" ? null : "trending")}><IconFlame size={13} /><span className="icon-badge-label">{tr("trending")}</span></ToggleButton>}
          {o.price_signal?.label ? <ToggleButton isSelected={badgeOpen === "lowest"} className={`icon-badge lowest-badge${topDiscount ? " top-discount" : ""}${badgeOpen === "lowest" ? " open" : ""}`} aria-label={o.price_signal.kind === "lowest" ? "Lowest seen" : `Price drop ${o.price_signal.drop_percent}%`} onPress={() => setBadgeOpen(badgeOpen === "lowest" ? null : "lowest")}><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M3 7l6 6 4-4 8 8"/><path d="M21 11v6h-6"/></svg><span className="icon-badge-label">{o.price_signal.kind === "lowest" ? "Lowest seen" : `-${o.price_signal.drop_percent}%`}</span></ToggleButton>
            : o.discount_percent > 0 && <Badge color="success" variant="soft" className={`disc-badge${topDiscount ? " top-discount" : ""}`}>-{o.discount_percent}%</Badge>}
        </span>
        <FavButton o={o} />{(() => { const cc = o.country && o.country.length === 2 && o.country !== "global" ? o.country.toLowerCase() : (/aliexpress/i.test(o.merchant || "") ? "cn" : null); return cc ? <img className="ship-flag-img" src={`https://static.palv.org/flags/4x3/${cc}.svg`} alt="" title={`Ships from ${cc.toUpperCase()}`} width="26" height="20" loading="lazy" decoding="async" /> : null; })()}
        {o.video && <span className="video-dot" title="Has product video" role="img" aria-label="Has product video"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg></span>}
      </div>
      <div className="offer-body">
        <div className="offer-title"><Link href={offerPath(o)}>{o.title}</Link></div>
        <div className="offer-sub card-store-stack"><div className="card-logo-row"><Link className="offer-store-link" href={lp(`/stores/${storeSlug(o.merchant)}`)} aria-label={`${o.merchant} deals on src.promo`}><StoreLogo merchant={o.merchant} full /></Link></div>{o.category ? <Link className="offer-cat offer-cat-link card-cat-under" href={lp(`/deals/${storeSlug(shortCat(o.category, o.title))}`)}>{shortCat(o.category, o.title)}</Link> : null}</div>
        <div className="offer-meta-line" aria-hidden={!showMeta || undefined}>{o.orders == null && offerRating(o) == null && !(o.hotel_stars != null && o.hotel_stars >= 1 && o.hotel_stars <= 5) && metaFallback && <span>{metaFallback}</span>}{o.hotel_stars != null && o.hotel_stars >= 1 && o.hotel_stars <= 5 && <span className="hotel-stars" title="Star class from the partner feed" aria-label={`${o.hotel_stars}-star hotel, star class from the partner feed`}>{"★".repeat(o.hotel_stars)}</span>}{o.orders != null && <span>{fmtOrders(o.orders)} {tr("orders")}</span>}{offerRating(o) != null && <span className="rating-pill" title="Guest rating from the partner feed" aria-label={`Rated ${offerRating(o)} out of 5 in the partner feed`}><svg className="star-ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.5l2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.4l-5.9 3.1 1.2-6.5L2.5 9.4l6.6-.9z"/></svg> {offerRating(o)?.toFixed(1)}</span>}</div>
        <div className="offer-foot">
          <span className={`price${isSrcStore(o) ? " selected-big-price" : ""}`} title={original(o) ? `Store price ${original(o)} — converted estimate, final price at the store` : undefined}>{cardPrice}</span>
          {o.old_price != null && o.discount_percent > 0 && <span className="old-price" title="Store list price from the feed">{cardOld}</span>}
        </div>
        {isSrcStore(o) && <div className="selected-under"><span className="selected-badge-wrap"><img className="selected-badge-img" src="https://static.palv.org/shop/selected.svg?v=2" alt={selectedLabel()} width="127" height="30" loading="lazy" decoding="async" /></span></div>}
      </div>
    </Card>
  );
  return isSrcStore(o)
    ? <MagicCard className="offer-card-magic" gradientColor="rgba(212,175,55,.14)" gradientFrom="#d4af37" gradientTo="#1677ff">{card}</MagicCard>
    : card;
}


// Short seasonal keywords for the marquee (not a product name).
function seasonalKeywords(): string[] {
  const m = new Date().getMonth() + 1;
  if (m === 12) return ["christmas gift", "gift ideas", "secret santa", "stocking stuffer", "christmas decor", "gift for him", "gift for her", "gift for kids", "holiday deals", "new year party"];
  if (m === 11) return ["black friday", "gift ideas", "christmas gift", "cyber monday", "holiday deals", "gift for him", "gift for her", "winter essentials"];
  if (m === 10) return ["halloween costume", "halloween decor", "party supplies", "gift ideas", "fall fashion", "pumpkin decor"];
  if (m === 2) return ["valentine gift", "gift for her", "gift for him", "date night", "flowers", "chocolate gift"];
  if (m === 5) return ["mother's day gift", "gift for mom", "flowers", "self care", "spring fashion", "gift ideas"];
  if (m === 6) return ["father's day gift", "gift for dad", "summer essentials", "beach gear", "bbq tools", "gift ideas"];
  if (m === 8 || m === 9) return ["back to school", "school supplies", "laptop deals", "backpack", "desk setup", "study essentials"];
  if (m >= 6 && m <= 8) return ["summer deals", "beach gear", "travel essentials", "sunglasses", "pool floats", "camping gear"];
  return ["gift ideas", "hot deals", "new arrivals", "best sellers", "under $25", "trending now"];
}
function Carousel({ title, sub, href, offers, error, auto = false, freshIds }: { title: string; sub?: string; href: string; offers: Offer[] | null; error: boolean; auto?: boolean; freshIds?: Set<number> }) {
  const ref = useRef<HTMLDivElement>(null);
  const paused = useRef(false);
  const reduce = useReducedMotion();
  useEffect(() => {
    if (!auto || reduce || !offers || offers.length < 3) return;
    const t = setInterval(() => {
      const el = ref.current; if (!el || paused.current || document.hidden) return;
      const item = el.querySelector<HTMLElement>(".car-item");
      const step = item ? item.offsetWidth + 12 : el.clientWidth * 0.8;
      if (el.scrollLeft + el.clientWidth >= el.scrollWidth - 8) el.scrollTo({ left: 0, behavior: "smooth" });
      else el.scrollBy({ left: step, behavior: "smooth" });
    }, 3500);
    return () => clearInterval(t);
  }, [auto, reduce, offers]);
  const scroll = (dir: number) => ref.current?.scrollBy({ left: dir * (ref.current.clientWidth * 0.8), behavior: "smooth" });
  return (
    <section>
      <BlurFade offset={8} duration={0.45}>
      <div className="sec-head">
        <TextAnimate as="h2">{title}</TextAnimate>
        <div className="sec-actions">
          <Button isIconOnly variant="ghost" className="arrow-btn" aria-label="Scroll back" onPress={() => scroll(-1)}><IconChevronLeft size={18} /></Button>
          <Button isIconOnly variant="ghost" className="arrow-btn" aria-label="Scroll forward" onPress={() => scroll(1)}><IconChevronRight size={18} /></Button>
          <Link href={lp(href)} aria-label={`Show all ${title}`}><AnimatedGradientText>Show all</AnimatedGradientText></Link>
        </div>
      </div>
      </BlurFade>
      {sub && <p className="sec-sub">{sub}</p>}
      {error && <p className="empty">Could not load offers right now. Try again in a minute.</p>}
      {!offers && !error && <div className="carousel" aria-busy="true">{Array.from({ length: 4 }).map((_, i) => <div key={i} className="skel car-skel"><Skeleton className="skel-img" /><Skeleton className="skel-line" /><Skeleton className="skel-line short" /><Skeleton className="skel-line price-line" /></div>)}</div>}
      {offers && !offers.length && <p className="empty">No real offers here yet. Nothing invented — check back as partner feeds refresh.</p>}
      {offers && offers.length > 0 && (
        <ScrollShadow orientation="horizontal" className="carousel" ref={ref} onPointerDown={() => { paused.current = true; }} onPointerUp={() => { paused.current = false; }} onPointerLeave={() => { paused.current = false; }} onMouseEnter={() => { paused.current = true; }} onMouseLeave={() => { paused.current = false; }} onFocus={() => { paused.current = true; }} onBlur={() => { paused.current = false; }}>{offers.map((o, i) => <div className={freshIds?.has(o.id) ? "car-item live-fresh" : "car-item"} key={o.id}><OfferCard o={o} eager={i < 4} topDiscount={o.discount_percent > 0 && o.discount_percent === Math.max(...offers.map((x) => x.discount_percent || 0))} /></div>)}{Array.from({ length: Math.max(0, 4 - offers.length) }).map((_, i) => <div className="car-item" key={"ph" + i} aria-hidden="true"><Card variant="secondary" className="offer-card placeholder-card"><div className="placeholder-media"><img src="https://static.palv.org/shop/src-logo.svg?v=2" alt="" width="86" height="20" loading="lazy" /></div><div className="offer-body placeholder-body"><Skeleton className="skel-line" /><Skeleton className="skel-line short" /><p>{LANG === "pt" ? "Novos selecionados em breve" : "New Selected drops soon"}</p></div></Card></div>)}</ScrollShadow>
      )}
    </section>
  );
}

// 300x250 display ad (placement palv_org). The partner script loads ONLY
// with targeted-advertising consent (FastCMP TCF advertisement purposes), never on opt-out/GPC;
// without consent this stays a labeled placeholder and no request is made.
// ExoClick/magsrv tag supplied by Pietro (2026-12-20), loaded per slot only
// after advertisement consent. data-keywords/data-sub are filled automatically
// from the page (path, search query, category/merchant of the house offer).
const ADS_PAUSED = true; // Exo/VAST paused for AdSense review (2026-12-20)
const EXO_SRC = "https://a.magsrv.com/ad-provider.js";
const EXO_ZONE = "6143540";
function adContext(offer?: Offer) {
  const slug = (s: string) => s.toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 48);
  const path = location.pathname.replace(/^\/+|\/+$/g, "");
  const q = new URLSearchParams(location.search).get("q") || "";
  const seg = path.split("/").filter(Boolean);
  const page = !seg.length ? "home" : seg[0] === "offer" ? "offer" : seg[0] === "search" ? "search" : seg[0] === "deals" ? `deals-${slug(seg[1] || "all")}` : slug(seg.join("-")) || "home";
  const words = new Set<string>();
  const add = (s?: string) => (s || "").toLowerCase().split(/[^a-z0-9]+/).forEach((w) => { if (w.length > 2 && words.size < 8) words.add(w); });
  add(q); add(offer?.category); add(offer?.merchant); add(seg.slice(1).join(" ")); add(offer?.title);
  if (!words.size) add("deals shopping offers");
  const sub = slug([page, offer?.category ? slug(offer.category) : q ? slug(q) : ""].filter(Boolean).join("-")) || page;
  return { keywords: [...words].join(","), sub };
}
function useAdsConsent() {
  const ok = (c: Consent | null) => !!c && c.ads && !c.optout && !gpc();
  const [on, setOn] = useState(() => ok(readConsent()));
  useEffect(() => {
    const h = (e: Event) => setOn(ok((e as CustomEvent<Consent>).detail));
    window.addEventListener("palv-consent", h);
    return () => window.removeEventListener("palv-consent", h);
  }, []);
  return on;
}
// House ads fill the slot without consent: a real catalog offer, first-party
// creative, no third-party script/cookie/request before the user's own click.
// The click goes through palv's internal /go/{id} affiliate redirect with
// rel="sponsored". Partner creative replaces it only after consent, loads
// lazily near the viewport (viewability), and refreshes only while consented,
// visible on screen and the tab is in the foreground.
const HOUSE_ADS = [
  { href: "/deals/tech", title: "Hot deals, ranked by real price drops", text: "Phones, audio, gaming and more — checked against price history, not fake discounts.", cta: "See hot deals" },
  { href: "/travel", title: "Travel deals in one place", text: "Hotels, cars and tours from partner stores, priced for your country and currency.", cta: "Explore travel" },
  { href: "/coupons", title: "Coupons & partner promos", text: "Real promo codes and store offers, refreshed from partner feeds.", cta: "Browse coupons" },
];
function AdBlock({ offer }: { offer?: Offer }) {
  const consented = useAdsConsent() && !ADS_PAUSED;
  const { money, oldMoney } = useMoney();
  const slotRef = useRef<HTMLElement>(null);
  const ref = useRef<HTMLDivElement>(null);
  const [near, setNear] = useState(false);
  const [visible, setVisible] = useState(false);
  const [cycle, setCycle] = useState(0);
  // Lazy/viewable: partner script only when the slot approaches the viewport.
  useEffect(() => {
    const el = slotRef.current; if (!el) return;
    const io = new IntersectionObserver((es) => {
      for (const e of es) {
        if (e.isIntersecting) setNear(true);
        setVisible(e.intersectionRatio >= 0.5);
      }
    }, { rootMargin: "400px 0px", threshold: [0, 0.5] });
    io.observe(el); return () => io.disconnect();
  }, []);
  // Refresh only with consent, slot >=50% visible, tab foregrounded, 45s cycle.
  useEffect(() => {
    if (!consented || !visible) return;
    const t = setInterval(() => { if (!document.hidden) setCycle((c) => c + 1); }, 45000);
    return () => clearInterval(t);
  }, [consented, visible]);
  useEffect(() => {
    if (!consented || !near || !ref.current) return;
    const host = ref.current;
    host.replaceChildren();
    const { keywords, sub } = adContext(offer);
    const ins = document.createElement("ins");
    ins.className = "eas6a97888e2";
    ins.dataset.zoneid = EXO_ZONE;
    ins.dataset.keywords = keywords;
    ins.dataset.sub = sub;
    host.appendChild(ins);
    const w = window as unknown as { AdProvider?: unknown[] };
    (w.AdProvider = w.AdProvider || []).push({ serve: {} });
    if (isAllowedScriptUrl(EXO_SRC) && !document.querySelector(`script[src="${EXO_SRC}"]`)) {
      const sc = document.createElement("script");
      sc.async = true;
      sc.type = "application/javascript";
      sc.src = EXO_SRC;
      sc.referrerPolicy = "strict-origin-when-cross-origin";
      host.appendChild(sc);
    }
  }, [consented, near, cycle, offer]);
  const [house] = useState(() => HOUSE_ADS[Math.floor(Math.random() * HOUSE_ADS.length)]);
  return (
    <Card variant="secondary" className="ad-block" aria-label="Advertisement" ref={slotRef as any}>
      <Badge variant="soft" className="ad-corner-label">AD</Badge>
      {consented ? <div ref={ref} className="ad-slot-host" /> : offer ? (
        <Link className="house-ad house-offer" href={safeLinkUrl(offer.go_url)} rel="sponsored nofollow noopener" aria-label={`${offer.title} at ${offer.merchant}`}>
          <span className="house-offer-media"><OfferImg src={offer.image} />{offer.discount_percent > 0 && <b>-{offer.discount_percent}%</b>}</span>
          <span className="house-offer-body">
            <strong>{offer.title}</strong>
            <span className="house-offer-store"><StoreLogo merchant={offer.merchant} /></span>
            <span className="house-offer-price"><b>{money(offer)}</b>{offer.old_price != null && offer.discount_percent > 0 && <s>{oldMoney(offer)}</s>}</span>
            <em>View deal at {offer.merchant} →</em>
          </span>
        </Link>
      ) : (
        <Link className="house-ad" href={house.href}>
          <IconSpeakerphone size={30} aria-hidden="true" />
          <strong>{house.title}</strong>
          <p>{house.text}</p>
          <em>{house.cta} →</em>
        </Link>
      )}
    </Card>
  );
}

// Sponsored content lives in the footer. In a product grid an ad block
// only appears once the list is exhausted (no more products to show),
// never between batches while more offers can still load.
function Grid({ offers, error, exhausted = false }: { offers: Offer[] | null; error: boolean; exhausted?: boolean }) {
  if (error) return <p className="empty">Could not load offers right now. Try again in a minute.</p>;
  if (!offers) return (
    <div className="grid" aria-busy="true">
      {Array.from({ length: 8 }).map((_, i) => (
        <div key={i} className="skel"><Skeleton className="skel-img" /><Skeleton className="skel-line" /><Skeleton className="skel-line short" /></div>
      ))}
    </div>
  );
  if (!offers.length) return <p className="empty">No real offers here yet. Nothing invented — check back as partner feeds refresh.</p>;
  const cells: React.ReactNode[] = offers.map((o, i) => (
    <OfferCard key={o.id} o={o} eager={i < 4} topDiscount={o.discount_percent > 0 && o.discount_percent === Math.max(...offers.map((x) => x.discount_percent || 0))} />
  ));
  if (exhausted) {
    const pool = offers.filter((x) => x.price != null && x.go_url);
    const best = [...pool].sort((a, b) => (b.discount_percent || 0) - (a.discount_percent || 0))[0];
    cells.push(<AdBlock key="ad-end" offer={best} />);
  }
  return <div className="grid">{cells}</div>;
}

const AUTO_LOAD_BLOCK_LIMIT = 20;
function usePagedOffers(baseUrl: string, opts?: { pageSize?: number; initialOffset?: number; excludeIds?: Set<number>; headers?: Record<string, string> }) {
  const [offers, setOffers] = useState<Offer[] | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [loadedBlocks, setLoadedBlocks] = useState(0);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState(false);
  const [suggestions, setSuggestions] = useState<string[]>([]);
  const [note, setNote] = useState("");
  const [extra, setExtra] = useState<Record<string, unknown> | null>(null);
  const offsetRef = useRef(opts?.initialOffset ?? 0);
  const loadedBlocksRef = useRef(0);
  const busyRef = useRef(false);
  const PAGE = opts?.pageSize ?? 24;
  const load = async (reset: boolean) => {
    if (busyRef.current) return;
    busyRef.current = true;
    if (reset) { offsetRef.current = opts?.initialOffset ?? 0; loadedBlocksRef.current = 0; setLoadedBlocks(0); setOffers(null); }
    else setLoadingMore(true);
    setError(false);
    try {
      const sep = baseUrl.includes("?") ? "&" : "?";
      const d = await getJSON<{ offers: Offer[]; has_more?: boolean; total?: number; suggestions?: string[]; note?: string } & Record<string, unknown>>(
        `${baseUrl}${sep}limit=${PAGE}&offset=${offsetRef.current}`, opts?.headers);
      if (reset) setExtra(d);
      const page = d.offers || [];
      offsetRef.current += page.length;
      loadedBlocksRef.current = reset ? 1 : loadedBlocksRef.current + 1;
      setLoadedBlocks(loadedBlocksRef.current);
      setOffers((prev) => {
        const base = reset || !prev ? [] : prev;
        const seen = new Set(base.map((o) => o.id));
        return [...base, ...page.filter((o) => !seen.has(o.id) && !(opts?.excludeIds?.has(o.id)))];
      });
      setHasMore(!!d.has_more && page.length > 0);
      setSuggestions(d.suggestions || []);
      setNote(d.note || "");
    } catch { setError(true); }
    busyRef.current = false;
    setLoadingMore(false);
  };
  useEffect(() => { load(true); }, [baseUrl]);
  const sentinelRef = useRef<HTMLDivElement | null>(null);
  // No infinite scroll (Pietro 2026-12-28): only clicking Load more.
  return { offers, error, hasMore, loadingMore, loadedBlocks, autoLoadEnabled: loadedBlocks < AUTO_LOAD_BLOCK_LIMIT, suggestions, note, extra, loadMore: () => load(false), sentinelRef };
}

function LoadMore({ hasMore, loading, onClick, sentinelRef, label }: { hasMore: boolean; loading: boolean; onClick: () => void; sentinelRef: React.RefObject<HTMLDivElement | null>; label?: string }) {
  if (!hasMore && !loading) return null;
  return (
    <div className="load-more">
      <div ref={sentinelRef} aria-hidden="true" />
      {loading
        ? <span className="load-more-loading" role="status"><Spinner size="sm" aria-hidden="true" />{tr("loading")}</span>
        : <RippleButton className="load-more-btn" onClick={onClick}>{label || tr("loadMore")}</RippleButton>}
    </div>
  );
}

const TRY_CATS = ["iPhone", "Tablet", "Smartwatch", "Laptops", "Headphones", "Sneakers", "Drones", "Cameras", "Robot vacuums", "E-bikes", "Gaming chairs", "Air fryers", "Espresso machines", "Perfumes", "Skincare", "TVs", "Monitors", "Keyboards", "Consoles", "Smartphones", "Wireless earbuds", "Bluetooth speakers", "Mechanical keyboards", "Gaming laptops", "Electric scooters", "Air conditioners", "Washing machines", "Refrigerators", "Microwaves", "Coffee makers", "Blenders", "Hair dryers", "Electric toothbrushes", "Fitness trackers", "Smart rings", "VR headsets", "Projectors", "Soundbars", "Graphics cards", "PC cases", "SSDs", "Chargers", "Power banks", "Smart lights", "Security cameras", "Door locks", "Thermostats", "Air purifiers", "Humidifiers", "Massage guns", "Yoga mats", "Dumbbells", "Treadmills", "Bicycles", "Sunglasses", "Watches", "Handbags", "Backpacks", "Jackets", "Running shoes", "Dresses", "Makeup", "Serums", "Sunscreen", "Shampoo", "Baby strollers", "Pet feeders", "Aquariums", "Board games", "LEGO sets", "Guitars", "Pianos", "Microphones", "Webcams", "Printers", "Routers", "Hard drives", "USB drives", "Office chairs", "Standing desks", "Sofas", "Mattresses", "Lamps", "Cookware", "Knife sets", "Wine glasses", "Tents", "Backpacking gear", "Fishing rods", "Golf clubs", "Tennis rackets", "Skateboards", "Hoverboards", "Screen protectors", "Styluses", "Drawing tablets", "3D printers", "Laser engravers", "Mini PCs", "Smart glasses"];
function useTypingPlaceholder(active: boolean) {
  const reduce = useReducedMotion();
  const [text, setText] = useState("");
  useEffect(() => {
    if (!active) return;
    if (reduce) { setText("iPhone"); return; }
    let word = TRY_CATS[Math.floor(Math.random() * TRY_CATS.length)];
    let i = 0, deleting = false, timer: ReturnType<typeof setTimeout>;
    const tick = () => {
      if (!deleting) {
        i++;
        setText(word.slice(0, i));
        if (i === word.length) { deleting = true; timer = setTimeout(tick, 1400); return; }
        timer = setTimeout(tick, 55 + Math.random() * 45);
      } else {
        i--;
        setText(word.slice(0, Math.max(i, 0)));
        if (i <= 0) {
          deleting = false;
          let next = word;
          while (next === word) next = TRY_CATS[Math.floor(Math.random() * TRY_CATS.length)];
          word = next;
          timer = setTimeout(tick, 350); return;
        }
        timer = setTimeout(tick, 28);
      }
    };
    timer = setTimeout(tick, 400);
    return () => clearTimeout(timer);
  }, [active, reduce]);
  return text;
}

type Suggestion = { id: number; title: string; image: string; price: number | null; currency: string; merchant: string; category: string; url: string };
function SearchBar({ initial = "", big = false, keywords }: { initial?: string; big?: boolean; keywords?: string[] }) {
  const { money } = useMoney();
  const [q, setQ] = useState(initial);
  const [focused, setFocused] = useState(false);
  const [sugs, setSugs] = useState<Suggestion[]>([]);
  const [active, setActive] = useState(-1);
  const [open, setOpen] = useState(false);
  const [touched, setTouched] = useState(false);
  const placeholder = useTypingPlaceholder(!q && !focused);
  useEffect(() => {
    const v = q.trim();
    if (!touched || v.length < 2 || /^https?:\/\//i.test(v)) { setSugs([]); setOpen(false); return; }
    const ctl = new AbortController();
    const t = setTimeout(() => {
      fetch(apiLang(`/api/suggest?q=${encodeURIComponent(v)}`), { signal: ctl.signal, headers: { Accept: "application/json" } })
        .then((r) => r.json()).then((d) => { setSugs(d.suggestions || []); setOpen(true); setActive(-1); })
        .catch(() => {});
    }, 180);
    return () => { clearTimeout(t); ctl.abort(); };
  }, [q, touched]);
  const go = (s: Suggestion) => { location.href = new URL(s.url).pathname; };
  const inner = (<>
    <form className={big ? "searchbar big" : "searchbar"} action={lp("/search")} method="get" role="search" acceptCharset="UTF-8"
      onSubmit={(e) => { if (open && active >= 0 && sugs[active]) { e.preventDefault(); go(sugs[active]); return; }
        const v = q.trim(); const w = v.toLowerCase().match(/earbuds|headphones|smartwatch|watch|laptop|smartphone|tablet|camera|drone|vacuum|perfume|sneakers|controller|speaker|keyboard|monitor|bicycle|guitar/g) || []; rememberInterestWords(w); if (v && !/^https?:\/\//i.test(v)) { trackEvent("search", { query: v }); whopTrack("search", { query: v.slice(0, 80) }); dataLayerEvent("search", { search_term: v.slice(0, 80) }); matomoSearch(v); } if (/^https?:\/\//i.test(v)) { e.preventDefault(); location.href = lp("/visual-search") + "?url=" + encodeURIComponent(v); } }}>
      <input type="hidden" name={`__mk_${LANG}`} value={CHARSET_MARKERS[LANG]} />
      <Input name="q" value={q} autoComplete="off" role="combobox" aria-expanded={open && sugs.length > 0} aria-label="Search deals"
        placeholder={q ? "Search deals or paste a link" : placeholder}
        onChange={(e) => { setTouched(true); setQ(e.target.value); }}
        onFocus={() => { setFocused(true); if (sugs.length) setOpen(true); }}
        onBlur={() => { setFocused(false); setTimeout(() => setOpen(false), 160); }}
        onKeyDown={(e) => {
          if (e.key === "ArrowDown") { e.preventDefault(); setOpen(true); setActive((a) => Math.min(a + 1, sugs.length - 1)); }
          else if (e.key === "ArrowUp") { e.preventDefault(); setActive((a) => Math.max(a - 1, -1)); }
          else if (e.key === "Escape") { setOpen(false); setActive(-1); }
        }} />
      {q && <Button isIconOnly variant="ghost" size="sm" className="search-clear" aria-label="Clear search" onPress={() => { setQ(""); setSugs([]); }}>×</Button>}
      <Button type="submit" isIconOnly variant="primary" className="search-btn" aria-label="Search"><IconSearch size={18} /></Button>
    </form>
    <div className="search-under">
      <ShimmerButton className="search-photo-under" href={lp("/visual-search")}><IconCamera size={15} /> {tr("photo")}</ShimmerButton>
      <div className="cat-marquee" {...marqueeDragProps(1)} aria-label={keywords?.length ? "Trending searches" : "Categories"}>
        <Marquee repeat={3} duration={72} pauseOnHover>
          {keywords?.length
            ? keywords.map((kw) => <Link key={kw} href={lp(`/search?q=${encodeURIComponent(kw)}`)}>{kw}</Link>)
            : CATS.map((c) => <Link key={c} href={lp(`/deals/${c}`)}>{c}</Link>)}
        </Marquee>
      </div>
    </div>
    {open && sugs.length > 0 && (
      <Command shouldFilter={false} label="Product suggestions" className="suggest-cmdk"><Command.List className="suggest suggest-in" aria-label="Product suggestions">
        {sugs.map((s, i) => (
          <AnimatedListItem key={s.id} index={i} className="suggest-anim-item">
          <Command.Item value={s.title} className={`suggest-item${i === active ? " on" : ""}`}
            onMouseEnter={() => setActive(i)} onSelect={() => go(s)}>
            <img src={webpImageUrl(s.image, 96, 96)} alt="" width="44" height="44" loading="lazy" referrerPolicy="no-referrer" onError={onImgError} />
            <span className="suggest-main"><span className="suggest-title">{s.title}</span>
            <span className="suggest-sub"><StoreLogo merchant={s.merchant} /> {shortCat(s.category, s.title)}</span></span>
            <span className="suggest-price">{s.price != null ? money(s as unknown as Offer) : ""}</span>
          </Command.Item>
          </AnimatedListItem>
        ))}
      </Command.List></Command>
    )}
  </>);
  return (
    <div className={big ? "search-wrap big" : "search-wrap"}>
      {big ? <Backlight glow blur={34}>{inner}</Backlight> : inner}
    </div>
  );
}

const CATS = ["laptops", "phones", "headphones", "watches", "cameras", "gaming", "home", "fitness", "drones", "tvs"];
const PLACES = ["Japan", "China", "Rome", "Paris", "Dubai", "Lisbon", "New York", "London", "Bangkok", "São Paulo"];
const slugify = (v: string) => v.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "");
const CITY_NAMES: Record<string,string> = { "sao-paulo": "São Paulo", "rio-de-janeiro": "Rio de Janeiro", "new-york": "New York" };
const cityName = (slug: string) => lookupOwn(CITY_NAMES, slug) || slug.replace(/-/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());
const flagUrl = (code: string) => /^[a-z]{2}$/.test(code) ? `https://static.palv.org/flags/4x3/${code}.svg` : "";
const PLACE_COUNTRY: Record<string,[string,string]> = {
  japan:["jp","Japan"], tokyo:["jp","Japan"], osaka:["jp","Japan"], kyoto:["jp","Japan"],
  china:["cn","China"], beijing:["cn","China"], shanghai:["cn","China"], shenzhen:["cn","China"], hongkong:["hk","Hong Kong"], "hong-kong":["hk","Hong Kong"], taipei:["tw","Taiwan"], taiwan:["tw","Taiwan"],
  rome:["it","Italy"], milan:["it","Italy"], venice:["it","Italy"], florence:["it","Italy"], naples:["it","Italy"], italy:["it","Italy"],
  paris:["fr","France"], france:["fr","France"], nice:["fr","France"], lyon:["fr","France"],
  dubai:["ae","United Arab Emirates"], "abu-dhabi":["ae","United Arab Emirates"], "united-arab-emirates":["ae","United Arab Emirates"],
  lisbon:["pt","Portugal"], porto:["pt","Portugal"], portugal:["pt","Portugal"],
  "new-york":["us","United States"], "los-angeles":["us","United States"], miami:["us","United States"], "las-vegas":["us","United States"], chicago:["us","United States"], "united-states":["us","United States"], usa:["us","United States"],
  london:["gb","United Kingdom"], "united-kingdom":["gb","United Kingdom"], edinburgh:["gb","United Kingdom"], manchester:["gb","United Kingdom"],
  bangkok:["th","Thailand"], phuket:["th","Thailand"], thailand:["th","Thailand"],
  "sao-paulo":["br","Brazil"], "rio-de-janeiro":["br","Brazil"], brazil:["br","Brazil"], salvador:["br","Brazil"], fortaleza:["br","Brazil"], brasilia:["br","Brazil"],
  barcelona:["es","Spain"], madrid:["es","Spain"], spain:["es","Spain"], seville:["es","Spain"], valencia:["es","Spain"],
  berlin:["de","Germany"], munich:["de","Germany"], germany:["de","Germany"], hamburg:["de","Germany"], frankfurt:["de","Germany"],
  amsterdam:["nl","Netherlands"], netherlands:["nl","Netherlands"], rotterdam:["nl","Netherlands"],
  zurich:["ch","Switzerland"], geneva:["ch","Switzerland"], switzerland:["ch","Switzerland"],
  vienna:["at","Austria"], austria:["at","Austria"], salzburg:["at","Austria"],
  athens:["gr","Greece"], greece:["gr","Greece"], santorini:["gr","Greece"], mykonos:["gr","Greece"],
  istanbul:["tr","Türkiye"], turkey:["tr","Türkiye"], antalya:["tr","Türkiye"],
  cairo:["eg","Egypt"], egypt:["eg","Egypt"], marrakech:["ma","Morocco"], morocco:["ma","Morocco"],
  "cape-town":["za","South Africa"], "south-africa":["za","South Africa"],
  sydney:["au","Australia"], melbourne:["au","Australia"], australia:["au","Australia"],
  auckland:["nz","New Zealand"], "new-zealand":["nz","New Zealand"],
  toronto:["ca","Canada"], vancouver:["ca","Canada"], canada:["ca","Canada"], montreal:["ca","Canada"],
  "mexico-city":["mx","Mexico"], cancun:["mx","Mexico"], mexico:["mx","Mexico"],
  "buenos-aires":["ar","Argentina"], argentina:["ar","Argentina"],
  santiago:["cl","Chile"], chile:["cl","Chile"], lima:["pe","Peru"], peru:["pe","Peru"], bogota:["co","Colombia"], colombia:["co","Colombia"], medellin:["co","Colombia"],
  seoul:["kr","South Korea"], "south-korea":["kr","South Korea"],
  singapore:["sg","Singapore"], "kuala-lumpur":["my","Malaysia"], malaysia:["my","Malaysia"],
  bali:["id","Indonesia"], jakarta:["id","Indonesia"], indonesia:["id","Indonesia"],
  hanoi:["vn","Vietnam"], "ho-chi-minh":["vn","Vietnam"], vietnam:["vn","Vietnam"],
  manila:["ph","Philippines"], philippines:["ph","Philippines"],
  delhi:["in","India"], mumbai:["in","India"], india:["in","India"], goa:["in","India"],
  colombo:["lk","Sri Lanka"], kathmandu:["np","Nepal"], "siem-reap":["kh","Cambodia"], cambodia:["kh","Cambodia"],
  doha:["qa","Qatar"], qatar:["qa","Qatar"], riyadh:["sa","Saudi Arabia"], "saudi-arabia":["sa","Saudi Arabia"],
  "tel-aviv":["il","Israel"], jerusalem:["il","Israel"], israel:["il","Israel"],
  amman:["jo","Jordan"], jordan:["jo","Jordan"], beirut:["lb","Lebanon"], muscat:["om","Oman"], "kuwait-city":["kw","Kuwait"], manama:["bh","Bahrain"],
  nicosia:["cy","Cyprus"], cyprus:["cy","Cyprus"], valletta:["mt","Malta"], malta:["mt","Malta"],
  zagreb:["hr","Croatia"], dubrovnik:["hr","Croatia"], croatia:["hr","Croatia"],
  ljubljana:["si","Slovenia"], bratislava:["sk","Slovakia"], prague:["cz","Czechia"], czechia:["cz","Czechia"],
  warsaw:["pl","Poland"], krakow:["pl","Poland"], poland:["pl","Poland"],
  budapest:["hu","Hungary"], hungary:["hu","Hungary"], bucharest:["ro","Romania"], romania:["ro","Romania"],
  sofia:["bg","Bulgaria"], belgrade:["rs","Serbia"], podgorica:["me","Montenegro"], tirana:["al","Albania"], skopje:["mk","North Macedonia"], sarajevo:["ba","Bosnia and Herzegovina"],
  reykjavik:["is","Iceland"], iceland:["is","Iceland"], dublin:["ie","Ireland"], ireland:["ie","Ireland"],
  copenhagen:["dk","Denmark"], denmark:["dk","Denmark"], stockholm:["se","Sweden"], sweden:["se","Sweden"],
  oslo:["no","Norway"], norway:["no","Norway"], helsinki:["fi","Finland"], finland:["fi","Finland"],
  tallinn:["ee","Estonia"], riga:["lv","Latvia"], vilnius:["lt","Lithuania"], luxembourg:["lu","Luxembourg"], brussels:["be","Belgium"], belgium:["be","Belgium"],
};
function Flag({ place }: { place: string }) {
  const hit = lookupOwn(PLACE_COUNTRY, slugify(place));
  if (!hit) return null;
  const src = flagUrl(hit[0]);
  if (!src) return null;
  return <img className="flag-ico" src={src} alt="" aria-label={`Flag of ${hit[1]}`} title={hit[1]} width="20" height="15" loading="lazy" />;
}
function PlaceChip({ place, href }: { place: string; href: string }) {
  return <Link href={lp(href)}><Chip variant="soft" size="lg"><Chip.Label><span className="place-chip"><Flag place={place} />{place}</span></Chip.Label></Chip></Link>;
}


function LocalePicker() {
  const { country, currency, setCountry, setCurrency } = useLocale();
  const flag = flagUrl(country.toLowerCase());
  return (
    <div className="locale-picker" aria-label="Language, country and currency">
      <SrcSelect label={tr("language")} value={LANG}
        options={LANGS.map(([code, name]) => ({ id: code, text: name }))}
        onChange={(v) => { const next = LANGS.some(([c]) => c === v) ? v as Lang : "en"; try { localStorage.setItem("palv-lang", next); localStorage.setItem("palv-lang-manual", "1"); localStorage.setItem("palv-lang-manual-v2", "1"); } catch {} fetch(`/api/pref?lang=${next}`, { credentials: "same-origin" }).catch(() => {}).finally(() => { location.href = langPath(next, stripLang()) + location.search; }); }} />
      <span className="locale-country">{flag && <img className="flag-ico" src={flag} alt="" width="20" height="15" />}
      <SrcSelect label={tr("country")} value={country}
        options={COUNTRIES.map(([code, name]) => ({ id: code, text: name }))} onChange={setCountry} /></span>
      <SrcSelect label={tr("currency")} value={currency}
        options={CURRENCIES.map((c) => ({ id: c, text: c }))} onChange={setCurrency} />
    </div>
  );
}

function Nav() {
  const [, setLiveTick] = useState(0);
  useEffect(() => { startLive(); return onLive(() => setLiveTick((n) => n + 1)); }, []);
  const path = stripLang();
  // Home carries the full nav (travel included). Product pages keep only
  // product categories in the top nav (Pietro 2026-12-21); travel routes
  // themselves keep working and are reachable from the home nav/footer.
  const items: [string, string, React.ReactNode][] = [
    ["/", tr("deals"), <IconFlame key="i" size={16} />],
    ["/travel", tr("travel"), <IconCompass key="i" size={16} />],
    ["/flights", tr("flights"), <IconPlane key="i" size={16} />],
    ["/hotels", tr("hotels"), <IconBed key="i" size={16} />],
    ["/cars", tr("cars"), <IconCar key="i" size={16} />],
    ["/tours", tr("tours"), <IconTicket key="i" size={16} />],
    ["/coupons", tr("coupons"), <IconTag key="i" size={16} />],
  ];
  return (
    <header className="topnav">
      <Link href={lp("/")} aria-label="SRC home" className="brand"><Brand /></Link>
      <nav aria-label="Site">
        <Dock className="nav-links" iconMagnification={1.12} iconDistance={110}>
          {items.map(([href, label, icon]) => (
            <DockIcon key={href}><UntitledButton href={lp(href)} color={path === href ? "primary" : "tertiary"} size="sm" className={path === href ? "nav-link on" : "nav-link"}>{icon}{label}</UntitledButton></DockIcon>
          ))}
        </Dock>
      </nav>
      {liveOnline() > 0 && <SrcTip label="Live price updates connected"><Chip color="success" variant="soft" className="live-pill"><span className="live-dot" /><Chip.Label><AnimatedGradientText>Live</AnimatedGradientText></Chip.Label></Chip></SrcTip>}<AuthButtons accountHref={lp("/account")} />
      <LocalePicker />
    </header>
  );
}




function MoreOffers({ country, seed, excludeIds, personal }: { country: string; seed: number; excludeIds: Set<number>; personal?: Record<string, string> }) {
  const pageSize = 24;
  const page = Math.max(1, parseInt(new URLSearchParams(location.search).get("page") || "1", 10) || 1);
  const [offers, setOffers] = useState<Offer[] | null>(null);
  const [total, setTotal] = useState(0);
  const [error, setError] = useState(false);
  useEffect(() => {
    let live = true; setOffers(null); setError(false);
    const offset = 24 + (page - 1) * pageSize;
    getJSON<{ offers: Offer[]; total?: number }>(`/api/hot?ship_country=${country}&seed=${seed}&limit=${pageSize + 12}&offset=${offset}`, personal)
      .then((d) => { if (!live) return; setTotal(d.total || 0); setOffers((d.offers || []).filter((o) => !excludeIds.has(o.id)).slice(0, pageSize)); })
      .catch(() => live && setError(true));
    return () => { live = false; };
  }, [country, seed, page]);
  const pages = Math.max(1, Math.ceil(Math.max(0, total - 24) / pageSize));
  if (!offers && !error) return null;
  if (offers && !offers.length && page === 1) return null;
  const href = (n: number) => `${location.pathname}?page=${n}&seed=${seed}#more-offers`;
  const nums = [...new Set([1, page - 1, page, page + 1, pages].filter((n) => n >= 1 && n <= pages))].sort((a, b) => a - b);
  const best = offers?.filter((x) => x.price != null && x.go_url).sort((a, b) => (b.discount_percent || 0) - (a.discount_percent || 0))[0];
  return (
    <section id="more-offers">
      <div className="sec-head"><h2>{tr("moreOffers")}</h2></div>
      <Grid offers={offers} error={error && !offers} />
      <div className="home-ad"><AdBlock offer={best} /></div>
      {pages > 1 && <Pagination className="pagination" aria-label="More offers pages">
        <Pagination.Content>
          <Pagination.Item><Pagination.Previous isDisabled={page <= 1} onPress={() => { location.href = href(page - 1); }}><Pagination.PreviousIcon /></Pagination.Previous></Pagination.Item>
          {nums.map((n, i) => <Pagination.Item key={n}>{i > 0 && n - nums[i - 1] > 1 && <Pagination.Ellipsis />}<Pagination.Link isActive={n === page} aria-current={n === page ? "page" : undefined} onPress={() => { location.href = href(n); }}>{n}</Pagination.Link></Pagination.Item>)}
          <Pagination.Item><Pagination.Next isDisabled={page >= pages} onPress={() => { location.href = href(page + 1); }}><Pagination.NextIcon /></Pagination.Next></Pagination.Item>
        </Pagination.Content>
      </Pagination>}
    </section>
  );
}

function StoreCircles({ country }: { country: string }) {
  const [stores, setStores] = useState<{ name: string; slug: string; offers: number; max_discount: number; local?: boolean }[]>([]);
  const [storesLoaded, setStoresLoaded] = useState(false);
  const viewportRef = useRef<any>(null);
  useEffect(() => {
    const el = (viewportRef.current as HTMLElement | null)?.scrollWidth !== undefined ? viewportRef.current as HTMLElement : document.querySelector(".store-circles-viewport") as HTMLElement | null;
    if (!el) return;
    let raf = 0; let dir = 1; let pausedUntil = 0; let last = performance.now();
    const pause = () => { pausedUntil = performance.now() + 2500; };
    const pauseLong = () => { pausedUntil = performance.now() + 60000; };
    el.addEventListener("pointerdown", pauseLong);
    el.addEventListener("touchstart", pauseLong, { passive: true });
    el.addEventListener("wheel", pause, { passive: true });
    const resume = () => { pausedUntil = performance.now() + 2000; };
    el.addEventListener("pointerup", resume);
    el.addEventListener("touchend", resume);
    const tick = (now: number) => {
      const dt = Math.min(50, now - last); last = now;
      if (now > pausedUntil && el.scrollWidth > el.clientWidth + 4) {
        el.scrollLeft += dir * dt * 0.03; // ~30px/s, slowly
        if (el.scrollLeft >= el.scrollWidth - el.clientWidth - 1) dir = -1;
        if (el.scrollLeft <= 0) dir = 1;
      }
      raf = requestAnimationFrame(tick);
    };
    raf = requestAnimationFrame(tick);
    return () => { cancelAnimationFrame(raf); el.removeEventListener("pointerdown", pauseLong); el.removeEventListener("touchstart", pauseLong); el.removeEventListener("wheel", pause); el.removeEventListener("pointerup", resume); el.removeEventListener("touchend", resume); };
  }, [stores.length]);
  useEffect(() => {
    let live = true;
    getJSON<{ stores: typeof stores }>(`/api/stores?ship_country=${country}&all=1&limit=200`)
      .then((d) => {
        if (!live) return;
        const famous = ["aliexpress", "geekbuying", "acer", "joom", "spartoo", "g-star", "gstar", "chicme", "kenwood", "brinox", "nadula", "colorway"];
        const rank = (name: string) => { const i = famous.findIndex((f) => name.toLowerCase().includes(f)); return i < 0 ? 99 : i; };
        const seen = new Set<string>();
        setStores((d.stores || []).filter((st) => st.name.trim().toUpperCase() !== "SRC" && st.slug !== "src").filter((st) => !seen.has(st.slug) && seen.add(st.slug)).slice().sort((a, b) => ((b.local ? 1 : 0) - (a.local ? 1 : 0)) || (rank(a.name) - rank(b.name)) || (b.offers - a.offers)));
      }).catch(() => {}).finally(() => { if (live) setStoresLoaded(true); });
    return () => { live = false; };
  }, [country]);
  if (!stores.length && !storesLoaded) return (
    <section className="store-circles" aria-label="Stores" aria-busy="true">
      <div className="store-circles-row store-skel-row">{Array.from({ length: 12 }).map((_, i) => (
        <span key={i} className="store-circle store-skel"><Skeleton className="store-skel-logo" /></span>
      ))}</div>
    </section>
  );
  if (!stores.length) return null;
  // Cubes (Pietro 2026-12-27): each store once, no repeats in the marquee.
  const half = stores;
  return (
    <section className="store-circles" aria-label="Stores">
      <ScrollShadow ref={viewportRef} orientation="horizontal" className="store-circles-viewport">
      <div className="store-circles-row store-circles-track">
        {half.map((s, i) => (
          <Link key={s.slug + i} className="store-circle" href={lp(`/stores/${s.slug}`)} aria-label={`${s.name} deals on src.promo`}>
            <MagicCard className="store-cube-magic">
            <Card variant="secondary" className="store-cube">
              <span className="store-circle-logo"><StoreLogo merchant={s.name} full cube /></span>
            </Card>
            </MagicCard>
          </Link>
        ))}
      </div>
      </ScrollShadow>
    </section>
  );
}

function SrcSections(){
 const pt=LANG==="pt";
 const icons=[<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M10 14a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 10a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg>,<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13"/><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"/></svg>,<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><circle cx="9" cy="20" r="1.6"/><circle cx="17" cy="20" r="1.6"/><path d="M3 3h2l2.4 12.4a2 2 0 0 0 2 1.6h7.9a2 2 0 0 0 2-1.6L21 7H6"/></svg>];
 const steps=pt?[["Cole ou busque","Link, foto ou nome do produto."],["Compare tudo","Mesmo produto em várias lojas, preço e prazo lado a lado."],["Compre melhor","Afiliado hoje; compra direta quando o checkout abrir."]]:[["Paste or search","A product link, photo or name."],["Compare everything","The same product across stores, price and delivery side by side."],["Buy better","Affiliate stores today; direct checkout when it opens."]];
 return <><section className="src-how"><h2>{pt?"Um produto. Todas as opções.":"One product. Every option."}</h2><div className="src-steps">{steps.map((x,i)=><Card variant="secondary" key={x[0]}><div className="src-step-ico">{icons[i]}</div><div><h3>{x[0]}</h3><p>{x[1]}</p></div><span>0{i+1}</span></Card>)}</div></section>
 <section className="src-bento"><Card variant="secondary" className="src-bento-big"><p className="src-eyebrow">{pt?"PREÇO REAL":"REAL PRICE"}</p><h2>{pt?"Sem desconto inventado.":"No invented discounts."}</h2><p>{pt?"Preço, loja e condições vêm da fonte. O total final é confirmado antes do pagamento.":"Price, store and terms come from the source. The final total is confirmed before payment."}</p><UntitledButton href={lp("/deals")} color="link-color" size="sm">{pt?"Ver ofertas":"Browse deals"} →</UntitledButton></Card><Card variant="secondary"><div className="src-step-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/></svg></div><h3>{pt?"Alertas de preço":"Price alerts"}</h3><p>{pt?"Salve e acompanhe quando baixar.":"Save it and follow the drop."}</p></Card><Card variant="secondary"><div className="src-step-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg></div><h3>{pt?"Busca por foto":"Photo search"}</h3><p>{pt?"Achou na rua? Fotografe e compare.":"Saw it somewhere? Photograph and compare."}</p><UntitledButton href={lp("/visual")} color="link-color" size="sm">{pt?"Testar":"Try it"} →</UntitledButton></Card><Card variant="secondary"><div className="src-step-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg></div><h3>{pt?"Sua conta":"Your account"}</h3><p>{pt?"Favoritos, pedidos, rastreamento e avaliações num lugar só.":"Favorites, orders, tracking and reviews in one place."}</p><UntitledButton href={lp("/account")} color="link-color" size="sm">{pt?"Abrir conta":"Open account"} →</UntitledButton></Card></section></>
}

function rotatePick(offers: Offer[] | null, seed: number, count: number, exclude: Set<number>) {
  if (!offers) return null;
  const seen = new Set<number>(); const titles = new Set<string>(); const pool: Offer[] = [];
  for (const o of offers) {
    const title = o.title.toLowerCase().replace(/[^a-z0-9]+/g, "").slice(0, 70);
    if (exclude.has(o.id) || seen.has(o.id) || (title && titles.has(title))) continue;
    seen.add(o.id); if (title) titles.add(title); pool.push(o);
  }
  if (!pool.length) return [];
  const start = Math.abs(seed) % pool.length;
  return [...pool.slice(start), ...pool.slice(0, start)].slice(0, count);
}

function Home() {
  const { country } = useLocale();
  const params = new URLSearchParams(location.search);
  const homePage = Math.max(1, parseInt(params.get("page") || "1", 10) || 1);
  // In-memory visit seed only: rotation without storage/tracking.
  // Personalization headers/seen remain analytics-consent gated.
  const visitSeed = useMemo(() => {
    const fromUrl = parseInt(params.get("seed") || "", 10);
    return Number.isFinite(fromUrl) ? fromUrl : Math.floor(Math.random() * 1000000000);
  }, []);
  // Live sections over the WebSocket: the server chooses hot/recommended/
  // selected/category items in real time for this seed and streams tagged
  // insert/remove/update diffs. HTTP below is only a fallback if the socket
  // delivers no snapshot.
  type LiveSection = { label?: string; href?: string; offers: Offer[] };
  const [liveSections, setLiveSections] = useState<Record<string, LiveSection> | null>(null);
  const [freshIds, setFreshIds] = useState<Set<number>>(new Set());
  const [wsFallback, setWsFallback] = useState(false);
  const [hotPersonal, setHotPersonal] = useState<Record<string, string>>({});
  useEffect(() => {
    if (homePage > 1) return;
    const personal = personalizationHeaders();
    setHotPersonal(personal);
    let gotSnapshot = false;
    const fallbackTimer = setTimeout(() => { if (!gotSnapshot) setWsFallback(true); }, 4000);
    const dedupe = (offers: Offer[]) => { const seen = new Set<number>(); return offers.filter((o) => o && o.id && !seen.has(o.id) && (seen.add(o.id), true)); };
    const unsub = subscribeSections({ country, lang: LANG, seed: visitSeed, personal }, (ev: LiveSectionEvent) => {
      if (ev.type === "section_error") { if (!gotSnapshot) setWsFallback(true); return; }
      if (ev.type === "section_snapshot") {
        gotSnapshot = true;
        setLiveSections((prev) => ({ ...(prev || {}), [ev.section]: { label: ev.label, href: ev.href, offers: dedupe(ev.offers as Offer[]) } }));
        if (ev.section === "hot" && anonymousId(false)) rememberHotIds((ev.offers as Offer[]).map((o) => o.id));
      } else if (ev.type === "section_update") {
        const added = dedupe(ev.added as Offer[]);
        if (added.length) {
          setFreshIds((prev) => new Set([...prev, ...added.map((o) => o.id)]));
          setTimeout(() => setFreshIds((prev) => { const next = new Set(prev); added.forEach((o) => next.delete(o.id)); return next; }), 2600);
        }
        setLiveSections((prev) => {
          if (!prev) return prev;
          const cur = prev[ev.section] || { offers: [] };
          const byId = new Map(cur.offers.map((o) => [o.id, o]));
          (ev.updated as Offer[]).forEach((o) => byId.set(o.id, o));
          added.forEach((o) => byId.set(o.id, o));
          ev.removed.forEach((id) => byId.delete(id));
          const offers = dedupe(ev.order.map((id) => byId.get(id)).filter(Boolean) as Offer[]);
          return { ...prev, [ev.section]: { label: ev.label ?? cur.label, href: ev.href ?? cur.href, offers } };
        });
      } else if (ev.type === "section_remove") {
        setLiveSections((prev) => {
          if (!prev || !(ev.section in prev)) return prev;
          const next = { ...prev };
          delete next[ev.section];
          return next;
        });
      }
    });
    return () => { clearTimeout(fallbackTimer); unsub(); };
  }, [country, homePage, visitSeed]);
  const [hotPool, setHotPool] = useState<Offer[] | null>(null);
  const [hotError, setHotError] = useState(false);
  const [hotSeed, setHotSeed] = useState<number | null>(null);
  useEffect(() => {
    if (homePage > 1 || (!wsFallback && liveSections?.hot?.offers?.length)) return;
    let live = true;
    const uid = anonymousId(false);
    getJSON<{ offers: Offer[]; seed?: number }>(`/api/hot?limit=50&ship_country=${country}`, hotPersonal)
      .then((d) => { if (!live) return; setHotPool(d.offers || []); setHotError(false); setHotSeed(d.seed ?? null); if (uid) rememberHotIds(rotatePick(d.offers || [], visitSeed, 24, new Set())?.map((o) => o.id) || []); })
      .catch(() => live && setHotError(true));
    return () => { live = false; };
  }, [country, homePage, visitSeed, wsFallback, liveSections?.hot?.offers?.length]);
  const [srcStoreHttp, setSrcStoreHttp] = useState<Offer[]>([]);
  useEffect(() => {
    if (homePage > 1 || !wsFallback) return;
    let live = true;
    getJSON<{ offers: Offer[] }>(`/api/offers?fulfillment=dropship&sort=recent&limit=24&ship_country=${country}`)
      .then((d) => { if (live) setSrcStoreHttp((d.offers || []).filter(isSrcStore)); })
      .catch(() => { if (live) setSrcStoreHttp([]); });
    return () => { live = false; };
  }, [country, homePage, wsFallback]);
  const [homeCats, setHomeCats] = useState<{ slug: string; label: string; href: string; offers: Offer[] }[] | null>(null);
  useEffect(() => {
    if (homePage > 1 || !wsFallback) return;
    getJSON<{ categories: typeof homeCats }>(`/api/home-categories?ship_country=${country}`)
      .then((d) => setHomeCats((d.categories || []).filter((c) => c && c.offers && c.offers.length >= 4))).catch(() => setHomeCats([]));
  }, [country, homePage, wsFallback]);
  const [recoPool, setRecoPool] = useState<Offer[] | null>(null);
  const [recoError, setRecoError] = useState(false);
  useEffect(() => {
    if (homePage > 1 || !wsFallback) return;
    let live = true;
    const recoUrl = `/api/recommendations?limit=24&ship_country=${country}`;
    const attempt = (n: number): Promise<{ offers: Offer[]; basis?: string }> =>
      getJSON<{ offers: Offer[]; basis?: string }>(recoUrl, personalizationHeaders()).catch((e) =>
        n >= 3 ? Promise.reject(e) : new Promise((res) => setTimeout(res, 1200 * n)).then(() => attempt(n + 1)));
    attempt(1)
      .then((d) => { if (!live) return; setRecoPool(d.offers || []); setRecoError(false); })
      .catch(() => { if (live) { setRecoPool([]); setRecoError(true); } });
    return () => { live = false; };
  }, [country, homePage, wsFallback]);

  if (homePage > 1) {
    return <main><MoreOffers country={country} seed={visitSeed} personal={personalizationHeaders()} excludeIds={new Set()} /></main>;
  }

  const live = liveSections;
  const srcStore = (live?.selected?.offers || srcStoreHttp).filter(isSrcStore);
  const hotOffers = live?.hot?.offers?.length ? live.hot.offers : rotatePick(hotPool, visitSeed, 24, new Set());
  const used = new Set((hotOffers || []).map((o) => o.id));
  const reco = live?.recommended?.offers ?? rotatePick(recoPool, visitSeed + 17, 12, used);
  (reco || []).forEach((o) => used.add(o.id));
  const liveCats = live ? Object.entries(live).filter(([k]) => k.startsWith("category:")).map(([k, v]) => ({ slug: k.slice(9), label: v.label || k.slice(9), href: v.href || "/deals", offers: v.offers })).filter((c) => c.offers.length >= 4) : null;
  const rotatedCats = homeCats ? [...homeCats.slice(Math.abs(visitSeed) % Math.max(1, homeCats.length)), ...homeCats.slice(0, Math.abs(visitSeed) % Math.max(1, homeCats.length))] : null;
  const displayCats = liveCats ?? (rotatedCats || []).slice(0, 3).map((c, i) => {
    const offers = rotatePick(c.offers, visitSeed + 31 + i * 13, 12, used) || [];
    offers.forEach((o) => used.add(o.id));
    return { ...c, offers };
  }).filter((c) => c.offers.length >= 4);
  displayCats.forEach((c) => c.offers.forEach((o) => used.add(o.id)));
  const readyForMore = live ? !!live.hot : hotSeed != null && (recoPool != null || recoError) && homeCats != null;
  return (
    <main>
      <section className="home-search" aria-label="Search deals">
        <DotPattern width={22} height={22} cr={1} />
        <SearchBar big keywords={seasonalKeywords()} />
      </section>
      <StoreCircles country={country} />
      {srcStore.length === 0 && !live && !wsFallback && <Carousel title={srcStoreLabel()} sub={LANG === "pt" ? "Comprado direto na SRC. Lojas parceiras entram na comparação." : "Bought direct from SRC. Partner stores stay in the comparison."} href="/stores/src" offers={null} error={false} />}
      {srcStore.length > 0 && <Carousel title={srcStoreLabel()} sub={LANG === "pt" ? "Comprado direto na SRC. Lojas parceiras entram na comparação." : "Bought direct from SRC. Partner stores stay in the comparison."} href="/stores/src" offers={srcStore} error={false} freshIds={freshIds} />}
      <Carousel title={tr("hot")} href="/" offers={hotOffers} error={hotError && !live} freshIds={freshIds} />
      <Carousel title={tr("recommended")} href="/" offers={reco} error={recoError && !live} freshIds={freshIds} />
      {displayCats.map((c) => (
        <Carousel key={c.slug} title={c.label} href={c.href} offers={c.offers} error={false} freshIds={freshIds} />
      ))}
      {readyForMore && (
        <MoreOffers country={country} seed={visitSeed} personal={hotPersonal} excludeIds={used} />
      )}
    </main>
  );
}

function SearchPage() {
  const q = new URLSearchParams(location.search).get("q") || "";
  const [sort, setSort] = useState("recommended");
  const { country } = useLocale();
  const { offers, error, hasMore, loadingMore, suggestions, note, loadMore, sentinelRef } =
    usePagedOffers(apiLang(`/api/search?q=${encodeURIComponent(q)}&sort=${sort}&ship_country=${country}`));
  const searchedRef = useRef("");
  useEffect(() => {
    if (q && offers && searchedRef.current !== q) { searchedRef.current = q; matomoSearch(q, offers.length); }
  }, [q, offers]);
  return (
    <main>
      <section className="hero compact">
        {q && <Chip color="accent" size="lg"><Chip.Label>{q}</Chip.Label></Chip>}
        <h1>{q ? `${tr("dealsFor")} “${q}”` : tr("searchDeals")}</h1>
        <SearchBar initial={q} />
      </section>
      <Tabs className="sort-tabs" selectedKey={sort} onSelectionChange={(k) => setSort(String(k))} aria-label="Sort results">
        <Tabs.ListContainer><Tabs.List>
          <Tabs.Tab id="recommended">{tr("sortRecommended")}<Tabs.Indicator /></Tabs.Tab>
          <Tabs.Tab id="offers">{tr("bestOffers")}<Tabs.Indicator /></Tabs.Tab>
          <Tabs.Tab id="price">{tr("lowestPrice")}<Tabs.Indicator /></Tabs.Tab>
        </Tabs.List></Tabs.ListContainer>
      </Tabs>
      {error && !offers && <p className="empty">{tr("searchFailed")}</p>}
      {offers && !offers.length && !error && (
        <div className="empty">
          <p>{tr("noOffers")}</p>
          {suggestions.length > 0 && <div className="chips">{suggestions.map((t) => (
            <Link key={t} href={lp(`/search?q=${encodeURIComponent(t)}`)}><Chip variant="soft" size="lg"><Chip.Label>{t}</Chip.Label></Chip></Link>
          ))}</div>}
        </div>
      )}
      <Grid offers={offers} error={false} exhausted={!!offers?.length && !hasMore && !loadingMore} />
      <LoadMore hasMore={hasMore} loading={loadingMore} onClick={loadMore} sentinelRef={sentinelRef} />
      {note && offers && offers.length > 0 && <p className="fine">{note} Prices can change; confirm the final price at the store.</p>}
    </main>
  );
}

type VisualResult = {
  error?: string; method?: string; query?: string; note?: string;
  source?: { title: string; brand?: string; model?: string; host?: string; image?: string };
  detected?: { dominant_color?: string; width?: number; height?: number; category?: string; confidence?: number };
  offers?: Offer[];
};

/* On-device photo recognition: MobileCLIP embedding in the browser
   (ONNX Runtime Web, model cached after first use). The photo is never
   sent anywhere for recognition; only the category label + score go
   to palv, which searches that category. Validated locally: a KZ
   in-ear photo classified earbuds (0.27), air pump far behind. */
const CLIP_CATS: [string, string][] = [
  ["earbuds", "wireless earbuds earphones"], ["in-ear-monitor", "in-ear monitor IEM earphones"], ["headphones", "over-ear headphones"],
  ["speaker", "bluetooth speaker"], ["smartwatch", "smartwatch"],
  ["smartphone", "smartphone"], ["laptop", "laptop"], ["tablet", "tablet"],
  ["camera", "camera"], ["drone", "drone"], ["robot-vacuum", "robot vacuum cleaner"],
  ["air-pump", "portable air pump tire inflator"], ["e-scooter", "electric scooter"],
  ["sneakers", "sneakers shoes"], ["backpack", "backpack bag"], ["chair", "desk chair"],
  ["air-fryer", "air fryer kitchen appliance"], ["perfume", "perfume cosmetics bottle"],
  ["sunglasses", "sunglasses glasses"], ["keyboard", "computer keyboard mouse"],
  ["monitor", "computer monitor television"], ["console", "game console controller"],
  ["power-bank", "power bank charger"], ["watch", "wrist watch"],
  ["coffee", "coffee maker machine"], ["bicycle", "bicycle bike"],
  ["guitar", "guitar musical instrument"], ["microphone", "microphone"],
  ["massage-gun", "massage gun"], ["toothbrush", "electric toothbrush"],
  ["hair-dryer", "hair dryer"],
];
/* On-device model loading with one honest progress stream.
   ONNX Runtime Web runs the MobileCLIP vision tower (fp16) and
   DINOv2-small (q8) directly — no Transformers.js layer. The 31
   fixed category prompts ship as precomputed embeddings
   (clip-text-embeds.ts, 63 KB, lazy chunk), so the text tower and
   tokenizer never download. Model files (~47 MB total) are fetched
   once from the pinned Hugging Face revisions below and kept in
   the browser Cache API. Vision stays fp16: the q8 vision model
   measured cosine 0.11 against fp32 (broken quantization), DINO
   q4f16 measured ~0.89 against q8 (too lossy for retrieval). */
type VisualStage = "download" | "classify" | "match" | "search";
type VisualProgress = { stage: VisualStage; pct: number | null; loadedMB: number; totalMB: number };
type VisualProgressFn = (p: VisualProgress) => void;
const visualFiles = new Map<string, { loaded: number; total: number }>();
let visualListener: VisualProgressFn | null = null;
function reportVisualDownload() {
  let loaded = 0, total = 0;
  visualFiles.forEach((f) => { loaded += Math.min(f.loaded, f.total || f.loaded); total += f.total; });
  visualListener?.({
    stage: "download",
    pct: total > 0 ? Math.min(100, Math.round((loaded / total) * 100)) : null,
    loadedMB: loaded / 1048576,
    totalMB: total / 1048576,
  });
}
const nextFrame = () => new Promise<void>((r) => requestAnimationFrame(() => setTimeout(r, 0)));

// Pinned model revisions (HF commits current when audited, 2026-12-22):
// without a revision, "main" would silently swap the weights the
// browser downloads and caches. Bump deliberately after re-validating
// classification quality; there is no SRI for model files, the pinned
// commit is the integrity anchor.
const MOBILECLIP_URL = "https://huggingface.co/Xenova/mobileclip_s0/resolve/757d59c/onnx/vision_model_fp16.onnx";
const DINO_URL = "https://huggingface.co/Xenova/dinov2-small/resolve/c2bb04a51fab207c420665f1946016107bffc701/onnx/model_quantized.onnx";
const VISUAL_CACHE = "src-visual-models-v1";
let visualModels: Promise<any> | null = null;
let clipProvider = "wasm";
let clipForceWasm = false;

/* Fetch a model file once, reporting real download progress, then
   serve it from the Cache API on later visits. */
async function fetchVisualModel(url: string): Promise<ArrayBuffer> {
  const key = url.split("/").pop() || url;
  let cache: Cache | null = null;
  try { cache = await caches.open(VISUAL_CACHE); } catch {}
  const hit = cache ? await cache.match(url).catch(() => undefined) : undefined;
  if (hit) {
    const buf = await hit.arrayBuffer();
    visualFiles.set(key, { loaded: buf.byteLength, total: buf.byteLength });
    reportVisualDownload();
    return buf;
  }
  const res = await fetch(url);
  if (!res.ok || !res.body) throw new Error(`model download ${res.status}`);
  const total = Number(res.headers.get("content-length")) || 0;
  visualFiles.set(key, { loaded: 0, total });
  reportVisualDownload();
  const reader = res.body.getReader();
  const chunks: Uint8Array[] = [];
  let loaded = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    chunks.push(value);
    loaded += value.byteLength;
    visualFiles.set(key, { loaded, total: total || loaded });
    reportVisualDownload();
  }
  const buf = new Uint8Array(loaded);
  let off = 0;
  for (const c of chunks) { buf.set(c, off); off += c.byteLength; }
  visualFiles.set(key, { loaded, total: loaded });
  reportVisualDownload();
  if (cache) {
    try {
      await cache.put(url, new Response(buf.buffer as ArrayBuffer, {
        headers: { "Content-Type": "application/octet-stream", "Content-Length": String(loaded) },
      }));
    } catch {}
  }
  return buf.buffer as ArrayBuffer;
}

function loadVisualModels(onProgress?: VisualProgressFn): Promise<any> {
  if (onProgress) visualListener = onProgress;
  if (!visualModels) {
    visualModels = (async () => {
      const ort: any = await import("onnxruntime-web");
      try {
        ort.env.wasm.numThreads = (window as any).crossOriginIsolated
          ? Math.min(4, navigator.hardwareConcurrency || 2) : 1;
        ort.env.wasm.proxy = false;
        ort.env.logLevel = "error";
      } catch {}
      try { navigator.storage?.persist?.().catch(() => {}); } catch {}
      const [clipBuf, dinoBuf, embeds] = await Promise.all([
        fetchVisualModel(MOBILECLIP_URL),
        fetchVisualModel(DINO_URL),
        import("./clip-text-embeds"),
      ]);
      const createClip = async (provider: string) => {
        clipProvider = provider;
        return ort.InferenceSession.create(clipBuf, { executionProviders: [provider] });
      };
      // WebGPU runs fp16 natively where available; any failure
      // falls back to WASM with the model files already cached.
      let vision: any;
      if ((navigator as any).gpu && !clipForceWasm) {
        try { vision = await createClip("webgpu"); } catch { vision = await createClip("wasm"); }
      } else {
        vision = await createClip("wasm");
      }
      const dino = await ort.InferenceSession.create(dinoBuf, { executionProviders: ["wasm"] });
      const raw = atob(embeds.CLIP_TEXT_EMBEDS_B64);
      const bytes = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
      const textData = new Float32Array(bytes.buffer);
      return { ort, vision, dino, textData, textDim: embeds.CLIP_TEXT_DIM };
    })().catch((e) => { visualModels = null; throw e; });
  }
  return visualModels;
}
/* Warm the models while the person reads the page, so the upload
   usually starts from cache. Skipped on data-saver / 2G. */
function prefetchVisualModels() {
  try {
    const conn = (navigator as any).connection;
    if (conn?.saveData || /(^|-)2g$/.test(conn?.effectiveType || "")) return;
  } catch {}
  loadVisualModels().catch(() => {});
}

/* Preprocess exactly like each model's preprocessor_config:
   resize the shortest edge, center-crop, rescale to [0,1], then
   normalize with the model's mean/std (MobileCLIP: none). The
   crop is taken straight from the source bitmap, which is the
   same geometry without an intermediate canvas. */
async function visualTensor(ort: any, blob: Blob, crop: number, shortestEdge: number,
  mean: [number, number, number], std: [number, number, number]) {
  const bmp = await createImageBitmap(blob);
  const side = Math.min(bmp.width, bmp.height) * (crop / shortestEdge);
  const sx = (bmp.width - side) / 2, sy = (bmp.height - side) / 2;
  const canvas = document.createElement("canvas");
  canvas.width = crop; canvas.height = crop;
  const ctx = canvas.getContext("2d", { willReadFrequently: true });
  if (!ctx) throw new Error("no 2d context");
  ctx.fillStyle = "#fff";
  ctx.fillRect(0, 0, crop, crop);
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = "high";
  ctx.drawImage(bmp, sx, sy, side, side, 0, 0, crop, crop);
  bmp.close?.();
  const px = ctx.getImageData(0, 0, crop, crop).data;
  const plane = crop * crop;
  const data = new Float32Array(3 * plane);
  for (let i = 0; i < plane; i++) {
    for (let c = 0; c < 3; c++) {
      data[c * plane + i] = (px[i * 4 + c] / 255 - mean[c]) / std[c];
    }
  }
  return new ort.Tensor("float32", data, [1, 3, crop, crop]);
}

async function runVisual(session: any, tensor: any, outputName: string) {
  const inputName = session.inputNames?.[0] || "pixel_values";
  const out = await session.run({ [inputName]: tensor });
  const result = out[outputName] || out[session.outputNames?.[0]];
  if (!result) throw new Error(`missing ${outputName}`);
  const data = Array.from(result.data as Float32Array);
  const dims = result.dims as number[];
  try { tensor.dispose?.(); result.dispose?.(); } catch {}
  return { data, dims };
}

async function classifyPhoto(blob: Blob, onProgress: VisualProgressFn): Promise<{ label: string; score: number; top: { label: string; score: number }[] } | null> {
  try {
    const { ort, vision, textData, textDim } = await loadVisualModels(onProgress);
    onProgress({ stage: "classify", pct: null, loadedMB: 0, totalMB: 0 });
    await nextFrame(); // let the stage paint before inference
    // MobileCLIP preprocessor: shortest edge 256, center crop
    // 256x256, rescale [0,1], no mean/std normalization.
    const tensor = await visualTensor(ort, blob, 256, 256, [0, 0, 0], [1, 1, 1]);
    let iv: number[];
    try {
      ({ data: iv } = await runVisual(vision, tensor, "image_embeds"));
    } catch (e) {
      if (clipProvider !== "webgpu") throw e;
      visualModels = null; // WebGPU session failed at inference: retry on WASM
      clipProvider = "wasm";
      clipForceWasm = true;
      return classifyPhoto(blob, onProgress);
    }
    const dim = Math.min(iv.length, textDim);
    const inorm = Math.hypot(...iv) || 1;
    const scored = CLIP_CATS.map(([key], i) => {
      let dot = 0, tnorm = 0;
      for (let j = 0; j < dim; j++) { const tv = textData[i * textDim + j]; dot += iv[j] * tv; tnorm += tv * tv; }
      return { label: key, score: dot / (inorm * (Math.sqrt(tnorm) || 1)) };
    }).sort((x, y) => y.score - x.score);
    return { ...scored[0], top: scored.slice(0, 3) };
  } catch { return null; }
}

/* DINOv2-small q8 in WASM: visual similarity embedding computed on
   the phone. MobileCLIP still decides the category; DINO finds the
   closest catalog photos in Qdrant. Only the 384-number embedding,
   category label/score and cleaned OCR words leave the device. */
async function embedPhotoDino(blob: Blob, onProgress: VisualProgressFn): Promise<number[] | null> {
  try {
    const { ort, dino } = await loadVisualModels(onProgress);
    onProgress({ stage: "match", pct: null, loadedMB: 0, totalMB: 0 });
    await nextFrame();
    // DINOv2 preprocessor: shortest edge 256, center crop 224x224,
    // ImageNet mean/std.
    const tensor = await visualTensor(ort, blob, 224, 256,
      [0.485, 0.456, 0.406], [0.229, 0.224, 0.225]);
    const { data, dims } = await runVisual(dino, tensor, "last_hidden_state");
    if (!dims || dims.length !== 3 || dims[2] !== 384) return null;
    const vector = data.slice(0, 384);
    const norm = Math.hypot(...vector) || 1;
    return vector.map((v) => v / norm);
  } catch { return null; }
}

/* On-device OCR for brand/model text in the photo. Native
   TextDetector (Chrome Android) costs zero bytes; otherwise
   Tesseract.js loads lazy from CDN only on this page, after an
   upload. Only the cleaned words go to palv, never the photo.
   OCR only sharpens the query, so it never blocks the search:
   the caller races it against a short timeout. */
async function ocrPhoto(blob: Blob): Promise<string> {
  const clean = (s: string) => s.replace(/[^A-Za-z0-9 .\-\/]/g, " ").replace(/\s+/g, " ").trim().slice(0, 120);
  try {
    const TD = (window as any).TextDetector;
    if (TD) {
      const bmp = await createImageBitmap(blob);
      const found = await new TD().detect(bmp);
      const text = clean(found.map((f: any) => f.rawValue || "").join(" "));
      if (text) return text;
    }
  } catch {}
  try {
    if ((navigator as any).connection?.saveData) return "";
    const load = (src: string) => new Promise<void>((res, rej) => {
      if (!isAllowedScriptUrl(src)) { rej(new Error("script host not allowed")); return; }
      const s = document.createElement("script");
      s.src = src; s.crossOrigin = "anonymous";
      s.referrerPolicy = "strict-origin-when-cross-origin";
      s.onload = () => res(); s.onerror = () => rej(new Error(src));
      document.head.appendChild(s);
    });
    if (!(window as any).Tesseract) await load("https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js");
    const url = URL.createObjectURL(blob);
    const { data } = await (window as any).Tesseract.recognize(url, "eng");
    URL.revokeObjectURL(url);
    return clean(data?.text || "");
  } catch { return ""; }
}

/* Client-side safety net mirroring the server rules, so a cached
   older API response can never show another locale's offers or the
   same product twice: selected country + global only, one card per
   image/model/normalized title. */
function cleanVisualOffers(offers: Offer[] | undefined, country: string): Offer[] | undefined {
  if (!offers) return offers;
  const countryName = (COUNTRIES.find(([c]) => c === country)?.[1] || country).toLowerCase();
  const seen = new Set<string>();
  return offers.filter((o) => {
    const c = (o.country || "").toLowerCase();
    if (c && c !== "global" && c !== country.toLowerCase() && c !== countryName) return false;
    let img = o.image || "";
    const fly = img.match(/[?&]url=([^&]+)/);
    if (fly) img = safeDecode(fly[1], img);
    const imgKey = img.split("?")[0].toLowerCase().replace(/([_-])(\d{2,4}x\d{2,4}|\d{3,4})(?=\.[a-z0-9]+$)/, "");
    const title = ((o as any).original_title || o.title || "").toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "");
    const tokens = title.split(/[^a-z0-9]+/).filter((w: string) => w.length >= 3 || /\d/.test(w));
    const model = tokens.filter((w: string) => w.length >= 3 && /[a-z]/.test(w) && /\d/.test(w) && !/^\d+(gb|tb|mb|mah|hz|w|mm|cm|kg|k|p)$/.test(w)).sort().join(",");
    const keys = [`id:${o.id}`, imgKey && `img:${imgKey}`, model && `model:${(o.merchant || "").toLowerCase()}|${model}`,
      tokens.length >= 4 && `title:${[...new Set(tokens)].sort().join(" ")}`].filter(Boolean) as string[];
    if (keys.some((k) => seen.has(k))) return false;
    keys.forEach((k) => seen.add(k));
    return true;
  });
}

function VisualLoading({ preview, progress, countryName }: { preview: string; progress: VisualProgress; countryName: string }) {
  const reduce = useReducedMotion();
  const stages: { key: VisualStage; label: string; sub?: string }[] = [
    { key: "download", label: "Preparing on-device AI", sub: progress.totalMB > 0.5 ? `${progress.loadedMB.toFixed(1)} of ${progress.totalMB.toFixed(1)} MB · one-time download, cached on your device` : "One-time download, cached on your device after that" },
    { key: "classify", label: "Recognizing the product" },
    { key: "match", label: "Matching similar photos" },
    { key: "search", label: `Finding offers for ${countryName}` },
  ];
  const active = stages.findIndex((s) => s.key === progress.stage);
  const pct = progress.stage === "download" ? progress.pct : null;
  return (
    <section className="visual-loading" role="status" aria-live="polite" aria-label={stages[active]?.label}>
      <div className={`visual-loading-photo${reduce ? " reduce" : ""}`}>
        {preview
          ? <img src={preview} alt="Your uploaded product" />
          : <span className="visual-loading-placeholder"><IconCamera size={40} /></span>}
        <span className="visual-scan" aria-hidden="true" />
        <span className="visual-corner tl" aria-hidden="true" /><span className="visual-corner tr" aria-hidden="true" />
        <span className="visual-corner bl" aria-hidden="true" /><span className="visual-corner br" aria-hidden="true" />
      </div>
      <div className="visual-loading-body">
        <ol className="visual-stages">
          {stages.map((s, i) => (
            <li key={s.key} className={i < active ? "done" : i === active ? "active" : ""}>
              <span className="visual-stage-dot" aria-hidden="true">
                {i < active
                  ? <svg viewBox="0 0 12 12" width="11" height="11"><path d="M2 6.5 4.8 9 10 3" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" /></svg>
                  : i === active ? <span className="visual-spinner" /> : null}
              </span>
              <span className="visual-stage-text"><strong>{s.label}{i === active && pct !== null ? ` · ${pct}%` : ""}</strong>
                {i === active && s.sub && <small>{s.sub}</small>}</span>
            </li>
          ))}
        </ol>
        <ProgressBar className={`visual-progress${pct === null ? " indeterminate" : ""}`} aria-label={stages[active]?.label}
          value={pct ?? undefined} isIndeterminate={pct === null} minValue={0} maxValue={100}>
          <ProgressBar.Track><ProgressBar.Fill /></ProgressBar.Track>
        </ProgressBar>
        <p className="visual-privacy">Your photo stays on your device. Only a visual embedding and category are sent.</p>
      </div>
    </section>
  );
}

function VisualSearchPage() {
  const { country } = useLocale();
  const countryName = COUNTRIES.find(([c]) => c === country)?.[1] || country;
  const params = new URLSearchParams(location.search);
  // A shared ?url= link only prefills the field: the POST (which makes
  // the server fetch that URL) requires the person's own click, so a
  // crafted link cannot trigger it silently.
  const [link, setLink] = useState(() => safeHttpsUrl(params.get("url") || ""));
  const [result, setResult] = useState<VisualResult | null>(null);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState("");
  const [progress, setProgress] = useState<VisualProgress | null>(null);
  const [options, setOptions] = useState<{ label: string; score: number }[]>([]);
  const pendingPhoto = useRef<{ blob: Blob; ocr: string; embedding: number[] | null } | null>(null);
  const CAT_LABEL: Record<string, string> = { earbuds: "Earbuds", "in-ear-monitor": "In-ear monitor", headphones: "Headphones", speaker: "Speaker", smartwatch: "Smartwatch", smartphone: "Smartphone", laptop: "Laptop", tablet: "Tablet", camera: "Camera", drone: "Drone", "robot-vacuum": "Robot vacuum", "air-pump": "Air pump", "e-scooter": "Electric scooter", sneakers: "Sneakers", backpack: "Backpack", chair: "Chair", "air-fryer": "Air fryer", perfume: "Perfume", sunglasses: "Sunglasses", keyboard: "Keyboard / mouse", monitor: "Monitor / TV", console: "Game controller", "power-bank": "Power bank", watch: "Watch", coffee: "Coffee maker", bicycle: "Bicycle", guitar: "Guitar", microphone: "Microphone", "massage-gun": "Massage gun", toothbrush: "Electric toothbrush", "hair-dryer": "Hair dryer" };
  const sendPhoto = (_blob: Blob, ocr: string, label: string, score: number, embedding: number[] | null = null) => {
    // The photo itself stays on the device: palv receives only the
    // MobileCLIP label, DINO embedding and cleaned OCR words.
    setOptions([]);
    run(async () => fetch(apiLang("/api/visual-search"), {
      method: "POST",
      headers: { "Content-Type": "application/json", ...(await capHeaders("visual_search")) },
      body: JSON.stringify({
        clip_label: label,
        clip_score: Math.max(score, 0.2),
        ocr_text: ocr,
        ship_country: country,
        ...(embedding ? { dino_embedding: embedding } : {}),
      }),
    }));
  };
  const run = async (fn: () => Promise<Response>) => {
    setBusy(true); setResult(null);
    setProgress({ stage: "search", pct: null, loadedMB: 0, totalMB: 0 });
    try {
      const r = await fn();
      const data: VisualResult = await r.json();
      data.offers = cleanVisualOffers(data.offers, country);
      setResult(data);
    } catch { setResult({ error: "Search failed right now. Try again in a minute." }); }
    setBusy(false); setProgress(null);
  };
  const runLink = (url: string) => {
    const safe = safeHttpsUrl(url);
    if (!safe) { setResult({ error: "Paste a public https product link." }); return; }
    run(async () => fetch(apiLang("/api/visual-search"), { method: "POST", headers: { "Content-Type": "application/json", ...(await capHeaders("visual_search")) }, credentials: "same-origin", body: JSON.stringify({ url: safe, ship_country: country }) }));
  };
  // Warm the on-device models at idle so an upload rarely waits on
  // the one-time download; harmless if the person never uploads.
  useEffect(() => {
    const w = window as any;
    const id = w.requestIdleCallback ? w.requestIdleCallback(prefetchVisualModels, { timeout: 2500 }) : setTimeout(prefetchVisualModels, 900);
    return () => { if (w.cancelIdleCallback) w.cancelIdleCallback(id); else clearTimeout(id); };
  }, []);
  return (
    <main>
      <section className="hero compact">
        <h1>Search by photo or link</h1>
        <p>Upload a product photo and palv finds similar offers. Or paste a product link. Your photo stays on your device; only a visual embedding and category are sent.</p>
      </section>
      <div className="visual-tools">
        <label className="visual-upload" onPointerEnter={prefetchVisualModels} onFocus={prefetchVisualModels}>
          <IconCamera size={22} />
          <span>{busy ? "Searching…" : "Upload a product photo"}</span>
          <small>JPG, PNG or WebP, up to 8 MB</small>
          <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden
            onChange={async (e) => { const f = e.target.files?.[0]; if (!f) return;
              setPreview(URL.createObjectURL(f));
              let blob: Blob = f;
              try { // normalize WebP/HEIC-ish uploads to JPEG the server can read
                const bmp = await createImageBitmap(f);
                const scale = Math.min(1, 1024 / Math.max(bmp.width, bmp.height));
                const canvas = document.createElement("canvas");
                canvas.width = Math.round(bmp.width * scale); canvas.height = Math.round(bmp.height * scale);
                canvas.getContext("2d")?.drawImage(bmp, 0, 0, canvas.width, canvas.height);
                blob = await new Promise<Blob>((res) => canvas.toBlob((b) => res(b || f), "image/jpeg", 0.88));
              } catch {}
              setBusy(true); setResult(null); setOptions([]);
              setProgress({ stage: "download", pct: null, loadedMB: 0, totalMB: 0 });
              // OCR only sharpens the query: race it, never block on it.
              const ocrPromise = Promise.race([ocrPhoto(blob), new Promise<string>((r) => setTimeout(() => r(""), 4000))]);
              // Sequential inference keeps the page responsive and the
              // stage display truthful; downloads already ran parallel.
              const clip = await classifyPhoto(blob, setProgress);
              const embedding = clip && clip.score >= 0.17 ? await embedPhotoDino(blob, setProgress) : null;
              const ocr = await ocrPromise;
              setBusy(false); setProgress(null);
              if (!clip || clip.score < 0.17) { setResult({ offers: [], note: "Could not recognize the product in that photo. Try a clearer photo." }); return; }
              const margin = clip.top[0].score - (clip.top[1]?.score ?? 0);
              if (clip.score < 0.24 || margin < 0.03) {
                // Split confidence: let the person choose, do not guess one.
                pendingPhoto.current = { blob, ocr, embedding };
                setOptions(clip.top.filter((o) => o.score >= 0.15));
                return;
              }
              sendPhoto(blob, ocr, clip.label, clip.score, embedding); }} />
        </label>
        <form className="visual-link" onSubmit={(e) => { e.preventDefault(); if (link.trim()) runLink(link.trim()); }}>
          <label htmlFor="visual-url"><IconLink size={16} /> Product link</label>
          <Input id="visual-url" type="url" placeholder="https://store.example/product" value={link} onChange={(e) => setLink(e.target.value)} required />
          <Button type="submit" variant="primary" isDisabled={busy}>{busy ? "Searching…" : "Find similar"}</Button>
        </form>
      </div>
      {busy && progress
        ? <VisualLoading preview={preview} progress={progress} countryName={countryName} />
        : preview && <img className="visual-preview" src={preview} alt="Uploaded product" width="180" height="180" />}
      {result?.error && <p className="empty">{result.error}</p>}
      {result?.source && (
        <Card variant="secondary" className="visual-source">
          {result.source.image && safeImageUrl(result.source.image) && <img src={webpImageUrl(result.source.image, 168, 168)} alt="" width="84" height="84" loading="lazy" decoding="async" referrerPolicy="no-referrer" onError={onImgError} />}
          <div>
            <strong>{result.source.title}</strong>
            <p>{[result.source.brand, result.source.model, result.source.host].filter(Boolean).join(" · ")}</p>
            {result.query && <p>Searching: {result.query}</p>}
          </div>
        </Card>
      )}
      {options.length > 0 && (
        <section className="visual-options"><h2>What is in the photo?</h2>
          <div className="chips">{options.map((o) => (
            <UntitledButton key={o.label} color="secondary" size="sm" className="chip-btn" onPress={() => { const p = pendingPhoto.current; if (p) sendPhoto(p.blob, p.ocr, o.label, o.score, p.embedding); }}>{lookupOwn(CAT_LABEL, o.label) || o.label}</UntitledButton>
          ))}</div>
        </section>
      )}
      {result?.note && <p className="fine">{result.note}</p>}
      {result?.offers && result.offers.length > 0 && (
        <section><div className="sec-head"><h2>{tr("similar")}</h2></div><Grid offers={result.offers} error={false} /></section>
      )}
      {result?.offers && !result.offers.length && <p className="empty">No similar offers in the catalog yet. Try a clearer product photo or the product name in search.</p>}
    </main>
  );
}


type StoreData = {
  store?: { name: string; slug: string; offers: number; max_discount_percent: number; trending: number; categories: { slug: string; label: string; offers: number }[] };
  event?: { name: string; starts_at: string; ends_at: string; live: boolean; days_until: number } | null;
  coupons?: Coupon[]; best?: Offer[]; biggest_discounts?: Offer[]; trending_offers?: Offer[]; error?: string; ship_fallback?: boolean;
};
function StorePage({ slug }: { slug: string }) {
  const { country } = useLocale();
  const [copied, setCopied] = useState("");
  const { offers, error, hasMore, loadingMore, loadMore, sentinelRef, extra } =
    usePagedOffers(`/api/store/${encodeURIComponent(slug)}?ship_country=${country}`);
  const d = (extra || {}) as StoreData;
  const name = d.store?.name || slug.replace(/-/g, " ");
  const seen = new Set<number>();
  const uniq = (list?: Offer[]) => (list || []).filter((o) => !seen.has(o.id) && seen.add(o.id));
  const best = uniq(d.best), discounts = uniq(d.biggest_discounts), trending = uniq(d.trending_offers);
  if (error && !offers) return <main><section className="hero compact"><h1>{name} deals</h1><p className="empty">Could not load this store right now. Try again in a minute.</p></section></main>;
  return (
    <main>
      <section className="hero compact store-hero">
        <h1><StoreLogo merchant={name} big full /> deals</h1>
        <p>Best {name} offers right now, ranked by real price drops, feed orders and discount. Prices confirmed at the store.</p>
        {d.store && <div className="chips store-stats">
          <Chip variant="soft" size="lg"><Chip.Label>{d.store.offers} offers</Chip.Label></Chip>
          {d.store.max_discount_percent > 0 && <Chip variant="soft" color="success" size="lg"><Chip.Label>up to -{d.store.max_discount_percent}% vs store list</Chip.Label></Chip>}
          {d.store.trending > 0 && <Chip variant="soft" size="lg"><Chip.Label>{d.store.trending} trending</Chip.Label></Chip>}
          {d.coupons && d.coupons.length > 0 && <Chip variant="soft" color="accent" size="lg"><Chip.Label>{d.coupons.length} coupon{d.coupons.length > 1 ? "s" : ""}</Chip.Label></Chip>}
        </div>}
        {d.ship_fallback && <p className="store-event">No {name} offers ship to {country} in the feed yet — showing the store&apos;s real offers from other countries. Shipping and availability are confirmed at the store.</p>}
        {d.event && <p className="store-event"><IconCalendar size={15} /> {d.event.live
          ? `${d.event.name} is live today (${d.event.starts_at}). Prices below are the current feed prices.`
          : `${d.event.name} starts ${d.event.starts_at} (${d.event.days_until} day${d.event.days_until === 1 ? "" : "s"}). Prices below are the current feed prices.`}</p>}
        {d.store && d.store.categories.length > 0 && <div className="chips">
          {d.store.categories.map((c) => <Link key={c.slug} href={lp(`/deals/${c.slug}`)}><Chip variant="soft" size="lg"><Chip.Label>{c.label} · {c.offers}</Chip.Label></Chip></Link>)}
        </div>}
      </section>
      {d.coupons && d.coupons.length > 0 && <section>
        <div className="sec-head"><h2>{name} coupons</h2><Link href={lp("/coupons")}>All coupons</Link></div>
        <div className="grid">{d.coupons.map((c, i) => (
          <Card key={i} variant="secondary"><Card.Header><Card.Title>{c.merchant || name}</Card.Title></Card.Header>
            <Card.Content><p>{c.title}</p>
              {c.code && <UntitledButton color="tertiary" size="sm" className="coupon-code" onPress={() => { navigator.clipboard?.writeText(c.code!); setCopied(c.code!); notify("Coupon copied"); }}>
                <Chip color="accent"><Chip.Label>{copied === c.code ? "Copied" : c.code}</Chip.Label></Chip></UntitledButton>}
              {c.expires_at && <p className="muted">Valid until {c.expires_at}</p>}
              {c.terms && <p className="muted">{c.terms.length > 180 ? c.terms.slice(0, 180) + "…" : c.terms}</p>}
              {c.url && safeLinkUrl(c.url, "") && <UntitledButton color="primary" size="md" className="btn btn-primary" href={safeLinkUrl(c.url)} target="_blank" rel="sponsored nofollow noopener">Use coupon</UntitledButton>}
            </Card.Content></Card>))}
        </div></section>}
      {best.length > 0 && <Carousel title={`Best ${name} deals right now`} sub="Ranked by real price-history drops, feed orders, clicks and discount." href={`/stores/${slug}`} offers={best} error={false} />}
      {discounts.length > 0 && <Carousel title="Biggest discounts" sub="Versus the store list price in the feed — final price confirmed at the store." href={`/stores/${slug}`} offers={discounts} error={false} />}
      {trending.length > 0 && <Carousel title="Trending at this store" sub="1,000+ orders in the store feed." href={`/stores/${slug}`} offers={trending} error={false} />}
      <section><div className="sec-head"><h2>All {name} offers</h2></div>
        <Grid offers={offers} error={false} exhausted={!!offers?.length && !hasMore && !loadingMore} />
        {offers && !offers.length && <p className="empty">No {name} offers for your country in the catalog yet. Nothing invented — check back as partner feeds refresh.</p>}
        <LoadMore hasMore={hasMore} loading={loadingMore} onClick={loadMore} sentinelRef={sentinelRef} label={`Load more ${name} offers`} />
      </section>
    </main>
  );
}

function TopicPage({ topic }: { topic: string }) {
  const { country } = useLocale();
  const { offers, error, hasMore, loadingMore, loadMore, sentinelRef } =
    usePagedOffers(apiLang(`/api/search?q=${encodeURIComponent(topic.replace(/-/g, " "))}&ship_country=${country}`));
  return (
    <main>
      <section className="hero compact">
        <h1>{topic.replace(/-/g, " ")} deals</h1>
        <SearchBar initial={topic.replace(/-/g, " ")} />
      </section>
      <Grid offers={offers} error={error && !offers} exhausted={!!offers?.length && !hasMore && !loadingMore} />
      <LoadMore hasMore={hasMore} loading={loadingMore} onClick={loadMore} sentinelRef={sentinelRef} />
    </main>
  );
}

type Coupon = { source?: string; code?: string; title?: string; merchant?: string; url?: string; terms?: string; expires_at?: string };
function CouponsPage() {
  const [coupons, setCoupons] = useState<Coupon[] | null>(null);
  const [q, setQ] = useState("");
  const [copied, setCopied] = useState("");
  useEffect(() => { getJSON<{ coupons: Coupon[] }>("/api/coupons?limit=500").then((d) => setCoupons(d.coupons || [])).catch(() => setCoupons([])); }, []);
  const promos = useOffers(q.trim().length >= 2 ? `/api/search?q=${encodeURIComponent(q.trim())}&limit=24` : "/api/hot?limit=24");
  const shown = (coupons || []).filter((c) => !q || `${c.merchant} ${c.title} ${c.code}`.toLowerCase().includes(q.toLowerCase()));
  const has = !!coupons?.length;
  return (
    <main>
      <section className="hero compact"><h1>Coupons{coupons && !has && <> <Badge variant="soft">Soon</Badge></>}</h1>
        <p>{has ? `${coupons!.length} live coupon codes from partner stores. Copy the code, then shop through the store link so the discount applies at checkout.` : "Coupon codes are soon: no partner coupon feed is live yet, so no codes are shown rather than invented ones. Partner promos below are real offers."}</p>
        <Input className="coupon-search" type="search" placeholder="Search store, code or product promo" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Search coupons" />
      </section>
      {coupons && !has && <p className="empty">Coupon codes: <Badge variant="soft">Soon</Badge> — waiting on partner coupon feeds.</p>}
      {has && !shown.length && <p className="empty">No coupon matches “{q}”.</p>}
      <div className="grid">
        {shown.map((c, i) => (
          <Card key={i} variant="secondary">
            <Card.Header><Card.Title>{c.merchant || "Partner store"}</Card.Title></Card.Header>
            <Card.Content>
              <p>{c.title}</p>
              {c.code && <UntitledButton color="tertiary" size="sm" className="coupon-code" onPress={() => { navigator.clipboard?.writeText(c.code!); setCopied(c.code!); notify("Coupon copied"); }}>
                <Chip color="accent"><Chip.Label>{copied === c.code ? "Copied" : c.code}</Chip.Label></Chip>
              </UntitledButton>}
              {c.expires_at && <p className="muted">Valid until {c.expires_at}</p>}
              {c.terms && <p className="muted">{c.terms.length > 180 ? c.terms.slice(0, 180) + "…" : c.terms}</p>}
              {c.url && safeLinkUrl(c.url, "") && <UntitledButton color="primary" size="md" className="btn btn-primary" href={safeLinkUrl(c.url)} target="_blank" rel="sponsored nofollow noopener">Use coupon</UntitledButton>}
            </Card.Content></Card>
        ))}
      </div>
      <section><div className="sec-head"><h2>{q.trim() ? `Promos for “${q.trim()}”` : "Partner promos"}</h2></div>{promos.offers && !promos.offers.length ? <p className="empty">No real promo matches “{q}” in the catalog yet.</p> : <Grid offers={promos.offers} error={promos.error} />}</section>
    </main>
  );
}


const TRAVEL_META: Record<string, { name: string; desc: string; icon: React.ReactNode }> = {
  flights: { name: "Flights", desc: "Compare flight prices by route and date. Final price confirmed before payment.", icon: <IconPlane size={22} /> },
  hotels: { name: "Hotels", desc: "Search hotels and stays worldwide. Final price, taxes and cancellation terms shown before payment.", icon: <IconBed size={22} /> },
  cars: { name: "Car Rent", desc: "Search car rentals by pickup city. Compare insurance, mileage, deposit and fuel policy before booking.", icon: <IconCar size={22} /> },
  tours: { name: "Tours", desc: "Search tours, tickets and activities. Check meeting point, duration and cancellation terms before booking.", icon: <IconTicket size={22} /> },
};

const AIRPORTS:[string,string,string,number,number][]=[["FOR","Fortaleza","Pinto Martins",-3.78,-38.53],["GRU","São Paulo","Guarulhos",-23.44,-46.47],["CGH","São Paulo","Congonhas",-23.63,-46.66],["GIG","Rio de Janeiro","Galeão",-22.81,-43.25],["SDU","Rio de Janeiro","Santos Dumont",-22.91,-43.16],["BSB","Brasília","JK",-15.87,-47.92],["SSA","Salvador","Deputado Luís Eduardo",-12.91,-38.33],["REC","Recife","Guararapes",-8.13,-34.92],["POA","Porto Alegre","Salgado Filho",-29.99,-51.17],["CWB","Curitiba","Afonso Pena",-25.53,-49.17],["BEL","Belém","Val de Cans",-1.38,-48.48],["MAO","Manaus","Eduardo Gomes",-3.04,-60.05],["VCP","Campinas","Viracopos",-23.01,-47.13],["CNF","Belo Horizonte","Confins",-19.62,-43.97],["LIS","Lisbon","Humberto Delgado",38.77,-9.13],["OPO","Porto","Francisco Sá Carneiro",41.25,-8.68],["MAD","Madrid","Barajas",40.5,-3.57],["BCN","Barcelona","El Prat",41.3,2.08],["CDG","Paris","Charles de Gaulle",49.01,2.55],["LHR","London","Heathrow",51.47,-0.45],["AMS","Amsterdam","Schiphol",52.31,4.76],["FRA","Frankfurt","Main",50.03,8.56],["FCO","Rome","Fiumicino",41.8,12.25],["MXP","Milan","Malpensa",45.63,8.72],["JFK","New York","JFK",40.64,-73.78],["LGA","New York","LaGuardia",40.78,-73.87],["EWR","Newark","Liberty",40.69,-74.17],["MIA","Miami","Miami Intl",25.79,-80.29],["MCO","Orlando","Orlando Intl",28.55,-81.31],["LAX","Los Angeles","LAX",33.94,-118.41],["SFO","San Francisco","SFO",37.62,-122.38],["ORD","Chicago","O'Hare",41.97,-87.91],["ATL","Atlanta","Hartsfield",33.64,-84.43],["DFW","Dallas","Fort Worth",32.9,-97.04],["YYZ","Toronto","Pearson",43.68,-79.63],["YVR","Vancouver","Vancouver Intl",49.19,-123.18],["MEX","Mexico City","Benito Juárez",19.44,-99.07],["CUN","Cancún","Cancún Intl",21.04,-86.87],["BOG","Bogotá","El Dorado",4.7,-74.14],["LIM","Lima","Jorge Chávez",-12.02,-77.11],["SCL","Santiago","Arturo Merino",-33.39,-70.79],["EZE","Buenos Aires","Ezeiza",-34.82,-58.54],["MVD","Montevideo","Carrasco",-34.84,-56.03],["DXB","Dubai","Dubai Intl",25.25,55.36],["DOH","Doha","Hamad",25.27,51.61],["IST","Istanbul","Istanbul",41.28,28.75],["NRT","Tokyo","Narita",35.77,140.39],["HND","Tokyo","Haneda",35.55,139.78],["ICN","Seoul","Incheon",37.46,126.44],["SIN","Singapore","Changi",1.36,103.99],["BKK","Bangkok","Suvarnabhumi",13.69,100.75],["HKG","Hong Kong","Hong Kong Intl",22.31,113.91],["SYD","Sydney","Kingsford Smith",-33.95,151.18],["MEL","Melbourne","Melbourne",-37.67,144.84],["AKL","Auckland","Auckland",-37.01,174.79],["JNB","Johannesburg","OR Tambo",-26.14,28.24],["CAI","Cairo","Cairo Intl",30.12,31.41],["DEL","Delhi","Indira Gandhi",28.57,77.1],["BOM","Mumbai","Chhatrapati Shivaji",19.09,72.87]];
const POPULAR_DEST=["JFK","MIA","LAX","LIS","CDG","LHR","BOG","GRU"];
function ExploreFlights(){
 const qp=new URLSearchParams(location.search);const origin=(qp.get("origin")||"FOR").toUpperCase();const dep=qp.get("departure")||new Date(Date.now()+7*864e5).toISOString().slice(0,10);
 const [prices,setPrices]=useState<Record<string,number>>({});
 useEffect(()=>{let dead=false;POPULAR_DEST.filter(d=>d!==origin).slice(0,6).forEach(d=>{getJSON<{flights:FlightResult[]}>(`/api/flights/search?origin=${origin}&destination=${d}&departure=${dep}&currency=USD`).then(r=>{if(!dead&&r.flights?.length)setPrices(p=>({...p,[d]:Math.min(...r.flights.map(f=>f.price))}))}).catch(()=>{})});return()=>{dead=true}},[origin,dep]);
 return <section><div className="sec-head"><h2>Explore from {origin}</h2><Badge variant="soft">Cached prices</Badge></div>
 <Suspense fallback={<div className="explore-map" aria-busy="true"/>}><ExploreMap origin={(()=>{const a=AIRPORTS.find(x=>x[0]===origin);return a?{code:a[0],city:a[1],lat:a[3],lng:a[4],label:a[0],href:""}:null})()} pins={POPULAR_DEST.filter(d=>d!==origin).map(d=>{const a=AIRPORTS.find(x=>x[0]===d)!;return{code:d,city:a[1],lat:a[3],lng:a[4],label:prices[d]?fmtCur(prices[d],"USD"):d,href:lp(`/flights?origin=${origin}&destination=${d}&departure=${dep}`)}})}/></Suspense>
 <div className="chips">{POPULAR_DEST.filter(d=>d!==origin).map(d=>{const a=AIRPORTS.find(x=>x[0]===d)!;return <Link key={d} className="chip" href={lp(`/flights?origin=${origin}&destination=${d}&departure=${dep}`)}><Chip variant="soft" size="lg"><Chip.Label>{a[1]} {prices[d]?fmtCur(prices[d],"USD"):"· Soon"}</Chip.Label></Chip></Link>})}</div>
 <p className="fine">Pins show the cheapest cached fare found for that route and date. No pin price means no cached fare yet — nothing is invented.</p></section>;
}
function PriceDrops(){
 const [saved,setSaved]=useState<string[]>(()=>{try{return JSON.parse(localStorage.getItem("src-price-watch")||"[]")}catch{return[]}});
 const qp=new URLSearchParams(location.search);const route=qp.get("origin")&&qp.get("destination")?`${qp.get("origin")} → ${qp.get("destination")}`:"";
 const toggle=()=>{if(!route)return;const next=saved.includes(route)?saved.filter(r=>r!==route):[...saved,route];setSaved(next);try{localStorage.setItem("src-price-watch",JSON.stringify(next))}catch{}};
 return <section><div className="sec-head"><h2>Price drops</h2><Badge variant="soft">Soon</Badge></div><div className="travel-soon"><strong>Watch a route</strong><p>Drop alerts need fare history, which is still building. Save routes here and check back — no fake drops are shown.</p>{route&&<UntitledButton color="primary" size="md" className="btn btn-primary" onPress={toggle}>{saved.includes(route)?"Watching":"Watch"} {route}</UntitledButton>}{!!saved.length&&<p>Watching: {saved.join(" · ")}</p>}</div></section>;
}
function TravelForm({ type, city = "" }: { type: string; city?: string }) {
  const qp = new URLSearchParams(location.search);
  const plus = (d: number) => new Date(Date.now() + d * 864e5).toISOString().slice(0, 10);
  const today = plus(0);
  const field = "travel-field";
  if (type === "flights") return (
    <form className="travel-form" method="get" action={lp("/flights")}>
      <AirportCombo name="origin" label="From" initial={qp.get("origin") || "FOR"} airports={AIRPORTS} popular={POPULAR_DEST} geo />
      <AirportCombo name="destination" label="To" initial={qp.get("destination") || ""} airports={AIRPORTS} popular={POPULAR_DEST} />
      <TravelSelect name="trip" label="Trip" initial={qp.get("return")?"round":"oneway"} options={[["oneway","One way"],["round","Round trip"]]} />
      <Suspense fallback={<span className={field}>Dates<span className="src-cal-btn">Loading…</span></span>}><TravelCalendar startName="departure" endName="return" startLabel="Departure" endLabel="Return" initialStart={qp.get("departure") || plus(7)} initialEnd={qp.get("return")} flexName="flex" /></Suspense>
      <TravelNumber name="adults" label={<><IconUsers size={15} /> Adults</>} initial={Number(qp.get("adults") || 1)} min={1} max={9} />
      <Button type="submit" variant="primary" size="lg"><IconPlane size={17} /> Search flights</Button>
    </form>
  );
  if (type === "hotels") return (
    <form className="travel-form" method="get" action={lp("/hotels")}>
      <TravelText name="city" label={<><IconMapPin size={15} /> City or hotel</>} initial={qp.get("city") || city} placeholder="Lisbon" />
      <Suspense fallback={<span className={field}>Dates<span className="src-cal-btn">Loading…</span></span>}><TravelCalendar startName="checkin" endName="checkout" startLabel="Check-in" endLabel="Check-out" initialStart={qp.get("checkin") || plus(7)} initialEnd={qp.get("checkout") || plus(14)} /></Suspense>
      <TravelNumber name="adults" label={<><IconUsers size={15} /> Guests</>} initial={Number(qp.get("adults") || 2)} min={1} max={30} />
      <TravelNumber name="rooms" label="Rooms" initial={Number(qp.get("rooms") || 1)} min={1} max={30} />
      <TravelSelect name="stars" label="Min. stars" initial={qp.get("stars") || ""} options={[["","Any"],["3","3★ and up"],["4","4★ and up"],["5","5★ only"]]} />
      <Button type="submit" variant="primary" size="lg"><IconBed size={17} /> Search hotels</Button>
      <p className="fine"><StoreLogo merchant="Booking.com" /> Search stays on SRC; live hotel inventory is <Badge variant="soft">Soon</Badge>, so prices and star classes are confirmed on Booking.com, never invented here.</p>
    </form>
  );
  if (type === "cars") return (
    <form className="travel-form" method="get" action={lp("/cars")}>
      <TravelText name="city" label={<><IconMapPin size={15} /> Pickup city</>} initial={qp.get("city") || city} placeholder="Milan" />
      <Suspense fallback={<span className={field}>Dates<span className="src-cal-btn">Loading…</span></span>}><TravelCalendar startName="pickup" endName="dropoff" startLabel="Pickup" endLabel="Drop-off" initialStart={qp.get("pickup") || plus(7)} initialEnd={qp.get("dropoff") || plus(14)} /></Suspense>
      <Button type="submit" variant="primary" size="lg"><IconCar size={17} /> Search cars</Button>
      <p className="fine"><StoreLogo merchant="DiscoverCars" /> Results stay on SRC. DiscoverCars live API is Soon pending partner access; booking finishes there.</p>
    </form>
  );
  return (
    <form className="travel-form" method="get" action={lp("/tours")}>
      <TravelText name="city" label={<><IconMapPin size={15} /> City or activity</>} initial={qp.get("city") || city} placeholder="Rome" />
      <Button type="submit" variant="primary" size="lg"><IconTicket size={17} /> Search tours</Button>
      <p className="fine">Tours load on SRC through the GetYourGuide widget after advertising consent.</p>
    </form>
  );
}

type FlightResult = { price: number; currency: string; airline?: string; flight_number?: string; departure_at?: string; return_at?: string; transfers?: number | null; return_transfers?: number | null; duration?: number; duration_to?: number; duration_back?: number; origin: string; destination: string; origin_airport?: string; destination_airport?: string; link?: string };
const fmtDuration = (m?: number) => !m || m <= 0 ? "" : `${Math.floor(m / 60)}h${m % 60 ? ` ${String(m % 60).padStart(2, "0")}m` : ""}`;
const fmtStops = (n?: number | null) => n == null ? "" : n === 0 ? "Direct" : `${n} stop${n > 1 ? "s" : ""}`;
const dayCount = (a?: string | null, b?: string | null) => {
  if (!a || !b) return null;
  const d = Math.round((Date.parse(b + "T00:00:00Z") - Date.parse(a + "T00:00:00Z")) / 864e5);
  return isFinite(d) ? d : null;
};
function GygWidget({ city }: { city: string }) {
  const consented = useAdsConsent();
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!consented || !ref.current) return;
    ref.current.replaceChildren();
    const box = document.createElement("div");
    box.dataset.gygHref = "https://widget.getyourguide.com/default/activities.frame";
    box.dataset.gygLocaleCode = "en-US"; box.dataset.gygWidget = "activities";
    box.dataset.gygNumberOfItems = "6"; box.dataset.gygCmp = "palv";
    box.dataset.gygPartnerId = import.meta.env.VITE_GETYOURGUIDE_PARTNER_ID || ""; box.dataset.gygQ = city;
    ref.current.appendChild(box);
    const sc = document.createElement("script");
    sc.async = true; sc.defer = true;
    if (!isAllowedScriptUrl("https://widget.getyourguide.com/dist/pa.umd.production.min.js")) return;
    sc.src = "https://widget.getyourguide.com/dist/pa.umd.production.min.js";
    sc.referrerPolicy = "strict-origin-when-cross-origin";
    sc.dataset.gygPartnerId = import.meta.env.VITE_GETYOURGUIDE_PARTNER_ID || "";
    ref.current.appendChild(sc);
  }, [consented, city]);
  if (!consented) return <div className="travel-soon"><strong>Tours on SRC</strong><p>The GetYourGuide widget loads here after advertising consent. Partner picks below stay visible without it.</p><Button variant="primary" className="cky-banner-element" onPress={openConsent}>Cookie preferences</Button></div>;
  return <section><div className="sec-head"><h2>Tours in {city}</h2></div><div ref={ref} className="gyg-widget" /></section>;
}
function TravelResults({ type, city }: { type: string; city: string }) {
  const qp = new URLSearchParams(location.search);
  const qCity = qp.get("city") || city;
  const { currency } = useLocale();
  const [flights, setFlights] = useState<FlightResult[] | null>(null);
  const [flightStatus, setFlightStatus] = useState("");
  const [sort, setSort] = useState<"best" | "price" | "duration">("best"); const [stopFilter,setStopFilter]=useState<string>("any"); const [airlineFilter,setAirlineFilter]=useState<string[]>([]); const [detail,setDetail]=useState<FlightResult|null>(null); const [confirmBook,setConfirmBook]=useState<FlightResult|null>(null);
  const origin = (qp.get("origin") || "").toUpperCase(), destination = (qp.get("destination") || "").toUpperCase(), departure = qp.get("departure") || "";
  useEffect(() => {
    if (type !== "flights" || !origin || !destination || !departure) return;
    const q = new URLSearchParams(qp); q.set("currency", currency);
    getJSON<{ status: string; flights: FlightResult[] }>(`/api/flights/search?${q.toString()}`)
      .then((d) => { setFlights(d.flights || []); setFlightStatus(d.status); })
      .catch(() => { setFlights([]); setFlightStatus("soon"); });
  }, [type, origin, destination, departure, currency]);
  const goParams = new URLSearchParams(qp);
  if (type === "hotels") goParams.set("currency", currency);
  const go = `/go/travel/${type}?${goParams.toString()}`;
  if (type === "flights") {
    if (!origin || !destination || !departure) return null;
    const tripMinutes = (f: FlightResult) => (f.duration_to || f.duration || 0) + (f.return_at ? (f.duration_back || 0) : 0);
    const airlines = [...new Set((flights||[]).map(f=>f.airline).filter(Boolean))] as string[];
    const filtered = (flights||[]).filter(f=>(stopFilter==="any"||(stopFilter==="2"?(f.transfers??9)>=2:String(f.transfers??"")===stopFilter))&&(!airlineFilter.length||airlineFilter.includes(f.airline||"")));
    const score=(f:FlightResult)=>f.price/100+(tripMinutes(f)||999)/60+(f.transfers||0)*2;
    const sorted = flights ? [...filtered].sort((a, b) => sort === "price" ? a.price - b.price : sort === "duration" ? (tripMinutes(a)||Infinity)-(tripMinutes(b)||Infinity) : score(a)-score(b)) : null;
    const cheapest = flights?.length ? Math.min(...flights.map((f) => f.price)) : null;
    const fastest = flights?.length ? Math.min(...flights.map(tripMinutes).filter((m) => m > 0)) : null;
    return <section><div className="sec-head"><h2>{origin} → {destination}</h2><span className="soon-badge">Cached prices</span></div>
      {flights === null && <p className="empty" aria-busy="true">Searching cached flight prices…</p>}
      {flights !== null && !flights.length && <div className="travel-soon">
        <strong>{flightStatus === "invalid" ? "Check the route and dates" : flightStatus === "soon" ? <>Flight prices <Badge variant="soft">Soon</Badge></> : "No cached prices for this route and date"}</strong>
        <p>{flightStatus === "invalid" ? "Use two different 3-letter airport or city codes, and a return date on or after departure."
          : flightStatus === "soon" ? "The Aviasales price feed is not answering right now, so no fares are shown or invented here. The same search continues on Aviasales."
          : "Aviasales users have not found fares for this exact route and date in the last 48 hours. Try nearby dates, or continue the same search on Aviasales."}</p>
        {flightStatus !== "invalid" && <UntitledButton color="primary" size="md" className="btn btn-primary" href={go} rel="sponsored nofollow noopener">Continue on Aviasales</UntitledButton>}</div>}
      {!!sorted?.length && <>
        <div className="flight-sort" role="group" aria-label="Sort flights">
          <span>{sorted.length} cached fare{sorted.length > 1 ? "s" : ""} · {qp.get("return") ? "round trip" : "one way"} · {qp.get("adults") || 1} adult{Number(qp.get("adults") || 1) > 1 ? "s" : ""}</span>
          <ToggleButtonGroup selectionMode="single" selectedKeys={[sort]} onSelectionChange={(k) => { const v = [...k][0]; if (v) setSort(v as any); }} aria-label="Sort flights">
            <ToggleButton id="best">Best</ToggleButton><ToggleButton id="price">Cheapest</ToggleButton><ToggleButton id="duration">Fastest</ToggleButton>
          </ToggleButtonGroup>
        </div>
        <div className="flight-filters"><strong>Stops</strong><ToggleButtonGroup selectionMode="single" selectedKeys={[stopFilter]} onSelectionChange={(k)=>{const v=[...k][0]; if(v) setStopFilter(String(v));}} aria-label="Stops">{[["any","Any"],["0","Direct"],["1","1 stop"],["2","2+ stops"]].map(([v,l])=><ToggleButton key={v} id={v}>{l}</ToggleButton>)}</ToggleButtonGroup>{!!airlines.length&&<><strong>Airlines</strong><CheckboxGroup value={airlineFilter} onChange={setAirlineFilter} aria-label="Airlines">{airlines.map(a=><Checkbox key={a} value={a}><Checkbox.Control><Checkbox.Indicator /></Checkbox.Control><Checkbox.Content><AirlineLogo code={a}/> {airlineName(a)}</Checkbox.Content></Checkbox>)}</CheckboxGroup></>}</div>
        <div className="flight-grid">{sorted.map((f, i) => {
          const out = f.origin_airport || f.origin, into = f.destination_airport || f.destination;
          const mins = tripMinutes(f);
          const flightGo = f.link ? `/go/travel/flights?link=${encodeURIComponent(f.link)}` : go;
          return <Card variant="secondary" className="flight-card" key={i}><div className="flight-main">
            <strong><AirlineLogo code={f.airline}/> {out} → {into}</strong>
            {(f.price === cheapest || (fastest != null && isFinite(fastest) && mins === fastest)) && <span className="flight-tags">{f.price === cheapest && <em>Cheapest</em>}{fastest != null && isFinite(fastest) && mins === fastest && <em>Fastest</em>}</span>}
            <p>{f.departure_at?.replace("T", " ").slice(0, 16)}{f.return_at ? ` · return ${f.return_at.replace("T", " ").slice(0, 16)}` : ""}</p>
            <p>{[[airlineName(f.airline), f.flight_number].filter(Boolean).join(" "), fmtStops(f.transfers), f.return_at && f.return_transfers != null ? `return ${fmtStops(f.return_transfers).toLowerCase()}` : "", fmtDuration(f.duration_to) ? `${fmtDuration(f.duration_to)} out` : "", f.return_at && fmtDuration(f.duration_back) ? `${fmtDuration(f.duration_back)} back` : (!f.duration_to && fmtDuration(f.duration) ? fmtDuration(f.duration) : "")].filter(Boolean).join(" · ") || "Details at booking"}</p>
          </div><div className="flight-buy"><b>{fmtCur(f.price, f.currency || "USD")}</b><span className="flight-cached">cached fare</span><Button variant="secondary" onPress={()=>setDetail(f)}>Trip details</Button><Button variant="primary" onPress={()=>setConfirmBook(f)}>Book direct</Button></div></Card>;
        })}</div></>}
      {detail&&<SrcModal open onClose={()=>setDetail(null)} label="Trip details" className="trip-box"><Button isIconOnly variant="ghost" aria-label="Close" onPress={()=>setDetail(null)}>×</Button><h3>{detail.origin_airport||detail.origin} → {detail.destination_airport||detail.destination}</h3><p>{detail.departure_at?.replace("T"," ").slice(0,16)}{detail.return_at?` · return ${detail.return_at.replace("T"," ").slice(0,16)}`:""}</p><p>{[airlineName(detail.airline),detail.flight_number,fmtStops(detail.transfers),fmtDuration(detail.duration_to)].filter(Boolean).join(" · ")||"Segment details confirmed at booking"}</p><b>{fmtCur(detail.price,detail.currency||"USD")}</b><Button variant="primary" onPress={()=>{setConfirmBook(detail);setDetail(null)}}>Book direct</Button></SrcModal>}
      {confirmBook&&<SrcModal open onClose={()=>setConfirmBook(null)} label="Book direct with the partner" className="trip-box"><h3>Book direct with the partner</h3><p>We will redirect you to Aviasales to buy this fare. Final price is confirmed there before payment.</p><Button variant="secondary" onPress={()=>setConfirmBook(null)}>Cancel</Button> <UntitledButton color="primary" size="md" className="btn btn-primary" href={confirmBook.link?`/go/travel/flights?link=${encodeURIComponent(confirmBook.link)}`:go} rel="sponsored nofollow noopener">Continue</UntitledButton></SrcModal>}
      <p className="fine"><StoreLogo merchant="Aviasales" /> Cached Aviasales prices via Travelpayouts, found by Aviasales users in the last 48 hours — not live inventory. Final price confirmed before payment.</p></section>;
  }
  if (!qCity) return null;
  if (type === "tours") return <GygWidget city={qCity} />;
  const partner = type === "hotels" ? "Booking.com" : "DiscoverCars";
  const nights = type === "hotels" ? dayCount(qp.get("checkin"), qp.get("checkout")) : null;
  const rentalDays = type === "cars" ? dayCount(qp.get("pickup"), qp.get("dropoff")) : null;
  const badDates = type === "hotels" ? nights != null && nights <= 0 : rentalDays != null && rentalDays < 0;
  const summary = type === "hotels"
    ? `${qCity}${qp.get("checkin") ? ` · ${qp.get("checkin")} → ${qp.get("checkout") || ""}` : ""}${nights != null && nights > 0 ? ` · ${nights} night${nights > 1 ? "s" : ""}` : ""} · ${qp.get("adults") || 2} guests · ${qp.get("rooms") || 1} room${Number(qp.get("rooms") || 1) > 1 ? "s" : ""}${qp.get("stars") ? ` · ${qp.get("stars")}★ and up` : ""}`
    : `${qCity}${qp.get("pickup") ? ` · ${qp.get("pickup")} → ${qp.get("dropoff") || ""}` : ""}${rentalDays != null && rentalDays >= 0 ? ` · ${Math.max(rentalDays, 1)} rental day${Math.max(rentalDays, 1) > 1 ? "s" : ""}` : ""}`;
  return <section><div className="sec-head"><h2>{type === "hotels" ? "Stays" : "Cars"} in {qCity}</h2><Badge variant="soft">Soon</Badge></div>
    <div className="travel-soon"><strong>Live {type === "hotels" ? "hotel inventory" : "DiscoverCars API results"} <Badge variant="soft">Soon</Badge></strong>
    <p><StoreLogo merchant={partner} /> {summary}.</p>
    {badDates
      ? <p>{type === "hotels" ? "Check-out must be after check-in." : "Drop-off must be on or after pickup."} Fix the dates above and search again.</p>
      : <><p>{type === "hotels" ? "No approved hotel API is connected yet (the Travelpayouts hotel API closed with Hotellook), so no hotels, prices or star classes are invented here. Your city, dates, guests, rooms and star filter carry into the Booking.com search."
          : "DiscoverCars API/widget access needs partner approval, so no cars or prices are invented here. Your pickup city and dates carry into the DiscoverCars search; confirm them there before booking."} Partner picks below are real catalog offers.</p>
        <UntitledButton color="primary" size="md" className="btn btn-primary" href={go} rel="sponsored nofollow noopener">Continue on {partner}</UntitledButton></>}
    </div></section>;
}
function TravelPage({ type, city = "" }: { type: string; city?: string }) {
  const meta = lookupOwn(TRAVEL_META, type) || TRAVEL_META.flights;
  const pickCity = city || new URLSearchParams(location.search).get("city") || "";
  const offers = useOffers(`${type === "flights" ? "/api/travel?limit=12" : `/api/${type}?limit=12`}${pickCity ? `&city=${encodeURIComponent(pickCity)}` : ""}`);
  const typeOk = (o: Offer) => type === "hotels" ? o.type === "hotel" || (o.category || "").toLowerCase() === "hotels"
    : type === "cars" ? o.type === "car" || (o.category || "").toLowerCase() === "cars"
    : type === "tours" ? o.type === "tour" || (o.category || "").toLowerCase() === "tours" : o.type === "flight" || (o.category || "").toLowerCase() === "flights";
  const basePicks = offers.offers?.filter(typeOk) ?? null;
  const cityPicks = pickCity ? basePicks?.filter((o) => `${o.title} ${o.country || ""}`.toLowerCase().includes(pickCity.toLowerCase())) : null;
  const relevant = cityPicks?.length ? cityPicks : basePicks;
  const title = city ? `${meta.name} in ${city}` : meta.name;
  return (
    <main>
      <section className="hero compact">
        <Suspense fallback={null}><DotField className="dot-field" /></Suspense>
        <h1><span className="travel-ico">{meta.icon}</span>{city && <Flag place={city} />}{title}</h1>
        <p>{meta.desc}</p>
        <Suspense fallback={<div className="travel-box" aria-busy="true" />}><ShineBorder className="travel-box"><Suspense fallback={<div aria-busy="true" />}><TravelForm type={type} city={city} /></Suspense></ShineBorder></Suspense>
        <div className="chips">
          {PLACES.map((p) => <PlaceChip key={p} place={p} href={lp(`/${type}/${slugify(p)}`)} />)}
        </div>
      </section>
      <TravelResults type={type} city={city} />{type==="flights"&&<><ExploreFlights/><PriceDrops/></>}
      <Carousel title={cityPicks?.length ? `Deals in ${pickCity}` : "Partner picks"} href="/travel" offers={relevant} error={offers.error} auto />
    </main>
  );
}

function TravelHub() {
  return (
    <main>
      <section className="hero compact">
        <Suspense fallback={null}><DotField className="dot-field" /></Suspense>
        <h1>Travel, <AnimatedHighlightText>compared.</AnimatedHighlightText></h1>
        <p>Flights, hotels, cars and tours in one place. Booking and payment always happen on the brand site.</p>
      </section>
      <div className="travel-grid">
        {Object.entries(TRAVEL_META).map(([type, meta]) => (
          <Card key={type} variant="secondary" className="travel-card">
            <Card.Header><Card.Title><span className="travel-ico">{meta.icon}</span>{meta.name} {type === "tours" ? <span className="soon-badge">Live</span> : <Badge variant="soft">Soon</Badge>}</Card.Title><Card.Description>{meta.desc}{type !== "tours" ? " Live feed Soon, no prices invented here." : " Real tours from GetYourGuide below."}</Card.Description></Card.Header>
            <Card.Footer><Suspense fallback={<Link href={lp(`/${type}`)} className="magnet-btn">Search {meta.name.toLowerCase()}</Link>}><MagnetButton href={lp(`/${type}`)} className="magnet-btn">Search {meta.name.toLowerCase()} <IconArrowRight size={16} /></MagnetButton></Suspense></Card.Footer>
          </Card>
        ))}
      </div>
      <section>
        <div className="sec-head"><h2>Trending places</h2></div>
        <div className="chips">{PLACES.map((p) => <PlaceChip key={p} place={p} href={lp(`/tours/${slugify(p)}`)} />)}</div>
      </section>
      <ExploreFlights/><PriceDrops/><GygWidget city="Rome" />
    </main>
  );
}

const USD_RATES: Record<string, number> = { USD: 1, BRL: 0.18, EUR: 1.08, GBP: 1.27, CAD: 0.72, AUD: 0.65, MXN: 0.055, INR: 0.012, JPY: 0.0065, CNY: 0.14, KRW: 0.00072, CHF: 1.13 };
function usdApprox(o: Offer): number { return (o.price ?? Infinity) * (lookupOwn(USD_RATES, validCurrency(o.currency)) ?? 1); }


// Vidstack player, one native layer only. VAST/IMA pre-roll was
// cancelled (2026-12-24) and its overlay could block playback, so the
// product video plays directly. HLS first; on error, fall back once
// to the original store mp4 when the feed provided one.
type VidstackMod = typeof import("@vidstack/react") & typeof import("@vidstack/react/player/layouts/default");
function OfferVideo({ src, fallback, poster, title, autoStart = false }: { src: string; fallback?: string; poster: string; title: string; autoStart?: boolean }) {
  const wrapRef = useRef<HTMLDivElement>(null);
  const [vs, setVs] = useState<VidstackMod | null>(null);
  const [started, setStarted] = useState(autoStart);
  const [muted, setMuted] = useState(false);
  const [currentSrc, setCurrentSrc] = useState(src);
  const [failed, setFailed] = useState(false);
  const loadRef = useRef<Promise<VidstackMod> | null>(null);
  const loadVs = () => {
    if (!loadRef.current) {
      loadRef.current = Promise.all([
        import("@vidstack/react"),
        import("@vidstack/react/player/layouts/default"),
        // @ts-expect-error CSS side-effect imports have no types
        import("@vidstack/react/player/styles/default/theme.css"),
        // @ts-expect-error CSS side-effect imports have no types
        import("@vidstack/react/player/styles/default/layouts/video.css"),
      ]).then(([mod, layout]) => ({ ...mod, ...layout }));
    }
    return loadRef.current;
  };
  useEffect(() => {
    if (!started) return;
    let live = true;
    loadVs().then((mod) => { if (live) setVs(mod); }).catch(() => { if (live) { setStarted(false); setFailed(true); } });
    return () => { live = false; };
  }, [started]);
  useEffect(() => {
    if (!vs || !started || !wrapRef.current) return;
    let done = false;
    const tryPlay = () => {
      if (done) return;
      const video = wrapRef.current?.querySelector("video");
      if (!video) return;
      done = true;
      video.play().catch(() => {
        video.muted = true;
        setMuted(true);
        video.play().catch(() => {});
      });
    };
    tryPlay();
    const observer = new MutationObserver(tryPlay);
    observer.observe(wrapRef.current, { childList: true, subtree: true });
    const timer = window.setTimeout(() => observer.disconnect(), 8000);
    return () => { observer.disconnect(); window.clearTimeout(timer); };
  }, [vs, started, currentSrc]);
  useEffect(() => {
    if (!vs || !wrapRef.current) return;
    let video: HTMLVideoElement | null = null;
    const sync = () => { if (video) setMuted(video.muted || video.volume === 0); };
    const attach = () => {
      const next = wrapRef.current?.querySelector("video") || null;
      if (next === video) return;
      video?.removeEventListener("volumechange", sync);
      video = next;
      video?.addEventListener("volumechange", sync);
      sync();
    };
    attach();
    const observer = new MutationObserver(attach);
    observer.observe(wrapRef.current, { childList: true, subtree: true });
    return () => { observer.disconnect(); video?.removeEventListener("volumechange", sync); };
  }, [vs]);
  const toggleMute = () => {
    const video = wrapRef.current?.querySelector("video");
    if (!video) return;
    video.muted = !(video.muted || video.volume === 0);
    if (!video.muted && video.volume === 0) video.volume = 1;
    setMuted(video.muted);
  };
  const onError = () => {
    const fb = fallback ? safeMediaUrl(fallback) : "";
    if (fb && fb !== currentSrc) { setCurrentSrc(fb); return; }
    setFailed(true);
  };
  return (
    <div className="offer-video" ref={wrapRef}>
      {vs && !failed ? (
        <vs.MediaPlayer key={currentSrc} className="palv-player" src={safeMediaUrl(currentSrc)} poster={safeImageUrl(poster)} playsInline autoPlay preload="auto" aspectRatio="16/9" onError={onError} aria-label={`${title} — product video from the store feed`}>
          <vs.MediaProvider>
            <vs.Poster className="vds-poster" src={safeImageUrl(poster)} alt="" />
          </vs.MediaProvider>
          <vs.DefaultVideoLayout icons={vs.defaultLayoutIcons} slots={{
            title: null, chapterTitle: null, googleCastButton: null, airPlayButton: null, pipButton: null,
            smallLayout: { title: null, chapterTitle: null, googleCastButton: null, airPlayButton: null, pipButton: null },
            largeLayout: { title: null, chapterTitle: null, googleCastButton: null, airPlayButton: null, pipButton: null },
          }} />
        </vs.MediaPlayer>
      ) : null}
      {vs && !failed ? (
        <ToggleButton isSelected={muted} className="offer-video-mute" onPress={toggleMute} aria-label={muted ? "Unmute video" : "Mute video"}>
          {muted ? (
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4Z" fill="currentColor"/><path d="m16 9 5 6m0-6-5 6" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"/></svg>
          ) : (
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4Z" fill="currentColor"/><path d="M16 9.5a4 4 0 0 1 0 5m2.5-7.5a7.5 7.5 0 0 1 0 10" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"/></svg>
          )}
        </ToggleButton>
      ) : (
        <Button variant="ghost" className="offer-video-facade" onPress={() => { setFailed(false); setStarted(true); }} onHoverStart={() => { loadVs().catch(() => {}); }} onFocus={() => { loadVs().catch(() => {}); }} aria-label={`Play product video: ${title}`}>
          <img className="offer-video-poster" src={webpImageUrl(poster, 720, 720)} alt="" width="480" height="480" loading="lazy" decoding="async" referrerPolicy="no-referrer" onError={onImgError} />
          <span className="offer-video-play" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z" /></svg></span>
          {failed && <span className="offer-video-retry">Video unavailable — tap to retry</span>}
        </Button>
      )}
    </div>
  );
}


// FLOATING Whop checkout over the Selected product page.
// The buy button opens a modal window (overlay, centered card, close, Esc,
// click outside, background scroll locked); the dynamic session is created
// on click and the form mounts inside the modal via the official @whop/elements-react.
function SrcCheckoutEmbed({ offer, openSignal }: { offer: Offer; openSignal: number }) {
  const [state, setState] = useState<"idle" | "loading" | "soon" | "ready">("idle");
  const [open, setOpen] = useState(false);
  const [session, setSession] = useState<string>("");
  const startedRef = useRef(false);
  const start = () => {
    setOpen(true);
    if (startedRef.current) return;
    startedRef.current = true;
    setState("loading");
    // Cap before the embed: "Encrypting your session" screen + visible Cap;
    // the session is fetched in parallel, but checkout only opens after the gate.
    Promise.all([
      encryptSessionGate().catch(() => ""),
      getJSON<{ plan_id?: string; session_id?: string; soon?: boolean }>(`/api/checkout-session?id=${offer.id}`),
    ])
      .then(([, d]) => {
        if (!d.session_id) { setState("soon"); return; }
        setSession(d.session_id);
        setState("ready");
      })
      .catch(() => setState("soon"));
  };
  useEffect(() => { if (openSignal > 0) start(); /* eslint-disable-next-line */ }, [openSignal]);
  useEffect(() => {
    if (new URLSearchParams(location.search).get("buy") === "1") start();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  useEffect(() => {
    if (!open) return;
    const prev = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setOpen(false); };
    document.addEventListener("keydown", onKey);
    return () => { document.body.style.overflow = prev; document.removeEventListener("keydown", onKey); };
  }, [open ]);
  if (state === "idle" && !open) return null;
  return (
    <SrcModal open={open} onClose={() => setOpen(false)} label={LANG === "pt" ? "Checkout SRC" : "SRC checkout"} className="src-checkout-modal">
        <Button isIconOnly variant="ghost" className="src-checkout-close" aria-label={LANG === "pt" ? "Fechar" : "Close"} onPress={() => setOpen(false)}>×</Button>
        <h2>{LANG === "pt" ? "Finalizar compra" : "Complete your purchase"}</h2>
        {state === "loading" && <p className="empty"><Spinner size="sm" /> {LANG === "pt" ? "Abrindo checkout seguro..." : "Opening secure checkout..."}</p>}
        {state === "soon" && <p className="empty">{LANG === "pt" ? "Checkout direto dos produtos selecionados SRC abrindo em breve. Volte daqui a pouco." : "Direct checkout for SRC Selected products is opening soon. Please check back shortly."}</p>}
        {state === "ready" && session && (
          <div className="src-checkout-host">
            <Suspense fallback={<p className="empty">{LANG === "pt" ? "Abrindo checkout seguro..." : "Opening secure checkout..."}</p>}>
              <SrcWhopCheckout checkoutConfiguration={session} offerId={offer.id} />
            </Suspense>
          </div>
        )}
        <p className="src-checkout-meta">{LANG === "pt" ? "Pagamento processado com segurança nesta janela. Envio dos Estados Unidos com rastreio, suporte SRC." : "Payment is processed securely in this window. Ships from the United States with tracking, SRC support."} <Link href={lp("/shipping")}>{LANG === "pt" ? "Envio" : "Shipping"}</Link> · <Link href={lp("/refunds")}>{LANG === "pt" ? "Reembolso" : "Refunds"}</Link> · <Link href={lp("/warranty")}>{LANG === "pt" ? "Garantia" : "Warranty"}</Link></p>
    </SrcModal>
  );
}

function OfferPage({ id }: { id: string }) {
  const { money, oldMoney, original } = useMoney();
  const { country } = useLocale();
  const [offer, setOffer] = useState<Offer | null>(null);
  const sim = usePagedOffers(`/api/offer/${id}/similar?ship_country=${country}`, { pageSize: 12 });
  const [extraSimilar, setExtraSimilar] = useState<Offer[]>([]);
  const [extraBusy, setExtraBusy] = useState(false);
  const similarSentinelRef = useRef<HTMLDivElement>(null);
  const similar = [...(sim.offers || []), ...extraSimilar].filter((o,i,a)=>a.findIndex(x=>x.id===o.id)===i && (!o.country || o.country==="global" || o.country.toUpperCase()===country.toUpperCase() || (o.ship_country||"").toUpperCase()===country.toUpperCase()));
  // Similar ran out: the button stays and pulls other real products; an odd
  // grid is completed with 1 recommended item so as not to leave a gap.
  const loadExtraSimilar = async (count: number) => {
    if (extraBusy) return; setExtraBusy(true);
    try {
      const seen = new Set(similar.map((o) => o.id)); seen.add(Number(id));
      const d = await getJSON<{ offers: Offer[] }>(`/api/recommendations?limit=${count + 8}&offset=${extraSimilar.length}&ship_country=${country}`, personalizationHeaders());
      const fresh = (d.offers || []).filter((o) => !seen.has(o.id)).slice(0, count);
      if (fresh.length) setExtraSimilar((prev) => [...prev, ...fresh]);
    } catch {}
    setExtraBusy(false);
  };
  useEffect(() => {
    if ((sim.error || (sim.offers && !sim.hasMore)) && similar.length === 0) loadExtraSimilar(12);
    else if (sim.offers && !sim.hasMore && similar.length % 2 === 1) loadExtraSimilar(1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sim.offers, sim.hasMore, sim.error, extraSimilar.length]);
  // Similar items also only on click (no infinite scroll).
  const sameProduct = ((sim.extra?.same_product as Offer[] | undefined) || []).filter((s) => s.id !== Number(id));
  const [error, setError] = useState(false);
  const [imgIdx, setImgIdx] = useState(0);
  const [viewer, setViewer] = useState(false);
  const [zoom, setZoom] = useState(false);
  const [descOpen, setDescOpen] = useState(true);
  const [sameOpen, setSameOpen] = useState(true);
  const [footerVisible, setFooterVisible] = useState(false);
  const [mainBuyVisible, setMainBuyVisible] = useState(false);
  const [buySignal, setBuySignal] = useState(0);
  const galleryRef = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const el = document.querySelector(".offer-layout .buy-btn");
    if (!el) return;
    const io = new IntersectionObserver((es) => setMainBuyVisible(es.some((e) => e.isIntersecting)), { threshold: 0.1 });
    io.observe(el);
    return () => io.disconnect();
  }, [offer?.id]);
  useEffect(() => {
    const f = document.querySelector("footer");
    if (!f) return;
    const io = new IntersectionObserver((es) => setFooterVisible(es.some((e) => e.isIntersecting)), { threshold: 0.02 });
    io.observe(f);
    return () => io.disconnect();
  }, []);
  useEffect(() => {
    if (!viewer) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setViewer(false);
      if (e.key === "ArrowRight") setImgIdx((i) => i + 1);
      if (e.key === "ArrowLeft") setImgIdx((i) => i - 1);
    };
    addEventListener("keydown", onKey);
    document.body.style.overflow = "hidden";
    return () => { removeEventListener("keydown", onKey); document.body.style.overflow = ""; };
  }, [viewer]);
  useEffect(() => {
    let live = true;
    getJSON<{ offer: Offer }>(`/api/offer/${id}`)
      .then((d) => { if (!live) return; setOffer(d.offer); rememberInterest(d.offer); trackEvent("view", { offer_id: d.offer.id }); matomoOfferView(d.offer); dataLayerEvent("view_item", { offer_id: d.offer.id, merchant: d.offer.merchant, price: d.offer.price, currency: d.offer.currency }); liveView(d.offer.id); whopOnce("view-" + d.offer.id, "view_content", { value: d.offer.price ?? undefined, currency: d.offer.currency, event_id: "view-" + d.offer.id }); })
      .catch(() => live && setError(true));
    return () => { live = false; };
  }, [id]);
  if (error) return <main><p className="empty">{tr("offerGone")} <Link href={lp("/")}>{tr("hot")}</Link></p></main>;
  if (!offer) return <main><div className="offer-layout" aria-busy="true"><Skeleton className="skel-hero" /><div><Skeleton className="skel-line" /><Skeleton className="skel-line short" /></div></div></main>;
  const gallery = dedupeImages([offer.image, ...(offer.images || [])]);
  const specs = Object.entries(offer.specs || {}).filter(([k, v]) => v && !/shop ?id|store id|seller id|product id|sku id|^categor/i.test(k));
  return (
    <main>
      <div className="offer-layout">
        <div>
          {safeMediaUrl(offer.video_hls || offer.video || "") && (
            <Backlight poster={webpImageUrl(gallery[0] || "", 360, 360)} blur={30} className="offer-video-backlight">
              <OfferVideo src={safeMediaUrl(offer.video_hls || offer.video || "")} fallback={offer.video || ""} poster={gallery[0] || ""} title={offer.title} />
            </Backlight>
          )}
          <Card variant="secondary" className="offer-hero">
            <div className="offer-gallery" ref={galleryRef} onScroll={(e) => {
              const el = e.currentTarget;
              setImgIdx(Math.round(el.scrollLeft / Math.max(1, el.clientWidth)));
            }}>
              {gallery.map((src, i) => (
                <Button key={i} variant="ghost" className="offer-hero-btn swipe-slide" aria-label={`View photo ${i + 1} fullscreen`} onPress={() => { setImgIdx(i); setZoom(false); setViewer(true); }}>
                  <Lens zoomFactor={1.6} lensSize={180} ariaLabel={`Zoom photo ${i + 1}`}>
                    <img src={webpImageUrl(src, 900, 900)} srcSet={webpSrcSet(src, [360, 540, 720, 900])} sizes="(max-width: 900px) 100vw, 560px" alt={`${offer.title} — product photo ${i + 1} from ${offer.merchant}`} width="900" height="900" loading={i === 0 ? "eager" : "lazy"} fetchPriority={i === 0 ? "high" : "auto"} decoding="async" referrerPolicy="no-referrer" onError={onImgError} />
                  </Lens>
                </Button>
              ))}
            </div>
            {gallery.length > 1 && <><Button isIconOnly variant="ghost" className="gallery-arrow left" aria-label="Previous photo" onPress={()=>{const n=(imgIdx-1+gallery.length)%gallery.length; setImgIdx(n); galleryRef.current?.scrollTo({left:n*galleryRef.current.clientWidth,behavior:"smooth"});}}><IconChevronLeft size={24}/></Button><Button isIconOnly variant="ghost" className="gallery-arrow right" aria-label="Next photo" onPress={()=>{const n=(imgIdx+1)%gallery.length; setImgIdx(n); galleryRef.current?.scrollTo({left:n*galleryRef.current.clientWidth,behavior:"smooth"});}}><IconChevronRight size={24}/></Button></>}
            {gallery.length > 1 && <span className="swipe-dots gallery-dots" aria-hidden="true">{gallery.map((_, i) => <i key={i} className={i === imgIdx ? "on" : ""} />)}</span>}
            <span className="zoom-hint"><IconZoomIn size={16} /> {Math.min(imgIdx + 1, gallery.length)}/{gallery.length}</span>
          </Card>
          {gallery.length > 1 && (
            <ScrollShadow orientation="horizontal" className="offer-thumbs" aria-label="Product photos">
              {gallery.map((src, i) => (
                <Button key={i} variant="ghost" className={i === imgIdx ? "thumb on" : "thumb"} aria-label={`Photo ${i + 1} of ${gallery.length}`} onPress={() => { setImgIdx(i); galleryRef.current?.scrollTo({ left: i * galleryRef.current.clientWidth, behavior: "smooth" }); }}>
                  <img src={webpImageUrl(src, 192, 192)} alt="" loading="lazy" width="96" height="96" referrerPolicy="no-referrer" onError={onImgError} />
                </Button>
              ))}
            </ScrollShadow>
          )}
        </div>
        <div>
          <SrcCrumbs items={[{ label: "SRC", href: lp("/") }, ...(offer.category ? [{ label: shortCat(offer.category, offer.title), href: lp(`/deals/${storeSlug(shortCat(offer.category, offer.title))}`) }] : []), { label: offer.merchant }]} /><div className="offer-sub"><Link className="offer-store-link" href={lp(`/stores/${storeSlug(offer.merchant)}`)} aria-label={`${offer.merchant} deals on src.promo`}><StoreLogo merchant={offer.merchant} big full /></Link>{isSrcStore(offer) && <Badge color="warning" variant="soft" className="src-store-badge inline selected-badge"><AuroraText colors={["#d4af37", "#f5d67b", "#1677ff", "#d4af37"]} speed={0.5}>{selectedLabel()}</AuroraText></Badge>}{offer.category ? <> · <Link className="offer-cat-link" href={lp(`/deals/${storeSlug(shortCat(offer.category, offer.title))}`)}>{shortCat(offer.category, offer.title)}</Link></> : null}</div>
          <h1 className="offer-h1">{offer.title}</h1>
          {(offer.price_signal?.label || offer.discount_percent > 0) && (
            <div className="offer-off-line">
              {offer.price_signal?.label
                ? <UntitledBadge color="success" size="md" className="off real-off">{offer.price_signal.label.replace(" (palv history)", "")}</UntitledBadge>
                : <UntitledBadge color="success" size="md" className="off store-off">-{offer.discount_percent}%</UntitledBadge>}
            </div>
          )}
          <div className="offer-price-line">
            <span className="price" style={{ fontSize: 30 }}>{money(offer)}</span>
            {offer.old_price != null && offer.discount_percent > 0 && <span className="old-price">{oldMoney(offer)}</span>}
          </div>
          {sameProduct.length > 0 ? (
            <>
              <UntitledButton color="primary" size="lg" className={`buy-btn${sameProduct.every((x) => usdApprox(offer) <= usdApprox(x)) ? " best-deal" : ""}`} aria-expanded={sameOpen} aria-controls="deal-options" onPress={() => setSameOpen(!sameOpen)}>
                <span className="buy-main">{isSrcStore(offer) ? (LANG === "pt" ? "Comprar na SRC" : "Buy at SRC") : tr("viewDeal")}</span>
                <span className="buy-price">{money(offer)}</span>
                <IconChevronRight size={18} className={sameOpen ? "rot90" : ""} />
              </UntitledButton>
              {sameOpen && (
                <div className="deal-options desc-in" id="deal-options">
                  <p className="deal-options-head">{sameProduct.some((s) => s.merchant !== offer.merchant) ? tr("sameProduct") : tr("moreForProduct")} (<NumberTicker value={sameProduct.length + 1} locale={lookupOwn(LOCALES, LANG) || "en-US"} />) · {[...sameProduct, offer].some(isSrcStore) ? (LANG === "pt" ? "Loja SRC primeiro, parceiros na comparação" : "SRC Store first, partners for comparison") : tr("cheapestFirst")}</p>
                  {[...sameProduct, offer].sort((a, b) => (Number(isSrcStore(b)) - Number(isSrcStore(a))) || (usdApprox(a) - usdApprox(b))).map((s, i) => (
                    <Link key={s.id} className={`same-row${isSrcStore(s) ? " src-store-row" : ""}${i === 0 ? " best-deal" : ""}${s.id === offer.id ? " current" : ""}`} href={isSrcStore(s) ? "#src-checkout" : safeLinkUrl(s.go_url)} rel={isSrcStore(s) ? "noopener" : "sponsored nofollow noopener"} onPress={() => { whopTrack("initiate_checkout", { value: s.price ?? undefined, currency: s.currency, event_id: "buy-" + s.id + "-" + Date.now() }); whopTrack("outbound_click", { offer_id: s.id, merchant: s.merchant }); if (isSrcStore(s)) setBuySignal((n) => n + 1); }}>
                      <img src={webpImageUrl(s.image, 104, 104)} alt="" loading="lazy" width="52" height="52" referrerPolicy="no-referrer" onError={onImgError} />
                      <span className="same-main"><StoreLogo merchant={s.merchant} full />
                        <span className="same-title">{s.title}</span><small className="same-meta">{[s.ship_country || s.country, s.orders != null ? `${fmtOrders(s.orders)} ${tr("orders")}` : null].filter(Boolean).join(" · ")}</small></span>
                      <span className={i === 0 ? "same-price best" : "same-price"}>{money(s)}
                        {i === 0 && <small className="best-tag">{tr("bestPrice")}</small>}
                        {s.discount_percent > 0 && <small>-{s.discount_percent}%</small>}
                        <small>{s.id === offer.id ? tr("thisOffer") + " · " : ""}{tr("viewDeal")} →</small></span>
                    </Link>
                  ))}
                </div>
              )}
            </>
          ) : (
            <RainbowButton className="buy-btn best-deal" href={isSrcStore(offer) ? "#src-checkout" : safeLinkUrl(offer.go_url)} rel={isSrcStore(offer) ? "noopener" : "sponsored nofollow noopener"} onClick={() => { whopTrack("initiate_checkout", { value: offer.price ?? undefined, currency: offer.currency, event_id: "buy-" + offer.id + "-" + Date.now() }); whopTrack("outbound_click", { offer_id: offer.id, merchant: offer.merchant }); if (isSrcStore(offer)) setBuySignal((n) => n + 1); }}>
              <span className="buy-main">{isSrcStore(offer) ? (LANG === "pt" ? "Comprar na SRC" : "Buy at SRC") : tr("viewDeal")}</span>
              <span className="buy-price">{money(offer)}</span>
            </RainbowButton>
          )}
          <ul className="offer-facts">
            <li><span>{tr("store")}</span><strong><Link href={lp(`/stores/${storeSlug(offer.merchant)}`)} aria-label={offer.merchant}><StoreLogo merchant={offer.merchant} full /></Link></strong></li>
            {offer.category && <li><span>{tr("category")}</span><strong><Link href={lp(`/deals/${storeSlug(shortCat(offer.category, offer.title))}`)}>{shortCat(offer.category, offer.title)}</Link></strong></li>}
            {offer.orders != null && <li><span>{tr("orders")}</span><strong><NumberTicker value={offer.orders} locale={lookupOwn(LOCALES, LANG) || "en-US"} />{offer.trending_orders && <> · <span className="trending-fire"><IconFlame size={12} /> {tr("trending")}</span></>}</strong></li>}
          </ul>
          {isSrcStore(offer) && <div id="src-checkout"><SrcCheckoutEmbed offer={offer} openSignal={buySignal} /></div>}
          {offer.description && (
            <section className="offer-desc">
              <SrcAccordion items={[{ id: "about", title: tr("aboutProduct"), body: <div className="desc-body">{offer.description.split(/\n+/).filter(Boolean).slice(0, 4).map((para, i) => <p key={i}>{para}</p>)}</div> }]} />
            </section>
          )}
          {specs.length > 0 && (
            <section className="offer-specs">
              <SrcAccordion items={[{ id: "specs", title: tr("specifications"), body: <dl>{specs.map(([k, v]) => <div key={k}><dt>{k}</dt><dd>{v}</dd></div>)}</dl> }]} />
            </section>
          )}
        </div>
      </div>
      {(
        <section className="similar-sec"><div className="sec-head"><h2>{tr("similar")}</h2></div>
          <Grid offers={similar.length ? similar : null} error={false} />
          <div className="load-more"><div ref={sim.sentinelRef} aria-hidden="true" /><div ref={similarSentinelRef} aria-hidden="true" />
            <Button variant="secondary" size="lg" isDisabled={sim.loadingMore || extraBusy} onPress={() => sim.hasMore ? sim.loadMore() : loadExtraSimilar(12)}>
              {sim.loadingMore || extraBusy ? tr("loading") : tr("loadMoreOffers")}
            </Button></div>
        </section>
      )}
      <div className={`buy-sticky${footerVisible || mainBuyVisible ? " hidden" : ""}`} aria-hidden={footerVisible || mainBuyVisible || undefined}>
        <span className="buy-sticky-price">{money(offer)}{offer.old_price != null && offer.discount_percent > 0 && <small>{oldMoney(offer)} · -{offer.discount_percent}%</small>}</span>
        <RainbowButton className="buy-btn compact" href={isSrcStore(offer) ? "#src-checkout" : safeLinkUrl(offer.go_url)} rel={isSrcStore(offer) ? "noopener" : "sponsored nofollow noopener"} onClick={() => { if (isSrcStore(offer)) setBuySignal((n) => n + 1); whopTrack("initiate_checkout", { value: offer.price ?? undefined, currency: offer.currency, event_id: "buy-" + offer.id + "-" + Date.now() }); whopTrack("outbound_click", { offer_id: offer.id, merchant: offer.merchant }); }}><span className="buy-main">{isSrcStore(offer) ? (LANG === "pt" ? "Comprar na SRC" : "Buy at SRC") : tr("viewDeal")}</span></RainbowButton>
      </div>
      {viewer && (
        <SrcModal open onClose={() => setViewer(false)} label="Product photos" className="viewer viewer-in">
          <Button isIconOnly variant="ghost" className="viewer-close" aria-label="Close photos" onPress={() => setViewer(false)}><IconX size={22} /></Button>
          <span className="viewer-count">{(((imgIdx % gallery.length) + gallery.length) % gallery.length) + 1} / {gallery.length}</span>
          {gallery.length > 1 && <Button isIconOnly variant="ghost" className="viewer-arrow left" aria-label="Previous photo" onPress={() => { setZoom(false); setImgIdx(imgIdx - 1); }}><IconChevronLeft size={26} /></Button>}
          <img key={((imgIdx % gallery.length) + gallery.length) % gallery.length}
            src={webpImageUrl(gallery[((imgIdx % gallery.length) + gallery.length) % gallery.length], 1200, 1200)} width="1200" height="1200" decoding="async" referrerPolicy="no-referrer"
            alt={`${offer.title} — product photo from ${offer.merchant}`}
            onTouchStart={(e) => { (e.currentTarget as any)._sx = e.touches[0].clientX; }}
            onTouchEnd={(e) => { const dx = e.changedTouches[0].clientX - ((e.currentTarget as any)._sx || 0); if (!zoom && dx < -60) setImgIdx(imgIdx + 1); else if (!zoom && dx > 60) setImgIdx(imgIdx - 1); }}
            onDoubleClick={() => setZoom(!zoom)}
            style={{ touchAction: zoom ? "pan-x pan-y pinch-zoom" : "pan-y", transform: zoom ? "scale(2)" : "scale(1)", transition: "transform .25s ease" }} />
          {gallery.length > 1 && <Button isIconOnly variant="ghost" className="viewer-arrow right" aria-label="Next photo" onPress={() => { setZoom(false); setImgIdx(imgIdx + 1); }}><IconChevronRight size={26} /></Button>}
          <span className="viewer-hint">Swipe · double-tap to zoom</span>
        </SrcModal>
      )}
    </main>
  );
}


function AccountPage() {
  const [state, setState] = useState<"loading" | "out" | "in" | "error">("loading");
  const [data, setData] = useState<any>(null);
  const [tab, setTab] = useState<"favorites"|"orders"|"tracking"|"reviews"|"support">("favorites");
  const signInRef = useRef<HTMLDivElement>(null);
  const [profile, setProfile] = useState<any>(() => cachedProfile());
  const load = async () => {
    try {
      const clerk = await loadClerk();
      if (!clerk.user) { cacheProfile(null); setProfile(null); setState("out"); return; }
      cacheProfile(clerk.user); setProfile(cachedProfile());
      try { const created = clerk.user.createdAt ? new Date(clerk.user.createdAt).getTime() : 0; const key = "whop-reg:" + clerk.user.id; if (created && Date.now() - created < 10 * 60 * 1000 && !localStorage.getItem(key)) { localStorage.setItem(key, "1"); whopTrack("complete_registration", { event_id: "reg-" + created }); } } catch {}
      // Show the account shell with real profile data right away; the
      // catalog data fills in when /api/account answers (10s timeout in
      // accountFetch), instead of hanging on a loading ellipsis.
      setData((prev: any) => prev || { favorites: [], alerts: [] }); setState("in");
      try {
        const d = await accountFetch("/api/account");
        setData(d);
        cacheFavs((d.favorites || []).map((f: Offer) => f.id));
      } catch { /* keep profile + empty lists; retry button stays below */ }
    } catch { setState(profile ? "in" : "error"); if (profile) setData((prev: any) => prev || { favorites: [], alerts: [] }); }
  };
  useEffect(() => { load(); }, []);
  // Mount the embedded sign-in only after React has rendered its div;
  // the old requestAnimationFrame could fire before the ref existed.
  useEffect(() => {
    if (state !== "out" || !signInRef.current) return;
    let node = signInRef.current;
    let cancelled = false;
    loadClerk()
      .then(async (clerk) => { await capHeaders("signin"); if (!cancelled && node.isConnected) clerk.mountSignIn(node, { fallbackRedirectUrl: location.href }); })
      .catch(() => { if (!cancelled) setState("error"); });
    return () => {
      cancelled = true;
      try { window.Clerk?.unmountSignIn?.(node); } catch {}
    };
  }, [state]);
  const alertIds = new Set<number>((data?.alerts || []).map((a: any) => a.offer_id));
  const toggleAlert = async (id: number) => {
    try { const wasOn = alertIds.has(id); await accountFetch("/api/account/alert", { method: "POST", headers: await capHeaders("price_alert"), body: JSON.stringify({ offer_id: id }) }); matomoEvent("Offer", wasOn ? "price_alert_off" : "price_alert_on", String(id)); if (!wasOn) { whopTrack("lead", { event_id: "alert-" + id + "-" + Date.now() }); whopTrack("price_alert_on", { offer_id: id }); } load(); } catch {}
  };
  const signOut = async () => { const clerk = await loadClerk(); await clerk.signOut(); cacheFavs([]); cacheProfile(null); location.href = lp("/"); };
  const manage = async () => { const clerk = await loadClerk(); clerk.openUserProfile(); };
  return (
    <main>
      <section className="hero compact"><h1>{LANG === "pt" ? "Sua conta" : "Your account"}</h1>
        <p className="hero-sub">{LANG === "pt" ? "Favoritos, pedidos, rastreamento e avaliações." : "Favorites, orders, tracking and reviews."}</p></section>
      {state === "loading" && <div className="account-skeleton" aria-busy="true"><Skeleton className="sk-avatar"/><Skeleton className="sk-line"/><Skeleton className="sk-line short"/></div>}
      {state === "error" && (
        <p className="empty">
          Could not load your account right now.{" "}
          <Button variant="secondary" className="alert-btn" onPress={() => { setState("loading"); load(); }}>
            {LANG === "pt" ? "Tentar de novo" : "Try again"}
          </Button>
        </p>
      )}
      {state === "out" && <div className="account-signin" ref={signInRef} />}
      {state === "in" && data && (
        <>
          {profile && <div className="account-profile">
            {profile.imageUrl
              ? <img className="account-avatar" src={profile.imageUrl} alt="" width="56" height="56" referrerPolicy="no-referrer" onError={(e)=>{(e.currentTarget.style.display="none");}} />
              : <span className="account-avatar avatar-initials big" aria-hidden="true">{(profile.name||"?").trim().split(/\s+/).map((w:string)=>w[0]).slice(0,2).join("").toUpperCase()}</span>}
            <div><strong>{profile.name}</strong>{profile.email && <span>{profile.email}</span>}</div>
          </div>}
          <Tabs className="account-tabs" selectedKey={tab} onSelectionChange={(k) => setTab(String(k) as typeof tab)} aria-label={LANG === "pt" ? "Conta" : "Account"}>
            <Tabs.ListContainer><Tabs.List>
              {([["favorites",LANG==="pt"?"Favoritos":"Favorites"],["orders",LANG==="pt"?"Produtos comprados":"Purchased products"],["tracking",LANG==="pt"?"Rastreamento":"Tracking"],["reviews",LANG==="pt"?"Avaliações":"Reviews"],["support",LANG==="pt"?"Suporte":"Support"]] as const).map(([id,label])=>(
                <Tabs.Tab key={id} id={id} className="account-tab">{label}<Tabs.Indicator /></Tabs.Tab>
              ))}
            </Tabs.List></Tabs.ListContainer>
          </Tabs>
          {tab==="favorites" && <section>
            <div className="sec-head"><h2>{LANG === "pt" ? "Favoritos" : "Favorites"}</h2></div>
            {data.favorites?.length ? (
              <div className="grid">{data.favorites.map((o: Offer) => (
                <div key={o.id} className="account-fav">
                  <OfferCard o={o} />
                  <ToggleButton isSelected={alertIds.has(o.id)} className={`alert-btn${alertIds.has(o.id) ? " on" : ""}`} onPress={() => toggleAlert(o.id)}>
                    {alertIds.has(o.id) ? (LANG === "pt" ? "Alerta de preço ligado" : "Price alert on") : (LANG === "pt" ? "Alertar se baixar" : "Alert me if it drops")}
                  </ToggleButton>
                </div>
              ))}</div>
            ) : <p className="empty">{LANG === "pt" ? "Nenhum favorito ainda. Toque no coração de uma oferta para salvar." : "No favorites yet. Tap the heart on any offer to save it."}</p>}
          </section>}
          {tab==="orders" && <section><div className="sec-head"><h2>{LANG==="pt"?"Produtos comprados":"Purchased products"}</h2></div><p className="empty">{LANG==="pt"?"Nenhuma compra no src.promo ainda. Quando o checkout estiver ativo, seus produtos comprados aparecerão aqui.":"No src.promo purchases yet. When checkout is active, your purchased products will appear here."}</p></section>}
          {tab==="tracking" && <section><div className="sec-head"><h2>{LANG==="pt"?"Rastreamento":"Tracking"}</h2></div><p className="empty">{LANG==="pt"?"Nenhum envio para rastrear ainda. O código e o status de entrega aparecerão aqui após uma compra.":"No shipments to track yet. Tracking code and delivery status will appear here after a purchase."}</p></section>}
          {tab==="reviews" && <section><div className="sec-head"><h2>{LANG==="pt"?"Avaliações":"Reviews"}</h2></div><p className="empty">{LANG==="pt"?"Nenhum produto para avaliar ainda. Depois de receber uma compra, você poderá dar estrelas e feedback aqui.":"No products to review yet. After receiving a purchase, you can leave stars and feedback here."}</p><div className="review-stars"><Suspense fallback={null}><Rating value={0} readOnly items={5} style={{maxWidth:180}} aria-label={LANG==="pt"?"Avaliação em estrelas indisponível até uma compra":"Star rating unavailable until a purchase"} /></Suspense></div></section>}
          {tab==="support" && <section><div className="sec-head"><h2>{LANG==="pt"?"Suporte":"Support"}</h2></div><p className="empty">{LANG==="pt"?"Precisa de ajuda com um pedido futuro? Fale com a gente pelo email de suporte.":"Need help with a future order? Contact support by email."} <Link href="mailto:support@palv.org">support@palv.org</Link></p></section>}
          <div className="account-actions">
            <Button variant="secondary" className="alert-btn" onPress={manage}>{LANG === "pt" ? "Gerenciar conta" : "Manage account"}</Button>
            <Button variant="secondary" className="alert-btn" onPress={signOut}>{LANG === "pt" ? "Sair" : "Sign out"}</Button>
          </div>
        </>
      )}
    </main>
  );
}

function DisclosurePage() {
  return (
    <main>
      <section className="hero compact"><h1>Affiliate disclosure</h1></section>
      <SrcCrumbs items={[{ label: "SRC", href: lp("/") }, { label: "Affiliate disclosure" }]} /><Card variant="secondary" className="guide-body">
        <p>src.promo is a deals, price-comparison, coupon and travel search service. Offer, coupon and travel links are affiliate links: src.promo may earn a commission when you click, book or buy through them, at no extra cost to you. Current affiliate partners are Awin, AliExpress, Travelpayouts (including partner brands such as Aviasales and Booking.com), GetYourGuide and DiscoverCars, plus merchants reached through those networks.</p>
        <p>src.promo is not the seller or travel provider. Prices, discounts, coupon codes, stock and availability are partner-provided, may be cached, and can change or expire; the merchant or brand price and terms before payment control.</p>
        <p>Stores joining soon (applications pending approval, no offers shown until approved): Currys, AO.com, Box.co.uk, very.co.uk, Wayfair UK, EcoFlow, Jackery, Ecovacs UK, Appliances Direct, Laptops Direct and others via Awin. <Badge variant="soft">Soon</Badge></p>
        <p>Targeted-advertising and affiliate widgets load only with consent in the cookie banner; sale or sharing for cross-context behavioral advertising only with sale/share consent, never after opt-out or Global Privacy Control. See <Link href={lp("/privacy")}>Privacy</Link>, <Link href={lp("/cookies")}>Cookies</Link> and <Link href={lp("/privacy-choices")}>Your Privacy Choices</Link>.</p>
      </Card>
    </main>
  );
}

// Preloads the next cards' images before scrolling reaches them.
function useImagePreload() {
  useEffect(() => {
    const conn: any = (navigator as any).connection;
    if (conn?.saveData || /2g|3g/.test(conn?.effectiveType || "")) return;
    let count = 0;
    const io = new IntersectionObserver((entries) => {
      for (const en of entries) {
        if (!en.isIntersecting) continue;
        const img = en.target as HTMLImageElement;
        io.unobserve(img);
        if (count++ > 24) continue;
        img.loading = "eager";
        (img as any).fetchPriority = "low";
        const pre = new Image();
        if (img.srcset) { pre.srcset = img.srcset; pre.sizes = img.sizes; }
        pre.src = img.currentSrc || img.src;
      }
    }, { rootMargin: "600px 0px" });
    const scan = () => document.querySelectorAll('img[loading="lazy"]').forEach((i) => io.observe(i));
    scan();
    const mo = new MutationObserver(() => scan());
    mo.observe(document.body, { childList: true, subtree: true });
    return () => { io.disconnect(); mo.disconnect(); };
  }, []);
}

export default function App() {
  useImagePreload();
  const validCountry = (c: unknown): string =>
    typeof c === "string" && COUNTRIES.some(([code]) => code === c.toUpperCase()) ? c.toUpperCase() : "US";
  const [country, setCountryState] = useState(() => { try { return validCountry(localStorage.getItem("palv-country-v2")); } catch { return "US"; } });
  const [currency, setCurrencyState] = useState(() => { try { return validCurrency(localStorage.getItem("palv-currency-v2") || "USD"); } catch { return "USD"; } });
  const [rates, setRates] = useState<Record<string, number>>({ USD: 1 });
  const [detectedLang, setDetectedLang] = useState<Lang | null>(null);
  const [langPopup, setLangPopup] = useState(false);
  const [fxDate, setFxDate] = useState<string | null>(null);
  useEffect(() => {
    getJSON<{ detected_country: string; detected_currency: string; detected_language?: string; fx: { rates: Record<string, number>; date: string | null } }>("/api/locale")
      .then((d) => {
        const cleanRates: Record<string, number> = { USD: 1 };
        for (const [k, v] of Object.entries(d.fx?.rates || {})) {
          if (CURRENCIES.includes(k) && typeof v === "number" && isFinite(v) && v > 0) cleanRates[k] = v;
        }
        setRates(cleanRates); setFxDate(typeof d.fx?.date === "string" ? d.fx.date.slice(0, 32) : null);
        try {
          const detectedCountry = validCountry(d.detected_country);
          const detectedCurrency = validCurrency(d.detected_currency);
          if (!localStorage.getItem("palv-country-manual-v2") && d.detected_country) { setCountryState(detectedCountry); localStorage.setItem("palv-country-v2", detectedCountry); }
          if (!localStorage.getItem("palv-currency-manual-v2") && d.detected_currency) { setCurrencyState(detectedCurrency); localStorage.setItem("palv-currency-v2", detectedCurrency); }
          const countryLang: Record<string, Lang> = { BR: "pt", PT: "pt", ES: "es", MX: "es", AR: "es", CL: "es", CO: "es", PE: "es", UY: "es", PY: "es", BO: "es", EC: "es", VE: "es", GT: "es", CR: "es", PA: "es", DO: "es", PR: "es", FR: "fr", BE: "fr", DE: "de", AT: "de", CH: "de", IT: "it", JP: "ja", KR: "ko", CN: "zh", HK: "zh", TW: "zh", SA: "ar", AE: "ar", EG: "ar", MA: "ar", TN: "ar", DZ: "ar", QA: "ar", KW: "ar", OM: "ar", BH: "ar", JO: "ar", IN: "hi", RU: "ru", BY: "ru", KZ: "ru", TR: "tr", NL: "nl", PL: "pl" };
          const navLang = (navigator.language || "").slice(0, 2).toLowerCase() as Lang;
          const nativeLang = countryLang[detectedCountry] || (LANGS.some(([c]) => c === d.detected_language) ? d.detected_language as Lang : null) || (LANGS.some(([c]) => c === navLang) ? navLang : null);
          if (nativeLang && nativeLang !== LANG && !localStorage.getItem("palv-lang-manual-v2") && localStorage.getItem("palv-lang-popup-dismissed") !== nativeLang) {
            setDetectedLang(nativeLang);
            setTimeout(() => setLangPopup(true), 700);
          }
        } catch {}
      }).catch(() => {});
  }, []);
  const locale: LocaleState = {
    country, currency, rates, fxDate,
    setCountry: (raw) => { const c = validCountry(raw); if (c === country) return; setCountryState(c); try { localStorage.setItem("palv-country-v2", c); localStorage.setItem("palv-country-manual", "1"); localStorage.setItem("palv-country-manual-v2", "1"); } catch {} const cur = COUNTRIES.find((x) => x[0] === c)?.[2]; if (cur) { setCurrencyState(validCurrency(cur)); try { localStorage.setItem("palv-currency-v2", validCurrency(cur)); localStorage.removeItem("palv-currency-manual"); } catch {} } fetch(`/api/pref?country=${encodeURIComponent(c)}${cur ? `&currency=${encodeURIComponent(validCurrency(cur))}` : ""}`, { credentials: "same-origin" }).catch(() => {}).finally(() => window.location.reload()); },
    setCurrency: (raw) => { const c = validCurrency(raw); setCurrencyState(c); try { localStorage.setItem("palv-currency-v2", c); localStorage.setItem("palv-currency-manual", "1"); localStorage.setItem("palv-currency-manual-v2", "1"); } catch {} fetch(`/api/pref?currency=${encodeURIComponent(c)}`, { credentials: "same-origin" }).catch(() => {}); },
  };
  const path = stripLang();
  useEffect(() => { document.documentElement.lang = LANG; document.documentElement.dir = LANG === "ar" ? "rtl" : "ltr"; }, []);
  let page: React.ReactNode;
  const offerMatch = path.match(/^\/offer\/(\d+)/);
  const topicMatch = path.match(/^\/(?:deals|products)\/([^/]+)/);
  const storeMatch = path.match(/^\/stores\/([^/]+)/);
  const travelMatch = path.match(/^\/(flights|hotels|cars|tours)(?:\/([a-z0-9-]+))?\/?$/);
  if (path === "/") page = <Home />;
  else if (path.startsWith("/visual-search")) page = <VisualSearchPage />;
  else if (path.startsWith("/search")) page = <SearchPage />;
  else if (offerMatch) page = <OfferPage id={offerMatch[1]} />;
  else if (path.startsWith("/coupons")) page = <CouponsPage />;
  else if (path === "/travel" || path === "/travel/") page = <TravelHub />;
  else if (travelMatch) page = <TravelPage type={travelMatch[1]} city={travelMatch[2] ? cityName(travelMatch[2]) : ""} />;
  else if (path.startsWith("/account")) page = <AccountPage />;
  else if (path.startsWith("/disclosure")) page = <DisclosurePage />;
  else if (storeMatch) page = <StorePage slug={safeDecode(storeMatch[1], storeMatch[1])} />;
  else if (topicMatch) page = <TopicPage topic={safeDecode(topicMatch[1], topicMatch[1])} />;
  else page = <Home />;
  return (
    <LocaleCtx.Provider value={locale}>
    <Toast.Provider placement="bottom" />
    <div className="wrap">
      <Nav />
      {page}
      <Suspense fallback={null}><Footer /></Suspense>
    </div>
    {langPopup && detectedLang && (
      <Card variant="secondary" className="lang-popup" role="dialog" aria-label="Language suggestion">
        <Button isIconOnly variant="ghost" size="sm" className="lang-popup-x" aria-label="Dismiss" onPress={() => { try { localStorage.setItem("palv-lang-popup-dismissed", detectedLang); } catch {} setLangPopup(false); }}><IconX size={16} /></Button>
        <strong>{LANGS.find(([c]) => c === detectedLang)?.[1]}</strong>
        <p>{detectedLang === "pt" ? "Parece que você está no Brasil. Quer ver o site em português, com preços em real?" : detectedLang === "es" ? "Parece que estás en un país de habla hispana. ¿Quieres ver el sitio en español?" : `Switch to ${LANGS.find(([c]) => c === detectedLang)?.[1]} for prices and offers in your country?`}</p>
        <div className="lang-popup-actions">
          <Button variant="primary" size="sm" className="lang-popup-primary" onPress={() => { try { localStorage.setItem("palv-lang", detectedLang); localStorage.setItem("palv-lang-manual", "1"); localStorage.setItem("palv-lang-manual-v2", "1"); localStorage.removeItem("palv-lang-popup-dismissed"); } catch {} fetch(`/api/pref?lang=${detectedLang}`, { credentials: "same-origin" }).catch(() => {}).finally(() => { location.href = langPath(detectedLang, stripLang()) + location.search; }); }}>{detectedLang === "pt" ? "Mudar para português" : detectedLang === "es" ? "Cambiar a español" : "Switch language"}</Button>
          <Button variant="ghost" size="sm" className="lang-popup-keep" onPress={() => { try { localStorage.setItem("palv-lang-popup-dismissed", detectedLang); } catch {} setLangPopup(false); }}>{detectedLang === "pt" ? "Continuar assim" : "Keep current"}</Button>
        </div>
        <span className="lang-popup-grip" aria-hidden="true" />
      </Card>
    )}
    </LocaleCtx.Provider>
  );
}
