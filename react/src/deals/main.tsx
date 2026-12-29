import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import "./deals.css";
import { preloadCap } from "../cap";
import { initTelemetry } from "../telemetry";
preloadCap();
initTelemetry();
import("../accessibility").then((m) => m.initAccessibility()).catch(() => {});

// SSR HTML is visible immediately (LCP); React swaps in only once the
// async main CSS arrived, so the swap never flashes unstyled content.
const render = () => {
  createRoot(document.getElementById("root")!).render(
    <StrictMode><App /></StrictMode>,
  );
  // The little square loader only goes away once CSS + React are ready (no raw frame).
  requestAnimationFrame(() => requestAnimationFrame(() => {
    (window as unknown as { __srcLoaderDone?: () => void }).__srcLoaderDone?.();
  }));
};
if ((window as unknown as { __palvCss?: number }).__palvCss || !document.querySelector("link[data-async-css]")) render();
else {
  const t = setInterval(() => {
    if ((window as unknown as { __palvCss?: number }).__palvCss) { clearInterval(t); render(); }
  }, 30);
  setTimeout(() => { clearInterval(t); if (!document.querySelector("#root .wrap:not(.ssr)")) render(); }, 8000);
}
