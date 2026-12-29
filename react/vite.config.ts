import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

// React changes rarely, so it stays cached across app deploys.
// The c15t consent UI is a dynamic import and stays in its own chunk.
function manualChunks(id: string) {
  if (/node_modules\/(react|react-dom|scheduler)\//.test(id)) return "vendor-react";
  return undefined;
}

export default defineConfig({
  base: "https://static.palv.org/", // JS/CSS on the static R2
  plugins: [react(), tailwindcss()],
  esbuild: { drop: ["debugger"], legalComments: "none" },
  build: {
    target: "es2022",
    modulePreload: { polyfill: false },
    minify: "esbuild",
    cssMinify: "esbuild",
    sourcemap: false,
    reportCompressedSize: false,
    assetsInlineLimit: 0,
    rollupOptions: { output: {
      manualChunks,
      entryFileNames: (chunk) => chunk.name === "entry-server"
        ? "[name].js"
        : "assets/[name]-[hash].min.js",
      chunkFileNames: "assets/[name]-[hash].min.js",
      assetFileNames: (info) => info.name?.endsWith(".css")
        ? "assets/[name]-[hash].min.css"
        : "assets/[name]-[hash][extname]",
    } },
  },
});
