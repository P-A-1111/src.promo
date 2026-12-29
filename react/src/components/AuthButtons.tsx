import { useEffect, useState } from "react";
import { loadClerk, cachedProfile, cacheProfile, type CachedProfile } from "../clerk";
import { safeDecode } from "../lib/security";
import { Button } from "@heroui/react/button";
import { Avatar, Dropdown } from "./ui/src-primitives";

// Clerk sets __client_uat to the last session update timestamp and to 0
// after sign-out. Reading that first-party hint lets the nav show Account
// for a signed-in person without loading ClerkJS on every page view; the
// click handlers still verify with Clerk itself before opening anything.
function signedInHint(): boolean {
  if (typeof document === "undefined") return false;
  const m = document.cookie.match(/(?:^|;\s*)__client_uat=([^;]*)/);
  if (m) return Number(safeDecode(m[1], "0")) > 0;
  return /(?:^|;\s*)__session=/.test(document.cookie);
}

export default function AuthButtons({ accountHref }: { accountHref: string }) {
  const [signedIn, setSignedIn] = useState(signedInHint);
  const [profile, setProfile] = useState<CachedProfile | null>(() => (signedInHint() ? cachedProfile() : null));
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!signedIn) return;
    let alive = true;
    const run = () => loadClerk().then((clerk) => {
      if (!alive) return;
      if (clerk.user) { cacheProfile(clerk.user); setProfile(cachedProfile()); }
      else { cacheProfile(null); setProfile(null); setSignedIn(false); }
    }).catch(() => {});
    const t = setTimeout(run, profile ? 5000 : 1800);
    return () => { alive = false; clearTimeout(t); };
  }, [signedIn]);

  const open = async (mode: "in" | "up") => {
    if (busy) return;
    setBusy(true);
    try {
      const clerk = await loadClerk();
      if (clerk.user) {
        setSignedIn(true);
        location.href = accountHref;
        return;
      }
      const redirect = location.origin + accountHref;
      if (mode === "in") clerk.openSignIn({ fallbackRedirectUrl: redirect });
      else clerk.openSignUp({ fallbackRedirectUrl: redirect });
    } catch {
      location.href = accountHref;
    } finally {
      setBusy(false);
    }
  };

  if (signedIn) {
    const initials = (profile?.name || "?").trim().split(/\s+/).map((w) => w[0]).slice(0, 2).join("").toUpperCase();
    return (
      <Dropdown>
        <Dropdown.Trigger className="nav-link account-btn avatar-btn" aria-label={profile?.name ? `Your account, ${profile.name}` : "Your account"}>
          <Avatar size="sm" className="avatar-img">
            {profile?.imageUrl && <Avatar.Image src={profile.imageUrl} alt="" referrerPolicy="no-referrer" />}
            <Avatar.Fallback>{initials}</Avatar.Fallback>
          </Avatar>
          {profile?.name && <span className="avatar-name">{profile.name.split(" ")[0]}</span>}
        </Dropdown.Trigger>
        <Dropdown.Popover className="src-popover">
          <Dropdown.Menu aria-label="Account" onAction={async (k) => {
            if (k === "account") location.href = accountHref;
            if (k === "signout") { try { const c = await loadClerk(); await c.signOut(); } catch {} cacheProfile(null); location.href = "/"; }
          }}>
            <Dropdown.Item id="account" textValue="My account">My account</Dropdown.Item>
            <Dropdown.Item id="signout" textValue="Sign out">Sign out</Dropdown.Item>
          </Dropdown.Menu>
        </Dropdown.Popover>
      </Dropdown>
    );
  }

  return (
    <span className="auth-buttons">
      <Button variant="ghost" className="nav-link auth-btn" onPress={() => open("in")} isDisabled={busy}>Login</Button>
      <Button variant="primary" className="nav-link auth-btn signup-btn" onPress={() => open("up")} isDisabled={busy}>Sign up</Button>
    </span>
  );
}
