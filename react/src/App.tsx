import { useEffect } from "react";
import Footer from "./components/Footer";
import { IconFlame, IconCompass, IconPlane, IconBed, IconCar, IconTicket, IconTag } from "./components/icons";
import pages from "./pages.json";
import { PrivacyChoicesPanel } from "./consent-state";
import AuthButtons from "./components/AuthButtons";
import Brand from "./components/Brand";
import { lookupOwn, sanitizeHtml } from "./lib/security";
import { whopTrack } from "./whop";
import { Button } from "@heroui/react/button";
import { TextField } from "@heroui/react/textfield";
import { TextArea } from "@heroui/react/textarea";
import { Input } from "@heroui/react/input";
import { Label } from "@heroui/react/label";
import { SrcCrumbs } from "./components/ui/src-primitives";
import { Link } from "@heroui/react/link";

type Page = { title: string; description: string; html: string };
const PAGES = pages as Record<string, Page>;

// Nav and footer kept in sync with deals (src/deals/App.tsx): same markup,
// same classes, same Tabler icons. If you change it there, change it here.
function Nav() {
  const items: [string, string, React.ReactNode][] = [
    ["/", "Deals", <IconFlame key="i" size={16} />],
    ["/travel", "Travel", <IconCompass key="i" size={16} />],
    ["/flights", "Flights", <IconPlane key="i" size={16} />],
    ["/hotels", "Hotels", <IconBed key="i" size={16} />],
    ["/cars", "Car Rent", <IconCar key="i" size={16} />],
    ["/tours", "Tours", <IconTicket key="i" size={16} />],
    ["/coupons", "Coupons", <IconTag key="i" size={16} />],
  ];
  return (
    <header className="topnav">
      <Link href="/" aria-label="SRC home" className="brand"><Brand /></Link>
      <nav aria-label="Site" className="nav-links">
        {items.map(([href, label, icon]) => (
          <Link key={href} href={href} className="nav-link">{icon}{label}</Link>
        ))}
      </nav>
      <AuthButtons accountHref="/account" />
    </header>
  );
}

export default function App({ slug }: { slug: string }) {
  const page = lookupOwn(PAGES, slug) ?? PAGES[""];
  // Simple pages ship raw h1/p/h2 markup without the .hero/.doc/.bento
  // wrappers; give them the readable document card layout.
  const plain = !/class="(?:hero|doc|bento)/.test(page.html);
  return (
    <div className="wrap">
      <Nav />
      {slug === "privacy-choices" && <PrivacyChoicesPanel />}
      <main className="page-content">{slug && <SrcCrumbs items={[{ label: "SRC", href: "/" }, { label: page.title.replace(/ \|.*$/, "") }]} />}<div className={plain ? "page-plain" : undefined} dangerouslySetInnerHTML={{ __html: sanitizeHtml(page.html) }} />{slug === "contact" && (
        <form method="post" action="https://support.src.promo/form" onSubmit={() => { whopTrack("contact", { event_id: "contact-" + Date.now() }); whopTrack("lead", { event_id: "contact-lead-" + Date.now() }); }} className="contact-form">
          <TextField name="name" isRequired><Label>Name</Label><Input /></TextField>
          <TextField name="email" type="email" isRequired><Label>Email</Label><Input /></TextField>
          <TextField name="subject"><Label>Subject</Label><Input /></TextField>
          <TextField name="message" isRequired><Label>Message</Label><TextArea rows={5} /></TextField>
          <Button type="submit" variant="primary" size="lg">Send</Button>
        </form>)}</main>
      <Footer />
    </div>
  );
}
