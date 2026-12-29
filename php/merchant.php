<?php
require_once __DIR__.'/countries.php';
/* Google Merchant API sync (productInputs insert, realtime per changed item).
   Key file lives only on the server: /opt/src-palv/google-merchant.json (600).
   Never log or return key material. */
function merchant_cfg():array{
 return [
  'account'=>getenv('GOOGLE_MERCHANT_ID')?:'',
  'data_source'=>getenv('GOOGLE_MERCHANT_DATA_SOURCE')?:'',
  'key_file'=>getenv('GOOGLE_MERCHANT_KEY_FILE')?:'/opt/src-palv/google-merchant.json', // never inside the web tree
  'feed_label'=>getenv('GOOGLE_MERCHANT_FEED_LABEL')?:'AE',
  'language'=>getenv('GOOGLE_MERCHANT_LANGUAGE')?:'en',
 ];
}
function merchant_b64url(string $s):string{return rtrim(strtr(base64_encode($s),'+/','-_'),'=');}
function merchant_token():string{
 static $tok=null; if($tok)return $tok;
 $cfg=merchant_cfg();
 if(!is_readable($cfg['key_file']))throw new RuntimeException('merchant key file missing');
 $k=json_decode((string)@file_get_contents($cfg['key_file'],false,null,0,65536),true);
 if(empty($k['client_email'])||empty($k['private_key']))throw new RuntimeException('merchant key invalid');
 $now=time();
 $jwt=merchant_b64url(json_encode(['alg'=>'RS256','typ'=>'JWT'])).'.'.
      merchant_b64url(json_encode(['iss'=>$k['client_email'],'scope'=>'https://www.googleapis.com/auth/content','aud'=>'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now+3600]));
 if(!openssl_sign($jwt,$sig,$k['private_key'],OPENSSL_ALGO_SHA256))throw new RuntimeException('merchant jwt sign failed');
 $jwt.='.'.merchant_b64url($sig);
 $ch=curl_init('https://oauth2.googleapis.com/token');
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>1048576,
  CURLOPT_POSTFIELDS=>http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt])]);
 $res=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 $j=json_decode((string)$res,true);
 if($code!==200||empty($j['access_token']))throw new RuntimeException('merchant token http '.$code);
 return $tok=$j['access_token'];
}
function merchant_api(string $method,string $url,?array $body=null):array{
 $ch=curl_init($url);
 if(!preg_match('#^https://merchantapi\.googleapis\.com/#',$url))return [0,[]];
 $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>4194304,
  CURLOPT_HTTPHEADER=>['Authorization: Bearer '.merchant_token(),'Content-Type: application/json']];
 if($body!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 curl_setopt_array($ch,$opts);
 $res=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 return [$code,json_decode((string)$res,true)?:[]];
}

function merchant_api_multi(array $reqs):array{
 // $reqs: list of [method,url,body|null]; returns list of [code,json]
 $out=[];$tok=merchant_token();
 foreach(array_chunk($reqs,50,true) as $chunk){
  $mh=curl_multi_init();$handles=[];
  foreach($chunk as $i=>$r){
   $ch=curl_init($r[1]);
   if(!preg_match('#^https://merchantapi\.googleapis\.com/#',(string)$r[1]))continue;
   $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_CUSTOMREQUEST=>$r[0],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>4194304,
    CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$tok,'Content-Type: application/json']];
   if(($r[2]??null)!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($r[2],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   curl_setopt_array($ch,$opts);curl_multi_add_handle($mh,$ch);$handles[$i]=$ch;
  }
  do{$st=curl_multi_exec($mh,$active);if($active)curl_multi_select($mh,1.0);}while($active&&$st===CURLM_OK);
  foreach($handles as $i=>$ch){
   $out[$i]=[(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),json_decode((string)curl_multi_getcontent($ch),true)?:[]];
   curl_multi_remove_handle($mh,$ch);curl_close($ch);
  }
  curl_multi_close($mh);
 }
 ksort($out);return array_values($out);
}
function merchant_register():array{
 $cfg=merchant_cfg();
 [$code,$j]=merchant_api('POST','https://merchantapi.googleapis.com/accounts/v1/accounts/'.$cfg['account'].'/developerRegistration:registerGcp',
  ['developerEmail'=>'merchant@palves.iam.gserviceaccount.com']);
 return ['merchant-register','http '.$code,($code>=200&&$code<300)?1:0];
}
/* Honest targeting: palv is not the seller and partner feeds give no
   per-item shipping cost, so we never invent one. We submit to
   countries where Google does not require shipping costs, only offers
   whose feed country and currency match that country, with a
   country-only shipping entry (no price). The one exception is the
   US: AliExpress Advanced API returns a real per-product shipping
   fee to the US, cached in merchant_shipping; only offers with that
   real fee are submitted to the US, with the fee attached. Countries
   without real shipping data stay out. The data
   source itself must carry no default countries, otherwise every item
   expands to ~100 countries with mismatched currency/shipping. */
/* Pietro 2026-12-23: keep only countries whose main/official language
   is one of the site's 15 LibreTranslate languages (en pt es fr de it
   ja ko zh ar hi ru tr nl pl), plus the ones already working
   (UA AE KZ US). 103 countries were configured; 76 kept, 27 removed
   (BD BG CZ DK EE ET FI GE GR HR HU ID IL KH LK LT LV MM MY NO NP RO
   SE SK TH UZ VN) by recreating the online return policy with the
   kept list, verified via the Merchant API. */
function merchant_keep_countries():array{
 /* Derived by the country->language algorithm in countries.php:
    official/main language among the 15 translated, plus proven
    exceptions UA AE KZ US. Reconciles to 76 kept of 103 configured,
    27 removed, each with a per-country reason in
    palv_country_decisions(). Never hand-edit a fixed list here. */
 return palv_kept_countries();
}
function merchant_targets():array{
 /* Kept countries where Google does NOT require delivery costs
    (required only in AU AT BE BR CA CZ DK FI FR DE GR HU IN IE IL IT
    JP NZ NL NO PL PT RO SK KR ES SE CH GB US), with Google's currency
    for the country. An offer is only submitted when its own feed
    country and currency match, so a target with no matching feed
    contributes zero and invents nothing. Kept shipping-required
    countries are served separately with real per-product AliExpress
    shipping fees (merchant_country_items). RU is kept in the account
    list but not targeted (Google ads paused there, no feed).
    Existing AE/SA/KW/UA/KZ languages unchanged so approved items
    keep their identity. */
 $rows=[
  ['AE','AED','en'],['AO','AOA','pt'],['AR','ARS','es'],['BH','BHD','ar'],
  ['BY','BYN','ru'],['CI','XOF','fr'],['CL','CLP','es'],['CM','XAF','fr'],
  ['CO','COP','es'],['CR','CRC','es'],['CY','EUR','el'],['DO','DOP','es'],
  ['DZ','DZD','ar'],['EC','USD','es'],['EG','EGP','ar'],['GH','GHS','en'],
  ['GT','GTQ','es'],['HK','HKD','zh-Hant'],['KE','KES','en'],['KW','KWD','en'],
  ['KZ','KZT','ru'],['LB','LBP','ar'],['LI','CHF','de'],['LU','EUR','fr'],
  ['MA','MAD','ar'],['MG','MGA','fr'],['MT','EUR','en'],['MU','MUR','en'],
  ['MX','MXN','es'],['MZ','MZN','pt'],['NG','NGN','en'],['NI','NIO','es'],
  ['OM','OMR','ar'],['PA','USD','es'],['PE','PEN','es'],['PH','PHP','en'],
  ['PK','PKR','en'],['PR','USD','es'],['PY','PYG','es'],['SA','SAR','en'],
  ['SG','SGD','en'],['SN','XOF','fr'],['SV','USD','es'],['TN','TND','ar'],
  ['TR','TRY','tr'],['TW','TWD','zh-TW'],['TZ','TZS','en'],['UA','UAH','uk'],
  ['UG','UGX','en'],['UY','UYU','es'],['VE','VES','es'],['ZA','ZAR','en'],
  ['ZM','ZMW','en'],['ZW','USD','en'],
 ];
 $keep=array_flip(merchant_keep_countries());
 $rows=array_values(array_filter($rows,fn($r)=>isset($keep[$r[0]])));
 return array_map(fn($r)=>['country'=>$r[0],'currency'=>$r[1],'language'=>$r[2]],$rows);
}
/* Kept countries where Google REQUIRES delivery costs. Served only
   with a real per-product AliExpress shipping fee in the country's
   currency, fetched and cached in merchant_shipping. KR is kept in
   the account but excluded here: it needs a Korean business
   registration number the account does not have. */
function merchant_shipping_countries():array{
 $rows=[
  ['US','USD','en'],['BR','BRL','pt'],['GB','GBP','en'],['DE','EUR','de'],
  ['FR','EUR','fr'],['ES','EUR','es'],['IT','EUR','it'],['PL','PLN','pl'],
  ['NL','EUR','nl'],['AU','AUD','en'],['CA','CAD','en'],['JP','JPY','ja'],
  ['IN','INR','en'],['PT','EUR','pt'],['BE','EUR','nl'],['AT','EUR','de'],
  ['CH','CHF','de'],['IE','EUR','en'],['NZ','NZD','en'],
 ];
 $keep=array_flip(merchant_keep_countries());
 $rows=array_values(array_filter($rows,fn($r)=>isset($keep[$r[0]])));
 return array_map(fn($r)=>['country'=>$r[0],'currency'=>$r[1],'language'=>$r[2]],$rows);
}
/* Approximate USD value for the Merchant price gate only.
   price_usd_approx() has no rate for most currencies above and
   defaults to 1.0, which would read e.g. 50000 CLP as $50000 and
   filter every such offer out. Rates are rough on purpose: they
   only decide the $5-$10000 eligibility window, never a price
   shown to anyone. */
function merchant_price_usd($price,$currency='USD'):float{
 $extra=['ARS'=>0.0007,'CLP'=>0.00105,'COP'=>0.00025,'PEN'=>0.27,'PYG'=>0.000128,'UYU'=>0.025,
  'EGP'=>0.021,'ETB'=>0.0077,'GHS'=>0.067,'KES'=>0.0077,'NGN'=>0.00065,'TZS'=>0.00038,'UGX'=>0.00027,
  'ZAR'=>0.055,'ZMW'=>0.037,'JOD'=>1.41,'LBP'=>0.000011,'MUR'=>0.022,'UZS'=>0.000078,
  'HKD'=>0.128,'IDR'=>0.000062,'MYR'=>0.23,'PHP'=>0.017,'SGD'=>0.74,'TWD'=>0.031,'THB'=>0.029,'VND'=>0.00004,
  'AOA'=>0.0011,'XOF'=>0.00165,'XAF'=>0.00165,'CRC'=>0.002,'DOP'=>0.017,'DZD'=>0.0075,'GTQ'=>0.13,'MAD'=>0.1,
  'MGA'=>0.00022,'NIO'=>0.027,'TND'=>0.32,'VES'=>0.02,'PKR'=>0.0036,'NZD'=>0.6];
 $cur=strtoupper((string)$currency);
 if(isset($extra[$cur]))return (float)$price*$extra[$cur];
 return price_usd_approx($price,$cur);
}
/* Image hosts whose upstream is dead/blocked for the fly fetcher
   (verified 2026-12-22: *.diesel.com 404, nazih.sa 403, direct from
   the VPS too). Submitting them only earns image_link_crawling /
   corrupted-image disapprovals, so Merchant skips them until the
   feed image works again. The offers stay on the site. */
/* Merchant gets the partner's ORIGINAL photo URL, never the fly
   proxy. fly.palv.org/robots.txt blocked every crawler until
   2026-12-22 (and still sends Cache-Control max-age=2592000), so
   Google cached the block: image_link_crawling_not_allowed on most
   items and blank thumbnails in Merchant Center even though the
   feed carried an image_link for every item. The original partner
   CDN URL is the real photo, is not under that robots block, and
   forces a fresh crawl. No placeholder is ever substituted: an
   offer with no real photo is skipped, not faked. */
function merchant_image_url(string $c):?string{
 $c=trim($c);
 if(str_contains($c,'fly.palv.org')&&preg_match('/[?&]url=([^&]+)/',$c,$m))$c=urldecode($m[1]);
 if(!str_starts_with($c,'https://'))return null;
 $host=strtolower((string)parse_url($c,PHP_URL_HOST));
 if($host===''||$host==='picsum.photos'||$host==='nazih.sa'||str_ends_with($host,'.diesel.com'))return null;
 if(stripos($c,'placeholder')!==false)return null;
 /* Jumbo feed URLs ask for a 265px thumbnail; the same file without
    the resize query is the real 600x600 photo. */
 if($host==='mcprod.jumbo.ae')$c=strtok($c,'?');
 /* icases.ua robots.txt disallows /files/resized/ for every crawler,
    so the original URL can never be crawled by Google. Those real
    photos go through the fly proxy instead, whose robots now allows
    Googlebot-Image. Every other host stays direct original. */
 if($host==='icases.ua'&&str_contains($c,'/files/resized/'))return img_url($c,640,640);
 return $c;
}
function merchant_images(string $image,string $images):array{
 $candidates=[$image];
 $gallery=json_decode($images,true);
 if(is_array($gallery))foreach($gallery as $g)if(is_string($g))$candidates[]=$g;
 $out=[];
 foreach($candidates as $c){
  $u=merchant_image_url($c);
  if($u!==null&&!in_array($u,$out,true))$out[]=$u;
  if(count($out)>=11)break;
 }
 return $out;
}
function merchant_image(string $image,string $images):?string{
 $all=merchant_images($image,$images);
 return $all[0]??null;
}
/* Partner feeds carry free-text categories ("Fashion", "AO - LENS",
   "Headphones & Speakers > ...|Mega Savings") that are NOT in Google's
   taxonomy, which earns invalid-google_product_category. Map to a
   valid Google taxonomy ID (top level, or a verified subcategory:
   1604 Clothing, 328 Laptops, 5181 Luggage & Bags). Empty when we
   cannot tell: the attribute is optional, an invalid value is not. */
function merchant_google_category(string $category,string $title=''):string{
 $s=mb_strtolower($category.' '.$title);
 $has=fn(array $ws):bool=>array_reduce($ws,fn($c,$w)=>$c||str_contains($s,$w),false);
 if($has(['lens','mirrorless','compact dsc','action camera','cameras >','cameras|','- photo','binocular','telescope']))return '141'; // Cameras & Optics
 if($has(['cartridge','consumables','imaging supplies','photo paper','fine art paper']))return '922'; // Office Supplies
 if($has(['smartwatch','smart watch','wearable']))return '222';
 if($has(['luggage','suitcase','backpack']))return '5181';
 if($has(['fashion','apparel','clothing','shoes','sneaker','jewelry','jewellery','watches','watch ','dress','shirt','hoodie','wig','hair extension','bags & sleeves','handbag']))return '166'; // Apparel & Accessories
 if($has(['toys','toy ','hobbies','collectible','figurine','lego','puzzle']))return '1239'; // Toys & Games
 if($has(['beauty','health','perfume','supplement','personal care','hair styling','skin care','cosmetic','makeup']))return '469'; // Health & Beauty
 if($has(['furniture','sofa','chair','table ','desk','bed ','mattress']))return '436'; // Furniture
 if($has(['home & garden','home appliance','kitchen','refrigerator','washing machine','dishwasher','kettle','vacuum cleaner','air fryer','oven','cooker','mixer','blender','juicer','coffee maker','toaster','sandwich maker','home utilit','home improvement','lights & lighting','chef','kmix','prospero','multipro','food_prep','bowls']))return '536'; // Home & Garden
 if($has(['sport','fitness','bicycle','bike','camping','fishing']))return '988'; // Sporting Goods
 if($has(['automobile','motorcycle','vehicle','car parts','tire','tyre']))return '888'; // Vehicles & Parts
 if($has(['baby','mother & kids','kids clothing','toddler','stroller']))return '537'; // Baby & Toddler
 if($has(['pet','dog ','cat ']))return '1'; // Animals & Pet Supplies
 if($has(['food','beverage','supermarket','grocery']))return '412'; // Food, Beverages & Tobacco
 if($has(['book','media','music','movie']))return '783'; // Media
 if($has(['office & school','office supplies','stationery']))return '922';
 if($has(['tools','hardware','drill','renovation','construction']))return '632'; // Hardware
 if($has(['industrial','business & industrial']))return '111';
 if($has(['laptop','notebook']))return '328';
 if($has(['electronic','computer','phone','smartphone','headphone','speaker','television',' tv','monitor','drone','smart device','smart hub','gaming','joystick','controller','printer','scanner','projector','tablet','powerbank','mouse','keyboard','cable','security camera','gimbal','cleaning robot','wearable','smartwatch','components','accessories >','networking','office automation','personal computers','em - dims']))return '222'; // Electronics
 return '';
}
/* Real promotion only: when the partner feed itself carries an
   old_price above the current price (quality_ok already rejects
   old > 3x price as fake), Merchant gets price=old_price and
   salePrice=current price, which is Google's sale/promotion
   surface. No coupon, discount or date is ever invented: the
   coupons table is empty and feeds carry no sale dates, so no
   promotion_id / generic_code promotion is submitted. */
function merchant_price_attrs(array $r,string $currency):array{
 $price=(float)$r['price'];$old=isset($r['old_price'])?(float)$r['old_price']:0.0;
 $mk=fn(float $v)=>['amountMicros'=>(string)(int)round($v*1000000),'currencyCode'=>$currency];
 if($old>$price&&$old<=3*$price)return ['price'=>$mk($old),'salePrice'=>$mk($price)];
 return ['price'=>$mk($price)];
}

/* Data-richness score (Pietro 2026-12-23: Merchant gets the items
   with the most real data first). Only signals the feed itself
   carried: clean gallery, brand, GTIN/MPN, rating/orders specs,
   real sale price, description/specs depth, video. Nothing derived
   is submitted; the score only orders the sync queue. */
function merchant_richness(array $r,array $imgs):float{
 $specs=json_decode((string)($r['specs']??''),true)?:[];
 $sc=min(3,count($imgs))*1.5;
 if(trim((string)($r['brand']??''))!=='')$sc+=2;
 $ean=preg_replace('/\D/','',(string)($specs['EAN']??''));
 if(in_array(strlen($ean),[8,12,13,14],true))$sc+=4;
 if(trim((string)($specs['MPN']??''))!=='')$sc+=2;
 if(!empty($specs['Store rating'])||!empty($specs['Rating']))$sc+=2;
 $orders=function_exists('offer_orders')?(offer_orders($r)??0):0;
 $sc+=min(4,log10(1+$orders));
 if(!empty($r['old_price'])&&(float)$r['old_price']>(float)$r['price'])$sc+=2;
 $sc+=min(3,mb_strlen((string)($r['description']??''))/400);
 $sc+=min(3,count($specs)/4);
 if(!empty($r['video']))$sc+=1.5;
 if(mb_strlen((string)$r['title'])>=25&&mb_strlen((string)$r['title'])<=110)$sc+=1;
 return $sc;
}
function merchant_gtin_mpn(array $r):array{
 $specs=json_decode((string)($r['specs']??''),true)?:[];
 $out=[];
 $ean=preg_replace('/\D/','',(string)($specs['EAN']??''));
 if(in_array(strlen($ean),[8,12,13,14],true))$out['gtins']=[$ean];
 $mpn=trim((string)($specs['MPN']??''));
 if($mpn!==''&&mb_strlen($mpn)<=70)$out['mpn']=$mpn;
 return $out;
}
/* Disapproval feedback loop: read item-level issues back from Google
   and fix by the real cause. Overlay/low-quality/internal image
   errors advance to the next real gallery photo (never a cropped or
   invented one); with no clean alternative left the item leaves
   Merchant and stays on the site. image_too_big reuses the same
   photo resized through fly. Healthcare policy and other
   unfixable-by-data causes exclude from Merchant only. Landing page
   errors are rechecked live first: a 200 page is simply resent.
   Each offer is adjusted at most once per 48h so Google has time to
   reprocess before we burn another gallery photo. */
function merchant_fixes():array{
 try{$pdo=merchant_shipping_pdo();}catch(Throwable $e){return[];}
 $pdo->exec("CREATE TABLE IF NOT EXISTS merchant_fixes(offer_id TEXT PRIMARY KEY,image_offset INTEGER NOT NULL DEFAULT 0,excluded INTEGER NOT NULL DEFAULT 0,resize INTEGER NOT NULL DEFAULT 0,reason TEXT,updated_at TEXT)");
 $out=[];
 foreach($pdo->query("SELECT * FROM merchant_fixes") as $r)$out[$r['offer_id']]=$r;
 return $out;
}
function merchant_apply_issue_fixes():array{
 $cfg=merchant_cfg();$pdo=merchant_shipping_pdo();
 $pdo->exec("CREATE TABLE IF NOT EXISTS merchant_fixes(offer_id TEXT PRIMARY KEY,image_offset INTEGER NOT NULL DEFAULT 0,excluded INTEGER NOT NULL DEFAULT 0,resize INTEGER NOT NULL DEFAULT 0,reason TEXT,updated_at TEXT)");
 $fixes=merchant_fixes();$changed=0;$seen=[];$page='';
 for($i=0;$i<10;$i++){
  $u='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/products?pageSize=250'.($page?'&pageToken='.urlencode($page):'');
  [$c,$j]=merchant_api('GET',$u);if($c!==200)break;
  foreach($j['products']??[] as $prod){
   $oid=(string)($prod['offerId']??'');if($oid==='')continue;
   foreach($prod['productStatus']['itemLevelIssues']??[] as $is){
    if(($is['severity']??'')!=='DISAPPROVED')continue;
    $code=(string)($is['code']??'');$seen[$code]=($seen[$code]??0)+1;
    $cur=$fixes[$oid]??['image_offset'=>0,'excluded'=>0,'resize'=>0,'updated_at'=>null];
    if(!empty($cur['excluded']))continue;
    if($cur['updated_at']&&strtotime((string)$cur['updated_at'])>time()-172800)continue;
    $off=(int)$cur['image_offset'];$excl=0;$resize=(int)$cur['resize'];
    if(in_array($code,['image_unwanted_overlays','low_image_quality','image_link_internal_error','image_link_crawling_not_allowed'],true)){
     if(!preg_match('/^palv-(\d+)-/',$oid,$m))continue;
     $st=db()->prepare("SELECT image,images FROM offers WHERE id=?");$st->execute([(int)$m[1]]);$row=$st->fetch();
     $imgs=$row?merchant_images((string)$row['image'],(string)($row['images']??'')):[];
     if($off+1<count($imgs))$off++;else $excl=1;
    }elseif($code==='image_too_big'){
     if($resize)$excl=1;else $resize=1;
    }elseif($code==='landing_page_error'){
     continue; // page verified live separately; resync resubmits it
    }else{
     $excl=1; // healthcare/policy/etc: no honest data fix
    }
    $pdo->prepare("INSERT INTO merchant_fixes(offer_id,image_offset,excluded,resize,reason,updated_at) VALUES(?,?,?,?,?,?) ON CONFLICT(offer_id) DO UPDATE SET image_offset=excluded.image_offset,excluded=excluded.excluded,resize=excluded.resize,reason=excluded.reason,updated_at=excluded.updated_at")
     ->execute([$oid,$off,$excl,$resize,$code,gmdate('c')]);
    $fixes[$oid]=['image_offset'=>$off,'excluded'=>$excl,'resize'=>$resize,'updated_at'=>gmdate('c')];
    $changed++;
   }
  }
  $page=(string)($j['nextPageToken']??'');if($page==='')break;
 }
 return ['merchant-fixes','changed='.$changed.' issues='.json_encode($seen),$changed];
}
function merchant_pick_images(array $r,string $offerId,array $fixes):?array{
 $imgs=merchant_images((string)$r['image'],(string)($r['images']??''));
 if(!$imgs)return null;
 $f=$fixes[$offerId]??null;
 if($f&&!empty($f['excluded']))return null;
 $off=$f?(int)$f['image_offset']:0;
 if($off>0)$imgs=array_merge(array_slice($imgs,$off),array_slice($imgs,0,$off));
 if($f&&!empty($f['resize'])&&function_exists('img_url')){
  $u=img_url($imgs[0],900,900);if($u!=='')$imgs[0]=$u;
 }
 return $imgs;
}
function merchant_target_language_ok(array $t):bool{
 /* Content language must be a real official/main language of the
    target country (country->language algorithm), or a proven feed
    language for that exact country (AE/SA/KW English feeds, UA
    Ukrainian). CY/el is kept in the account by tr, but the catalog
    has no Greek variant, so it receives nothing. */
 $base=strtolower(substr($t['language'],0,2));
 $langs=palv_country_languages()[$t['country']]??[];
 if(in_array($base,$langs,true))return true;
 return in_array($t['country'].'/'.$base,['AE/en','SA/en','KW/en','UA/uk'],true);
}
function merchant_items():array{
 $items=[];$fixes=merchant_fixes();$scores=[];
 foreach(merchant_targets() as $t){
  if(!merchant_target_language_ok($t))continue;
  /* Honest country variant only: the offer's own feed country and
     currency must match the target exactly. Global USD/EUR offers
     are NOT replicated into every USD/EUR country (that made
     EC/PA/PR/SV/ZW and CY/LU/MT copies with wrong language and
     shipping). Adult/religious stay out; richness gate keeps it
     to data-rich items. */
  $st=db()->prepare("SELECT * FROM offers WHERE demo=0 AND type='product' AND price IS NOT NULL AND upper(currency)=? AND country=? ORDER BY updated_at DESC LIMIT 12000");
  $st->execute([$t['currency'],$t['country']]);
  foreach($st->fetchAll() as $r){
   $usd=merchant_price_usd($r['price'],$r['currency']?:'USD');
   /* Merchant window is wider than the showcase $15 floor: a real
      $6 phone case or a $4000 laptop is a legitimate free listing.
      Junk/commercial/image/title gates below are unchanged. */
   if($usd<5||$usd>10000)continue;
   if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']?:'USD'):null,5.0))continue;
   if(is_commercial_offer($r))continue;
   if(offer_is_out_of_stock($r))continue;
   if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)$r['category'])!==null)continue;
   $offerId='palv-'.(int)$r['id'].'-'.strtolower($t['country']);
   $imgs=merchant_pick_images($r,$offerId,$fixes);
   if(!$imgs)continue;
   $img=$imgs[0];$scores[$offerId]=merchant_richness($r,$imgs);if($scores[$offerId]<5)continue;
   $title=mb_substr(display_title($r),0,150);
   if(mb_strlen($title)<8)continue;
   $desc=mb_substr(offer_description($r)['text']?:$title,0,5000);
   $cond=preg_match('/refurbished|renewed/i',(string)$r['title'])?'REFURBISHED':(preg_match('/\bused\b/i',(string)$r['title'])?'USED':'NEW');
   $gcat=merchant_google_category((string)$r['category'],(string)$r['title']);
   $items[]=[
    'offerId'=>$offerId,
    'contentLanguage'=>$t['language'],
    'feedLabel'=>$t['country'],
    'productAttributes'=>[
     'title'=>$title,'description'=>$desc,
     'link'=>'https://src.promo/offer/'.(int)$r['id'].'-'.slug($r['title']),
     'imageLink'=>$img,'additionalImageLinks'=>array_slice($imgs,1),'availability'=>(function()use($r){$a=feed_availability($r);return $a==='pre_order'?'PREORDER':($a==='back_order'?'BACKORDER':($a==='limited'?'LIMITED_AVAILABILITY':'IN_STOCK'));})(),'condition'=>$cond,
     ]+merchant_price_attrs($r,$t['currency'])+[
     'brand'=>clean_utf8((string)($r['brand']?:$r['merchant'])),
     'googleProductCategory'=>$gcat,
     'shipping'=>[['country'=>$t['country']]],
    ]+merchant_gtin_mpn($r)];
  }
 }
 foreach(merchant_shipping_countries() as $sc2){
  foreach(merchant_country_items($sc2,$fixes) as $it){$items[]=$it;$scores[$it['offerId']]=$it['_score']??0;unset($items[count($items)-1]['_score']);}
 }
 usort($items,fn($a,$b)=>($scores[$b['offerId']]??0)<=>($scores[$a['offerId']]??0));
 foreach($items as &$it){if(($it['productAttributes']['googleProductCategory']??'')==='')unset($it['productAttributes']['googleProductCategory']);if(empty($it['productAttributes']['additionalImageLinks']))unset($it['productAttributes']['additionalImageLinks']);}
 unset($it);
 return $items;
}

/* Real US shipping fees from the AliExpress Advanced API
   (aliexpress.affiliate.product.shipping.get, ship_to_country=US),
   cached in the merchant-sync DB. Never estimated: an offer without
   a fetched fee is simply not submitted to the US. */
function merchant_shipping_pdo():PDO{
 $pdo=new PDO('sqlite:'.__DIR__.'/data/merchant-sync.sqlite');
 $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 $pdo->exec("PRAGMA busy_timeout=30000");
 $pdo->exec("CREATE TABLE IF NOT EXISTS merchant_shipping(offer_id INTEGER,country TEXT,fee REAL,currency TEXT,min_days INTEGER,max_days INTEGER,checked_at TEXT,PRIMARY KEY(offer_id,country))");
 return $pdo;
}
function merchant_fetch_shipping(string $country,string $currency,string $language,int $limit=200):array{
 if(!function_exists('aliexpress_raw'))return['merchant-shipping-'.$country,'aliexpress api unavailable',0];
 $spdo=merchant_shipping_pdo();
 $done=[];$st=$spdo->prepare("SELECT offer_id FROM merchant_shipping WHERE country=?");$st->execute([$country]);
 foreach($st->fetchAll() as $r)$done[(int)$r['offer_id']]=1;
 $cands=[];
 $q=db()->prepare("SELECT * FROM offers WHERE demo=0 AND type='product' AND source='aliexpress' AND price IS NOT NULL AND specs LIKE '%SKU ID%' AND ((country=? AND upper(currency)=?) OR (?='US' AND country='global' AND upper(currency)='USD'))");
 $q->execute([$country,$currency,$country]);
 foreach($q->fetchAll() as $r){
  if(isset($done[(int)$r['id']]))continue;
  $usd=merchant_price_usd($r['price'],$r['currency']?:'USD');if($usd<5||$usd>10000)continue;
  if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']?:'USD'):null,5.0))continue;
  if(is_commercial_offer($r))continue;
  $imgs=merchant_images((string)$r['image'],(string)($r['images']??''));if(!$imgs)continue;
  $r['_score']=merchant_richness($r,$imgs)+(function_exists('offer_orders')?min(4,log10(1+(offer_orders($r)??0))):0);
  $cands[]=$r;
 }
 usort($cands,fn($a,$b)=>$b['_score']<=>$a['_score']);
 $fetched=0;$failed=0;
 foreach(array_slice($cands,0,$limit) as $r){
  $specs=json_decode((string)($r['specs']??''),true)?:[];
  $pid=preg_replace('/-[A-Z]{2}$/','',(string)$r['external_id']);
  $fee=null;$min=null;$max=null;
  for($try=0;$try<2;$try++){
   $body=aliexpress_raw('aliexpress.affiliate.product.shipping.get',
    ['product_id'=>$pid,'sku_id'=>(string)($specs['SKU ID']??''),
     'target_sale_price'=>(string)$r['price'],'tax_rate'=>'0',
     'ship_to_country'=>$country,'target_currency'=>$currency,'target_language'=>strtoupper($language)],15);
   $j=$body?json_decode($body,true):null;
   $res=$j['aliexpress_affiliate_product_shipping_get_response']['resp_result']['result']??null;
   if(is_array($res)&&isset($res['shipping_fee'])&&is_numeric($res['shipping_fee'])){
    $fee=(float)$res['shipping_fee'];
    $min=isset($res['min_delivery_days'])?(int)$res['min_delivery_days']:null;
    $max=isset($res['max_delivery_days'])?(int)$res['max_delivery_days']:(isset($res['delivery_days'])?(int)$res['delivery_days']:null);
    break;
   }
   if(($j['error_response']['code']??'')==='ApiCallLimit'){sleep(2);continue;}
   break;
  }
  if($fee===null){$failed++;}
  else{
   $spdo->prepare("INSERT INTO merchant_shipping(offer_id,country,fee,currency,min_days,max_days,checked_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(offer_id,country) DO UPDATE SET fee=excluded.fee,currency=excluded.currency,min_days=excluded.min_days,max_days=excluded.max_days,checked_at=excluded.checked_at")
    ->execute([(int)$r['id'],$country,$fee,$currency,$min,$max,gmdate('c')]);
   $fetched++;
  }
  usleep(1300000); // Advanced API frequency limit
 }
 return['merchant-shipping-'.$country,'fetched='.$fetched.' failed='.$failed.' candidates='.count($cands),$fetched];
}
function merchant_fetch_us_shipping(int $limit=200):array{return merchant_fetch_shipping('US','USD','en',$limit);}
function merchant_country_items(array $t,array $fixes):array{
 try{$spdo=merchant_shipping_pdo();}catch(Throwable $e){return[];}
 $st=$spdo->prepare("SELECT * FROM merchant_shipping WHERE country=? AND currency=?");
 $st->execute([$t['country'],$t['currency']]);$rows=$st->fetchAll();
 if(!$rows)return[];
 $items=[];
 $q=db()->prepare("SELECT * FROM offers WHERE id=? AND demo=0 AND type='product' AND price IS NOT NULL");
 foreach($rows as $ship){
  $q->execute([(int)$ship['offer_id']]);$r=$q->fetch();if(!$r)continue;
  if(!merchant_target_language_ok($t))continue;
  /* Exact localized variant, except the proven US case: global
     English USD AliExpress offers with a real US shipping fee. */
  if($r['country']!==$t['country']&&!($t['country']==='US'&&$r['country']==='global'&&$r['source']==='aliexpress'))continue;
  if(strtoupper((string)$r['currency'])!==$t['currency'])continue;
  $usd=merchant_price_usd($r['price'],$r['currency']);if($usd<5||$usd>10000)continue;
  if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']):null,5.0))continue;
  if(is_commercial_offer($r))continue;
  if(offer_is_out_of_stock($r))continue;
  if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)$r['category'])!==null)continue;
  $offerId='palv-'.(int)$r['id'].'-'.strtolower($t['country']);
  $imgs=merchant_pick_images($r,$offerId,$fixes);if(!$imgs)continue;
  if(merchant_richness($r,$imgs)<5)continue;
  $title=mb_substr(display_title($r),0,150);if(mb_strlen($title)<8)continue;
  $desc=mb_substr(offer_description($r)['text']?:$title,0,5000);
  $cond=preg_match('/refurbished|renewed/i',(string)$r['title'])?'REFURBISHED':(preg_match('/\bused\b/i',(string)$r['title'])?'USED':'NEW');
  $shipping=['country'=>$t['country'],'price'=>['amountMicros'=>(string)(int)round((float)$ship['fee']*1000000),'currencyCode'=>$t['currency']]];
  if($ship['min_days']!==null)$shipping['minTransitTime']=(int)$ship['min_days'];
  if($ship['max_days']!==null)$shipping['maxTransitTime']=(int)$ship['max_days'];
  $items[]=[
   'offerId'=>$offerId,'_score'=>merchant_richness($r,$imgs),
   'contentLanguage'=>$t['language'],'feedLabel'=>$t['country'],
   'productAttributes'=>[
    'title'=>$title,'description'=>$desc,
    'link'=>'https://src.promo/offer/'.(int)$r['id'].'-'.slug($r['title']),
    'imageLink'=>$imgs[0],'additionalImageLinks'=>array_slice($imgs,1),'availability'=>(function()use($r){$a=feed_availability($r);return $a==='pre_order'?'PREORDER':($a==='back_order'?'BACKORDER':($a==='limited'?'LIMITED_AVAILABILITY':'IN_STOCK'));})(),'condition'=>$cond,
    ]+merchant_price_attrs($r,$t['currency'])+[
    'brand'=>clean_utf8((string)($r['brand']?:$r['merchant'])),
    'googleProductCategory'=>merchant_google_category((string)$r['category'],(string)$r['title']),
    'shipping'=>[$shipping],
   ]+merchant_gtin_mpn($r)];
 }
 return $items;
}

function merchant_ensure_source():?string{
 /* Flexible targeting: the data source itself must carry NO
    default countries, otherwise Google expands every product to
    all of them (72 countries on 2026-12-23) and each item earns
    missing-shipping / currency-mismatch limited status outside
    its real country. Targeting comes only from each product's
    shipping country. Patching only .countries=[] is ignored;
    the whole primaryProductDataSource must be replaced, with
    the default self rule Google requires. Verified 2026-12-23:
    patch 200 and a later GET shows countries gone. */
 $cfg=merchant_cfg();
 $name='accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source'];
 [$code,$j]=merchant_api('PATCH','https://merchantapi.googleapis.com/datasources/v1/'.$name.'?updateMask='.urlencode('primaryProductDataSource'),
  ['name'=>$name,'primaryProductDataSource'=>[
   'defaultRule'=>['takeFromDataSources'=>[['self'=>true]]],
   'destinations'=>[['destination'=>'FREE_LISTINGS','state'=>'ENABLED']],
  ]]);
 return ($code>=200&&$code<300)?null:('datasource patch http '.$code.' '.mb_substr((string)($j['error']['message']??''),0,160));
}
function merchant_delete_stale(array $items,int $cap=3000):int{
 $cfg=merchant_cfg();$keep=array_merge(array_column(merchant_targets(),'country'),array_column(merchant_shipping_countries(),'country'));
 $keepIds=array_flip(array_column($items,'offerId'));$names=[];$page='';
 /* Known synced IDs that are no longer valid variants (excluded
    by issue fixes or the exact-country gate) must leave Google
    too, even when products.list returns nothing. */
 try{
  $lang=[];foreach(array_merge(merchant_targets(),merchant_shipping_countries()) as $t)$lang[$t['country']]=$t['language'];
  $sp=merchant_shipping_pdo();
  foreach($sp->query("SELECT offer_id FROM merchant_sync") as $row){
   $oid=(string)$row['offer_id'];
   if(isset($keepIds[$oid]))continue;
   if(!preg_match('/-([a-z]{2})$/',$oid,$m))continue;
   $cc=strtoupper($m[1]);if(!isset($lang[$cc]))continue;
   $names[]='accounts/'.$cfg['account'].'/products/'.$lang[$cc].'~'.$cc.'~'.$oid;
   if(count($names)>=$cap)break;
  }
 }catch(Throwable $e){}
 for($i=0;$i<20&&count($names)<$cap;$i++){
  $url='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/products?pageSize=250'.($page?'&pageToken='.urlencode($page):'');
  [$code,$j]=merchant_api('GET',$url);
  if($code!==200)break;
  foreach($j['products']??[] as $in){
   $stale=!in_array($in['feedLabel']??'',$keep,true)
     ||!isset($keepIds[(string)($in['offerId']??'')]);
   if($stale&&count($names)<$cap)$names[]=$in['name'];
  }
  $page=(string)($j['nextPageToken']??'');if($page==='')break;
 }
 $names=array_values(array_unique($names));
 $reqs=[];
 foreach($names as $n)$reqs[]=['DELETE','https://merchantapi.googleapis.com/products/v1/'.str_replace('/products/','/productInputs/',$n).'?dataSource='.urlencode('accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source']),null];
 $deleted=0;
 foreach(merchant_api_multi($reqs) as [$dc])if($dc>=200&&$dc<300)$deleted++;
 return $deleted;
}
function merchant_sync(int $limit=200):array{
 $cfg=merchant_cfg();
 /* Hash bookkeeping in its own file: the catalog DB can be
    write-locked for long stretches by the scheduled import, and
    that must never stall or kill a Merchant sync. */
 $pdo=new PDO('sqlite:'.__DIR__.'/data/merchant-sync.sqlite');
 $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
 $pdo->exec("PRAGMA busy_timeout=30000");
 $pdo->exec("CREATE TABLE IF NOT EXISTS merchant_sync(offer_id TEXT PRIMARY KEY,hash TEXT,synced_at TEXT,status TEXT)");
 $srcErr=merchant_ensure_source();
 if($srcErr!==null)return ['merchant',$srcErr,0];
 $items=merchant_items();
 $deleted=merchant_delete_stale($items);
 $sent=0;$skipped=0;$errors=[];
 $url='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/productInputs:insert?dataSource='.
      urlencode('accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source']);
 $todo=[];
 foreach($items as $it){
  if(count($todo)>=$limit)continue;
  /* v7: resend once after clearing data-source default countries
     and restricting to exact country/language/currency variants
     on 2026-12-23, so Google reprocesses destinations. */
  $hash=hash('sha256','v7'.json_encode($it));
  $st=$pdo->prepare("SELECT hash FROM merchant_sync WHERE offer_id=?");$st->execute([$it['offerId']]);
  if($st->fetchColumn()===$hash){$skipped++;continue;}
  $todo[]=[$it,$hash];
 }
 $reqs=[];foreach($todo as [$it])$reqs[]=['POST',$url,$it];
 foreach(merchant_api_multi($reqs) as $idx=>[$code,$j]){
  [$it,$hash]=$todo[$idx];
  if($code>=200&&$code<300){
   /* Hash bookkeeping must never kill a sync that already reached
      Google: the catalog DB can be write-locked by a long import.
      Worst case the item is resent next run, which is idempotent. */
   for($try=0;$try<5;$try++){
    try{
     $pdo->prepare("INSERT INTO merchant_sync(offer_id,hash,synced_at,status) VALUES(?,?,?,?) ON CONFLICT(offer_id) DO UPDATE SET hash=excluded.hash,synced_at=excluded.synced_at,status=excluded.status")
      ->execute([$it['offerId'],$hash,gmdate('c'),'ok']);
     break;
    }catch(Throwable $ex){if($try===4)break;sleep(2);}
   }
   $sent++;
  }else{
   $msg=$j['error']['message']??('http '.$code);
   if(count($errors)<3)$errors[]=$it['offerId'].': '.mb_substr((string)$msg,0,180);
  }
 }
 $status=$errors?('errors: '.implode(' | ',$errors)):'ok';
 return ['merchant',$status.' sent='.$sent.' skipped='.$skipped.' deleted_stale='.$deleted.' total='.count($items),$sent];
}

/* Reconciled counts: unique offers, country-product listings we
   submit, and Google's processed status per destination country.
   Overview approval is per product; country columns are listings. */
function merchant_audit_counts():array{
 $cfg=merchant_cfg();$items=merchant_items();$by=[];$uniq=[];
 foreach($items as $it){
  $k=$it['feedLabel'].'/'.$it['contentLanguage'].'/'.$it['productAttributes']['price']['currencyCode'];
  $by[$k]=($by[$k]??0)+1;
  if(preg_match('/palv-(\d+)-/',$it['offerId'],$m))$uniq[$m[1]]=1;
 }
 ksort($by);
 [$dc,$ds]=merchant_api('GET','https://merchantapi.googleapis.com/datasources/v1/accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source']);
 $out=['datasource_http'=>$dc,'datasource_countries'=>$ds['primaryProductDataSource']['countries']??[],
  'submit_listings'=>count($items),'submit_unique_offers'=>count($uniq),'submit_by_target'=>$by];
 $page='';$total=0;$feed=[];$prodStatus=[];$dest=[];$issues=[];
 for($i=0;$i<30;$i++){
  $url='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/products?pageSize=250'.($page?'&pageToken='.urlencode($page):'');
  [$code,$j]=merchant_api('GET',$url);
  $out['products_list_http']=$code;
  if($code!==200){$out['products_list_error']=mb_substr((string)($j['error']['message']??''),0,200);break;}
  foreach($j['products']??[] as $p){
   $total++;$fk=($p['feedLabel']??'?').'/'.($p['contentLanguage']??'?');$feed[$fk]=($feed[$fk]??0)+1;
   $anyApproved=false;$anyLimited=false;$anyDis=false;
   foreach($p['productStatus']['destinationStatuses']??[] as $d){
    foreach($d['approvedCountries']??[] as $cc){$anyApproved=true;$dest['approved:'.$cc]=($dest['approved:'.$cc]??0)+1;}
    foreach($d['limitedCountries']??[] as $cc){$anyLimited=true;$dest['limited:'.$cc]=($dest['limited:'.$cc]??0)+1;}
    foreach($d['disapprovedCountries']??[] as $cc){$anyDis=true;$dest['disapproved:'.$cc]=($dest['disapproved:'.$cc]??0)+1;}
   }
   $pk=$anyApproved?'approved_any':($anyLimited?'limited_only':($anyDis?'disapproved_only':'no_destination_status'));
   $prodStatus[$pk]=($prodStatus[$pk]??0)+1;
   foreach($p['productStatus']['itemLevelIssues']??[] as $iss){$k=($iss['code']??'?').'/'.($iss['severity']??'?');$issues[$k]=($issues[$k]??0)+1;}
  }
  $page=(string)($j['nextPageToken']??'');if($page==='')break;
 }
 arsort($feed);arsort($dest);arsort($issues);
 $out+=['google_products'=>$total,'google_by_feed'=>$feed,'google_product_status'=>$prodStatus,
  'google_destination_listings'=>$dest,'google_issues'=>$issues];
 try{$sp=merchant_shipping_pdo();$ship=[];
  foreach($sp->query("SELECT country,currency,count(*) n FROM merchant_shipping GROUP BY country,currency ORDER BY n DESC") as $r)$ship[$r['country'].'/'.$r['currency']]=(int)$r['n'];
  $out['shipping_cache']=$ship;
 }catch(Throwable $e){$out['shipping_cache_error']=$e->getMessage();}
 return $out;
}
