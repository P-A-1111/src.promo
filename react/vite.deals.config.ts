import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

// Vendor chunks change rarely, so they stay cached across app deploys.
// Photo search (onnxruntime-web) and the c15t consent UI are
// dynamic imports and must stay out of these chunks.
function manualChunks(id: string) {
  if (!id.includes("node_modules")) return undefined;
  if (/node_modules\/(motion|framer-motion|motion-dom|motion-utils)\//.test(id)) return "vendor-motion";
  if (/node_modules\/(@heroui|react-aria|react-aria-components|@react-aria|@react-stately|@internationalized)\//.test(id)) return "vendor-heroui";
  if (/node_modules\/(react|react-dom|scheduler)\//.test(id)) return "vendor-react";
  return undefined;
}

export default defineConfig({
  // Same-origin: the Go server embeds dist-deals/deals-assets and serves
  // /deals-assets/*, so HTML and assets can never drift out of sync.
  base: "/",
  plugins: [react(), tailwindcss(), {
    // Main CSS off the critical path: critical inline CSS in deals.html
    // covers first paint and #root stays hidden until React + CSS are
    // ready (main.tsx), so there is no unstyled flash.
    name: "async-css",
    transformIndexHtml(html: string) {
      return html.replace(/<link rel="stylesheet" crossorigin href="([^"]+)">/g,
        '<link rel="preload" as="style" crossorigin href="$1" data-async-css onload="this.onload=null;this.rel=\'stylesheet\';window.__srcCss=1"><noscript><link rel="stylesheet" crossorigin href="$1"></noscript>');
    },
  }],
  esbuild: { drop: ["debugger"], legalComments: "none" },
  build: {
    target: "es2022",
    modulePreload: { polyfill: false },
    minify: "esbuild",
    cssMinify: "esbuild",
    sourcemap: false,
    reportCompressedSize: false,
    outDir: "../go/dist-deals",
    assetsDir: "deals-assets",
    emptyOutDir: true,
    assetsInlineLimit: 0,
    rollupOptions: { input: "deals.html", output: {
      manualChunks,
      entryFileNames: "deals-assets/[name]-[hash].min.js",
      chunkFileNames: "deals-assets/[name]-[hash].min.js",
      assetFileNames: (info) => info.name?.endsWith(".css")
        ? "deals-assets/[name]-[hash].min.css"
        : "deals-assets/[name]-[hash][extname]",
    } },
  },
});
