package main

import (
	"net/http"
	"strings"
)

// shop.src.promo: SRC's own store. Lists only dropship products from the
// public API; the same products also appear in src.promo recommendations.
func shopHostDispatch(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		host := strings.ToLower(strings.Split(r.Host, ":")[0])
		if host != "shop.src.promo" {
			next.ServeHTTP(w, r)
			return
		}
		if r.URL.Path == "/favicon.svg" || r.URL.Path == "/src-logo.svg" {
			next.ServeHTTP(w, r)
			return
		}
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "public, max-age=300, s-maxage=300")
		_, _ = w.Write([]byte(shopHTML))
	})
}

const shopHTML = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>SRC Shop — shop.src.promo</title>
<meta name="description" content="The SRC store: selected products sold and supported by SRC, shipped with tracking.">
<link rel="icon" href="/favicon.svg">
<style>
*{box-sizing:border-box}body{margin:0;background:#000;color:#fff;font-family:-apple-system,BlinkMacSystemFont,"Inter Variable",system-ui,sans-serif}
header{display:flex;align-items:center;justify-content:space-between;padding:18px 22px;border-bottom:1px solid rgba(255,255,255,.14);position:sticky;top:0;background:rgba(0,0,0,.82);backdrop-filter:blur(14px)}
.logo{font-weight:900;font-size:26px;letter-spacing:-.03em}.logo span{font-weight:500;color:#a1a1aa;font-size:15px;margin-left:8px}
header a{color:#fff;text-decoration:none;font-size:14px;border:1px solid rgba(255,255,255,.3);padding:8px 14px;border-radius:999px}
main{max-width:1100px;margin:0 auto;padding:34px 20px 70px}
h1{font-size:clamp(30px,5vw,46px);letter-spacing:-.03em;margin:0 0 10px}
.sub{color:#a1a1aa;font-size:16px;line-height:1.55;max-width:640px;margin:0 0 34px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:18px}
.card{background:#111;border:1px solid rgba(212,175,55,.55);box-shadow:0 0 22px rgba(212,175,55,.18);border-radius:22px;overflow:hidden;display:flex;flex-direction:column}
.card img{width:100%;aspect-ratio:1;object-fit:cover;background:#fff}
.body{padding:16px;display:flex;flex-direction:column;gap:10px;flex:1}
.badge{align-self:flex-start;font-size:11px;font-weight:800;letter-spacing:.08em;border:1px solid rgba(212,175,55,.8);color:#f6e27a;padding:4px 9px;border-radius:999px}
.title{font-size:15px;line-height:1.45;color:#e4e4e7;flex:1}
.price{font-size:22px;font-weight:800}
.buy{display:block;text-align:center;background:#fff;color:#000;font-weight:800;text-decoration:none;padding:13px;border-radius:14px}
.note{color:#71717a;font-size:13px;line-height:1.6;margin-top:34px}
footer{border-top:1px solid rgba(255,255,255,.14);padding:22px;text-align:center;color:#71717a;font-size:13px}
footer a{color:#a1a1aa}
</style></head><body>
<header><div class="logo">SRC<span>shop</span></div><a href="https://src.promo">src.promo deals</a></header>
<main>
<h1>SRC Shop</h1>
<p class="sub">Selected products sold by SRC, shipped from the United States with tracking and supported by SRC. The same products also appear in src.promo recommendations.</p>
<div class="grid" id="grid"><p class="sub">Loading products…</p></div>
<p class="note">Prices in USD. Final price, shipping and availability are confirmed at checkout. Returns and support: <a href="https://src.promo/contact" style="color:#fff">src.promo/contact</a>.</p>
</main>
<footer>SRC Shop · <a href="https://src.promo/privacy">Privacy</a> · <a href="https://src.promo/terms">Terms</a> · <a href="https://src.promo/returns">Returns</a></footer>
<script>
fetch("https://src.promo/api/offers?fulfillment=dropship&sort=recent&limit=48&ship_country=US")
.then(function(r){return r.json()})
.then(function(d){
  var items=(d.offers||[]).filter(function(o){return o.is_src_store});
  var grid=document.getElementById("grid");
  if(!items.length){grid.innerHTML="<p class=sub>No products yet.</p>";return}
  grid.innerHTML=items.map(function(o){
    var price=o.price!=null?"$"+Number(o.price).toFixed(2):"";
    return '<article class="card"><img src="'+o.image+'" alt="" loading="lazy"><div class="body">'
      +'<span class="badge">Selected</span><div class="title">'+o.title.replace(/^SRC /,"")+'</div>'
      +'<div class="price">'+price+'</div>'
      +'<a class="buy" href="'+o.url+'">View product</a></div></article>';
  }).join("");
})
.catch(function(){document.getElementById("grid").innerHTML="<p class=sub>Could not load products. Try src.promo.</p>"});
</script></body></html>`
