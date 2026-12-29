import fs from "node:fs";
import path from "node:path";
const { render } = await import("../dist-server/entry-server.js");
const pages = JSON.parse(fs.readFileSync("src/pages.json", "utf8"));
const template = fs.readFileSync("dist/index.html", "utf8");
for (const [slug, page] of Object.entries(pages)) {
  const canonical = "https://src.promo" + (slug ? "/" + slug : "/");
  const html = template
    .replaceAll("<!--TITLE-->", page.title)
    .replaceAll("<!--DESC-->", page.description.replaceAll('"', "&quot;"))
    .replaceAll("<!--CANONICAL-->", canonical)
    .replace("<!--APP-->", render(slug));
  const out = slug ? path.join("dist", slug + ".html") : "dist/index.html";
  fs.writeFileSync(out, html);
  console.log(out, html.length);
}
