<?php
require __DIR__.'/lib.php';
require __DIR__.'/travel.php';
require __DIR__.'/features.php';
require __DIR__.'/typesense.php';
require __DIR__.'/translate.php';
require __DIR__.'/recommend.php';
require __DIR__.'/account.php';
require __DIR__.'/merchant.php';
require __DIR__.'/affiliates.php';
require __DIR__.'/matomo.php';
require __DIR__.'/openapi-spec.php';
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
$path='/'.ltrim(rawurldecode($path),'/');
// Secrets/state must never be web-readable even if the docroot is the
// php tree: block env/git/db/key/cache paths and direct script access.
if(preg_match('#(^|/)(\.env|\.git|data|cache-api)(/|$)|\.(sqlite3?|db|key|pem|log|bak|swp)$|clerk-jwks|whop_sessions|google-merchant|phpinfo#i',$path)
   ||(preg_match('#^/[a-z0-9-]+\.php$#i',$path)&&$path!=='/index.php')){
  http_response_code(404);header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
  header('Content-Type: text/plain; charset=utf-8');echo 'not found';exit;}
if(preg_match('#^/(emoji/[a-z]+\.json|anim/[a-z_.-]+\.js)$#',$path,$mm)){$f=__DIR__.'/'.str_replace('anim/','assets/',$mm[1]);if(is_file($f)){header('Content-Type: '.(str_ends_with($f,'.js')?'application/javascript':'application/json').'; charset=utf-8');header('Cache-Control: public, max-age=31536000, immutable');header('X-Content-Type-Options: nosniff');readfile($f);exit;}}
if(in_array($path,['/bootstrap.css','/bootstrap-responsive.css'],true)){$f=__DIR__.$path;if(is_file($f)){header('Content-Type: text/css; charset=utf-8');header('Cache-Control: public, max-age=31536000, immutable');header('X-Content-Type-Options: nosniff');readfile($f);exit;}}
header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'self'; script-src 'self' https://static.palv.org 'unsafe-inline' https://tpembars.com https://widgets.tree-nation.com https://widget.getyourguide.com https://data527.click; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self' https://static.palv.org https://tpembars.com https://*.travelpayouts.com https://widget.getyourguide.com https://*.getyourguide.com https://data527.click; frame-src https://widgets.tree-nation.com https://widget.getyourguide.com https://*.getyourguide.com https://data527.click; base-uri 'self'; frame-ancestors 'self'");header('Referrer-Policy: strict-origin-when-cross-origin');header('X-Frame-Options: SAMEORIGIN');header('Permissions-Policy: camera=(), microphone=(), geolocation=()');header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
if($path==='/healthz'){header('Content-Type: text/plain; charset=utf-8');echo 'ok';exit;}
if($path==='/robots.txt'){header('Content-Type: text/plain; charset=utf-8');echo "User-agent: Googlebot\nAllow: /\nDisallow: /go$\nDisallow: /go?*\nDisallow: /go/\nDisallow: /search\nDisallow: /api/\n\nUser-agent: Googlebot-Image\nAllow: /\nDisallow: /go$\nDisallow: /go?*\nDisallow: /go/\nDisallow: /search\nDisallow: /api/\n\nUser-agent: *\nAllow: /\nDisallow: /go$\nDisallow: /go?*\nDisallow: /go/\nDisallow: /search\nSitemap: https://palv.org/sitemap.xml\n";exit;}
$pdo=db(); if(!$pdo->query("SELECT 1 FROM offers LIMIT 1")->fetchColumn())seed_demo();
if(str_starts_with($path,'/r/')){aff_handle_redirect($pdo,$path);exit;}
if($path==='/produtos'||$path==='/produtos/'){if(strtolower((string)($_SERVER['HTTP_HOST']??''))!=='aff.palv.org'){http_response_code(404);echo 'not found';exit;}aff_product_search_page($pdo);exit;}
if($path==='/feed-all.xml'||$path==='/feed-all.tsv'){
 if(!api_rate_limit(30,'feed')){http_response_code(429);header('Retry-After: 60');echo 'rate limit';exit;}
 // Complete catalog feed: every real offer in the local catalog, no
 // country/currency/quality gate (that filtered variant is
 // /merchant-feed.xml). Streamed row by row so 13k+ items stay light.
 $count=(int)$pdo->query("SELECT COUNT(*) FROM offers WHERE demo=0")->fetchColumn();
 header('Cache-Control: public, max-age=3600');
 header('X-Src-Feed-Count: '.$count);
 $st=$pdo->query("SELECT id,title,short_title,description,image,images,currency,price,old_price,brand,merchant,category,type,country,specs,video,availability,updated_at FROM offers WHERE demo=0 ORDER BY updated_at DESC");
 $row=function(array $r):array{
  $title=mb_substr(display_title($r),0,150)?:mb_substr((string)$r['title'],0,150);
  $desc=mb_substr(offer_description($r)['text']?:$title,0,5000);
  $img=merchant_image((string)($r['image']??''),(string)($r['images']??''))??'';
  $cur=strtoupper((string)($r['currency']?:'USD'));
  $price=($r['price']!==null&&(float)$r['price']>0)?number_format((float)$r['price'],2,'.','').' '.$cur:'';
  $old=($r['old_price']!==null&&(float)$r['old_price']>(float)($r['price']??0))?number_format((float)$r['old_price'],2,'.','').' '.$cur:'';
  $cond=preg_match('/refurbished|renewed/i',(string)$r['title'])?'refurbished':(preg_match('/\bused\b/i',(string)$r['title'])?'used':'new');
  $country=strtoupper(trim((string)($r['country']??'')));
  return ['id'=>'src-'.(int)$r['id'],'title'=>$title,'description'=>$desc,
   'link'=>'https://src.promo/offer/'.(int)$r['id'].'-'.slug($r['title']),
   'image_link'=>$img,'price'=>$old?:$price,'sale_price'=>$old?$price:'',
   'availability'=>(function()use($r){$a=feed_availability($r);return in_array($a,['out_of_stock','discontinued','stale'],true)?'out_of_stock':($a==='pre_order'?'preorder':($a==='back_order'?'backorder':($a==='limited'?'limited_availability':'in_stock')));})(),'brand'=>clean_utf8((string)($r['brand']?:$r['merchant'])),
   'condition'=>$cond,'google_product_category'=>merchant_google_category((string)$r['category'],(string)$r['title']),
   'shipping_country'=>($country!==''&&$country!=='GLOBAL'&&strlen($country)===2)?$country:'',
   'custom_label_0'=>clean_utf8((string)$r['merchant']),
   'custom_label_1'=>clean_utf8((string)($r['type']?:'product')),
   'custom_label_2'=>clean_utf8((string)($r['country']??''))];
 };
 if(str_ends_with($path,'.tsv')){
  header('Content-Type: text/tab-separated-values; charset=utf-8');
  $cols=['id','title','description','link','image_link','price','sale_price','availability','brand','condition','google_product_category','shipping(country)','custom_label_0','custom_label_1','custom_label_2'];
  echo implode("\t",$cols)."\n";
  while($r=$st->fetch()){$it=$row($r);$it['shipping(country)']=$it['shipping_country'];$it['shipping(price)']=$it['shipping_price']??'';
   echo implode("\t",array_map(fn($c)=>palv_tsv_cell($it[$c]??''),$cols))."\n";}
 }else{
  header('Content-Type: application/xml; charset=utf-8');
  echo '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'."\n";
  echo '<title>src.promo — all offers</title><link>https://src.promo</link><description>Complete src.promo catalog feed, every offer. Prices confirmed at the store.</description>'."\n";
  while($r=$st->fetch()){$it=$row($r);echo "<item>\n";
   foreach($it as $k=>$v){if($v==='')continue;
    if($k==='shipping_country')echo '<g:shipping><g:country>'.e($v).'</g:country></g:shipping>'."\n";
    else echo '<g:'.$k.'>'.e($v).'</g:'.$k.">\n";}
   echo "</item>\n";}
  echo '</channel></rss>'."\n";
 }
 exit;}
if($path==='/merchant-feed.xml'||$path==='/merchant-feed.tsv'){
 if(!api_rate_limit(30,'feed')){http_response_code(429);header('Retry-After: 60');echo 'rate limit';exit;}
 // Exactly the Merchant API sync list (merchant_items), including US
 // items with real AliExpress shipping fees and real sale_price
 // promotions from feed old_price, so the public feed never
 // diverges from what was submitted.
 $items=[];
 foreach(merchant_items() as $mi){
  $pa=$mi['productAttributes'];
  $ship=$pa['shipping'][0]??[];
  $row=['id'=>$mi['offerId'],'title'=>$pa['title'],'description'=>$pa['description'],
   'shipping_country'=>$ship['country']??'',
   'link'=>$pa['link'],'image_link'=>$pa['imageLink'],
   'additional_image_link'=>$pa['additionalImageLinks']??[],
   'price'=>number_format(((float)$pa['price']['amountMicros'])/1000000,2,'.','').' '.$pa['price']['currencyCode'],
   'availability'=>strtolower((string)($pa['availability']??'in_stock')),'brand'=>$pa['brand'],
   'condition'=>strtolower($pa['condition']),
   'google_product_category'=>$pa['googleProductCategory']??''];
  if(isset($pa['salePrice']))$row['sale_price']=number_format(((float)$pa['salePrice']['amountMicros'])/1000000,2,'.','').' '.$pa['salePrice']['currencyCode'];
  if(isset($ship['price']))$row['shipping_price']=number_format(((float)$ship['price']['amountMicros'])/1000000,2,'.','').' '.$ship['price']['currencyCode'];
  $items[]=$row;
 }
 header('Cache-Control: public, max-age=3600');
 header('X-Src-Feed-Count: '.count($items));
 if(str_ends_with($path,'.tsv')){
  header('Content-Type: text/tab-separated-values; charset=utf-8');
  $cols=['id','title','description','link','image_link','additional_image_link','price','sale_price','availability','brand','condition','google_product_category','shipping(country)','shipping(price)'];
  echo implode("\t",$cols)."\n";
  foreach($items as $it){$it['shipping(country)']=$it['shipping_country'];$it['shipping(price)']=$it['shipping_price']??'';$it['additional_image_link']=implode(',',(array)$it['additional_image_link']);echo implode("\t",array_map(fn($c)=>palv_tsv_cell($it[$c]??''),$cols))."\n";}
 }else{
  header('Content-Type: application/xml; charset=utf-8');
  echo '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'."\n";
  echo '<title>src.promo</title><link>https://src.promo</link><description>src.promo product feed</description>'."\n";
  foreach($items as $it){echo "<item>\n";foreach($it as $k=>$v){if($k==='shipping_country')echo '<g:shipping><g:country>'.e($v).'</g:country>'.(!empty($it['shipping_price'])?'<g:price>'.e($it['shipping_price']).'</g:price>':'').'</g:shipping>'."\n";elseif($k==='shipping_price')continue;elseif(is_array($v)){foreach($v as $vv)echo '<g:'.$k.'>'.e($vv).'</g:'.$k.">\n";}else echo '<g:'.$k.'>'.e($v).'</g:'.$k.">\n";}echo "</item>\n";}
  echo '</channel></rss>'."\n";
 }
 exit;}
if(preg_match('#^/sitemap-([a-z]+)(?:-(\d+))?\.xml(\.gz)?$#',$path,$lm)){header('Location: /sitemaps/'.$lm[1].(!empty($lm[2])?'-'.$lm[2]:'').'.xml.gz',true,301);exit;}
if(preg_match('#^/offers-(\d+)\.xml(\.gz)?$#',$path,$lm)){header('Location: /offers.'.str_pad($lm[1],4,'0',STR_PAD_LEFT).'.xml.gz',true,301);exit;}
if($path==='/sitemaps/offers-meta'){
 // Shard map for the root sitemap index (Go): every real offer lives in
 // exactly one offers-N.xml.gz shard, 1000 URLs per shard.
 $per=1000;
 $count=(int)$pdo->query("SELECT COUNT(*) FROM offers WHERE demo=0 AND ".availability_where_sql())->fetchColumn();
 $mod=$pdo->query("SELECT MAX(updated_at) FROM offers WHERE demo=0")->fetchColumn();
 header('Content-Type: application/json; charset=utf-8');
 header('Cache-Control: public, max-age=3600');
 echo json_encode(['count'=>$count,'per'=>$per,'pages'=>max(1,(int)ceil($count/$per)),'lastmod'=>palv_xml_date($mod)]);
 exit;}
if(preg_match('#^/sitemaps/(offers|videos|deals|products|stores|travel|hotels|tours|cars|coupons|countries|cities|categories)(?:-(\d+))?\.xml(\.gz)?$#',$path,$sm)||$path==='/sitemap.xml'){
 $section=$sm[1]??'deals'; $page=max(1,(int)($sm[2]??1)); $gz=!empty($sm[3]); $per=($section==='offers'||$section==='videos')?1000:10000;
 if($section==='offers'||$section==='videos'){
  // Whole catalog, sharded by id, no duplicates: offer URLs live only
  // here, never repeated in deals/products/travel/hotels/tours/cars.
  // videos = video-only sitemap (Pietro 2026-12-22): same offer URLs,
  // filtered to rows carrying a real feed video, for Search Console.
  $where=($section==='videos'?"demo=0 AND ".availability_where_sql()." AND (video LIKE 'https://%.mp4%' OR video LIKE 'https://%.webm%' OR video LIKE 'https://%.m3u8%') AND image LIKE 'https://%' AND lower(image) NOT LIKE '%placeholder%' AND lower(image) NOT LIKE '%fallback%' AND lower(image) NOT LIKE '%picsum%'":"demo=0 AND ".availability_where_sql());
  $count=(int)$pdo->query("SELECT COUNT(*) FROM offers WHERE $where")->fetchColumn();
  $pages=max(1,(int)ceil($count/$per));
  if($page>$pages){http_response_code(404);header('Content-Type: text/plain; charset=utf-8');echo 'sitemap shard not found';exit;}
  $st=$pdo->prepare("SELECT id,title,updated_at,image,images,video,description,merchant FROM offers WHERE $where ORDER BY id LIMIT ? OFFSET ?");
  $st->bindValue(1,$per,PDO::PARAM_INT);$st->bindValue(2,($page-1)*$per,PDO::PARAM_INT);$st->execute();
  // Image + video extensions (Pietro 2026-12-22): Google discovers
  // product photos/videos from the offer sitemap itself, not only by
  // crawling the page. Real feed media only: valid_image_url() drops
  // placeholders/fallbacks, valid_video_url() drops anything that is
  // not a direct https mp4/webm/m3u8 the feed/page itself published.
  // Video needs thumbnail+title+description+content_loc per Google;
  // without a real thumbnail the video tag is omitted, never faked.
  $xml='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">'."\n";
  foreach($st as $o){
   $imgs=[];
   if(valid_image_url($o['image']??''))$imgs[]=(string)$o['image'];
   $gal=json_decode((string)($o['images']??''),true);
   if(is_array($gal))foreach($gal as $u)if(valid_image_url($u)&&!in_array($u,$imgs,true))$imgs[]=(string)$u;
   $imgs=array_slice($imgs,0,5);
   $xml.='<url><loc>https://palv.org/offer/'.(int)$o['id'].'-'.e(slug($o['title'])).'</loc><lastmod>'.e(palv_xml_date($o['updated_at'])).'</lastmod>';
   // Images: direct original CDN URL, never the fly proxy (Pietro
   // 2026-12-22): fly robots/cache blocked Googlebot-Image and
   // Merchant crawling, so sitemap images go straight to the
   // partner CDN like Merchant. Video content_loc is the public
   // HLS on v.palv.org (MediaFlow transcode, Pietro 2026-12-22).
   foreach($imgs as $u)$xml.='<image:image><image:loc>'.e($u).'</image:loc><image:title>'.e(mb_substr((string)$o['title'],0,200)).'</image:title></image:image>';
   $vid=valid_video_url($o['video']??'');
   if($vid!==''&&$imgs){
    $desc=trim(preg_replace('/\s+/',' ',strip_tags((string)($o['description']??''))));
    if($desc==='')$desc=(string)$o['title'].(!empty($o['merchant'])?' at '.$o['merchant']:'');
    $xml.='<video:video><video:thumbnail_loc>'.e($imgs[0]).'</video:thumbnail_loc><video:title>'.e(mb_substr((string)$o['title'],0,100)).'</video:title><video:description>'.e(mb_substr($desc,0,500)).'</video:description><video:content_loc>https://v.palv.org/'.(int)$o['id'].'/playlist.m3u8</video:content_loc><video:publication_date>'.e(gmdate(DATE_ATOM,strtotime((string)$o['updated_at'].' UTC')?:time())).'</video:publication_date></video:video>';
   }
   $xml.='</url>'."\n";
  }
  $xml.='</urlset>'."\n";
  header('Cache-Control: public, max-age=3600');
  header('X-Palv-Sitemap-Count: '.$count);
  header('X-Palv-Sitemap-Pages: '.$pages);
  if($gz){header('Content-Type: application/gzip');echo gzencode($xml,9);}else{header('Content-Type: application/xml; charset=utf-8');echo $xml;}
  exit;
 }
 $maxmod=function($q)use($pdo){try{return palv_xml_date($pdo->query($q)->fetchColumn());}catch(Throwable $e){return gmdate('Y-m-d');}};
 $offerMod=$maxmod("SELECT MAX(updated_at) FROM offers WHERE demo=0");
 $urls=[]; $add=function($u,$m=null)use(&$urls){$urls[$u]=$m;};
 $locs=array_map(fn($l)=>slug($l),trending_locations());
 try{foreach($pdo->query("SELECT DISTINCT country FROM offers WHERE demo=0 AND country<>'' AND country<>'global'") as $c)$locs[]=slug($c['country']);}catch(Throwable $e){}
 $locs=array_values(array_unique($locs));
 $cats=[];try{foreach($pdo->query("SELECT DISTINCT category FROM offers WHERE demo=0 AND category<>''") as $c)$cats[]=slug($c['category']);}catch(Throwable $e){}
 if($section==='deals'){$add('/',$offerMod);$add('/deals',$offerMod);foreach(array_keys(product_topics()) as $t)$add('/deals/'.$t,$offerMod);}
 if($section==='products'){$add('/deals',$offerMod);}
 if($section==='stores'){$add('/stores',$offerMod);try{foreach($pdo->query("SELECT DISTINCT merchant FROM offers WHERE demo=0 AND merchant<>''") as $c)$add('/stores/'.slug($c['merchant']),$offerMod);}catch(Throwable $e){}}
 if($section==='travel'){$add('/travel',$offerMod);$add('/flights',$offerMod);foreach($locs as $l)$add('/travel/'.$l,$offerMod);}
 if($section==='hotels'){$add('/hotels',$offerMod);foreach($locs as $l)$add('/hotels/'.$l,$offerMod);}
 if($section==='tours'){$add('/tours',$offerMod);foreach($locs as $l)$add('/tours/'.$l,$offerMod);}
 if($section==='cars'){$add('/cars',$offerMod);foreach($locs as $l)$add('/cars/'.$l,$offerMod);}
 if($section==='coupons'){try{foreach($pdo->query("SELECT DISTINCT merchant FROM offers WHERE demo=0 AND merchant<>''") as $c)$add('/coupons/'.slug($c['merchant']),$offerMod);}catch(Throwable $e){}foreach(array_keys(product_topics()) as $t)$add('/coupons/'.$t,$offerMod);$add('/coupons',$maxmod("SELECT MAX(updated_at) FROM coupons"));$add('/disclosure','2026-12-20');} // palvLastmod, same fixed date as the Go sitemap index
 if($section==='countries'){foreach(['Japan','China','Brazil','United States','United Kingdom','France','Italy','Spain','Portugal','Germany','Thailand','United Arab Emirates'] as $cn){foreach(['/hotels/','/tours/','/cars/','/travel/'] as $pre)$add($pre.slug($cn),$offerMod);}try{foreach($pdo->query("SELECT DISTINCT country FROM offers WHERE demo=0 AND country<>'' AND country<>'global'") as $c){foreach(['/hotels/','/tours/','/cars/','/travel/'] as $pre)$add($pre.slug($c['country']),$offerMod);}}catch(Throwable $e){}}
 if($section==='cities'){foreach(trending_locations() as $l){foreach(['/hotels/','/tours/','/cars/','/travel/'] as $pre)$add($pre.slug($l),$offerMod);}}
 if($section==='categories'){foreach(array_keys(product_topics()) as $t){$add('/deals/'.$t,$offerMod);$add('/products/'.$t,$offerMod);}}
 // Offer URLs are listed once, in the offers-N shards above. The other
 // sections carry only their landing/category/store pages, so no URL is
 // duplicated across sitemap files.
 $urls=array_slice($urls,($page-1)*$per,$per,true);
 if($page>1&&!$urls){http_response_code(404);header('Content-Type: text/plain; charset=utf-8');echo 'sitemap shard not found';exit;}
 $xml='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
 foreach($urls as $u=>$m)$xml.='<url><loc>https://palv.org'.e($u).'</loc>'.($m?'<lastmod>'.e(palv_xml_date($m)).'</lastmod>':'').'</url>'."\n";
 $xml.='</urlset>'."\n";
 header('Cache-Control: public, max-age=3600');
 if($gz){header('Content-Type: application/gzip');echo gzencode($xml,9);}else{header('Content-Type: application/xml; charset=utf-8');echo $xml;}
 exit;}
// Affiliate exit links are for people, not crawlers: known bots (search,
// social, ad-network and consent scanners, headless tools, empty UA) get a
// neutral 403 here only, with no redirect to the store and no click
// recorded, so network stats stay clean. Public pages stay crawlable.
/* Cap captcha (self-hosted fw.palv.org, Pietro 2026-12-23): only on
   pages that really need it, the affiliate exit /go and /go/travel/*,
   never on entry/home/search/offer/login. GET shows a light dark
   interstitial: invisible Cap solves by itself, checkbox is the
   fallback. POST verifies server-side before any click is recorded
   or redirect happens. Secret lives only in the VPS .env
   (CAP_SECRET); site key is public. FAIL-OPEN by Pietro's order
   (2026-12-23, "se o fw cair, deixa os pontos voltarem"): if
   fw.palv.org is down, exits go straight to the store as before,
   nobody gets stuck. A token explicitly rejected while fw answers
   still blocks, and no token blocks while fw is healthy. */
function cap_site_key():string{return (string)(getenv('CAP_SITE_KEY')?:'4f3b7b45bc');}
function cap_base():string{return rtrim((string)(getenv('CAP_URL')?:'https://fw.palv.org'),'/');}
function req_is_src():bool{return str_ends_with(strtolower((string)($_SERVER['HTTP_HOST']??'')),'src.promo');}
function cap_public_base():string{return req_is_src()?'https://fw.src.promo':'https://fw.palv.org';}
function site_base():string{return req_is_src()?'https://src.promo':'https://palv.org';}
function cap_fw_healthy():bool{
 if((string)(getenv('CAP_SECRET')?:'')==='')return false;
 $cache=__DIR__.'/data/palv-cap-health.json';
 $now=time();
 $cached=@file_get_contents($cache);
 if($cached!==false){
  $d=json_decode($cached,true);
  if(is_array($d)&&isset($d['ok'],$d['until'])&&$now<(int)$d['until'])return (bool)$d['ok'];
 }
 $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>0.7,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
  'header'=>"Accept: application/json\r\n"]]);
 $raw=@file_get_contents(cap_base().'/health',false,$ctx);
 $status=0;
 foreach($http_response_header??[] as $h){if(preg_match('#^HTTP/\S+ (\d{3})#',$h,$m))$status=(int)$m[1];}
 $ok=$raw!==false&&$status>=200&&$status<300;
 // Short cache: healthy 20s, down 10s, so recovery is picked up fast
 // and a dead fw never adds more than one 0.7s probe per window.
 @file_put_contents($cache,json_encode(['ok'=>$ok,'until'=>$now+($ok?20:10)]),LOCK_EX);
 if(!$ok){error_log('palv cap fail-open: fw.palv.org health check failed, affiliate exits bypass captcha');
  @file_put_contents(__DIR__.'/data/cap-failopen.log',gmdate('c')." health check failed, exits bypass captcha\n",FILE_APPEND|LOCK_EX);}
 return $ok;
}
/* Returns 'ok', 'invalid' (fw answered and rejected) or
   'unavailable' (network error, timeout, 5xx: fail-open). */
function cap_verify_token(string $token):string{
 $secret=(string)(getenv('CAP_SECRET')?:'');
 if($secret==='')return 'unavailable';
 if($token===''||strlen($token)>4096)return 'invalid';
 $ctx=stream_context_create(['http'=>['method'=>'POST','timeout'=>3,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
  'header'=>"Content-Type: application/json\r\nAccept: application/json\r\n",
  'content'=>json_encode(['secret'=>$secret,'response'=>$token])]]);
 $raw=@file_get_contents(cap_base().'/'.cap_site_key().'/siteverify',false,$ctx);
 $status=0;
 foreach($http_response_header??[] as $h){if(preg_match('#^HTTP/\S+ (\d{3})#',$h,$m))$status=(int)$m[1];}
 if($raw===false||$status>=500||$status===0)return 'unavailable';
 $d=json_decode($raw,true);
 if(!is_array($d)||!array_key_exists('success',$d))return 'unavailable';
 return $d['success']===true?'ok':'invalid';
}
function cap_gate(string $actionPath,string $label):void{
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  $token=(string)($_POST['cap-token']??'');
  $verdict=$token===''
   ?(cap_fw_healthy()?'invalid':'unavailable')
   :cap_verify_token($token);
  if($verdict==='unavailable'){
   error_log('palv cap fail-open: siteverify unavailable, letting affiliate exit through');
   @file_put_contents(__DIR__.'/data/cap-failopen.log',gmdate('c')." siteverify unavailable, exit let through\n",FILE_APPEND|LOCK_EX);
  }elseif($verdict!=='ok'){
   http_response_code(403);header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');
   header('Content-Type: text/plain; charset=utf-8');
   echo 'Human verification failed. Go back and try the store link again.';exit;
  }
  // Verified once, here. Original tracking params ride the POST body;
  // merge them back so click_id/subid handling below is unchanged.
  $post=$_POST;unset($post['cap-token'],$post['cap-token-checkbox']);
  $_GET=array_merge($_GET,$post);
  return;
 }
 // Fail-open: fw down means straight to the store, no interstitial.
 if(!cap_fw_healthy())return;
 $hidden='';
 foreach($_GET as $k=>$v){if(is_scalar($v))$hidden.='<input type="hidden" name="'.e((string)$k).'" value="'.e((string)$v).'">';}
 $endpoint=cap_public_base().'/'.cap_site_key().'/';
 http_response_code(200);
 header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');
 header('Content-Type: text/html; charset=utf-8');
 header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net 'unsafe-inline' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://static.palv.org; connect-src 'self' ".cap_public_base()." https://cdn.jsdelivr.net; worker-src blob:; frame-src ".cap_public_base()." blob:; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
 echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
  .'<meta name="color-scheme" content="dark"><title>Opening store — src.promo</title>'
  .'<link rel="icon" href="https://src.promo/favicon.svg">'
  .'<style>*{box-sizing:border-box}body{margin:0;min-height:100svh;display:grid;place-items:center;padding:20px;color:#ffffff;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#000000}'
  .'.card{width:min(440px,100%);padding:34px 28px 30px;text-align:center;border-radius:28px;background:linear-gradient(160deg,rgba(255,255,255,.09),rgba(255,255,255,.03));border:1px solid rgba(255,255,255,.14);box-shadow:0 30px 80px rgba(0,0,0,.55),inset 0 1px 0 rgba(255,255,255,.15);backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px)}'
  .'.brand{display:flex;align-items:center;justify-content:center;gap:10px;font-size:28px;font-weight:800;letter-spacing:-.02em}.brand img{width:34px;height:34px;border-radius:10px}.brand span{color:#ffffff}'
  .'h1{font-size:21px;margin:18px 0 8px;line-height:1.3}p{color:#d4d4d8;font-size:14px;line-height:1.55;margin:0 0 20px}'
  .'.store{display:inline-block;padding:6px 14px;border-radius:999px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.28);color:#ffffff;font-size:13px;font-weight:700;margin-bottom:4px}'
  .'cap-widget{--cap-background:rgba(255,255,255,.06);--cap-color:#ffffff;--cap-border-color:rgba(255,255,255,.2);--cap-border-radius:16px;margin:4px auto 0;display:block;width:fit-content}'
  .'.bar{height:5px;border-radius:99px;background:rgba(255,255,255,.1);overflow:hidden;margin:22px 4px 0}.bar i{display:block;height:100%;width:38%;border-radius:99px;background:#ffffff;animation:slide 1.15s ease-in-out infinite alternate}'
  .'@keyframes slide{from{transform:translateX(-30%)}to{transform:translateX(195%)}}'
  .'.ok .bar i{width:100%;animation:none;transform:none;background:linear-gradient(90deg,#34d399,#22c55e)}'
  .'.fine{margin:16px 0 0;font-size:12px;color:#8e8ea3}'
  .'.reload{margin:18px auto 0;display:block;min-height:48px;padding:12px 26px;border-radius:999px;border:1px solid rgba(255,255,255,.35);background:#ffffff;color:#000000;font:inherit;font-size:15px;font-weight:800;cursor:pointer}'
  .'.reload[hidden]{display:none}'
  .'@media(prefers-reduced-motion:reduce){.bar i{animation:none}}noscript p{color:#fca5a5}</style></head><body><main class="card" id="cap-card">'
  .'<div class="brand"><img src="https://src.promo/src-logo.svg" alt="SRC" style="width:auto;height:40px;border-radius:0"></div>'
  .'<h1>'.($label==='SRC'?'Opening checkout':'Opening '.e($label)).'<span id="dots">.</span></h1>'
    .'<p id="cap-status" role="status" aria-live="polite"></p>'
  .'<form id="cap-form" method="post" action="'.e($actionPath.($_GET?'?'.http_build_query($_GET):'')).'">'.$hidden
  .'<input type="hidden" name="cap-token" id="cap-token-field" value="">'
  .'<cap-widget id="cap-checkbox" data-cap-theme="dark" data-cap-hidden-field-name="cap-token-checkbox" data-cap-api-endpoint="'.e($endpoint).'"></cap-widget>'
  .'</form><div class="bar" aria-hidden="true"><i></i></div>'
  .'<button type="button" id="cap-reload" class="reload" hidden>Reload page</button>'
  .'<noscript><p>JavaScript is required for the human check. Enable it and reload, or browse deals at src.promo.</p></noscript>'
  .'<script src="https://cdn.jsdelivr.net/npm/cap-widget@0.1.69"></script>'
  .'<script>(function(){var form=document.getElementById("cap-form"),field=document.getElementById("cap-token-field"),'
  .'status=document.getElementById("cap-status"),card=document.getElementById("cap-card"),box=document.getElementById("cap-checkbox"),done=false;'
  .'function submit(token){if(done||!token)return;done=true;field.value=token;card.classList.add("ok");status.textContent="";setTimeout(function(){form.submit()},350)}'
  .'function probeDown(){try{var ctl=new AbortController();setTimeout(function(){ctl.abort()},3000);'
  .'fetch("'.cap_public_base().'/health",{signal:ctl.signal,cache:"no-store"}).then(function(r){if(!r.ok)throw new Error("down")}).catch(function(){'
  .'if(done)return;done=true;field.value="";status.textContent="";form.submit()})}catch(e){}}'
  .'function needTap(){if(done)return;status.textContent="";probeDown()}'
  .'box.addEventListener("solve",function(e){submit(e.detail&&e.detail.token)});'
  .'box.addEventListener("error",function(){probeDown();needTap()});'
  .'var autoTried=false;function auto(){if(autoTried||done)return;autoTried=true;try{if(box.solve){var r=box.solve();if(r&&r.then)r.then(function(t){submit(t&&(t.token||t))}).catch(needTap);return}}catch(e){}'
  .'try{var cap=new Cap({apiEndpoint:"'.e($endpoint).'"});cap.solve().then(function(r){submit(r&&r.token)}).catch(needTap)}catch(e){needTap()}}'
  .'if(window.customElements&&customElements.whenDefined){customElements.whenDefined("cap-widget").then(function(){setTimeout(auto,60)})}else{setTimeout(auto,300);setTimeout(auto,1500)}'
  .'setTimeout(needTap,20000);var dn=1,dots=document.getElementById("dots");setInterval(function(){dn=dn%3+1;dots.textContent=".".repeat(dn)},450);'
  .'var reloadBtn=document.getElementById("cap-reload");reloadBtn.addEventListener("click",function(){location.reload()});'
  .'setTimeout(function(){if(!done)reloadBtn.hidden=false},10000);})();</script>'
  .'</main></body></html>';
 exit;
}

/* Cap gate for abuse-prone writes (price alert, favorite, visual
   search): token in X-Cap-Token header, verified server-side.
   Fail-open if fw down; invalid or missing token 403 while healthy.
   Metrics: append-only log for staff review of blocks/fail-open. */
function cap_gate_api(string $action):void{
 $token=(string)($_SERVER['HTTP_X_CAP_TOKEN']??'');
 $verdict=$token===''?(cap_fw_healthy()?'invalid':'unavailable'):cap_verify_token($token);
 @file_put_contents(__DIR__.'/data/cap-metrics.log',gmdate('c')." $action $verdict\n",FILE_APPEND|LOCK_EX);
 if($verdict==='unavailable')return;
 if($verdict!=='ok'){http_response_code(403);header('Cache-Control: no-store');echo json_encode(['error'=>'human verification failed']);exit;}
}
function go_bot_block():void{
 $ua=trim((string)($_SERVER['HTTP_USER_AGENT']??''));
 if($ua!==''&&!preg_match('/bot|crawl|spider|slurp|headless|cookieyes|meta-external|meta-webindexer|facebookexternalhit|gptbot|chatgpt|claude|perplexity|googlebot|bingbot|duckduck|yandex|baidu|applebot|amazonbot|bytespider|ccbot|semrush|ahrefs|mj12|dotbot|petalbot|python|curl|wget|httpclient|okhttp|go-http|libwww|scrapy|phantom|selenium|puppeteer|playwright|lighthouse|pagespeed|gtmetrix|pingdom|uptimerobot|statuscake|preview|fetcher|validator|linkchecker|whatsapp|telegram|discord|twitterbot|linkedinbot|slackbot|embedly|pinterest|redditbot|ia_archiver|commoncrawl|dataforseo|screaming|sitebulb|actirise|sparteo|flashbid|adsbot|mediapartners|feedfetcher|validator/i',$ua))return;
 http_response_code(403);header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/plain; charset=utf-8');echo 'Affiliate links are for human visitors. Browse deals at https://src.promo/';exit;
}
if($path==='/api/checkout-session'){
 $cid=(int)($_GET['id']??0);
 $st=$pdo->prepare("SELECT * FROM offers WHERE id=?");$st->execute([$cid]);$o=$st->fetch();
 header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');
 header('Content-Type: application/json; charset=utf-8');
 if(!$o||($o['fulfillment']??'')!=='dropship'){http_response_code(404);echo json_encode(['error'=>'unavailable']);exit;}
 $sess=null;
 if(api_rate_limit(30,'checkout')){require_once __DIR__.'/whop_dynamic_checkout.php';$sess=whop_dynamic_checkout_session($o);}
 if($sess&&!empty($sess['plan_id'])){echo json_encode(['plan_id'=>(string)$sess['plan_id'],'session_id'=>$sess['session_id']??null]);}
 else{echo json_encode(['soon'=>true]);}
 exit;
}
if($path==='/checkout'){
 $cid=(int)($_GET['id']??0);
 header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');
 header('Location: https://src.promo/offer/'.$cid.'?buy=1',true,302);exit;
}
if(preg_match('#^/go/(\d+)$#',$path,$m)||($path==='/go'&&preg_match('/^\d+$/',(string)($_GET['id']??$_POST['id']??'')))){ go_bot_block(); $goId=$m[1]??(string)($_GET['id']??$_POST['id']); $st=$pdo->prepare("SELECT * FROM offers WHERE id=?");$st->execute([$goId]);$o=$st->fetch();
 if($o&&($o['fulfillment']??'')==='dropship'){
  cap_gate($path,'SRC');
  header('Cache-Control: no-store');header('X-Robots-Tag: noindex, nofollow');
  header('Location: https://src.promo/offer/'.(int)$o['id'].'?buy=1',true,302);exit;
  http_response_code(503);header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Checkout opening soon - src.promo</title></head><body style="margin:0;min-height:100svh;display:grid;place-items:center;background:#000;color:#fff;font-family:system-ui,sans-serif;text-align:center;padding:20px"><main><img src="https://src.promo/src-logo.svg" alt="SRC" style="height:40px"><h1>Checkout opening soon</h1><p style="color:#d4d4d8">Direct checkout for SRC Selected products is being set up. Please check back shortly.</p><p><a href="https://shop.src.promo" style="color:#fff">Back to SRC Shop</a></p></main></body></html>';exit;
 }
 if(!$o||$o['demo']||$o['url']==='#'||$o['url']==='#demo'){http_response_code(404);echo 'Demo offer has no affiliate link. Add a real feed key first.';exit;}
 $dest=palv_safe_https_url((string)$o['url']);
 if($dest===null){http_response_code(404);header('Cache-Control: no-store');echo 'Offer link unavailable.';exit;}
 cap_gate($path,(string)($o['merchant']?:'the store'));
 /* Attribution only with analytics consent: the client sends a
    click_id (c) plus origin fields only when consent was given.
    Without it we keep an aggregate click count for ranking and
    store no IP hash, referrer or campaign data. */
 $clickId=preg_match('/^[A-Za-z0-9_-]{8,64}$/',(string)($_GET['c']??''))?(string)$_GET['c']:'';
 $affPromoter=aff_attributed_promoter($pdo);
 if($affPromoter&&$clickId==='')$clickId='aff'.(int)$affPromoter['id'].'x'.bin2hex(random_bytes(6));
 if($clickId!==''&&!offer_is_src_store($o))$dest=affiliate_subid_url($dest,(string)$o['source'],$clickId);
 if(api_rate_limit(60,'go')){
   foreach(['ip_hash TEXT','click_id TEXT','matomo_vid TEXT','source TEXT','merchant TEXT','country TEXT','price REAL','currency TEXT','block TEXT','position INTEGER','utm_source TEXT','utm_medium TEXT','utm_campaign TEXT','referrer_host TEXT','landing TEXT','ga_client_id TEXT'] as $col){
     try{$pdo->exec("ALTER TABLE clicks ADD COLUMN $col");}catch(Throwable $ex){}
   }
   $clean=fn($k,$n=80)=>mb_substr(preg_replace('/[^A-Za-z0-9._\/-]/','',(string)($_GET[$k]??'')),0,$n);
   if($clickId!==''){
     $pdo->prepare("INSERT INTO clicks(offer_id,clicked_at,referer,click_id,source,merchant,country,price,currency,block,position,utm_source,utm_medium,utm_campaign,referrer_host,landing,matomo_vid,ga_client_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
       ->execute([$o['id'],gmdate('c'),'',$clickId,$o['source'],$o['merchant'],$o['country'],$o['price'],$o['currency'],$clean('b'),is_numeric($_GET['p']??null)?(int)$_GET['p']:null,$clean('utm_source'),$clean('utm_medium'),$clean('utm_campaign'),$clean('rh',120),$clean('lp',160),matomo_visitor_id(),ga4_client_id()]);
   }else{
     $pdo->prepare("INSERT INTO clicks(offer_id,clicked_at,referer) VALUES(?,?,?)")->execute([$o['id'],gmdate('c'),'']);
   }
   // Old-click cleanup is maintenance (CLI), never per click.
 }
 if($affPromoter&&$clickId!==''){try{try{$pdo->exec("ALTER TABLE clicks ADD COLUMN promoter_id INTEGER");}catch(Throwable $e2){}try{$pdo->exec("ALTER TABLE clicks ADD COLUMN op_click_id TEXT");}catch(Throwable $e2){}$opClick=preg_match('/^[A-Za-z0-9]{20,40}$/',(string)($_COOKIE['palv-ref-click']??''))?(string)$_COOKIE['palv-ref-click']:null;$pdo->prepare("UPDATE clicks SET promoter_id=?,op_click_id=? WHERE click_id=?")->execute([(int)$affPromoter['id'],$opClick,$clickId]);}catch(Throwable $ex){}}
 header('Cache-Control: no-store');
 header('Location: '.$dest,true,302);exit;}
/* Affiliate purchase postback: the only purchase signal palv can
   honestly record (no checkout of its own). Authenticated by a
   server-side token; test posts are flagged and never counted as
   revenue. Configure the network postback URL as
   /api/postback/{network}?token=...&click_id={subid}&transaction_id={id}
   &amount={amount}&currency={currency}&commission={commission}&status={status} */
if(preg_match('#^/api/postback/(admitad|awin|lomadee|aliexpress|travelpayouts|cj|rakuten|getyourguide)$#',$path,$m)){
 header('Content-Type: application/json');header('Cache-Control: no-store');
 $token=(string)(getenv('POSTBACK_TOKEN')?:'');
 $given=(string)($_SERVER['HTTP_X_POSTBACK_TOKEN']??($_GET['token']??''));
 if($token===''||!hash_equals($token,$given)){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'unauthorized']);exit;}
 $in=array_merge($_GET,$_POST);
 // Each network names the same fields differently (Admitad action_id/
 // order_sum/payment_sum, Awin clickref, CJ sid, Rakuten u1, AliExpress
 // dp, Travelpayouts sub_id). Accept the documented aliases so the
 // panel template only has to map macros, never rename on our side.
 $pick=function(array $keys)use($in){foreach($keys as $k)if(isset($in[$k])&&$in[$k]!=='')return $in[$k];return '';};
 $tid=mb_substr(preg_replace('/[^A-Za-z0-9._-]/','',(string)$pick(['transaction_id','id','action_id','order_id','transactionId','booking_id'])),0,80);
 if($tid===''){http_response_code(422);echo json_encode(['ok'=>false,'error'=>'transaction_id required']);exit;}
 $statusRaw=strtolower((string)$pick(['status','action_status','transaction_status'])?:'pending');
 $status=preg_match('/approv|confirm|paid|valid/',$statusRaw)?'approved':(preg_match('/declin|reject|cancel|invalid/',$statusRaw)?'declined':'pending');
 palv_transactions_table($pdo);
 $clickRaw=(string)$pick(['click_id','subid','sub_id','clickref','sid','u1','dp']);
 $clickId=preg_match('/^[A-Za-z0-9_-]{8,64}$/',$clickRaw)?$clickRaw:'';
 $amountRaw=$pick(['amount','order_amount','order_sum','sale_amount','value','booking_amount']);
 $commissionRaw=$pick(['commission','commission_amount','payment_sum','publisher_commission','earnings']);
 $currency=mb_substr(strtoupper(preg_replace('/[^A-Za-z]/','',(string)$pick(['currency','currency_code']))),0,3);
 $offerId=null;
 $matomoVid='';$gaClientId='';if($clickId!==''){try{try{$pdo->exec("ALTER TABLE clicks ADD COLUMN ga_client_id TEXT");}catch(Throwable $e2){}$st=$pdo->prepare("SELECT offer_id,matomo_vid,ga_client_id FROM clicks WHERE click_id=? LIMIT 1");$st->execute([$clickId]);$crow=$st->fetch();$offerId=$crow['offer_id']??null;$matomoVid=(string)($crow['matomo_vid']??'');$gaClientId=(string)($crow['ga_client_id']??'');}catch(Throwable $ex){}}
 $pdo->prepare("INSERT INTO affiliate_transactions(network,transaction_id,click_id,offer_id,amount,currency,commission,status,is_test,received_at) VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(network,transaction_id) DO UPDATE SET status=excluded.status,amount=excluded.amount,commission=excluded.commission,currency=excluded.currency,click_id=CASE WHEN excluded.click_id<>'' THEN excluded.click_id ELSE affiliate_transactions.click_id END,offer_id=COALESCE(excluded.offer_id,affiliate_transactions.offer_id),is_test=excluded.is_test,received_at=excluded.received_at")
  ->execute([$m[1],$tid,$clickId,$offerId,is_numeric($amountRaw)?(float)$amountRaw:null,$currency,is_numeric($commissionRaw)?(float)$commissionRaw:null,$status,(!empty($in['test'])?1:0),gmdate('c')]);
 aff_ledger_sync($pdo,$m[1],$tid,$clickId,$offerId,is_numeric($commissionRaw)?(float)$commissionRaw:null,$currency,$status,!empty($in['test']));
 if($matomoVid!==''||$gaClientId!==''){try{$ost=$pdo->prepare("SELECT title,category,merchant,country,price,brand FROM offers WHERE id=?");$ost->execute([$offerId]);$orow=$ost->fetch()?:[];}catch(Throwable $ex){$orow=[];}if($matomoVid!=='')matomo_purchase($matomoVid,$m[1],$tid,$offerId,is_numeric($amountRaw)?(float)$amountRaw:null,is_numeric($commissionRaw)?(float)$commissionRaw:null,$currency,$status,!empty($in['test']),is_array($orow)?$orow:[]);ga4_purchase($gaClientId,$m[1],$tid,$offerId,is_numeric($amountRaw)?(float)$amountRaw:null,is_numeric($commissionRaw)?(float)$commissionRaw:null,$currency,$status,!empty($in['test']),is_array($orow)?$orow:[]);}
 echo json_encode(['ok'=>true,'status'=>$status,'test'=>!empty($in['test'])]);exit;
}

if($path==='/llms.txt'||$path==='/llms-full.txt'){header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: public, max-age=3600, s-maxage=86400, stale-while-revalidate=86400');
 echo "# palv\n\n> Global deals and price comparison across partner stores, plus coupons, flights, hotels, cars and tours. palv is not the seller: checkout, payment, shipping and returns happen at the partner store. Prices are partner-provided, may change, and are confirmed at the store. Affiliate links may earn palv a commission at no extra cost to the buyer.\n\n";
 echo "## Main pages\n- [Home](https://palv.org/): hot deals and recommendations\n- [Coupons](https://palv.org/coupons)\n- [Travel](https://palv.org/travel) [Flights](https://palv.org/flights) [Hotels](https://palv.org/hotels) [Cars](https://palv.org/cars) [Tours](https://palv.org/tours)\n- Offer pages: https://palv.org/offer/{id}-{slug}\n- Category pages: https://palv.org/deals/{category}\n- Store pages: https://palv.org/stores/{store}\n- [Affiliate disclosure](https://palv.org/disclosure) [About](https://palv.org/about) [Contact](https://palv.org/contact)\n\n";
 echo "## Languages\nEnglish at the root; also pt, es, fr, de, it, ja, ko, zh, ar, hi, ru, tr, nl, pl under /{lang}/ (for example https://palv.org/pt/). Legal pages are canonical in English.\n\n";
 echo "## API and agents\n- [OpenAPI](https://palv.org/openapi.json)\n- [MCP](https://palv.org/mcp): JSON-RPC 2.0 tools search_offers, hot_deals, list_coupons, offer_history\n- Search: https://palv.org/api/search?q=laptop\n- Endpoints: /api/hot /api/products /api/offers /api/offer/{id} /api/offer/{id}/similar /api/offer/{id}/history /api/categories /api/countries /api/cities /api/coupons /api/trending /api/travel /api/hotels /api/cars /api/tours /api/locale /api/store/{slug} /api/stores\n- Public API rate limit: 120 requests/minute/IP.\n\n";
 echo "## Sitemaps\n- [Sitemap index](https://palv.org/sitemap.xml)\n- Sections under https://palv.org/sitemaps/ (products, stores, categories, travel, hotels, tours, cars, coupons, countries, cities, i18n, legal)\n\n";
 echo "## Notes for agents\n- Do not crawl /go?id= or /go/ (affiliate redirects), /search, /account or /api/ for indexing; use the API endpoints above for data.\n- Offer availability and final price are only confirmed at the partner store.\n";
 if($path==='/llms-full.txt'){
  echo "\n## Categories\n";foreach(product_topics() as $t=>$v)echo "- ".$v[0].": https://palv.org/deals/$t\n";
  echo "\n## Stores\n";foreach($pdo->query("SELECT merchant,COUNT(*) c FROM offers WHERE demo=0 GROUP BY merchant ORDER BY c DESC LIMIT 60") as $o)echo "- ".$o['merchant'].": https://palv.org/stores/".slug($o['merchant'])." (".$o['c']." offers)\n";
  echo "\n## Trending locations\n";foreach(trending_locations() as $l)echo "- $l: https://palv.org/hotels/".slug($l)." https://palv.org/tours/".slug($l)." https://palv.org/cars/".slug($l)."\n";
 }
 exit;}

if($path==='/feed.xml'){header('Content-Type: application/rss+xml; charset=utf-8');header('Cache-Control: public, max-age=3600');
 echo '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>palv — recent deals</title><link>https://palv.org/</link><description>Recent partner offers on palv.org. Prices confirmed at the store.</description>';
 foreach($pdo->query("SELECT id,title,merchant,price,currency,updated_at FROM offers WHERE demo=0 ORDER BY updated_at DESC LIMIT 50") as $o){$u='https://palv.org/offer/'.(int)$o['id'].'-'.slug($o['title']);echo '<item><title>'.htmlspecialchars($o['title'],ENT_XML1).'</title><link>'.$u.'</link><guid>'.$u.'</guid><description>'.htmlspecialchars($o['merchant'].' — '.$o['price'].' '.$o['currency'],ENT_XML1).'</description></item>';}
 echo '</channel></rss>';exit;}
function locale_countries():array{return ['US'=>['United States','USD'],'CN'=>['China','CNY'],'GB'=>['United Kingdom','GBP'],'DE'=>['Germany','EUR'],'JP'=>['Japan','JPY'],'FR'=>['France','EUR'],'CA'=>['Canada','CAD'],'AU'=>['Australia','AUD'],'BR'=>['Brazil','BRL'],'IN'=>['India','INR'],'KR'=>['South Korea','KRW'],'ES'=>['Spain','EUR'],'IT'=>['Italy','EUR'],'NL'=>['Netherlands','EUR'],'MX'=>['Mexico','MXN'],'CH'=>['Switzerland','CHF'],'PT'=>['Portugal','EUR'],'PE'=>['Peru','PEN'],'AR'=>['Argentina','ARS'],'CL'=>['Chile','CLP'],'CO'=>['Colombia','COP'],'UY'=>['Uruguay','UYU'],'PY'=>['Paraguay','PYG'],'BO'=>['Bolivia','BOB'],'EC'=>['Ecuador','USD'],'AE'=>['United Arab Emirates','AED'],'SA'=>['Saudi Arabia','SAR'],'TR'=>['Turkey','TRY'],'PL'=>['Poland','PLN'],'CZ'=>['Czech Republic','CZK'],'SE'=>['Sweden','SEK'],'NO'=>['Norway','NOK'],'DK'=>['Denmark','DKK'],'FI'=>['Finland','EUR'],'IE'=>['Ireland','EUR'],'BE'=>['Belgium','EUR'],'AT'=>['Austria','EUR'],'GR'=>['Greece','EUR'],'HU'=>['Hungary','HUF'],'RO'=>['Romania','RON'],'ID'=>['Indonesia','IDR'],'TH'=>['Thailand','THB'],'PH'=>['Philippines','PHP'],'MY'=>['Malaysia','MYR'],'SG'=>['Singapore','SGD'],'HK'=>['Hong Kong','HKD'],'NZ'=>['New Zealand','NZD'],'ZA'=>['South Africa','ZAR'],'IL'=>['Israel','ILS'],'UA'=>['Ukraine','UAH'],'GT'=>['Guatemala','GTQ'],'CR'=>['Costa Rica','CRC'],'PA'=>['Panama','USD'],'DO'=>['Dominican Republic','DOP'],'PR'=>['Puerto Rico','USD'],'VE'=>['Venezuela','VES'],'BG'=>['Bulgaria','EUR'],'HR'=>['Croatia','EUR'],'SK'=>['Slovakia','EUR'],'SI'=>['Slovenia','EUR'],'LT'=>['Lithuania','EUR'],'LV'=>['Latvia','EUR'],'EE'=>['Estonia','EUR'],'CY'=>['Cyprus','EUR'],'MT'=>['Malta','EUR'],'LU'=>['Luxembourg','EUR'],'IS'=>['Iceland','ISK'],'RS'=>['Serbia','RSD'],'BA'=>['Bosnia and Herzegovina','BAM'],'AL'=>['Albania','ALL'],'MK'=>['North Macedonia','MKD'],'MD'=>['Moldova','MDL'],'GE'=>['Georgia','GEL'],'BY'=>['Belarus','BYN'],'RU'=>['Russia','RUB'],'TW'=>['Taiwan','TWD'],'VN'=>['Vietnam','VND'],'PK'=>['Pakistan','PKR'],'BD'=>['Bangladesh','BDT'],'LK'=>['Sri Lanka','LKR'],'NP'=>['Nepal','NPR'],'KH'=>['Cambodia','KHR'],'MM'=>['Myanmar','MMK'],'KZ'=>['Kazakhstan','KZT'],'QA'=>['Qatar','QAR'],'KW'=>['Kuwait','KWD'],'OM'=>['Oman','OMR'],'BH'=>['Bahrain','BHD'],'EG'=>['Egypt','EGP'],'MA'=>['Morocco','MAD'],'TN'=>['Tunisia','TND'],'DZ'=>['Algeria','DZD'],'JO'=>['Jordan','JOD'],'NG'=>['Nigeria','NGN'],'KE'=>['Kenya','KES'],'GH'=>['Ghana','GHS'],'AO'=>['Angola','AOA'],'MZ'=>['Mozambique','MZN'],'CI'=>['Ivory Coast','XOF'],'SN'=>['Senegal','XOF'],'CM'=>['Cameroon','XAF'],'ET'=>['Ethiopia','ETB'],'TZ'=>['Tanzania','TZS'],'UG'=>['Uganda','UGX']];}
function detected_country():string{
 // Saved choice first: the palv-country cookie written by /api/pref (and the
 // country the visitor already sees) must not be overridden by the IP-based
 // guess. Browser language comes next, and the Cloudflare country is only
 // the fallback for visitors who have not expressed any preference yet.
 $ck=strtoupper(trim((string)($_COOKIE['palv-country']??'')));
 if(($_COOKIE['palv-country-manual']??'')==='1'&&isset(locale_countries()[$ck]))return $ck;
 $c=palv_trusted_cf_country();
 if($c!==''&&isset(locale_countries()[$c]))return $c;
 if(preg_match('/[-_]([A-Za-z]{2})\b/',(string)($_SERVER['HTTP_ACCEPT_LANGUAGE']??''),$m)){
   $al=strtoupper($m[1]);if(isset(locale_countries()[$al]))return $al;
 }
 if(isset(locale_countries()[$ck]))return $ck;
 return 'US';
}
function detected_language(string $dc=""):string{
 $map=['BR'=>'pt','PT'=>'pt','ES'=>'es','MX'=>'es','AR'=>'es','CL'=>'es','CO'=>'es','PE'=>'es','UY'=>'es','PY'=>'es','BO'=>'es','EC'=>'es','VE'=>'es','GT'=>'es','CR'=>'es','PA'=>'es','DO'=>'es','PR'=>'es','FR'=>'fr','BE'=>'fr','DE'=>'de','AT'=>'de','CH'=>'de','IT'=>'it','JP'=>'ja','KR'=>'ko','CN'=>'zh','HK'=>'zh','TW'=>'zh','SA'=>'ar','AE'=>'ar','EG'=>'ar','MA'=>'ar','TN'=>'ar','DZ'=>'ar','QA'=>'ar','KW'=>'ar','OM'=>'ar','BH'=>'ar','JO'=>'ar','IN'=>'hi','RU'=>'ru','BY'=>'ru','KZ'=>'ru','TR'=>'tr','NL'=>'nl','PL'=>'pl'];
 $c=$dc!==""?$dc:detected_country();
 if(isset($map[$c]))return $map[$c];
 if(preg_match('/^([A-Za-z]{2})/',trim((string)($_SERVER['HTTP_ACCEPT_LANGUAGE']??'')),$m)){
   $l=strtolower($m[1]);if(in_array($l,palv_langs(),true))return $l;
 }
 return 'en';
}
function fx_rates():array{
 $file=(getenv('SRC_DB')?dirname((string)getenv('SRC_DB')):__DIR__.'/data').'/fx-rates-v2.json';
 if(is_file($file)&&time()-filemtime($file)<43200){$j=json_decode((string)@file_get_contents($file,false,null,0,262144),true);if(!empty($j['rates']))return $j;}
 $body=fetch_url('https://api.frankfurter.dev/v1/latest?base=USD&symbols=EUR,GBP,JPY,CNY,BRL,CAD,AUD,INR,KRW,CHF,MXN,CZK,DKK,HUF,IDR,ILS,NOK,NZD,PHP,PLN,RON,SEK,SGD,THB,TRY,ZAR,HKD');
 $j=$body?json_decode($body,true):null;
 if(is_array($j)&&!empty($j['rates'])){foreach(array_values(array_unique(array_map(fn($v)=>$v[1],locale_countries()))) as $extra){if(empty($j['rates'][$extra])){$eb=fetch_url('https://open.er-api.com/v6/latest/USD');$ej=$eb?json_decode($eb,true):null;if(!empty($ej['rates'])){foreach(array_values(array_unique(array_map(fn($v)=>$v[1],locale_countries()))) as $e2){if(!empty($ej['rates'][$e2]))$j['rates'][$e2]=$ej['rates'][$e2];}}break;}}$out=['base'=>'USD','date'=>$j['date']??gmdate('Y-m-d'),'source'=>'Frankfurter (ECB)','rates'=>array_merge(['USD'=>1.0],array_map('floatval',$j['rates']))];palv_atomic_write($file,json_encode($out),0600);return $out;}
 if(is_file($file)){$j=json_decode((string)@file_get_contents($file,false,null,0,262144),true);if(!empty($j['rates']))return $j;}
 return ['base'=>'USD','date'=>null,'source'=>null,'rates'=>['USD'=>1.0]];
}
function high_ticket_categories():array{return [
 ['slug'=>'mini-pcs-laptops','label'=>'Mini PCs & laptops','terms'=>['mini pc','laptop','notebook','macbook']],
 ['slug'=>'drones-cameras','label'=>'Drones & cameras','terms'=>['drone','camera','gopro','mirrorless']],
 ['slug'=>'tvs-monitors','label'=>'TVs & monitors','terms'=>[' tv','television','oled','qled','monitor','smart screen']],
 ['slug'=>'watches','label'=>'Watches','terms'=>['watch','smartwatch']],
 ['slug'=>'e-bikes-scooters','label'=>'E-bikes & scooters','terms'=>['electric bike','e-bike','electric scooter','ebike']],
 ['slug'=>'premium-audio','label'=>'Premium audio','terms'=>['headphone','earbuds','earphone','soundbar','speaker']],
 ['slug'=>'robot-vacuums','label'=>'Robot vacuums','terms'=>['robot vacuum','vacuum cleaner']],
 ['slug'=>'smartphones-tablets','label'=>'Phones & tablets','terms'=>['smartphone','iphone','tablet','ipad']],
];}
function api_high_ticket(array $f):array{
 $rows=api_query(array_merge($f,['type'=>'product','sort'=>'high','limit'=>50,'min_price'=>90]));
 $cats=[];$seen=[];
 foreach(high_ticket_categories() as $cat){
   $offers=[];
   foreach($rows as $o){
     $t=' '.strtolower($o['title'].' '.$o['category']).' ';
     if(preg_match('/\b(custom\.|display cabinet|showcase|circuit board|motherboard|online learning|replacement|spare part)\b/',$t))continue;
     foreach($cat['terms'] as $term){if(str_contains($t,$term)){
       $key=preg_replace('/[^a-z0-9]+/','',strtolower(substr($o['title'],0,48)));
       if(isset($seen[$key]))break;
       $seen[$key]=1;$offers[]=$o;break;
     }}
     if(count($offers)>=12)break;
   }
   if($offers)$cats[]=['slug'=>$cat['slug'],'label'=>$cat['label'],'offers'=>$offers];
 }
 $flat=[];foreach($cats as $c)foreach($c['offers'] as $o)$flat[]=$o;
 usort($flat,fn($a,$b)=>($b['price']??0)<=>($a['price']??0));
 return ['categories'=>$cats,'offers'=>array_slice($flat,0,24),'min_price_usd'=>90];
}
function api_offer_row(array $r,bool $full=false):array{$r['old_price']=plausible_old($r['price'],$r['old_price']);$disc=($r['old_price']&&$r['price'])?round(100-($r['price']/$r['old_price']*100)):0;
 $desc=offer_description($r);
 $sz=$full?900:360;$images=array_map(fn($u)=>img_url($u,$sz,$sz),array_slice(offer_images($r),0,$full?12:4));
 $lang=request_lang(); $title=translate_cached(display_title($r),$lang,$full?20:10); $cat=translate_cached((string)$r['category'],$lang,5); $descText=$full?translate_cached($desc['text'],$lang,15):mb_substr($desc['text'],0,320); $specs=offer_specs($r); if($full&&$lang!=='en'){ $ts=[]; foreach($specs as $k=>$v)$ts[translate_cached((string)$k,$lang,3)]=translate_cached((string)$v,$lang,3); $specs=$ts; }
 return ['id'=>(int)$r['id'],'title'=>$title,'original_title'=>$r['title'],'lang'=>$lang,'type'=>$r['type'],'category'=>$cat,'brand'=>$r['brand'],'merchant'=>offer_display_merchant($r),'fulfillment'=>offer_fulfillment($r),'is_src_store'=>offer_is_src_store($r),'country'=>$r['country'],'ship_country'=>($r['country']&&strtolower((string)$r['country'])!=='global')?$r['country']:null,'price'=>$r['price']!==null?(float)$r['price']:null,'old_price'=>$r['old_price']!==null?(float)$r['old_price']:null,'discount_percent'=>$disc,'store_discount_percent'=>$disc,'price_signal'=>price_signal($r),'orders'=>offer_orders($r),'trending_orders'=>(offer_orders($r) ?? 0) >= 1000,'rating'=>offer_rating($r),'availability'=>offer_availability($r),'hotel_stars'=>offer_hotel_stars($r),'has_video'=>valid_video_url($r['video']??'')!=='','currency'=>$r['currency'],'image'=>img_url($r['image'],$full?900:360,$full?900:360),'images'=>$images,'description'=>$descText,'description_source'=>$desc['source'],'specs'=>$specs,'video'=>valid_video_url($r['video']??'')?:null,'video_hls'=>valid_video_url($r['video']??'')!==''?'https://v.palv.org/'.(int)$r['id'].'/playlist.m3u8':null,'url'=>site_base().'/'.($lang==='en'?'':$lang.'/').'offer/'.(int)$r['id'].'-'.slug($r['title']),'go_url'=>site_base().'/go?id='.(int)$r['id'],'updated_at'=>$r['updated_at']];}
function api_query(array $f):array{$limit=min(50,max(1,(int)($f['limit']??24)));$offset=palv_offset($f['offset']??0,1000);$where=['demo=0',"(type<>'product' OR ".availability_where_sql().")"];$args=[];if(!empty($f['travel_only']))$where[]="lower(type)<>'product' AND lower(category) IN ('flights','tours','cars','hotels','travel')";
 if(!empty($f['fulfillment'])&&in_array($f['fulfillment'],['dropship','affiliate'],true))$where[]="COALESCE(fulfillment,'affiliate')='".$f['fulfillment']."'";
 foreach(['type','category','country','merchant','brand'] as $k)if(!empty($f[$k])&&is_scalar($f[$k])){$where[]="lower($k) LIKE ? ESCAPE '\\'";$args[]=palv_like_pattern(strtolower(mb_substr((string)$f[$k],0,80)));}
 if(!empty($f['q'])&&is_scalar($f['q'])){$where[]="(lower(title) LIKE ? ESCAPE '\\' OR lower(category) LIKE ? ESCAPE '\\' OR lower(merchant) LIKE ? ESCAPE '\\' OR lower(brand) LIKE ? ESCAPE '\\')";$q=palv_like_pattern(strtolower(mb_substr((string)$f['q'],0,120)));array_push($args,$q,$q,$q,$q);}
 if(isset($f['min_price'])&&$f['min_price']!==''){$where[]='price>=?';$args[]=(float)$f['min_price'];}
 if(isset($f['max_price'])&&$f['max_price']!==''){$where[]='price<=?';$args[]=(float)$f['max_price'];}
 $sort=$f['sort']??'hot';if($sort==='hot'||$sort==='high')$where[]=hot_where_sql();
 $ship=strtoupper(substr(preg_replace('/[^A-Za-z]/','',(string)($f['ship_country']??$f['country_code']??'')),0,2));if(!isset(locale_countries()[$ship]))$ship='';
 $shipOrder='';$shipArgs=[];
 if($ship!==''){$name=strtolower(locale_countries()[$ship][0]??$ship);$where[]="(lower(country) IN (?,?) OR lower(country)='global' OR country='' OR country IS NULL)";array_push($args,strtolower($ship),$name);$shipOrder="(CASE WHEN lower(country) IN (?,?) THEN 0 ELSE 1 END) ASC,";array_push($shipArgs,strtolower($ship),$name);}
 $cityOrder='';$cityArgs=[];if(!empty($f['city'])&&is_scalar($f['city'])){$cityOrder="(CASE WHEN lower(title) LIKE ? ESCAPE '\\' OR lower(country) LIKE ? ESCAPE '\\' THEN 0 ELSE 1 END) ASC,";$cq=palv_like_pattern(strtolower(mb_substr((string)$f['city'],0,80)));array_push($cityArgs,$cq,$cq);}
 // "Hot" is the curated quality ranking, not raw store discount:
 // score a candidate pool in PHP and order it coherently. Explicit
 // discount sort keeps discount first, capped so feed-default
 // 50-65% claims cannot bury proven offers.
 if(($sort==='hot'||$sort==='discount')&&empty($f['travel_only'])){
  $poolLimit=min(600,max(200,($offset+$limit)*8));
  $st=db()->prepare("SELECT * FROM offers WHERE ".implode(' AND ',$where)." ORDER BY updated_at DESC LIMIT $poolLimit");$st->execute($args);
  $scored=[];
  foreach($st->fetchAll() as $r){
   if(($r['type']??'product')==='product'&&!showcase_ok($r))continue;
   $rank=offer_rank_score($r);
   $score=($sort==='discount'?min(0.65,store_discount_percent($r)/100)+$rank*0.35:$rank)+(offer_is_src_store($r)?2.5:0);
   $scored[]=[$score,api_offer_row($r),$r];
  }
  usort($scored,fn($a,$b)=>($b[0]<=>$a[0])?:((int)$a[2]['id']<=>(int)$b[2]['id']));
  $ordered=$sort==='hot'?diversify_scored($scored):array_map(fn($x)=>$x[1],$scored);
  return array_slice($ordered,$offset,$limit);
 }
 $order=$cityOrder.$shipOrder."(CASE WHEN fulfillment='dropship' THEN 0 ELSE 1 END) ASC,".($sort==='price'?'price ASC':($sort==='high'?'price DESC,updated_at DESC':'updated_at DESC'));
 $st=db()->prepare("SELECT * FROM offers WHERE ".implode(' AND ',$where)." ORDER BY $order LIMIT $limit OFFSET $offset");$st->execute(array_merge($args,$cityArgs,$shipArgs));
 return array_map('api_offer_row',$st->fetchAll());}
function api_offers(string $q,int $limit=24):array{return api_query(['q'=>$q,'limit'=>$limit]);}
function api_coupons(array $f=[]):array{$out=[];try{ensure_coupons();$where=["(expires_at IS NULL OR expires_at='' OR expires_at>=date('now'))"];$args=[];
 if(!empty($f['merchant'])&&is_scalar($f['merchant'])){$where[]="lower(merchant) LIKE ? ESCAPE '\\'";$args[]=palv_like_pattern(strtolower(mb_substr((string)$f['merchant'],0,80)));}
 if(!empty($f['q'])&&is_scalar($f['q'])){$where[]="(lower(title) LIKE ? ESCAPE '\\' OR lower(merchant) LIKE ? ESCAPE '\\')";$q=palv_like_pattern(strtolower(mb_substr((string)$f['q'],0,120)));array_push($args,$q,$q);}
 $limit=min(100,max(1,(int)($f['limit']??100)));
 $st=db()->prepare("SELECT source,merchant,title,code,url,terms,expires_at,updated_at FROM coupons WHERE ".implode(' AND ',$where)." ORDER BY (expires_at='' OR expires_at IS NULL),expires_at ASC,updated_at DESC LIMIT $limit");$st->execute($args);$out=$st->fetchAll();foreach($out as &$cc)$cc['url']=palv_safe_https_url((string)($cc['url']??''))??'';unset($cc);$lang=(isset($f['lang'])&&in_array($f['lang'],palv_langs(),true))?$f['lang']:request_lang();if($lang!=='en')foreach($out as &$c){$c['title']=translate_cached((string)$c['title'],$lang,8);if(!empty($c['terms']))$c['terms']=translate_cached((string)$c['terms'],$lang,4);}unset($c);}catch(Throwable $e){}return $out;}
function api_openapi():array{return palv_openapi_spec();}
if(str_starts_with($path,'/api/')||$path==='/openapi.json'){header('Content-Type: application/json; charset=utf-8');
 $palvSensitive=str_starts_with($path,'/api/account')||in_array($path,['/api/events','/api/visual-search','/api/pref','/api/recommendations'],true);
 palv_cors_headers($palvSensitive);
 header('Vary: Accept-Language, Host', false); // appended after palv_cors_headers' Vary: Origin
 header($palvSensitive?'Cache-Control: private, no-store':'Cache-Control: public, max-age=300, stale-while-revalidate=3600');
 if(($_SERVER['REQUEST_METHOD']??'GET')==='OPTIONS'){http_response_code(204);exit;}
 // Rate limit BEFORE the SWR cache: cached answers still cost a request.
 if(!palv_is_internal_refresh()&&!api_rate_limit()){http_response_code(429);header('Retry-After: 60');header('Cache-Control: no-store');echo json_encode(['error'=>'rate limit']);exit;}
 $f=[];foreach($_GET as $k=>$v)if(is_scalar($v))$f[$k]=substr((string)$v,0,200);
 if(in_array($path,['/api/hot','/api/trending','/api/recommendations'],true)){foreach(['uid'=>'HTTP_X_PALV_UID','cats'=>'HTTP_X_PALV_CATS','seen'=>'HTTP_X_PALV_SEEN'] as $k=>$h)if(!empty($_SERVER[$h]))$f[$k]=substr((string)$_SERVER[$h],0,500);}
 if(isset($f['offset']))$f['offset']=(string)palv_offset($f['offset'],1079);
 if(isset($f['limit']))$f['limit']=(string)min($path==='/api/stores'?200:50,max(1,(int)$f['limit']));
 $f['lang']=request_lang();
 foreach(['ship_country','country_code'] as $k)if(isset($f[$k])){$sc=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$f[$k]),0,2));$f[$k]=isset(locale_countries()[$sc])?$sc:'';}
 if(isset($f['currency'])&&!preg_match('/^[A-Z]{3}$/',strtoupper($f['currency'])))$f['currency']='USD';
 if($path==='/api/pref'){
   // Preference write (country/lang cookies). POST, or legacy GET only
   // with a same-site/custom-header proof: never a cross-site <img>.
   $method=$_SERVER['REQUEST_METHOD']??'GET';
   $input=$method==='POST'?(palv_json_body(4096)??[]):$f;
   $country=strtoupper(trim((string)($method==='POST'?($input['country']??$input['ship_country']??''):($_GET['country']??$_GET['ship_country']??''))));
   $lang=strtolower(trim((string)($method==='POST'?($input['lang']??''):($_GET['lang']??''))));
   $wantsWrite=$country!==''||$lang!=='';
   if($wantsWrite&&!palv_same_site_request()){http_response_code(403);echo json_encode(['error'=>'same-site request required']);exit;}
   if($wantsWrite&&$method!=='POST'&&($_SERVER['HTTP_X_PALV_REQUEST']??'')!=='1'
      &&!in_array(strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??'')),['same-origin','same-site'],true)){
     http_response_code(405);echo json_encode(['error'=>'POST required']);exit;}
   if($country!==''&&isset(locale_countries()[$country]))
     header('Set-Cookie: palv-country='.$country.'; Max-Age=31536000; Path=/; Secure; SameSite=Lax');
   if($lang!==''&&in_array($lang,palv_langs(),true))
     header('Set-Cookie: palv-lang='.$lang.'; Max-Age=31536000; Path=/; Secure; SameSite=Lax');
   echo json_encode(['country'=>isset(locale_countries()[$country])?$country:detected_country(),
     'lang'=>in_array($lang,palv_langs(),true)?$lang:request_lang()]);exit;
 }
 // Server stale-while-revalidate cache for the read-only home/search
 // endpoints: visitors never wait on a ranking recompute after the
 // first fill, and twin cold requests share one compute. Personalised
 // recommendations (uid) and account/event/visual paths never enter.
 $palvTtl=['/api/hot'=>[180,3600],'/api/trending'=>[180,3600],'/api/home-categories'=>[900,7200],
  '/api/search'=>[120,1800],'/api/suggest'=>[60,600],
  '/api/offers'=>[180,3600],'/api/products'=>[180,3600],'/api/travel'=>[180,3600],
  '/api/hotels'=>[180,3600],'/api/tours'=>[180,3600],'/api/cars'=>[180,3600],
  '/api/high-ticket'=>[180,3600],'/api/locale'=>[1800,86400],'/api/coupons'=>[300,3600],
  '/api/stores'=>[900,7200],'/api/categories'=>[3600,86400],'/api/countries'=>[3600,86400],'/api/cities'=>[3600,86400],'/api/recommendations'=>[180,3600]];
 $palvStore=preg_match('#^/api/store/([a-z0-9-]+)$#',$path,$palvSm)?$palvSm[1]:null;
 if($palvStore!==null)$palvTtl[$path]=[300,3600];
 if(isset($palvTtl[$path])&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'
    &&!(in_array($path,['/api/hot','/api/trending','/api/recommendations'],true)&&(!empty($f['uid'])||!empty($f['cats'])||!empty($f['seen'])))){
  $palvParams=[];
  foreach(['limit','offset','seed','ship_country','country_code','lang','q','sort','type','category','country','merchant','brand','min_price','max_price','city','cats','currency','all'] as $k)
    if(isset($f[$k])&&$f[$k]!=='')$palvParams[$k]=$f[$k];
  $palvDc='';
  if($path==='/api/locale'){
    $palvDc=(palv_is_internal_refresh()&&preg_match('/^[A-Z]{2}$/',(string)($f['_dc']??'')))?(string)$f['_dc']:detected_country();
    $palvParams=['_dc'=>$palvDc];
    header('Cache-Control: private, no-store');
  }
  elseif(in_array($path,['/api/hot','/api/trending','/api/home-categories','/api/search','/api/stores','/api/categories','/api/countries','/api/cities'],true)||$palvStore!==null)
    header('Cache-Control: public, max-age=120, stale-while-revalidate=600');
  elseif($path==='/api/suggest')header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
  $palvKey=(req_is_src()?'src|' : 'palv|' ).$path.($path==='/api/search'?'|v10':($path==='/api/locale'?'|v2':($path==='/api/suggest'?'|v2':''))).'|'.http_build_query($palvParams); // v10: generic topics read one fixed window per token (no repeated offers across pages)
  $palvRefresh=$path.($palvParams?'?'.http_build_query($palvParams):'');
  echo palv_swr_json($palvKey,$palvTtl[$path][0],$palvTtl[$path][1],$palvRefresh,function()use($path,$f,$palvStore,$palvDc){
    $j=fn($v)=>json_encode($v,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if($path==='/api/hot'||$path==='/api/trending')return $j(hot_deals($f));
    if($path==='/api/home-categories')return $j(home_categories($f));
    if($path==='/api/recommendations')return $j(recommendations($f));
    if($path==='/api/search')return $j(search_offers($f));
    if($path==='/api/suggest')return $j(suggest_offers($f));
    if($path==='/api/offers')return $j(['query'=>$f['q']??'','offers'=>api_query($f)]);
    if($path==='/api/high-ticket')return $j(api_high_ticket($f));
    if($path==='/api/coupons')return $j(['coupons'=>api_coupons($f)]);
    if($path==='/api/stores')return $j(api_stores($f));
    if($path==='/api/categories')return $j(['categories'=>array_keys(product_topics())]);
    if($path==='/api/countries'||$path==='/api/cities')return $j(['locations'=>trending_locations()]);
    if($palvStore!==null){$out=api_store($palvStore,$f);if(isset($out['error']))http_response_code(404);return $j($out);}
    if($path==='/api/locale'){$dc=$palvDc;$fx=fx_rates();return $j(['detected_country'=>$dc,'detected_currency'=>locale_countries()[$dc][1]??'USD','detected_language'=>detected_language($dc),'countries'=>array_map(fn($k,$v)=>['code'=>$k,'name'=>$v[0],'currency'=>$v[1]],array_keys(locale_countries()),array_values(locale_countries())),'languages'=>palv_langs(),'currencies'=>array_values(array_unique(array_map(fn($v)=>$v[1],locale_countries()))),'fx'=>$fx]);}
    $map=['/api/products'=>'product','/api/travel'=>null,'/api/hotels'=>'hotel','/api/tours'=>'tours','/api/cars'=>'car'];
    if($map[$path])$f['type']=$map[$path];
    if($path==='/api/tours')$f['category']='tours';
    if($path==='/api/travel'){$f['travel_only']=1;$f['sort']='new';}
    return $j(['offers'=>api_query($f)]);
  });
  exit;
 }
 if($path==='/openapi.json'||$path==='/api/openapi.json')echo json_encode(api_openapi(),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/docs')echo json_encode(['docs'=>'https://palv.org/openapi.json','llms'=>'https://palv.org/llms.txt','mcp'=>'https://palv.org/mcp','rate_limit'=>'120/min public, optional X-API-Key'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/suggest'){header('Cache-Control: public, max-age=60, stale-while-revalidate=300');echo json_encode(suggest_offers($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/search'){header('Cache-Control: public, max-age=120, stale-while-revalidate=600');echo json_encode(search_offers($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/flights/search'){header('Cache-Control: public, max-age=300, stale-while-revalidate=3600');$o=strtoupper(preg_replace('/[^A-Za-z]/','',(string)($f['origin']??'')));$d=strtoupper(preg_replace('/[^A-Za-z]/','',(string)($f['destination']??'')));$dep=(string)($f['departure']??'');$ret=(string)($f['return']??'');
  $validDate=fn($v)=>preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',(string)$v,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
  if(strlen($o)!==3||strlen($d)!==3||$o===$d||!$validDate($dep)||($ret!==''&&(!$validDate($ret)||$ret<$dep)))echo json_encode(['status'=>'invalid','cached'=>true,'flights'=>[]]);
  else{$cur=tp_flight_currency((string)($f['currency']??''));[$rows,$err]=tp_flights($o,$d,$dep,$ret,(string)($f['currency']??''));$flights=[];$seen=[];
   // Every field below is one the Aviasales Data API actually returns
   // (prices_for_dates): airports, stops both ways, duration to/back/total
   // and the specific-ticket link. Nothing is derived or filled in.
   foreach(is_array($rows)?$rows:[] as $r){if(!is_array($r)||!isset($r['price'])||(float)$r['price']<=0)continue;
    $link=(string)($r['link']??'');
    $row=['price'=>(float)$r['price'],'currency'=>strtoupper((string)($r['currency']??''))?:$cur,'airline'=>(string)($r['airline']??''),'flight_number'=>(string)($r['flight_number']??''),'departure_at'=>(string)($r['departure_at']??''),'return_at'=>(string)($r['return_at']??''),'transfers'=>isset($r['transfers'])?(int)$r['transfers']:null,'return_transfers'=>isset($r['return_transfers'])?(int)$r['return_transfers']:null,'duration'=>(int)($r['duration']??0),'duration_to'=>(int)($r['duration_to']??0),'duration_back'=>(int)($r['duration_back']??0),'origin'=>strtoupper((string)($r['origin']??$o)),'destination'=>strtoupper((string)($r['destination']??$d)),'origin_airport'=>strtoupper((string)($r['origin_airport']??'')),'destination_airport'=>strtoupper((string)($r['destination_airport']??'')),'link'=>(strlen($link)<=600&&!str_contains($link,'..')&&preg_match('#^/search/[A-Za-z0-9/_?&=%+.,~-]+$#',$link))?$link:''];
    $key=implode('|',[$row['price'],$row['airline'],$row['flight_number'],$row['departure_at'],$row['return_at'],$row['duration_to']]);
    if(isset($seen[$key]))continue;$seen[$key]=1;$flights[]=$row;if(count($flights)>=30)break;}
   // Cheapest first; equal prices break toward the shorter trip.
   usort($flights,fn($a,$b)=>($a['price']<=>$b['price'])?:(($a['duration_to']?:$a['duration']?:PHP_INT_MAX)<=>($b['duration_to']?:$b['duration']?:PHP_INT_MAX)));
   echo json_encode(['status'=>$err?'soon':($flights?'ok':'empty'),'source'=>'Aviasales Data API via Travelpayouts','cached'=>true,'note'=>'Cached prices found by Aviasales users in the last 48 hours; final price confirmed before payment.','count'=>count($flights),'flights'=>$flights],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}}
 elseif($path==='/api/offers')echo json_encode(['query'=>$f['q']??'','offers'=>api_query($f)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/locale'){$dc=detected_country();$fx=fx_rates();header('Cache-Control: private, no-store');echo json_encode(['detected_country'=>$dc,'detected_currency'=>locale_countries()[$dc][1]??'USD','detected_language'=>detected_language($dc),'countries'=>array_map(fn($k,$v)=>['code'=>$k,'name'=>$v[0],'currency'=>$v[1]],array_keys(locale_countries()),array_values(locale_countries())),'languages'=>palv_langs(),'currencies'=>array_values(array_unique(array_map(fn($v)=>$v[1],locale_countries()))),'fx'=>$fx],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/high-ticket')echo json_encode(api_high_ticket($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/home-categories'){header('Cache-Control: public, max-age=120, stale-while-revalidate=600');echo json_encode(home_categories($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif(str_starts_with($path,'/api/account')){header('Cache-Control: private, no-store');if(($_SERVER['REQUEST_METHOD']??'GET')==='POST')cap_gate_api('account_write');echo json_encode(account_response($path),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/events'){header('Cache-Control: no-store');echo json_encode(palv_event_response(),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/recommendations'){header('Cache-Control: private, no-store');echo json_encode(recommendations($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/hot'||$path==='/api/trending'){header((!empty($f['uid'])||!empty($f['cats'])||!empty($f['seen']))?'Cache-Control: private, no-store':'Cache-Control: public, max-age=120, stale-while-revalidate=600');echo json_encode(hot_deals($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif(in_array($path,['/api/products','/api/travel','/api/hotels','/api/tours','/api/cars'],true)){$map=['/api/products'=>'product','/api/travel'=>null,'/api/hotels'=>'hotel','/api/tours'=>'tours','/api/cars'=>'car'];if($map[$path])$f['type']=$map[$path];if($path==='/api/tours')$f['category']='tours';if($path==='/api/travel'){$f['travel_only']=1;$f['sort']='new';}echo json_encode(['offers'=>api_query($f)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/guides'||str_starts_with($path,'/api/guides/')){http_response_code(404);echo json_encode(['error'=>'not found'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/visual-search'){header('Cache-Control: private, no-store');
   $palvKey=getenv('PALV_API_KEY')?:'';
   if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&!palv_same_site_request()
      &&!($palvKey!==''&&hash_equals($palvKey,(string)($_SERVER['HTTP_X_API_KEY']??'')))){
     http_response_code(403);echo json_encode(['error'=>'same-site request required']);exit;}
   if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&!($palvKey!==''&&hash_equals($palvKey,(string)($_SERVER['HTTP_X_API_KEY']??''))))cap_gate_api('visual_search');$vr=visual_search_response();if(!empty($vr['error']))http_response_code(422);echo json_encode($vr,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  elseif(preg_match('#^/api/store/([a-z0-9-]+)$#',$path,$sm)){$out=api_store($sm[1],$f);if(isset($out['error'])){http_response_code(404);header('Cache-Control: no-store');}else header('Cache-Control: public, max-age=120, stale-while-revalidate=600');echo json_encode($out,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/stores'){header('Cache-Control: public, max-age=300, stale-while-revalidate=1800');echo json_encode(api_stores($f),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 elseif($path==='/api/coupons')echo json_encode(['coupons'=>api_coupons($f)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/categories')echo json_encode(['categories'=>array_keys(product_topics())],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif($path==='/api/countries'||$path==='/api/cities')echo json_encode(['locations'=>trending_locations()],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
 elseif(preg_match('#^/api/offer/(\d+)(/(similar|history))?$#',$path,$m)){$st=db()->prepare("SELECT * FROM offers WHERE id=? AND demo=0");$st->execute([$m[1]]);$o=$st->fetch();if(!$o){http_response_code(404);echo json_encode(['error'=>'not found'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  elseif(($m[3]??'')==='history'){$st=db()->prepare("SELECT price,currency,seen_at FROM price_history WHERE offer_id=? ORDER BY seen_at DESC LIMIT 60");$st->execute([$m[1]]);echo json_encode(['offer'=>api_offer_row($o),'history'=>$st->fetchAll()],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  elseif(($m[3]??'')==='similar'){
   // Same product in other stores + honest similars. Relevance is a
   // hard gate (product kind + inferred category, see
   // similar_relevance): a coat never mixes with consoles or fascia
   // guns, and hot deals never fill this grid (2026-12-22).
   $mine=array_flip(offer_title_tokens($o));$limit=min(24,max(1,(int)($_GET['limit']??12)));$offset=palv_offset($_GET['offset']??0,500);
   $srcUsd=price_usd_approx($o['price']??0,$o['currency']??'USD');
   $st=db()->prepare("SELECT id,source,type,title,brand,category,price,currency,old_price,image,images,url,merchant,country,description,specs,video,img_hash,availability,updated_at,fulfillment FROM offers WHERE demo=0 AND id!=? AND type=? AND price IS NOT NULL AND ".availability_where_sql()." ORDER BY updated_at DESC LIMIT 3000");$st->execute([$o['id'],$o['type']]);
   $same=[];$scored=[];$known=[(int)$o['id']=>1];
   foreach($st->fetchAll() as $r){
     if($o['type']==='product'&&price_usd_approx($r['price'],$r['currency']??'USD')<12)continue;
     if($o['type']==='product'&&(is_fee_junk_title((string)$r['title'])||!offer_has_real_image($r)))continue;
     $theirs=array_flip(offer_title_tokens($r));$shared=array_intersect_key($mine,$theirs);
     $union=count($mine+$theirs);$jac=$union?count($shared)/$union:0;
     $model=0;foreach(array_keys($shared) as $w)if(preg_match('/\d/',(string)$w)&&strlen((string)$w)>=3)$model++;
     $isSame=$jac>=0.42||($model>=1&&$jac>=0.28&&count($shared)>=3)||($model>=2&&count($shared)>=3);
     if($isSame){$same[]=$r;$known[(int)$r['id']]=1;continue;}
     if($o['type']==='product'&&!showcase_big_merchant($r))continue;
     $rel=similar_relevance($o,$r,count($shared));
     if($rel===null)continue;
     $usd=price_usd_approx($r['price'],$r['currency']??'USD');
     $ratio=($srcUsd>0&&$usd>0)?$usd/$srcUsd:1;
     if($ratio<0.22||$ratio>4.5)continue;
     $score=$rel+count($shared)*3+$jac*20+$model*4+(offer_is_src_store($r)?25:0);
     if(!empty($o['brand'])&&strtolower((string)$o['brand'])===strtolower((string)($r['brand']??'')))$score+=6;
     $score+=max(0,5-abs(log(max(0.01,$ratio)))*3);
     if(!empty($o['img_hash'])&&!empty($r['img_hash']))$score+=max(0,6-hamming((string)$o['img_hash'],(string)$r['img_hash'])/5);
     $scored[]=[$score,$r];$known[(int)$r['id']]=1;
   }
   // Image/text neighbours from Qdrant, same relevance gate: photo
   // similarity boosts real similars, it never admits another kind.
   $qi=0;foreach(offers_by_ids(qdrant_neighbor_ids((int)$o['id'],80)) as $row){
     if(isset($known[(int)$row['id']]))continue;
     $raw=$row;$raw['title']=(string)($row['original_title']??$row['title']??'');
     if(($o['type']??'product')==='product'&&(!showcase_ok($raw)||!showcase_big_merchant($row)))continue;
     $rel=similar_relevance($o,$raw,2);if($rel===null)continue;
     $usd=price_usd_approx($row['price']??0,$row['currency']??'USD');
     $ratio=($srcUsd>0&&$usd>0)?$usd/$srcUsd:1;
     if($ratio<0.22||$ratio>4.5)continue;
     $scored[]=[$rel+6-$qi*0.15,$row];$known[(int)$row['id']]=1;$qi++;
   }
   usort($same,fn($a,$b)=>((offer_is_src_store($b)?1:0)<=>(offer_is_src_store($a)?1:0))?:(price_usd_approx($a['price'],$a['currency']??'USD')<=>price_usd_approx($b['price'],$b['currency']??'USD')));
   usort($scored,fn($a,$b)=>($b[0]<=>$a[0])?:((int)$a[1]['id']<=>(int)$b[1]['id']));
   $scored=array_slice($scored,0,96);$simTotal=count($scored);$sim=array_map(fn($x)=>api_offer_row($x[1]),array_slice($scored,$offset,$limit));
   $sameOut=array_map(fn($r)=>api_offer_row($r),array_slice($same,0,20));
   echo json_encode(['offer'=>api_offer_row($o),'same_product'=>$sameOut,'similar'=>$sim,'offers'=>$sim,'offset'=>$offset,'total'=>$simTotal,'has_more'=>($offset+count($sim))<$simTotal],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
  else{$o=enrich_offer_detail($o);echo json_encode(['offer'=>api_offer_row($o,true)],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}}
 else{http_response_code(404);echo json_encode(['error'=>'not found','docs'=>'https://palv.org/openapi.json'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
 exit;}
if($path==='/mcp'){header('Content-Type: application/json; charset=utf-8');palv_cors_headers(false);header('Access-Control-Allow-Methods: POST, OPTIONS',true);header('Access-Control-Allow-Headers: Content-Type, Accept, Mcp-Protocol-Version, Authorization, X-API-Key',true);header('Cache-Control: no-store');
 if(($_SERVER['REQUEST_METHOD']??'GET')==='OPTIONS'){http_response_code(204);exit;}
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){header('Allow: POST, OPTIONS');http_response_code(405);echo json_encode(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32600,'message'=>'POST required']]);exit;}
 if(!api_rate_limit()){http_response_code(429);echo json_encode(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32000,'message'=>'rate limit']]);exit;}
 $raw=palv_read_body(65536);if($raw===null){http_response_code(413);echo json_encode(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32600,'message'=>'request too large']]);exit;}
 $req=json_decode($raw===''?'{}':$raw,true);
 $reqShape=json_decode($raw===''?'{}':$raw,false);
 $id=(is_array($req)&&(is_string($req['id']??null)||is_int($req['id']??null)))?$req['id']:null;
 $mcpErr=function(int $code,string $msg)use($id){echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$msg]],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;};
 if(!is_array($req)||($req['jsonrpc']??'2.0')!=='2.0'||!is_string($req['method']??null))$mcpErr(-32600,'invalid request');
 $method=$req['method'];
 $tools=[['name'=>'search_offers','description'=>'Search palv offers by keyword or natural language. Same pipeline as /api/search: keyword + semantic over one canonical window of at most 1,080 offers; the maximum offset is 1,079 and larger values are limited to 1,079. The response includes truncated=true when the candidate window is limited. category filters the feed category (case-insensitive substring); country is the shipping country (alpha-2 code or full English name).','inputSchema'=>['type'=>'object','additionalProperties'=>false,'properties'=>['q'=>['type'=>'string','maxLength'=>120],'type'=>['type'=>'string','enum'=>['product','hotel','car','tours','flights','travel','service']],'category'=>['type'=>'string','maxLength'=>80,'description'=>'Feed category filter, case-insensitive substring'],'country'=>['type'=>'string','maxLength'=>80,'description'=>'Shipping country, alpha-2 code or full English name'],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>50],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>1079,'description'=>'Maximum offset is 1,079; larger values are limited to 1,079.'],'lang'=>['type'=>'string','maxLength'=>8,'description'=>'Two-letter language code (en, pt, es, fr, de, it, ja, ko, zh, ar, hi, ru, tr, nl, pl). Variants such as pt-BR or PT are accepted and normalized; an unknown code uses the request language (?lang=) or English.']]]],['name'=>'hot_deals','description'=>'Trending biggest discount','inputSchema'=>['type'=>'object','additionalProperties'=>false,'properties'=>['limit'=>['type'=>'integer','minimum'=>1,'maximum'=>50],'offset'=>['type'=>'integer','minimum'=>0,'maximum'=>1000]]]],['name'=>'list_coupons','description'=>'List coupon codes','inputSchema'=>['type'=>'object','additionalProperties'=>false,'properties'=>['q'=>['type'=>'string','maxLength'=>120],'merchant'=>['type'=>'string','maxLength'=>80],'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100],'lang'=>['type'=>'string','maxLength'=>8,'description'=>'Two-letter language code (en, pt, es, fr, de, it, ja, ko, zh, ar, hi, ru, tr, nl, pl). Variants such as pt-BR or PT are accepted and normalized; an unknown code uses the request language (?lang=) or English.']]]],['name'=>'offer_history','description'=>'Price history by offer id','inputSchema'=>['type'=>'object','additionalProperties'=>false,'properties'=>['id'=>['type'=>'integer','minimum'=>1]],'required'=>['id']]]];
 if(str_starts_with($method,'notifications/')){http_response_code(204);exit;}
 if($method==='initialize'){
   $pv=(string)($req['params']['protocolVersion']??'2024-11-05');
   if(!in_array($pv,['2024-11-05','2025-03-26','2025-06-18'],true))$pv='2024-11-05';
   $res=['protocolVersion'=>$pv,'capabilities'=>['tools'=>new stdClass],'serverInfo'=>['name'=>'palv','version'=>'1.0']];
 }
 elseif($method==='tools/list')$res=['tools'=>$tools];
 elseif($method==='tools/call'){
 $paramsShape=(is_object($reqShape)&&isset($reqShape->params)&&is_object($reqShape->params))?$reqShape->params:null;
 $hasArgs=$paramsShape!==null&&property_exists($paramsShape,'arguments');
 $rawArgs=$hasArgs?$paramsShape->arguments:null;
 if($hasArgs&&$rawArgs!==null&&!is_object($rawArgs))$mcpErr(-32602,'invalid argument: arguments');
 $args=($hasArgs&&is_object($rawArgs)&&is_array($req['params']['arguments']??null))?$req['params']['arguments']:[];
 $name=$req['params']['name']??'';
 $allowed=['search_offers'=>['q','type','category','country','limit','offset','lang'],
   'hot_deals'=>['limit','offset'],'list_coupons'=>['q','merchant','limit','lang'],'offer_history'=>['id']];
 if(!is_string($name)||!isset($allowed[$name]))$mcpErr(-32602,'unknown tool');
 foreach($args as $k=>$v){
   if(!in_array($k,$allowed[$name],true))$mcpErr(-32602,'invalid argument: '.$k);
 }
 foreach(['q'=>120,'category'=>80,'country'=>80,'merchant'=>80] as $field=>$maxLen){
   if(!array_key_exists($field,$args))continue;
   if(!is_string($args[$field])||mb_strlen($args[$field])>$maxLen)$mcpErr(-32602,'invalid argument: '.$field);
 }
 if(array_key_exists('type',$args)&&(!is_string($args['type'])||!in_array($args['type'],['product','hotel','car','tours','flights','travel','service'],true)))$mcpErr(-32602,'invalid argument: type');
 if(array_key_exists('lang',$args)){
   if(!is_string($args['lang']))$mcpErr(-32602,'invalid argument: lang');
   $langNorm=strtolower(substr(preg_replace('/[^A-Za-z]/','',$args['lang']),0,2));
   $args['lang']=in_array($langNorm,palv_langs(),true)?$langNorm:request_lang();
 }
 foreach(['limit','offset','id'] as $field)if(array_key_exists($field,$args)&&!is_int($args[$field]))$mcpErr(-32602,'invalid argument: '.$field);
 if(array_key_exists('limit',$args)){
   $maxLimit=$name==='list_coupons'?100:50;
   if($args['limit']<1||$args['limit']>$maxLimit)$mcpErr(-32602,'limit must be between 1 and '.$maxLimit);
 }
 if(array_key_exists('offset',$args)){
   if($args['offset']<0)$mcpErr(-32602,'invalid argument: offset');
   if($name==='search_offers')$args['offset']=min(1079,$args['offset']);
   elseif($args['offset']>1000)$mcpErr(-32602,'invalid argument: offset');
 }
  $effectiveLang=array_key_exists('lang',$args)?$args['lang']:request_lang();
  if($name==='list_coupons'){$args['lang']=$effectiveLang;$data=['coupons'=>api_coupons($args)];}
  elseif($name==='hot_deals')$data=hot_deals($args);
  elseif($name==='offer_history'){
    if((int)($args['id']??0)<=0)$mcpErr(-32602,'id required');
    $st=db()->prepare("SELECT * FROM offers WHERE id=? AND demo=0");
    $st->execute([(int)$args['id']]);$o=$st->fetch();
    if(!$o)$mcpErr(-32602,'offer not found');
    $st=db()->prepare("SELECT price,currency,seen_at FROM price_history WHERE offer_id=? ORDER BY seen_at DESC LIMIT 60");
    $st->execute([(int)$args['id']]);$data=['offer'=>api_offer_row($o),'history'=>$st->fetchAll()];
  }
  elseif($name==='search_offers'){$args['lang']=$effectiveLang;$data=search_offers($args);}
  else $mcpErr(-32602,'unknown tool');
  $res=['content'=>[['type'=>'text','text'=>json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)]],'structuredContent'=>$data];
 }
 elseif($method==='ping')$res=new stdClass;
 else $mcpErr(-32601,'method not found');
 echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'result'=>$res],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
if($path==='/ads.txt'){header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: public, max-age=300, must-revalidate');readfile(__DIR__.'/ads.txt');exit;}

function tg_icon(string $name,string $cls=''):string{$paths=['fire'=>'<path d="M12 3c1 3-2 4-2 7a4 4 0 0 0 8 0c0-1-.5-2-1-3 2 1 3 3 3 5a8 8 0 1 1-16 0c0-5 6-6 8-9z"/>','plane'=>'<path d="M3 12l18-7-5 14-4-5-9-2z"/><path d="M12 14l9-9"/>','hotel'=>'<rect x="5" y="4" width="14" height="17"/><path d="M9 8h2M13 8h2M9 12h2M13 12h2M10 21v-4h4v4"/>','car'=>'<path d="M4 16l2-6h12l2 6M4 16h16v4h-3v-2H7v2H4z"/><circle cx="7.5" cy="16" r="1"/><circle cx="16.5" cy="16" r="1"/>','ticket'=>'<path d="M4 8h16v3a2 2 0 0 0 0 4v3H4v-3a2 2 0 0 0 0-4z"/><path d="M14 8v10" stroke-dasharray="2 2"/>','tag'=>'<path d="M4 4h8l8 8-8 8-8-8z"/><circle cx="8" cy="8" r="1.5"/>','gift'=>'<rect x="4" y="10" width="16" height="10"/><path d="M12 10v10M4 6h16v4H4zM12 6a3 3 0 1 1 3-3c0 2-3 3-3 3zm0 0a3 3 0 1 0-3-3c0 2 3 3 3 3z"/>','search'=>'<circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/>','camera'=>'<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>','laptop'=>'<rect x="5" y="5" width="14" height="10"/><path d="M3 19h18l-2-4H5z"/>','phone'=>'<rect x="7" y="3" width="10" height="18" rx="2"/><path d="M11 18h2"/>','watch'=>'<circle cx="12" cy="12" r="6"/><path d="M12 9v3l2 2M9 3h6l-1 3H10zM9 21h6l-1-3H10z"/>','cosmetic'=>'<path d="M10 3h4v6h-4zM8 9h8v12H8z"/>','shoe'=>'<path d="M3 16c4 0 7-1 9-4l2 3h7v4H3z"/><path d="M3 19h18"/>','fitness'=>'<path d="M7 8v8M17 8v8M4 10v4M20 10v4M7 12h10"/>','bike'=>'<circle cx="6" cy="17" r="4"/><circle cx="18" cy="17" r="4"/><path d="M6 17l4-8h5l3 8M10 9H7"/>','tv'=>'<rect x="3" y="6" width="18" height="13"/><path d="M9 22h6"/>','home'=>'<path d="M4 11l8-7 8 7M6 10v10h12V10"/>','gem'=>'<path d="M7 4h10l3 5-8 11L4 9z"/><path d="M4 9h16M12 20L9 9l3-5 3 5z"/>','bag'=>'<path d="M5 8h14l-1 13H6z"/><path d="M9 8a3 3 0 0 1 6 0"/>','headphones'=>'<path d="M4 15v-3a8 8 0 0 1 16 0v3"/><rect x="3" y="14" width="4" height="7"/><rect x="17" y="14" width="4" height="7"/>','gaming'=>'<rect x="3" y="8" width="18" height="10" rx="5"/><path d="M8 11v4M6 13h4"/><circle cx="16" cy="12" r=".8"/><circle cx="18.5" cy="14.5" r=".8"/>','software'=>'<rect x="4" y="4" width="16" height="16"/><path d="m9 9-3 3 3 3M15 9l3 3-3 3"/>','compass'=>'<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5z"/><circle cx="12" cy="12" r=".8"/>'];$d=$paths[$name]??'<path d="M12 3l2 7 7 2-7 2-2 7-2-7-7-2 7-2z"/>';return '<span class="tg-emoji'.$cls.'"'.(in_array($name,['compass'],true)?'':' data-tg="'.$name.'"').' aria-hidden="true"><span class="tg-fallback"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'.$d.'</svg></span></span>';}
function flag_icon(string $loc):string{$m=['japan'=>'jp','tokyo'=>'jp','china'=>'cn','beijing'=>'cn','shanghai'=>'cn','rome'=>'it','milan'=>'it','italy'=>'it','paris'=>'fr','france'=>'fr','dubai'=>'ae','united-arab-emirates'=>'ae','lisbon'=>'pt','portugal'=>'pt','new-york'=>'us','united-states'=>'us','london'=>'gb','united-kingdom'=>'gb','bangkok'=>'th','thailand'=>'th','sao-paulo'=>'br','rio-de-janeiro'=>'br','brazil'=>'br','spain'=>'es','germany'=>'de','barcelona'=>'es','madrid'=>'es','berlin'=>'de','munich'=>'de'];$c=$m[slug($loc)]??'';$f=['jp'=>'<rect width="24" height="16" fill="#fff"/><circle cx="12" cy="8" r="3.4" fill="#bc002d"/>','cn'=>'<rect width="24" height="16" fill="#de2910"/><path d="M5 2l.9 2.7L8.7 5H5.9l.9 2.7L5 6l-1.8 1.7L4.1 5H1.3l2.8-.3z" fill="#ffde00"/>','it'=>'<rect width="8" height="16" fill="#009246"/><rect x="8" width="8" height="16" fill="#fff"/><rect x="16" width="8" height="16" fill="#ce2b37"/>','fr'=>'<rect width="8" height="16" fill="#0055a4"/><rect x="8" width="8" height="16" fill="#fff"/><rect x="16" width="8" height="16" fill="#ef4135"/>','ae'=>'<rect width="24" height="5.4" fill="#00732f"/><rect y="5.4" width="24" height="5.3" fill="#fff"/><rect y="10.7" width="24" height="5.3" fill="#000"/><path d="M0 0h7l-2 8 2 8H0z" fill="#ff0000"/>','pt'=>'<rect width="10" height="16" fill="#046a38"/><rect x="10" width="14" height="16" fill="#da291c"/><circle cx="10" cy="8" r="3" fill="#ffe900"/>','us'=>'<rect width="24" height="16" fill="#fff"/><path d="M0 0h24v2.3H0zM0 4.6h24v2.3H0zM0 9.2h24v2.3H0zM0 13.8h24V16H0z" fill="#b22234"/><rect width="11" height="8.6" fill="#3c3b6e"/><circle cx="3" cy="2.5" r=".8" fill="#fff"/><circle cx="7" cy="2.5" r=".8" fill="#fff"/><circle cx="5" cy="5.5" r=".8" fill="#fff"/>','gb'=>'<rect width="24" height="16" fill="#012169"/><path d="M0 0l24 16M24 0L0 16" stroke="#fff" stroke-width="3"/><path d="M0 0l24 16M24 0L0 16" stroke="#c8102e" stroke-width="1.2"/><path d="M12 0v16M0 8h24" stroke="#fff" stroke-width="5"/><path d="M12 0v16M0 8h24" stroke="#c8102e" stroke-width="3"/>','th'=>'<rect width="24" height="16" fill="#a51931"/><rect y="2.7" width="24" height="10.6" fill="#fff"/><rect y="5.3" width="24" height="5.4" fill="#2d2a4a"/>','br'=>'<rect width="24" height="16" fill="#009c3b"/><path d="M12 1.5L22 8 12 14.5 2 8z" fill="#ffdf00"/><circle cx="12" cy="8" r="3" fill="#002776"/>','es'=>'<rect width="24" height="16" fill="#aa151b"/><rect y="4" width="24" height="8" fill="#f1bf00"/>','de'=>'<rect width="24" height="5.4" fill="#000"/><rect y="5.4" width="24" height="5.3" fill="#dd0000"/><rect y="10.7" width="24" height="5.3" fill="#ffce00"/>'];$inner=$f[$c]??'<rect width="24" height="16" fill="#1677ff"/><circle cx="12" cy="8" r="5" fill="none" stroke="#fff" stroke-width="1.6"/><path d="M7 8h10M12 3c2 3 2 7 0 10M12 3c-2 3-2 7 0 10" fill="none" stroke="#fff" stroke-width="1.2"/>';return '<span class="flag-ico" aria-hidden="true">'.($c?'<img src="https://static.palv.org/flags/4x3/'.$c.'.svg?v=20261218static" alt="" loading="lazy" onerror="this.remove()">':'').'<svg viewBox="0 0 24 16">'.$inner.'</svg></span>';}
function topic_icon(string $k):string{$m=['tech'=>'laptop','laptops'=>'laptop','phones'=>'phone','watches'=>'watch','cameras'=>'camera','headphones'=>'headphones','gaming'=>'gaming','e-bikes'=>'bike','tvs'=>'tv','home'=>'home','cosmetic'=>'cosmetic','fashion'=>'shoe','fitness'=>'fitness','software'=>'software','jewelry'=>'gem','bags'=>'bag'];return $m[$k]??'tag';}
function travel_icon(string $type):string{return ['flights'=>'plane','hotels'=>'hotel','cars'=>'car','tours'=>'ticket','travel'=>'plane','bookings'=>'hotel'][$type]??'plane';}
function product_topics():array{return [
 'tech'=>['Tech','laptop phone smartphone tablet computer gadget electronics'],
 'laptops'=>['Laptops','laptop notebook macbook'],
 'phones'=>['Phones','phone smartphone iphone galaxy'],
 'watches'=>['Watches','watch automatic sapphire'],
 'cameras'=>['Cameras','camera lens drone'],
 'headphones'=>['Headphones','headphone earbuds audio'],
 'gaming'=>['Gaming','gaming console controller gpu'],
 'e-bikes'=>['E-bikes','e-bike ebike scooter'],
 'tvs'=>['TVs','tv television oled'],
 'home'=>['Home','sofa furniture appliance kitchen air fryer'],
 'cosmetic'=>['Cosmetic','cosmetic skincare perfume beauty'],
 'fashion'=>['Fashion','fashion shoes bag sneakers'],
 'fitness'=>['Fitness','fitness treadmill bike gym'],
 'tablets'=>['Tablets','tablet ipad'],'desktops'=>['Desktops','desktop pc computer'],'monitors'=>['Monitors','monitor display'],'consoles'=>['Consoles','console playstation xbox nintendo'],'drones'=>['Drones','drone'],'smartwatches'=>['Smartwatches','smartwatch apple watch'],'jewelry'=>['Jewelry','jewelry gold diamond'],'bags'=>['Bags','bag handbag backpack'],'shoes'=>['Shoes','shoes sneakers'],'furniture'=>['Furniture','sofa furniture'],'mattresses'=>['Mattresses','mattress'],'appliances'=>['Appliances','appliance refrigerator washer'],'kitchen'=>['Kitchen','kitchen air fryer'],'beauty'=>['Beauty','beauty skincare'],'perfume'=>['Perfume','perfume fragrance'],'sports'=>['Sports','sports fitness'],'bikes'=>['Bikes','bike bicycle'],'scooters'=>['Scooters','scooter electric'],'tools'=>['Tools','tools drill'],'software'=>['Software','software vpn hosting'],'courses'=>['Courses','course online'],'baby'=>['Baby','baby stroller'],'pets'=>['Pets','pet'],'garden'=>['Garden','garden'],'lighting'=>['Lighting','lamp lighting'],'audio'=>['Audio','speaker audio'],'printers'=>['Printers','printer'],'networking'=>['Networking','router wifi'],'storage'=>['Storage','ssd storage'],'components'=>['Components','gpu cpu motherboard'],
];}
function trending_locations():array{return ['Japan','China','Rome','Paris','Dubai','Lisbon','Milan','New York','London','Bangkok','São Paulo','Rio de Janeiro'];}
function topic_offers(string $term,int $limit=24):array{
 // no live API per topic on home render: catalog only, search stays live on demand$words=array_filter(preg_split('/\s+/',strtolower($term)));
 $rows=db()->query("SELECT * FROM offers WHERE demo=0 ORDER BY (CASE WHEN old_price>price AND old_price>0 THEN (old_price-price)/old_price ELSE 0 END) DESC,updated_at DESC LIMIT 200")->fetchAll();
 $out=[];foreach($rows as $r){$hay=strtolower($r['title'].' '.$r['category'].' '.$r['brand'].' '.$r['merchant']);foreach($words as $w)if(strlen($w)>2&&str_contains($hay,$w)){$out[]=$r;break;}if(count($out)>=$limit)break;}
 return $out;}
function layout(string $title,string $desc,string $body):void{
 header('Content-Type: text/html; charset=utf-8');header('Cache-Control: public, max-age=60, s-maxage=300, stale-while-revalidate=86400');$body=str_replace('__YEAR__',date('Y'),$body);
 echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).'</title><meta name="description" content="'.e($desc).'"><link rel="preconnect" href="https://static.palv.org" crossorigin><link rel="preconnect" href="https://p.palv.org" crossorigin><link rel="dns-prefetch" href="https://p.palv.org"><link rel="icon" href="https://static.palv.org/brand/p.svg"><link rel="stylesheet" href="https://static.palv.org/css/bootstrap.css?v=20261218static"><link rel="stylesheet" href="https://static.palv.org/css/bootstrap-responsive.css?v=20261218static"><style>*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;color:#e8e8e8;background:#101012;background-image:radial-gradient(900px 420px at 85% -80px,rgba(124,58,237,.28),transparent 60%),radial-gradient(700px 360px at 0 0,rgba(14,165,233,.16),transparent 55%)}a{color:#7cc7ff}.top{position:sticky;top:0;z-index:20;display:flex;gap:20px;align-items:center;flex-wrap:wrap;padding:12px clamp(16px,4vw,44px);background:rgba(18,18,20,.92);backdrop-filter:blur(10px);border-bottom:1px solid #2c2c30}.brand{display:flex;gap:10px;align-items:center;font-size:24px;font-weight:700;color:#fff;text-decoration:none}.brand img{height:30px}.top nav{margin-left:auto}.top nav a{color:#ddd;padding:8px 11px;border-radius:4px;text-decoration:none}.top nav a:hover{background:#242428;color:#fff}main{max-width:1120px;margin:auto;padding:28px 20px 64px}.hero{padding:56px clamp(22px,5vw,56px);margin-bottom:28px;background:linear-gradient(145deg,#23232b,#151519 65%);border:1px solid #34343c;border-radius:10px;box-shadow:0 24px 60px rgba(0,0,0,.35)}.eyebrow{letter-spacing:.16em;text-transform:uppercase;color:#a78bfa;font-size:12px;font-weight:700}.hero h1{font-size:clamp(40px,6vw,68px);line-height:.98;color:#fff;margin:10px 0 16px;max-width:760px}.lead{font-size:20px;line-height:1.5;color:#c7c7cf;max-width:720px}.searchbox{background:rgba(0,0,0,.28);border:1px solid #383842;border-radius:8px;padding:16px;margin-top:26px}.searchbox input[type=text],.searchbox input:not([type]),.searchbox select{background:#0f0f12;color:#fff;border:1px solid #444450;border-radius:5px;padding:0 12px}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:16px}.card{background:linear-gradient(#202027,#18181d);border:1px solid #33333d;border-radius:9px;padding:14px;transition:transform .18s,border-color .18s;overflow:hidden}.card:hover{transform:translateY(-2px);border-color:#6d5bd0}.card img{width:100%;height:150px;object-fit:cover;background:#111;border-radius:6px;transition:transform .25s}.card:hover img{transform:scale(1.025)}.price{font-size:23px;color:#fff;font-weight:700}.old{text-decoration:line-through;color:#888;font-size:15px}.badge{background:#7a4b00;color:#fff;padding:2px 7px;border-radius:3px;font-size:11px;font-weight:700}h2{font-size:30px;color:#fff;margin:38px 0 8px}footer{border-top:1px solid #2c2c30;padding:34px 20px;text-align:center;color:#aaa;background:#121214}footer img.logo{height:28px}input,select{max-width:100%}:focus-visible{outline:2px solid #8b5cf6;outline-offset:2px}@media(max-width:640px){.top nav{margin-left:0}.hero{padding:34px 20px}.searchbox .btn{margin-top:8px}}@media(prefers-reduced-motion:reduce){*{transition:none!important;scroll-behavior:auto!important}}
.top{padding-top:10px;padding-bottom:10px}.brand img{height:26px;width:auto}.top nav{display:flex;gap:2px;flex-wrap:wrap}.top nav a{font-size:14px;font-weight:600}
main{max-width:1180px;padding-top:34px}.hero{border-radius:6px;padding:48px clamp(22px,5vw,54px)}.hero h1{letter-spacing:-.03em}
.searchbox form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.searchbox input,.searchbox select{height:44px!important;border-radius:4px}
.searchbox input[type=file]{height:auto!important;padding:9px;background:#0f0f12;border:1px solid #444450;color:#ddd}
.btn{border-radius:4px;text-shadow:none}.btn-primary{background:#6d28d9;background-image:linear-gradient(#7c3aed,#5b21b6);border-color:#4c1d95}
.btn-primary:hover{background:#7c3aed}.card{border-radius:6px}.card h3{font-size:18px;line-height:1.3}.card h3 a{color:#fff;text-decoration:none}.card h3 a:hover{color:#a78bfa}
.section-head{display:flex;justify-content:space-between;align-items:end;gap:20px;margin:42px 0 14px}.section-head h2{margin:0}.section-head p{margin:4px 0 0;color:#a7a7b3}
footer{text-align:left;padding:0;background:#0d0d0f}.foot-wrap{max-width:1180px;margin:auto;padding:44px 20px 26px}
.foot-grid{display:grid;grid-template-columns:1.6fr 1fr 1fr 1fr 1fr;gap:32px}.foot-brand img.logo{height:30px;width:auto}
.foot-brand p{color:#9a9aa5;line-height:1.55;max-width:300px;margin:14px 0}.foot-col h4{color:#fff;font-size:12px;letter-spacing:.14em;text-transform:uppercase;margin:4px 0 14px}
.foot-col a{display:block;color:#b9b9c2;text-decoration:none;padding:4px 0;font-size:14px}.foot-col a:hover{color:#fff}
.foot-bottom{border-top:1px solid #26262b;margin-top:36px;padding-top:20px;display:flex;flex-wrap:wrap;gap:14px 24px;align-items:center;justify-content:space-between;color:#8b8b95;font-size:13px}
.foot-choices{display:flex;gap:18px;align-items:center;flex-wrap:wrap}.foot-choices a{color:#b9b9c2;text-decoration:none;display:inline-flex;gap:6px;align-items:center}
.foot-choices img{height:15px;width:auto}.foot-trees{min-height:58px}.foot-trees iframe{color-scheme:light;background:transparent;border:0;width:167px;height:58px;display:block}
.gyg-box{margin-top:22px;background:#17171c;border:1px solid #33333d;border-radius:6px;padding:18px}.gyg-box h2{margin-top:0}
@media(max-width:900px){.foot-grid{grid-template-columns:1fr 1fr}.foot-brand{grid-column:1/-1}}
@media(max-width:640px){.top{gap:8px}.top nav{width:100%;overflow-x:auto;flex-wrap:nowrap;padding-bottom:2px}.top nav a{white-space:nowrap}
main{padding:20px 14px 48px}.hero{padding:32px 20px}.hero h1{font-size:40px}.lead{font-size:17px}.searchbox form>*{width:100%!important}
.grid{grid-template-columns:1fr}.foot-grid{grid-template-columns:1fr 1fr;gap:24px}.foot-wrap{padding:36px 18px 24px}.foot-bottom{display:block}.foot-choices{margin-top:14px}}

/* achar-inspired product search, palv identity */
main{max-width:1240px}.hero{text-align:center;padding:64px clamp(18px,5vw,72px) 54px;background:radial-gradient(640px 300px at 50% -80px,rgba(124,58,237,.34),transparent 65%),linear-gradient(160deg,#22222b,#141418 68%)}
.hero .eyebrow,.hero h1,.hero .lead{margin-left:auto;margin-right:auto}.hero h1{font-size:clamp(42px,6vw,72px)}
.searchbox{max-width:860px;margin:30px auto 0;padding:10px;border-radius:14px;background:rgba(8,8,11,.62);box-shadow:0 18px 50px rgba(0,0,0,.35)}
.searchbox form.search-main{display:grid;grid-template-columns:auto 1fr auto auto;gap:8px;align-items:center}
.search-main .photo-btn{height:54px;min-width:54px;display:grid;place-items:center;border:1px solid #454552;border-radius:10px;color:#ddd;cursor:pointer;background:#17171d;font-size:22px}
.search-main .photo-btn:hover{border-color:#8b5cf6;color:#fff}.search-main input[name=q]{height:54px!important;font-size:17px;border-radius:10px!important;width:100%}
.search-main select{height:54px!important;border-radius:10px!important}.search-main .btn{height:54px;padding:0 24px;border-radius:10px;font-size:16px;font-weight:700}
.search-hint{margin:10px 4px 2px;color:#9d9daa;font-size:13px;text-align:left}.search-hint a{color:#c4b5fd}
.grid{grid-template-columns:repeat(4,minmax(0,1fr));gap:18px}.card{position:relative;padding:12px;background:#1b1b21;border-color:#30303a}
.card-media{position:relative;display:block;border-radius:8px;overflow:hidden;background:#26262e}.card img{height:auto;aspect-ratio:1/1;object-fit:cover;display:block}
.similar-hover{position:absolute;top:10px;left:10px;z-index:2;background:#6d28d9;color:#fff!important;text-decoration:none;font-size:13px;font-weight:700;padding:7px 11px;border-radius:999px;opacity:0;transform:translateY(-4px);transition:.18s;box-shadow:0 8px 24px rgba(0,0,0,.35)}
.card:hover .similar-hover,.card:focus-within .similar-hover{opacity:1;transform:none}.card h3{margin:12px 2px 6px;font-size:16px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:42px}
.card .meta{color:#9d9daa;font-size:13px}.card .price{margin:8px 2px}.card .btn{width:100%;padding:9px 12px}
footer{background:transparent;border-top:1px solid #2c2c30}.foot-wrap{max-width:1180px;margin:auto;padding:38px 20px 44px;text-align:center}
.foot-nav{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;column-gap:16px;row-gap:12px}
.foot-nav .foot-logo{height:20px;width:auto;display:block}.foot-link{display:inline-flex;align-items:center;gap:6px;color:#b9b9c2;text-decoration:none;font-size:14px;white-space:nowrap;background:none;border:0;cursor:pointer;font-family:inherit;padding:0}
.foot-link:hover{color:#fff}.foot-ico{width:14px;height:14px;flex:none}.foot-link img{height:16px;width:auto}
.foot-trees{display:flex;justify-content:center;margin:26px auto 8px;min-height:58px}.foot-trees iframe{color-scheme:light;background:transparent;border:0;width:167px;height:58px;display:block}
.foot-copy{max-width:820px;margin:18px auto 0;color:#8b8b95;font-size:13px;line-height:1.65}.foot-copy .inline-logo{height:1em;width:auto;vertical-align:-.12em}.foot-copy .inline-p{height:1em;width:auto;vertical-align:-.12em}
@media(max-width:980px){.grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:640px){main{padding:16px 12px 44px}.hero{padding:38px 16px 30px;border-radius:12px}.hero h1{font-size:42px}.lead{font-size:16px}
.searchbox{padding:8px}.search-main{grid-template-columns:auto 1fr auto}.search-main select{display:none}.search-main .photo-btn{height:50px;min-width:48px}.search-main input[name=q]{height:50px!important;font-size:15px;padding:0 10px}.search-main .btn{height:50px;padding:0 16px}
.grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.card{padding:8px;border-radius:10px}.card h3{font-size:14px;min-height:38px;margin-top:9px}.card .meta{font-size:11px}.card .price{font-size:17px}.card .old{font-size:12px}.similar-hover{opacity:1;transform:none;font-size:11px;padding:5px 8px;top:7px;left:7px}
.foot-wrap{padding:32px 14px 38px}.foot-nav{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));justify-items:center;column-gap:8px;row-gap:14px;max-width:560px;margin:auto}.foot-link{font-size:13px;justify-content:center}.foot-nav .privacy-choice{grid-column:span 2}.foot-nav .cookie-pref{grid-column:span 3}}

/* compact aligned mobile footer + header */
@media(max-width:640px){
 .top{flex-wrap:nowrap;gap:10px;padding:9px 12px}.brand img{height:22px}.top nav{width:auto;margin-left:auto;overflow-x:auto;flex-wrap:nowrap;scrollbar-width:none}.top nav::-webkit-scrollbar{display:none}.top nav a{font-size:13px;padding:6px 7px;white-space:nowrap}
 .foot-wrap{padding:24px 16px 28px}.foot-nav{display:flex;flex-wrap:wrap;justify-content:center;align-items:center;column-gap:14px;row-gap:10px;max-width:420px;margin:auto}
 .foot-nav>a:first-child{flex:0 0 100%;display:flex;justify-content:center;margin-bottom:2px}.foot-logo{height:18px!important}
 .foot-link{font-size:12.5px;gap:4px;justify-content:center}.foot-ico{width:12px;height:12px}.foot-link img{height:13px!important;width:auto}
 .foot-nav .privacy-choice,.foot-nav .cookie-pref{grid-column:auto}
 .foot-trees{margin:18px auto 4px;min-height:48px;transform:scale(.86);transform-origin:top center}
 .foot-copy{font-size:11.5px;line-height:1.5;max-width:420px;margin-top:8px}
}
@media(max-width:640px){
 body{font-size:14px}main{padding:12px 12px 36px}.hero{padding:26px 16px 22px}.hero h1{font-size:34px;line-height:1.05}.lead{font-size:14.5px;line-height:1.45}.eyebrow{font-size:10px}
 .searchbox{margin-top:18px}.searchbox form.search-main{display:grid;grid-template-columns:44px 1fr;gap:8px}.search-main .photo-btn{height:46px;min-width:44px;font-size:18px}.search-main input[name=q]{height:46px!important;font-size:14px}.search-main .btn{grid-column:1/-1;height:46px;width:100%;font-size:15px}
 h2{font-size:22px}.section-head{margin:28px 0 10px}.section-head p{font-size:13px}
 .card h3{font-size:13.5px;min-height:36px}.card .btn{color:#fff!important;text-decoration:none;font-weight:700}.card h3 a{color:#fff}
}

/* dark clean redesign, same layout, palv identity */
body{background:#101012;color:#e8e8e8;font-family:Inter,"Helvetica Neue",Arial,sans-serif;background-image:radial-gradient(900px 420px at 85% -80px,rgba(124,58,237,.28),transparent 60%),radial-gradient(700px 360px at 0 0,rgba(22,119,255,.16),transparent 55%)}
.top{background:rgba(16,16,18,.94);border-bottom:1px solid #2c2c30}.brand img,.foot-logo{filter:none}.top nav a{color:#ddd}.top nav a:hover{background:#242428;color:#fff}
main{max-width:1240px;padding:26px 20px 130px}.hero{background:none;border:0;box-shadow:none;text-align:left;padding:18px 0 8px}.hero h1{color:#fff;font-size:clamp(34px,5vw,56px);margin:0}.lead{color:#b9b9c2;font-size:17px}.eyebrow{color:#a78bfa}
.searchbox{display:none}.grid{grid-template-columns:repeat(4,minmax(0,1fr));gap:22px 18px}.card{background:transparent;border:0;padding:0}.card:hover{transform:none}.card-media{background:#26262e;border-radius:18px}.card img{aspect-ratio:1/1}
.card h3 a{color:#e8e8e8}.card h3{font-size:15px;font-weight:500;min-height:40px}.store{font-weight:800;color:#fff;display:flex;gap:6px;align-items:center;margin-top:12px}.verified{color:#fff;background:#1677ff;border-radius:50%;width:17px;height:17px;display:inline-grid;place-items:center;font-size:11px}
.price{color:#fff;font-size:22px}.old{color:#888}.disc{color:#34d399;font-weight:700}.card .btn{display:none}.similar-hover{background:#6d28d9}
h2{color:#fff;font-size:30px;letter-spacing:-.02em}.section-head p,.muted{color:#9a9aa5}.carousel{display:flex;gap:18px;overflow-x:auto;scroll-snap-type:x mandatory;padding:4px 2px 14px;scrollbar-width:none}.carousel::-webkit-scrollbar{display:none}
.carousel .card{flex:0 0 min(300px,72vw);scroll-snap-align:start}.guide-card{flex:0 0 min(560px,86vw)}.guide-card img{aspect-ratio:16/8;width:100%;object-fit:cover;border-radius:18px}
.float-search{position:fixed;left:50%;transform:translateX(-50%);bottom:18px;z-index:40;width:min(760px,calc(100% - 24px));background:#1b1b21;border:1px solid #383842;border-radius:999px;box-shadow:0 18px 50px rgba(0,0,0,.55);padding:6px}
.float-search form{display:grid;grid-template-columns:48px 1fr 56px;align-items:center;gap:6px}.float-search input{border:0!important;box-shadow:none!important;height:52px!important;font-size:16px;width:100%;background:transparent;color:#fff}
.float-search input::placeholder{color:#9a9aa5}.float-search .photo-btn{font-size:24px;text-align:center;cursor:pointer;color:#ddd}.float-search button{height:56px;border-radius:50%;border:0;background:#1677ff;color:#fff;font-size:24px;cursor:pointer}
.sort-tabs{display:flex;gap:8px;background:#1b1b21;border-radius:999px;padding:6px;overflow-x:auto}.sort-tabs a{color:#9a9aa5;text-decoration:none;font-weight:700;padding:9px 16px;border-radius:999px;white-space:nowrap}.sort-tabs a.on{background:#fff;color:#111;box-shadow:0 2px 10px rgba(0,0,0,.35)}
.result-row{display:grid;grid-template-columns:220px 1fr;gap:22px;padding:22px 0;border-bottom:1px solid #2c2c30}.result-row img{width:220px;aspect-ratio:1/1;object-fit:cover;border-radius:18px;background:#26262e}
.coupon{border:1px dashed #444450;border-radius:18px;padding:18px;background:#17171c}.coupon code{font-size:18px;font-weight:800;background:#fff;color:#111;padding:6px 10px;border-radius:8px}
.day-strip{background:#17171c;border:1px solid #2c2c30;border-radius:22px;padding:18px}.redirect-box{text-align:center;padding:90px 16px}.spinner{width:54px;height:54px;border:6px solid #33333d;border-top-color:#1677ff;border-radius:50%;margin:0 auto 26px;animation:spin 1s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}
footer{background:#0d0d0f;border-top:1px solid #2c2c30}.foot-link{color:#b9b9c2}.foot-link:hover{color:#fff}.foot-copy{color:#9a9aa5}
.gyg-box{background:#17171c;border-color:#33333d}.searchbox.travel{display:block;background:#17171c;border:1px solid #2c2c30;box-shadow:none}.btn-primary{background:#1677ff;background-image:none;border-color:#1677ff;color:#fff!important}
@media(max-width:760px){main{padding:16px 14px 120px}.grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:20px 12px}h2{font-size:25px}.result-row{grid-template-columns:128px 1fr;gap:14px}.result-row img{width:128px}.price{font-size:19px}.top nav a{font-size:13px;padding:6px}.hero h1{font-size:34px}}

/* compact HeroUI-like scale, taste anti-slop manual */
html{font-size:15px}body{font-size:15px;line-height:1.45;overflow-x:clip}
.top{min-height:52px;padding:8px clamp(14px,3vw,32px);gap:18px;flex-wrap:nowrap}.brand img{height:26px;width:auto}.top nav{display:flex;gap:2px;overflow-x:auto;scrollbar-width:none}.top nav::-webkit-scrollbar{display:none}.top nav a{font-size:13.5px;padding:6px 8px;white-space:nowrap;border-radius:8px}
main{max-width:1180px;padding:18px 18px 104px}.hero{padding:10px 0 4px}.eyebrow{font-size:11px;letter-spacing:.14em}.hero h1{font-size:32px;line-height:1.08;letter-spacing:-.03em;margin:6px 0}.lead{font-size:15px;line-height:1.5;margin:0;text-align:left}
h1{font-size:28px;line-height:1.15;letter-spacing:-.025em}h2{font-size:21px;line-height:1.2;margin:26px 0 10px}h3{font-size:15px}
.section-head{margin:26px 0 10px;align-items:center}.section-head h2{margin:0}.section-head a{font-size:13.5px;text-decoration:none;white-space:nowrap}
.carousel{gap:14px;padding:2px 2px 10px}.carousel .card{flex-basis:212px}.guide-card{flex-basis:360px!important}.guide-card img{border-radius:14px}.guide-card p{font-size:13px;line-height:1.45;margin:4px 0}
.grid{gap:18px 14px}.card-media{border-radius:14px}.card img{transition:transform .25s}.card:hover img{transform:scale(1.02)}.store{font-size:13px;margin-top:9px}.verified{width:15px;height:15px;font-size:10px}.card h3{font-size:13.5px;line-height:1.35;min-height:36px;margin:4px 0}.price{font-size:17px;margin:4px 0}.old{font-size:12.5px}.disc{font-size:12.5px;margin:2px 0}.similar-hover{font-size:11.5px;padding:5px 9px;top:8px;left:8px}
.ad-slot{border:1px dashed #3a3a44;border-radius:10px;padding:18px;text-align:center;color:#8b8b96;margin:22px 0;background:#141418}.ad-slot span{font-size:11px;letter-spacing:.14em;text-transform:uppercase}.ad-slot p{margin:6px 0 0}.coupon-empty{border:1px dashed #3a3a44;border-radius:14px;padding:14px 16px;color:#a7a7b3;background:#151519;font-size:13.5px}
.day-strip{border-radius:16px;padding:14px;margin-top:26px}.day-strip h2{margin-top:0}
.travel-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.travel-card{background:#17171c;border:1px solid #2e2e37;border-radius:14px;padding:16px;transition:transform .18s,border-color .18s}.travel-card:hover{transform:translateY(-2px);border-color:#454552}.travel-card h3{margin:0 0 6px;font-size:16px}.travel-card h3 a{color:#fff;text-decoration:none}.travel-card p{color:#a7a7b3;font-size:13.5px;line-height:1.45;margin:0 0 12px}.travel-card .btn{display:inline-flex!important;width:auto;padding:7px 12px;border-radius:9px;font-size:13px;font-weight:700;text-decoration:none}
.searchbox.travel{display:block;max-width:none;margin:16px 0;padding:16px;border-radius:14px}.searchbox.travel form{display:flex;flex-wrap:wrap;gap:10px;align-items:end}.searchbox.travel label{font-size:13px;color:#b9b9c2}.searchbox.travel input{height:40px!important;border-radius:9px;margin-top:4px}.searchbox.travel .btn{height:40px;border-radius:9px;padding:0 16px;font-weight:700}
.result-row{grid-template-columns:150px 1fr;gap:16px;padding:16px 0}.result-row img{width:150px;border-radius:14px}.result-row h3{margin:4px 0}
.float-search{bottom:calc(12px + env(safe-area-inset-bottom));width:min(680px,calc(100% - 20px));height:56px;padding:4px;background:rgba(24,24,29,.96);border-color:#3a3a44;backdrop-filter:blur(14px)}
.float-search form:first-child{display:grid;grid-template-columns:42px minmax(0,1fr) 46px;gap:4px;align-items:center;height:46px;margin:0}
.float-search input{height:44px!important;margin:0!important;padding:0 8px!important;font-size:15px;line-height:44px}
.float-search .photo-btn{width:42px;height:42px;display:grid;place-items:center;border-radius:50%;color:#d7d7de;cursor:pointer}.float-search .photo-btn:hover{background:#26262e;color:#fff}
.float-search .photo-btn svg,.float-search button svg{width:21px;height:21px;display:block}
.float-search button{width:46px;height:46px;display:grid;place-items:center;padding:0;transition:transform .15s}.float-search button:active{transform:scale(.96)}
footer{padding-bottom:92px}.foot-wrap{padding:30px 18px 22px}.foot-nav{column-gap:14px;row-gap:10px}.foot-link{font-size:13px}.foot-trees{margin:18px auto 2px}.foot-copy{font-size:12px;margin-top:10px}
#palv-consent-banner{bottom:82px!important}
@media(max-width:760px){main{padding:14px 14px 100px}.hero h1{font-size:26px}.lead{font-size:14px}h1{font-size:24px}h2{font-size:20px}
.top{padding:7px 12px;gap:10px}.brand img{height:24px}.top nav a{font-size:13px;padding:5px 6px}
.carousel .card{flex-basis:46vw}.guide-card{flex-basis:78vw!important}.grid{gap:16px 10px}.card h3{font-size:13px;min-height:35px}.price{font-size:16px}
.travel-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.travel-card{padding:13px}.travel-card p{font-size:12.5px}
.result-row{grid-template-columns:104px 1fr;gap:12px}.result-row img{width:104px}
.foot-wrap{padding:24px 14px 18px}.foot-link{font-size:12.5px}}
@media(prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}

/* taste manual: equal edges, one accent, real photos lead, quiet hover lift 2px, photo zoom 1.02 */
:root{--bg:#0f0f12;--surface:#17171c;--surface2:#1e1e24;--line:#2b2b33;--text:#f4f4f5;--muted:#a1a1aa;--accent:#1677ff;--disc:#22c55e}
body{background:var(--bg);background-image:none;color:var(--text)}
.top{background:rgba(15,15,18,.94);border-color:var(--line)}main{max-width:1160px}
.hero h1{font-size:28px}.lead{font-size:14px;color:var(--muted)}h2{font-size:20px}
.similar-hover{background:var(--accent)}.eyebrow{color:var(--accent)}
.card{display:flex;flex-direction:column;height:100%}.card-media{flex:none}.store{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.card h3{height:36px}.price{margin-top:auto;padding-top:4px}.disc{color:var(--disc);font-weight:700}
.grid{align-items:stretch}.carousel{align-items:stretch}.carousel .card{height:auto}
.hot .card{flex-basis:248px}.hot .price{font-size:20px}.hot .disc{font-size:13px}
.disc-badge{position:absolute;top:8px;right:8px;z-index:2;background:var(--disc);color:#06280f;font-weight:800;font-size:12px;padding:4px 8px;border-radius:999px}
.topic-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.topic-card{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:14px;text-decoration:none;color:var(--text);transition:transform .18s,border-color .18s}
.topic-card:hover{transform:translateY(-2px);border-color:var(--accent);color:#fff}
.topic-card strong{display:block;font-size:15px}.topic-card span{color:var(--muted);font-size:12.5px}
.chip-row{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}
.chip{border:1px solid var(--line);background:var(--surface2);color:var(--text);border-radius:999px;padding:7px 13px;font-size:13px;cursor:pointer;text-decoration:none}
.chip:hover,.chip.on{border-color:var(--accent);color:#fff;background:#12325e}
.search-sheet{position:fixed;left:50%;transform:translate(-50%,16px);bottom:82px;z-index:45;width:min(680px,calc(100% - 20px));background:#17171cf5;border:1px solid var(--line);border-radius:20px;box-shadow:0 24px 70px rgba(0,0,0,.6);padding:18px;opacity:0;pointer-events:none;transition:.2s;backdrop-filter:blur(16px);max-height:72vh;overflow:auto}
.search-sheet.open{opacity:1;transform:translate(-50%,0);pointer-events:auto}
.search-sheet h2{margin:0 0 4px;font-size:19px}.search-sheet .sub{color:var(--muted);font-size:13px;margin:0 0 12px}
.mode-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
.mode-btn{text-align:left;background:var(--surface2);border:1px solid var(--line);border-radius:14px;padding:13px;color:var(--text);cursor:pointer;font-family:inherit}
.mode-btn strong{display:block;font-size:14.5px}.mode-btn span{color:var(--muted);font-size:12.5px}
.mode-btn:hover,.mode-btn.on{border-color:var(--accent)}
.sheet-step{margin-top:16px}.sheet-step h3{margin:0 0 8px;font-size:14px}
.sheet-input{display:flex;gap:8px}.sheet-input input{flex:1;height:44px!important;border-radius:12px;background:#0f0f12;color:#fff;border:1px solid var(--line);padding:0 12px;font-size:15px}
.sheet-input button{height:44px;border-radius:12px;border:0;background:var(--accent);color:#fff;font-weight:700;padding:0 18px;cursor:pointer}
.sheet-close{position:absolute;top:10px;right:12px;background:none;border:0;color:var(--muted);font-size:20px;cursor:pointer}
.float-search{cursor:pointer}
@media(max-width:760px){.topic-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.hot .card{flex-basis:58vw}.hero h1{font-size:24px}h2{font-size:19px}.mode-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.search-sheet{bottom:76px;padding:15px}}

/* animated UI: view transitions, skeleton, reveal, tg lottie */
@view-transition{navigation:auto}
::view-transition-old(root){animation:vt-out .18s ease both}::view-transition-new(root){animation:vt-in .22s ease both}
@keyframes vt-out{to{opacity:0;transform:translateY(-4px)}}@keyframes vt-in{from{opacity:0;transform:translateY(6px)}}
.tg-emoji{display:inline-block;width:1.15em;height:1.15em;vertical-align:-.18em;margin-right:.28em}.tg-emoji svg{display:block;width:100%;height:100%}
h2 .tg-emoji{width:24px;height:24px}.mode-btn .tg-emoji{width:20px;height:20px;float:right;margin:0}
h1 .tg-emoji{width:30px;height:30px;vertical-align:-4px}.top nav a{display:inline-flex;align-items:center;gap:5px}.top nav .tg-emoji{width:17px;height:17px;margin:0}
.topic-card strong{display:flex;align-items:center;gap:8px}.topic-card .tg-emoji{width:26px;height:26px;margin:0;flex:0 0 auto}
.travel-card h3 a{display:inline-flex;align-items:center;gap:8px}.travel-card .tg-emoji{width:24px;height:24px;margin:0}
.chip{display:inline-flex;align-items:center;gap:6px}.chip .tg-emoji{width:16px;height:16px;margin:0}
.btn .tg-emoji{width:18px;height:18px;vertical-align:-4px}.coupon .tg-emoji{width:20px;height:20px}.coupon-empty .tg-emoji{width:20px;height:20px}
.eyebrow .tg-emoji{width:16px;height:16px;vertical-align:-3px}.search-sheet h2 .tg-emoji,.search-sheet h3 .tg-emoji{width:20px;height:20px}
.float-search .photo-btn .tg-emoji,.float-search button .tg-emoji{width:26px;height:26px;margin:0}
.foot-quick{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;margin:0 auto 18px}.foot-quick a{display:inline-flex;align-items:center;gap:6px;color:#ddd;text-decoration:none;border:1px solid #2e2e37;background:#17171c;border-radius:999px;padding:7px 13px;font-size:13px;font-weight:600}.foot-quick a:hover{border-color:#454552;color:#fff}.foot-quick .tg-emoji{width:17px;height:17px;margin:0}
.redirect-box .tg-emoji{width:64px;height:64px;margin:0 auto 10px;display:block}
@media(max-width:760px){.top nav{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;max-width:100%}.top nav::-webkit-scrollbar{display:none}.top nav a{white-space:nowrap;padding:6px 7px}.top nav .tg-emoji{width:15px;height:15px}h1 .tg-emoji{width:24px;height:24px}.topic-card .tg-emoji{width:23px;height:23px}}
.card-media{background:linear-gradient(100deg,#1b1b21 40%,#26262f 50%,#1b1b21 60%);background-size:200% 100%;animation:skel 1.4s linear infinite}
@keyframes skel{to{background-position:-200% 0}}
.card{transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease}.card:hover{transform:translateY(-3px);box-shadow:0 14px 34px rgba(0,0,0,.35)}
.carousel{scroll-padding-left:2px;-webkit-overflow-scrolling:touch}.carousel .card{scroll-snap-stop:always}
.reveal{opacity:1;transform:none}@keyframes revealFix{to{opacity:1;transform:none}}.reveal.in{opacity:1;transform:none}
.search-sheet{transition:opacity .22s ease,transform .28s cubic-bezier(.2,.9,.25,1)}
.disc-badge{font-variant-numeric:tabular-nums}
@media(prefers-reduced-motion:reduce){.card-media{animation:none}.reveal{opacity:1;transform:none;transition:none}::view-transition-old(root),::view-transition-new(root){animation:none}}

/* organized home 2026-12-18: fallback icons, tighter rhythm, one accent */
.flag-emoji{font-size:19px;line-height:1;display:inline-block}
.chip .flag-emoji{font-size:18px}
h1 .flag-emoji{font-size:28px;vertical-align:-3px;margin-right:6px}
.top nav .tg-emoji{width:22px;height:22px}
h2 .tg-emoji{width:30px;height:30px}
.topic-card .tg-emoji{width:32px;height:32px}
.chip .tg-emoji{width:20px;height:20px}
.travel-card .tg-emoji{width:28px;height:28px}
.tg-fallback{font-size:1.05em}
.tg-emoji{display:inline-grid;place-items:center;position:relative;flex:none}
.tg-fallback{font-size:.92em;line-height:1;display:block}
.tg-emoji.loaded .tg-fallback{display:none}
.tg-emoji>svg,.tg-emoji .lottie-svg{position:absolute;inset:0;width:100%;height:100%}.tg-fallback{display:block;width:100%;height:100%;color:#c9d6ff}.tg-fallback svg{width:100%;height:100%;display:block}.flag-ico{display:inline-block;width:22px;height:15px;flex:none;border-radius:3px;overflow:hidden;box-shadow:0 0 0 1px rgba(255,255,255,.25);vertical-align:-2px}.flag-ico{position:relative}.flag-ico svg,.flag-ico img{display:block;width:100%;height:100%}.flag-ico img{position:absolute;inset:0;object-fit:cover}h1 .flag-ico{width:34px;height:23px;margin-right:8px}.brand img,.foot-logo{filter:none!important;opacity:1}.foot-nav .foot-logo{height:26px!important;width:auto}.foot-link img{height:18px!important;width:auto;background:#fff;border-radius:3px;padding:1px 2px}.brand img{height:34px!important;width:auto}
main{padding-top:14px}
.hero{padding:6px 0 2px;text-align:left}
.hero .eyebrow,.hero h1,.hero .lead{margin-left:0;margin-right:0;text-align:left}
.hero h1{font-size:30px;margin:5px 0 4px}
.lead{font-size:14px}
.section-head{margin:30px 0 12px}
.section-head p{margin:3px 0 0;font-size:13px;color:var(--muted)}
h2{display:flex;align-items:center;gap:8px}
.carousel-wrap{position:relative}
.carousel{scrollbar-width:thin;scrollbar-color:#3a3a44 transparent;padding-bottom:8px}
.carousel::-webkit-scrollbar{display:block;height:6px}
.carousel::-webkit-scrollbar-thumb{background:#3a3a44;border-radius:99px}
.hot .card{flex-basis:calc((100% - 56px)/4.35)}
.car-btn{position:absolute;top:34%;z-index:3;width:38px;height:38px;border-radius:50%;border:1px solid var(--line);background:rgba(23,23,28,.92);color:#fff;font-size:24px;line-height:1;cursor:pointer;display:grid;place-items:center;box-shadow:0 8px 24px rgba(0,0,0,.45)}
.car-btn:hover{border-color:var(--accent)}
.car-btn.prev{left:-14px}.car-btn.next{right:-14px}
.topic-grid{gap:9px}
.topic-card{padding:12px 14px}
.topic-card strong{font-size:14px}
.topic-rest{margin-top:9px}
.topic-grid[hidden]{display:none!important}
.topic-more{margin:12px 0 0;text-align:center}
.chip-row{margin:0 0 14px}
.travel-card p{min-height:36px}
.float-search form:first-child{grid-template-columns:44px minmax(0,1fr) 46px}
.float-search input{padding:0 10px!important;text-align:left}
.float-search .photo-btn svg{width:22px;height:22px}
.float-search button svg{width:21px;height:21px;color:#fff}
footer{padding-bottom:86px}
.foot-wrap{padding:26px 18px 20px}
.foot-disclosure{max-width:820px;margin:16px auto 0;color:#8b8b95;font-size:12.5px;line-height:1.65;text-align:center}
@media(max-width:760px){
 .hero h1{font-size:25px}
 .section-head{margin:24px 0 10px}
 .hot .card{flex-basis:62vw}
 .car-btn{width:32px;height:32px;font-size:20px;top:32%}
 .car-btn.prev{left:-6px}.car-btn.next{right:-6px}
 .travel-card p{min-height:0}
}

/* offer page two columns */
.offer-hero{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:26px;align-items:start;margin:6px 0 8px}
.offer-media{position:relative;border-radius:18px;overflow:hidden;background:#1b1b21}
.offer-media img{width:100%;aspect-ratio:4/3;object-fit:cover;display:block}
.offer-media .disc-badge{top:12px;right:12px;font-size:13px;padding:5px 10px}
.offer-panel{background:var(--surface);border:1px solid var(--line);border-radius:18px;padding:20px}
.offer-panel h1{font-size:24px;line-height:1.25;margin:8px 0 10px}
.offer-price{font-size:30px;font-weight:800;color:#fff;margin:6px 0 10px}
.offer-price .old{font-size:16px}.offer-price .disc{font-size:14px}
.offer-cta{display:flex;gap:9px;flex-wrap:wrap;margin:16px 0 10px}
.offer-cta .btn{padding:11px 18px;border-radius:11px;font-weight:700;text-decoration:none}
.offer-note{font-size:12.5px;margin:0}
.cmp-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:14px;background:var(--surface)}
table.cmp{width:100%;border-collapse:collapse;min-width:560px}
table.cmp th{text-align:left;font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:var(--muted);padding:11px 14px;border-bottom:1px solid var(--line)}
table.cmp td{padding:12px 14px;border-bottom:1px solid #22222a;vertical-align:middle}
table.cmp tr:last-child td{border-bottom:0}
table.cmp tr.best{background:rgba(34,197,94,.06)}
.cmp-title{color:var(--muted);font-size:12.5px;margin-top:3px;max-width:420px}
.cmp-price{font-size:17px;font-weight:800;color:#fff;white-space:nowrap}
.cmp .btn{padding:8px 14px;border-radius:9px;font-weight:700;text-decoration:none;white-space:nowrap}
.cmp-note{font-size:12.5px;margin:8px 2px 0}
.coupon-line{color:var(--muted);font-size:13.5px;margin:18px 0 0}
.hist-box{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:14px 16px 8px}
.hist-chart{width:100%;height:110px;display:block}
@media(max-width:760px){
 .offer-hero{grid-template-columns:1fr;gap:14px}
 .offer-panel{padding:16px}.offer-panel h1{font-size:20px}.offer-price{font-size:25px}
 .offer-cta .btn{flex:1;text-align:center}
 table.cmp{min-width:0}table.cmp th,table.cmp td{padding:10px}.cmp-price{font-size:15px}
}

/* pente fino 2026-12-19: header offset, stacked compare, safe bottom */
.top{padding-top:10px;padding-bottom:10px}
main{padding-top:22px;padding-bottom:132px}
.hero{padding-top:14px}
.hero h1{line-height:1.12}
.ad-slot{margin:26px 0 30px;padding:20px 16px}
.hist-one{padding:14px 16px}.hist-one p{margin:0}
.cmp-title{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
footer{padding-bottom:110px}
@media(max-width:760px){
 main{padding:18px 14px 128px}
 .hero{padding:10px 0 4px}.hero h1{font-size:26px;line-height:1.15}
 .cmp-wrap{overflow:visible}
 table.cmp,table.cmp tbody,table.cmp tr,table.cmp td{display:block;width:100%;min-width:0}
 table.cmp thead{display:none}
 table.cmp tr{padding:13px 14px;border-bottom:1px solid #22222a}
 table.cmp tr:last-child{border-bottom:0}
 table.cmp td{border:0;padding:0}
 table.cmp td.cmp-price{margin-top:9px;font-size:18px}
 table.cmp td.muted{display:inline-block;margin:4px 10px 0 0}
 table.cmp td:last-child{margin-top:10px}
 table.cmp .btn{display:inline-block;padding:9px 20px}
 .cmp-title{max-width:none}
 .ad-slot{margin:24px 0 28px}
}
/* design polish 2026-12-19: breathing room, clean cards, own dark identity */
.hero{padding:22px 0 10px}
.hero h1{font-size:clamp(30px,4.5vw,44px);letter-spacing:-.035em;line-height:1.08}
.lead{font-size:15.5px;max-width:560px}
.section-head{margin:36px 0 14px}
.section-head h2{font-size:22px;letter-spacing:-.02em}
.card{background:var(--surface);border-radius:18px;padding:12px;gap:2px}
.card-media{border-radius:14px;background:#202028;aspect-ratio:1/1;overflow:hidden}
.card-media img{width:100%;height:100%;object-fit:cover}
.card h3{height:auto;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-size:14.5px;line-height:1.35;margin:8px 0 4px}
.card .price{font-size:21px;letter-spacing:-.02em}
.card .disc{font-size:12.5px}
.store{font-size:13px;font-weight:700}
.similar-hover{border-radius:999px;padding:7px 13px;font-size:12.5px}
.chip{padding:8px 14px;font-size:13.5px}
.topic-card{border-radius:16px;padding:15px}
.carousel{gap:14px;scroll-snap-type:x mandatory}
.carousel .card{scroll-snap-align:start}
.car-btn{width:40px;height:40px;box-shadow:0 10px 26px rgba(0,0,0,.5)}
.grid{gap:14px}
.float-search{height:60px;border-radius:999px;padding:5px}
.float-search form:first-child{height:50px;grid-template-columns:46px minmax(0,1fr) 50px}
.float-search button{width:50px;height:50px}
.float-search input{font-size:15.5px}
.foot-nav{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px 18px;align-items:start;text-align:left;max-width:880px;margin:0 auto}
.foot-nav .foot-logo{grid-column:1/-1;margin-bottom:6px}
.foot-link{padding:5px 0;font-size:13.5px}
@media(max-width:760px){
 .hero h1{font-size:29px}
 .section-head{margin:28px 0 12px}
 .hot .card{flex-basis:64vw}
 .grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
 .card{padding:10px;border-radius:16px}
 .card .price{font-size:19px}
 .foot-nav{grid-template-columns:repeat(2,minmax(0,1fr))}
 .float-search{height:58px}
}

/* search polish 2026-12-19 */
.term-row{margin:4px 0 10px}
.term-chip{display:inline-block;background:var(--accent);color:#fff;font-weight:700;font-size:13.5px;border-radius:999px;padding:7px 14px}
.search-context{font-size:13.5px;margin:0 0 14px}
.sort-tabs{background:var(--surface);border:1px solid var(--line);width:fit-content;max-width:100%}
.sort-tabs a.on{background:var(--accent);color:#fff;box-shadow:none}
.result-row{grid-template-columns:132px minmax(0,1fr);gap:16px;padding:16px 0;align-items:start}
.result-row img{width:132px;border-radius:16px;background:#202028}
.result-row h3{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-size:15.5px;line-height:1.35;margin:5px 0}
.result-row h3 a{color:var(--text);text-decoration:none}
.result-row .price{font-size:21px;margin:4px 0}
.result-row p{margin:3px 0}
.result-row p a{color:var(--muted);font-size:13px;text-decoration:none}
.day-strip{position:relative;padding:16px;margin:28px 0 8px}
.day-strip h2{font-size:18px;margin:0 0 12px}
.day-close{position:absolute;top:10px;right:12px;background:none;border:0;color:var(--muted);font-size:20px;cursor:pointer;line-height:1}
@media(max-width:760px){
 .result-row{grid-template-columns:104px minmax(0,1fr);gap:13px;padding:14px 0}
 .result-row img{width:104px;border-radius:14px}
 .result-row .price{font-size:19px}
 .sort-tabs{width:100%}
 .sort-tabs a{flex:1;text-align:center;padding:9px 8px}
}
</style></head><body><header class="top"><a class="brand" href="/" aria-label="palv home"><img src="https://static.palv.org/brand/palv.svg" alt="palv"></a><nav><a href="/#deals">'.tg_icon('fire').'Deals</a><a href="/travel">'.tg_icon('compass').'Travel</a><a href="/flights">'.tg_icon('plane').'Flights</a><a href="/hotels">'.tg_icon('hotel').'Hotels</a><a href="/cars">'.tg_icon('car').'Cars</a><a href="/tours">'.tg_icon('ticket').'Tours</a><a href="/#coupons">'.tg_icon('tag').'Coupons</a></nav></header><main>'.$body.'</main><div class="search-sheet" id="search-sheet" role="dialog" aria-label="Search">
<button class="sheet-close" id="sheet-close" aria-label="Close">×</button>
<h2>'.tg_icon('search').'What are you looking for?</h2><p class="sub">Pick one, then narrow it down. Or paste a link in the search bar.</p>
<div class="mode-grid" id="mode-grid">
<button class="mode-btn" data-mode="products">'.tg_icon('gift').'<strong>Products</strong><span>gadgets, etc…</span></button>
<button class="mode-btn" data-mode="bookings">'.tg_icon('hotel').'<strong>Bookings</strong><span>hotels &amp; stays</span></button>
<button class="mode-btn" data-mode="travels">'.tg_icon('plane').'<strong>Travels</strong><span>tours &amp; tickets</span></button>
<button class="mode-btn" data-mode="cars">'.tg_icon('car').'<strong>Car Rent</strong><span>pickup city</span></button>
</div>
<div class="sheet-step" id="step-products" hidden><h3>'.tg_icon('gift').'Which type of product?</h3><div class="chip-row" id="type-chips"></div>
<div class="sheet-input"><input id="product-q" placeholder="Or write it — e.g. laptop 32GB"><button id="product-go">Search</button></div></div>
<div class="sheet-step" id="step-location" hidden><h3>'.tg_icon('plane').'For which location?</h3><p class="sub">Trending</p><div class="chip-row" id="loc-chips"></div>
<div class="sheet-input"><input id="location-q" placeholder="Or write a city or country"><button id="location-go">Search</button></div></div>
</div>
<script data-cfasync="false">(function(){
var sheet=document.getElementById(\'search-sheet\'),mode=\'products\';
var types=[[\'tech\',\'Tech\',\'laptop\'],[\'cosmetic\',\'Cosmetic\',\'cosmetic\'],[\'laptops\',\'Laptops\',\'laptop\'],[\'phones\',\'Phones\',\'phone\'],[\'watches\',\'Watches\',\'watch\'],[\'cameras\',\'Cameras\',\'camera\'],[\'gaming\',\'Gaming\',\'gaming\'],[\'e-bikes\',\'E-bikes\',\'bike\'],[\'home\',\'Home\',\'home\'],[\'fashion\',\'Fashion\',\'shoe\'],[\'fitness\',\'Fitness\',\'fitness\']];
var flagSvg={Japan:\'<rect width="24" height="16" fill="#fff"/><circle cx="12" cy="8" r="3.4" fill="#bc002d"/>\',China:\'<rect width="24" height="16" fill="#de2910"/><circle cx="5" cy="5" r="2" fill="#ffde00"/>\',Rome:\'<rect width="8" height="16" fill="#009246"/><rect x="8" width="8" height="16" fill="#fff"/><rect x="16" width="8" height="16" fill="#ce2b37"/>\',Paris:\'<rect width="8" height="16" fill="#0055a4"/><rect x="8" width="8" height="16" fill="#fff"/><rect x="16" width="8" height="16" fill="#ef4135"/>\',Dubai:\'<rect width="24" height="5.4" fill="#00732f"/><rect y="5.4" width="24" height="5.3" fill="#fff"/><rect y="10.7" width="24" height="5.3" fill="#000"/><path d="M0 0h7l-2 8 2 8H0z" fill="#f00"/>\',Lisbon:\'<rect width="10" height="16" fill="#046a38"/><rect x="10" width="14" height="16" fill="#da291c"/><circle cx="10" cy="8" r="3" fill="#ffe900"/>\',\'New York\':\'<rect width="24" height="16" fill="#fff"/><path d="M0 0h24v2.3H0zM0 4.6h24v2.3H0zM0 9.2h24v2.3H0zM0 13.8h24V16H0z" fill="#b22234"/><rect width="11" height="8.6" fill="#3c3b6e"/>\',London:\'<rect width="24" height="16" fill="#012169"/><path d="M12 0v16M0 8h24" stroke="#fff" stroke-width="5"/><path d="M12 0v16M0 8h24" stroke="#c8102e" stroke-width="3"/>\'};var locs=[\'Japan\',\'China\',\'Rome\',\'Paris\',\'Dubai\',\'Lisbon\',\'New York\',\'London\'];
var tc=document.getElementById(\'type-chips\'),lc=document.getElementById(\'loc-chips\');
types.forEach(function(t){var b=document.createElement(\'button\');b.className=\'chip\';b.innerHTML=\'<span class=\"tg-emoji\" data-tg=\"\'+t[2]+\'\" aria-hidden=\"true\"><span class=\"tg-fallback\">✦</span></span>\'+t[1];b.onclick=function(){location.href=\'/deals/\'+t[0]};tc.appendChild(b)});
locs.forEach(function(l){var b=document.createElement(\'button\');b.className=\'chip\';b.innerHTML=\'<span class="flag-ico" aria-hidden="true"><svg viewBox="0 0 24 16">\'+flagSvg[l]+\'</svg></span>\'+l;b.onclick=function(){goLocation(l)};lc.appendChild(b)});
function slug(v){return v.trim().toLowerCase().replace(/[^a-z0-9]+/g,\'-\').replace(/^-|-$/g,\'\')}
function goLocation(v){if(!v.trim())return;var base=mode===\'bookings\'?\'/hotels/\':mode===\'cars\'?\'/cars/\':\'/tours/\';location.href=base+slug(v)}
function pick(m){mode=m;document.querySelectorAll(\'.mode-btn\').forEach(function(b){b.classList.toggle(\'on\',b.dataset.mode===m)});
 document.getElementById(\'step-products\').hidden=m!==\'products\';
 document.getElementById(\'step-location\').hidden=m===\'products\';}
document.querySelectorAll(\'.mode-btn\').forEach(function(b){b.onclick=function(){pick(b.dataset.mode)}});
document.getElementById(\'product-go\').onclick=function(){var q=document.getElementById(\'product-q\').value.trim();if(q)location.href=\'/?q=\'+encodeURIComponent(q)};
document.getElementById(\'location-go\').onclick=function(){goLocation(document.getElementById(\'location-q\').value)};
[\'product-q\',\'location-q\'].forEach(function(id){document.getElementById(id).addEventListener(\'keydown\',function(e){if(e.key===\'Enter\'){e.preventDefault();document.getElementById(id===\'product-q\'?\'product-go\':\'location-go\').click()}})});
var input=document.querySelector(\'.float-search input[name=q]\');
function open(){sheet.classList.add(\'open\')}function close(){sheet.classList.remove(\'open\')}
if(input){input.addEventListener(\'focus\',open);input.addEventListener(\'click\',open)}
document.getElementById(\'sheet-close\').onclick=close;
document.addEventListener(\'keydown\',function(e){if(e.key===\'Escape\')close()});
document.addEventListener(\'click\',function(e){if(sheet.classList.contains(\'open\')&&!sheet.contains(e.target)&&!e.target.closest(\'.float-search\'))close()});
pick(\'products\');
})();</script>
<div class="float-search"><form method="get" action="/"><label class="photo-btn" for="photo-search" title="Search by photo" aria-label="Search by photo">'.tg_icon('camera').'</label><input name="q" placeholder="Search deals or paste a link" autocomplete="off"><button aria-label="Search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/></svg></button></form><form method="post" enctype="multipart/form-data"><input id="photo-search" type="file" name="image" accept="image/*" hidden onchange="this.form.submit()"></form></div>
 <footer><div class="foot-wrap"><nav class="foot-nav" aria-label="Site"><a href="/" aria-label="palv home"><img class="foot-logo" src="https://static.palv.org/brand/palv.svg" alt="palv"></a><a class="foot-link" href="https://palv.org/about"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="8" r=".6" fill="currentColor"/></svg>About</a><a class="foot-link" href="https://palv.org/contact"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>Contact</a><a class="foot-link" href="https://palv.org/privacy"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.6-3 8.4-7 10-4-1.6-7-5.4-7-10V6z"/><path d="m9 12 2 2 4-4"/></svg>Privacy</a><a class="foot-link" href="https://palv.org/terms"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4"/><path d="M9 12h6M9 16h6"/></svg>Terms</a><a class="foot-link" href="https://palv.org/cookies"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 12.2A8.5 8.5 0 1 1 11.8 3.5a3.2 3.2 0 0 0 3.4 3.4 3.2 3.2 0 0 0 5.3 5.3z"/><circle cx="8.5" cy="10" r=".7" fill="currentColor"/><circle cx="12" cy="15.5" r=".7" fill="currentColor"/></svg>Cookies</a><a class="foot-link" href="https://palv.org/credits#palv.org"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="9" r="5"/><path d="m8.8 13.2-1.6 7 4.8-2.7 4.8 2.7-1.6-7"/></svg>Credits</a><a class="foot-link" href="https://palv.org/ad-choices">AdChoices <img src="https://static.palv.org/brand/adchoices.png" alt="AdChoices"></a><a class="foot-link privacy-choice" href="https://palv.org/privacy-choices">Your Privacy Choices <img src="https://static.palv.org/brand/privacy-choices.svg" alt="Your Privacy Choices"></a><a class="foot-link" href="https://palv.org/sustainability"><svg class="foot-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 19C5 10 12 4 20 4c0 8-5 15-14 15"/><path d="M5 19c3-6 7-10 12-12"/></svg>Sustainability</a><a class="foot-link" href="https://palv.org/accessibility">Accessibility</a><button type="button" class="foot-link cookie-pref" onclick="document.getElementById(\'palv-consent-banner\').hidden=false">Cookie preferences</button></nav><div class="foot-trees"><div data-widget-type="tree-counter" data-tree-nation-code="c8d9a132bdca5534" data-lang="en" data-theme="dark"></div></div><p class="foot-disclosure">Affiliate disclosure: palv.org compares deals, coupons, travel and hotels from partner stores and brands. Offer and travel links are affiliate links — palv may earn a commission when you click, book or buy through them, at no extra cost to you. Prices, discounts and availability are partner-provided, may be cached, and can change or expire; the final price and terms shown by the store or brand before payment always control. palv is not the seller or travel provider. <a href="/disclosure">Full disclosure</a></p><p class="foot-copy">Animated emoji: <a href="https://googlefonts.github.io/noto-emoji-animation/">Noto Animated Emoji</a> by Google, <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>.</p><p class="foot-copy">© '.date('Y').' P.A. LLC. The palv name and logos are trademarks of P.A. LLC. <a href="https://palv.org/trademarks">Learn more</a>.</p></div><script src="https://widgets.tree-nation.com/js/widgets/v3/widgets.min.js" defer></script></footer><div id="palv-consent-banner" data-cookie-consent="true" class="cookie-consent" hidden style="position:fixed;left:16px;right:16px;bottom:16px;z-index:50;background:#1d1d22;border:1px solid #444;border-radius:12px;padding:16px;box-shadow:0 18px 50px rgba(0,0,0,.45);color:#eee;max-height:85vh;overflow:auto"><strong>Cookie consent and privacy choices</strong><p style="color:#ccc">Optional categories are off unless you turn them on. Affiliate partners include Awin, AliExpress, Travelpayouts and GetYourGuide. Widgets load only with targeted-advertising consent; sale/share for cross-context behavioral advertising only with sale/share consent, never after opt-out or Global Privacy Control. Sensitive data, minors data, uploaded search photos, prompts and tool content are never sold or shared. Rejecting is just as easy as accepting. <a href="https://palv.org/privacy">Privacy</a> · <a href="https://palv.org/cookies">Cookies</a> · <a href="https://palv.org/privacy-choices">Your Privacy Choices</a></p><div id="palv-consent-cats" hidden style="display:grid;gap:8px;margin:12px 0"><label><input type="checkbox" checked disabled> <strong>Strictly necessary</strong> — security, consent storage, recording an affiliate click you chose to make. Always on.</label><label><input type="checkbox" id="palv-cat-functional"> <strong>Functional and preferences</strong> — search, sorting and display preferences.</label><label><input type="checkbox" id="palv-cat-analytics"> <strong>Analytics</strong> — visits, searches, clicks and errors to improve deals and ranking.</label><label><input type="checkbox" id="palv-cat-ads"> <strong>Targeted advertising and affiliate widgets</strong> — Travelpayouts and GetYourGuide widgets.</label><label><input type="checkbox" id="palv-cat-sale"> <strong>Sale/share for cross-context behavioral advertising</strong> — named active partners only.</label></div><button class="btn btn-primary" id="palv-consent-accept">Accept all</button> <button class="btn" id="palv-consent-reject">Reject all</button> <button class="btn" id="palv-consent-customize">Customize</button> <button class="btn" id="palv-consent-save" hidden>Save choices</button></div><script data-cfasync="false">(function(){var KEY=\'palv-consent\';function gpc(){return navigator.globalPrivacyControl===true}function read(){try{var m=document.cookie.match(/(?:^|;\s*)palv-consent=([^;]+)/);var raw=m?decodeURIComponent(m[1]):localStorage.getItem(KEY);return raw?JSON.parse(raw):null}catch(e){return null}}function save(o){var c={v:1,functional:!!o.functional,analytics:!!o.analytics,ads:gpc()?false:!!o.ads,sale:gpc()?false:!!o.sale,optout:gpc()?true:!o.sale,ts:Date.now()};try{localStorage.setItem(KEY,JSON.stringify(c))}catch(e){}document.cookie=KEY+\'=\'+encodeURIComponent(JSON.stringify(c))+\'; Domain=.palv.org; Path=/; Max-Age=15552000; SameSite=Lax; Secure\';return c}function load(){if(window.__tpLoaded)return;window.__tpLoaded=true;var s=document.createElement(\'script\');s.async=true;s.src=\'https://tpembars.com/NjE5NTc3.js?t=619577\';s.dataset.travelpayouts=\'619577\';document.head.appendChild(s);if(document.querySelector(\'[data-gyg-widget]\')){var g=document.createElement(\'script\');g.async=true;g.defer=true;g.src=\'https://widget.getyourguide.com/dist/pa.umd.production.min.js\';g.dataset.gygPartnerId=\'BUKPICP\';document.head.appendChild(g);var n=document.getElementById(\'gyg-consent-note\');if(n)n.hidden=true}}var c=read(),b=document.getElementById(\'palv-consent-banner\');if(!gpc()&&c&&c.ads===true){load()}else if(!c&&!gpc()){b.hidden=false}document.getElementById(\'palv-consent-accept\').onclick=function(){save({functional:true,analytics:true,ads:true,sale:true});b.hidden=true;if(!gpc())load()};document.getElementById(\'palv-consent-reject\').onclick=function(){save({});b.hidden=true};document.getElementById(\'palv-consent-customize\').onclick=function(){document.getElementById(\'palv-consent-cats\').hidden=false;document.getElementById(\'palv-consent-save\').hidden=false;var c0=read();if(c0){document.getElementById(\'palv-cat-functional\').checked=!!c0.functional;document.getElementById(\'palv-cat-analytics\').checked=!!c0.analytics;document.getElementById(\'palv-cat-ads\').checked=!gpc()&&!!c0.ads;document.getElementById(\'palv-cat-sale\').checked=!gpc()&&!!(c0.sale??c0.ads)}};document.getElementById(\'palv-consent-save\').onclick=function(){var o={functional:document.getElementById(\'palv-cat-functional\').checked,analytics:document.getElementById(\'palv-cat-analytics\').checked,ads:document.getElementById(\'palv-cat-ads\').checked,sale:document.getElementById(\'palv-cat-sale\').checked};save(o);b.hidden=true;if(o.ads&&!gpc())load()};})();</script><script data-cfasync="false">(function(){var reduce=matchMedia(\'(prefers-reduced-motion: reduce)\').matches;
document.querySelectorAll(\'.section-head,.topic-card,.travel-card,.day-strip\').forEach(function(el){el.classList.add(\'reveal\')});
if(reduce||!(\'IntersectionObserver\' in window)){document.querySelectorAll(\'.reveal\').forEach(function(el){el.classList.add(\'in\')})}
else{var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){e.target.classList.add(\'in\');io.unobserve(e.target)}})},{threshold:.08});document.querySelectorAll(\'.reveal\').forEach(function(el){io.observe(el)})}
document.querySelectorAll(\'.disc-badge,.disc\').forEach(function(el){var m=el.textContent.match(/-?(\d+)%/);if(!m||reduce)return;var end=+m[1],t0=null;function step(t){if(!t0)t0=t;var p=Math.min(1,(t-t0)/650);el.textContent=el.textContent.replace(/-?\d+%/, (el.classList.contains(\'disc-badge\')?\'-\':\'\')+Math.round(end*p)+\'%\');if(p<1)requestAnimationFrame(step)}requestAnimationFrame(step)});
function lib(src){return new Promise(function(res){var x=document.createElement(\'script\');x.src=src;x.onload=res;x.onerror=res;document.head.appendChild(x)})}
if(!reduce){var idle=window.requestIdleCallback||function(f){setTimeout(f,700)};idle(function(){Promise.all([lib(\'https://static.palv.org/anim/motion.js?v=20261218static\').catch(function(){return lib(\'/anim/motion.js?v=20261218noto\')}),lib(\'https://static.palv.org/anim/gsap.min.js?v=20261218static\').catch(function(){return lib(\'/anim/gsap.min.js?v=20261218noto\')})]).then(function(){try{if(window.Motion&&Motion.animate)Motion.animate(\'.reveal.in\',{opacity:[0,1],transform:[\'translateY(10px)\',\'translateY(0)\']},{duration:.45,easing:\'ease-out\'})}catch(e){}try{if(window.gsap){gsap.fromTo(\'.hot .card\',{y:14,opacity:0},{y:0,opacity:1,duration:.5,stagger:.06,ease:\'power2.out\',clearProps:\'transform,opacity\'});document.querySelectorAll(\'.card\').forEach(function(c){c.addEventListener(\'mouseenter\',function(){gsap.to(c,{y:-3,duration:.18})});c.addEventListener(\'mouseleave\',function(){gsap.to(c,{y:0,duration:.18,clearProps:\'transform\'})})})}}catch(e){}})})}
var icons=document.querySelectorAll(\'[data-tg]\');if(!icons.length)return;
function load(){var sc=document.createElement(\'script\');sc.src=\'https://static.palv.org/anim/lottie_light.min.js?v=20261218static\';sc.onerror=function(){sc.onerror=null;sc.src=\'/anim/lottie_light.min.js?v=20261218noto\'};sc.onload=function(){var seen=new IntersectionObserver(function(es){es.forEach(function(e){var el=e.target;if(e.isIntersecting&&!el.dataset.done){el.dataset.done=1;(window.__tgCache=window.__tgCache||{},window.__tgCache[el.dataset.tg]=window.__tgCache[el.dataset.tg]||fetch(\'https://static.palv.org/emoji/\'+el.dataset.tg+\'.json?v=20261218static\').then(function(r){if(!r.ok)throw 0;return r.text()}).catch(function(){return fetch(\'/emoji/\'+el.dataset.tg+\'.json?v=20261218noto\').then(function(r){return r.text()})})).then(function(t){el.classList.add(\'loaded\');el._tg=lottie.loadAnimation({container:el,renderer:\'svg\',loop:true,autoplay:true,animationData:JSON.parse(t)});vis.observe(el)}).catch(function(){})}seen.unobserve(el)})},{rootMargin:\'120px\'});window.__tgVis=new IntersectionObserver(function(es){es.forEach(function(e){var a=e.target._tg;if(a){if(e.isIntersecting)a.play();else a.pause()}})},{rootMargin:\'60px\'});var vis=window.__tgVis;icons.forEach(function(el){seen.observe(el);var r=el.getBoundingClientRect();if(r.top<innerHeight+240&&r.bottom>-240&&!el.dataset.done){el.dataset.done=1;(window.__tgCache=window.__tgCache||{},window.__tgCache[el.dataset.tg]=window.__tgCache[el.dataset.tg]||fetch(\'https://static.palv.org/emoji/\'+el.dataset.tg+\'.json?v=20261218static\').then(function(r){if(!r.ok)throw 0;return r.text()}).catch(function(){return fetch(\'/emoji/\'+el.dataset.tg+\'.json?v=20261218noto\').then(function(r){return r.text()})})).then(function(t){el.classList.add(\'loaded\');el._tg=lottie.loadAnimation({container:el,renderer:\'svg\',loop:true,autoplay:true,animationData:JSON.parse(t)});vis.observe(el)}).catch(function(){})}})};document.head.appendChild(sc)}
load();
})();</script></body></html>';
}
function card(array $o):string{$o['old_price']=plausible_old($o['price'],$o['old_price']);$disc=($o['old_price']&&$o['price'])?round(100-($o['price']/$o['old_price']*100)).'% off':'';
 return '<article class="card"><a class="card-media" href="/offer/'.(int)$o['id'].'-'.e(slug($o['title'])).'"><span class="similar-hover">Find similar</span><img src="'.e(img_url($o['image'],640,640)).'" alt="'.e($o['title']).'" loading="lazy" decoding="async" width="640" height="640" onerror="this.onerror=null;this.remove()"></a><div class="store">'.e($o['merchant']?:ucfirst($o['source'])).' <span class="verified" title="Partner store">✓</span></div><h3><a href="/offer/'.(int)$o['id'].'-'.e(slug($o['title'])).'">'.e($o['title']).'</a></h3><p class="price">'.e(money($o['price'],$o['currency'])).' '.($o['old_price']?'<span class="old">'.e(money($o['old_price'],$o['currency'])).'</span>':'').'</p>'.($disc?'<p class="disc">'.$disc.'</p>':'').'</article>';}
function ad_slot():string{return '<aside class="ad-slot" aria-label="Advertisement"><span>Advertisement</span><p>Reserved ad space. Ads load only with targeted-advertising consent.</p></aside>';}
function coupon_cards(bool $showEmpty=true):string{$rows=[];try{$rows=db()->query("SELECT * FROM coupons WHERE (expires_at IS NULL OR expires_at='' OR expires_at>=date('now')) ORDER BY updated_at DESC LIMIT 24")->fetchAll();}catch(Throwable $ex){}
 if(!$rows)return $showEmpty?'<div class="coupon-empty">'.tg_icon('tag').'No codes today. Partner promos are in Hot deals.</div>':'';
 $h='<div class="grid">';foreach($rows as $c)$h.='<article class="coupon"><div class="store">'.tg_icon('ticket').e($c['merchant']).' <span class="verified">✓</span></div><h3>'.e($c['title']).'</h3>'.($c['code']?'<p><code>'.e($c['code']).'</code></p>':'').'<p class="muted">'.e($c['terms']?:'Check terms at the store.').($c['expires_at']?' Expires '.e($c['expires_at']).'.':'').'</p>'.(palv_safe_https_url((string)($c['url']??''))?'<a class="btn btn-primary" href="'.e(palv_safe_https_url((string)$c['url'])).'" rel="sponsored nofollow">Use coupon</a>':'').'</article>';return $h.'</div>';}

// ---- Travelpayouts: travel hub, search pages, affiliate redirect ----
if(preg_match('#^/go/travel/(flights|hotels|cars|tours)$#',$path,$m)){ go_bot_block();
  $type=$m[1];$brand=tp_brand_url($type,$_GET);
  if(!$brand){http_response_code(400);echo 'Bad travel search.';exit;}
  $partner=(($type==='tours'&&str_contains($brand,'getyourguide.com'))||($type==='cars'&&str_contains($brand,'discovercars.com')))?$brand:tp_partner_url($brand,'palv-'.$type);
  if(!$partner){
    $back='/'.$type.'?'.http_build_query(array_merge($_GET,['soon'=>'1']));
    header('Cache-Control: no-store');header('Location: '.$back,true,302);exit;
  }
  if(palv_safe_https_url((string)$partner)===null){http_response_code(502);header('Cache-Control: no-store');echo 'Partner link unavailable.';exit;}
  cap_gate($path,'our travel partner');
  if(api_rate_limit(60,'go-travel'))try{db()->prepare("INSERT INTO tp_clicks(type,brand_url,clicked_at,referer) VALUES(?,?,?,?)")
    ->execute([$type,mb_substr((string)$brand,0,500),gmdate('c'),mb_substr(preg_replace('/[\x00-\x1f\x7f]/','',(string)($_SERVER['HTTP_REFERER']??'')),0,500)]);}catch(Throwable $ex){}
  header('Cache-Control: no-store');
  header('Location: '.$partner,true,302);exit;
}
function tp_form(string $type):string{
  $v=fn($k)=>e($_GET[$k]??'');
  $today=gmdate('Y-m-d');$plus7=gmdate('Y-m-d',time()+7*86400);$plus14=gmdate('Y-m-d',time()+14*86400);
  if($type==='flights')return '<form method="get" action="/flights"><label>From (IATA) <input name="origin" value="'.($v('origin')?:'FOR').'" maxlength="3" required style="height:42px;text-transform:uppercase"></label> <label>To (IATA) <input name="destination" value="'.($v('destination')?:'GRU').'" maxlength="3" required style="height:42px;text-transform:uppercase"></label> <label>Departure <input type="date" name="departure" value="'.($v('departure')?:$plus7).'" min="'.$today.'" required style="height:42px"></label> <label>Return <input type="date" name="return" value="'.$v('return').'" min="'.$today.'" style="height:42px"></label> <label>Adults <input type="number" name="adults" value="'.($v('adults')?:'1').'" min="1" max="9" style="height:42px;width:64px"></label> <button class="btn btn-large btn-primary">'.tg_icon('plane').'Search flights</button></form>';
  if($type==='hotels')return '<form method="get" action="/go/travel/hotels"><label>City or hotel <input name="city" value="'.$v('city').'" placeholder="Lisbon" required style="height:42px"></label> <label>Check-in <input type="date" name="checkin" value="'.($v('checkin')?:$plus7).'" min="'.$today.'" style="height:42px"></label> <label>Check-out <input type="date" name="checkout" value="'.($v('checkout')?:$plus14).'" min="'.$today.'" style="height:42px"></label> <label>Guests <input type="number" name="adults" value="'.($v('adults')?:'2').'" min="1" max="30" style="height:42px;width:64px"></label> <button class="btn btn-large btn-primary">'.tg_icon('hotel').'Search hotels</button></form><p>Search continues on Booking.com through a Travelpayouts partner link. Final price, taxes and cancellation terms are shown there before payment.</p>';
  if($type==='cars')return '<form method="get" action="/go/travel/cars"><label>Pickup city <input name="city" value="'.$v('city').'" placeholder="Milan" required style="height:42px"></label> <label>Pickup <input type="date" name="pickup" value="'.($v('pickup')?:$plus7).'" min="'.$today.'" style="height:42px"></label> <label>Drop-off <input type="date" name="dropoff" value="'.($v('dropoff')?:$plus14).'" min="'.$today.'" style="height:42px"></label> <button class="btn btn-large btn-primary">'.tg_icon('car').'Search cars</button></form><p>Search continues on DiscoverCars through a partner link. Compare insurance, mileage, deposit and fuel policy before booking.</p>';
  return '<form method="get" action="/go/travel/tours"><label>City or activity <input name="city" value="'.$v('city').'" placeholder="Rome" required style="height:42px"></label> <button class="btn btn-large btn-primary">'.tg_icon('ticket').'Search tours</button></form><p>Search continues on GetYourGuide or Viator through a Travelpayouts partner link. Check meeting point, duration and cancellation terms before booking.</p>';
}
if($path==='/travel'){
  $b='<section class="hero"><div class="eyebrow">'.tg_icon('plane').'Travelpayouts partner brands</div><h1>'.tg_icon('plane').'Travel, compared.</h1><p class="lead">Flights, hotels, cars and tours in one place. Booking and payment always happen on the brand site.</p></section><div class="grid">';
  foreach([['flights','Flights','Route and date price search with Aviasales.'],['hotels','Hotels','Stays worldwide through Booking.com.'],['cars','Cars','Car rental by pickup city through DiscoverCars.'],['tours','Tours','Tours, tickets and activities through GetYourGuide and Viator.']] as $t)
    $b.='<article class="travel-card"><h3><a href="/'.$t[0].'">'.tg_icon(travel_icon($t[0])).$t[1].'</a></h3><p>'.$t[2].'</p><a class="btn btn-primary" href="/'.$t[0].'">'.tg_icon(travel_icon($t[0])).'Search '.$t[0].'</a></article>';
  layout('Travel — flights, hotels, cars and tours | palv','Search flights, hotels, car rentals and tours through Travelpayouts partner brands on palv.org.',$b.'</div><p style="margin-top:24px">Affiliate disclosure: palv may earn a commission when you book through these links, at no extra cost to you. <a href="/disclosure">Details</a>.</p>');exit;
}
if(in_array($path,['/flights','/hotels','/cars','/tours'],true)){
  $type=substr($path,1);
  $names=['flights'=>'Flights','hotels'=>'Hotels','cars'=>'Cars','tours'=>'Tours'];
  $descs=['flights'=>'Compare flight prices by route and date. Cached Aviasales prices via Travelpayouts, final price confirmed before payment.',
    'hotels'=>'Search hotels and stays worldwide through Booking.com via Travelpayouts.',
    'cars'=>'Search car rentals by pickup city through DiscoverCars.',
    'tours'=>'Search tours, tickets and activities through GetYourGuide and Viator via Travelpayouts.'];
  $b='<h1>'.tg_icon(travel_icon($type)).$names[$type].'</h1><p>'.$descs[$type].'</p><div class="searchbox travel">'.tp_form($type).'</div>';
  if($type==='flights'&&isset($_GET['origin'],$_GET['destination'],$_GET['departure'])){
    [$offers,$err]=tp_flights((string)$_GET['origin'],(string)$_GET['destination'],(string)$_GET['departure'],(string)($_GET['return']??''));
    $go='/go/travel/flights?'.http_build_query(array_intersect_key($_GET,array_flip(['origin','destination','departure','return','adults'])));
    if($err==='not_configured'){
      $b.='<p style="margin-top:18px">Live cached prices need the Travelpayouts API token on the server. The search itself is ready:</p><p><a class="btn btn-large btn-primary" href="'.e($go).'" rel="sponsored nofollow">Continue flight search</a></p>';
    }elseif($err){
      $b.='<p style="margin-top:18px">Price lookup is unavailable right now. Continue on Aviasales:</p><p><a class="btn btn-large btn-primary" href="'.e($go).'" rel="sponsored nofollow">Continue flight search</a></p>';
    }elseif(!$offers){
      $b.='<p style="margin-top:18px">No cached prices for this route and date yet. Try nearby dates on Aviasales:</p><p><a class="btn btn-large btn-primary" href="'.e($go).'" rel="sponsored nofollow">Continue flight search</a></p>';
    }else{
      $cur=strtoupper(tp_cfg()['currency']);
      $b.='<h2>Cheapest cached prices</h2><p>Found by Aviasales users in the last 48 hours. Final price is confirmed on the booking page.</p><div class="grid">';
      foreach(array_slice($offers,0,24) as $o){
        $dep=isset($o['departure_at'])?substr(str_replace('T',' ',$o['departure_at']),0,16):'';
        $b.='<article class="card"><h3>'.e(strtoupper((string)($_GET['origin']))).' → '.e(strtoupper((string)($_GET['destination']))).'</h3>'
          .'<p class="price">'.e(money($o['price']??null,$cur)).'</p>'
          .'<p>'.e($dep).'<br>'.e($o['airline']??'').' '.e($o['flight_number']??'').'<br>'
          .((int)($o['transfers']??0)===0?'Direct':(int)$o['transfers'].' stop(s)').'</p>'
          .'<a class="btn btn-primary" href="'.e($go).'" rel="sponsored nofollow">View flight</a></article>';
      }
      $b.='</div>';
    }
  }
  if($type==='tours'){$city=trim((string)($_GET['city']??''))?:'Rome';
    $b.='<section class="gyg-box"><h2>'.tg_icon('ticket').'Popular tours in '.e($city).'</h2><p id="gyg-consent-note">The GetYourGuide widget loads after you accept targeted advertising in the cookie banner. You can still search above without it.</p><div data-gyg-href="https://widget.getyourguide.com/default/activities.frame" data-gyg-locale-code="en-US" data-gyg-widget="activities" data-gyg-number-of-items="6" data-gyg-cmp="palv" data-gyg-partner-id="BUKPICP" data-gyg-q="'.e($city).'"></div></section>';}
  layout($names[$type].' search — palv',$descs[$type],$b.ad_slot());exit;
}


if(preg_match('#^/(?:deals|products)/([a-z0-9-]+)$#',$path,$m)){
 $topics=product_topics();$slugT=$m[1];
 $label=$topics[$slugT][0]??ucwords(str_replace('-',' ',$slugT));
 $term=$topics[$slugT][1]??str_replace('-',' ',$slugT);
 $rows=topic_offers($term,36);
 $chips='';foreach($topics as $k=>$t)$chips.='<a class="chip'.($k===$slugT?' on':'').'" href="/deals/'.$k.'">'.tg_icon(topic_icon($k)).$t[0].'</a>';
 $b='<section class="hero"><div class="eyebrow">'.tg_icon(topic_icon($slugT)).'High-ticket products</div><h1>'.tg_icon(topic_icon($slugT)).e($label).' deals</h1><p class="lead">Live partner offers, biggest discount first. Final price confirmed at the store.</p></section><div class="chip-row">'.$chips.'</div>';
 $b.=$rows?'<div class="grid">'.implode('',array_map('card',$rows)).'</div>'
   :'<p class="muted">No live partner offers for '.e($label).' yet. Search it directly:</p><p><a class="btn btn-primary" href="/?q='.urlencode($label).'">Search '.e($label).'</a></p>';
 layout($label.' deals — palv','Compare '.$label.' deals across partner stores, biggest discount first.',$b);exit;}
if(preg_match('#^/(hotels|tours|cars|travel)/([a-z0-9-]+)$#',$path,$m)){
 $kind=$m[1];$loc=ucwords(str_replace('-',' ',$m[2]));
 $type=$kind==='travel'?'tours':$kind;
 $_GET['city']=$loc;
 $names=['hotels'=>'Hotels in ','tours'=>'Tours in ','cars'=>'Car rent in ','travel'=>'Travel to '];
 $rows=topic_offers($loc,12);
 $chips='';foreach(trending_locations() as $l)$chips.='<a class="chip'.(slug($l)===$m[2]?' on':'').'" href="/'.$kind.'/'.slug($l).'">'.flag_icon($l).e($l).'</a>';
 $b='<section class="hero"><div class="eyebrow">'.tg_icon(travel_icon($kind)).'Trending location</div><h1>'.tg_icon(travel_icon($kind)).e($names[$kind].$loc).'</h1><p class="lead">Partner search continues on the brand site. Final price and terms shown before payment.</p></section>'
  .'<div class="chip-row">'.$chips.'</div><div class="searchbox travel">'.tp_form($type).'</div>';
 if($rows)$b.='<h2>Deals in '.e($loc).'</h2><div class="grid">'.implode('',array_map('card',$rows)).'</div>';
 if($type==='tours')$b.='<section class="gyg-box"><h2>Popular tours in '.e($loc).'</h2><p id="gyg-consent-note">The GetYourGuide widget loads after you accept targeted advertising in the cookie banner. You can still search above without it.</p><div data-gyg-href="https://widget.getyourguide.com/default/activities.frame" data-gyg-locale-code="en-US" data-gyg-widget="activities" data-gyg-number-of-items="6" data-gyg-cmp="palv" data-gyg-partner-id="BUKPICP" data-gyg-q="'.e($loc).'"></div></section>';
 layout($names[$kind].$loc.' — palv','Search '.$names[$kind].$loc.' through palv partner brands.',$b);exit;}

if(preg_match('#^/coupons/([a-z0-9-]+)$#',$path,$m)){$label=ucwords(str_replace('-',' ',$m[1]));$rows=topic_offers($label,12);layout($label.' coupons — palv','Coupon codes and partner promos for '.$label.'.','<h1>'.tg_icon('tag').e($label).' coupons</h1>'.coupon_cards().($rows?'<h2>'.tg_icon('fire').'Partner promos</h2><div class="grid">'.implode('',array_map('card',$rows)).'</div>':'<p class="muted">No live promos right now.</p>'));exit;}
if(preg_match('#^/bookings(?:/([a-z0-9-]+))?$#',$path,$m)){header('Location: /hotels'.(!empty($m[1])?'/'.$m[1]:''),true,301);exit;}
if($path==='/coupons'){layout('Coupons — palv','Real coupon codes and partner promos from Awin, AliExpress, Travelpayouts and GetYourGuide feeds.','<h1>'.tg_icon('ticket').'Coupons</h1>'.coupon_cards().'<h2>'.tg_icon('fire').'Partner promos</h2><div class="grid">'.implode('',array_map('card',db()->query("SELECT * FROM offers WHERE demo=0 AND old_price>price ORDER BY (old_price-price) DESC LIMIT 8")->fetchAll())).'</div>'.ad_slot());exit;}
if($path==='/disclosure'){layout('Affiliate disclosure — palv','How palv.org earns affiliate commissions from deals, coupons and travel.','<h1>'.tg_icon('tag').'Affiliate disclosure</h1><p>palv.org is a deals, price-comparison, coupon and travel search service. Offer, coupon and travel links are affiliate links: palv may earn a commission when you click, book or buy through them, at no extra cost to you. Current affiliate partners are Awin, AliExpress, Travelpayouts (including partner brands such as Aviasales and Booking.com), GetYourGuide and DiscoverCars, plus merchants reached through those networks.</p><p>palv is not the seller or travel provider. Prices, discounts, coupon codes, stock and availability are partner-provided, may be cached, and can change or expire; the merchant or brand price and terms before payment control. Ranking, cheapest-first comparison, similar results from text, link or photo search and price history are informational and may be incomplete. Check exact model, variant, seller, shipping, taxes and total price before buying.</p><p>Clicks pass through a palv redirect for attribution, security and measurement, and the partner or merchant receives the click information needed to attribute commission under their own policies. Targeted-advertising and affiliate widgets load only with consent in the granular cookie banner; sale or sharing for cross-context behavioral advertising only with sale/share consent, never after opt-out or Global Privacy Control. Sensitive data, minors data, uploaded search photos, prompts and tool content are never sold or shared. See <a href="https://palv.org/privacy">Privacy</a>, <a href="https://palv.org/cookies">Cookies</a>, <a href="https://palv.org/advertising">Advertising</a> and <a href="https://palv.org/privacy-choices">Your Privacy Choices</a>.</p>');exit;}
if($path==='/guides'||preg_match('#^/guides/#',$path)){header('Location: /',true,301);exit;}
if(preg_match('#^/offer/(\d+)#',$path,$m)){$st=$pdo->prepare("SELECT * FROM offers WHERE id=?");$st->execute([$m[1]]);$o=$st->fetch();if(!$o){http_response_code(404);echo 'Not found';exit;}
 realtime_search($o['title']);
 $st=$pdo->prepare("SELECT * FROM offers WHERE id=?");$st->execute([$m[1]]);$o=$st->fetch()?:$o;
 $hist=$pdo->prepare("SELECT price,currency,seen_at FROM price_history WHERE offer_id=? ORDER BY seen_at DESC LIMIT 200");$hist->execute([$o['id']]);$h='';$prices=[];
 $histRows=array_reverse($hist->fetchAll());foreach($histRows as $r){$h.='<li>'.e(palv_xml_date($r['seen_at'])).' — '.e(money($r['price'],$r['currency'])).'</li>';if($r['price'])$prices[]=(float)$r['price'];}
 $group=similar($o,30);array_unshift($group,$o);
 // same product: strong title overlap or same category+type, dedupe store+price
 $words=array_filter(preg_split('/\W+/',strtolower($o['title'])),fn($w)=>strlen($w)>2);
 $same=[];$seen=[];
 foreach($group as $r){$overlap=0;foreach($words as $w)if(str_contains(strtolower($r['title']),$w))$overlap++;
  if($r['id']!=$o['id']&&$overlap<max(2,(int)ceil(count($words)*.35)))continue;
  $k=strtolower($r['merchant']).'|'.$r['price'];if(isset($seen[$k]))continue;$seen[$k]=1;$same[]=$r;}
 usort($same,fn($a,$b)=>(($a['price']??PHP_FLOAT_MAX)<=>($b['price']??PHP_FLOAT_MAX)));
 $cheapest=$same[0]['price']??null;$rows='<div class="cmp-wrap"><table class="cmp"><thead><tr><th>Store</th><th>Price</th><th>Vs cheapest</th><th></th></tr></thead><tbody>';
 foreach($same as $i=>$r){$save=($cheapest&&$r['price'])?$r['price']-$cheapest:0;
  $rows.='<tr'.($i===0?' class="best"':'').'><td><span class="store">'.e($r['merchant']?:ucfirst($r['source'])).' <span class="verified" title="Partner store">✓</span></span>'.($i===0?' <span class="disc">Cheapest</span>':'').'<div class="cmp-title">'.e($r['title']).'</div></td>'
  .'<td class="cmp-price">'.e(money($r['price'],$r['currency'])).' '.(plausible_old($r['price'],$r['old_price'])?'<span class="old">'.e(money($r['old_price'],$r['currency'])).'</span>':'').'</td>'
  .'<td class="muted">'.($save>0?'+'.e(money($save,$r['currency'])):'—').'</td>'
  .'<td><a class="btn btn-primary" href="/go?id='.(int)$r['id'].'" rel="sponsored nofollow">View</a></td></tr>';}
 $rows.='</tbody></table></div><p class="muted cmp-note">Partner stores. Check rating, shipping, returns and final price before paying.</p>';
 $coupons='';try{ensure_coupons();$merchants=array_unique(array_map(fn($r)=>$r['merchant'],$same));
  $cs=$pdo->prepare("SELECT merchant,title,code,terms FROM coupons WHERE merchant LIKE ? ESCAPE '\\' AND (expires_at IS NULL OR expires_at='' OR expires_at>=date('now')) ORDER BY updated_at DESC LIMIT 6");
  foreach(array_slice($merchants,0,10) as $mer){$cs->execute([palv_like_pattern((string)$mer)]);foreach($cs as $c)$coupons.='<article class="coupon"><div class="store">'.e($c['merchant']).' <span class="verified">✓</span></div><h3>'.e($c['title']).'</h3>'.($c['code']?'<p><code>'.e($c['code']).'</code></p>':'').'<p class="muted">'.e($c['terms']?:'Check terms at the store.').'</p></article>';}
 }catch(Throwable $ex){}
 $couponsHtml=$coupons?'<h2>'.tg_icon('ticket').'Applicable coupons</h2><div class="grid">'.$coupons.'</div>':'<p class="coupon-line">'.tg_icon('ticket').'No coupon for these stores today.</p>';
 $simRows=array_values(array_filter($group,fn($r)=>(int)$r['id']!==(int)$o['id']));
 usort($simRows,function($a,$b)use($o){$sa=(($a['type']??'')===($o['type']??'')?2:0)+(($a['category']??'')===($o['category']??'')?1:0);$sb=(($b['type']??'')===($o['type']??'')?2:0)+(($b['category']??'')===($o['category']??'')?1:0);return $sb<=>$sa;});
 $sim='';foreach(array_slice($simRows,0,8) as $s)$sim.=card($s);
 $histNote='';
 if($prices){$lo=min($prices);$hi=max($prices);$range=max($hi-$lo,$hi*0.05,1);$pts=[];
  foreach($prices as $i=>$pr){$x=count($prices)>1?round(10+$i*(580/(count($prices)-1)),1):300;$y=round(90-(($pr-$lo)/$range)*70,1);$pts[]=$x.','.$y;}
  $chart=count($prices)>1?'<polyline points="'.implode(' ',$pts).'" fill="none" stroke="#1677ff" stroke-width="2.5" stroke-linejoin="round"/>':'<circle cx="300" cy="'.explode(',',$pts[0])[1].'" r="5" fill="#1677ff"/>';
  $histNote=count($prices)===1
   ?'<div class="hist-box hist-one"><p><strong>'.e(money($prices[0],$o['currency'])).'</strong> <span class="muted">first check — history builds as partner feeds refresh.</span></p></div>'
   :'<div class="hist-box"><svg class="hist-chart" viewBox="0 0 600 110" role="img" aria-label="Price history chart"><line x1="10" y1="95" x2="590" y2="95" stroke="#2b2b33"/>'.$chart.'</svg>'
   .'<p class="muted">Lowest '.e(money($lo,$o['currency'])).' · Highest '.e(money($hi,$o['currency'])).' · '.count($prices).' checks</p></div>';}
 $schemaOffer=['@type'=>'Offer','price'=>$o['price'],'priceCurrency'=>$o['currency'],'seller'=>['@type'=>'Organization','name'=>$o['merchant']?:'Partner'],'url'=>site_base().'/go?id='.(int)$o['id']];
 $availMap=['in_stock'=>'https://schema.org/InStock','out_of_stock'=>'https://schema.org/OutOfStock','pre_order'=>'https://schema.org/PreOrder','back_order'=>'https://schema.org/BackOrder','limited'=>'https://schema.org/LimitedAvailability'];
 $avail=function_exists('offer_availability')?offer_availability($o):null;
 if($avail&&isset($availMap[$avail]))$schemaOffer['availability']=$availMap[$avail];
 $schema=['@context'=>'https://schema.org','@type'=>($o['category']==='tours'?'TouristTrip':($o['type']==='product'?'Product':'Service')),'name'=>$o['title'],'image'=>img_url($o['image'],840,840),'offers'=>$schemaOffer];
 $rating=function_exists('offer_rating')?offer_rating($o):null;
 if($rating&&($rating['kind']??'')==='product'&&preg_match('#^([0-9]+(?:\.[0-9]+)?)/([0-9]+)$#',trim((string)$rating['label']),$rm)&&(float)$rm[1]>0&&(float)$rm[1]<=(float)$rm[2])
  $schema['aggregateRating']=['@type'=>'AggregateRating','ratingValue'=>$rm[1],'bestRating'=>$rm[2],'worstRating'=>'0'];
 $o['old_price']=plausible_old($o['price'],$o['old_price']);$disc=($o['old_price']&&$o['price'])?round(100-($o['price']/$o['old_price']*100)):0;
 layout($o['title'].' — compare prices | palv','Compare '.$o['title'].' across stores, cheapest first, with coupons and price history.',
 '<script type="application/ld+json">'.json_encode($schema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE).'</script><article>'
 .'<div class="offer-hero"><div class="offer-media"><img src="'.e(img_url($o['image'],840,840)).'" alt="'.e($o['title']).'" onerror="this.onerror=null;this.src=\'/fallback.svg\'">'.($disc?'<span class="disc-badge">-'.$disc.'%</span>':'').'</div>'
 .'<div class="offer-panel"><div class="store">'.e($o['merchant']?:ucfirst($o['source'])).' <span class="verified" title="Partner store">✓</span></div>'
 .'<h1>'.e($o['title']).'</h1>'
 .'<p class="offer-price">'.e(money($o['price'],$o['currency'])).' '.($o['old_price']?'<span class="old">'.e(money($o['old_price'],$o['currency'])).'</span>':'').($disc?' <span class="disc">'.$disc.'% off</span>':'').'</p>'
 .'<p class="muted">Partner store via '.e(ucfirst($o['source'])).'. Final price, taxes and terms confirmed at the store before payment.</p>'
 .'<p class="offer-cta"><a class="btn btn-primary btn-large" href="/go?id='.(int)$o['id'].'" rel="sponsored nofollow">View at store →</a> <a class="btn" href="/?q='.urlencode($o['title']).'">Find similar</a></p>'
 .'<p class="muted offer-note">Affiliate link — palv may earn a commission at no extra cost to you. <a href="/disclosure">Disclosure</a></p></div></div>'
 .'<h2>'.tg_icon('tag').'Same product, cheapest first</h2>'.$rows
 .$couponsHtml
 .'<h2>'.tg_icon('search').'Price history</h2>'.($histNote?:'<p class="coupon-line">No history yet — it builds as partner feeds refresh.</p>')
 .($sim?'<h2>'.tg_icon('gift').'Similar</h2><div class="grid">'.$sim.'</div>':'').'</article>');exit;}

// home / search / similar
$q=mb_substr(trim(is_scalar($_GET['q']??null)?(string)$_GET['q']:''),0,200);$type=is_scalar($_GET['type']??null)?(string)$_GET['type']:'';$link=mb_substr(trim(is_scalar($_GET['link']??null)?(string)$_GET['link']:''),0,2048);if($link===''&&preg_match('#^https?://#i',$q)){$link=$q;$q='';}
if($link){$host=parse_url($link,PHP_URL_HOST)?:'';$q=trim(str_replace(['www.','.com','.br'],' ',$host).' '.basename(parse_url($link,PHP_URL_PATH)?:''));}
if($q!=='')realtime_search($q);
$where=["demo=0"];$params=[];
if($q!==''){$where[]="(title LIKE ? ESCAPE '\\' OR category LIKE ? ESCAPE '\\' OR brand LIKE ? ESCAPE '\\' OR merchant LIKE ? ESCAPE '\\')";$qp=palv_like_pattern($q);array_push($params,$qp,$qp,$qp,$qp);$where[]="(type<>'product' OR (".hot_where_sql()."))";}
if(in_array($type,['product','service','hotel','car'],true)){$where[]="type=?";$params[]=$type;}
$sort=$_GET['sort']??'recommended';
$order=$sort==='price'?"(price IS NULL),price ASC":($sort==='discount'?"(old_price-price) DESC":"(old_price IS NOT NULL AND price IS NOT NULL) DESC,updated_at DESC");
$st=$pdo->prepare("SELECT * FROM offers WHERE ".implode(' AND ',$where)." ORDER BY $order LIMIT 60");$st->execute($params);$offers=$st->fetchAll();
$imgNote='';$isSearch=($q!==''||$link!=='');
if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_FILES['image'])&&$_FILES['image']['error']===UPLOAD_ERR_OK&&($_FILES['image']['size']??0)<=8388608&&is_uploaded_file($_FILES['image']['tmp_name'])&&palv_image_bytes_ok((string)@file_get_contents($_FILES['image']['tmp_name'],false,null,0,8388608))){$isSearch=true;
 $hash=image_ahash($_FILES['image']['tmp_name']);$imgNote=$hash?'Showing visually similar catalog matches first.':'Image received. Showing catalog matches.';
 if($hash){$all=$pdo->query("SELECT id,source,title,brand,category,price,currency,old_price,image,merchant,img_hash FROM offers WHERE demo=0 AND img_hash IS NOT NULL AND img_hash!='' ORDER BY updated_at DESC LIMIT 3000")->fetchAll();usort($all,fn($a,$b)=>hamming($hash,$a['img_hash'])<=>hamming($hash,$b['img_hash']));if($all)$offers=array_slice($all,0,24);}
}
if($isSearch){
 $tabs='';foreach(['recommended'=>'Recommended','price'=>'Best offers','discount'=>'Visual / discount'] as $k=>$label)$tabs.='<a class="'.($sort===$k?'on':'').'" href="/?q='.urlencode($q).'&sort='.$k.'">'.$label.'</a>';
 $rows='';foreach($offers as $o)$rows.='<article class="result-row"><a href="/offer/'.(int)$o['id'].'-'.e(slug($o['title'])).'"><img src="'.e(img_url($o['image'],440,440)).'" alt="'.e($o['title']).'"></a><div><div class="store">'.e($o['merchant']?:ucfirst($o['source'])).' <span class="verified">✓</span></div><h3><a href="/offer/'.(int)$o['id'].'-'.e(slug($o['title'])).'">'.e($o['title']).'</a></h3><p class="price">'.e(money($o['price'],$o['currency'])).'</p><p><a href="/go?id='.(int)$o['id'].'" rel="sponsored nofollow">View store reputation ›</a></p></div></article>';
 if(!$rows)$rows='<p>No live partner results for this search yet. Try a shorter name, or search tours and travel below.</p><p><a class="btn btn-primary" href="/tours?city='.urlencode($q).'">'.tg_icon('ticket').'Search tours</a> <a class="btn" href="/travel">'.tg_icon('plane').'Travel</a></p>';
 $body=($q!==''?'<p class="term-row"><span class="term-chip">'.e($q).'</span></p>':'').'<p class="muted search-context">Partner stores, cheapest sensible first. Check the final price at the store.</p>'.($imgNote?'<p>'.e($imgNote).'</p>':'').'<div class="sort-tabs">'.$tabs.'</div>'.$rows.'<section class="day-strip" id="day-strip"><button class="day-close" aria-label="Close deals of the day" onclick="document.getElementById(\'day-strip\').remove()">×</button><h2>'.tg_icon('fire').'Deals of the day</h2><div class="carousel">'.implode('',array_map('card',$pdo->query("SELECT * FROM offers WHERE demo=0 AND type='product' AND ".hot_where_sql()." ORDER BY updated_at DESC LIMIT 8")->fetchAll())).'</div></section><p class="muted">The agent can make mistakes. Check details and price at the store.</p>';
 layout('Search — palv','Live partner product search on palv.',$body);exit;
}
$hot=$pdo->query("SELECT o.*,COALESCE(c.n,0) clicks FROM offers o LEFT JOIN (SELECT offer_id,COUNT(*) n FROM clicks GROUP BY offer_id) c ON c.offer_id=o.id WHERE o.demo=0 AND o.type='product' AND ".hot_where_sql('o.')." ORDER BY (CASE WHEN lower(o.title) LIKE '%laptop%' OR lower(o.title) LIKE '%smartphone%' OR lower(o.title) LIKE '%headphone%' OR lower(o.title) LIKE '%smart watch%' OR lower(o.title) LIKE '%camera%' OR lower(o.title) LIKE '%vacuum%' OR lower(o.title) LIKE '%tablet%' THEN 1 ELSE 0 END) DESC,(CASE WHEN o.old_price>o.price AND o.old_price>0 THEN (o.old_price-o.price)/o.old_price ELSE 0 END) DESC,clicks DESC,o.updated_at DESC LIMIT 12")->fetchAll();
$travelDeals=$pdo->query("SELECT * FROM offers WHERE demo=0 AND type<>'product' ORDER BY (CASE WHEN old_price>price AND old_price>0 THEN (old_price-price)/old_price ELSE 0 END) DESC,updated_at DESC LIMIT 8")->fetchAll();
$hotHtml=$hot?'<div class="carousel hot" id="hot-carousel">'.implode('',array_map('card',$hot)).'</div>':'<div class="coupon-empty">'.tg_icon('tag').'Product feeds are connecting. Search a category below, live partner results, no filler.</div>';
$rec=$pdo->query("SELECT * FROM offers WHERE demo=0 AND type='product' AND ".hot_where_sql()." ORDER BY updated_at DESC LIMIT 12")->fetchAll();
$recHtml=$rec?'<div class="section-head"><div><h2>'.tg_icon('gift').'Recommendations</h2><p>Real partner products, store and price up front.</p></div></div><div class="grid rec-grid">'.implode('',array_map('card',$rec)).'</div>':'';
$travelHtml=$travelDeals?'<div class="section-head"><div><h2>'.tg_icon('ticket').'Travel deals</h2><p>Tours and activities, separate from product hot deals.</p></div><a href="/tours">All tours</a></div><div class="carousel">'.implode('',array_map('card',$travelDeals)).'</div>':'';
$topicCards=[];foreach(product_topics() as $k=>$t){$n=count(topic_offers($t[1],1));$topicCards[]='<a class="topic-card" href="/deals/'.$k.'"><strong>'.tg_icon(topic_icon($k)).$t[0].'</strong><span>'.($n?'Live deals':'Search live').' →</span></a>';}
$topicsTop=implode('',array_slice($topicCards,0,12));$topicsRest=implode('',array_slice($topicCards,12));
$locChips='';foreach(trending_locations() as $l)$locChips.='<a class="chip" href="/travel/'.slug($l).'">'.flag_icon($l).e($l).'</a>';
$couponsHome=coupon_cards(false);
$body='<section class="hero"><div class="eyebrow">'.tg_icon('search').'Search · Compare · Save</div><h1>Global deals, compared.</h1><p class="lead">Tap search: products, bookings, travels or car rent. Paste a link or send a photo too.</p></section>
<div class="section-head" id="deals"><div><h2>'.tg_icon('fire').'Hot deals</h2><p>Physical products only, biggest discount first.</p></div><a href="/?sort=discount&q=deal">See all →</a></div>
'.$hotHtml.ad_slot().$recHtml.'
<div class="section-head"><div><h2>'.tg_icon('tag').'High-ticket products</h2><p>Pick a topic, compare live.</p></div></div>
<div class="topic-grid">'.$topicsTop.'</div>
<div class="topic-grid topic-rest" id="topic-rest" hidden>'.$topicsRest.'</div>
<p class="topic-more"><button class="chip" id="topic-toggle" aria-expanded="false" onclick="var r=document.getElementById(\'topic-rest\');var open=r.hidden;r.hidden=!open;this.setAttribute(\'aria-expanded\',open);this.textContent=open?\'Show fewer categories\':\'Show all '.count($topicCards).' categories\'">Show all '.count($topicCards).' categories</button></p>
'.$travelHtml.'<div class="section-head" id="travel"><div><h2>'.tg_icon('plane').'Travel &amp; hotels</h2><p>Flights, stays, tours and cars — pick a trending place or a service.</p></div><a href="/travel">All travel →</a></div>
<div class="chip-row">'.$locChips.'</div><div class="travel-grid">
<article class="travel-card"><h3><a href="/flights">'.tg_icon('plane').'Flights</a></h3><p>Compare routes and dates, cheapest first.</p><a class="btn btn-primary" href="/flights">'.tg_icon('plane').'Search flights</a></article>
<article class="travel-card"><h3><a href="/hotels">'.tg_icon('hotel').'Hotels</a></h3><p>Stays worldwide, final price before payment.</p><a class="btn btn-primary" href="/hotels">'.tg_icon('hotel').'Search hotels</a></article>
<article class="travel-card"><h3><a href="/tours">'.tg_icon('ticket').'Tours</a></h3><p>Tickets and activities in trending cities.</p><a class="btn btn-primary" href="/tours">'.tg_icon('ticket').'Search tours</a></article>
<article class="travel-card"><h3><a href="/cars">'.tg_icon('car').'Car Rent</a></h3><p>Rental cars by pickup city, terms upfront.</p><a class="btn btn-primary" href="/cars">'.tg_icon('car').'Search cars</a></article></div>'
.($couponsHome?'<div class="section-head" id="coupons"><div><h2>'.tg_icon('ticket').'Coupons</h2><p>Codes from partner feeds.</p></div><a href="/coupons">All coupons →</a></div>'.$couponsHome:'');
layout('palv — global deals, compared','Global hot deals, high-ticket products, coupons, travel and hotels. Live partner offers, price history and similar deals.',$body);
