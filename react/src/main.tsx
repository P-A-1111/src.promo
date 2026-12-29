import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import "./index.css";
import { preloadCap } from "./cap";
import { initTelemetry } from "./telemetry";
preloadCap();
initTelemetry();
import("./accessibility").then((m) => m.initAccessibility()).catch(() => {});
const slug = window.location.pathname.replace(/^\/|\.html$|\/$/g, "");
const el = document.getElementById("root")!;
createRoot(el).render(
  <StrictMode><App slug={slug} /></StrictMode>,
);
requestAnimationFrame(() => requestAnimationFrame(() => {
  (window as unknown as { __srcLoaderDone?: () => void }).__srcLoaderDone?.();
}));
