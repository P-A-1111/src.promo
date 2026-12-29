import { useEffect, useState } from "react";
import Brand from "./Brand";
import { liveConnected, livePing, onLive, startLive } from "../live";
import "./footer.css";
import { langFromPath, langPath, t } from "../i18n";
import { Button } from "@heroui/react/button";
import { Link } from "@heroui/react/link";
import { ShieldTick, Lock01, SearchLg } from "@untitledui/icons";
import { BadgeWithDot as UntitledBadge } from "./untitledui/badges";
import { Separator } from "./ui/src-primitives";

// Single palv footer: Company first, Legal below, no headings,
// each link a pill with an icon, brand on the right, Tree centered below.
// "Global deals", no Cookie preferences (2026-12-20).
const I = ({ d }: { d: React.ReactNode }) => (
  <svg className="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{d}</svg>
);
const COMPANY: [string, string, React.ReactNode][] = [
  ["about", "/about", <><circle cx="12" cy="12" r="9" /><path d="M12 11v5" /><circle cx="12" cy="8" r=".6" fill="currentColor" /></>],
  ["contact", "/contact", <><rect x="3" y="5" width="18" height="14" rx="2" /><path d="m3 7 9 6 9-6" /></>],
  ["credits", "/credits#src.promo", <><circle cx="12" cy="9" r="5" /><path d="m8.8 13.2-1.6 7 4.8-2.7 4.8 2.7-1.6-7" /></>],
  ["sustainability", "/sustainability", <><path d="M5 19C5 10 12 4 20 4c0 8-5 15-14 15" /><path d="M5 19c3-6 7-10 12-12" /></>],
  ["accessibility", "/accessibility", <><circle cx="12" cy="5" r="2" /><path d="M4 9h16M12 9v5m0 0-3 6m3-6 3 6" /></>],
];
const LEGAL: [string, string, React.ReactNode][] = [
  ["privacy", "/privacy", <><path d="M12 3l7 3v5c0 4.6-3 8.4-7 10-4-1.6-7-5.4-7-10V6z" /><path d="m9 12 2 2 4-4" /></>],
  ["terms", "/terms", <><path d="M6 3h8l4 4v14H6z" /><path d="M14 3v4h4M9 12h6M9 16h6" /></>],
  ["shipping", "/shipping", <><path d="M3 7h11v10H3zM14 10h4l3 3v4h-7z" /><circle cx="7" cy="19" r="1.6" /><circle cx="17" cy="19" r="1.6" /></>],
  ["refunds", "/refunds", <><path d="M4 9a8 8 0 1 1-1 6" /><path d="M3 4v5h5" /></>],
  ["warranty", "/warranty", <><path d="M12 3l7 3v5c0 4.6-3 8.4-7 10-4-1.6-7-5.4-7-10V6z" /><path d="m9 12 2 2 4-4" /></>],
  ["selected", "/selected", <><circle cx="12" cy="12" r="8" /><path d="m8.5 12.5 2.5 2.5 4.5-5" /></>],
  ["returns", "/returns", <><path d="M9 14 4 9l5-5" /><path d="M4 9h10a6 6 0 0 1 0 12h-3" /></>],
  ["cookies", "/cookies", <path d="M20.5 12.2A8.5 8.5 0 1 1 11.8 3.5a3.2 3.2 0 0 0 3.4 3.4 3.2 3.2 0 0 0 5.3 5.3z" />],
];
export default function Footer() {
  const [, setLiveTick] = useState(0);
  const [edge, setEdge] = useState("");
  useEffect(() => { startLive(); return onLive(() => setLiveTick((n) => n + 1)); }, []);
  useEffect(() => {
    let alive = true;
    fetch("/cdn-cgi/trace", { cache: "no-store" })
      .then((r) => (r.ok ? r.text() : ""))
      .then((txt) => {
        if (!alive || !txt) return;
        const get = (k: string) => txt.match(new RegExp(`^${k}=(.+)$`, "m"))?.[1]?.trim() || "";
        const colo = get("colo");
        const loc = get("loc");
        if (colo) setEdge(loc ? `${colo} · ${loc}` : colo);
      })
      .catch(() => {});
    return () => { alive = false; };
  }, []);
  const lang = langFromPath();
  const tr = (k: Parameters<typeof t>[1]) => t(lang, k);
  return (
    <footer className="footer">
      <p className="disclosure"><svg className="foot-info-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 11v5" /><circle cx="12" cy="8" r=".6" fill="currentColor" /></svg><span className="disclosure-text">{tr("disclosure")}</span><Link className="disclosure-link" href={langPath(lang, "/disclosure")}>{tr("fullDisclosure")}</Link></p>
      <div className="foot-grid">
        <div className="foot-stack">
          <nav className="foot-links foot-company" aria-label={tr("company")}>{COMPANY.map(([label, href, icon]) => <Link key={label} href={href}><I d={icon} />{tr(label as Parameters<typeof t>[1])}</Link>)}</nav>
          <nav className="foot-links foot-legal-links" aria-label={tr("legal")}>
            {LEGAL.map(([label, href, icon]) => <Link key={label} href={href}><I d={icon} />{tr(label as Parameters<typeof t>[1])}</Link>)}
            <Link href="/ad-choices"><img className="adchoices seal-adchoices" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fadchoices.png&w=42&h=45&fit=contain&output=webp" alt="AdChoices" width="14" height="15" />AdChoices</Link>
            <Link href="/privacy-choices"><img className="privacychoices seal-privacy" src="https://p.palv.org/?url=https%3A%2F%2Fstatic.palv.org%2Fbrand%2Fprivacy-choices.svg&w=78&h=39&fit=contain&output=webp" alt="Privacy Choices" width="26" height="13" />Privacy Choices</Link>
          </nav>
        </div>
        <div className="foot-brand">
          <Link className="brand" href={langPath(lang, "/")} aria-label={tr("home")}><Brand /></Link>
        </div>
      </div>
      <Separator className="foot-separator" /><nav className="foot-legal" aria-label="Site files">
        <Link href="/sitemap.xml"><I d={<><rect x="9" y="3" width="6" height="5" rx="1" /><rect x="3" y="16" width="6" height="5" rx="1" /><rect x="15" y="16" width="6" height="5" rx="1" /><path d="M12 8v4M6 16v-2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v2" /></>} />Sitemap</Link>
        <Link href="/llms.txt"><I d={<><rect x="5" y="8" width="14" height="11" rx="2" /><path d="M12 8V4M8 4h8" /></>} />llms.txt</Link>
        <Link href="/llms-full.txt"><I d={<><path d="M6 3h8l4 4v14H6z" /><path d="M14 3v4h4M9 12h6M9 16h6" /></>} />llms-full.txt</Link>
      </nav>
      <nav className="foot-seals" aria-label="Security audit results">
        <Link href="https://developer.mozilla.org/en-US/observatory/analyze?host=src.promo" target="_blank" rel="noopener noreferrer"><ShieldTick className="foot-ico" aria-hidden="true" />Mozilla Observatory <UntitledBadge color="success" size="sm">A+</UntitledBadge></Link>
        <Link href="https://www.ssllabs.com/ssltest/analyze.html?d=src.promo" target="_blank" rel="noopener noreferrer"><Lock01 className="foot-ico" aria-hidden="true" />SSL Labs <UntitledBadge color="success" size="sm">A+</UntitledBadge></Link>
        <Link href="https://securityheaders.com/?q=https%3A%2F%2Fsrc.promo&followRedirects=on" target="_blank" rel="noopener noreferrer"><ShieldTick className="foot-ico" aria-hidden="true" />SecurityHeaders</Link>
        <Link href="https://sitecheck.sucuri.net/results/src.promo" target="_blank" rel="noopener noreferrer"><SearchLg className="foot-ico" aria-hidden="true" />Sucuri SiteCheck <UntitledBadge color="warning" size="sm">B</UntitledBadge></Link>
      </nav>
      <div className="foot-bar">
        <p className="foot-copy copy">© {new Date().getFullYear()} src.promo. <Link href="/trademarks">Trademark information</Link>.</p>
        <Button variant="ghost" size="sm" className="foot-top" onPress={() => window.scrollTo({ top: 0, behavior: "smooth" })}>{tr("backTop")}</Button>
      </div>
      <p className="foot-realtime" role="status" aria-label="Realtime catalog connection status">[Realtime Catalog | {liveConnected() ? `Live ${livePing() ?? "--"}MS` : "Offline"}{edge ? ` | Cloudflare ${edge}` : ""}]</p>
    </footer>
  );
}
