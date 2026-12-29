// AccessibleWeb Widget 1.8.2 (MIT, ifrederico/accessible-web-widget),
// approved by Pietro 2026-12-28. Lazy-loaded after first paint so it
// never blocks the page; isolated in its own chunk and shadow root.
// Bottom-left so it never covers the floating checkout actions, system
// menu font and self-hosted readable fonts: no third-party CDN at runtime.
let started = false;

export function initAccessibility() {
  if (started || typeof window === "undefined") return;
  started = true;
  const load = () => {
    (window as unknown as { AccessibleWebWidgetOptions?: object }).AccessibleWebWidgetOptions = {
      position: "bottom-left",
      // Smaller and flush with the left edge to cover as little text
      // as possible while scrolling (proof 2026-12-28: covered About/Specs).
      // Mobile: above the fixed price/View deal bar, not touching it.
      size: window.innerWidth <= 760 ? "34" : "38",
      offset: window.innerWidth <= 760 ? "6,92" : "10,10",
      menuFont: "system",
      readableFontUrls: {
        dyslexic: "https://static.palv.org/accessibility/OpenDyslexic3-Regular.woff",
        legible: "https://static.palv.org/accessibility/AtkinsonHyperlegible-Regular.woff2",
        lexend: "https://static.palv.org/accessibility/Lexend-Regular.woff2",
      },
      ttsLocalVoicesOnly: true,
    };
    import("accessible-web-widget").catch(() => {
      // Accessibility aid must never break the site: fail silent.
    });
  };
  const idle = (window as unknown as {
    requestIdleCallback?: (cb: () => void, o?: object) => void;
  }).requestIdleCallback;
  if (idle) idle(load, { timeout: 9000 });
  else setTimeout(load, 6000);
}
