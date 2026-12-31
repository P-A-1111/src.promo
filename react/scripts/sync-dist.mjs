// The Go server embeds the institutional build from go/dist (//go:embed
// dist/*.html, dist/assets/*, dist/index.html), so copy the finished
// Vite output there. Without this step `go run .` and `go test ./...`
// fail on a clean checkout.
import { cpSync, existsSync, rmSync } from "node:fs";

const src = "dist";
const dest = "../go/dist";
if (!existsSync(src)) {
  console.error("sync-dist: react/dist not found, run the Vite build first");
  process.exit(1);
}
rmSync(dest, { recursive: true, force: true });
cpSync(src, dest, { recursive: true });
console.log("sync-dist: dist -> ../go/dist");
