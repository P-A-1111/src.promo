<?php
declare(strict_types=1);
// Travelpayouts integration: Aviasales Data API (flights) + Partner Links API
// (flights/hotels/cars/tours affiliate redirect). Credentials come only from
// environment / /app/.env — never hardcode token, marker or trs here.
//   TRAVELPAYOUTS_TOKEN   Profile -> API token in Travelpayouts account
//   TRAVELPAYOUTS_MARKER  partner ID shown in dashboard
//   TRAVELPAYOUTS_TRS     project ID subscribed to the brand programs
function tp_cfg():array{
  return [
    'token'=>trim((string)(getenv('TRAVELPAYOUTS_TOKEN')?:'')),
    'marker'=>trim((string)(getenv('TRAVELPAYOUTS_MARKER')?:'')),
    'trs'=>trim((string)(getenv('TRAVELPAYOUTS_TRS')?:'')),
    'currency'=>strtolower(trim((string)(getenv('TRAVELPAYOUTS_CURRENCY')?:'usd'))),
  ];
}
function tp_missing():array{
  $c=tp_cfg();$m=[];
  if($c['token']==='')$m[]='TRAVELPAYOUTS_TOKEN';
  if($c['marker']==='')$m[]='TRAVELPAYOUTS_MARKER';
  if($c['trs']==='')$m[]='TRAVELPAYOUTS_TRS';
  return $m;
}
function tp_ddmm(string $iso):string{
  return preg_match('/^\d{4}-(\d{2})-(\d{2})$/',$iso,$m)?$m[2].$m[1]:'';
}
function tp_brand_url(string $type,array $p):?string{
  $tpl=getenv('TP_'.strtoupper($type).'_URL_TEMPLATE')?:'';
  if($tpl!==''){
    $url=$tpl;
    foreach($p as $k=>$v)if(is_scalar($v))$url=str_replace('{'.$k.'}',urlencode((string)$v),$url);
    return src_safe_https_url($url);
  }
  switch($type){
    case 'flights':
      // Specific cached ticket: Data API returns a relative /search/... link.
      // Only that exact shape is trusted (no host, no //, no backslash), so
      // this can never become an open redirect; attribution still goes
      // through tp_partner_url() in the /go handler.
      $link=trim((string)($p['link']??''));
      if($link!==''&&strlen($link)<=600&&!str_contains($link,'..')&&preg_match('#^/search/[A-Za-z0-9/_?&=%+.,~-]+$#',$link))
        return 'https://www.aviasales.com'.$link;
      $o=strtoupper(preg_replace('/[^A-Za-z]/','',(string)($p['origin']??'')));
      $d=strtoupper(preg_replace('/[^A-Za-z]/','',(string)($p['destination']??'')));
      $dep=tp_ddmm((string)($p['departure']??''));
      if(strlen($o)!==3||strlen($d)!==3||$dep==='')return 'https://www.aviasales.com/';
      $ret=tp_ddmm((string)($p['return']??''));
      $adults=max(1,min(9,(int)($p['adults']??1)));
      return 'https://www.aviasales.com/search/'.$o.$dep.$d.$ret.$adults;
    case 'hotels':
      $city=trim((string)($p['city']??''));
      if($city==='')return 'https://www.booking.com/';
      $q=['ss'=>$city,'group_adults'=>max(1,min(30,(int)($p['adults']??2))),'no_rooms'=>max(1,min(30,(int)($p['rooms']??1))),'group_children'=>0];
      if(preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)($p['checkin']??'')))$q['checkin']=$p['checkin'];
      if(preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)($p['checkout']??'')))$q['checkout']=$p['checkout'];
      $stars=(int)($p['stars']??0);
      if($stars>=3&&$stars<=5)$q['nflt']=implode(';',array_map(fn($n)=>'class='.$n,range($stars,5)));
      $cur=strtoupper(trim((string)($p['currency']??'')));
      if(preg_match('/^[A-Z]{3}$/',$cur))$q['selected_currency']=$cur;
      return 'https://www.booking.com/searchresults.html?'.http_build_query($q);
    case 'cars':
      // passed through so the search keeps context; final price is theirs.
      $q=['a_aid'=>getenv('DISCOVERCARS_AID')?:''];
      $city=trim((string)($p['city']??''));
      if($city!=='')$q['pickup_location']=$city;
      foreach(['pickup','dropoff','checkin','checkout'] as $k)
        if(preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)($p[$k]??'')))$q[$k==='checkin'?'pickup_date':($k==='checkout'?'dropoff_date':$k.'_date')]=$p[$k];
      return 'https://www.discovercars.com/?'.http_build_query($q);
    case 'tours':
      $city=trim((string)($p['city']??''));
      if(strtolower((string)(getenv('TP_TOURS_BRAND')?:''))==='viator')
        return 'https://www.viator.com/searchResults/all'.($city!==''?'?text='.urlencode($city):'');
      return 'https://www.getyourguide.com/s/?partner_id='.(getenv('GETYOURGUIDE_PARTNER_ID')?:'').'&cmp=SRC'.($city!==''?'&q='.urlencode($city):'');
  }
  return null;
}
// Convert a brand URL into a Travelpayouts partner link (Links API), cached.
function tp_partner_url(string $url,string $subId='SRC'):?string{
  $c=tp_cfg();
  $pdo=db();
  $pdo->exec("CREATE TABLE IF NOT EXISTS tp_links(url_hash TEXT PRIMARY KEY,brand_url TEXT,partner_url TEXT,created_at TEXT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS tp_clicks(id INTEGER PRIMARY KEY,type TEXT,brand_url TEXT,clicked_at TEXT,referer TEXT)");
  $hash=hash('sha256',$url.'|'.$subId);
  $st=$pdo->prepare("SELECT partner_url FROM tp_links WHERE url_hash=?");$st->execute([$hash]);
  $cached=$st->fetchColumn();
  if($cached&&src_safe_https_url((string)$cached)!==null)return (string)$cached;
  if($c['token']!==''&&$c['marker']!==''&&$c['trs']!==''){
    $body=json_encode(['trs'=>(int)$c['trs'],'marker'=>(int)$c['marker'],'shorten'=>false,
      'links'=>[['url'=>$url,'sub_id'=>$subId]]]);
    $ctx=stream_context_create(['http'=>['method'=>'POST','timeout'=>20,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
      'header'=>"Content-Type: application/json\r\nX-Access-Token: ".$c['token']."\r\nUser-Agent: src.promo/1.0",
      'content'=>$body]]);
    $resp=@file_get_contents('https://api.travelpayouts.com/links/v1/create',false,$ctx,0,8388608);
    $j=$resp?json_decode($resp,true):null;
    $partner=$j['result']['links'][0]['partner_url']??'';
    if(is_string($partner)&&src_safe_https_url($partner)!==null){
      $pdo->prepare("INSERT OR REPLACE INTO tp_links(url_hash,brand_url,partner_url,created_at) VALUES(?,?,?,?)")
        ->execute([$hash,$url,$partner,gmdate('c')]);
      return $partner;
    }
    return null; // brand not subscribed / API error: do not fake attribution
  }
  // Marker-only fallback works for Aviasales (documented ?marker= links).
  if($c['marker']!==''&&str_contains($url,'aviasales.com')){
    return $url.(str_contains($url,'?')?'&':'?').'marker='.urlencode($c['marker']);
  }
  return null;
}
function tp_flight_currency(string $currency=''):string{
  $currency=strtolower(trim($currency));
  return in_array($currency,['usd','eur','brl','gbp','cad','aud','mxn','inr','jpy','cny','krw','chf','pln','try','aed','zar','sgd','hkd','nzd','ars','clp','cop','pen','uyu','rub'],true)
    ? strtoupper($currency) : strtoupper(tp_cfg()['currency']);
}
// Cached flight prices from Aviasales Data API. Returns [offers, error|null].
// Prices are cached (found by Aviasales users in the last 48h, kept 7 days),
// never live inventory; callers must label them as cached.
function tp_flights(string $origin,string $destination,string $departure,string $return='',string $currency=''):array{
  $c=tp_cfg();
  $currency=strtolower(trim($currency));
  if(in_array($currency,['usd','eur','brl','gbp','cad','aud','mxn','inr','jpy','cny','krw','chf','pln','try','aed','zar','sgd','hkd','nzd','ars','clp','cop','pen','uyu','rub'],true))
    $c['currency']=$currency;
  if($c['token']==='')return[[],'not_configured'];
  $q=['origin'=>strtoupper($origin),'destination'=>strtoupper($destination),
    'departure_at'=>$departure,'unique'=>'false','sorting'=>'price','direct'=>'false',
    'currency'=>$c['currency'],'limit'=>30,'page'=>1,'one_way'=>$return===''?'true':'false'];
  if($return!=='')$q['return_at']=$return;
  $ctx=stream_context_create(['http'=>['timeout'=>20,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
    'header'=>"X-Access-Token: ".$c['token']."\r\nAccept-Encoding: gzip\r\nUser-Agent: src.promo/1.0"]]);
  $resp=@file_get_contents('https://api.travelpayouts.com/aviasales/v3/prices_for_dates?'.http_build_query($q),false,$ctx,0,8388608);
  if($resp===false)return[[],'fetch_failed'];
  if(str_starts_with($resp,"\x1f\x8b")){$resp=src_gzdecode_limited($resp,8388608);if($resp===null)return[[],'api_error'];}
  $j=json_decode($resp,true);
  if(!is_array($j)||empty($j['success']))return[[],'api_error'];
  $data=$j['data']??[];
  // Month fallback: exact-date prices are sparse on routes like
  // FOR->MIA, so an empty exact date retries the whole month and
  // keeps fares on/after the requested departure.
  if(!$data&&$return===''&&preg_match('/^(\d{4}-\d{2})-\d{2}$/',$departure,$mm)){
    $q['departure_at']=$mm[1];
    $resp2=@file_get_contents('https://api.travelpayouts.com/aviasales/v3/prices_for_dates?'.http_build_query($q),false,$ctx,0,8388608);
    if($resp2!==false){
      if(str_starts_with($resp2,"\x1f\x8b"))$resp2=src_gzdecode_limited($resp2,8388608);
      $j2=$resp2?json_decode($resp2,true):null;
      if(is_array($j2)&&!empty($j2['success'])){
        $data=array_values(array_filter($j2['data']??[],fn($r)=>substr((string)($r['departure_at']??''),0,10)>=$departure));
        if(!$data)$data=$j2['data']??[];
      }
    }
  }
  return[$data,null];
}
