// Falha o build se o footer compactado clássico regredir em qualquer bundle:
// disclosure longo, selo grande/cortado ou espaçamento grande não voltam.
import { readdirSync, readFileSync, existsSync } from "node:fs";
let bad = 0;
const fail = (msg) => { console.error(`check-footer: ${msg}`); bad++; };
for (const dir of ["../go/dist-deals/assets", "dist/assets"]) {
  if (!existsSync(dir)) continue;
  const files = readdirSync(dir).filter(f => /\.(js|css)$/.test(f));
  const all = files.map(f => readFileSync(`${dir}/${f}`, "utf8")).join("");
  const css = files.filter(f => f.endsWith(".css")).map(f => readFileSync(`${dir}/${f}`, "utf8")).join("");
  for (const needle of ["foot-grid", "foot-legal", "foot-ico", "Company", "Legal", "foot-links", "/src-logo.svg"]) {
    if (!all.includes(needle)) fail(`${dir} sem "${needle}"`);
  }
  // Disclosure curto presente, longo proibido.
  if (!all.includes("Affiliate links: src.promo may earn a commission at no extra cost to you. Price and terms are confirmed at the store."))
    fail(`${dir} sem disclosure curto`);
  for (const banned of ["links on palv.org are affiliate links", "Final price and terms are confirmed at the store before payment"])
    if (all.includes(banned)) fail(`${dir} com disclosure longo "${banned}"`);
  // Selo compacto 26x13 é a última regra de .seal-privacy no CSS.
  const seal = [...css.matchAll(/\.seal-privacy\{width:(\d+)px/g)].map(m => m[1]);
  if (!seal.length || seal[seal.length - 1] !== "26") fail(`${dir} selo privacy não compacto (última largura ${seal[seal.length - 1] ?? "nenhuma"})`);
  // Espaçamento compacto: última regra de gap das colunas/nav do footer.
  const navGap = [...css.matchAll(/\.foot-col\{display:flex;flex-direction:column;gap:(\d+)\}/g)].map(m => m[1]);
  if (!navGap.length || navGap[navGap.length - 1] !== "0") fail(`${dir} gap nav footer não compacto (${navGap[navGap.length - 1] ?? "nenhum"})`);
  if (!css.includes("scale(.72)")) fail(`${dir} sem tree-slot compacto scale(.72)`);
}
const ssr = readFileSync("../go/ssr.go", "utf8");
if (!ssr.includes("foot-grid") || !ssr.includes("foot-legal") || !ssr.includes("foot-ico")) fail("ssr.go sem footer tools");
if (!ssr.includes("Affiliate links: src.promo may earn a commission")) fail("ssr.go sem disclosure curto");
if (ssr.includes("links on palv.org are affiliate links")) fail("ssr.go com disclosure longo");
if (bad) process.exit(1);
console.log("check-footer ok");
