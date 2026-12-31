<?php
require_once __DIR__.'/countries.php';
/* Google Merchant API sync (productInputs insert, realtime per changed item).
   Key file lives only on the server: /opt/src-src/google-merchant.json (600).
   Never log or return key material. */
function merchant_cfg():array{
 return [
  'account'=>getenv('GOOGLE_MERCHANT_ID')?:'5939593088',
  'data_source'=>getenv('GOOGLE_MERCHANT_DATA_SOURCE')?:'10806019220',
  'key_file'=>getenv('GOOGLE_MERCHANT_KEY_FILE')?:'/opt/src-src/google-merchant.json', // never inside the web tree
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
 $email=trim((string)(getenv('GOOGLE_MERCHANT_DEVELOPER_EMAIL')?:''));
 if($email==='')return ['merchant-register','skipped: GOOGLE_MERCHANT_DEVELOPER_EMAIL not set',0];
 [$code,$j]=merchant_api('POST','https://merchantapi.googleapis.com/accounts/v1/accounts/'.$cfg['account'].'/developerRegistration:registerGcp',
  ['developerEmail'=>$email]);
 return ['merchant-register','http '.$code,($code>=200&&$code<300)?1:0];
}
/* Honest targeting: src is not the seller and partner feeds give no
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
/* Keep only countries whose main/official language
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
    src_country_decisions(). Never hand-edit a fixed list here. */
 return src_kept_countries();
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
  ['CH','CHF','de'],['IE','EUR','en'],['NZ','NZD','en'],['HU','HUF','hu'],
 ];
 $keep=array_flip(merchant_keep_countries());$keep['HU']=1;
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

/* Phone-case detection from the feed title itself (multilingual).
   Screen protectors, watch/AirPods/tablet/laptop cases are not
   mobile phone cases and must not get category 2353. */
function merchant_is_phone_case(string $title,string $category=''):bool{
 $t=mb_strtolower($title.' '.$category);
 if(preg_match('/screen protector|tempered glass|protective glass|lens protector|camera cover|захисне скло|airpods|apple watch|watch case|ipad|macbook|tablet|laptop|notebook sleeve|charging case|earbuds|earphone|storage box|travel case|battery case|drone|servo|chair|furniture|treadmill|motorcycle|moto |car rearview|mirror cover/iu',$t))return false;
 if(preg_match('/чохол.*(iphone|samsung|galaxy|pixel|xiaomi|redmi|huawei|honor|oppo|vivo|realme|motorola|oneplus|смартфон|телефон)/iu',$t))return true;
 if(preg_match('/\b(phone|mobile|smartphone)\s+(case|cover)\b/iu',$t))return true;
 if(preg_match('/\b(iphone|samsung|galaxy|pixel|xiaomi|redmi)\b[^|]{0,60}\b(case|cover|hardcase|hard case)\b/iu',$t))return true;
 if(preg_match('/\b(case|hardcase|hard case)\b[^|]{0,40}\b(for|compatible with|iphone|samsung|galaxy|pixel)\b/iu',$t))return true;
 if(preg_match('/handyhülle|coque\s+(de téléphone|pour|iphone|samsung)|capinha|capa\s+(para|de|iphone|samsung|celular)|funda\s+(para\s+(iphone|samsung|móvil|celular)|iphone|samsung)/iu',$t))return true;
 return false;
}
/* Real case details extracted only from words the feed itself
   carries in title/description: compatible model, colour,
   material, MagSafe/magnetic. Nothing is inferred beyond the
   literal term present. */
function merchant_case_facts(array $r):array{
 $title=(string)$r['title'];$desc=(string)($r['description']??'');$facts=[];
 $specs=json_decode((string)($r['specs']??''),true)?:[];
 $spec=function($keys)use($specs){foreach($specs as $k=>$v){if(in_array(strtolower(trim((string)$k)),$keys,true)&&trim((string)$v)!=='')return trim((string)$v);}return '';};
 if(preg_match('/(iPhone\s+\d+(?:\s*(?:Pro Max|Pro|Plus|mini|Air))?|iPhone\s+(?:Air|Duo|Fold)|Samsung\s+Galaxy\s+[A-Za-z0-9]+(?:\s*(?:Ultra|Plus|FE))?|Galaxy\s+[A-Za-z]\d+(?:\s*(?:Ultra|Plus|FE))?|Google\s+Pixel\s+\d+[a-z]?(?:\s*(?:Pro XL|Pro|Fold))?|Xiaomi\s+[A-Za-z0-9 ]{2,24}|Redmi\s+[A-Za-z0-9 ]{2,24}|Honor\s+[A-Za-z0-9 ]{2,20}|OnePlus\s+[A-Za-z0-9 ]{2,20})/iu',$title,$m))$facts['model']=trim(preg_replace('/\s+/',' ',$m[1]));
 if(empty($facts['model'])){$mv=$spec(['model','compatible device','compatibility']);if($mv!==''&&mb_strlen($mv)<=60)$facts['model']=$mv;}
 $colors='Dark Cherry|Sandstone|Transparente|Transparent|Clear|Black|White|Blue|Red|Green|Pink|Purple|Orange|Yellow|Grey|Gray|Silver|Gold|Brown|Beige|Navy|Teal|Mint|Lavender|Rose|Titanium|Graphite|Midnight|Starlight|Burgundy|Olive|Cream|Coral|Lilac|Чорний|Білий|Прозорий|Синій|Червоний|Зелений|Рожевий|Фіолетовий|Помаранчевий|Жовтий|Сірий|Срібний|Золотий|Коричневий|Бежевий|Блакитний|Schwarz|Weiß|Blau|Rot|Grün|Rosa|Grau|Silber|Noir|Blanc|Bleu|Rouge|Vert|Gris|Negro|Blanco|Azul|Rojo|Verde|Preto|Branco|Vermelho|Zwart|Wit|Blauw|Rood|Groen|Grijs';
 if(preg_match('/\b('.$colors.')\b/iu',$title,$m))$facts['color']=$m[1];
 if(empty($facts['color'])){$cv=$spec(['color','colour']);if($cv!==''&&mb_strlen($cv)<=60)$facts['color']=$cv;}
 $matMap=['pu leather'=>'PU leather','faux leather'=>'Faux leather','vegan leather'=>'Vegan leather','aramid'=>'Aramid fiber','carbon fiber'=>'Carbon fiber','карбон'=>'Carbon fiber','leather'=>'Leather','silicone'=>'Silicone','tpu'=>'TPU','polycarbonate'=>'Polycarbonate','metal'=>'Metal','aluminium'=>'Aluminium','aluminum'=>'Aluminium','titanium'=>'Titanium','plastic'=>'Plastic','wood'=>'Wood','bamboo'=>'Bamboo','fabric'=>'Fabric','nylon'=>'Nylon','шкіряний'=>'Leather','шкіра'=>'Leather','силіконовий'=>'Silicone','силікон'=>'Silicone','металевий'=>'Metal','пластиковий'=>'Plastic','термополіуретан'=>'Thermoplastic polyurethane','полікарбонат'=>'Polycarbonate','арамід'=>'Aramid fiber','дерево'=>'Wood'];
 foreach($matMap as $term=>$label){if(preg_match('/'.preg_quote($term,'/').'/iu',$title.' '.$desc)){$facts['material']=$label;break;}}
 if(empty($facts['material'])){$mv2=$spec(['material']);if($mv2!==''&&mb_strlen($mv2)<=60)$facts['material']=$mv2;}
 if(preg_match('/magsafe/iu',$title.' '.$desc))$facts['feature']='MagSafe';
 elseif(preg_match('/magnetic|магніт/iu',$title))$facts['feature']='Magnetic';
 elseif(preg_match('/kickstand|ring holder|card holder|wallet case|чохол-книжка/iu',$title))$facts['feature']='Stand/wallet';
 elseif(preg_match('/shockproof|протиударний|rugged|armor/iu',$title))$facts['feature']='Shockproof';
 elseif(preg_match('/waterproof|водонепроник/iu',$title))$facts['feature']='Waterproof';
 return $facts;
}
function merchant_description(array $r,string $lang):string{
 $desc=mb_substr(offer_description($r)['text']?:(string)$r['title'],0,5000);
 /* Feed descriptions truncated mid-word (iCases cuts at ~510
    chars): drop the partial last word instead of submitting it. */
 if(!preg_match('/[.!?…:;»”)]$/u',trim($desc))){$cut=mb_strrpos($desc,' ');if($cut>200)$desc=mb_substr($desc,0,$cut);}
 if(!merchant_is_phone_case((string)$r['title'],(string)($r['category']??'')))return $desc;
 $f=merchant_case_facts($r);if(!$f)return $desc;
 $labels=['uk'=>['Деталі','сумісність','колір','матеріал','особливість'],'pt'=>['Detalhes','compatibilidade','cor','material','recurso'],'es'=>['Detalles','compatibilidad','color','material','característica'],'fr'=>['Détails','compatibilité','couleur','matériau','fonction'],'de'=>['Details','Kompatibilität','Farbe','Material','Merkmal']];
 $l=$labels[$lang]??['Details','compatibility','color','material','feature'];
 $parts=[];
 if(!empty($f['model']))$parts[]=$l[1].': '.$f['model'];
 if(!empty($f['color']))$parts[]=$l[2].': '.$f['color'];
 if(!empty($f['material']))$parts[]=$l[3].': '.$f['material'];
 if(!empty($f['feature']))$parts[]=$l[4].': '.$f['feature'];
 if(!$parts||str_contains($desc,$l[0].':'))return $desc;
 return mb_substr(rtrim($desc).' '.$l[0].': '.implode('; ',$parts).'.',0,5000);
}
function merchant_condition(array $r):string{
 $t=(string)$r['title'];
 if(preg_match('/refurbished|renewed|відновлен|восстановлен/iu',$t))return 'REFURBISHED';
 if(preg_match('/\bused\b|б\/у|вживан|б\.у\.|gebraucht|usado/iu',$t))return 'USED';
 return 'NEW';
}
/* Extra attributes the partner feed already carries but Merchant
   never received: colour, gender, single size, material, pattern,
   product type, unit pricing measure from the title volume, case
   colour/material/compatibility, real video link. Multi-size lists
   are not sent as one size; hash/numeric feed categories are not
   sent as product types. */
function merchant_extra_attrs(array $r):array{
 $specs=json_decode((string)($r['specs']??''),true)?:[];$out=[];
 $spec=function($keys)use($specs){foreach($specs as $k=>$v){if(in_array(strtolower(trim((string)$k)),$keys,true)&&trim((string)$v)!=='')return trim((string)$v);}return '';};
 $color=$spec(['color','colour']);
 $isCase=merchant_is_phone_case((string)$r['title'],(string)($r['category']??''));
 $facts=$isCase?merchant_case_facts($r):[];
 if($color===''&&!empty($facts['color']))$color=$facts['color'];
 if($color!==''&&mb_strlen($color)<=100)$out['color']=clean_utf8($color);
 $material=$spec(['material']);
 if($material===''&&!empty($facts['material']))$material=$facts['material'];
 if($material!==''&&mb_strlen($material)<=100)$out['material']=clean_utf8($material);
 $pattern=$spec(['pattern']);if($pattern!==''&&mb_strlen($pattern)<=100)$out['pattern']=clean_utf8($pattern);
 $gender=strtolower($spec(['gender']));
 if($gender==='female'||$gender==='women'||$gender==='woman')$out['gender']='FEMALE';
 elseif($gender==='male'||$gender==='men'||$gender==='man')$out['gender']='MALE';
 elseif($gender==='unisex')$out['gender']='UNISEX';
 $size=$spec(['size']);
 if($size!==''&&!str_contains($size,',')&&mb_strlen($size)<=50)$out['size']=clean_utf8($size);
 if(preg_match('/éves|kids|children|дитяч/iu',$size.' '.(string)($r['category']??'')))$out['ageGroup']='KIDS';
 if($isCase){
  $out['productTypes']=['Electronics > Communications > Telephony > Mobile Phone Accessories > Mobile Phone Cases'];
  $details=[];
  if(!empty($facts['model']))$details[]=['sectionName'=>'Compatibility','attributeName'=>'Compatible device','attributeValue'=>$facts['model']];
  if(!empty($facts['feature']))$details[]=['sectionName'=>'Features','attributeName'=>'Feature','attributeValue'=>$facts['feature']];
  if($details)$out['productDetails']=$details;
 }else{
  $cat=trim((string)($r['category']??''));$sub=$spec(['subcategory']);
  $human=function($x){return $x!==''&&mb_strlen($x)>=3&&!preg_match('/^[0-9a-f]{6,}$/i',$x)&&!is_numeric($x)&&strtolower($x)!=='general';};
  if($human($cat))$out['productTypes']=[$human($sub)&&strcasecmp($sub,$cat)!==0?clean_utf8($cat.' > '.$sub):clean_utf8($cat)];
 }
 $catText=strtolower((string)($r['category']??'').' '.$spec(['category']));
 if(preg_match('/beauty|health|skincare|makeup|cosmetic|haircare|fragrance|food|grocery|supermarket/iu',$catText)
   &&preg_match('/(\d+(?:[.,]\d+)?)\s*(ml|cl|fl\.?\s*oz|oz|kg|g|l)\b/iu',(string)$r['title'],$m)){
  $unit=strtolower(preg_replace('/\s+/','',$m[2]));if($unit==='floz')$unit='fl oz';
  $out['unitPricingMeasure']=['value'=>(float)str_replace(',','.',$m[1]),'unit'=>$unit];
 }
 if(!empty($r['video'])&&str_starts_with((string)$r['video'],'https://'))$out['videoLinks']=[(string)$r['video']];
 return $out;
}

function merchant_google_category(string $category,string $title=''):string{
 $s=mb_strtolower($category.' '.$title);
 $has=fn(array $ws):bool=>array_reduce($ws,fn($c,$w)=>$c||str_contains($s,$w),false);
 if(merchant_is_phone_case($title,$category))return '2353'; // Mobile Phone Cases
 if($has(['covers & screenguards','screen protector','захисне скло']))return '264'; // Mobile Phone Accessories
 if($has(['skincare','makeup','haircare','foundation','cosmetics','schönheit','beleza e saúde','beleza','uroda i zdrowie','beauté','belleza']))return '469';
 if($has(['haushaltsgeräte','huishoudelijke apparaten','eletrodomésticos','electrodomésticos','elettrodomestici','sprzęt agd','appareils électroménagers']))return '536';
 if($has(['unterhaltungselektronik','eletrônicos','consumentenelektronica','electrónica de consumo','elektronika użytkowa','elettronica di consumo','av機器','composants électronique','consumer electronics']))return '222';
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
 if($has(['schoonheid en gezondheid','bellezza e salute','beauty & health','美及び健康','tagespflege','shampoo','conditioner','eye shadow','lipstick','fragrance','gesichtsreinigung']))return '469';
 if($has(['appareils ménagers','家電','casa e giardino','maison et jardin','huis & tuin','home & garden']))return '536';
 if($has(['deportes y ocio','sport en vrije tijd','sport & freizeit']))return '988';
 if($has(['spielzeug','giocattoli','juguetes','speelgoed']))return '1239';
 if($has(['motorfiets','motociclette','motorrad','motocicletas']))return '888';
 if($has(['cameras','kameras','appareils photo']))return '141';
 if($has(['novelty & special use']))return '222';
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

/* Data-richness score (Merchant gets the items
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
 $fixes=merchant_fixes();$changed=0;$resent=0;$seen=[];$page='';$pages=0;
 for($i=0;$i<120;$i++){$pages++;
  $u='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/products?pageSize=250'.($page?'&pageToken='.urlencode($page):'');
  [$c,$j]=merchant_api('GET',$u);if($c!==200)break;
  foreach($j['products']??[] as $prod){
   $oid=(string)($prod['offerId']??'');if($oid==='')continue;
   foreach($prod['productStatus']['itemLevelIssues']??[] as $is){
    if(($is['severity']??'')!=='DISAPPROVED')continue;
    $code=(string)($is['code']??'');$seen[$code]=($seen[$code]??0)+1;
    $cur=$fixes[$oid]??['image_offset'=>0,'excluded'=>0,'resize'=>0,'updated_at'=>null,'reason'=>null];
    if(!empty($cur['excluded']))continue;
    if(in_array($code,['landing_page_error','image_link_pending_crawl'],true)){
     // The landing page is live; Google needs a fresh submission to
     // recrawl it. Invalidate the sync hash for a bounded batch per
     // run (the hourly cron then resends at most 250), and do not
     // resend the same item again for 48h.
     if($resent>=250)continue;
     if(($cur['reason']??null)===$code.'_resend'&&$cur['updated_at']&&strtotime((string)$cur['updated_at'])>time()-172800)continue;
     $pdo->exec("CREATE TABLE IF NOT EXISTS merchant_sync(offer_id TEXT PRIMARY KEY,hash TEXT,synced_at TEXT,status TEXT)");
     $st=$pdo->prepare("UPDATE merchant_sync SET hash=? WHERE offer_id=?");
     $st->execute(['resend-'.time().'-'.$oid,$oid]);
     if($st->rowCount()===0)continue;
     $pdo->prepare("INSERT INTO merchant_fixes(offer_id,image_offset,excluded,resize,reason,updated_at) VALUES(?,?,?,?,?,?) ON CONFLICT(offer_id) DO UPDATE SET reason=excluded.reason,updated_at=excluded.updated_at")
      ->execute([$oid,(int)($cur['image_offset']??0),0,(int)($cur['resize']??0),$code.'_resend',gmdate('c')]);
     $fixes[$oid]=['image_offset'=>(int)($cur['image_offset']??0),'excluded'=>0,'resize'=>(int)($cur['resize']??0),'reason'=>$code.'_resend','updated_at'=>gmdate('c')];
     $changed++;$resent++;continue;
    }
    if($cur['updated_at']&&strtotime((string)$cur['updated_at'])>time()-172800)continue;
    $off=(int)$cur['image_offset'];$excl=0;$resize=(int)$cur['resize'];
    if(in_array($code,['image_unwanted_overlays','low_image_quality','image_link_internal_error','image_link_crawling_not_allowed'],true)){
     if(!preg_match('/^(?:src|src)-(\d+)-/',$oid,$m))continue;
     $st=db()->prepare("SELECT image,images FROM offers WHERE id=?");$st->execute([(int)$m[1]]);$row=$st->fetch();
     $imgs=$row?merchant_images((string)$row['image'],(string)($row['images']??'')):[];
     if($off+1<count($imgs))$off++;else $excl=1;
    }elseif($code==='image_too_big'){
     if($resize)$excl=1;else $resize=1;
    }elseif(in_array($code,['url_does_not_match_homepage','pending_processing_dropped_item','missing_potentially_required_attribute','title_all_caps','image_link_internal_error_fallback','image_link_broken_fallback','low_image_quality','image_unwanted_overlays_transform'],true)){
     continue; // transient/store-level: resync after verification resubmits it; never exclude
    }elseif(preg_match('/policy_violation|non_product_data|offensive_content|guns_|illegal_drugs|vehicles_|healthcare_|restricted_/',$code)){
     $excl=1; // policy: no honest data fix
    }else{
     continue; // unknown code: do not exclude blindly
    }
    $pdo->prepare("INSERT INTO merchant_fixes(offer_id,image_offset,excluded,resize,reason,updated_at) VALUES(?,?,?,?,?,?) ON CONFLICT(offer_id) DO UPDATE SET image_offset=excluded.image_offset,excluded=excluded.excluded,resize=excluded.resize,reason=excluded.reason,updated_at=excluded.updated_at")
     ->execute([$oid,$off,$excl,$resize,$code,gmdate('c')]);
    $fixes[$oid]=['image_offset'=>$off,'excluded'=>$excl,'resize'=>$resize,'updated_at'=>gmdate('c')];
    $changed++;
   }
  }
  $page=(string)($j['nextPageToken']??'');if($page==='')break;
 }
 return ['merchant-fixes','changed='.$changed.' pages='.$pages.' truncated='.($page!==''?'1':'0').' issues='.json_encode($seen),$changed];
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
 $langs=src_country_languages()[$t['country']]??[];
 if(in_array($base,$langs,true))return true;
 return in_array($t['country'].'/'.$base,['AE/en','SA/en','KW/en','UA/uk'],true);
}
/* Reconciled funnel for the audit: every candidate counted once,
   either ready or with exactly one rejection reason, per country. */
function merchant_funnel(string $country,string $key):void{
 $GLOBALS['merchant_funnel'][$country][$key]=($GLOBALS['merchant_funnel'][$country][$key]??0)+1;
}
/* Shipping the partner feed itself declared (Awin delivery_cost /
   delivery_time, stored in specs by normalize()). Never estimated:
   no declared cost, no shipping price. Currency must match the
   offer currency exactly. */
function merchant_feed_shipping(array $r,string $currency):?array{
 $specs=json_decode((string)($r['specs']??''),true)?:[];
 if(!isset($specs['Shipping cost'])||!is_numeric($specs['Shipping cost']))return null;
 $cur=strtoupper((string)($specs['Shipping currency']??$r['currency']??''));
 if($cur!==strtoupper($currency))return null;
 $fee=(float)$specs['Shipping cost'];if($fee<0||$fee>100000)return null;
 $ship=['country'=>'','price'=>['amountMicros'=>(string)(int)round($fee*1000000),'currencyCode'=>strtoupper($currency)]];
 $dt=(string)($specs['Delivery time']??'');
 if(preg_match('/(\d+)\s*[-\x{2013}]\s*(\d+)/u',$dt,$m)){$ship['minTransitTime']=(int)$m[1];$ship['maxTransitTime']=(int)$m[2];}
 elseif(preg_match('/^(\d+)\b/',trim($dt),$m)){$ship['minTransitTime']=(int)$m[1];$ship['maxTransitTime']=(int)$m[1];}
 return $ship;
}
function merchant_title(string $t):string{
 /* Google flags title_all_caps; normalize shouting titles only. */
 $letters=preg_replace("/[^\p{L}]/u","",$t);$n=mb_strlen($letters);
 if($n>=12){ $upper=mb_strlen(preg_replace("/[^\p{Lu}]/u","",$letters));
  if($upper/$n>0.6) $t=mb_convert_case(mb_strtolower($t),MB_CASE_TITLE,"UTF-8"); }
 return mb_substr($t,0,150);
}
function merchant_items():array{
 $items=[];$fixes=merchant_fixes();$scores=[];$GLOBALS['merchant_funnel']=[];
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
   merchant_funnel($t['country'],'candidate');
   $usd=merchant_price_usd($r['price'],$r['currency']?:'USD');
   /* Merchant window is wider than the showcase $15 floor: a real
      $6 phone case or a $4000 laptop is a legitimate free listing.
      Junk/commercial/image/title gates below are unchanged. */
   if($usd<5||$usd>10000){merchant_funnel($t['country'],'price_window');continue;}
   if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']?:'USD'):null,5.0)){merchant_funnel($t['country'],'quality');continue;}
   if(is_commercial_offer($r)){merchant_funnel($t['country'],'commercial');continue;}
   if(offer_is_out_of_stock($r)){merchant_funnel($t['country'],'out_of_stock');continue;}
   if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)$r['category'])!==null){merchant_funnel($t['country'],'excluded_category');continue;}
   $offerId='src-'.(int)$r['id'].'-'.strtolower($t['country']);
   $imgs=merchant_pick_images($r,$offerId,$fixes);
   if(!$imgs){merchant_funnel($t['country'],'no_clean_image');continue;}
   $img=$imgs[0];$scores[$offerId]=merchant_richness($r,$imgs);if($scores[$offerId]<5){merchant_funnel($t['country'],'richness_below_5');continue;}
   $title=merchant_title(display_title($r));
   if(mb_strlen($title)<8){merchant_funnel($t['country'],'title_short');continue;}
   merchant_funnel($t['country'],'ready');
   $desc=merchant_description($r,$t['language']);
   $cond=merchant_condition($r);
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
     'shipping'=>[(function()use($r,$t){$fs=merchant_feed_shipping($r,$t['currency']);if($fs){$fs['country']=$t['country'];return $fs;}return ['country'=>$t['country']];})()],
    ]+merchant_gtin_mpn($r)+merchant_extra_attrs($r)];
  }
 }
 $seenIds=array_flip(array_column($items,'offerId'));
 foreach(merchant_shipping_countries() as $sc2){
  foreach(merchant_country_items($sc2,$fixes) as $it){if(isset($seenIds[$it['offerId']]))continue;$seenIds[$it['offerId']]=1;$items[]=$it;$scores[$it['offerId']]=$it['_score']??0;unset($items[count($items)-1]['_score']);}
  foreach(merchant_feed_shipping_items($sc2,$fixes) as $it){if(isset($seenIds[$it['offerId']]))continue;$seenIds[$it['offerId']]=1;$items[]=$it;$scores[$it['offerId']]=$it['_score']??0;unset($items[count($items)-1]['_score']);}
 }
 /* Tier focus: tier 1 uncapped and first in
    sync order, tier 2 medium cap, rest low cap. Richest first
    within each country; real shipping gates unchanged. */
 $tier1=['US','GB','CA','AU','DE','FR','IT','ES','NL','CH','JP','NZ','IE','BE','AT'];
 $tier2=['PT','PL','BR'];
 $tierOf=fn($cc)=>in_array($cc,$tier1,true)?0:(in_array($cc,$tier2,true)?1:2);
 usort($items,function($a,$b)use($scores,$tierOf){$t=$tierOf($a['feedLabel'])<=>$tierOf($b['feedLabel']);return $t!==0?$t:(($scores[$b['offerId']]??0)<=>($scores[$a['offerId']]??0));});
 $caps=['PT'=>1000,'PL'=>1000,'BR'=>1000,'UA'=>800,'AE'=>800,'HU'=>600,'BY'=>300,'KZ'=>300,'SA'=>400,'KW'=>250];
 $seen=[];$capped=[];
 foreach($items as $it){$cc=$it['feedLabel'];$cap=$caps[$cc]??($tierOf($cc)===2?500:null);$seen[$cc]=($seen[$cc]??0)+1;if($cap!==null&&$seen[$cc]>$cap){merchant_funnel($cc,'country_cap');continue;}$capped[]=$it;}
 $items=$capped;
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
 $spdo->exec("CREATE TABLE IF NOT EXISTS merchant_shipping_fail(offer_id INTEGER,country TEXT,reason TEXT,attempts INTEGER NOT NULL DEFAULT 0,checked_at TEXT,PRIMARY KEY(offer_id,country))");
 /* A cached fee older than 30 days is refetched (fees change);
    a failure younger than 7 days is not retried, so the hourly
    run walks past known failures to fresh candidates instead of
    burning the API limit on the same top rows forever. */
 $done=[];$st=$spdo->prepare("SELECT offer_id,checked_at FROM merchant_shipping WHERE country=?");$st->execute([$country]);
 foreach($st->fetchAll() as $r)if(strtotime((string)$r['checked_at'])>time()-2592000)$done[(int)$r['offer_id']]=1;
 $st=$spdo->prepare("SELECT offer_id,checked_at FROM merchant_shipping_fail WHERE country=?");$st->execute([$country]);
 foreach($st->fetchAll() as $r)if(strtotime((string)$r['checked_at'])>time()-604800)$done[(int)$r['offer_id']]=1;
 $cands=[];
 $q=db()->prepare("SELECT * FROM offers WHERE demo=0 AND type='product' AND source='aliexpress' AND price IS NOT NULL AND specs LIKE '%SKU ID%' AND ((country=? AND upper(currency)=?) OR (?='US' AND country='global' AND upper(currency)='USD'))");
 $q->execute([$country,$currency,$country]);
 foreach($q->fetchAll() as $r){
  if(isset($done[(int)$r['id']]))continue;
  $usd=merchant_price_usd($r['price'],$r['currency']?:'USD');if($usd<5||$usd>10000)continue;
  if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']?:'USD'):null,5.0))continue;
  if(is_commercial_offer($r))continue;
  if(offer_is_out_of_stock($r))continue;
  if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)($r['category']??''))!==null)continue;
  $imgs=merchant_images((string)$r['image'],(string)($r['images']??''));if(!$imgs)continue;
  $r['_score']=merchant_richness($r,$imgs)+(function_exists('offer_orders')?min(4,log10(1+(offer_orders($r)??0))):0);
  $cands[]=$r;
 }
 usort($cands,fn($a,$b)=>$b['_score']<=>$a['_score']);
 $fetched=0;$failed=0;$reasons=[];
 foreach(array_slice($cands,0,$limit) as $r){
  $specs=json_decode((string)($r['specs']??''),true)?:[];
  $pid=preg_replace('/-[A-Z]{2}$/','',(string)$r['external_id']);
  $fee=null;$min=null;$max=null;$reason='no_fee_in_response';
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
   if(($j['error_response']['code']??'')==='ApiCallLimit'){$reason='ApiCallLimit';sleep(2);continue;}
   if(!empty($j['error_response']))$reason=mb_substr((string)($j['error_response']['code']??'error').':'.(string)($j['error_response']['msg']??$j['error_response']['sub_msg']??''),0,120);
   elseif($body===null)$reason='fetch_failed';
   break;
  }
  if($fee===null){$failed++;$reasons[$reason]=($reasons[$reason]??0)+1;
   try{$spdo->prepare("INSERT INTO merchant_shipping_fail(offer_id,country,reason,attempts,checked_at) VALUES(?,?,?,1,?) ON CONFLICT(offer_id,country) DO UPDATE SET reason=excluded.reason,attempts=merchant_shipping_fail.attempts+1,checked_at=excluded.checked_at")
    ->execute([(int)$r['id'],$country,$reason,gmdate('c')]);}catch(Throwable $e){}
  }
  else{
   $spdo->prepare("INSERT INTO merchant_shipping(offer_id,country,fee,currency,min_days,max_days,checked_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(offer_id,country) DO UPDATE SET fee=excluded.fee,currency=excluded.currency,min_days=excluded.min_days,max_days=excluded.max_days,checked_at=excluded.checked_at")
    ->execute([(int)$r['id'],$country,$fee,$currency,$min,$max,gmdate('c')]);
   $fetched++;
  }
  usleep(1300000); // Advanced API frequency limit
 }
 return['merchant-shipping-'.$country,'fetched='.$fetched.' failed='.$failed.' candidates='.count($cands).' reasons='.json_encode($reasons),$fetched];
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
  merchant_funnel($t['country'],'aliship_candidate');
  $q->execute([(int)$ship['offer_id']]);$r=$q->fetch();if(!$r){merchant_funnel($t['country'],'aliship_missing_offer');continue;}
  if(!merchant_target_language_ok($t))continue;
  /* Exact localized variant, except the proven US case: global
     English USD AliExpress offers with a real US shipping fee. */
  if($r['country']!==$t['country']&&!($t['country']==='US'&&$r['country']==='global'&&$r['source']==='aliexpress')){merchant_funnel($t['country'],'aliship_variant_mismatch');continue;}
  if(strtoupper((string)$r['currency'])!==$t['currency']){merchant_funnel($t['country'],'aliship_currency_mismatch');continue;}
  $usd=merchant_price_usd($r['price'],$r['currency']);if($usd<5||$usd>10000){merchant_funnel($t['country'],'aliship_price_window');continue;}
  if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']):null,5.0)){merchant_funnel($t['country'],'aliship_quality');continue;}
  if(is_commercial_offer($r)){merchant_funnel($t['country'],'aliship_commercial');continue;}
  if(offer_is_out_of_stock($r)){merchant_funnel($t['country'],'aliship_out_of_stock');continue;}
  if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)$r['category'])!==null){merchant_funnel($t['country'],'aliship_excluded_category');continue;}
  $offerId='src-'.(int)$r['id'].'-'.strtolower($t['country']);
  $imgs=merchant_pick_images($r,$offerId,$fixes);if(!$imgs){merchant_funnel($t['country'],'aliship_no_clean_image');continue;}
  if(merchant_richness($r,$imgs)<5){merchant_funnel($t['country'],'aliship_richness_below_5');continue;}
  $title=merchant_title(display_title($r));if(mb_strlen($title)<8){merchant_funnel($t['country'],'aliship_title_short');continue;}
  merchant_funnel($t['country'],'aliship_ready');
  $desc=merchant_description($r,$t['language']);
  $cond=merchant_condition($r);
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
   ]+merchant_gtin_mpn($r)+merchant_extra_attrs($r)];
 }
 return $items;
}

/* Shipping-required countries, partner-feed variant: exact
   country+currency offers whose feed declared a real delivery
   cost (e.g. Awin delivery_cost). Same richness/quality/stock/
   excluded gates as every other Merchant item. */
function merchant_feed_shipping_items(array $t,array $fixes):array{
 if(!merchant_target_language_ok($t))return[];
 $items=[];
 $st=db()->prepare("SELECT * FROM offers WHERE demo=0 AND type='product' AND price IS NOT NULL AND upper(currency)=? AND country=? AND specs LIKE '%Shipping cost%' ORDER BY updated_at DESC LIMIT 12000");
 $st->execute([$t['currency'],$t['country']]);
 foreach($st->fetchAll() as $r){
  merchant_funnel($t['country'],'feedship_candidate');
  $ship=merchant_feed_shipping($r,$t['currency']);
  if(!$ship){merchant_funnel($t['country'],'feedship_no_declared_cost');continue;}
  $usd=merchant_price_usd($r['price'],$r['currency']);if($usd<5||$usd>10000){merchant_funnel($t['country'],'feedship_price_window');continue;}
  if(!quality_ok((string)$r['title'],$usd,$r['old_price']?merchant_price_usd($r['old_price'],$r['currency']):null,5.0)){merchant_funnel($t['country'],'feedship_quality');continue;}
  if(is_commercial_offer($r)){merchant_funnel($t['country'],'feedship_commercial');continue;}
  if(offer_is_out_of_stock($r)){merchant_funnel($t['country'],'feedship_out_of_stock');continue;}
  if(function_exists('excluded_category_reason')&&excluded_category_reason((string)$r['title'],(string)$r['category'])!==null){merchant_funnel($t['country'],'feedship_excluded_category');continue;}
  $offerId='src-'.(int)$r['id'].'-'.strtolower($t['country']);
  $imgs=merchant_pick_images($r,$offerId,$fixes);if(!$imgs){merchant_funnel($t['country'],'feedship_no_clean_image');continue;}
  if(merchant_richness($r,$imgs)<5){merchant_funnel($t['country'],'feedship_richness_below_5');continue;}
  $title=merchant_title(display_title($r));if(mb_strlen($title)<8){merchant_funnel($t['country'],'feedship_title_short');continue;}
  $ship['country']=$t['country'];
  $desc=merchant_description($r,$t['language']);
  $cond=merchant_condition($r);
  merchant_funnel($t['country'],'feedship_ready');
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
    'shipping'=>[$ship],
   ]+merchant_gtin_mpn($r)+merchant_extra_attrs($r)];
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
function merchant_delete_stale(array $items,int $cap=10000):int{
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
 for($i=0;$i<120&&count($names)<$cap;$i++){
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
 foreach(merchant_api_multi($reqs) as $idx=>[$dc])if($dc>=200&&$dc<300){$deleted++;
  /* Drop the sync bookkeeping too, or every later run re-deletes
     the same ghost IDs and burns the stale cap. */
  $nm=$names[$idx]??'';$oid=substr($nm,strrpos($nm,'~')+1);
  if($oid!=='')try{merchant_shipping_pdo()->prepare("DELETE FROM merchant_sync WHERE offer_id=?")->execute([$oid]);}catch(Throwable $e){}
 }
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
 $sent=0;$errors=[];$errCount=0;
 $url='https://merchantapi.googleapis.com/products/v1/accounts/'.$cfg['account'].'/productInputs:insert?dataSource='.
      urlencode('accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source']);
 /* Google free listings expire ~30 days after the last update, so
    an unchanged hash is NOT a reason to never resend: items whose
    last successful sync is over 7 days old are refreshed before
    they can expire. Priority: changed/new first (richness order),
    then refresh-due oldest first, so the tail is never starved by
    hourly import churn at the top. Counts reconcile:
    total = sent + errors + skipped_fresh + remaining. */
 $known=[];
 foreach($pdo->query("SELECT offer_id,hash,synced_at FROM merchant_sync") as $row)$known[$row['offer_id']]=$row;
 $changed=[];$refresh=[];$skippedFresh=0;
 foreach($items as $it){
  $hash=hash('sha256','v7'.json_encode($it));
  $k=$known[$it['offerId']]??null;
  if($k===null||$k['hash']!==$hash){$changed[]=[$it,$hash];continue;}
  $age=time()-(strtotime((string)$k['synced_at'])?:0);
  if($age>604800)$refresh[]=[$it,$hash,(string)$k['synced_at']];
  else $skippedFresh++;
 }
 usort($refresh,fn($a,$b)=>strcmp($a[2],$b[2]));
 $queue=array_merge($changed,$refresh);
 $todo=array_slice($queue,0,$limit);
 $remaining=count($queue)-count($todo);
 $reqs=[];foreach($todo as $t)$reqs[]=['POST',$url,$t[0]];
 foreach(merchant_api_multi($reqs) as $idx=>[$code,$j]){
  [$it,$hash]=$todo[$idx];
  if($code>=200&&$code<300){
   for($try=0;$try<5;$try++){
    try{
     $pdo->prepare("INSERT INTO merchant_sync(offer_id,hash,synced_at,status) VALUES(?,?,?,?) ON CONFLICT(offer_id) DO UPDATE SET hash=excluded.hash,synced_at=excluded.synced_at,status=excluded.status")
      ->execute([$it['offerId'],$hash,gmdate('c'),'ok']);
     break;
    }catch(Throwable $ex){if($try===4)break;sleep(2);}
   }
   $sent++;
  }else{
   $errCount++;
   $msg=$j['error']['message']??('http '.$code);
   if(count($errors)<3)$errors[]=$it['offerId'].': '.mb_substr((string)$msg,0,180);
  }
 }
 $status=$errors?('errors: '.implode(' | ',$errors)):'ok';
 return ['merchant',$status.' sent='.$sent.' errors='.$errCount.' changed='.count($changed).' refresh_due='.count($refresh).' skipped_fresh='.$skippedFresh.' remaining='.$remaining.' deleted_stale='.$deleted.' total='.count($items),$sent];
}

/* Reconciled counts: unique offers, country-product listings we
   submit, and Google's processed status per destination country.
   Overview approval is per product; country columns are listings. */
function merchant_audit_counts():array{
 $cfg=merchant_cfg();$items=merchant_items();$by=[];$uniq=[];
 foreach($items as $it){
  $k=$it['feedLabel'].'/'.$it['contentLanguage'].'/'.$it['productAttributes']['price']['currencyCode'];
  $by[$k]=($by[$k]??0)+1;
  if(preg_match('/(?:src|src)-(\d+)-/',$it['offerId'],$m))$uniq[$m[1]]=1;
 }
 ksort($by);
 [$dc,$ds]=merchant_api('GET','https://merchantapi.googleapis.com/datasources/v1/accounts/'.$cfg['account'].'/dataSources/'.$cfg['data_source']);
 $out=['datasource_http'=>$dc,'datasource_countries'=>$ds['primaryProductDataSource']['countries']??[],
  'submit_listings'=>count($items),'submit_unique_offers'=>count($uniq),'submit_by_target'=>$by];
 $page='';$total=0;$feed=[];$prodStatus=[];$dest=[];$issues=[];$statusByFeed=[];$pages=0;
 for($i=0;$i<200;$i++){$pages++;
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
   $statusByFeed[$fk][$pk]=($statusByFeed[$fk][$pk]??0)+1;
   foreach($p['productStatus']['itemLevelIssues']??[] as $iss){$k=($iss['code']??'?').'/'.($iss['severity']??'?');$issues[$k]=($issues[$k]??0)+1;}
  }
  $page=(string)($j['nextPageToken']??'');if($page==='')break;
 }
 arsort($feed);arsort($dest);arsort($issues);
 $out+=['google_products'=>$total,'google_pages_read'=>$pages,'google_truncated'=>$page!=='',
  'google_by_feed'=>$feed,'google_product_status'=>$prodStatus,'google_status_by_feed'=>$statusByFeed,
  'google_destination_listings'=>$dest,'google_issues'=>$issues,
  'funnel_by_country'=>$GLOBALS['merchant_funnel']??[]];
 try{$cat=db()->query("SELECT COUNT(*) total,SUM(type='product') products,SUM(demo=1) demo,SUM(type='product' AND demo=0 AND price IS NOT NULL) priced_products FROM offers")->fetch();
  $out['catalog']=['total'=>(int)$cat['total'],'products'=>(int)$cat['products'],'demo'=>(int)$cat['demo'],'priced_products'=>(int)$cat['priced_products']];
 }catch(Throwable $e){$out['catalog_error']=$e->getMessage();}
 try{$sp2=merchant_shipping_pdo();$syncRows=0;$inSync=0;$refreshDue=0;$oldest=null;
  $submitIds=array_flip(array_column($items,'offerId'));
  foreach($sp2->query("SELECT offer_id,synced_at FROM merchant_sync") as $row){$syncRows++;
   if(isset($submitIds[$row['offer_id']])){$inSync++;
    if(strtotime((string)$row['synced_at'])<time()-604800)$refreshDue++;
    if($oldest===null||$row['synced_at']<$oldest)$oldest=$row['synced_at'];}}
  $out['sync']=['rows'=>$syncRows,'submit_in_sync_table'=>$inSync,'submit_never_sent'=>count($items)-$inSync,
   'refresh_due_over_7d'=>$refreshDue,'oldest_submit_synced_at'=>$oldest];
  $fx=[];foreach($sp2->query("SELECT excluded,resize,count(*) n FROM merchant_fixes GROUP BY excluded,resize") as $r)$fx['excluded='.(int)$r['excluded'].' resize='.(int)$r['resize']]=(int)$r['n'];
  $out['fixes']=$fx;
 }catch(Throwable $e){$out['sync_error']=$e->getMessage();}
 try{$sp=merchant_shipping_pdo();$ship=[];
  foreach($sp->query("SELECT country,currency,count(*) n FROM merchant_shipping GROUP BY country,currency ORDER BY n DESC") as $r)$ship[$r['country'].'/'.$r['currency']]=(int)$r['n'];
  $out['shipping_cache']=$ship;
 }catch(Throwable $e){$out['shipping_cache_error']=$e->getMessage();}
 return $out;
}
