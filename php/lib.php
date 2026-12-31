<?php
declare(strict_types=1);
function load_dotenv():void{
  foreach([dirname(__DIR__).'/.env',__DIR__.'/.env'] as $f){ // outside web tree first
    if(!is_readable($f))continue;
    foreach(file($f,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line){
      $line=trim($line); if($line===''||$line[0]==='#'||!str_contains($line,'='))continue;
      [$k,$v]=explode('=',$line,2); $k=trim($k); $v=trim(trim($v),"\"'");
      if($k!==''&&getenv($k)===false)putenv($k.'='.$v);
    }
    break;
  }
}
load_dotenv();

/* ---- security helpers (2026-12-22 audit) ---- */
function palv_ip_in_cidr(string $ip,string $cidr):bool{
  [$net,$bits]=array_pad(explode('/',$cidr,2),2,'128');$bits=(int)$bits;
  $a=@inet_pton($ip);$b=@inet_pton($net);if($a===false||$b===false||strlen($a)!==strlen($b))return false;
  $full=intdiv($bits,8);$rem=$bits%8;
  if($full>0&&substr($a,0,$full)!==substr($b,0,$full))return false;
  if($rem===0)return true;$mask=(0xff<<(8-$rem))&0xff;
  return (ord($a[$full])&$mask)===(ord($b[$full])&$mask);
}
function palv_is_cloudflare_ip(string $ip):bool{
  static $ranges=['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22',
   '2400:cb00::/32','2606:4700::/32','2803:f800::/32','2405:b500::/32','2405:8100::/32','2a06:98c0::/29','2c0f:f248::/32'];
  foreach($ranges as $r)if(palv_ip_in_cidr($ip,$r))return true;return false;
}
function palv_ip_is_private(string $ip):bool{
  if(str_starts_with(strtolower($ip),'::ffff:'))$ip=substr($ip,7);
  if(!filter_var($ip,FILTER_VALIDATE_IP))return true;
  foreach(['127.0.0.0/8','10.0.0.0/8','172.16.0.0/12','192.168.0.0/16','169.254.0.0/16','100.64.0.0/10','0.0.0.0/8','192.0.0.0/24','192.0.2.0/24','198.51.100.0/24','203.0.113.0/24','198.18.0.0/15','224.0.0.0/4','240.0.0.0/4','::1/128','::/128','fe80::/10','fc00::/7','ff00::/8','2001:db8::/32'] as $r)
    if(palv_ip_in_cidr($ip,$r))return true;
  return false;
}
/* CF-Connecting-IP is only trusted when the immediate peer is loopback/
   private (our own Go/nginx proxy) or a real Cloudflare edge address.
   A direct public peer can forge the header, so it is ignored there. */
function palv_client_ip():string{
  $remote=trim((string)($_SERVER['REMOTE_ADDR']??''));
  $cf=trim((string)($_SERVER['HTTP_CF_CONNECTING_IP']??''));
  if($cf!==''&&filter_var($cf,FILTER_VALIDATE_IP)&&!palv_ip_is_private($cf)
     &&(palv_ip_is_private($remote)||palv_is_cloudflare_ip($remote)||getenv('PALV_TRUST_CF_CONNECTING_IP')==='1'))return $cf;
  return filter_var($remote,FILTER_VALIDATE_IP)?$remote:'unknown';
}
function palv_trusted_cf_country():string{
  $remote=trim((string)($_SERVER['REMOTE_ADDR']??''));
  if(!(palv_ip_is_private($remote)||palv_is_cloudflare_ip($remote)||getenv('PALV_TRUST_CF_CONNECTING_IP')==='1'))return '';
  $c=strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY']??'')));
  return preg_match('/^[A-Z]{2}$/',$c)&&!in_array($c,['XX','T1','A1','A2'],true)?$c:'';
}
function palv_same_site_request():bool{
  if(($_SERVER['HTTP_X_PALV_REQUEST']??'')==='1')return true;
  $sfs=strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE']??'')));
  if(in_array($sfs,['same-origin','same-site'],true))return true;
  foreach(['HTTP_ORIGIN','HTTP_REFERER'] as $k){
    $h=strtolower((string)parse_url((string)($_SERVER[$k]??''),PHP_URL_HOST));
    if($h==='palv.org'||str_ends_with($h,'.palv.org')||$h==='src.promo'||str_ends_with($h,'.src.promo'))return true;
  }
  return false;
}
function palv_cors_headers(bool $sensitive=false):void{
  // Append, never replace: callers may already vary on other headers
  // (language, host/brand) and a replaced Vary lets shared caches
  // serve one brand or language to another visitor.
  header('Vary: Origin', false);
  $origin=trim((string)($_SERVER['HTTP_ORIGIN']??''));
  $host=strtolower((string)parse_url($origin,PHP_URL_HOST));
  $own=$host==='palv.org'||str_ends_with($host,'.palv.org')||$host==='src.promo'||str_ends_with($host,'.src.promo');
  if($sensitive){
    if($own){header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');}
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Palv-Request');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 600');return;
  }
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Allow-Headers: Content-Type, X-API-Key');
  header('Access-Control-Allow-Methods: GET, OPTIONS');
  header('Access-Control-Max-Age: 600');
}
function palv_read_body(int $max=65536):?string{
  static $cache=null;static $tooBig=false;
  if($tooBig)return null;
  if($cache===null){
    $len=(int)($_SERVER['CONTENT_LENGTH']??0);if($len>$max){$tooBig=true;return null;}
    $fp=@fopen('php://input','rb');if(!$fp){$cache='';return $cache;}
    $cache='';while(!feof($fp)){$chunk=fread($fp,8192);if($chunk===false)break;$cache.=$chunk;
      if(strlen($cache)>$max){fclose($fp);$tooBig=true;$cache=null;return null;}}
    fclose($fp);
  }
  return strlen($cache)>$max?null:$cache;
}
function palv_json_body(int $max=65536):?array{
  $raw=palv_read_body($max);if($raw===null)return null;
  $j=json_decode($raw===''?'{}':$raw,true);return is_array($j)?$j:null;
}
function palv_like_pattern(string $s):string{return '%'.addcslashes($s,'\\%_').'%';}
function palv_offset($v,int $max=1000):int{return min($max,max(0,(int)$v));}

function search_category_match($rowCategory,string $category):bool{
 $category=trim($category);if($category==='')return true;
 $hay=strtolower((string)$rowCategory);
 $needle=strtolower(str_replace('-',' ',$category));
 if(str_contains($hay,$needle))return true;
 $slugify=function(string $v):string{return trim(preg_replace('/[^a-z0-9]+/','-',strtolower(iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$v)?:$v)),'-');};
 return str_contains($slugify((string)$rowCategory),$slugify($category));
}
function palv_safe_https_url($u):?string{
  $u=trim((string)$u);
  if($u===''||strlen($u)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$u))return null;
  $p=parse_url($u);if(!$p||strtolower((string)($p['scheme']??''))!=='https')return null;
  if(isset($p['user'])||isset($p['pass']))return null;
  if(isset($p['port'])&&(int)$p['port']!==443)return null;
  $host=strtolower(trim((string)($p['host']??''),'.'));
  if($host===''||$host==='localhost'||preg_match('/\.(local|internal|lan|home|corp|invalid|test|example)$/',$host))return null;
  if(filter_var($host,FILTER_VALIDATE_IP)){if(palv_ip_is_private($host))return null;}
  elseif(!preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/',$host))return null;
  if(($host==='palv.org'||$host==='www.palv.org')&&str_starts_with((string)($p['path']??''),'/go/'))return null;
  return $u;
}
function palv_tsv_cell($v):string{
  $s=str_replace(["\t","\r","\n"],' ',(string)$v);
  if(preg_match('/^\s*[=+\-@|%]/',$s))$s="'".$s;
  return $s;
}
function palv_xml_date($v):string{
  $d=substr(trim((string)$v),0,10);
  if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$d,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return $d;
  return gmdate('Y-m-d');
}
function palv_atomic_write(string $path,string $data,int $mode=0600):bool{
  $dir=dirname($path);if(!is_dir($dir))@mkdir($dir,0700,true);
  $tmp=$path.'.tmp'.getmypid().'.'.bin2hex(random_bytes(4));
  if(@file_put_contents($tmp,$data,LOCK_EX)===false)return false;
  @chmod($tmp,$mode);
  if(!@rename($tmp,$path)){@unlink($tmp);return false;}
  @chmod($path,$mode);return true;
}
function palv_gzdecode_limited(string $body,int $max=67108864):?string{
  if(!function_exists('inflate_init'))return strlen($body)>$max?null:@gzdecode($body);
  $ctx=@inflate_init(ZLIB_ENCODING_GZIP);if(!$ctx)return null;
  $out='';$len=strlen($body);
  for($i=0;$i<$len;$i+=262144){
    $chunk=@inflate_add($ctx,substr($body,$i,262144),$i+262144>=$len?ZLIB_FINISH:ZLIB_NO_FLUSH);
    if($chunk===false)return null;$out.=$chunk;if(strlen($out)>$max)return null;
  }
  return $out;
}
function palv_public_ips(string $host):array{
  $host=strtolower(trim($host,'.[]'));
  if($host===''||$host==='localhost'||preg_match('/\.(local|internal|lan|home|corp|invalid|test)$/',$host))return[];
  if(filter_var($host,FILTER_VALIDATE_IP))return palv_ip_is_private($host)?[]:[$host];
  $ips=[];
  foreach(@dns_get_record($host,DNS_A+DNS_AAAA)?:[] as $d){
    if(!empty($d['ip']))$ips[]=$d['ip'];if(!empty($d['ipv6']))$ips[]=$d['ipv6'];
  }
  if(!$ips){$ip=gethostbyname($host);if($ip!==$host)$ips[]=$ip;}
  $ips=array_values(array_unique($ips));
  if(!$ips)return[];
  foreach($ips as $ip)if(palv_ip_is_private($ip))return[]; // any private answer = rebinding attempt
  usort($ips,fn($a,$b)=>(str_contains($a,':')<=>str_contains($b,':')));
  return $ips;
}
function palv_resolve_redirect(string $base,string $loc):?string{
  $loc=trim($loc);if($loc===''||preg_match('/[\x00-\x20\x7f\\\\]/',$loc))return null;
  if(preg_match('#^https?://#i',$loc))return $loc;
  $p=parse_url($base);if(!$p||empty($p['host']))return null;
  $scheme=strtolower((string)$p['scheme']);$host=$p['host'];$port=isset($p['port'])?':'.$p['port']:'';
  if(str_starts_with($loc,'//'))return $scheme.':'.$loc;
  if(str_starts_with($loc,'/'))return $scheme.'://'.$host.$port.$loc;
  if(str_starts_with($loc,'?'))return $scheme.'://'.$host.$port.($p['path']??'/').$loc;
  $dir=preg_replace('#/[^/]*$#','/',(string)($p['path']??'/'));
  $path=$dir.$loc;$parts=[];
  foreach(explode('/',$path) as $seg){if($seg==='..')array_pop($parts);elseif($seg!=='.')$parts[]=$seg;}
  return $scheme.'://'.$host.$port.implode('/',$parts);
}
/* SSRF-safe fetch: every hop is DNS-validated and pinned to the checked
   IP (no rebinding between check and connect), redirects are manual,
   sensitive headers never cross to another host, body/time are capped. */
function palv_safe_http_fetch(string $url,array $headers=[],int $timeout=25,int $maxBytes=33554432):?array{
  if(!function_exists('curl_init'))return null;
  $deadline=microtime(true)+max(1,$timeout);$cur=$url;$hdrs=$headers;
  for($hop=0;$hop<=5;$hop++){
    $p=parse_url($cur);
    if(!$p||!in_array(strtolower((string)($p['scheme']??'')),['http','https'],true))return null;
    if(isset($p['user'])||isset($p['pass']))return null;
    $scheme=strtolower((string)$p['scheme']);$host=strtolower(trim((string)($p['host']??''),'[]'));
    $port=(int)($p['port']??($scheme==='https'?443:80));
    if(!in_array($port,[80,443],true))return null;
    $ips=palv_public_ips($host);if(!$ips)return null;
    $left=$deadline-microtime(true);if($left<0.2)return null;
    $body='';$respHeaders=[];$tooBig=false;
    $ch=curl_init($cur);
    $opts=[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT_MS=>(int)($left*1000),
      CURLOPT_CONNECTTIMEOUT_MS=>(int)min(5000,$left*1000),CURLOPT_ENCODING=>'',
      CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
      CURLOPT_HTTPHEADER=>$hdrs,
      CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$respHeaders){$respHeaders[]=trim($line);return strlen($line);},
      CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$body,$maxBytes,&$tooBig){
        if(strlen($body)+strlen($chunk)>$maxBytes){$tooBig=true;return 0;}
        $body.=$chunk;return strlen($chunk);}];
    if(!filter_var($host,FILTER_VALIDATE_IP))
      $opts[CURLOPT_RESOLVE]=[strtolower($host).':'.$port.':'.$ips[0]];
    curl_setopt_array($ch,$opts);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if($tooBig)return null;
    $location=null;$ctype='';
    foreach($respHeaders as $h){
      if(stripos($h,'Location:')===0)$location=trim(substr($h,9));
      if(stripos($h,'Content-Type:')===0)$ctype=trim(substr($h,13));
    }
    if($status>=300&&$status<400&&$location){
      $next=palv_resolve_redirect($cur,$location);if($next===null)return null;
      $np=parse_url($next);$nhost=strtolower(trim((string)($np['host']??''),'[]'));
      $nscheme=strtolower((string)($np['scheme']??''));
      if($nhost!==$host||($scheme==='https'&&$nscheme==='http')){
        $hdrs=array_values(array_filter($hdrs,fn($h)=>!preg_match('/^(authorization|cookie|x-api-key|api-key|x-access-token|x-typesense-api-key)\s*:/i',(string)$h)));
      }
      $cur=$next;continue;
    }
    if($ok===false)return null;
    return ['status'=>$status,'body'=>$body,'content_type'=>$ctype,'url'=>$cur,'headers'=>$respHeaders];
  }
  return null;
}
function palv_image_bytes_ok(string $bytes,int $maxPixels=25000000):bool{
  if($bytes===''||strlen($bytes)>16*1024*1024)return false;
  $info=@getimagesizefromstring($bytes);if(!$info)return false;
  if(!in_array($info['mime']??'',['image/jpeg','image/png','image/webp','image/gif'],true))return false;
  $w=(int)$info[0];$h=(int)$info[1];
  return $w>=1&&$h>=1&&$w<=10000&&$h<=10000&&$w*$h<=$maxPixels;
}
function palv_refresh_token():string{
  $mat=(string)(getenv('PALV_CACHE_REFRESH_SECRET')?:getenv('PALV_API_KEY')?:getenv('FLY_SIGNING_SECRET')?:'');
  return $mat===''?'':hash_hmac('sha256','palv-cache-refresh-v1',$mat);
}

function db(): PDO {
  static $pdo=null; if($pdo) return $pdo;
  $path=getenv('SRC_DB')?:__DIR__.'/data/src.sqlite';
  @mkdir(dirname($path),0775,true);
  $pdo=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $cli = PHP_SAPI==='cli' || getenv('PALV_IMPORT_MODE')==='1';
  // Serving/import separation (etapa 2, 2026-12-23): web requests
  // never run DDL/index creation and never wait 30s on an import
  // write lock (that queue is what surfaced as transient 503s).
  // Schema work belongs to CLI import/maintenance only.
  // journal_size_limit keeps the WAL file from staying at gigabytes
  // after a checkpoint (it had grown to 3.5GB on disk).
  foreach(["PRAGMA journal_mode=WAL","PRAGMA synchronous=NORMAL",
   "PRAGMA busy_timeout=".($cli?30000:3000),
   "PRAGMA cache_size=-16000","PRAGMA temp_store=MEMORY","PRAGMA foreign_keys=ON",
   "PRAGMA journal_size_limit=67108864","PRAGMA wal_autocheckpoint=1000"] as $sql){
    try{$pdo->exec($sql);}catch(Throwable $e){}}
  if(!$cli) return $pdo;
  $pdo->exec("CREATE TABLE IF NOT EXISTS offers(id INTEGER PRIMARY KEY,source TEXT,external_id TEXT,type TEXT DEFAULT 'product',title TEXT,brand TEXT,category TEXT,price REAL,currency TEXT DEFAULT 'USD',old_price REAL,image TEXT,url TEXT,merchant TEXT,country TEXT DEFAULT 'global',demo INTEGER DEFAULT 0,img_hash TEXT,updated_at TEXT,UNIQUE(source,external_id))");
  $pdo->exec("CREATE TABLE IF NOT EXISTS price_history(id INTEGER PRIMARY KEY,offer_id INTEGER,price REAL,currency TEXT,seen_at TEXT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS clicks(id INTEGER PRIMARY KEY,offer_id INTEGER,clicked_at TEXT,referer TEXT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS guides(slug TEXT PRIMARY KEY,title TEXT,body TEXT,category TEXT,updated_at TEXT)");
  foreach(["PRAGMA auto_vacuum=INCREMENTAL",
   "CREATE INDEX IF NOT EXISTS idx_offers_cat ON offers(demo,category,updated_at DESC)","CREATE INDEX IF NOT EXISTS idx_offers_country ON offers(demo,country,type,updated_at DESC)","CREATE INDEX IF NOT EXISTS idx_offers_type ON offers(demo,type,updated_at DESC)","CREATE INDEX IF NOT EXISTS idx_offers_price ON offers(demo,price)","CREATE INDEX IF NOT EXISTS idx_clicks_offer ON clicks(offer_id,clicked_at)","CREATE INDEX IF NOT EXISTS idx_clicks_time ON clicks(clicked_at,offer_id)","CREATE INDEX IF NOT EXISTS idx_offers_hotpool ON offers(demo,type,updated_at DESC,country,price,old_price,image,title,category)","CREATE INDEX IF NOT EXISTS idx_history_offer ON price_history(offer_id,seen_at DESC)",
   "CREATE TABLE IF NOT EXISTS click_agg(offer_id INTEGER PRIMARY KEY,n INTEGER NOT NULL DEFAULT 0,last_at TEXT)","CREATE TABLE IF NOT EXISTS api_rate(ip_hash TEXT,bucket INTEGER,n INTEGER,PRIMARY KEY(ip_hash,bucket))"] as $sql){try{$pdo->exec($sql);}catch(Throwable $e){}}
  try{$cols=array_column($pdo->query("PRAGMA table_info(offers)")->fetchAll(),'name');
   $addedAvail=false;
   foreach(['img_color'=>'TEXT','description'=>'TEXT','images'=>'TEXT','specs'=>'TEXT','detail_checked_at'=>'TEXT','video'=>'TEXT','short_title'=>'TEXT','short_title_hash'=>'TEXT','short_title_source'=>'TEXT','availability'=>"TEXT DEFAULT 'unknown'",'stock_checked_at'=>'TEXT','fulfillment'=>"TEXT DEFAULT 'affiliate'"] as $c=>$t)
     if(!in_array($c,$cols,true)){$pdo->exec("ALTER TABLE offers ADD COLUMN $c $t");if($c==='availability')$addedAvail=true;}
   if($addedAvail){
     $pdo->exec("UPDATE offers SET availability=CASE lower(trim(coalesce(json_extract(specs,'$.Availability'),''))) WHEN 'in_stock' THEN 'in_stock' WHEN 'in stock' THEN 'in_stock' WHEN 'available' THEN 'in_stock' WHEN 'out_of_stock' THEN 'out_of_stock' WHEN 'out of stock' THEN 'out_of_stock' WHEN 'sold out' THEN 'out_of_stock' WHEN 'unavailable' THEN 'out_of_stock' ELSE 'unknown' END, stock_checked_at=updated_at");
   }
   $pdo->exec("CREATE INDEX IF NOT EXISTS idx_offers_avail ON offers(demo,availability,updated_at DESC)");
  }catch(Throwable $e){}
  try{$pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS offers_fts USING fts5(title,brand,category,merchant,content='offers',content_rowid='id')");}catch(Throwable $e){}
  return $pdo;
}

/* ---- per-request memo + server stale-while-revalidate JSON cache ----
   Memo keys cover every field the wrapped pure function reads, so a
   hit returns exactly what recomputing would. The SWR cache stores
   the exact JSON a producer built; fresh hits skip the producer,
   stale hits answer instantly and refresh in the background through
   a loopback-only self request, cold misses compute once under a
   lock while twin requests wait for the file instead of stampeding
   the same ranking query on every worker. */
function palv_memo(string $fn,string $key,callable $make){
  if(!isset($GLOBALS['palv_memo']))$GLOBALS['palv_memo']=[];
  $k=$fn.'|'.$key;
  if(array_key_exists($k,$GLOBALS['palv_memo']))return $GLOBALS['palv_memo'][$k];
  return $GLOBALS['palv_memo'][$k]=$make();
}
function palv_row_key(array $r,array $fields):string{
  $sub=[];foreach($fields as $f)$sub[$f]=$r[$f]??null;
  return md5(json_encode($sub,JSON_UNESCAPED_UNICODE)?:'');
}
function palv_cache_dir():string{
  $db=getenv('SRC_DB')?:__DIR__.'/data/src.sqlite';
  $dir=dirname($db).'/cache-api';
  if(!is_dir($dir))@mkdir($dir,0700,true);@chmod($dir,0700);
  return $dir;
}
function palv_is_internal_refresh():bool{
  if(($_SERVER['HTTP_X_PALV_CACHE_REFRESH']??'')!=='1')return false;
  if(!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true))return false;
  if(!empty($_SERVER['HTTP_CF_CONNECTING_IP'])||!empty($_SERVER['HTTP_X_FORWARDED_FOR']))return false;
  $tok=palv_refresh_token();
  return $tok===''||hash_equals($tok,(string)($_SERVER['HTTP_X_PALV_CACHE_REFRESH_TOKEN']??''));
}
function palv_swr_json(string $key,int $ttl,int $stale,string $refreshPath,callable $producer):string{
  $dir=palv_cache_dir();
  $file=$dir.'/'.hash('sha256',$key).'.json';
  $lockFile=$file.'.lock';
  $refresh=palv_is_internal_refresh();
  $age=is_file($file)?time()-(int)filemtime($file):PHP_INT_MAX;
  if(!$refresh&&$age<$ttl){
    $body=@file_get_contents($file);
    if(is_string($body)&&$body!==''){header('X-Palv-Cache: HIT');return $body;}
  }
  if(!$refresh&&$age<$ttl+$stale){
    $body=@file_get_contents($file);
    if(is_string($body)&&$body!==''){
      header('X-Palv-Cache: STALE');
      // One background refresh per key: flock -n drops duplicates.
      if(function_exists('exec')&&preg_match('#^/api/[a-z0-9/_-]+(\?[a-zA-Z0-9_=&%+.,-]*)?$#',$refreshPath)){
        $rtok=palv_refresh_token();
        $cmd='nohup flock -n '.escapeshellarg($lockFile)
          .' curl -s --max-time 180 -H '.escapeshellarg('X-Palv-Cache-Refresh: 1')
          .($rtok!==''?' -H '.escapeshellarg('X-Palv-Cache-Refresh-Token: '.$rtok):'')
          .' '.escapeshellarg('http://127.0.0.1:9471'.$refreshPath)
          .' >/dev/null 2>&1 &';
        @exec($cmd);
      }
      return $body;
    }
  }
  // Cold, expired or explicit refresh: compute under lock. Twin cold
  // requests poll for the finished file instead of recomputing.
  $lock=@fopen($lockFile,'c');
  $haveLock=$lock&&flock($lock,LOCK_EX|LOCK_NB);
  if(!$haveLock&&!$refresh){
    for($i=0;$i<200;$i++){
      usleep(100000);
      clearstatcache(true,$file);
      if(is_file($file)&&time()-(int)filemtime($file)<$ttl+$stale){
        $body=@file_get_contents($file);
        if(is_string($body)&&$body!==''){header('X-Palv-Cache: HIT-WAIT');if($lock)fclose($lock);return $body;}
      }
    }
    $haveLock=$lock&&flock($lock,LOCK_EX|LOCK_NB);
  }
  try{
    $body=$producer();
    $code=http_response_code();
    if(is_string($body)&&$body!==''&&$code>=400){
      // Never cache an error body: a 404 such as /api/store/{unknown}
      // would come back as a 200 HIT on the next request. Keep a still
      // fresh stale body when this was only a background refresh.
      if(!($refresh&&$age<$ttl+$stale))@unlink($file);
    }elseif(is_string($body)&&$body!==''){
      $tmp=$file.'.tmp'.getmypid();
      if(palv_atomic_write($file,$body,0600)){}
      // Bound the cache: search variants are unbounded by nature.
      if(mt_rand(1,20)===1){
        $files=glob($dir.'/*.json')?:[];
        $totalBytes=0;foreach($files as $ff)$totalBytes+=(int)@filesize($ff);
        if(count($files)>4000||$totalBytes>268435456){
          usort($files,fn($a,$b)=>(int)filemtime($a)<=>(int)filemtime($b));
          $keep=max(0,min(3500,count($files)-500));foreach(array_slice($files,0,count($files)-$keep) as $old)@unlink($old);
        }
      }
    }
    header('X-Palv-Cache: '.($refresh?'REFRESH':'MISS'));
    return is_string($body)?$body:'';
  }finally{
    if($lock){if($haveLock)flock($lock,LOCK_UN);fclose($lock);}
  }
}
function clean_utf8($s):string{$s=(string)$s;for($i=0;$i<2;$i++){$d=html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8');if($d===$s)break;$s=$d;}if(!mb_check_encoding($s,'UTF-8'))$s=mb_convert_encoding($s,'UTF-8','Windows-1252');if(preg_match('/Ã[\x80-\xBF]|â€|Â[\x80-\xBF]/u',$s)){$fixed=@mb_convert_encoding($s,'Windows-1252','UTF-8');if($fixed&&mb_check_encoding($fixed,'UTF-8')&&!preg_match('/Ã[\x80-\xBF]|â€/u',$fixed))$s=$fixed;}return trim(preg_replace('/\s+/u',' ',$s));}
function e($s):string{return htmlspecialchars(clean_utf8($s),ENT_QUOTES,'UTF-8');}
function slug($s):string{$s=strtolower(preg_replace('/[^a-z0-9]+/i','-',iconv('UTF-8','ASCII//TRANSLIT//IGNORE',clean_utf8($s))?:(string)$s));return trim($s,'-')?:'item';}
function money($p,$c='USD'):string{if($p===null||$p==='')return 'Check price';$sym=['USD'=>'$','EUR'=>'€','GBP'=>'£','BRL'=>'R$'][$c]??($c.' ');return $sym.number_format((float)$p,2);}

/* Pietro 2026-12-23: no adult/+18/sexual and no religious category
   products, on the site or Merchant, including already-imported
   items. Strong terms only, title + category, multilingual. */
function excluded_category_reason(string $title,string $category=''):?string{
 $hay=' '.strtolower($title.' '.$category).' ';
 if(preg_match('/\b(sex toy|sex toys|adult toy|erotic|porn|vibrator|dildo|masturbat\w*|fleshlight|penis|vagina|nipple|bdsm|fetish|bondage|anal plug|orgasm|aphrodisiac|libido|sexual wellness|sex shop|brinquedo sexual|vibrador|erotico|erótico|pornograf\w*|juguete sexual|sexspielzeug|jouet sexuel|giocattolo sessuale|seks speelgoed|oyuncak seks)\b/u',$hay))return 'adult';
 if(preg_match('/\b(bible|biblia|bíblia|quran|koran|corão|corao|torah|rosary|rosario|rosário|crucifix|crucifixo|terço|terco|prayer beads|prayer mat|prayer rug|tapete de oracao|tapete de oração|religious statue|religious figurine|imagem religiosa|estatua religiosa|estátua religiosa|virgin mary|nossa senhora|jesus christ|jesus cristo|buddha statue|estatua de buda|menorah|hijab|burqa|niqab|church candle|vela religiosa|altar statue|saint statue|imagem de santo)\b/u',$hay))return 'religious';
 return null;
}

/* Click/purchase attribution (Pietro 2026-12-23). A click_id is only
   created client-side with analytics consent; without it /go records
   an aggregate count only (no IP hash, no referrer, no UTM).
   Subid parameter names are each network's documented one; networks
   without a documented subid keep their link untouched rather than
   risk breaking affiliate tracking. */
function affiliate_subid_url(string $url,string $source,string $clickId):string{
 if(!preg_match('/^[A-Za-z0-9_-]{8,64}$/',$clickId))return $url;
 $param=match(strtolower($source)){
  'admitad'=>'subid',
  'awin'=>'clickref',
  'travelpayouts'=>'sub_id',
  // AliExpress Portals custom tracking string: dp is the dynamic
  // parameter returned in order/postback reports (af/cn/cv/dp).
  'aliexpress'=>'dp',
  default=>null,
 };
 if($param===null)return $url;
 $sep=str_contains($url,'?')?'&':'?';
 return $url.$sep.$param.'='.urlencode($clickId);
}
function palv_transactions_table(PDO $pdo):void{
 $pdo->exec("CREATE TABLE IF NOT EXISTS affiliate_transactions(id INTEGER PRIMARY KEY,network TEXT,transaction_id TEXT,click_id TEXT,offer_id INTEGER,amount REAL,currency TEXT,commission REAL,status TEXT,is_test INTEGER DEFAULT 0,received_at TEXT,UNIQUE(network,transaction_id))");
}
/* ---- real stock / availability ----
   Feeds state it a dozen ways: availability / available /
   in_stock / stock_status / is_available / quantity / YML
   available="false" attribute / param_*. Explicit feed value wins;
   omission is 'unknown', never assumed in or out of stock on the
   site. Explicit out_of_stock/discontinued/stale rows stay in the
   catalog (history, price history, direct URL) but leave showcase,
   hot, search, sitemap and Merchant until a feed lists them again. */
function normalize_availability_value($v):?string{
  if(is_bool($v))return $v?'in_stock':'out_of_stock';
  if(is_array($v)){foreach($v as $x){$r=normalize_availability_value($x);if($r!==null)return $r;}return null;}
  if($v===null)return null;
  $s=strtolower(trim((string)$v));
  if($s==='')return null;
  $k=preg_replace('/[^a-z0-9]+/','_',$s);$k=trim($k,'_');
  if(in_array($k,['in_stock','instock','available','available_for_order','instore','yes','true','1','em_estoque','disponivel','disponível'],true))return 'in_stock';
  if(in_array($k,['out_of_stock','outofstock','sold_out','unavailable','not_available','no','false','0','esgotado','indisponivel','indisponível','sem_estoque'],true))return 'out_of_stock';
  if(in_array($k,['discontinued','discontinuado','descontinuado'],true))return 'discontinued';
  if(in_array($k,['preorder','pre_order','pre_ordered','pre_venda'],true))return 'pre_order';
  if(in_array($k,['backorder','back_order','back_ordered'],true))return 'back_order';
  if(str_starts_with($k,'limited')||str_contains($k,'low_stock')||str_contains($k,'only_'))return 'limited';
  if(str_contains($k,'out_of_stock')||str_contains($k,'sold_out'))return 'out_of_stock';
  if(str_contains($k,'in_stock'))return 'in_stock';
  return null;
}
function extract_availability(array $r):?string{
  foreach(['availability','available','in_stock','instock','is_available','isAvailable','stock_status','stockstatus','product_availability','inventory_status','param_availability','param_available','param_stock','param_estoque'] as $k){
    if(array_key_exists($k,$r)){$v=normalize_availability_value($r[$k]);if($v!==null)return $v;}
  }
  foreach(['quantity','qty','stock','inventory','available_quantity','stock_quantity','estoque'] as $k){
    if(isset($r[$k])&&is_numeric($r[$k]))return ((float)$r[$k])>0?'in_stock':'out_of_stock';
  }
  $specs=is_array($r['specs']??null)?$r['specs']:json_decode((string)($r['specs']??''),true);
  if(is_array($specs))foreach($specs as $k=>$v){
    if(preg_match('/^(availability|available|in[ _-]?stock|stock|estoque)$/i',trim((string)$k))){
      $v2=normalize_availability_value($v);if($v2!==null)return $v2;
    }
  }
  if(isset($r['availability'])&&is_string($r['availability'])&&in_array(strtolower(trim($r['availability'])),['unknown','stale'],true))
    return strtolower(trim($r['availability']));
  return null;
}
function offer_stock_state(array $r):string{
  $a=extract_availability($r);
  if($a!==null)return $a;
  $col=strtolower(trim((string)($r['availability']??'')));
  return $col!==''?$col:'unknown';
}
/* Loja propria SRC (Pietro 2026-12-26): produto dropshipping e
   vendido pela SRC, nunca com marca do fornecedor. Affiliate e
   trafego/comparacao; dropship entra em destaque home/oferta. */
function offer_is_src_store(array $r):bool{
  $f=strtolower(trim((string)($r['fulfillment']??'')));
  if($f==='dropship'||$f==='dropshipping'||$f==='src')return true;
  $s=strtolower(trim((string)($r['source']??'')));
  return in_array($s,['src','src-dropship','medusa'],true);
}
function offer_fulfillment(array $r):string{return offer_is_src_store($r)?'dropship':'affiliate';}
function offer_display_merchant(array $r):string{return offer_is_src_store($r)?'SRC':(string)($r['merchant']??'');}
function offer_is_out_of_stock(array $r):bool{
  return in_array(offer_stock_state($r),['out_of_stock','discontinued','stale'],true);
}
function availability_where_sql(string $p=''):string{
  return "COALESCE(NULLIF(lower({$p}availability),''),'unknown') NOT IN ('out_of_stock','discontinued','stale')";
}
/* A feed now stating out-of-stock must demote the stored row even
   when the refresh is too thin to pass quality/cap gates: update
   only stock fields on the existing row, never erase its detail.
   Returns true when an existing row was demoted/updated. */
function palv_db_locked_retry(callable $fn){
  // Import rounds share SQLite with web writes + translate cron; a
  // transient 'database is locked' must not kill a whole feed round.
  for($i=0;;$i++){try{return $fn();}catch(PDOException $e){
    if($i>=6||!str_contains($e->getMessage(),'database is locked'))throw $e;
    usleep(400000*($i+1));
  }}
}
function mark_offer_availability(string $source,string $externalId,string $avail):bool{
  return palv_db_locked_retry(fn()=>mark_offer_availability_inner($source,$externalId,$avail));
}
function mark_offer_availability_inner(string $source,string $externalId,string $avail):bool{
  if($externalId==='')return false;
  $pdo=db();$now=gmdate('c');
  $st=$pdo->prepare("SELECT id,specs FROM offers WHERE source=? AND external_id=?");
  $st->execute([$source,$externalId]);$old=$st->fetch();
  if(!$old)return false;
  $specs=json_decode((string)($old['specs']??''),true);if(!is_array($specs))$specs=[];
  $specs['Availability']=$avail;
  $pdo->prepare("UPDATE offers SET availability=?,stock_checked_at=?,specs=?,updated_at=? WHERE id=?")
    ->execute([$avail,$now,json_encode($specs,JSON_UNESCAPED_UNICODE),$now,(int)$old['id']]);
  return true;
}
function upsert_offer(array $o):int{
  return palv_db_locked_retry(fn()=>upsert_offer_inner($o));
}
function upsert_offer_inner(array $o):int{
  // Alibaba removed 2026-12-21: no importer may re-add it.
  if(preg_match('/alibaba/i',(string)($o['merchant']??'')))return 0;
  // Low-quality partners removed 2026-12-24 by Pietro: no importer may re-add them.
  if(in_array((string)($o['merchant']??''),['Repjegy','Joom','Symbol fashion','logo-matten DE','Harfington'],true))return 0;
  if(($o['source']??'')==='admitad'&&(string)($o['merchant']??'')==='AliExpress')return 0;
  // Fee-collection listings and placeholder-only imagery removed
  // 2026-12-22: no importer may re-add them either.
  if(($o['type']??'product')==='product'&&is_fee_junk_title((string)($o['title']??'')))return 0;
  if(($o['type']??'product')==='product'&&offer_is_placeholder_only($o))return 0;
  if(($o['type']??'product')==='product'&&excluded_category_reason((string)($o['title']??''),(string)($o['category']??''))!==null)return 0;
  $pdo=db();$now=gmdate('c');
  foreach(['title','brand','category','merchant','country','currency'] as $k)if(isset($o[$k]))$o[$k]=clean_utf8($o[$k]);
  if(isset($o['url'])&&$o['url']!=='#'&&palv_safe_https_url((string)$o['url'])===null)$o['url']='#';
  if(isset($o['image'])&&$o['image']!==''&&!valid_image_url($o['image']))$o['image']='';
  if(offer_is_src_store($o)){$o['fulfillment']='dropship';$o['merchant']='SRC';}
  else $o['fulfillment']='affiliate';
  $explicitAvail=extract_availability($o);
  $o=array_merge(['source'=>'manual','external_id'=>md5(($o['title']??'').($o['url']??'')),'type'=>'product','title'=>'','brand'=>'','category'=>'general','price'=>null,'currency'=>'USD','old_price'=>null,'image'=>'','url'=>'#','merchant'=>'','country'=>'global','demo'=>0,'img_hash'=>'','description'=>'','images'=>'','specs'=>'','video'=>'','availability'=>'unknown','stock_checked_at'=>null,'fulfillment'=>'affiliate'],$o);
  if($explicitAvail!==null){$o['availability']=$explicitAvail;$o['stock_checked_at']=$now;
    $sp=is_array($o['specs'])?$o['specs']:json_decode((string)$o['specs'],true);
    if(is_array($sp)){$sp['Availability']=$explicitAvail;$o['specs']=$sp;}
  }
  if(is_array($o['images']))$o['images']=json_encode(array_values(array_unique(array_filter($o['images'],fn($u)=>valid_image_url($u)))));
  if(!valid_image_url($o['image']??'')){ $g=json_decode((string)($o['images']??''),true); $o['image']=(is_array($g)&&isset($g[0]))?$g[0]:''; }
  if(is_array($o['specs']))$o['specs']=json_encode($o['specs'],JSON_UNESCAPED_UNICODE);
  $st=$pdo->prepare("SELECT * FROM offers WHERE source=? AND external_id=?");$st->execute([$o['source'],$o['external_id']]);$old=$st->fetch();
  if($old){ // thin feed refresh never erases real detail already stored
    if(!valid_image_url($o['image']??''))$o['image']=valid_image_url($old['image']??'')?$old['image']:'';
    foreach(['description','images','specs','img_hash','brand','video'] as $k)if(empty($o[$k])&&!empty($old[$k]))$o[$k]=$old[$k];
    // A thin refresh (specs = only Category) must not erase real
    // rating/orders an earlier richer import stored.
    $newSpecs=json_decode((string)($o['specs']??''),true);$oldSpecs=json_decode((string)($old['specs']??''),true);
    if(is_array($newSpecs)&&is_array($oldSpecs)){
      // New feed values win; real specs the thin refresh dropped stay.
      $o['specs']=json_encode(array_merge($oldSpecs,$newSpecs),JSON_UNESCAPED_UNICODE);
    }
    $newImgs=json_decode((string)($o['images']??''),true);$oldImgs=json_decode((string)($old['images']??''),true);
    if(is_array($newImgs)&&is_array($oldImgs)&&count($oldImgs)>count($newImgs))
      $o['images']=json_encode(array_values(array_unique(array_filter(array_merge($newImgs,$oldImgs),fn($u)=>valid_image_url($u)))));
    if(!valid_image_url($o['image']??'')){ $g=json_decode((string)($o['images']??''),true); if(is_array($g)&&isset($g[0]))$o['image']=$g[0]; }
    // Omission in a thin refresh keeps the last explicit stock state.
    if($explicitAvail===null){$o['availability']=$old['availability']??'unknown';$o['stock_checked_at']=$old['stock_checked_at']??null;
      $sp=json_decode((string)$o['specs'],true);
      if(is_array($sp)&&!empty($old['availability'])&&$old['availability']!=='unknown'){$sp['Availability']=$old['availability'];$o['specs']=json_encode($sp,JSON_UNESCAPED_UNICODE);}
    }
    $pdo->prepare("UPDATE offers SET type=?,title=?,brand=?,category=?,price=?,currency=?,old_price=?,image=?,url=?,merchant=?,country=?,demo=?,img_hash=?,description=?,images=?,specs=?,video=?,availability=?,stock_checked_at=?,fulfillment=?,updated_at=? WHERE id=?")
    ->execute([$o['type'],$o['title'],$o['brand'],$o['category'],$o['price'],$o['currency'],$o['old_price'],$o['image'],$o['url'],$o['merchant'],$o['country'],$o['demo'],$o['img_hash'],$o['description'],$o['images'],$o['specs'],valid_video_url($o['video']??''),$o['availability'],$o['stock_checked_at'],$o['fulfillment'],$now,$old['id']]);$id=(int)$old['id'];}
  else{$pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,img_hash,description,images,specs,video,availability,stock_checked_at,fulfillment,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([$o['source'],$o['external_id'],$o['type'],$o['title'],$o['brand'],$o['category'],$o['price'],$o['currency'],$o['old_price'],$o['image'],$o['url'],$o['merchant'],$o['country'],$o['demo'],$o['img_hash'],$o['description'],$o['images'],$o['specs'],valid_video_url($o['video']??''),$o['availability'],$o['stock_checked_at'],$o['fulfillment'],$now]);$id=(int)$pdo->lastInsertId();}
  if($o['price']!==null&&(!$old||(float)$old['price']!==(float)$o['price']))
    $pdo->prepare("INSERT INTO price_history(offer_id,price,currency,seen_at) VALUES(?,?,?,?)")->execute([$id,$o['price'],$o['currency'],$now]);
  return $id;
}
function valid_video_url($u):string{
  if(is_array($u)){foreach($u as $v){$r=valid_video_url($v);if($r!=='')return $r;}return '';}
  $u=trim(html_entity_decode((string)$u,ENT_QUOTES,'UTF-8'));
  // Feeds sometimes wrap the file in markup/JSON or use http/protocol-
  // relative URLs for the same real file; normalise scheme only.
  if(preg_match('#(?:https?:)?//[^\s"\'<>\\\\]+\.(?:mp4|webm|m3u8)(?:\?[^\s"\'<>\\\\]*)?#i',$u,$m))$u=$m[0];
  if(str_starts_with($u,'//'))$u='https:'.$u;
  if(str_starts_with($u,'http://'))$u='https://'.substr($u,7);
  if(!str_starts_with($u,'https://'))return '';
  return preg_match('/\.(mp4|webm|m3u8)(\?|$)/i',$u)?$u:'';
}
/* Real video only: a direct mp4/webm/m3u8 file the feed itself gave,
   under any of the usual key names, nested or not. Never derived
   from the product page URL or invented. */
function feed_video_url($node,string $key=''):string{
  if(is_array($node)){
    // Prefer explicitly-named video fields over a stray mp4 elsewhere.
    foreach($node as $k=>$v)if(preg_match('/video|mp4|media/i',(string)$k)){$r=feed_video_url($v,(string)$k);if($r!=='')return $r;}
    foreach($node as $k=>$v){$r=feed_video_url($v,(string)$k);if($r!=='')return $r;}
    return '';
  }
  if(is_string($node)&&(preg_match('/video|mp4|media/i',$key)||preg_match('#\.(mp4|webm|m3u8)(\?|$)#i',trim($node))))
    return valid_video_url($node);
  return '';
}
/* ---- canonical rating/orders signals ----
   Feeds name these a dozen ways (rating, stars, evaluate_rate,
   lastest_volume, sold...). They are stored/read under exactly the
   three spec keys the card understands, and only when the feed
   really carries a plausible value. Counts of reviews are not a
   rating; a discount percent is not orders. */
function parse_orders_value($v):?int{
  if(is_int($v)||is_float($v))return $v>0?(int)round($v):null;
  $s=strtolower(trim((string)$v));
  if(!preg_match('/([0-9][0-9.,]*)\s*([km])?\b/',$s,$m))return null;
  $num=$m[1];$mult=($m[2]??'')==='m'?1000000:(($m[2]??'')==='k'?1000:1);
  if($mult>1){$num=str_replace(',','.',$num);if(substr_count($num,'.')>1)$num=str_replace('.','',substr($num,0,strrpos($num,'.'))).substr($num,strrpos($num,'.'));}
  else $num=str_replace([',','.'],'',$num); // 1,000 / 1.000 = thousands here
  if(!is_numeric($num))return null;
  $n=(float)$num*$mult;
  return $n>0?(int)round($n):null;
}
function parse_rating_value($v):?array{ // [display, quality 0..1]
  if(is_array($v)){foreach(['value','rating','score','average','rate'] as $k)if(isset($v[$k]))return parse_rating_value($v[$k]);return null;}
  $s=trim((string)$v);
  if(!preg_match('/([0-9]+(?:[.,][0-9]+)?)\s*(%|\/\s*(5|10|100))?/',$s,$m))return null;
  $n=(float)str_replace(',','.',$m[1]);$suffix=$m[2]??'';
  if($n<=0)return null;
  if(str_contains($suffix,'%')||($suffix===''&&$n>10&&$n<=100)){
    if($n>100)return null;
    // Positive-feedback percent: 90% is mediocre, 99% is excellent.
    return [rtrim(rtrim(number_format($n,1,'.',''),'0'),'.').'%',max(0.0,min(1.0,($n-88)/12))];
  }
  $scale=str_contains($suffix,'10')?10:5;
  if($n>$scale)return null;
  return [rtrim(rtrim(number_format($n,2,'.',''),'0'),'.').'/'.$scale,
    max(0.0,min(1.0,($n/$scale-0.55)/0.45))];
}
function canonical_signal_specs($node,string $context=''):array{
  $out=[];
  if(!is_array($node))return $out;
  foreach($node as $k=>$v){
    $key=preg_replace('/[^a-z0-9]+/','_',strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/','_',(string)$k)));
    $ctx=$context.' '.$key;
    if(is_array($v)){
      // Nested seller/store object: its rating is the store's.
      $sub=canonical_signal_specs($v,$ctx);
      foreach($sub as $sk=>$sv)if(!isset($out[$sk]))$out[$sk]=$sv;
      continue;
    }
    if(preg_match('/(rating|rating_value|stars?|evaluate_rate|review_score|avg_score|average_score|product_score|shop_score|seller_score|store_score)$/',$key)
      &&!preg_match('/count|total|number|reviews_count/',$key)){
      $parsed=parse_rating_value($v);
      if($parsed){
        $store=preg_match('/store|shop|seller|merchant|evaluate_rate/',$ctx);
        $name=$store?'Store rating':'Product rating';
        if(!isset($out[$name]))$out[$name]=$parsed[0];
      }
      continue;
    }
    if(preg_match('/(recent_orders|orders|sold|sales|sales_volume|volume|lastest_volume|latest_volume|orders_count|sold_count|purchases|units_sold)$/',$key)
      &&!preg_match('/rate|percent|rating/',$key)){
      $n=parse_orders_value($v);
      if($n!==null&&!isset($out['Recent orders']))$out['Recent orders']=(string)$n;
    }
  }
  return $out;
}
function feed_decimal_mark(string $source):?string{
  $raw=(string)(getenv('PALV_FEED_DECIMAL_MARKS')?:'');
  $map=$raw!==''?json_decode($raw,true):null;
  $mark=is_array($map)?($map[$source]??null):null;
  return in_array($mark,['.',','],true)?$mark:null;
}
function parse_money_value($v,?string $decimalMark=null):?float{
  if($v===null||$v==='')return null;
  $s=preg_replace('/[^0-9.,-]/','',str_replace(["\xc2\xa0",' '],'',(string)$v));
  if($s===''||$s==='-'||$s==='.'||$s===',')return null;
  $hasDot=str_contains($s,'.');$hasComma=str_contains($s,',');
  if(in_array($decimalMark,['.',','],true)){
    $group=$decimalMark==='.'?',':'.';
    if(str_contains($s,$decimalMark)){
      if(substr_count($s,$decimalMark)>1)return null;
      $s=str_replace($group,'',$s);
      if($decimalMark!=='.')$s=str_replace($decimalMark,'.',$s);
    }elseif(str_contains($s,$group)){
      if(!preg_match('/^-?\d{1,3}(?:'.preg_quote($group,'/').'\d{3})+$/',$s))return null;
      $s=str_replace($group,'',$s);
    }
    return is_numeric($s)?(float)$s:null;
  }
  if($hasDot xor $hasComma){
    $sep=$hasDot?'.':',';
    if(preg_match('/^-?\d{1,3}'.preg_quote($sep,'/').'\d{3}$/',$s))return null;
  }
  if($hasDot&&$hasComma){
    // Last separator is the decimal mark; the other groups thousands.
    if(strrpos($s,',')>strrpos($s,'.'))$s=str_replace(',','.',str_replace('.','',$s));
    else $s=str_replace(',','',$s);
  }elseif($hasComma){
    // 1,100 is a thousands group in these feeds; 2490,00 is decimal.
    $s=preg_match('/^-?\d{1,3}(,\d{3})+$/',$s)?str_replace(',','',$s):str_replace(',','.',$s);
  }elseif(substr_count($s,'.')>1){
    $parts=explode('.',$s);$last=array_pop($parts);
    $s=implode('',$parts).(strlen($last)===2?'.'.$last:$last);
  }
  return is_numeric($s)?(float)$s:null;
}
function normalize(array $r,string $source):array{
  $g=function($keys)use($r){foreach($keys as $k){if(isset($r[$k])&&$r[$k]!=='')return $r[$k];}return null;};
  $gs=function($keys)use($g){$v=$g($keys);if(is_array($v))foreach($v as $x)if(is_string($x)&&trim($x)!=='')return trim($x);return is_scalar($v)?trim((string)$v):'';};
  $type=strtolower((string)($g(['type','vertical','category_type'])??'product'));
  if(!in_array($type,['product','service','hotel','car'],true))$type='product';
  // Hotel star class is not a guest rating: preserve it verbatim under its
  // own spec key and keep it out of canonical rating parsing, so a feed
  // "stars: 4" never renders as a 4.0 review score (and vice versa).
  $hotelStars=null;
  if($type==='hotel'){
    foreach(['hotel_stars','star_rating','stars','classification'] as $sk){
      if(isset($r[$sk])&&preg_match('/^\s*([1-5])(?:\.0)?\s*(?:stars?|\*|\/\s*5)?\s*$/i',(string)$r[$sk],$sm)){$hotelStars=$sm[1];break;}
    }
    if($hotelStars!==null)foreach(['hotel_stars','star_rating','stars','classification'] as $sk)unset($r[$sk]);
  }
  // Gallery: every real photo the feed gave (repeated YML <picture>,
  // Google additional_image_link, alternate_image_*), https only.
  $imgs=[];
  foreach(['merchant_image_url','aw_image_url','large_image','image_url','image_link','additional_image_link','additional_images','alternate_image_one','alternate_image_two','alternate_image_three','alternate_image_four','image','images','picture','pictures','gallery','thumbnail','photo'] as $k){
    $v=$r[$k]??null;
    $list=is_string($v)?(preg_split('/[\s,;|]+/',trim($v))?:[]):(is_array($v)?$v:[]);
    foreach($list as $u)if(is_string($u)&&str_starts_with(trim($u),'https://'))$imgs[]=trim($u);
  }
  $imgs=array_slice(array_values(array_unique($imgs)),0,12);
  $brand=$gs(['brand_name','brand','manufacturer','vendor']);
  // Specs: canonical rating/orders + named fields + YML <param> pairs.
  // Only values the feed itself carried; nothing derived or invented.
  $specs=($hotelStars!==null?['Hotel stars'=>$hotelStars]:[])+canonical_signal_specs($r)+array_filter(['Brand'=>$brand,
    'Category'=>$gs(['category_name','merchant_category','category','product_type','categoryId']),
    'Model'=>$gs(['model','model_number']),'Availability'=>extract_availability($r)??'',
    'MPN'=>$gs(['mpn','merchant_product_id']),'EAN'=>$gs(['ean','gtin','upc']),
    'Colour'=>$gs(['colour','color']),'Size'=>$gs(['size']),
    'Material'=>$gs(['material']),'Weight'=>$gs(['weight']),
    'Warranty'=>$gs(['warranty']),'Condition'=>$gs(['condition'])],fn($v)=>$v!=='');
  /* Feed-declared delivery cost/time (Awin delivery_cost /
     delivery_time, Google shipping price string, YML local
     delivery). Stored verbatim in specs so Merchant can submit a
     real shipping price; never estimated when absent. */
  $shipRaw=$g(['delivery_cost','shipping_cost','shipping_price','postage_cost','local_delivery_cost','delivery_price']);
  if($shipRaw===null&&isset($r['shipping'])&&is_string($r['shipping'])&&trim($r['shipping'])!==''){
    // Google format: "CC:service:12.34 EUR" or plain "12.34 EUR"
    if(preg_match('/([0-9]+(?:[.,][0-9]{1,2})?)\s*([A-Z]{3})\s*$/',trim($r['shipping']),$sm)){$shipRaw=$sm[1];$specs['Shipping currency']=$sm[2];}
  }
  if($shipRaw!==null&&is_scalar($shipRaw)&&trim((string)$shipRaw)!==''){
    $fee=parse_money_value($shipRaw,feed_decimal_mark($source));
    if($fee!==null&&$fee>=0){$specs['Shipping cost']=(string)$fee;
      if(empty($specs['Shipping currency'])){preg_match('/\b([A-Z]{3})\b/',(string)$shipRaw,$cm);$specs['Shipping currency']=$cm[1]??'';}}
  }
  $dt=$gs(['delivery_time','shipping_time','delivery_days','estimated_delivery_time']);
  if($dt!=='')$specs['Delivery time']=mb_substr($dt,0,80);
  $adult=strtolower(trim((string)($g(['adult'])??'')));
  if(in_array($adult,['yes','true','1'],true))$specs['Adult']='yes';
  foreach($r as $k=>$v){
    if(!str_starts_with((string)$k,'param_')||!is_scalar($v))continue;
    $label=ucfirst(str_replace('_',' ',substr((string)$k,6)));
    $val=clean_utf8((string)$v);
    if($val===''||mb_strlen($val)>160||isset($specs[$label]))continue;
    if(preg_match('/rating|orders|sold|sales|volume/i',$label))continue;
    $specs[$label]=$val;
    if(count($specs)>=24)break;
  }
  /* Google-format feeds carry price=regular, sale_price=current and
     the currency inside the price string ("12.34 AUD"); Awin-format
     carries search_price=current, rrp_price=regular, currency as a
     field. Resolve both honestly: current price wins, the higher
     regular price becomes old_price, currency is read from the
     feed, never defaulted to USD when the string names another. */
  $priceNow=parse_money_value($g(['search_price','sale_price','amount','rate']),feed_decimal_mark($source));
  $priceReg=parse_money_value($g(['price','rrp_price','old_price','oldprice','list_price','original_price']),feed_decimal_mark($source));
  if($priceNow===null){$priceNow=$priceReg;$priceReg=null;}
  $oldPrice=($priceReg!==null&&$priceNow!==null&&$priceReg>$priceNow)?$priceReg:null;
  $curRaw=(string)($g(['currency','currency_code','currencyId','currencyID'])??'');
  if(!preg_match('/^[A-Z]{3}$/',strtoupper(trim($curRaw)))){
    $curRaw='';
    foreach(['price','sale_price','search_price'] as $pk){if(isset($r[$pk])&&is_string($r[$pk])&&preg_match('/\b([A-Z]{3})\b/',$r[$pk],$cm)){$curRaw=$cm[1];break;}}
  }
  if(($specs['Shipping currency']??'')==='')$specs['Shipping currency']=strtoupper(trim($curRaw))?:'USD';
  return ['source'=>$source,'external_id'=>(string)($g(['external_id','aw_product_id','merchant_product_id','id','sku','asin','product_id','offer_id'])??md5(json_encode($r))),
   'type'=>$type,'title'=>$gs(['title','name','product_name','hotel_name','car_name'])?:'Untitled',
   'brand'=>$brand,'category'=>$gs(['category_name','merchant_category','category','product_type','categoryId'])?:'general',
   'price'=>$priceNow,
   'currency'=>strtoupper(trim($curRaw))?:'USD',
   'old_price'=>$oldPrice,
   'image'=>$imgs[0]??'',
   'url'=>$gs(['aw_deep_link','url','affiliate_url','link','deeplink','tracking_url','promotion_link'])?:'#',
   'merchant'=>$gs(['merchant_name','merchant','store','seller','provider'])?:$source,
   'description'=>(string)($g(['description','product_description','desc','long_description','short_description'])??''),
   'images'=>$imgs,
   'specs'=>$specs,
   'availability'=>extract_availability($r)??'unknown',
   'video'=>feed_video_url($r),
   'country'=>$gs(['country','market'])?:'global','demo'=>(int)($r['demo']??0)];
}
function fetch_url(string $url,array $headers=[],int $timeout=25):?string{
  $r=palv_safe_http_fetch($url,array_merge(['User-Agent: src.palv.org/1.0'],$headers),$timeout,33554432);
  if($r===null||$r['status']>=400)return null;
  return $r['body'];
}
function parse_feed(string $body):array{
  if(strlen($body)>134217728)return[];
  if(str_starts_with($body,"\x1f\x8b")){$body=palv_gzdecode_limited($body,134217728);if($body===null)return[];}
  $body=ltrim($body,"\xEF\xBB\xBF");if(!mb_check_encoding($body,'UTF-8'))$body=mb_convert_encoding($body,'UTF-8','Windows-1252');
  $j=json_decode($body,true);
  if(is_array($j)){foreach(['items','products','offers','results','data','hotels','cars'] as $k)if(isset($j[$k])&&is_array($j[$k]))return $j[$k];return array_is_list($j)?$j:[];}
  if(str_contains(ltrim($body),'<')&&function_exists('simplexml_load_string')){ if(preg_match('/<!DOCTYPE[^>]*\[|<!ENTITY/i',$body))return[];libxml_use_internal_errors(true);$x=@simplexml_load_string($body,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOENT|LIBXML_COMPACT); if($x){$cats=[];foreach($x->xpath('//*[local-name()="category"]')?:[] as $c){$id=(string)($c->attributes()['id']??'');if($id!=='')$cats[$id]=trim((string)$c);}$out=[];
    foreach($x->xpath('//*[local-name()="item" or local-name()="product" or local-name()="offer" or local-name()="entry"]')?:[] as $n){
      $a=[];foreach($n->attributes() as $k=>$v)$a[$k]=(string)$v;
      // Descendants, not only direct children: YML <param name="rating">,
      // Google g:rating, <videos><video>..</video></videos> and
      // <media:content url="..mp4" medium="video"> all carry real
      // rating/orders/video that a shallow read used to drop.
      foreach($n->xpath('.//*')?:[] as $c){
        $nm=$c->getName();$attrs=[];foreach($c->attributes() as $k=>$v)$attrs[strtolower((string)$k)]=(string)$v;
        if($nm==='param'&&!empty($attrs['name']))$nm='param_'.preg_replace('/[^a-z0-9]+/i','_',trim($attrs['name']));
        $val=trim((string)$c);
        if($val===''&&preg_match('/video|content|media/i',$nm))$val=$attrs['url']??$attrs['src']??'';
        if($val==='')continue;
        if(isset($a[$nm])&&$a[$nm]!==$val){if(!is_array($a[$nm]))$a[$nm]=[$a[$nm]];$a[$nm][]=$val;}
        elseif(!isset($a[$nm]))$a[$nm]=$val;
      }
        if(!empty($a['categoryId'])&&isset($cats[(string)$a['categoryId']]))$a['category_name']=$cats[(string)$a['categoryId']];
      $out[]=$a;
    }return array_slice($out,0,20000);} }
  // CSV/TSV streamed row by row with a hard cap: exploding a 50k-row
  // Awin feed into arrays OOM-killed the 128MB import worker.
  $fh=fopen('php://temp','r+');if($fh===false)return[];
  fwrite($fh,$body);rewind($fh);unset($body);
  $first=fgets($fh);if($first===false){fclose($fh);return[];}
  $delim=str_contains($first,"\t")?"\t":(str_contains($first,'|')?'|':',');
  $head=str_getcsv(trim($first),$delim,'"','');$out=[];
  while(($v=fgetcsv($fh,0,$delim,'"',''))!==false){
    if(count($v)===count($head))$out[]=array_combine($head,$v);
    if(count($out)>=30000)break;
  }
  fclose($fh);return $out;
}
function import_generic(string $source,string $urlEnv,array $headers=[]):array{
  $url=getenv($urlEnv); if(!$url)return[$source,'skipped: '.$urlEnv.' not set',0];
  $body=fetch_url($url,$headers); if($body===null)return[$source,'fetch failed',0];
  $n=0;foreach(parse_feed($body) as $r){upsert_offer(normalize($r,$source));$n++;}return[$source,'ok',$n];
}
function import_ebay():array{
  $tok=getenv('EBAY_OAUTH_TOKEN');$q=getenv('EBAY_QUERY')?:'laptop watch ebike camera';
  if(!$tok)return import_generic('ebay','EBAY_FEED_URL');
  $n=0;foreach(explode(' ',$q) as $term){$body=fetch_url('https://api.ebay.com/buy/browse/v1/item_summary/search?limit=50&q='.urlencode($term),['Authorization: Bearer '.$tok,'X-EBAY-C-MARKETPLACE-ID: '.(getenv('EBAY_MARKETPLACE')?:'EBAY_US')]);
    if(!$body)continue;$j=json_decode($body,true);foreach($j['itemSummaries']??[] as $it){upsert_offer(normalize(['id'=>$it['itemId']??'','title'=>$it['title']??'','price'=>$it['price']['value']??null,'currency'=>$it['price']['currency']??'USD','image'=>$it['image']['imageUrl']??'','url'=>$it['itemAffiliateWebUrl']??$it['itemWebUrl']??'#','merchant'=>'eBay','category'=>$term,
      // Real seller feedback when the Browse API carries it.
      'seller_rating'=>isset($it['seller']['feedbackPercentage'])?$it['seller']['feedbackPercentage'].'%':null,
      'video'=>$it['video']??$it['productVideo']??null],'ebay'));$n++;}}
  return['ebay','ok',$n];
}



function feed_availability(array $r):string{
  // Explicit feed state only; 'unknown' when the source said
  // nothing (callers decide: site shows nothing, Merchant treats a
  // currently feed-listed row as in stock, out/stale never ships).
  return offer_stock_state($r);
}

function valid_image_url($u):bool{if(!is_string($u))return false;$u=trim($u);if(palv_safe_https_url($u)===null)return false;if(preg_match('/fallback|placeholder|no[-_ ]?image|blank\.(png|jpg|gif)|picsum\.photos/i',$u))return false;return true;}
function sitemap_video_media(array $o):array{
  $images=[];
  if(valid_image_url($o['image']??''))$images[]=(string)$o['image'];
  $gallery=json_decode((string)($o['images']??''),true);
  if(is_array($gallery))foreach($gallery as $url)if(valid_image_url($url)&&!in_array($url,$images,true))$images[]=(string)$url;
  return ['video'=>valid_video_url($o['video']??''),'images'=>array_slice($images,0,5)];
}
/* Product kind for similar offers: what the thing IS, in the feed
   languages. A coat (incl. Ukrainian хутро/куртка/пальто) is only
   similar to outerwear, never to a handheld console or fascia gun
   that merely shares a price band or a hot-deals slot. */
function offer_product_kind(array $r):string{
 $t=mb_strtolower((string)($r['original_title']??$r['title']??'').' '.(string)($r['category']??''));
 $map=[
  'massage'=>'/(fascia gun|massage gun|massager|massageador|pistola de massagem|масажер)/u',
  'console'=>'/(handheld (game )?console|game console|retro (handheld|console)|console port|consola port|game boy|emulator console|игровая приставка|ігрова приставка)/u',
  'controller'=>'/\b(game ?controller|gamepad|controle gamer)\b/u',
  'outerwear'=>'/\b(overcoats?|trench ?coats?|fur coats?|faux fur|winter coats?|coats?|jackets?|parkas?|blazers?|casacos?|jaquetas?|sobretudos?|abrigos?|chaquetas?|manteaux|vestes?|mantel|jacken|giacche|cappotti|płaszcze|kurtki)\b|(куртк|пальто|шуба|шубк|хутро|дублянк|пуховик|парка|вітровк|плащ)/u',
  'dress'=>'/\b(dress|dresses|vestidos?|robes?|kleider|vestiti|sukienki)\b|(сукня|плаття|платье)/u',
  'pants'=>'/\b(pants|trousers|jeans|calças?|pantalons?|hosen|pantaloni|spodnie)\b|(штани|брюки|джинси)/u',
  'shirt'=>'/\b(t-shirts?|shirts?|blouses?|camisetas?|camisas?|chemises?|hemden|camicie|koszule)\b|(сорочка|рубашка|футболк)/u',
  'shoes'=>'/\b(sneakers?|running shoes|shoes|boots|sandals|tênis|sapatos?|chaussures|schuhe|scarpe|buty)\b|(взуття|кросівк|черевик|обувь)/u',
  'bag'=>'/\b(handbags?|backpacks?|bolsas?|mochilas?|rucksack|zaino|plecak)\b|(сумка|рюкзак)/u',
  'sunglasses'=>'/(sunglasses|óculos de sol|lunettes de soleil|sonnenbrille|occhiali da sole|okulary|сонцезахисні окуляри)/u',
  'earbuds'=>'/\b(earbuds?|earphones?|in-ear|fones? de ouvido)\b/u',
  'headphones'=>'/\b(headphones?|headset)\b/u',
  'speaker'=>'/\b(speaker|soundbar|caixa de som)\b/u',
  'smartwatch'=>'/\b(smart ?watch|fitness tracker)\b/u',
  'watch'=>'/(wrist ?watch|automatic watch|mechanical watch|relógio de pulso|montre|armbanduhr|orologio|zegarek|годинник|наручные часы)/u',
  'smartphone'=>'/\b(smartphone|iphone|galaxy s\d|celular)\b/u',
  'laptop'=>'/\b(laptop|notebook|macbook)\b/u',
  'tablet'=>'/\b(tablet|ipad)\b/u',
  'camera'=>'/(action camera|mirrorless|digital camera|câmera|appareil photo|kamera|fotocamera|фотоапарат)/u',
  'drone'=>'/\bdrone\b/u',
  'vacuum'=>'/(robot vacuum|vacuum cleaner|aspirador|aspirateur|staubsauger|aspirapolvere|odkurzacz|пилосос|пылесос)/u',
  'perfume'=>'/(perfume|fragrance|parfum|profumo|парфуми|духи)/u',
  'skincare'=>'/\b(skincare|serum|moisturizer)\b/u',
  'makeup'=>'/\b(makeup|lipstick|foundation)\b/u',
  'wig'=>'/\b(wig|lace front|human hair|hair weave)\b/u',
  'chair'=>'/(gaming chair|office chair|cadeira|chaise|stuhl|sedia|krzesło|стілець|кресло)/u',
  'bicycle'=>'/(bicycle|e-bike|bicicleta|vélo|fahrrad|bicicletta|rower|велосипед)/u',
  'keyboard'=>'/\b(keyboard|teclado|clavier|tastatur|tastiera|klawiatura|клавіатура)\b/u',
  'mouse'=>'/\b(mouse gamer|gaming mouse|wireless mouse|mouse sem fio)\b/u',
  'monitor'=>'/\b(monitor|moniteur|bildschirm|monitor gaming)\b/u',
 ];
 foreach($map as $k=>$re)if(preg_match($re,$t))return $k;
 return '';
}
/* Hard relevance gate for similar offers. Returns a score bonus, or
   null when the candidate is not actually similar: different known
   kind, or a different inferred category with no real title overlap.
   Fillers (Qdrant neighbours, category top-up) pass the same gate;
   hot deals never fill a similar grid. */
function similar_relevance(array $src,array $cand,int $shared=0):?float{
 $sk=offer_product_kind($src);$ck=offer_product_kind($cand);
 if($sk!==''&&$ck!==''&&$sk!==$ck)return null;
 $sc=inferred_showcase_category($src);$cc=inferred_showcase_category($cand);
 $sameCat=$sc!=='general'&&$sc===$cc;
 $sameFeedCat=strtolower(trim((string)($src['category']??'')))!==''&&strtolower(trim((string)($src['category']??'')))===strtolower(trim((string)($cand['category']??'')));
 if($sk!==''&&$ck===$sk)return 30.0;
 if($sk!==''&&$ck==='')return ($sameCat||$sameFeedCat)?8.0:null;
 if($sk===''&&$ck!=='')return ($sameCat&&$shared>=2)?6.0:null;
 if($sameCat)return $shared>=1?10.0:5.0;
 if($sameFeedCat&&$shared>=2)return 6.0;
 return null;
}
function offer_subcategory(array $r):string{return palv_memo('subcat',palv_row_key($r,['title','category']),fn()=>offer_subcategory_uncached($r));}
function offer_subcategory_uncached(array $r):string{$t=strtolower((string)($r['title']??''));
 foreach(['wig'=>'/\b(wig|lace front|human hair|hair weave|hair bundles?|closure|frontal)\b/','earbuds'=>'/\b(earbuds?|earphones?|in-ear)\b/','headphones'=>'/\b(headphones?|headset)\b/','speaker'=>'/\b(speaker|soundbar)\b/','smartwatch'=>'/\bsmart ?watch\b/','watch'=>'/\bwatch\b/','smartphone'=>'/\b(smartphone|iphone|galaxy)\b/','laptop'=>'/\b(laptop|notebook|macbook)\b/','tablet'=>'/\b(tablet|ipad)\b/','controller'=>'/\b(controller|gamepad)\b/','keyboard'=>'/\bkeyboard\b/','mouse'=>'/\bmouse\b/','monitor'=>'/\bmonitor\b/','camera'=>'/\bcamera\b/','drone'=>'/\bdrone\b/','vacuum'=>'/\bvacuum\b/','perfume'=>'/\b(perfume|fragrance)\b/','skincare'=>'/\b(skincare|serum|moisturizer)\b/','makeup'=>'/\b(makeup|lipstick|foundation)\b/','sneakers'=>'/\b(sneakers?|running shoes)\b/','bicycle'=>'/\b(bicycle|bike)\b/','chair'=>'/\bchair\b/','backpack'=>'/\bbackpack\b/','sunglasses'=>'/\bsunglasses\b/','dress'=>'/\bdress\b/','pants'=>'/\b(pants|trousers|jeans)\b/','shirt'=>'/\b(shirt|tee|t-shirt|blouse)\b/','shoes'=>'/\b(shoes|boots|sandals)\b/'] as $k=>$re)if(preg_match($re,$t))return $k;
 return inferred_showcase_category($r);}
/* Coherent curation over a ranked list of [score,row,raw].
   Quality decides who enters: selection only looks at the top of the
   ranked pool, so coherence can reorder near-equals but can never
   pull a weak offer into the showcase. Hard caps per block of 12:
   max 2 per store, 2 per subcategory, 3 per category (relaxed only
   when the remaining pool cannot fill the block at all). Inside a
   block, offers are grouped in short runs of one category with a
   price ladder, instead of jumping category/price on every card;
   the next block starts from the family/price band the previous
   one ended on. Fully deterministic: score, then id. */
function showcase_family(string $cat):string{
 return match($cat){
  'audio','electronics','gaming','watches','cameras-drones'=>'tech',
  'home','tools'=>'home',
  'beauty','fashion','sports'=>'lifestyle',
  default=>'general'};}
function diversify_scored(array $scored,array $opts=[]):array{
 $blockSize=max(1,(int)($opts['block']??12));
 $merchantCap=max(1,(int)($opts['merchant_cap']??2));
 $subCap=max(1,(int)($opts['sub_cap']??2));
 $catCap=max(1,(int)($opts['cat_cap']??3));
 // Normalise entries once: raw fields win, api row is the fallback
 // (Gorse/personalised rows arrive without the raw DB row).
 $pool=[];$seenKey=[];
 foreach($scored as $x){
  $row=is_array($x[1]??null)?$x[1]:[];$raw=is_array($x[2]??null)?$x[2]:[];
  $title=(string)($raw['original_title']??$raw['title']??$row['original_title']??$row['title']??'');
  $key=preg_replace('/[^a-z0-9]+/','',substr(strtolower($title),0,56));
  if($key!==''&&isset($seenKey[$key]))continue;
  if($key!=='')$seenKey[$key]=1;
  $r=array_merge($row,$raw);$r['title']=$title;
  $price=isset($r['price'])&&$r['price']!==null?(float)$r['price']:null;
  $pool[]=['score'=>(float)($x[0]??0),'row'=>$row,'raw'=>$r,
   'id'=>(int)($r['id']??$row['id']??0),
   'merchant'=>offer_is_src_store($r)?'src':strtolower(trim((string)($r['merchant']??''))),
   'sub'=>(string)($raw['_sub']??$row['_sub']??offer_subcategory($r)),
   'cat'=>inferred_showcase_category($r),
   'usd'=>$price!==null&&$price>0?price_usd_approx($price,(string)($r['currency']??'USD')):null];
 }
 usort($pool,fn($a,$b)=>($b['score']<=>$a['score'])?:($a['id']<=>$b['id']));
 $ordered=[];$prevCat=null;$prevUsd=null;$blocksDone=0;
 $maxBlocks=max(0,(int)($opts['max_blocks']??0));
 while($pool&&($maxBlocks===0||$blocksDone<$maxBlocks)){
  $blocksDone++;
  $block=[];$perM=[];$perS=[];$perC=[];
  // Greedy pick from the quality head of the pool. Coherence terms
  // are bounded (+-0.07) so they only break near-ties: same family
  // as the block so far, a second item of a subcategory already in
  // the block (a pair reads curated), price within ~2.5x of the
  // block's running median. A >6x price jump is penalised.
  $pick=function(int $mCap,int $sCap,int $cCap,int $head)use(&$pool,&$block,&$perM,&$perS,&$perC,$blockSize,$prevCat,$prevUsd){
   while(count($block)<$blockSize&&$pool){
    $bestIdx=null;$bestVal=null;$prices=[];
    foreach($block as $b)if($b['usd']!==null)$prices[]=$b['usd'];
    sort($prices);$median=$prices?$prices[intdiv(count($prices),2)]:$prevUsd;
    $limit=min(count($pool),$head);
    for($i=0;$i<$limit;$i++){
     $c=$pool[$i];
     $mCapEff=$c['merchant']==='src'?max($mCap,8):$mCap;
     if(($perM[$c['merchant']]??0)>=$mCapEff||($perS[$c['sub']]??0)>=$sCap||($perC[$c['cat']]??0)>=$cCap)continue;
     $val=$c['score'];
     if($block){
      if(($perC[$c['cat']]??0)>0)$val+=0.035;
      elseif(showcase_family($c['cat'])===showcase_family($block[count($block)-1]['cat']))$val+=0.015;
      if(($perS[$c['sub']]??0)===1)$val+=0.02;
     }elseif($prevCat!==null&&showcase_family($c['cat'])===showcase_family($prevCat))$val+=0.02;
     if($median!==null&&$c['usd']!==null&&$median>0){
      $ratio=max($c['usd'],$median)/max(1.0,min($c['usd'],$median));
      if($ratio<=2.5)$val+=0.02;elseif($ratio>6)$val-=0.05;
     }
     if($bestVal===null||$val>$bestVal+1e-9){$bestVal=$val;$bestIdx=$i;}
    }
    if($bestIdx===null)break;
    $c=$pool[$bestIdx];array_splice($pool,$bestIdx,1);
    $perM[$c['merchant']]=($perM[$c['merchant']]??0)+1;
    $perS[$c['sub']]=($perS[$c['sub']]??0)+1;
    $perC[$c['cat']]=($perC[$c['cat']]??0)+1;
    $block[]=$c;
   }
  };
  $pick($merchantCap,$subCap,$catCap,96);
  if(count($block)<$blockSize)$pick($merchantCap,$subCap,$catCap,count($pool));
  // Relax only to fill: category first, then subcategory, store cap
  // last and only when nothing else can complete the block. Callers
  // can set hard relax ceilings (home rows: never >2/store, >3/sub).
  $relaxM=max($merchantCap,(int)($opts['relax_merchant_cap']??3));
  $relaxS=max($subCap,(int)($opts['relax_sub_cap']??4));
  if(count($block)<$blockSize)$pick($merchantCap,$subCap,max($catCap,4),count($pool));
  if(count($block)<$blockSize)$pick($merchantCap,min($relaxS,max($subCap,3)),max($catCap,6),count($pool));
  if(count($block)<$blockSize)$pick($relaxM,$relaxS,max($catCap,12),count($pool));
  if(!$block)break;
  // Order the block as subcategory runs: the strongest offer leads,
  // its pair follows, then runs in category/family-continuity
  // order; inside a run, a price ladder (score breaks ties).
  $runs=[];
  foreach($block as $c)$runs[$c['cat'].'|'.$c['sub']][]=$c;
  foreach($runs as &$run)usort($run,fn($a,$b)=>(($a['usd']??PHP_FLOAT_MAX)<=>($b['usd']??PHP_FLOAT_MAX))?:($b['score']<=>$a['score'])?:($a['id']<=>$b['id']));
  unset($run);
  $lead=$block[0];
  foreach($block as $c)if($c['score']>$lead['score'])$lead=$c;
  $leadKey=$lead['cat'].'|'.$lead['sub'];
  $runOrder=array_keys($runs);
  usort($runOrder,function($a,$b)use($runs,$leadKey,$lead,$prevCat){
   if($a===$leadKey)return -1;if($b===$leadKey)return 1;
   $catA=explode('|',$a,2)[0];$catB=explode('|',$b,2)[0];
   $fa=($catA===$lead['cat']?0:($prevCat!==null&&showcase_family($catA)===showcase_family($prevCat)?1:2));
   $fb=($catB===$lead['cat']?0:($prevCat!==null&&showcase_family($catB)===showcase_family($prevCat)?1:2));
   if($fa!==$fb)return $fa<=>$fb;
   return max(array_column($runs[$b],'score'))<=>max(array_column($runs[$a],'score'));
  });
  $first=true;
  foreach($runOrder as $runKey){
   $run=$runs[$runKey];
   if($first){ // hero first, rest of its run keeps the ladder
    $rest=array_values(array_filter($run,fn($c)=>$c!==$lead));
    $run=array_merge([$lead],$rest);$first=false;
   }
   foreach($run as $c){$ordered[]=$c['row'];$prevCat=$c['cat'];if($c['usd']!==null)$prevUsd=$c['usd'];}
  }
 }
 return $ordered;}

/* ---- automatic quality comb: no junk in hot deals / catalog ---- */
function junk_terms():array{return ['extra fee','shipping fee','shipping cost','price difference','sample payment','repair kit','repair tool','pry tool','opening tool','screwdriver bit','gamebit','standoff screw','screw kit','customized','customised','lawn mower','moissanite','label pack','sticker pack','cable comb','extension cable','replacement part','spare part','motherboard gpu cpu 24pin','argb diy','light board for motherboard','tracked fuel','golf course','industrial machine','for motherboard','psu extension','cable management organizer','webcam cover','screen separating','mini usb','type-c to mini','audio splitter','adapter converter','converter adapter','spacer ring','tweeter adapter','speaker spacer','speaker adapter','mounting ring','trim ring','wiring harness','adapter harness','toner cartridge','ink cartridge','printer cartridge','compatible toner','fotopapier','photo paper','toner','lcd screen','digitizer','mirror glass','electronic wire','wall trim','screen assembly'];}
/* Fee-collection listings are not products: sellers park extra-fee,
   shipping-fee, price-difference and sample-payment links in the feed
   (Pietro 2026-12-22). They must never enter the catalog, search,
   showcase or similar offers. "Free shipping" on a real product is
   not matched: every pattern needs the fee/difference/sample signal. */
function is_fee_junk_title(string $title):bool{
  $t=strtolower($title);
  return (bool)preg_match('/\bfee\b|extra\s*fee|shipping\s*(fee|costs?)\b|price\s*difference|difference\s*(supplement|link|adjustment|compensation)|pay the difference|make ?up[^.]{0,30}(difference|different|price)|sample\s*(&|and)?\s*shipping fee|sample payment|only for sample|compensat\w*[^.]{0,40}(price|shipping|fee|link)|(price|shipping|freight)[^.]{0,30}compensation|don\'t place an order|do not place an order|not any product link|not mass production|no bulk goods|contact (us|customer service)[^.]{0,80}pay via this link|additional (shipping|postage)|postage[^.]{0,40}(price difference|extra fee)|special auction|price discrepancies in the product listings|vip link is used to pay|template for compensating|balance of your order|balance payment link|money adding link|freight (link|supplement|difference)|customs (clearance fees|substitution price)|do not order alone|order alone will not|no shipment\b[^.]{0,20}(link|order)|additional charges please pay|additional payment for (freight|shipping)|payment link|(dedicated|special|supplementary|supplement|extra|vip|customs service) link|link (for|to) (other payment|add money|pay|tax payment|vip customers)|tax payment|shipping freight|freight for [^.]{0,60}(basic cost|your reference|additional)/',$t);
}
/* A placeholder image is not a product photo. Offers whose only
   imagery is a store placeholder (JumboPlaceholder.png and kin) are
   junk until the feed ships a real photo. */
function offer_has_real_image(array $r):bool{
  if(valid_image_url($r['image']??''))return true;
  $g=is_array($r['images']??null)?$r['images']:json_decode((string)($r['images']??''),true);
  if(is_array($g))foreach($g as $u)if(valid_image_url($u))return true;
  return false;
}
function offer_is_placeholder_only(array $r):bool{
  if(offer_has_real_image($r))return false;
  $hay=(string)($r['image']??'').' '.(is_array($r['images']??null)?implode(' ',$r['images']):(string)($r['images']??''));
  return (bool)preg_match('/placeholder|no[-_ ]?image|fallback|picsum\.photos/i',$hay);
}
function quality_ok(string $title,$price,$old=null,float $min=15.0):bool{return palv_memo('quality_ok',md5($title.'|'.var_export($price,true).'|'.var_export($old,true).'|'.$min),fn()=>quality_ok_uncached($title,$price,$old,$min));}
function quality_ok_uncached(string $title,$price,$old=null,float $min=15.0):bool{
  if($price===null||(float)$price<$min)return false;
  if($old!==null&&(float)$old>0&&(float)$old>3*(float)$price)return false;
  $t=strtolower($title);
  if(is_fee_junk_title($title))return false;
  foreach(junk_terms() as $w)if(str_contains($t,$w))return false;
  if(preg_match('/\b(spacer|tweeter|mounting ring|trim ring|wiring harness|adapter harness)\b/',$t))return false;
  if(preg_match('/\b(repair|replacement|spare|accessory|accessories)\b/',$t)&&!preg_match('/\b(laptop|phone|smartphone|tablet|watch|headphone|camera|console|bike|vacuum)\b/',$t))return false;
  return true;
}
/* Showcase eligibility is stricter than import quality. A product can
   stay searchable by an explicit query without belonging on the home,
   hot deals or recommendations. Prices are compared in approximate USD
   so BRL/EUR Admitad/Awin feeds do not look artificially expensive. */
function price_usd_approx($price,$currency='USD'):float{
  $rates=['USD'=>1.0,'BRL'=>0.18,'EUR'=>1.08,'GBP'=>1.27,'CAD'=>0.72,'AUD'=>0.65,'MXN'=>0.055,'INR'=>0.012,'JPY'=>0.0065,'CNY'=>0.14,'KRW'=>0.00072,'CHF'=>1.13,'PLN'=>0.25,'CZK'=>0.043,'SEK'=>0.095,'HUF'=>0.0028,'DKK'=>0.145,'NOK'=>0.093,'RON'=>0.22,'BGN'=>0.55,'TRY'=>0.03,'AED'=>0.27,'SAR'=>0.27,'UAH'=>0.024,'KZT'=>0.002,'BYN'=>0.31,'KWD'=>3.25,'QAR'=>0.27,'OMR'=>2.60,'BHD'=>2.65,'MDL'=>0.056,'GEL'=>0.37,'RSD'=>0.0092,'ISK'=>0.0072,'ALL'=>0.011,'MKD'=>0.0175,'BAM'=>0.55];
  return (float)$price*($rates[strtoupper((string)$currency)]??1.0);
}
function commercial_terms():array{return ['industrial','commercial use','commercial machine','business equipment','industrial & business','vacuum fryer','fryer machine','food processing machine','packaging machine','cnc machine','laser cutting machine','welding machine','sewing machine industrial','printing machine','production line','factory equipment','warehouse equipment','professional kitchen equipment','restaurant equipment','hotel equipment','medical equipment','dental equipment','laboratory equipment','agricultural machinery','construction machinery','excavator','forklift','generator set','air compressor industrial','water treatment plant','sewage','pallet','wholesale lot','bulk lot','minimum order','moq','b2b'];}
function is_commercial_offer(array $r):bool{return palv_memo('commercial',palv_row_key($r,['title','category','specs']),fn()=>is_commercial_offer_uncached($r));}
function is_commercial_offer_uncached(array $r):bool{
  $specs=is_string($r['specs']??null)?$r['specs']:(is_array($r['specs']??null)?implode(' ',array_map(fn($v)=>is_scalar($v)?(string)$v:'',$r['specs'])):'');
  $hay=strtolower((string)($r['title']??'').' '.(string)($r['category']??'').' '.$specs);
  // A noisy feed category alone does not make a consumer hair dryer
  // industrial; title/specs must carry the commercial signal.
  if(!preg_match('/industrial|commercial|factory|warehouse|restaurant|b2b|wholesale|bulk/',strtolower((string)($r['title']??'').' '.$specs))
    && preg_match('/\b(hair dryer|toothbrush|perfume|skincare|earbuds?|headphones?|smart ?watch|sneakers?)\b/',strtolower((string)($r['title']??'')))) return false;
  foreach(commercial_terms() as $w)if(str_contains($hay,$w))return true;
  if(preg_match('/\b(industrial|commercial)\b.*\b(machine|equipment|fryer|oven|freezer|refrigerator|washer|dryer|mixer|grinder|sealer|printer)\b/',$hay))return true;
  return false;
}
function inferred_showcase_category(array $r):string{return palv_memo('inferred',palv_row_key($r,['title','category']),fn()=>inferred_showcase_category_uncached($r));}
function inferred_showcase_category_uncached(array $r):string{
  $t=strtolower((string)($r['title']??''));
  $map=[
    'audio'=>'/\b(earbuds?|earphones?|headphones?|headset|in-ear monitor|bluetooth speaker|soundbar)\b/',
    'watches'=>'/\b(smart ?watch|wrist ?watch|fitness tracker|automatic watch|mechanical watch)\b/',
    'gaming'=>'/\b(game controller|gamepad|controller|handheld|gaming (headset|keyboard|mouse|chair|monitor)|mouse gamer|controle (gamer|de videogame)|console port[aá]til|vr headset)\b/',
    'tools'=>'/(andaime|escada|furadeira|parafusadeira|serra (el[eé]trica|circular|t[aá]rtara)|ferramenta|alicate|martelo|trena|chave (de fenda|inglesa|combinada)|n[ií]vel a laser|compressor de ar|esmerilhadeira|lixadeira|scaffold|ladder|drill driver|power drill|angle grinder|circular saw|tool kit|tool set)/i',
    'beauty'=>'/\b(perfume|skincare|serum|makeup|lipstick|foundation|sunscreen|hair dryer|hair straightener|electric toothbrush|wig|lace front|human hair|hair weave|nail (kit|drill|polish))\b/',
    'fashion'=>'/\b(dress|pants|trousers|jeans|shirt|blouse|jacket|coat|skirt|briefs|underwear|lingerie|handbag|wallet)\b/',
    'sports'=>'/\b(sneakers?|running shoes|bicycle|bike|dumbbell|kettlebell|yoga mat|camping tent|fishing rod|massage gun|electric scooter|backpack|sunglasses)\b/',
    'cameras-drones'=>'/\b(action camera|mirrorless camera|digital camera|drone|gimbal)\b/',
    'home'=>'/\b(robot vacuum|vacuum cleaner|air fryer|coffee maker|espresso machine|air purifier|desk lamp|floor lamp|mini fridge|beauty fridge)\b/',
    'electronics'=>'/\b(laptop|smartphone|iphone|galaxy|tablet|monitor|mechanical keyboard|mini pc|computer)\b/',
  ];
  if(preg_match('/(andaime|escada|furadeira|parafusadeira|ferramenta|esmerilhadeira|lixadeira|scaffold|power drill|angle grinder|tool kit)/i',$t))return 'tools';
  if(preg_match('/\bgaming (headset|keyboard|mouse|chair|monitor)\b|\b(game controller|gamepad|controller|handheld|mouse gamer|vr headset)\b/',$t))return 'gaming';
  if(preg_match('/\b(action camera|digital camera|mirrorless camera|camera glasses|ai glasses|drone|gimbal)\b/',$t))return 'cameras-drones';
  foreach($map as $slug=>$re)if(preg_match($re,$t))return $slug;
  $cat=strtolower((string)($r['category']??''));
  if(preg_match('/beauty|health|cosmetic/',$cat))return 'beauty';
  if(preg_match('/fashion|clothing|apparel/',$cat))return 'fashion';
  if(preg_match('/sports|outdoor|shoes/',$cat))return 'sports';
  if(preg_match('/home appliance|home & garden|kitchen/',$cat))return 'home';
  if(preg_match('/watch/',$cat))return 'watches';
  if(preg_match('/electronic|computer|phone|camera/',$cat))return 'electronics';
  return 'general';
}
function category_price_cap(string $slug):float{
  return ['audio'=>450,'watches'=>600,'electronics'=>1500,'home'=>900,'gaming'=>800,'beauty'=>180,'fashion'=>250,'sports'=>900,'cameras-drones'=>1500,'general'=>600,'tools'=>900][$slug]??600;
}
function country_ok(array $r,string $ship):bool{
  $ship=strtoupper(trim($ship)); if($ship==='')return true;
  $c=strtolower(trim((string)($r['country']??'')));
  $name=strtolower(locale_countries()[$ship][0]??$ship);
  if($c!==''&&$c!=='global'&&$c!==strtolower($ship)&&$c!==$name)return false;
  $specs=is_array($r['specs']??null)?$r['specs']:json_decode((string)($r['specs']??''),true);
  if(is_array($specs))foreach($specs as $k=>$v){
    if(!preg_match('/ship|deliver|available|stock|country|region/i',(string)$k))continue;
    $v=strtolower((string)$v);
    if(preg_match('/not (available|ship|deliver)|no shipping|unavailable/', $v))return false;
    if(preg_match('/only|ships? to|delivers? to/', $v) && !str_contains($v,strtolower($ship)) && !str_contains($v,$name) && !str_contains($v,'worldwide') && !str_contains($v,'global'))return false;
  }
  return true;
}
/* ---------- visual-search country + product dedupe ---------- */
/* Selected ship country for photo/link search, same source order as
   normal search: explicit ship_country from the client first, then
   the palv-country cookie / detected country. Empty = no filter. */
function visual_ship_country(array $input=[]):string{
 foreach([$input['ship_country']??null,$input['country_code']??null,$_GET['ship_country']??null,$_POST['ship_country']??null,$_COOKIE['palv-country']??null] as $v){
  $c=strtoupper(substr(preg_replace('/[^A-Za-z]/','',(string)($v??'')),0,2));
  if(preg_match('/^[A-Z]{2}$/',$c))return $c;
 }
 if(function_exists('detected_country')){ $c=detected_country(); if(preg_match('/^[A-Z]{2}$/',$c))return $c; }
 return '';
}
function offer_norm_text(string $s):string{
 $s=mb_strtolower(trim($s));
 if(function_exists('iconv')){ $t=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s); if(is_string($t)&&$t!=='')$s=strtolower($t); }
 return $s;
}
/* Significant title tokens: accents folded, marketing + multilingual
   stopwords dropped, numbers/model codes kept. The same chair sold
   by Geekbuying in DE/ES/PT shares brand, model and spec tokens even
   when every descriptive word is translated. */
function offer_title_tokens(array $r):array{
 $title=(string)($r['original_title']??$r['title']??'');
 $stop=array_flip(explode(' ','the and for with new original official global version free shipping sale hot best top de da do das dos para com em uma um und mit fur der die das den et avec pour con sin por los las una uno il lo di per het een van och med til og i a o e y en au aux des les est mais ou'));
 $out=[];
 foreach(preg_split('/[^a-z0-9]+/',offer_norm_text($title))?:[] as $w){
  if($w===''||isset($stop[$w]))continue;
  if(strlen($w)<3&&!preg_match('/\d/',$w))continue;
  $out[$w]=1;
 }
 // Numeric tokens ("2024") become int keys; callers run strlen() on
 // them under strict_types, so hand back strings only.
 return array_map('strval',array_keys($out));
}
/* Model-like tokens (letter+digit, not a unit/spec): m57, x5pro, ht18. */
function offer_model_tokens(array $r):array{
 $out=[];
 foreach(offer_title_tokens($r) as $w){
  if(strlen($w)<3||!preg_match('/[a-z]/',$w)||!preg_match('/\d/',$w))continue;
  if(preg_match('/^\d+(gb|tb|mb|mah|hz|khz|mhz|ghz|w|v|a|mm|cm|kg|g|inch|in|px|mp|k|p|fps|lm|rpm|db|ohm)$/',$w))continue;
  if(preg_match('/^(1080p|720p|480p|4k|8k|5g|4g|3d|usb\d?|wifi\d*|ipx?\d+|bluetooth\d*)$/',$w))continue;
  $out[]=$w;
 }
 sort($out);
 return $out;
}
/* Image identity: unwrap the fly proxy, drop query + size suffixes so
   locale feeds serving the same product photo collapse to one key. */
function offer_image_keys(array $r):array{
 $url=trim((string)($r['image']??''));
 if($url===''||str_contains($url,'picsum.photos')||str_contains($url,'fallback'))return[];
 if(str_contains($url,'fly.palv.org')&&preg_match('/[?&]url=([^&]+)/',$url,$m))$url=urldecode($m[1]);
 $host=strtolower((string)parse_url($url,PHP_URL_HOST));
 $path=strtolower((string)parse_url($url,PHP_URL_PATH));
 if($host===''||$path==='')return[];
 $path=preg_replace('/([_-])(\d{2,4}x\d{2,4}|\d{3,4})(?=\.[a-z0-9]+$)/','',$path);
 $keys=['img:'.$host.$path];
 $file=basename($path); $stem=preg_replace('/\.[a-z0-9]+$/','',$file);
 if(strlen($stem)>=10&&(preg_match('/\d/',$stem)||preg_match('/^[a-f0-9]+$/',$stem)))$keys[]='imgfile:'.$file;
 return $keys;
}
function offer_product_keys(array $r):array{
 $keys=offer_image_keys($r);
 $ext=trim((string)($r['external_id']??''));
 if($ext!==''){
  // Locale feeds prefix the same product id with Merchant@CC: — the
  // country part is the feed, not the product.
  $ext=preg_replace('/@([A-Za-z]{2})(?=:)/','',$ext);
  $keys[]='ext:'.strtolower((string)($r['source']??'')).'|'.strtolower($ext);
 }
 $merchant=strtolower(trim((string)($r['merchant']??'')));
 $model=offer_model_tokens($r);
 if($merchant!==''&&$model)$keys[]='model:'.$merchant.'|'.implode(',',$model);
 $tokens=offer_title_tokens($r);
 if(count($tokens)>=4){ $sorted=$tokens; sort($sorted); $keys[]='title:'.implode(' ',$sorted); }
 $prefix=preg_replace('/[^a-z0-9]+/','',substr(offer_norm_text((string)($r['original_title']??$r['title']??'')),0,70));
 if(strlen($prefix)>=24)$keys[]='prefix:'.$prefix;
 return $keys;
}
/* Collapse the same product across locales/languages/stores: exact
   image/external/model/title keys first, then token similarity for
   translated titles sharing a model code. First (best-ranked) row
   wins, except a row for the selected country replaces a global one
   in place so price/shipping shown are the local offer. Rows may
   carry '_raw' (DB row) for identity; it is stripped on return. */
function dedupe_product_rows(array $rows,string $ship=''):array{
 $kept=[];$meta=[];
 $localName=$ship!==''&&function_exists('locale_countries')?strtolower(locale_countries()[$ship][0]??$ship):'';
 $isLocal=function(array $r)use($ship,$localName):bool{
  if($ship==='')return false;
  $c=strtolower(trim((string)($r['country']??'')));
  return $c===strtolower($ship)||$c===$localName;
 };
 foreach($rows as $row){
  if(!is_array($row))continue;
  $raw=is_array($row['_raw']??null)?$row['_raw']:$row;
  $keys=offer_product_keys($raw);
  $tokens=offer_title_tokens($raw); $model=offer_model_tokens($raw);
  $merchant=strtolower(trim((string)($raw['merchant']??'')));
  $dupIdx=null;
  foreach($meta as $i=>$m){
   if((int)($raw['id']??0)>0&&(int)($raw['id']??0)===$m['id']){$dupIdx=$i;break;}
   if(array_intersect($keys,$m['keys'])){$dupIdx=$i;break;}
   $sharedModel=array_intersect($model,$m['model']);
   if(!$sharedModel&&($merchant===''||$merchant!==$m['merchant']))continue;
   // Same model code set + same leading brand token in another store
   // is the same product, even when the title language differs.
   if($sharedModel&&$model===$m['model']&&($tokens[0]??'')!==''&&($tokens[0]??'')===($m['tokens'][0]??'')){
    $union=array_unique(array_merge($tokens,$m['tokens']));
    if($union&&count(array_intersect($tokens,$m['tokens']))/count($union)>=0.25){$dupIdx=$i;break;}
   }
   $union=array_unique(array_merge($tokens,$m['tokens']));
   if(!$union)continue;
   $jaccard=count(array_intersect($tokens,$m['tokens']))/count($union);
   if($jaccard>=0.72){$dupIdx=$i;break;}
   if($sharedModel&&$merchant!==''&&$merchant===$m['merchant']&&$jaccard>=0.45){
    $sameCur=strtoupper((string)($raw['currency']??''))===strtoupper((string)($m['currency']??''));
    $p1=(float)($raw['price']??0);$p2=(float)($m['price']??0);
    if(!$sameCur||$p1<=0||$p2<=0||abs($p1-$p2)/max($p1,$p2)<=0.35){$dupIdx=$i;break;}
   }
  }
  $clean=$row; unset($clean['_raw']);
  if($dupIdx===null){
   $kept[]=$clean;
   $meta[]=['id'=>(int)($raw['id']??0),'keys'=>$keys,'tokens'=>$tokens,'model'=>$model,
    'merchant'=>$merchant,'price'=>$raw['price']??null,'currency'=>$raw['currency']??'',
    'local'=>$isLocal($raw)];
  }elseif($isLocal($raw)&&!$meta[$dupIdx]['local']){
   $kept[$dupIdx]=$clean;
   $meta[$dupIdx]=['id'=>(int)($raw['id']??0),'keys'=>array_values(array_unique(array_merge($meta[$dupIdx]['keys'],$keys))),
    'tokens'=>$tokens,'model'=>$model,'merchant'=>$merchant,'price'=>$raw['price']??null,
    'currency'=>$raw['currency']??'','local'=>true];
  }
 }
 return $kept;
}
/* Variety guard for visual results: at most $cap per merchant in the
   head of the list; overflow keeps its rank after the capped pass. */
function cap_merchant_rows(array $rows,int $cap=6):array{
 $head=[];$tail=[];$per=[];
 foreach($rows as $r){
  $m=strtolower(trim((string)($r['merchant']??'')));
  if($m!==''&&($per[$m]??0)>=$cap){$tail[]=$r;continue;}
  $per[$m]=($per[$m]??0)+1;$head[]=$r;
 }
 return array_merge($head,$tail);
}
/* Showcase (hot/recommended/more/home rows) is big platforms only
   (Pietro 2026-12-21): small/generic stores stay in explicit search
   and on their store page, never in the showcase. */
function showcase_big_merchant(array $r):bool{
  if(offer_is_src_store($r))return true;
  $m=strtolower((string)($r['merchant']??''));
  foreach(['aliexpress','amazon','shopee','shein','geekbuying','joom','spartoo','acer','g-star','gstar','chicme','kenwood','brinox','nadula','sunsky','banggood','dhgate','decathlon','nike','adidas','samsung','dyson','sephora','lenovo','mobly','terabyte','pcyes','shopinfo','gazin','angeloni','dyson','magalu','magazine luiza','casas bahia','americanas','walmart','allegro','mercado livre','mercadolivre','mercado libre','yesstyle','on running','lg ','lg-'] as $k)if(str_contains($m,$k))return true;
  return false;
}
function showcase_ok(array $r,?string $slug=null):bool{return palv_memo('showcase',($slug??'').'|'.palv_row_key($r,['type','image','images','title','price','old_price','category','specs','currency','availability']),fn()=>showcase_ok_uncached($r,$slug));}
function showcase_ok_uncached(array $r,?string $slug=null):bool{
  if(($r['fulfillment']??'affiliate')==='dropship')return !offer_is_out_of_stock($r);
  if(($r['type']??'product')!=='product')return true;
  if(offer_is_out_of_stock($r))return false;
  if(!valid_image_url($r['image']??'')){ $g=is_array($r['images']??null)?$r['images']:json_decode((string)($r['images']??''),true); $ok=false; if(is_array($g))foreach($g as $u)if(valid_image_url($u)){$ok=true;break;} if(!$ok)return false; }
  if(!quality_ok((string)($r['title']??''),$r['price']??null,$r['old_price']??null))return false;
  // Toner/ink leaks through translated feeds where the title hides it
  // but the category says it: check both, in the feed languages.
  $hay=strtolower((string)($r['title']??'').' '.(string)($r['category']??'').' '.substr((string)($r['description']??''),0,300));
  if(preg_match('/toner|cartridge|ink cartridge|atrament|náplň|napln|tlačiar|tlaciar|druckerpatrone|cartouche d.encre|cartucho de tinta|tinta para impresora|tonerová|kazeta|laserjet|kompatibiln|\\bcf\\d{3}[a-z]?\\b|\\bce\\d{3}[a-z]?\\b/u',$hay))return false;
  if(is_commercial_offer($r))return false;
  $usd=price_usd_approx($r['price']??0,$r['currency']??'USD');
  if($usd<12)return false;
  $inferred=inferred_showcase_category($r);
  if($slug!==null&&$slug!==''&&$inferred!==$slug){
    // Feed categories are noisy; title inference wins. Only a clearly
    // matching feed category can rescue a generic title.
    $cat=strtolower((string)($r['category']??''));
    $catOk=match($slug){
      'audio'=>preg_match('/audio|headphone|earphone/',$cat),
      'watches'=>preg_match('/watch/',$cat),
      'gaming'=>preg_match('/gaming|game/',$cat),
      'beauty'=>preg_match('/beauty|cosmetic|health/',$cat),
      'sports'=>preg_match('/sport|outdoor|shoes/',$cat),
      'cameras-drones'=>preg_match('/camera|drone/',$cat),
      'home'=>preg_match('/home appliance|kitchen|home & garden/',$cat),
      'electronics'=>preg_match('/electronic|computer|phone/',$cat),
      'tools'=>preg_match('/tool|ferramenta|hardware/',$cat),
      default=>false,
    };
    if(!$catOk)return false;
  }
  if(offer_subcategory($r)==='wig'&&$usd>120)return false;
  return $usd<=category_price_cap($slug?:$inferred);
}
function store_discount_percent(array $r):int{
  $price=(float)($r['price']??0);$old=plausible_old($price,$r['old_price']??null);
  return ($price>0&&$old)?(int)round(100-$price/$old*100):0;
}
function hot_where_sql(string $p=''):string{
  $terms=array_map(fn($w)=>"instr(lower({$p}title),'".str_replace("'","''",$w)."')=0",junk_terms());
  $commercial=array_map(fn($w)=>"instr(lower({$p}title||' '||COALESCE({$p}category,'')),'".str_replace("'","''",$w)."')=0",commercial_terms());
  // SQL is only the coarse gate (currency-aware caps and category fit
  // are applied in PHP by showcase_ok before anything is displayed).
  return availability_where_sql($p)." AND {$p}image LIKE 'https://%' AND {$p}price>=15 AND {$p}price<=15000 AND ({$p}old_price IS NULL OR {$p}old_price<=3*{$p}price) AND ".implode(' AND ',$terms)." AND ".implode(' AND ',$commercial);
}
function plausible_old($price,$old){return ($price&&$old&&$old>$price&&$old<=3*$price)?$old:null;}


function stream_feed_rows(string $url,int $maxScan=20000):array{
  // Admitad exports can be tens of MB (Google Atom <entry> or YML <offer>);
  // stream node by node and stop early instead of loading the whole file.
  $rows=[];libxml_use_internal_errors(true);
  $resp=palv_safe_http_fetch($url,['User-Agent: Mozilla/5.0','Accept: application/xml,text/xml'],60,67108864);
  if($resp===null||$resp['status']>=400)return[];
  $xmlBody=$resp['body'];
  if(str_starts_with($xmlBody,"\x1f\x8b")){$xmlBody=palv_gzdecode_limited($xmlBody,67108864);if($xmlBody===null)return[];}
  if(preg_match('/<!DOCTYPE[^>]*\[|<!ENTITY/i',substr($xmlBody,0,65536)))return[];
  $reader=new XMLReader();if(!@$reader->XML($xmlBody,null,LIBXML_NONET|LIBXML_NOENT|LIBXML_COMPACT))return[];
  $scanned=0;$cur=null;$depth=0;$field=null;
  while(@$reader->read()){
    if($cur===null){
      if($reader->nodeType===XMLReader::ELEMENT&&in_array($reader->localName,['entry','offer','item','product'],true)){
        $cur=[];$depth=$reader->depth;
        if($reader->hasAttributes){while($reader->moveToNextAttribute())$cur[$reader->localName]=$reader->value;$reader->moveToElement();}
      }
      continue;
    }
    if($reader->nodeType===XMLReader::ELEMENT&&$reader->depth>$depth){
      // Direct children are fields; deeper nodes only when they carry
      // a signal a shallow read dropped: YML <param name="rating">,
      // <videos><video>..</video></videos>, media:content url=..mp4.
      $nm=$reader->localName;$attrs=[];
      if($reader->hasAttributes){while($reader->moveToNextAttribute())$attrs[strtolower($reader->localName)]=$reader->value;$reader->moveToElement();}
      if($nm==='param'&&!empty($attrs['name']))$nm='param_'.preg_replace('/[^a-z0-9]+/i','_',trim($attrs['name']));
      $signal=preg_match('/video|mp4|media|content|rating|stars?|orders|sold|sales|volume|evaluate/i',$nm);
      if($reader->depth===$depth+1||$signal){
        $field=$nm;
        $attrVal=$attrs['url']??$attrs['src']??'';
        if($attrVal!==''&&preg_match('/video|content|media/i',$nm)){
          if(isset($cur[$field])&&$cur[$field]!==$attrVal){if(!is_array($cur[$field]))$cur[$field]=[$cur[$field]];$cur[$field][]=$attrVal;}
          elseif(!isset($cur[$field]))$cur[$field]=$attrVal;
        }
        if($reader->isEmptyElement)$field=null;
      }
      continue;
    }
    if($field!==null&&in_array($reader->nodeType,[XMLReader::TEXT,XMLReader::CDATA],true)){
      $val=mb_substr(trim($reader->value),0,8000);
      if(isset($cur[$field])&&$cur[$field]!==$val){if(!is_array($cur[$field]))$cur[$field]=[$cur[$field]];$cur[$field][]=$val;}
      else $cur[$field]=$val;
      continue;
    }
    if($reader->nodeType===XMLReader::END_ELEMENT&&$reader->depth===$depth){
      $rows[]=$cur;$cur=null;$field=null;$scanned++;
      if($scanned>=$maxScan)break;
    }
  }
  $reader->close();libxml_clear_errors();
  return $rows;
}
function admitad_title_ok(string $title):bool{
  $t=strtolower($title);
  // Alibaba-style B2B / stale / regulated listings never enter the catalog.
  foreach(['wholesale','dropship','dropshipping','bulk lot','minimum order','moq','customized','customised','custom make','custom logo','private label','dermal filler','hyaluronic','injectable','syringe','medical device','dental','industrial','factory direct','foreign trade','oem','odm','laser pointer','dermal','2018 ','2019 ','2020 ','2021 ','2022 '] as $w)
    if(str_contains($t,$w))return false;
  if(preg_match('/\bcustom\b/',$t))return false;
  return true;
}
function import_admitad():array{
  // ADMITAD_FEED_URLS: Merchant|https://export... ; Merchant2|https://...
  // Feed links carry the account code, so they live only in server .env.
  $raw=getenv('ADMITAD_FEED_URLS')?:'';
  if($raw==='')return['admitad','skipped: ADMITAD_FEED_URLS not set',0];
  $n=0;$feeds=0;$per=[];$seen=[];
  foreach(preg_split('/[;\n]+/',$raw)?:[] as $entry){
    $entry=trim($entry);if($entry==='')continue;
    $merchant='Admitad store';$url=$entry;
    if(str_contains($entry,'|')){[$merchant,$url]=array_map('trim',explode('|',$entry,2));}
    // Merchant@CC marks a locale feed: display name stays clean, offers
    // carry that country so foreign-language rows only showcase there.
    $feedCountry=null;$merchantKey=$merchant;
    if(str_contains($merchant,'@')){[$merchant,$feedCountry]=array_map('trim',explode('@',$merchant,2));$feedCountry=strtoupper($feedCountry);}
    // Alibaba removed 2026-12-21 (broken catalog): its feeds stay in
    // the server .env untouched but out of rotation, never fetched.
    if(preg_match('/alibaba/i',$merchant))continue;
    if(!str_starts_with($url,'https://'))continue;
    $rows=stream_feed_rows($url);
    if(!$rows){$body=fetch_url($url);$rows=$body===null?[]:parse_feed($body);}
    if(!$rows){$per[$merchantKey]=($per[$merchantKey]??0);continue;}
    $feeds++;$cnt=0;
    // Quality first: real discount, photo and description decide
    // who fills the raised cap, not feed order. Cheap precomputed
    // score only (normalize in a comparator OOM-killed the worker).
    $scored=[];
    foreach($rows as $row){
      $price=parse_money_value($row['price']??$row['sale_price']??null);
      $old=parse_money_value($row['oldprice']??$row['old_price']??$row['original_price']??null);
      $sc=0.0;
      if($old&&$price&&$old>$price)$sc+=min(60,($old-$price)/$old*100);
      $img=$row['picture']??$row['image_url']??$row['image']??''; if(is_array($img))$img=$img[0]??''; $img=(string)$img;
      if(str_starts_with($img,'https://'))$sc+=10;
      $desc=$row['description']??''; $sc+=min(10,mb_strlen(is_string($desc)?$desc:'')/200);
      if(!empty($row['param_rating'])||!empty($row['rating']))$sc+=5;
      $scored[]=[$sc,$row];
    }
    usort($scored,fn($a,$b)=>$b[0]<=>$a[0]);
    $rows=array_map(fn($x)=>$x[1],array_slice($scored,0,8000));
    unset($scored);
    foreach($rows as $row){
      // Cap per store across all its feeds (parts/ranges), not per feed.
      // Locale feeds cap per country so each market keeps its own stock.
      if($cnt>=2000||($per[$merchantKey]??0)+$cnt>=4000)break;
      $availState=extract_availability($row);
      if($availState!==null&&in_array($availState,['out_of_stock','discontinued'],true)){
        // Demote the stored row; skipping would leave it in stock
        // forever. Thin refresh must not erase its detail/history.
        $o0=normalize($row,'admitad');$o0['merchant']=$merchant;
        $o0['external_id']=$merchantKey.':'.($o0['external_id']?:md5($o0['title'].$o0['url']));
        // Only demote an existing row: inserting every out-of-stock
        // feed row bloated the catalog with never-showcased history.
        mark_offer_availability('admitad',(string)$o0['external_id'],$availState);
        continue;
      }
      $o=normalize($row,'admitad');$o['merchant']=$merchant;
      if(in_array(strtolower(trim((string)$o['brand'])),['not specified','unknown','none','null',''],true))$o['brand']=$merchant;
      if(in_array(strtolower(trim((string)$o['title'])),['','none','untitled','null'],true))continue;
      if($feedCountry)$o['country']=$feedCountry;
      if(in_array($merchant,['Repjegy','Travelking'],true)){$o['type']='service';$o['category']='Travel';}
      // Several feeds ship category as a bare id/hash, a useless "general",
      // or a raw multi-path string; never display that.
      $catMap=['ChicMe'=>'Fashion','Justfashionnow'=>'Fashion','Noracora'=>'Fashion','Stylewe'=>'Fashion',
          'Geekbuying'=>'Consumer Electronics','Sunsky'=>'Consumer Electronics','Italojewerly'=>'Jewelry',
          'Woodestic'=>'Home & Garden','Glasseslit'=>'Fashion','Allegra K'=>'Fashion','Symbol fashion'=>'Fashion',
          'Gshopper'=>'Consumer Electronics','Harfington'=>'Home & Garden','American Eagle'=>'Fashion',
          'Budynok ihrashok'=>'Toys','iCases'=>'Consumer Electronics','Intertop'=>'Fashion',
          'Doctorslon'=>'Beauty & Health','Rulez'=>'Consumer Electronics','Huawei'=>'Consumer Electronics',
          'Nazih'=>'Beauty & Health','Kenwood'=>'Home Appliances','Diesel'=>'Fashion',
          'Acer'=>'Consumer Electronics','Colorway'=>'Consumer Electronics','Gamesporium'=>'Gaming',
          'Spartoo'=>'Fashion','Nadula'=>'Beauty & Health','G-Star Raw'=>'Fashion'];
      if(preg_match('/^[a-f0-9]{8,}$|^\d+$/i',trim((string)$o['category']))
        ||(isset($catMap[$merchant])&&(trim((string)$o['category'])==='general'
          ||in_array($merchant,['Nadula','G-Star Raw'],true)))){
        $o['category']=$catMap[$merchant]??'general';
      }
      $o['external_id']=$merchantKey.':'.($o['external_id']?:md5($o['title'].$o['url']));
      if($o['url']==='#'||!str_starts_with((string)$o['url'],'https://'))continue;
      if(!str_starts_with((string)$o['image'],'https://'))continue;
      if(!admitad_title_ok((string)$o['title']))continue;
      // Currency-aware bounds so BRL/EUR feeds are judged like USD ones.
      $usd=price_usd_approx($o['price']??0,$o['currency']??'USD');
      $oldUsd=isset($o['old_price'])&&$o['old_price']!==null?price_usd_approx($o['old_price'],$o['currency']??'USD'):null;
      if(!quality_ok((string)$o['title'],$usd,$oldUsd))continue;
      if($usd>2200)continue;
      if(function_exists('is_commercial_offer')&&is_commercial_offer($o))continue;
      if(preg_match('/aliexpress|alibaba/i',$merchant)){
        $st=db()->prepare("SELECT id FROM offers WHERE source='aliexpress' AND lower(title)=lower(?) LIMIT 1");
        $st->execute([$o['title']]);if($st->fetch())continue;
      }
      // Same store+country, exact title+price = variant/language duplicate.
      $dupKey=$merchantKey.'|'.strtolower(trim((string)$o['title'])).'|'.(string)$o['price'].'|'.strtoupper((string)$o['currency']);
      if(isset($seen[$dupKey]))continue;
      $seen[$dupKey]=true;
      upsert_offer($o);$n++;$cnt++;
    }
    $per[$merchantKey]=($per[$merchantKey]??0)+$cnt;
  }
  $detail=[];foreach($per as $k=>$v)$detail[]=$k.'='.$v;
  return['admitad','ok feeds='.$feeds.' '.implode(' ',$detail),$n];
}
function import_awin():array{
  $list=getenv('AWIN_FEED_LIST_URL')?:'';
  if($list==='')return import_generic('awin','AWIN_FEED_URL');
  $body=fetch_url($list); if($body===null)return['awin','feed list fetch failed',0];
  $rows=parse_feed($body);
  // Only joined advertiser programs earn commission; unjoined feeds
  // stay out. One feed per advertiser (largest, Google format first
  // for richer fields), YesStyle only its Brazil All feed.
  $best=[];
  foreach($rows as $r){
    $status=strtolower(trim((string)($r['Membership Status']??'')));
    if($status===''||$status==='not joined')continue;
    $name=trim((string)($r['Advertiser Name']??''));
    if($name===''||preg_match('/plan b rentals/i',$name))continue; // travel service, not products
    if(preg_match('/yesstyle/i',$name)&&stripos((string)($r['Feed Name']??''),'Brazil All')===false)continue;
    /* One feed per advertiser+country+language, not per advertiser:
       ALLPOWERS/100percentpure publish a real feed per market and
       picking only the largest threw the other country variants
       (and their exact currency/shipping) away. A trailing country
       code in the feed name ("Default 2026 AT") is the market when
       Primary Region disagrees. */
    $region=strtoupper(trim((string)($r['Primary Region']??'')));
    if(preg_match('/\b([A-Z]{2})\s*$/',trim((string)($r['Feed Name']??'')),$fm)
       &&in_array($fm[1],['DE','AT','CH','GB','US','CA','AU','ES','IT','FR','NL','BE','PL','PT','IE','NZ','JP','BR'],true))$region=$fm[1];
    $r['_region']=$region;
    $key=$name.'|'.$region.'|'.trim((string)($r['Language']??''));
    $score=(int)($r['No of products']??0)+((($r['Datafeed Format']??'')==='Google')?100000:0);
    if(!isset($best[$key])||$score>$best[$key]['_score']){$r['_score']=$score;$best[$key]=$r;}
  }
  $regionsPerName=[];
  foreach($best as $r)$regionsPerName[trim((string)$r['Advertiser Name'])][$r['_region']]=1;
  $n=0;$feeds=0;$per=[];
  foreach($best as $r){
    $name=trim((string)($r['Advertiser Name']??''));
    $url=$r['URL']??'';if(!is_string($url)||!str_starts_with($url,'https://'))continue;
    $b=fetch_url($url);if($b===null)continue;$feeds++;
    $region=$r['_region']??strtoupper(trim((string)($r['Primary Region']??'')));
    $country=preg_match('/yesstyle|kaspersky/i',$name)?'BR':(preg_match('/^[A-Z]{2}$/',$region)&&$region!=='BU'?$region:'global');
    /* A EUR feed listed under region US (ALLPOWERS datafeed_eu_en_eur)
       is not a US variant: exact country/currency or global, never
       a mismatched pair. */
    if($country==='US'&&preg_match('/eur/i',(string)($r['Feed Name']??'')))$country='global';
    /* Multi-market advertisers get the country in the external_id
       so variants coexist; existing single-feed rows for that exact
       country are migrated in place below, never duplicated. */
    $multi=count($regionsPerName[$name]??[])>1;
    $extPrefix=$name.($multi?'@'.$country:'').':';
    $perKey=$name.($multi?'@'.$country:'');
    $cap=preg_match('/yesstyle/i',$name)?6000:2000;
    $scored=[];
    foreach(parse_feed($b) as $row){
      $o=normalize($row,'awin');
      if(($o['specs']['Adult']??'')==='yes')continue; // +18 stays out
      if(in_array($o['availability']??'unknown',['out_of_stock','discontinued'],true)){
        $o['merchant']=$name;$o['country']=$country;
        $o['external_id']=$extPrefix.($o['external_id']?:md5($o['title'].$o['url']));
        if(!mark_offer_availability('awin',(string)$o['external_id'],(string)$o['availability'])&&$multi)
          mark_offer_availability('awin',$name.':'.substr((string)$o['external_id'],strlen($extPrefix)),(string)$o['availability']);
        $per[$perKey.' (out_of_stock)']=($per[$perKey.' (out_of_stock)']??0)+1;
        continue;
      }
      $usd=price_usd_approx($o['price']??0,$o['currency']??'USD');
      $oldUsd=isset($o['old_price'])&&$o['old_price']!==null?price_usd_approx($o['old_price'],$o['currency']??'USD'):null;
      if(!str_starts_with((string)$o['url'],'https://')||!str_starts_with((string)$o['image'],'https://'))continue;
      if(!quality_ok((string)$o['title'],$usd,$oldUsd)||$usd>2200)continue;
      if(function_exists('is_commercial_offer')&&is_commercial_offer($o))continue;
      $sc=0.0;if($oldUsd&&$usd&&$oldUsd>$usd)$sc+=min(60,($oldUsd-$usd)/$oldUsd*100);
      if(!empty($o['specs']['EAN']))$sc+=10;
      $sc+=min(10,mb_strlen((string)$o['description'])/200);
      $scored[]=[$sc,$o];
    }
    usort($scored,fn($a,$b)=>$b[0]<=>$a[0]);
    $seen=[];$cnt=0;
    foreach($scored as [, $o]){
      if($cnt>=$cap)break;
      $k=strtolower(trim((string)$o['title'])).'|'.$o['price'].'|'.strtoupper((string)$o['currency']);
      if(isset($seen[$k]))continue;$seen[$k]=1;
      $o['merchant']=$name;$o['country']=$country;
      $feedId=(string)($o['external_id']?:md5($o['title'].$o['url']));
      $o['external_id']=$extPrefix.$feedId;
      if($multi){try{db()->prepare("UPDATE offers SET external_id=? WHERE source='awin' AND external_id=? AND country=?")
        ->execute([$o['external_id'],$name.':'.$feedId,$country]);}catch(Throwable $e){}}
      if(trim((string)$o['brand'])==='')$o['brand']=$name;
      upsert_offer($o);$n++;$cnt++;
    }
    $per[$perKey]=$cnt;
  }
  $advNames=[];foreach($best as $r)$advNames[trim((string)$r['Advertiser Name'])]=1;
  return['awin','ok feeds='.$feeds.' joined_advertisers='.count($advNames).' market_feeds='.count($best).' '.json_encode($per),$n];
}
function aliexpress_raw(string $method,array $extra=[],int $timeout=25):?string{
  // Advanced API approved 2026-12-20. The gateway bans bursts
  // (ApiCallLimit, 1s), so every call is spaced and retried once.
  static $last=0.0;
  $key=getenv('ALIEXPRESS_APP_KEY')?:'567020';$secret=getenv('ALIEXPRESS_APP_SECRET')?:'';
  for($try=0;$try<2;$try++){
    $wait=1.15-(microtime(true)-$last); if($wait>0)usleep((int)($wait*1000000));
    $params=array_merge(['app_key'=>$key,'method'=>$method,'timestamp'=>gmdate('Y-m-d H:i:s'),'sign_method'=>'hmac-sha256','format'=>'json','v'=>'2.0','tracking_id'=>getenv('ALIEXPRESS_TRACKING_ID')?:'default','target_currency'=>'USD','target_language'=>'EN','ship_to_country'=>'US','page_no'=>'1','page_size'=>'50','sort'=>'LAST_VOLUME_DESC'],$extra);
    ksort($params);$base='';foreach($params as $k=>$v)$base.=$k.$v;
    $params['sign']=strtoupper(hash_hmac('sha256',$base,$secret));
    $body=fetch_url('https://api-sg.aliexpress.com/sync?'.http_build_query($params),[],$timeout);
    $last=microtime(true);
    if($body===null||!str_contains($body,'ApiCallLimit'))return $body;
    sleep(2);
  }
  return $body??null;
}
function aliexpress_query(string $method,array $extra=[],int $timeout=25):array{
  $body=aliexpress_raw($method,$extra,$timeout);
  if($body===null)return[[],'fetch failed'];
  $j=json_decode($body,true);$items=[];
  $walk=function($x)use(&$walk,&$items){if(!is_array($x))return;if(isset($x['product_id'])||isset($x['product_title'])){$items[]=$x;return;}foreach($x as $v)$walk($v);};$walk($j);
  return[$items,$items?'ok':'api returned 0: '.substr($body,0,180)];
}
function ali_video(array $it):string{return feed_video_url($it);}
function ali_images(array $it):array{
  $imgs=[];
  if(!empty($it['product_main_image_url']))$imgs[]=(string)$it['product_main_image_url'];
  $small=$it['product_small_image_urls']??null;
  if(is_array($small)){foreach(($small['string']??$small) as $u)if(is_string($u))$imgs[]=$u;}
  elseif(is_string($small)&&$small!=='')$imgs[]=$small;
  return array_values(array_unique(array_filter($imgs,fn($u)=>str_starts_with($u,'https://'))));
}
function ali_specs(array $it):array{
  // evaluate_rate = store positive-feedback %, lastest_volume =
  // recent orders; canonical_signal_specs also catches the alternate
  // field names other AliExpress endpoints use, without inventing.
  $s=canonical_signal_specs($it);
  if(!empty($it['first_level_category_name']))$s['Category']=(string)$it['first_level_category_name'];
  if(!empty($it['second_level_category_name']))$s['Subcategory']=(string)$it['second_level_category_name'];
  if(!empty($it['shop_id']))$s['AliExpress shop ID']=(string)$it['shop_id'];
  if(!empty($it['shop_name']))$s['Seller store']=(string)$it['shop_name'];
  if(!empty($it['discount']))$s['Discount']=(string)$it['discount'];
  if(!empty($it['sku_id']))$s['SKU ID']=(string)$it['sku_id'];
  if(!empty($it['target_app_sale_price'])&&!empty($it['target_app_sale_price_currency']))
    $s['App price']=$it['target_app_sale_price_currency'].' '.$it['target_app_sale_price'];
  return $s;
}
function ali_shipping_spec(array $it):?string{
  // Real freight from the Advanced API only; null when the gateway
  // returns no fee/days (never invent a shipping cost or deadline).
  if(empty($it['product_id'])||empty($it['sku_id'])||!isset($it['target_sale_price']))return null;
  $body=aliexpress_raw('aliexpress.affiliate.product.shipping.get',
    ['product_id'=>(string)$it['product_id'],'sku_id'=>(string)$it['sku_id'],
     'target_sale_price'=>(string)$it['target_sale_price'],'tax_rate'=>(string)($it['tax_rate']??'0'),
     'ship_to_country'=>'BR','target_currency'=>(string)($it['target_sale_price_currency']??'USD'),
     'target_language'=>'EN'],15);
  $j=$body?json_decode($body,true):null; if(!is_array($j)||isset($j['error_response']))return null;
  $fee=null;$days=null;$cur='';
  $walk=function($x)use(&$walk,&$fee,&$days,&$cur){ if(!is_array($x))return;
    foreach($x as $k=>$v){ $key=strtolower((string)$k);
      if(!is_array($v)){
        if($fee===null&&preg_match('/shipping.*(fee|cost|price)|freight.*(fee|cost|price)/',$key)&&is_numeric($v))$fee=(float)$v;
        if(preg_match('/currency/',$key)&&is_string($v)&&strlen($v)===3)$cur=$v;
        if($days===null&&preg_match('/delivery.*days|days.*delivery|estimated.*days/',$key)&&is_numeric($v))$days=(int)$v;
      } else $walk($v); } };
  $walk($j);
  if($fee===null&&$days===null)return null;
  $parts=[]; if($fee!==null)$parts[]=($fee<=0?'Free shipping to BR':'Shipping to BR: '.($cur?:'USD').' '.number_format($fee,2));
  if($days!==null&&$days>0)$parts[]='est. '.$days.' days';
  return $parts?implode(', ',$parts):null;
}
function import_aliexpress():array{
  $secret=getenv('ALIEXPRESS_APP_SECRET')?:'';
  if($secret==='')return import_generic('aliexpress','ALIEXPRESS_FEED_URL');
  // Advanced API (approved 2026-12-20): hotproduct pages plus
  // keyword product.query, deduped by product_id.
  $items=[];$seen=[];
  $add=function($found)use(&$items,&$seen){foreach($found as $it){$id=(string)($it['product_id']??'');if($id===''||isset($seen[$id]))continue;$seen[$id]=1;$items[]=$it;}};
  $hot=0;
  for($page=1;$page<=10;$page++){
    [$found,$msg]=aliexpress_query('aliexpress.affiliate.hotproduct.query',['page_no'=>(string)$page]);
    if(!$found)break; $hot+=count($found); $add($found);
  }
  foreach(['laptop','smartphone','wireless earbuds','headphones','smart watch','electric bike','gaming headset','gaming keyboard','gaming chair','handheld console','tablet','camera','drone','robot vacuum','mini pc','perfume','skincare serum','makeup','hair dryer','sneakers','dumbbell set','yoga mat','camping tent','fishing rod','massage gun','electric scooter','air fryer','coffee maker','bluetooth speaker','monitor','mechanical keyboard','backpack','sunglasses','electric toothbrush','hair straightener','projector','power bank','bluetooth speaker','smart home','led strip','car accessories','fishing reel','tent','hiking boots','winter jacket','dress','handbag','jewelry','toy drone','rc car','board game','kitchen gadgets','water bottle','yoga pants','running shoes','cycling gloves','pet supplies','baby stroller','office chair','desk lamp','air purifier','humidifier','massage chair','treadmill','rowing machine'] as $kw){
    for($pg=1;$pg<=2;$pg++){[$found]=aliexpress_query('aliexpress.affiliate.product.query',['keywords'=>$kw,'page_size'=>'50','page_no'=>(string)$pg]);$add($found);if(!$found)break;}
  }
  $msg='ok advanced hot='.$hot.' total='.count($items);
  // Freight for the highest-volume items only (one call each).
  $byVol=$items; usort($byVol,fn($a,$b)=>((int)($b['lastest_volume']??0))<=>((int)($a['lastest_volume']??0)));
  $shipOk=0;
  foreach(array_slice($byVol,0,15) as $cand){
    $spec=ali_shipping_spec($cand);
    if($spec!==null){$shipOk++;
      foreach($items as $i=>$it)if((string)($it['product_id']??'')===(string)$cand['product_id'])$items[$i]['_shipping_spec']=$spec;}
  }
  $msg.=' shipping='.$shipOk.'/15';
  $n=0;foreach($items as $it){
    $price=$it['target_sale_price']??$it['sale_price']??$it['target_original_price']??null;
    $old=$it['target_original_price']??$it['original_price']??null;
    $priceF=$price!==null?(float)preg_replace('/[^0-9.]/','',(string)$price):null;
    $oldF=$old!==null?(float)preg_replace('/[^0-9.]/','',(string)$old):null; if(!quality_ok(trim((string)($it['product_title']??'')),$priceF,$oldF))continue;
    upsert_offer(['source'=>'aliexpress','external_id'=>(string)($it['product_id']??md5(json_encode($it))),'type'=>'product','title'=>trim((string)($it['product_title']??'AliExpress hot deal')),'brand'=>'','category'=>(string)($it['first_level_category_name']??'hot deals'),'price'=>$priceF,'currency'=>'USD','old_price'=>$oldF,'image'=>(string)($it['product_main_image_url']??'/fallback.svg'),'images'=>ali_images($it),'video'=>ali_video($it),'specs'=>array_merge(ali_specs($it),!empty($it['_shipping_spec'])?['Shipping'=>$it['_shipping_spec']]:[]),'description'=>(string)($it['product_description']??$it['description']??''),'url'=>(string)($it['promotion_link']??$it['product_detail_url']??'#'),'merchant'=>'AliExpress','country'=>'global','availability'=>'in_stock','demo'=>0]);$n++;
  }
  return['aliexpress',$n?$msg:$msg,$n];
}

/* Localized AliExpress catalog for kept Merchant countries that
   require delivery costs: real local price/currency/language from
   the Advanced API, country-tagged so it only showcases there.
   Shipping fees are fetched separately per product for Merchant. */
function import_aliexpress_localized():array{
  $secret=getenv('ALIEXPRESS_APP_SECRET')?:'';if($secret==='')return['aliexpress-local','skipped: no secret',0];
  $markets=[['BR','BRL','PT'],['GB','GBP','EN'],['DE','EUR','DE'],['FR','EUR','FR'],['ES','EUR','ES'],['IT','EUR','IT'],['PL','PLN','PL'],['NL','EUR','NL'],['AU','AUD','EN'],['CA','CAD','EN'],['JP','JPY','JA'],['IN','INR','EN'],['PT','EUR','PT'],['BE','EUR','NL'],['AT','EUR','DE'],['CH','CHF','DE'],['IE','EUR','EN'],['NZ','NZD','EN']];
  $kws=['wireless earbuds','smartwatch','laptop','smartphone','robot vacuum','air fryer','gaming headset','handheld console','perfume','sneakers','electric toothbrush','projector','camera','drone','coffee maker','bluetooth speaker','massage gun','electric scooter','backpack','sunglasses'];
  $n=0;$per=[];
  foreach($markets as [$country,$currency,$lang]){
    $seen=[];$cnt=0;
    foreach($kws as $kw){
      [$found]=aliexpress_query('aliexpress.affiliate.product.query',['keywords'=>$kw,'page_size'=>'50','ship_to_country'=>$country,'target_currency'=>$currency,'target_language'=>$lang]);
      foreach($found as $it){
        $id=(string)($it['product_id']??'');if($id===''||isset($seen[$id]))continue;$seen[$id]=1;
        $price=$it['target_sale_price']??$it['sale_price']??null;
        $old=$it['target_original_price']??$it['original_price']??null;
        $priceF=$price!==null?(float)preg_replace('/[^0-9.]/','',(string)$price):null;
        $oldF=$old!==null?(float)preg_replace('/[^0-9.]/','',(string)$old):null;
        $usd=price_usd_approx($priceF??0,$currency);
        $oldUsd=$oldF!==null?price_usd_approx($oldF,$currency):null;
        if(!quality_ok(trim((string)($it['product_title']??'')),$usd,$oldUsd))continue;
        upsert_offer(['source'=>'aliexpress','external_id'=>$id.'-'.$country,'type'=>'product','title'=>trim((string)($it['product_title']??'AliExpress deal')),'brand'=>'','category'=>(string)($it['first_level_category_name']??'hot deals'),'price'=>$priceF,'currency'=>$currency,'old_price'=>$oldF,'image'=>(string)($it['product_main_image_url']??'/fallback.svg'),'images'=>ali_images($it),'video'=>ali_video($it),'specs'=>ali_specs($it),'description'=>(string)($it['product_description']??''),'url'=>(string)($it['promotion_link']??$it['product_detail_url']??'#'),'merchant'=>'AliExpress','country'=>$country,'availability'=>'in_stock','demo'=>0]);
        $n++;$cnt++;
      }
    }
    $per[$country]=$cnt;
  }
  return['aliexpress-local','ok '.json_encode($per),$n];
}
function seed_hot_deals():void{
  $gyg='https://www.getyourguide.com';
  $deals=[
   ['getyourguide','696609','service','Rome: Colosseum, Forum & Palatine Hill Entry + Audioguide','tours',27.60,49,'GetYourGuide',$gyg.'/colosseum-l2619/rome-colosseum-forum-palatine-hill-entry-w-audio-guide-t696609/?partner_id=BUKPICP&cmp=palv','https://thumb.wikimedia.org/wikipedia/commons/thumb/d/de/Colosseo_2020.jpg/960px-Colosseo_2020.jpg'],
   ['getyourguide','889406','service','Eiffel Tower Ticket: Summit or 2nd Floor + Audioguide','tours',54.18,68,'GetYourGuide',$gyg.'/paris-l16/eiffel-tower-ticket-summit-or-2nd-floor-audioguide-t889406/?partner_id=BUKPICP&cmp=palv','https://thumb.wikimedia.org/wikipedia/commons/thumb/8/85/Tour_Eiffel_Wikimedia_Commons_%28cropped%29.jpg/960px-Tour_Eiffel_Wikimedia_Commons_%28cropped%29.jpg'],
   ['getyourguide','67792','service','Dubai: Desert Safari, Quad Bike, Camel Ride & Al Khayma Camp','tours',30.29,40,'GetYourGuide',$gyg.'/dubai-l173/from-dubai-private-6-hour-desert-safari-dubai-w-bbq-t67792/?partner_id=BUKPICP&cmp=palv','https://thumb.wikimedia.org/wikipedia/commons/thumb/9/9a/Dubai_Desert_Safari_Liwa.jpg/960px-Dubai_Desert_Safari_Liwa.jpg'],
   ['getyourguide','387428','service','Dubai: Premium Safari, Camel Ride & Al Khayma Camp','tours',69,92,'GetYourGuide',$gyg.'/dubai-l173/dubai-premium-safari-camel-ride-al-khayma-camp-3-buffets-t387428/?partner_id=BUKPICP&cmp=palv','https://thumb.wikimedia.org/wikipedia/en/thumb/c/c7/Burj_Khalifa_2021.jpg/960px-Burj_Khalifa_2021.jpg'],
   ['getyourguide','826498','service','Foz do Iguaçu: Guided Canoeing and Waterfalls Expedition','tours',50.45,null,'GetYourGuide',$gyg.'/foz-do-iguacu-l497/foz-do-iguacu-guided-canoeing-and-waterfalls-expedition-t826498/?partner_id=BUKPICP&cmp=palv','https://thumb.wikimedia.org/wikipedia/commons/thumb/4/48/00_1838_Iguazu_Falls_from_the_Brazilian_side.jpg/960px-00_1838_Iguazu_Falls_from_the_Brazilian_side.jpg'],
   ['getyourguide','582848','service','São Paulo: Join a football game with a local fan','tours',115.13,null,'GetYourGuide',$gyg.'/sao-paulo-l384/sao-paulo-fc-game-at-morumbi-stadium-t582848/?partner_id=BUKPICP&cmp=palv','https://upload.wikimedia.org/wikipedia/commons/b/b0/S%C3%A3o_Paulo_-_Morumbi_Stadium.jpg'],
   ['travelpayouts','aviasales-hot','service','Hot flight deals worldwide on Aviasales','flights',null,null,'Aviasales','https://www.aviasales.com/?marker=824591','https://thumb.wikimedia.org/wikipedia/commons/thumb/c/ca/Cessna_172S_Skyhawk_%E2%80%98G-JMKE%E2%80%99_%2845077563364%29.jpg/960px-Cessna_172S_Skyhawk_%E2%80%98G-JMKE%E2%80%99_%2845077563364%29.jpg'],
   ['travelpayouts','discovercars-hot','car','Car rental deals worldwide on DiscoverCars','cars',null,null,'DiscoverCars','https://www.discovercars.com/?a_aid=palves','https://thumb.wikimedia.org/wikipedia/commons/thumb/d/dc/Avis_car_rental_agency_at_Philadelphia_International_Airport.jpg/960px-Avis_car_rental_agency_at_Philadelphia_International_Airport.jpg'],
  ];
  foreach($deals as $d)upsert_offer(['source'=>$d[0],'external_id'=>$d[1],'type'=>$d[2],'title'=>$d[3],'category'=>$d[4],'price'=>$d[5],'old_price'=>$d[6],'merchant'=>$d[7],'url'=>$d[8],'image'=>$d[9],'currency'=>'USD','demo'=>0]);
  db()->exec("DELETE FROM offers WHERE demo=1 OR source='demo'");
}
function import_hot():array{seed_hot_deals();return['hot','ok',(int)db()->query("SELECT COUNT(*) FROM offers WHERE demo=0")->fetchColumn()];}
function import_catalog_varied():array{putenv('PALV_IMPORT_MODE=1');$subs=['wireless earbuds','headphones','bluetooth speaker','in-ear monitor','smartwatch','laptop','smartphone','tablet','monitor','mechanical keyboard','robot vacuum','air fryer','coffee maker','game controller','gaming headset','gaming keyboard','gaming mouse','gaming chair','handheld console','vr headset','perfume','skincare serum','makeup','hair dryer','electric toothbrush','sunscreen','sneakers','bicycle','dumbbell set','yoga mat','camping tent','fishing rod','massage gun','electric scooter','backpack','sunglasses','camera','drone','action camera'];foreach($subs as $s)realtime_search($s);putenv('PALV_IMPORT_MODE=0');return['catalog-varied','ok local catalog by store',count($subs)];}

/* IndexNow: notify Bing/Yandex/etc. about new/updated URLs after import.
   Key file is served by the Go frontend at /<key>.txt (public by design).
   Google does not use IndexNow; sitemap + Search Console cover Google. */
function indexnow_ping():array{
  $key='1522bb1512b43f7452a9767ca1588931';
  $urls=['https://palv.org/','https://palv.org/sitemap.xml'];
  try{foreach(db()->query("SELECT id,title FROM offers WHERE demo=0 ORDER BY updated_at DESC LIMIT 200") as $o)$urls[]='https://palv.org/offer/'.(int)$o['id'].'-'.slug($o['title']);}catch(Throwable $e){}
  $urls=array_values(array_unique($urls));
  $payload=json_encode(['host'=>'palv.org','key'=>$key,'keyLocation'=>'https://palv.org/'.$key.'.txt','urlList'=>$urls]);
  $ch=curl_init('https://api.indexnow.org/indexnow');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Content-Type: application/json; charset=utf-8']]);
  curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
  return['indexnow',($code===200||$code===202)?'ok':'http '.$code,count($urls)];
}
function lomadee_get(string $path):array{
 $key=getenv('LOMADEE_API_KEY')?:'';if($key==='')return[0,null];
 $ctx=stream_context_create(['http'=>['timeout'=>30,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"x-api-key: $key\r\nAccept: application/json\r\nUser-Agent: palv.org/1.0"]]);
 $body=@file_get_contents('https://api.lomadee.com.br'.$path,false,$ctx,0,8388608);$status=0;
 foreach($http_response_header??[] as $h)if(preg_match('#^HTTP/\S+ (\d+)#',$h,$m))$status=(int)$m[1];
 return[$status,$body?json_decode($body,true):null];
}
function lomadee_pick(array $a,array $keys){foreach($keys as $k)if(isset($a[$k])&&$a[$k]!==''&&$a[$k]!==null)return $a[$k];return null;}
function lomadee_short(string $org,string $url):?string{ // tracked lmdee.link under the affiliate account; deep-link by channel id 404s (channel inactive)
 $key=getenv('LOMADEE_API_KEY')?:'';if($key===''||$org==='')return null;
 $ctx=stream_context_create(['http'=>['method'=>'POST','timeout'=>30,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
  'header'=>"x-api-key: $key\r\nContent-Type: application/json\r\nUser-Agent: palv.org/1.0",
  'content'=>json_encode(['organizationId'=>$org,'type'=>'Custom','url'=>$url])]]);
 $body=@file_get_contents('https://api.lomadee.com.br/affiliate/shortener/url',false,$ctx,0,8388608);
 $j=$body?json_decode($body,true):null;
 $u=is_array($j)?($j[0]['shortUrls'][0]??null):null;
 return is_string($u)&&str_starts_with($u,'https://')?$u:null;}
function import_lomadee():array{
 if(!(getenv('LOMADEE_API_KEY')?:''))return['lomadee','skipped: LOMADEE_API_KEY not set',0];
 // Brand id -> name for merchant label.
 $brands=[];for($p=1;$p<=7;$p++){[$st,$j]=lomadee_get('/affiliate/brands?page='.$p.'&limit=20');
  if($st!==200||!is_array($j))break;
  foreach($j['data']??[] as $b){$id=lomadee_pick($b,['id','organizationId','brandId']);$nm=lomadee_pick($b,['name','title']);
   if($id&&$nm)$brands[(string)$id]=clean_utf8((string)$nm);}
  if(count($j['data']??[])<20)break;}
 // Unfiltered products come sorted by brand (first pages = one store), so rotate
 // through brands daily: 12 brands/run x 20 products, cron covers all over time.
 $ids=array_keys($brands);sort($ids);
 // Big BR brands every run (Pietro 2026-12-21), rotation fills the rest.
 $prioNames=['shopee','shein','mobly','lenovo','dyson','terabyte','pcyes','shopinfo','gazin','angeloni','casas bahia','magazine','magalu','americanas','samsung','lg','nike','adidas','decathlon','sephora'];
 $prio=[];foreach($prioNames as $pn)foreach($brands as $bid=>$nm)if(str_contains(strtolower($nm),$pn)&&!in_array($bid,$prio,true))$prio[]=$bid;
 $off=$ids?((int)gmdate('z')*12)%count($ids):0;
 // Pietro 2026-12-23: use all open brands (118) - every brand the
 // API lists gets a products call; brands without feed/link simply
 // return zero and are reported in perBrand.
 $run=array_values(array_unique(array_merge($prio,$ids)));
 $n=0;$perBrand=[];
 foreach($run as $bi=>$bid){
  if($bi>0)sleep(7); // products endpoint: 10 req/min
  [$st,$j]=lomadee_get('/affiliate/products?limit=100&isAvailable=true&organizationIds='.urlencode($bid));
  if($st!==200||!is_array($j))continue;
  foreach($j['data']??[] as $it){
   if(!is_array($it))continue;
   $title=clean_utf8((string)(lomadee_pick($it,['name','title','productName'])??''));
   $url=(string)(lomadee_pick($it,['affiliateUrl','affiliate_url','link','url','productUrl','deepLink','trackingUrl'])??'');
   $img='';$imgs=[];
   foreach((array)($it['images']??[]) as $im){$u=is_array($im)?(string)(lomadee_pick($im,['url','src','imageUrl'])??''):(string)$im;
    if(str_starts_with($u,'https://'))$imgs[]=$u;}
   $img=$imgs[0]??(string)(lomadee_pick($it,['image','imageUrl','thumbnail'])??'');
   $opt=is_array($it['options'][0]??null)?$it['options'][0]:[];
   $pricing=is_array($opt['pricing'][0]??null)?$opt['pricing'][0]:(is_array($it['pricing'][0]??null)?$it['pricing'][0]:[]);
   $priceC=lomadee_pick($pricing,['price','currentPrice','salePrice','amount']);
   $oldC=lomadee_pick($pricing,['listPrice','originalPrice','oldPrice']);
   $price=is_numeric($priceC)?(float)$priceC:null; // BRL reais, not cents
   $old=is_numeric($oldC)?(float)$oldC:null;
   $org=(string)(lomadee_pick($it,['organizationId','brandId','organization_id'])??'');
   $merchant=$brands[$org]??'';
   if($merchant===''&&is_array($opt['brands'][0]??null))$merchant=clean_utf8((string)(lomadee_pick($opt['brands'][0],['name','title'])??''));
   if($merchant==='')$merchant=clean_utf8((string)($opt['seller']??''));
   if($merchant==='')$merchant='Lomadee partner';
   $cat='general';
   if(is_array($it['categories']??null)&&isset($it['categories'][0])){$c0=$it['categories'][0];$cat=is_array($c0)?clean_utf8((string)(lomadee_pick($c0,['name','title'])??'general')):clean_utf8((string)$c0);}
   $cat=ucwords(str_replace('_',' ',$cat));
   if($title===''||!str_starts_with($url,'https://')||!str_starts_with($img,'https://'))continue;
   if($price===null||$price<75||$price>15000)continue;
   if($old!==null&&($old<=$price||$old>$price*3))$old=null;
   if(($perBrand[$merchant]??0)>=(in_array($bid,$prio,true)?100:60))continue;
   $short=lomadee_short($org,$url);usleep(1100000); // global limit 60 req/min
   if($short===null)continue; // never publish an untracked store link
   $descRaw=(string)(lomadee_pick($it,['description','desc'])??'');$descRaw=preg_replace('#<(style|script)[^>]*>.*?</\1>#is',' ',$descRaw);$desc=clean_utf8(strip_tags($descRaw));if(preg_match('/\{[^{}]*:[^{}]*\}/',$desc))$desc='';
   // Rating/orders/video only when the Lomadee payload really has
   // them (item, option or seller object); nothing is synthesised.
   $specs=canonical_signal_specs($it)+['Category'=>$cat?:'general'];
   upsert_offer(['source'=>'lomadee','external_id'=>(string)(lomadee_pick($it,['id','productId','sku'])??md5($title.$url)),
    'type'=>'product','title'=>$title,'brand'=>'','category'=>$cat?:'general','price'=>$price,'currency'=>'BRL','old_price'=>$old,
    'image'=>$img,'images'=>$imgs,'video'=>feed_video_url($it),'specs'=>$specs,'availability'=>'in_stock','description'=>mb_substr($desc,0,600),'url'=>$short,'merchant'=>$merchant,'country'=>'BR','demo'=>0]);
   $perBrand[$merchant]=($perBrand[$merchant]??0)+1;$n++;
   if($n>=2500)break 2;
  }
 }
 return['lomadee','ok brands='.count($brands).' priority='.implode(',',array_map(fn($id)=>$brands[$id]??$id,$prio)).' stores='.json_encode($perBrand),$n];
}

/* Mercado Livre/Libre regional search (Pietro 2026-12-21).
   Official affiliate tracking is matt_word (the etiqueta) plus
   matt_tool (tool code from a generated link). The etiqueta alone
   is stored in ML_AFFILIATE_TAG on the server only; when Pietro
   supplies the matt_tool from a long generated link it goes in
   ML_MATT_TOOL and both are appended. Short meli.la links cannot
   be mass-generated without the logged-in generator, so product
   permalinks carry the tracking parameters directly. */
function ml_affiliate_url(string $url):string{
 $tag=trim((string)(getenv('ML_AFFILIATE_TAG')?:''));
 if($tag===''||!str_starts_with($url,'https://'))return $url;
 $tool=trim((string)(getenv('ML_MATT_TOOL')?:''));
 $sep=str_contains($url,'?')?'&':'?';
 $u=$url.$sep.'matt_word='.urlencode($tag);
 if($tool!=='')$u.='&matt_tool='.urlencode($tool);
 return $u;
}
function import_mercadolivre():array{
 $tag=trim((string)(getenv('ML_AFFILIATE_TAG')?:''));
 if($tag==='')return['mercadolivre','skipped: ML_AFFILIATE_TAG not set',0];
 $token=trim((string)(getenv('ML_ACCESS_TOKEN')?:''));
 if($token===''){ $cid=trim((string)(getenv('ML_CLIENT_ID')?:''));$csec=trim((string)(getenv('ML_CLIENT_SECRET')?:''));
  if($cid!==''&&$csec!==''){ $ctx=stream_context_create(['http'=>['method'=>'POST','timeout'=>30,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",'content'=>http_build_query(['grant_type'=>'client_credentials','client_id'=>$cid,'client_secret'=>$csec])]]);
   $b=@file_get_contents('https://api.mercadolibre.com/oauth/token',false,$ctx,0,8388608);$j=$b?json_decode($b,true):null;
   if(is_array($j)&&!empty($j['access_token']))$token=(string)$j['access_token']; } }
 $sites=['MLB'=>['BR','BRL','Mercado Livre',['fone bluetooth','smartphone','air fryer','notebook','smart tv','tenis','perfume','relogio smartwatch','caixa de som','aspirador robo']],
  'MLM'=>['MX','MXN','Mercado Libre',['audifonos bluetooth','smartphone','freidora de aire','laptop','smart tv']],
  'MLA'=>['AR','ARS','Mercado Libre',['auriculares bluetooth','smartphone','freidora de aire','notebook']],
  'MLC'=>['CL','CLP','Mercado Libre',['audifonos bluetooth','smartphone','freidora de aire']],
  'MCO'=>['CO','COP','Mercado Libre',['audifonos bluetooth','smartphone','freidora de aire']]];
 $n=0;$per=[];$statuses=[];
 foreach($sites as $site=>[$country,$cur,$merchant,$terms]){
  foreach($terms as $term){
   $url='https://api.mercadolibre.com/sites/'.$site.'/search?q='.urlencode($term).'&limit=20&condition=new&sort=relevance';
   $hdr="Accept: application/json\r\nUser-Agent: palv.org deal comparison\r\n";
   if($token!=='')$hdr.="Authorization: Bearer ".$token."\r\n";
   $ctx=stream_context_create(['http'=>['timeout'=>30,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>$hdr]]);
   $body=@file_get_contents($url,false,$ctx,0,8388608);$st=0;
   foreach($http_response_header??[] as $h)if(preg_match('#^HTTP/\S+ (\d+)#',$h,$m))$st=(int)$m[1];
   $statuses[$site]=$st;
   $j=$body?json_decode($body,true):null;
   if($st!==200||!is_array($j))continue;
   foreach($j['results']??[] as $it){
    if(!is_array($it))continue;
    $title=clean_utf8((string)($it['title']??''));
    $price=is_numeric($it['price']??null)?(float)$it['price']:null;
    $old=is_numeric($it['original_price']??null)?(float)$it['original_price']:null;
    $img=(string)($it['thumbnail']??'');
    if(str_starts_with($img,'http://'))$img='https://'.substr($img,7);
    $img=str_replace('-I.jpg','-O.jpg',$img);
    $link=(string)($it['permalink']??'');
    if($title===''||$price===null||$price<=0||!str_starts_with($img,'https://')||!str_starts_with($link,'https://'))continue;
    if(($it['condition']??'new')!=='new')continue;
    if($old!==null&&($old<=$price||$old>$price*3))$old=null;
    $specs=['Category'=>ucwords($term)];
    if(!empty($it['shipping']['free_shipping']))$specs['Shipping']='Free shipping';
    if(is_numeric($it['sold_quantity']??null)&&(int)$it['sold_quantity']>0)$specs['Orders']=(string)(int)$it['sold_quantity'];
    upsert_offer(['source'=>'mercadolivre','external_id'=>(string)($it['id']??md5($title.$link)),
     'type'=>'product','title'=>$title,'brand'=>'','category'=>ucwords($term),'price'=>$price,
     'currency'=>(string)($it['currency_id']??$cur),'old_price'=>$old,'image'=>$img,'images'=>[$img],
     'video'=>'','specs'=>$specs,'description'=>'','url'=>ml_affiliate_url($link),
     'merchant'=>$merchant,'country'=>$country,'demo'=>0]);
    $per[$country]=($per[$country]??0)+1;$n++;
   }
   usleep(350000);
  }
 }
 $tool=trim((string)(getenv('ML_MATT_TOOL')?:''))!==''?'matt_word+matt_tool':'matt_word only (matt_tool pending)';
 return['mercadolivre','ok '.$tool.' http='.json_encode($statuses).' per_country='.json_encode($per),$n];
}
function import_rakuten():array{
  // Product Catalog FTP (account created 2026-12-22). Files only
  // appear after the publisher applies to each advertiser in
  // Links > Product Feeds; empty FTP is reported, never faked.
  $user=getenv('RAKUTEN_FTP_USER')?:'';$pass=getenv('RAKUTEN_FTP_PASS')?:'';
  if($user===''||$pass==='')return['rakuten','skipped: RAKUTEN_FTP_USER/PASS not set',0];
  $ftpScheme='ftps';
  $ftpFetch=function(string $path,int $timeout,int $max)use($user,$pass,&$ftpScheme){
    foreach(array_unique([$ftpScheme,'ftp']) as $scheme){
      $ch=curl_init($scheme.'://aftp.linksynergy.com/'.$path);
      $body='';$tooBig=false;
      $opts=[CURLOPT_USERPWD=>$user.':'.$pass,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>15,
        CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$body,$max,&$tooBig){if(strlen($body)+strlen($chunk)>$max){$tooBig=true;return 0;}$body.=$chunk;return strlen($chunk);}];
      if($scheme==='ftps')$opts[CURLOPT_USE_SSL]=CURLUSESSL_ALL;
      curl_setopt_array($ch,$opts);
      $ok=curl_exec($ch);$err=curl_errno($ch);curl_close($ch);
      if($ok!==false&&!$tooBig&&$err===0){$ftpScheme=$scheme;return $body;}
      if($tooBig)return null;
    }
    return null;
  };
  $list=function(string $dir)use($ftpFetch):array{
    $out=$ftpFetch($dir.'/',60,1048576);
    $files=[];foreach(preg_split('/\r?\n/',(string)$out) as $l){$parts=preg_split('/\s+/',trim($l));$name=end($parts);if($name&&preg_match('/_mp\.(txt|xml)\.gz$/',$name))$files[]=$dir.'/'.$name;}
    return $files;
  };
  $files=array_merge($list('GLOBAL'),$list('ADDITIONAL'));
  if(!$files)return['rakuten',$ftpScheme.' ok, 0 product files (apply to advertisers in Links > Product Feeds)',0];
  $n=0;
  foreach($files as $file){
    if(!preg_match('#^(GLOBAL|ADDITIONAL)/[A-Za-z0-9._-]+_mp\.(txt|xml)\.gz$#',$file))continue;
    $gz=$ftpFetch($file,180,67108864);
    $body=$gz?palv_gzdecode_limited($gz,134217728):null; if(!$body)continue;
    $rows=str_contains($file,'.xml.')?parse_feed($body):null;
    if($rows===null){ // pipe/tab txt with header row
      $lines=preg_split('/\r?\n/',trim($body));$head=str_getcsv(array_shift($lines),str_contains($lines[0]??'','|')?'|':"\t");
      $rows=[];foreach(array_slice($lines,0,20000) as $l){if(trim($l)==='')continue;$vals=str_getcsv($l,str_contains($l,'|')?'|':"\t");$r=[];foreach($head as $i=>$h)$r[strtolower(trim($h))]=$vals[$i]??'';$rows[]=$r;}
    }
    foreach($rows as $r){
      $g=function($ks)use($r){foreach($ks as $k)if(!empty($r[$k]))return trim((string)$r[$k]);return '';};
      $title=$g(['product name','product_name','name','title']);
      $url=$g(['buy url','buy_url','url','link','product url','product_url']);
      $price=parse_money_value($g(['sale price','sale_price','price','retail price','retail_price']));
      $old=parse_money_value($g(['retail price','retail_price','list price','list_price','original price']));
      if($title===''||!str_starts_with($url,'https://')||!quality_ok($title,$price,$old))continue;
      $specs=canonical_signal_specs($r);
      if(($b=$g(['brand','manufacturer','brand name']))!=='')$specs['Brand']=$b;
      if(($c=$g(['primary category','category','category name']))!=='')$specs['Category']=$c;
      upsert_offer(['source'=>'rakuten','external_id'=>$g(['product id','product_id','sku','id'])?:md5($url),
        'type'=>'product','title'=>$title,'brand'=>$g(['brand','manufacturer']),
        'category'=>$g(['primary category','category'])?:'general','price'=>$price,
        'currency'=>$g(['currency'])?:'USD','old_price'=>$old,
        'image'=>$g(['image url','image_url','image','thumbnail url']),'images'=>[],
        'video'=>feed_video_url($r),'specs'=>$specs,
        'description'=>$g(['description','long description','short description']),
        'url'=>$url,'merchant'=>$g(['advertiser name','merchant name','merchant','advertiser'])?:'Rakuten',
        'country'=>'global','demo'=>0]);$n++;
      if($n>=4000)break 2;
    }
  }
  return['rakuten','ok files='.count($files).' via '.$ftpScheme.($ftpScheme==='ftp'?' (FTPS unavailable on server, plain FTP fallback)':''),$n];
}
function import_all(?string $only=null):array{
  $jobs=[
   'awin'=>fn()=>import_awin(),'admitad'=>fn()=>import_admitad(),'lomadee'=>fn()=>import_lomadee(),'mercadolivre'=>fn()=>import_mercadolivre(),
   'cj'=>fn()=>import_generic('cj','CJ_FEED_URL',getenv('CJ_API_TOKEN')?['Authorization: Bearer '.getenv('CJ_API_TOKEN')]:[]),
   'ebay'=>fn()=>import_ebay(),
   'aliexpress'=>fn()=>import_aliexpress(),'aliexpress-local'=>fn()=>import_aliexpress_localized(),'rakuten'=>fn()=>import_rakuten(),
   'hot'=>fn()=>import_hot(),'coupons'=>fn()=>import_coupons(),
   'travelpayouts'=>fn()=>import_generic('travelpayouts','TRAVELPAYOUTS_FEED_URL',getenv('TRAVELPAYOUTS_TOKEN')?['X-Access-Token: '.getenv('TRAVELPAYOUTS_TOKEN')]:[]),
  ];
  $out=[];foreach($jobs as $k=>$fn){if($only&&$only!==$k)continue;try{$out[]=$fn();}catch(Throwable $ex){$out[]=[$k,'error: '.$ex->getMessage(),0];}}try{$out[]=import_catalog_varied();}catch(Throwable $ex){$out[]=['catalog-varied','error: '.$ex->getMessage(),0];}if(function_exists('llm_short_titles')){try{$out[]=llm_short_titles(60);}catch(Throwable $ex){$out[]=['short-titles','error: '.$ex->getMessage(),0];}}if(function_exists('ts_sync')){try{$out[]=ts_sync();}catch(Throwable $ex){$out[]=['typesense','error: '.$ex->getMessage(),0];}}try{$out[]=indexnow_ping();}catch(Throwable $ex){$out[]=['indexnow','error: '.$ex->getMessage(),0];}if(function_exists('merchant_sync')){try{$out[]=merchant_sync(200);}catch(Throwable $ex){$out[]=['merchant','error: '.$ex->getMessage(),0];}}return $out;
}
function seed_demo():void{
  seed_hot_deals();
  $guides=[
   ['best-high-ticket-deals','How to compare high-ticket deals','Compare total cost, warranty, returns and price history before buying expensive electronics, watches, e-bikes, hotels or cars. A lower headline price is not a deal when shipping, taxes or cancellation terms erase the saving.','guides'],
   ['price-history-guide','Why price history matters','Price history shows whether a discount is real. Check the lowest price in the last 90 days, how often the item drops, and whether the old price was ever charged for a meaningful period.','guides'],
   ['hotel-car-deals','Hotel and car rental deal checklist','For hotels compare taxes, resort fees, cancellation and location. For cars compare insurance, mileage, deposit, fuel policy and pickup fees. The cheapest daily rate is rarely the cheapest trip.','travel'],
  ];
  foreach($guides as $g)db()->prepare("INSERT OR REPLACE INTO guides(slug,title,body,category,updated_at) VALUES(?,?,?,?,?)")->execute([$g[0],$g[1],$g[2],$g[3],gmdate('c')]);
}
function similar(array $offer,int $limit=8):array{
  $type=in_array(($offer['type']??'product'),['product','hotel','car','tours','flights','travel','service'],true)?(string)$offer['type']:'product';
  $st=db()->prepare("SELECT id,source,type,title,brand,category,price,currency,old_price,image,images,url,merchant,country,specs,video,img_hash,updated_at,fulfillment,availability FROM offers WHERE id!=? AND demo=0 AND type=? ORDER BY updated_at DESC LIMIT 3000");
  $st->execute([(int)$offer['id'],$type]);$rows=$st->fetchAll();
  $mine=array_flip(offer_title_tokens($offer));$scored=[];
  foreach($rows as $r){
    if(($offer['type']??'product')==='product'&&(is_fee_junk_title((string)$r['title'])||!offer_has_real_image($r)))continue;
    $shared=count(array_intersect_key($mine,array_flip(offer_title_tokens($r))));
    $rel=similar_relevance($offer,$r,$shared);if($rel===null)continue;
    $score=$rel+$shared*3;
    if(!empty($offer['img_hash'])&&!empty($r['img_hash']))$score+=max(0,6-hamming((string)$offer['img_hash'],(string)$r['img_hash'])/5);
    if(offer_is_src_store($r))$score+=25;
    $r['_score']=$score;$scored[]=$r;
  }
  usort($scored,fn($a,$b)=>$b['_score']<=>$a['_score']);return array_slice($scored,0,$limit);
}
function hamming(string $a,string $b):int{$n=0;$len=min(strlen($a),strlen($b));for($i=0;$i<$len;$i++)if($a[$i]!==$b[$i])$n++;return $n;}
function image_ahash(string $file):?string{
  if(!function_exists('imagecreatefromstring'))return null;$bytes=@file_get_contents($file,false,null,0,16777216);if($bytes===false||!palv_image_bytes_ok($bytes))return null;$im=@imagecreatefromstring($bytes);if(!$im)return null;
  $small=imagecreatetruecolor(8,8);imagecopyresampled($small,$im,0,0,0,0,8,8,imagesx($im),imagesy($im));$vals=[];
  for($y=0;$y<8;$y++)for($x=0;$x<8;$x++){$c=imagecolorat($small,$x,$y);$vals[]=(($c>>16)&255)*.3+(($c>>8)&255)*.59+($c&255)*.11;}
  $avg=array_sum($vals)/64;$hash='';foreach($vals as $v)$hash.=$v>$avg?'1':'0';return $hash;
}
function img_url(?string $url,int $w=640,int $h=420):string{
  $url=trim((string)$url);
  // No fake stock photo for a missing/placeholder product image.
  if(!valid_image_url($url))return '';
  $host=strtolower((string)parse_url($url,PHP_URL_HOST));
  // Brand rule: logo/seals always static.palv.org, never proxied.
  if($host==='static.palv.org'||$host==='fly.palv.org')return $url;
  $secret=(string)(getenv('FLY_SIGNING_SECRET')?:'');
  if($secret==='')return $url;
  $sig=hash_hmac('sha256',$url,$secret);
  return 'https://p.palv.org/?url='.urlencode($url).'&w='.$w.'&h='.$h.'&fit=cover&output=webp&sig='.$sig.'&v=2';
}
function ensure_coupons():void{db()->exec("CREATE TABLE IF NOT EXISTS coupons(id INTEGER PRIMARY KEY,source TEXT,external_id TEXT,merchant TEXT,title TEXT,code TEXT,url TEXT,terms TEXT,expires_at TEXT,updated_at TEXT,UNIQUE(source,external_id))");db()->exec("CREATE TABLE IF NOT EXISTS search_cache(q TEXT PRIMARY KEY,checked_at INTEGER)");}
function reconcile_takeads_coupons(array $seen,bool $complete):bool{
 if(!$complete)return false;
 ensure_coupons();
 if($seen){$ph=implode(',',array_fill(0,count($seen),'?'));db()->prepare("DELETE FROM coupons WHERE source='takeads' AND external_id NOT IN ($ph)")->execute($seen);}
 else db()->exec("DELETE FROM coupons WHERE source='takeads'");
 return true;
}
function takeads_get(string $url):array{
 $key=getenv('TAKEADS_PUBLIC_KEY')?:'';if($key==='')return[0,null];
 $ctx=stream_context_create(['http'=>['timeout'=>30,'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,'header'=>"Authorization: Bearer $key\r\nAccept: application/json\r\nOrigin: https://palv.org\r\nReferer: https://palv.org/coupons\r\nUser-Agent: palv.org/1.0"]]);
 $body=@file_get_contents($url,false,$ctx,0,8388608);$status=0;
 foreach($http_response_header??[] as $h)if(preg_match('#^HTTP/\S+ (\d+)#',$h,$m))$status=(int)$m[1];
 return[$status,$body?json_decode($body,true):null];
}
function import_takeads_coupons():array{
 ensure_coupons();
 if(!(getenv('TAKEADS_PUBLIC_KEY')?:''))return['takeads','skipped: TAKEADS_PUBLIC_KEY not set',0];
 // Merchant names for the coupon rows (merchantId -> name).
 $merchants=[];$next=null;$pages=0;
 do{
  $url='https://api.takeads.com/v1/product/monetize-api/v2/merchant?isActive=true&limit=500'.($next!==null?'&next='.urlencode((string)$next):'');
  [$status,$j]=takeads_get($url);
  if($status!==200||!is_array($j))return['takeads','api http '.$status,0];
  foreach($j['data']??[] as $m)if(isset($m['merchantId'],$m['name']))$merchants[(string)$m['merchantId']]=clean_utf8((string)$m['name']);
  $next=$j['meta']['next']??null;$pages++;
 }while($next!==null&&$pages<40);
 // Active coupons with a real code and affiliate tracking link only.
 $n=0;$seen=[];$next=null;$pages=0;
 do{
  $url='https://api.takeads.com/v1/product/monetize-api/v1/coupon?isActive=true&limit=100'.($next?'&next='.urlencode((string)$next):'');
  [$status,$j]=takeads_get($url);
  if($status!==200||!is_array($j))return['takeads','api http '.$status,$n];
  foreach($j['data']??[] as $c){
   if(empty($c['isActive']))continue;
   $code=trim((string)($c['code']??''));$link=trim((string)($c['trackingLink']??''));
   if($code===''||!str_starts_with($link,'https://'))continue;
   $expires=substr((string)($c['endDate']??''),0,10);
   if($expires!==''&&$expires<gmdate('Y-m-d'))continue;
   $id=(string)($c['couponId']??md5($code.$link));$seen[]=$id;
   $merchant=$merchants[(string)($c['merchantId']??'')]??'';
   $title=clean_utf8((string)($c['name']??''));if($title==='')$title='Coupon'.($merchant?' at '.$merchant:'');
   if($merchant==='')$merchant='Partner store';
   db()->prepare("INSERT OR REPLACE INTO coupons(source,external_id,merchant,title,code,url,terms,expires_at,updated_at) VALUES('takeads',?,?,?,?,?,?,?,?)")
    ->execute([$id,$merchant,$title,$code,$link,clean_utf8((string)($c['description']??'')),$expires,gmdate('c')]);$n++;
  }
  $next=$j['meta']['next']??null;$pages++;
 }while($next&&$pages<30);
 // Only a fully exhausted cursor is a complete snapshot. If the page cap
 // stopped collection, retain the previous rows and keep the upserts made.
 if($next)return['takeads','partial: coupon pagination limit reached; previous snapshot preserved',$n];
 reconcile_takeads_coupons($seen,true);
 return['takeads','ok merchants='.count($merchants),$n];
}
function import_coupons():array{ensure_coupons();$n=0;$src=[];
 $takeadsMsg='';try{[$ts,$tm,$tn]=import_takeads_coupons();$takeadsMsg=$tm;if($tn>0||str_starts_with($tm,'ok')){$src[]='takeads';$n+=$tn;}}catch(Throwable $ex){$takeadsMsg='error';}
 foreach(['awin'=>'AWIN_COUPON_FEED_URL','cj'=>'CJ_COUPON_FEED_URL','aliexpress'=>'ALIEXPRESS_COUPON_FEED_URL','travelpayouts'=>'TRAVELPAYOUTS_COUPON_FEED_URL'] as $source=>$env){
  $url=getenv($env);if(!$url)continue;$body=fetch_url($url);if($body===null)continue;$src[]=$source;
  foreach(parse_feed($body) as $r){$g=fn($ks)=>$r[array_values(array_filter($ks,fn($k)=>!empty($r[$k])))[0]??'']??'';
   $code=$g(['code','voucher_code','coupon_code','promo_code']);$title=$g(['title','description','name','offer_title']);if($title===''&&$code==='')continue;
   db()->prepare("INSERT OR REPLACE INTO coupons(source,external_id,merchant,title,code,url,terms,expires_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)")
   ->execute([$source,(string)($g(['id','offer_id','voucher_id'])?:md5($source.$code.$title)),$g(['merchant_name','advertiser_name','merchant','store'])?:ucfirst($source),$title?:'Partner coupon',$code,$g(['url','link','deep_link','aw_deep_link','tracking_url']),$g(['terms','conditions']),substr((string)$g(['expires_at','expiry_date','end_date','valid_to']),0,10),gmdate('c')]);$n++;}
 }
 return['coupons',$src?'ok '.implode(',',$src):('takeads '.$takeadsMsg),$n];}
function realtime_search(string $q):void{if(getenv('PALV_IMPORT_MODE')!=='1')return; // catalogo local: busca do usuario nunca chama loja externa ao vivo; so importacao agendada enche o DB
ensure_coupons();$q=trim($q);if(strlen($q)<2)return;
 $st=db()->prepare("SELECT checked_at FROM search_cache WHERE q=?");$st->execute(["v2:".strtolower($q)]);$last=(int)$st->fetchColumn();
 if($last>time()-600)return;db()->prepare("INSERT OR REPLACE INTO search_cache(q,checked_at) VALUES(?,?)")->execute(["v2:".strtolower($q),time()]);
 // AliExpress live product query when secret configured
 $secret=getenv('ALIEXPRESS_APP_SECRET')?:'';
 if($secret!==''){
  // Device queries ("iphone") return mostly accessories on the raw
  // keyword; retry with device phrasing until a real device lands.
  $queries=[$q];
  if(preg_match('/\b(iphone|galaxy|pixel|ipad|macbook)\b/i',$q)&&!preg_match('/\b(case|cable|charger|cover|holder|stand|adapter|controller|gamepad)\b/i',$q)){
   $queries=[$q.' smartphone unlocked','apple '.$q.' smartphone',$q.' mobile phone',$q];
   if(preg_match('/\b(ipad|macbook)\b/i',$q))$queries=[$q.' tablet laptop','apple '.$q,$q];
  }
  foreach($queries as $kw){
  $params=['app_key'=>getenv('ALIEXPRESS_APP_KEY')?:'567020','method'=>'aliexpress.affiliate.product.query','timestamp'=>gmdate('Y-m-d H:i:s'),'sign_method'=>'hmac-sha256','format'=>'json','v'=>'2.0','tracking_id'=>getenv('ALIEXPRESS_TRACKING_ID')?:'default','target_currency'=>'USD','target_language'=>'EN','ship_to_country'=>'US','page_no'=>'1','page_size'=>'50','keywords'=>$kw,'sort'=>'LAST_VOLUME_DESC'];
  ksort($params);$base='';foreach($params as $k=>$v)$base.=$k.$v;$params['sign']=strtoupper(hash_hmac('sha256',$base,$secret));
  $body=fetch_url('https://api-sg.aliexpress.com/sync?'.http_build_query($params));$j=$body?json_decode($body,true):null;$items=[];
  $walk=function($x)use(&$walk,&$items){if(!is_array($x))return;if(isset($x['product_id'])||isset($x['product_title'])){$items[]=$x;return;}foreach($x as $v)$walk($v);};if($j)$walk($j);
  $relevant=0;foreach($items as $it){$price=$it['target_sale_price']??$it['sale_price']??null;$old=$it['target_original_price']??null;
   $priceF=$price!==null?(float)preg_replace('/[^0-9.]/','',(string)$price):null;$oldF=$old!==null?(float)preg_replace('/[^0-9.]/','',(string)$old):null;
   $title=trim((string)($it['product_title']??$q));
   if(!quality_ok($title,$priceF,$oldF))continue;
   if(count($queries)>1&&preg_match('/\b(case|cover|cable|charger|charging|holder|stand|adapter|controller|gamepad|joystick|screen protector|power bank|for iphone|for galaxy|compatible with)\b/i',$title))continue;
   upsert_offer(['source'=>'aliexpress','external_id'=>(string)($it['product_id']??md5(json_encode($it))),'type'=>'product','title'=>(string)($it['product_title']??$q),'category'=>(string)($it['first_level_category_name']??'search'),'price'=>$price!==null?(float)preg_replace('/[^0-9.]/','',(string)$price):null,'currency'=>'USD','old_price'=>$oldF,'image'=>(string)($it['product_main_image_url']??'/fallback.svg'),'images'=>ali_images($it),'video'=>ali_video($it),'specs'=>ali_specs($it),'description'=>(string)($it['product_description']??$it['description']??''),'url'=>(string)($it['promotion_link']??$it['product_detail_url']??'#'),'merchant'=>'AliExpress','availability'=>'in_stock','demo'=>0]);$relevant++;}
  if(count($queries)===1||$relevant>=4)break;
  }
 }
 // Refresh Awin catalog at most hourly in background of search; Travel/GYG are live partner links/widgets.
 $stale=(int)db()->query("SELECT COALESCE(MAX(strftime('%s',updated_at)),0) FROM offers WHERE source='awin'")->fetchColumn();
 if(getenv('AWIN_FEED_LIST_URL')&&$stale<time()-3600){try{import_awin();}catch(Throwable $ex){}}
 try{import_coupons();}catch(Throwable $ex){}
}

function db_maintenance():array{$pdo=db();$out=[];
 try{$pdo->exec("INSERT INTO click_agg(offer_id,n,last_at) SELECT offer_id,COUNT(*),MAX(clicked_at) FROM clicks WHERE clicked_at<datetime('now','-1 day') GROUP BY offer_id ON CONFLICT(offer_id) DO UPDATE SET n=n+excluded.n,last_at=excluded.last_at");$out['clicks_agg']=$pdo->exec("DELETE FROM clicks WHERE clicked_at<datetime('now','-1 day')");}catch(Throwable $e){}
 try{$out['history_trim']=$pdo->exec("DELETE FROM price_history WHERE id IN (SELECT id FROM (SELECT id,ROW_NUMBER() OVER(PARTITION BY offer_id ORDER BY seen_at DESC) rn FROM price_history) WHERE rn>60)");}catch(Throwable $e){}
 try{$out['stale_demoted']=$pdo->exec("UPDATE offers SET availability='stale' WHERE demo=0 AND type='product' AND COALESCE(availability,'unknown') NOT IN ('out_of_stock','discontinued','stale') AND updated_at<datetime('now','-14 days')");}catch(Throwable $e){}
 try{$out['expired']=$pdo->exec("DELETE FROM offers WHERE demo=0 AND updated_at<datetime('now','-90 days')");}catch(Throwable $e){}
 try{$out['dedup']=$pdo->exec("DELETE FROM offers WHERE id NOT IN (SELECT MIN(id) FROM offers GROUP BY lower(title),merchant,price)");}catch(Throwable $e){}
 try{$pdo->exec("DELETE FROM api_rate WHERE bucket<".(int)(time()/60-1440));}catch(Throwable $e){}
 try{$pdo->exec("PRAGMA incremental_vacuum(200)");$pdo->exec("PRAGMA optimize");}catch(Throwable $e){}
 try{$pdo->exec("INSERT INTO offers_fts(offers_fts) VALUES('rebuild')");}catch(Throwable $e){}
 try{$out['wal_checkpoint']=$pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch();}catch(Throwable $e){}
 return $out;}
function api_rate_limit(int $limit=120,string $scope=''):bool{$key=getenv('PALV_API_KEY')?:'';$given=$_SERVER['HTTP_X_API_KEY']??'';if($scope===''&&$key!==''&&hash_equals($key,(string)$given))$limit*=10;
 $ip=palv_client_ip();$hash=hash('sha256',$scope.'|'.$ip);$bucket=(int)(time()/60);
 try{$pdo=db();$st=$pdo->prepare("INSERT INTO api_rate(ip_hash,bucket,n) VALUES(?,?,1) ON CONFLICT(ip_hash,bucket) DO UPDATE SET n=n+1 RETURNING n");$st->execute([$hash,$bucket]);$n=(int)$st->fetchColumn();
 if($scope===''){header('X-RateLimit-Limit: '.$limit);header('X-RateLimit-Remaining: '.max(0,$limit-$n));}return $n<=$limit;}catch(Throwable $e){return true;}}

function search_note(string $key, ?string $lang = null): string {
  static $notes = null;
  if ($notes === null) {
    $notes = [
      'en' => [
        'found' => "Results match the keyword in title, brand or category.",
        'no_results' => "No relevant offers for that keyword yet. Nothing random was substituted.",
        'suggestions' => "Type a product keyword, brand or model.",
        'semantic_long' => "Semantic matches from the local catalog, then exact keyword matches.",
        'semantic_short' => "Exact matches first, then semantic matches from the local catalog.",
        'cap' => "We’re showing up to 1,080 offers for this search. Refine your search or change the delivery country to see others.",
        'partial' => "We’re showing only part of the offers for this search. To narrow it down, refine your search or change the delivery country.",
      ],
      'pt' => [
        'found' => "Resultados correspondem à palavra-chave no título, marca ou categoria.",
        'no_results' => "Ainda não há ofertas relevantes para essa palavra-chave. Nada aleatório foi substituído.",
        'suggestions' => "Digite uma palavra-chave de produto, marca ou modelo.",
        'semantic_long' => "Correspondências semânticas do catálogo local, depois correspondências exatas da palavra-chave.",
        'semantic_short' => "Correspondências exatas primeiro, depois correspondências semânticas do catálogo local.",
        'cap' => "Mostramos até 1.080 ofertas desta busca. Refine a busca ou mude o país de entrega para ver outras.",
        'partial' => "Mostramos só parte das ofertas desta busca. Para afinar o resultado, refine a busca ou mude o país de entrega.",
      ],
      'es' => [
        'found' => "Los resultados coinciden con la palabra clave en el título, la marca o la categoría.",
        'no_results' => "Aún no hay ofertas relevantes para esa palabra clave. No se sustituyó nada al azar.",
        'suggestions' => "Escribe una palabra clave de producto, marca o modelo.",
        'semantic_long' => "Coincidencias semánticas del catálogo local y luego coincidencias exactas de la palabra clave.",
        'semantic_short' => "Primero las coincidencias exactas y luego las coincidencias semánticas del catálogo local.",
        'cap' => "Mostramos hasta 1.080 ofertas de esta búsqueda. Refina la búsqueda o cambia el país de entrega para ver otras.",
        'partial' => "Mostramos solo parte de las ofertas de esta búsqueda. Para acotar el resultado, refina la búsqueda o cambia el país de entrega.",
      ],
      'fr' => [
        'found' => "Les résultats correspondent au mot-clé dans le titre, la marque ou la catégorie.",
        'no_results' => "Aucune offre pertinente pour ce mot-clé pour le moment. Rien n’a été remplacé au hasard.",
        'suggestions' => "Saisissez un mot-clé de produit, une marque ou un modèle.",
        'semantic_long' => "Correspondances sémantiques du catalogue local, puis correspondances exactes avec le mot-clé.",
        'semantic_short' => "Correspondances exactes d’abord, puis correspondances sémantiques du catalogue local.",
        'cap' => "Nous affichons jusqu’à 1.080 offres pour cette recherche. Affinez votre recherche ou changez le pays de livraison pour en voir d’autres.",
        'partial' => "Nous affichons seulement une partie des offres pour cette recherche. Pour affiner le résultat, affinez votre recherche ou changez le pays de livraison.",
      ],
      'de' => [
        'found' => "Die Ergebnisse passen zum Schlüsselwort in Titel, Marke oder Kategorie.",
        'no_results' => "Für dieses Schlüsselwort gibt es noch keine relevanten Angebote. Es wurde nichts Zufälliges ersetzt.",
        'suggestions' => "Gib ein Produktschlüsselwort, eine Marke oder ein Modell ein.",
        'semantic_long' => "Semantische Treffer aus dem lokalen Katalog, dann exakte Schlüsselworttreffer.",
        'semantic_short' => "Zuerst exakte Treffer, dann semantische Treffer aus dem lokalen Katalog.",
        'cap' => "Wir zeigen bis zu 1.080 Angebote für diese Suche. Verfeinere die Suche oder ändere das Lieferland, um weitere zu sehen.",
        'partial' => "Wir zeigen nur einen Teil der Angebote für diese Suche. Um das Ergebnis einzugrenzen, verfeinere die Suche oder ändere das Lieferland.",
      ],
      'it' => [
        'found' => "I risultati corrispondono alla parola chiave nel titolo, nel marchio o nella categoria.",
        'no_results' => "Non ci sono ancora offerte pertinenti per questa parola chiave. Non è stato sostituito nulla a caso.",
        'suggestions' => "Digita una parola chiave di prodotto, un marchio o un modello.",
        'semantic_long' => "Corrispondenze semantiche dal catalogo locale, poi corrispondenze esatte della parola chiave.",
        'semantic_short' => "Prima le corrispondenze esatte, poi le corrispondenze semantiche dal catalogo locale.",
        'cap' => "Mostriamo fino a 1.080 offerte per questa ricerca. Affina la ricerca o cambia il paese di consegna per vederne altre.",
        'partial' => "Mostriamo solo una parte delle offerte per questa ricerca. Per restringere il risultato, affina la ricerca o cambia il paese di consegna.",
      ],
      'ja' => [
        'found' => "結果はタイトル、ブランド、またはカテゴリのキーワードと一致しています。",
        'no_results' => "このキーワードに該当する関連オファーはまだありません。ランダムな代替は行っていません。",
        'suggestions' => "商品のキーワード、ブランド、またはモデルを入力してください。",
        'semantic_long' => "ローカルカタログの意味一致を先に、次にキーワードの完全一致を表示します。",
        'semantic_short' => "完全一致を先に、次にローカルカタログの意味一致を表示します。",
        'cap' => "この検索で最大1,080件のオファーを表示しています。検索を絞り込むか、配送国を変更して他のオファーをご覧ください。",
        'partial' => "この検索のオファーの一部のみを表示しています。結果を絞り込むには、検索をさらに絞るか、配送国を変更してください。",
      ],
      'ko' => [
        'found' => "결과가 제목, 브랜드 또는 카테고리의 키워드와 일치합니다.",
        'no_results' => "이 키워드에 대한 관련 오퍼가 아직 없습니다. 무작위로 대체하지 않았습니다.",
        'suggestions' => "제품 키워드, 브랜드 또는 모델을 입력하세요.",
        'semantic_long' => "로컬 카탈로그의 의미 일치 결과 다음에 키워드 정확 일치 결과를 표시합니다.",
        'semantic_short' => "정확 일치 결과를 먼저, 그다음 로컬 카탈로그의 의미 일치 결과를 표시합니다.",
        'cap' => "이 검색에서 최대 1,080개의 오퍼를 보여 드리고 있습니다. 검색을 구체화하거나 배송 국가를 변경하여 더 많은 오퍼를 확인하세요.",
        'partial' => "이 검색의 오퍼 중 일부만 보여 드리고 있습니다. 결과를 좁히려면 검색을 구체화하거나 배송 국가를 변경하세요.",
      ],
      'zh' => [
        'found' => "结果与标题、品牌或类别中的关键词匹配。",
        'no_results' => "该关键词暂无相关优惠。未替换为随机内容。",
        'suggestions' => "输入产品关键词、品牌或型号。",
        'semantic_long' => "先显示本地目录的语义匹配，再显示关键词精确匹配。",
        'semantic_short' => "先显示精确匹配，再显示本地目录的语义匹配。",
        'cap' => "本次搜索最多显示 1,080 个优惠。请优化搜索或更改配送国家/地区以查看其他优惠。",
        'partial' => "本次搜索仅显示部分优惠。如需缩小结果范围，请细化搜索或更改配送国家/地区。",
      ],
      'ar' => [
        'found' => "تطابق النتائج الكلمة المفتاحية في العنوان أو العلامة التجارية أو الفئة.",
        'no_results' => "لا توجد عروض ذات صلة لهذه الكلمة المفتاحية بعد. لم يتم استبدال أي شيء عشوائيًا.",
        'suggestions' => "اكتب كلمة مفتاحية للمنتج أو علامة تجارية أو طرازًا.",
        'semantic_long' => "مطابقات دلالية من الكتالوج المحلي، ثم مطابقات دقيقة للكلمة المفتاحية.",
        'semantic_short' => "المطابقات الدقيقة أولاً، ثم المطابقات الدلالية من الكتالوج المحلي.",
        'cap' => "نعرض حتى 1.080 عرضًا لهذا البحث. حسّن البحث أو غيّر بلد التسليم لرؤية عروض أخرى.",
        'partial' => "نعرض جزءًا فقط من العروض لهذا البحث. لتضييق النتيجة، حسّن البحث أو غيّر بلد التسليم.",
      ],
      'hi' => [
        'found' => "परिणाम शीर्षक, ब्रांड या श्रेणी में कीवर्ड से मेल खाते हैं।",
        'no_results' => "इस कीवर्ड के लिए अभी कोई प्रासंगिक ऑफ़र नहीं है। कुछ भी बेतरतीब ढंग से नहीं बदला गया।",
        'suggestions' => "उत्पाद कीवर्ड, ब्रांड या मॉडल टाइप करें।",
        'semantic_long' => "स्थानीय कैटलॉग से अर्थपूर्ण मिलान, फिर सटीक कीवर्ड मिलान।",
        'semantic_short' => "पहले सटीक मिलान, फिर स्थानीय कैटलॉग से अर्थपूर्ण मिलान।",
        'cap' => "इस खोज के लिए हम अधिकतम 1,080 ऑफ़र दिखा रहे हैं। अन्य देखने के लिए खोज को परिष्कृत करें या डिलीवरी देश बदलें।",
        'partial' => "इस खोज के केवल कुछ ऑफ़र दिखाए जा रहे हैं। परिणाम को सीमित करने के लिए, खोज को परिष्कृत करें या डिलीवरी देश बदलें।",
      ],
      'ru' => [
        'found' => "Результаты соответствуют ключевому слову в названии, бренде или категории.",
        'no_results' => "Пока нет релевантных предложений по этому ключевому слову. Случайных замен не было.",
        'suggestions' => "Введите ключевое слово товара, бренд или модель.",
        'semantic_long' => "Сначала семантические совпадения из локального каталога, затем точные совпадения по ключевому слову.",
        'semantic_short' => "Сначала точные совпадения, затем семантические совпадения из локального каталога.",
        'cap' => "Мы показываем до 1.080 предложений по этому запросу. Уточните поиск или измените страну доставки, чтобы увидеть другие.",
        'partial' => "Мы показываем только часть предложений по этому запросу. Чтобы сузить результат, уточните поиск или измените страну доставки.",
      ],
      'tr' => [
        'found' => "Sonuçlar başlık, marka veya kategorideki anahtar kelimeyle eşleşiyor.",
        'no_results' => "Bu anahtar kelime için henüz ilgili teklif yok. Rastgele bir şeyle değiştirilmedi.",
        'suggestions' => "Bir ürün anahtar kelimesi, marka veya model yazın.",
        'semantic_long' => "Önce yerel katalogdan anlamsal eşleşmeler, sonra anahtar kelimeyle tam eşleşmeler.",
        'semantic_short' => "Önce tam eşleşmeler, sonra yerel katalogdan anlamsal eşleşmeler.",
        'cap' => "Bu arama için en fazla 1.080 teklif gösteriyoruz. Diğerlerini görmek için aramayı daraltın veya teslimat ülkesini değiştirin.",
        'partial' => "Bu arama için tekliflerin yalnızca bir kısmını gösteriyoruz. Sonucu daraltmak için aramayı daraltın veya teslimat ülkesini değiştirin.",
      ],
      'nl' => [
        'found' => "Resultaten komen overeen met het trefwoord in de titel, het merk of de categorie.",
        'no_results' => "Nog geen relevante aanbiedingen voor dit trefwoord. Er is niets willekeurigs vervangen.",
        'suggestions' => "Typ een producttrefwoord, merk of model.",
        'semantic_long' => "Semantische matches uit de lokale catalogus, daarna exacte trefwoordmatches.",
        'semantic_short' => "Eerst exacte matches, daarna semantische matches uit de lokale catalogus.",
        'cap' => "We tonen maximaal 1.080 aanbiedingen voor deze zoekopdracht. Verfijn je zoekopdracht of wijzig het bezorgland om andere te zien.",
        'partial' => "We tonen slechts een deel van de aanbiedingen voor deze zoekopdracht. Om het resultaat te beperken, verfijn je zoekopdracht of wijzig het bezorgland.",
      ],
      'pl' => [
        'found' => "Wyniki pasują do słowa kluczowego w tytule, marce lub kategorii.",
        'no_results' => "Brak jeszcze trafnych ofert dla tego słowa kluczowego. Nic nie zostało zastąpione losowo.",
        'suggestions' => "Wpisz słowo kluczowe produktu, markę lub model.",
        'semantic_long' => "Najpierw dopasowania semantyczne z lokalnego katalogu, potem dokładne dopasowania słowa kluczowego.",
        'semantic_short' => "Najpierw dokładne dopasowania, potem dopasowania semantyczne z lokalnego katalogu.",
        'cap' => "Pokazujemy do 1.080 ofert dla tego wyszukiwania. Doprecyzuj wyszukiwanie lub zmień kraj dostawy, aby zobaczyć inne.",
        'partial' => "Pokazujemy tylko część ofert dla tego wyszukiwania. Aby zawęzić wynik, doprecyzuj wyszukiwanie lub zmień kraj dostawy.",
      ],
    ];
  }
  $l = strtolower(substr(trim((string)($lang ?? '')), 0, 2));
  if ($l === '') $l = function_exists('request_lang') ? request_lang() : 'en';
  if (!isset($notes[$l])) $l = 'en';
  $key = ['match' => 'found', 'none' => 'no_results', 'semantic' => 'semantic_long'][$key] ?? $key;
  return $notes[$l][$key] ?? $notes['en'][$key] ?? '';
}
