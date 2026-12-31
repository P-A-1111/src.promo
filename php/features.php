<?php
declare(strict_types=1);
/* Photo/link search, real price-history signals and buying guides.
   No invented discounts, products or rankings: every claim below is
   derived from rows palv actually saw in partner feeds. */

function price_signal(array $r): ?array {
  if(!isset($GLOBALS['palv_price_signal_cache']))$GLOBALS['palv_price_signal_cache']=[];
  $cache=&$GLOBALS['palv_price_signal_cache'];
  $id = (int)($r['id'] ?? 0);
  if ($id <= 0 || !isset($r['price']) || $r['price'] === null) return null;
  if (array_key_exists($id, $cache)) return $cache[$id];
  $cur = (float)$r['price'];
  if(isset($GLOBALS['palv_price_history_raw'])&&array_key_exists($id,$GLOBALS['palv_price_history_raw'])){
    $rows=$GLOBALS['palv_price_history_raw'][$id];
  } else {
  try {
    $st = db()->prepare("SELECT price,currency,seen_at FROM price_history WHERE offer_id=? AND price>0 ORDER BY seen_at ASC");
    $st->execute([$id]);
    $rows = $st->fetchAll();
  } catch (Throwable $e) { return $cache[$id] = null; }
  }
  $currency=strtoupper(trim((string)($r['currency']??'')));
  $rows=array_values(array_filter($rows,fn($h)=>$currency!==''&&strtoupper(trim((string)($h['currency']??'')))===$currency));
  // Collapse repeated checks at the same price; history only grows on change.
  $points = [];
  foreach ($rows as $h) {
    $p = (float)$h['price'];
    if ($points && abs(end($points)['price'] - $p) < 0.005) continue;
    $points[] = ['price' => $p, 'at' => strtotime((string)$h['seen_at']) ?: time()];
  }
  $checks = count($rows);
  if (count($points) < 3) {
    return $cache[$id] = ['kind' => null, 'label' => null, 'checks' => $checks,
      'note' => 'Not enough price history yet for a real-drop badge.'];
  }
  $prev = array_slice($points, 0, -1);
  if (!$prev || abs(end($points)['price'] - $cur) > 0.01) $prev = $points;
  $prevPrices = array_column($prev, 'price');
  $lowestPrev = min($prevPrices);
  $firstAt = $points[0]['at'];
  $spanDays = max(1, (int)round((time() - $firstAt) / 86400));
  $since = gmdate('M j, Y', $firstAt);
  $base = ['checks' => $checks, 'first_seen' => gmdate('c', $firstAt),
    'lowest_price' => min($cur, $lowestPrev), 'span_days' => $spanDays];
  if ($cur <= $lowestPrev + 0.005 && $cur < max($prevPrices)) {
    return $cache[$id] = $base + ['kind' => 'lowest',
      'label' => 'Lowest price seen since ' . $since,
      'drop_percent' => (int)round((1 - $cur / max($prevPrices)) * 100)];
  }
  $recent = array_filter($prev, fn($p) => $p['at'] >= time() - 30 * 86400);
  if (count($recent) >= 2) {
    $ref = max(array_column($recent, 'price'));
    $drop = $ref > 0 ? (1 - $cur / $ref) * 100 : 0;
    if ($drop >= 5) {
      $days = min(30, $spanDays);
      return $cache[$id] = $base + ['kind' => 'drop',
        'label' => 'Down ' . (int)round($drop) . '% in the last ' . $days . ($days === 1 ? ' day' : ' days'),
        'drop_percent' => (int)round($drop), 'reference_price' => $ref];
    }
  }
  return $cache[$id] = $base + ['kind' => null, 'label' => null,
    'note' => 'Price history exists, but no real drop to badge yet.'];
}

/* Batch-load price history for a whole candidate pool in a few IN()
   queries instead of one query per offer (N+1). price_signal() then
   runs its unchanged computation over the preloaded rows. */
function price_signal_preload(array $rows): void {
  if(!isset($GLOBALS['palv_price_history_raw']))$GLOBALS['palv_price_history_raw']=[];
  $ids=[];
  foreach($rows as $r){
    $id=(int)($r['id']??0);
    if($id>0&&isset($r['price'])&&$r['price']!==null
      &&!array_key_exists($id,$GLOBALS['palv_price_history_raw'])
      &&!isset($GLOBALS['palv_price_signal_cache'][$id]))$ids[$id]=1;
  }
  foreach(array_chunk(array_keys($ids),500) as $chunk){
    foreach($chunk as $id)$GLOBALS['palv_price_history_raw'][$id]=[];
    try{
      $in=implode(',',array_map('intval',$chunk));
      foreach(db()->query("SELECT offer_id,price,currency,seen_at FROM price_history WHERE offer_id IN ($in) AND price>0 ORDER BY offer_id,seen_at ASC") as $h)
        $GLOBALS['palv_price_history_raw'][(int)$h['offer_id']][]=['price'=>$h['price'],'currency'=>$h['currency'],'seen_at'=>$h['seen_at']];
    }catch(Throwable $e){}
  }
}
function guide_definitions(): array {
  return [
    ['slug' => 'best-wireless-earbuds-under-50', 'title' => 'Best wireless earbuds under $50',
     'terms' => ['earbuds', 'earphones'], 'min' => 15, 'max' => 50,
     'exclude' => ['case', 'cover', 'replacement', 'tip', 'cable'],
     'intro' => 'Wireless earbuds under $50 live or die on fit, battery claims and Bluetooth stability. The picks below come from current partner feeds, pass the palv quality comb and sit inside the price cap at the last check. Store list prices do not decide the order.',
     'checks' => ['Battery life with the case, not only the buds', 'ANC strength and transparency mode', 'Codec support such as AAC or LDAC', 'Water resistance for training use']],
    ['slug' => 'best-smartwatches', 'title' => 'Best smartwatch deals',
     'terms' => ['smartwatch', 'smart watch', 'amoled watch', 'gps watch'], 'min' => 25, 'max' => 300,
     'exclude' => ['strap', 'band', 'case', 'protector', 'charger'],
     'intro' => 'A smartwatch deal is only good when the watch works with the phone in the pocket and the battery survives the week. These picks are current feed offers that pass the quality comb, ordered by current price.',
     'checks' => ['Phone compatibility before anything else', 'AMOLED brightness outdoors', 'Heart-rate, sleep and GPS accuracy claims', 'Strap size and replacement cost']],
    ['slug' => 'best-robot-vacuums', 'title' => 'Best robot vacuum deals',
     'terms' => ['robot vacuum', 'vacuum robot', 'robotic vacuum'], 'min' => 40, 'max' => 800,
     'exclude' => ['filter', 'brush', 'replacement', 'dust bag'],
     'intro' => 'Robot vacuums differ most in mapping, obstacle avoidance and how often the bin needs emptying. The offers below are live feed rows, not a lab ranking, and the order follows current price after quality filtering.',
     'checks' => ['LiDAR mapping versus random navigation', 'Suction and carpet boost', 'Self-empty dock cost and bags', 'App scheduling and no-go zones']],
    ['slug' => 'best-mini-pcs', 'title' => 'Best mini PC deals',
     'terms' => ['mini pc', 'mini-pc'], 'min' => 100, 'max' => 1500,
     'exclude' => ['screen', 'monitor', 'display', 'motherboard', 'case', 'stand', 'mount'],
     'intro' => 'Mini PCs pack a full desktop into a box that fits behind a monitor. The shortlist below keeps only complete systems from current feeds and orders them by current price, so the cheapest complete box comes first.',
     'checks' => ['CPU generation and core count', 'RAM type and whether it is upgradeable', 'SSD size and second slot', 'Ports: USB4, HDMI count and Ethernet speed']],
    ['slug' => 'best-headphones-under-100', 'title' => 'Best headphones under $100',
     'terms' => ['headphone', 'headset', 'over-ear', 'over ear'], 'min' => 15, 'max' => 100,
     'exclude' => ['earbuds', 'case', 'cover', 'replacement', 'cable', 'stand'],
     'intro' => 'Under $100, comfort and battery usually matter more than exotic drivers. These headphone offers come from current partner feeds inside the cap, ordered by current price after the quality comb.',
     'checks' => ['Clamping force and ear-pad size', 'ANC and call microphone quality', 'Battery hours with ANC on', 'Multipoint Bluetooth for laptop and phone']],
    ['slug' => 'best-drones', 'title' => 'Best drone deals',
     'terms' => ['drone'], 'min' => 30, 'max' => 800,
     'exclude' => ['toy', 'propeller', 'battery only', 'case', 'bag', 'filter', 'lens kit', 'nd8', 'cpl', 'accessor'],
     'intro' => 'Camera drones split into GPS models that hold position and cheap FPV toys that do not. The picks below are current feed offers that pass the quality comb, ordered by current price.',
     'checks' => ['GPS return-to-home and obstacle sensing', 'Real camera resolution and gimbal', 'Flight time per battery and spare cost', 'Local registration and weight rules']],
    ['slug' => 'best-electric-bikes-and-scooters', 'title' => 'Best e-bike and e-scooter deals',
     'terms' => ['electric bike', 'e-bike', 'electric scooter', 'ebike'], 'min' => 100, 'max' => 2500,
     'exclude' => ['battery only', 'charger', 'tire', 'helmet', 'lock'],
     'intro' => 'Range claims shrink fast with rider weight, hills and cold weather. These e-bike and e-scooter offers are current feed rows ordered by current price, with shipping and local legality confirmed at the store.',
     'checks' => ['Motor watts and torque for hills', 'Battery watt-hours, not only amp-hours', 'Brake type and tire size', 'Local speed and power limits']],
  ];
}

function guide_offers(array $def, int $limit = 8): array {
  $limit = max(1, min(24, $limit));
  $rows = db()->query("SELECT * FROM offers WHERE demo=0 AND type='product' AND price>=" . (float)$def['min'] .
    " AND price<=" . (float)$def['max'] . " AND " . hot_where_sql() . " ORDER BY price ASC LIMIT 400")->fetchAll();
  $out = []; $seen = [];
  foreach ($rows as $r) {
    $t = strtolower((string)$r['title']);
    $hit = false;
    foreach ($def['terms'] as $term) if (str_contains($t, $term)) { $hit = true; break; }
    if (!$hit) continue;
    foreach ($def['exclude'] as $x) if (str_contains($t, $x)) continue 2;
    if (!quality_ok((string)$r['title'], $r['price'], $r['old_price'])) continue;
    $key = preg_replace('/[^a-z0-9]+/', '', substr($t, 0, 44));
    if (isset($seen[$key])) continue;
    $seen[$key] = 1;
    $out[] = api_offer_row($r);
    if (count($out) >= $limit) break;
  }
  return $out;
}

function api_guides(): array {
  $guides = [];
  foreach (guide_definitions() as $def) {
    $offers = guide_offers($def);
    if (count($offers) < 3) continue; // no thin guide, no invented picks
    $updated = max(array_column($offers, 'updated_at'));
    $body = $def['intro'] . "\n\n" .
      "How the shortlist is built: partner-feed products matching the category, priced between $" . $def['min'] .
      " and $" . $def['max'] . " at the last check, junk and accessories removed, duplicates collapsed, then ordered by current price. " .
      "A store list-price discount never decides the order, and a real-drop badge appears only when palv price history proves the drop.\n\n" .
      "What to check before buying: " . implode('; ', $def['checks']) . ".\n\n" .
      "Prices, shipping and availability are confirmed at the store before payment. Offers refresh as partner feeds update, so a pick can leave the list when its price moves out of range.";
    $guides[] = ['slug' => $def['slug'], 'title' => $def['title'], 'body' => $body,
      'category' => 'buying-guide', 'updated_at' => $updated,
      'criteria' => 'Current partner-feed offers, $' . $def['min'] . '–$' . $def['max'] .
        ', quality-filtered, duplicates collapsed, ordered by current price.',
      'checks' => $def['checks'], 'offers' => $offers];
  }
  try {
    foreach (db()->query("SELECT slug,title,body,updated_at FROM guides ORDER BY updated_at DESC LIMIT 20") as $g) {
      $g['criteria'] = null; $g['checks'] = []; $g['offers'] = [];
      $guides[] = $g;
    }
  } catch (Throwable $e) {}
  return $guides;
}

/* ---------- safe public fetch (link search) ---------- */
function public_host_ok(string $host): bool {
  return palv_public_ips($host) !== [];
}

function safe_fetch(string $url, int $maxBytes = 1500000, int $timeout = 12): ?array {
  $maxBytes = max(1024, min(8388608, $maxBytes));
  $r = palv_safe_http_fetch($url,
    ['User-Agent: palv.org link search/1.0', 'Accept: text/html,application/xhtml+xml'],
    max(1, min(30, $timeout)), $maxBytes);
  if ($r === null || $r['status'] < 200 || $r['status'] >= 300) return null;
  return ['url' => $r['url'], 'body' => $r['body'], 'content_type' => $r['content_type'], 'status' => $r['status']];
}

function meta_content(string $html, array $keys): ?string {
  foreach ($keys as $k) {
    if (preg_match('/<meta[^>]+(?:property|name)=["\']' . preg_quote($k, '/') . '["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    if (preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']' . preg_quote($k, '/') . '["\']/i', $html, $m)) return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
  }
  return null;
}

function link_product(string $url, int $timeout = 12): ?array {
  $page = safe_fetch($url, 1500000, $timeout);
  if (!$page) return null;
  $html = $page['body'];
  $title = meta_content($html, ['og:title', 'twitter:title']);
  $image = meta_content($html, ['og:image', 'twitter:image']);
  $desc = meta_content($html, ['og:description', 'description']);
  $brand = null; $model = null; $price = null; $currency = null; $images = []; $specs = [];
  // Real product video only, from the store's own page metadata:
  // og:video / twitter stream / JSON-LD VideoObject / <video src>.
  // Direct file URL kept as-is, never downloaded or republished.
  $video = valid_video_url(meta_content($html, ['og:video', 'og:video:url', 'og:video:secure_url', 'twitter:player:stream']) ?? '');
  if ($video === '' && preg_match('/<video[^>]+src=["\'](https:\/\/[^"\']+\.(?:mp4|webm|m3u8)[^"\']*)["\']/i', $html, $vm)) $video = valid_video_url(html_entity_decode($vm[1], ENT_QUOTES, 'UTF-8'));
  if (preg_match_all('/<script[^>]+application\/ld\+json[^>]*>(.*?)<\/script>/is', $html, $mm)) {
    foreach ($mm[1] as $raw) {
      $j = json_decode(trim($raw), true);
      $stack = is_array($j) ? [$j] : []; $nodes = 0;
      while ($stack && ++$nodes <= 500) {
        $node = array_pop($stack);
        if (!is_array($node)) continue;
        $type = $node['@type'] ?? '';
        if ($video === '' && ($type === 'VideoObject' || isset($node['contentUrl'])))
          $video = valid_video_url(is_string($node['contentUrl'] ?? null) ? $node['contentUrl'] : '');
        if ($type === 'Product' || isset($node['offers'])) {
          $title = $title ?: ($node['name'] ?? null);
          $brand = is_array($node['brand'] ?? null) ? ($node['brand']['name'] ?? null) : ($node['brand'] ?? null);
          $model = $node['model'] ?? $node['mpn'] ?? $node['sku'] ?? null;
          $img = $node['image'] ?? null;
          foreach (is_array($img) ? $img : [$img] as $u) {
            if (is_array($u)) $u = $u['url'] ?? $u['contentUrl'] ?? null;
            if (is_string($u) && str_starts_with($u, 'https://')) $images[] = $u;
          }
          $image = $image ?: ($images[0] ?? null);
          if (!empty($node['description']) && is_string($node['description'])
              && mb_strlen(strip_tags($node['description'])) > mb_strlen((string)$desc))
            $desc = trim(strip_tags($node['description']));
          foreach (['sku'=>'SKU','mpn'=>'MPN','gtin13'=>'EAN','gtin'=>'EAN','color'=>'Colour','material'=>'Material'] as $k=>$label)
            if (!empty($node[$k]) && is_scalar($node[$k])) $specs[$label] = clean_utf8((string)$node[$k]);
          foreach ((array)($node['additionalProperty'] ?? []) as $prop) {
            if (!is_array($prop) || empty($prop['name']) || !isset($prop['value']) || !is_scalar($prop['value'])) continue;
            $label = clean_utf8((string)$prop['name']); $val = clean_utf8((string)$prop['value']);
            if ($label !== '' && $val !== '' && mb_strlen($val) <= 160) $specs[$label] = $val;
          }
          $off = $node['offers'] ?? null;
          if (is_array($off)) {
            if (array_is_list($off)) $off = $off[0] ?? [];
            $price = $off['price'] ?? $off['lowPrice'] ?? null;
            $currency = $off['priceCurrency'] ?? null;
          }
        }
        foreach ($node as $v) if (is_array($v)) $stack[] = $v;
      }
    }
  }
  if (!$title && preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) $title = html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES, 'UTF-8');
  if (!$title) return null;
  $title = clean_utf8(preg_replace('/\s*[|\-–—]\s*(AliExpress|Amazon|eBay|Walmart|Best Buy|Currys|AO\.com|Wayfair).*$/i', '', $title));
  if ($image && str_starts_with((string)$image, 'https://')) array_unshift($images, (string)$image);
  return ['title' => $title, 'brand' => $brand ? clean_utf8((string)$brand) : null,
    'model' => $model ? clean_utf8((string)$model) : null,
    'image' => $image, 'images' => array_slice(array_values(array_unique($images)), 0, 12),
    'specs' => array_slice($specs, 0, 24, true),
    'description' => $desc ? mb_substr(clean_utf8($desc), 0, 4000) : null,
    'price' => $price !== null ? (float)$price : null, 'currency' => $currency, 'video' => $video !== '' ? $video : null,
    'host' => parse_url($page['url'], PHP_URL_HOST), 'url' => $page['url']];
}

function search_keywords(string $title, ?string $brand = null, ?string $model = null): string {
  $stop = ['the','and','for','with','new','global','version','inch','wireless','original','official','hot','sale','free','shipping','2024','2025','2026'];
  $words = preg_split('/[^a-z0-9.]+/i', strtolower(($brand ? $brand . ' ' : '') . $title . ' ' . ($model ?: ''))) ?: [];
  $keep = [];
  foreach ($words as $w) {
    if (strlen($w) < 2 || in_array($w, $stop, true) || in_array($w, $keep, true)) continue;
    $keep[] = $w;
    if (count($keep) >= 6) break;
  }
  return implode(' ', $keep);
}

function catalog_search(string $query, int $limit = 24, string $ship = ''): array {
  $words = array_values(array_filter(explode(' ', $query)));
  for ($n = min(count($words), 5); $n >= 1; $n--) {
    $q = implode(' ', array_slice($words, 0, $n));
    $offers = api_query(['q' => $q, 'type' => 'product', 'limit' => $limit, 'ship_country' => $ship]);
    if ($ship !== '') $offers = array_values(array_filter($offers, fn($o) => country_ok($o, $ship)));
    if (function_exists('dedupe_product_rows')) $offers = dedupe_product_rows($offers, $ship);
    if (count($offers) >= 4 || $n === 1) return [$q, $offers];
  }
  return [$query, []];
}

/* ---------- photo search: perceptual hash + colour, own catalog ---------- */
function ensure_image_columns(): void {
  try {
    $cols = array_column(db()->query("PRAGMA table_info(offers)")->fetchAll(), 'name');
    if (!in_array('img_color', $cols, true)) db()->exec("ALTER TABLE offers ADD COLUMN img_color TEXT");
  } catch (Throwable $e) {}
}

function image_fingerprint(string $bytes): ?array {
  if (!function_exists('imagecreatefromstring') || !palv_image_bytes_ok($bytes)) return null;
  $im = @imagecreatefromstring($bytes);
  if (!$im) return null;
  $w = imagesx($im); $h = imagesy($im);
  if ($w < 16 || $h < 16) return null;
  // 16x16 luminance aHash + horizontal-gradient dHash (512 bits total)
  $small = imagecreatetruecolor(17, 16);
  imagecopyresampled($small, $im, 0, 0, 0, 0, 17, 16, $w, $h);
  $vals = [];
  for ($y = 0; $y < 16; $y++) for ($x = 0; $x < 17; $x++) {
    $c = imagecolorat($small, $x, $y);
    $vals[$y][$x] = (($c >> 16) & 255) * .3 + (($c >> 8) & 255) * .59 + ($c & 255) * .11;
  }
  $flat = [];
  for ($y = 0; $y < 16; $y++) for ($x = 0; $x < 16; $x++) $flat[] = $vals[$y][$x];
  $avg = array_sum($flat) / 256; $hash = '';
  foreach ($flat as $v) $hash .= $v > $avg ? '1' : '0';
  for ($y = 0; $y < 16; $y++) for ($x = 0; $x < 16; $x++) $hash .= $vals[$y][$x] > $vals[$y][$x + 1] ? '1' : '0';
  // 4x4x4 colour histogram + dominant colour, near-white background ignored
  $sample = imagecreatetruecolor(48, 48);
  imagecopyresampled($sample, $im, 0, 0, 0, 0, 48, 48, $w, $h);
  $hist = array_fill(0, 64, 0); $buckets = []; $n = 0;
  for ($y = 0; $y < 48; $y++) for ($x = 0; $x < 48; $x++) {
    $c = imagecolorat($sample, $x, $y);
    $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
    if ($r > 242 && $g > 242 && $b > 242) continue;
    $hist[(int)($r / 64) * 16 + (int)($g / 64) * 4 + (int)($b / 64)]++; $n++;
    $key = (int)round($r / 32) . ',' . (int)round($g / 32) . ',' . (int)round($b / 32);
    $buckets[$key] = ($buckets[$key] ?? 0) + 1;
  }
  if ($n > 0) $hist = array_map(fn($v) => round($v / $n, 4), $hist);
  arsort($buckets);
  $top = array_key_first($buckets);
  $color = [128, 128, 128];
  if ($top) { $pp = array_map('intval', explode(',', $top)); $color = [$pp[0] * 32, $pp[1] * 32, $pp[2] * 32]; }
  return ['hash' => $hash, 'color' => $color, 'hist' => $hist,
    'color_hex' => sprintf('#%02x%02x%02x', $color[0], $color[1], $color[2]),
    'width' => $w, 'height' => $h];
}

function catalog_fingerprint_scan(int $limit,string $ship='',bool $requireHash=false,int $maxScan=2000):array{
  $limit=max(1,min(2000,$limit));$maxScan=max(1,min(2000,$maxScan));$ship=strtoupper(trim($ship));$rows=[];$cursor=null;$scanned=0;
  $comparisonLimitReached=false;$scanExhausted=false;
  // Country/spec checks run in PHP, so a sparse or impossible shipping
  // market must not force a walk through the entire catalog. The hard cap
  // bounds work even when no candidates survive those checks.
  $batch=max(500,min(1000,$limit*2));
  while($scanned<$maxScan&&!$comparisonLimitReached){
    $hashWhere=$requireHash?" AND img_hash<>''":'';
    $cursorWhere=$cursor!==null?" AND (COALESCE(updated_at,'')<? OR (COALESCE(updated_at,'')=? AND id<?))":'';
    $take=min($batch,$maxScan-$scanned);
    $sql="SELECT * FROM offers WHERE demo=0 AND type='product' AND price>=15 AND image LIKE 'https://%' ".
      "AND ".hot_where_sql().$hashWhere.$cursorWhere." ORDER BY updated_at DESC,id DESC LIMIT ".$take;
    $st=db()->prepare($sql);$args=[];
    if($cursor!==null)$args=[$cursor['updated_at'],$cursor['updated_at'],$cursor['id']];
    $st->execute($args);$chunk=$st->fetchAll();
    if(!$chunk){$scanExhausted=true;break;}
    $scanned+=count($chunk);
    foreach($chunk as $row){
      if($ship!==''&&!country_ok($row,$ship))continue;
      if(count($rows)<$limit){$rows[]=$row;continue;}
      // The extra eligible row proves that the comparison set was capped.
      // It is deliberately not returned to the fingerprint comparator.
      $comparisonLimitReached=true;break;
    }
    if($comparisonLimitReached)break;
    $last=end($chunk);$cursor=['updated_at'=>(string)($last['updated_at']??''),'id'=>(int)$last['id']];
    if(count($chunk)<$take){$scanExhausted=true;break;}
  }
  $reason=$comparisonLimitReached?'comparison_limit':(!$scanExhausted&&$scanned>=$maxScan?'scan_limit':null);
  return ['rows'=>$rows,'scanned'=>$scanned,'scan_limit'=>$maxScan,'comparison_limit'=>$limit,
    'truncated'=>$reason!==null,'truncation_reason'=>$reason];
}
function catalog_fingerprint_rows(int $limit,string $ship='',bool $requireHash=false,?array &$scanMeta=null):array{
  $scan=catalog_fingerprint_scan($limit,$ship,$requireHash);
  $scanMeta=$scan;unset($scanMeta['rows']);
  return $scan['rows'];
}

function catalog_fingerprints(int $limit = 220, string $ship = '', ?array &$scanMeta=null): array {
  $limit = max(1, min(400, $limit));
  ensure_image_columns();
  $rows = catalog_fingerprint_rows($limit,$ship,false,$scanMeta);
  $missing = [];
  foreach ($rows as $r) if (strlen((string)($r['img_hash'] ?? '')) !== 512 || empty($r['img_color'])) $missing[] = $r;
  if ($missing) {
    // Fill fingerprints once from the original image, through the
    // SSRF-pinned fetcher with a size cap; stored, so later photo
    // searches are pure database comparisons. Bounded per request.
    $upd = db()->prepare("UPDATE offers SET img_hash=?,img_color=? WHERE id=?");
    foreach (array_slice($missing, 0, 24) as $r) {
      if (!valid_image_url($r['image'] ?? '')) continue;
      $resp = palv_safe_http_fetch((string)$r['image'],
        ['User-Agent: palv.org photo search/1.0', 'Accept: image/jpeg,image/png;q=0.9'], 6, 4194304);
      if ($resp === null || $resp['status'] !== 200) continue;
      $fp = image_fingerprint($resp['body']);
      if ($fp) $upd->execute([$fp['hash'], implode(',', $fp['hist']), (int)$r['id']]);
    }
    $hashScanMeta=[];
    $rows = catalog_fingerprint_rows($limit,$ship,true,$hashScanMeta);
    if (empty($scanMeta['truncated']) || !empty($hashScanMeta['truncated'])) $scanMeta=$hashScanMeta;
  }
  return $rows;
}

function visual_search_response_fields(array $scan,bool $hasOffers,string $completeNote):array{
  $scanned=max(0,(int)($scan['scanned']??0));
  $scanLimit=max(0,(int)($scan['scan_limit']??$scan['limit']??0));
  $comparisonLimit=max(0,(int)($scan['comparison_limit']??0));
  $truncated=!empty($scan['truncated']);
  $reason=(string)($scan['truncation_reason']??($truncated?'scan_limit':''));
  if($truncated){
    if($reason==='comparison_limit'){
      $status='comparison_limit_reached';
      $limitText=$comparisonLimit>0?(string)$comparisonLimit:'the configured limit';
      $note=$hasOffers
        ? "The visual search compared only the first {$limitText} eligible candidates; additional eligible candidates were found but not compared."
        : "No confident visual matches were found among the first {$limitText} eligible candidates. Additional eligible candidates were found but not compared.";
    }else{
      $status=$hasOffers?'partial_results':'incomplete_scan_limit';
      $note=$hasOffers
        ? "The visual search reached its {$scanLimit}-candidate scan limit after scanning {$scanned} candidates. Results may be incomplete."
        : "No confident visual matches were found among the {$scanned} candidates scanned. The {$scanLimit}-candidate scan limit was reached, so additional offers may exist beyond this window.";
    }
  }else{
    $status=$hasOffers?'matches_found':'no_confident_match';
    $note=$completeNote;
  }
  return ['visual_scan'=>['scanned'=>$scanned,'scan_limit'=>$scanLimit,
      'comparison_limit'=>$comparisonLimit,'truncated'=>$truncated,
      'truncation_reason'=>$reason!==''?$reason:null],
    'search_status'=>$status,'note'=>$note];
}

function photo_search(string $bytes, string $ship = ''): array {
  $fp = image_fingerprint($bytes);
  if (!$fp) return ['error' => 'That image could not be read. Try a JPG, PNG or WebP product photo.'];
  $scored = [];
  $scanMeta=[];
  foreach (catalog_fingerprints(400, $ship, $scanMeta) as $r) {
    if (strlen((string)($r['img_hash'] ?? '')) !== 512) continue;
    $dist = hamming($fp['hash'], (string)$r['img_hash']);
    $histDist = 1.0;
    if (!empty($r['img_color'])) {
      $hist = array_map('floatval', explode(',', (string)$r['img_color']));
      if (count($hist) === 64) {
        $sum = 0.0;
        for ($i = 0; $i < 64; $i++) $sum += abs($fp['hist'][$i] - $hist[$i]);
        $histDist = $sum / 2;
      }
    }
    $score = $dist / 512 * 70 + $histDist * 30;
    $row = api_offer_row($r);
    $row['visual_distance'] = $dist;
    $row['visual_score'] = round(max(0, 100 - $score), 1);
    $scored[] = [$score, $row];
  }
  usort($scored, fn($a, $b) => $a[0] <=> $b[0]);
  // Dedupe identical listings and keep only confident visual matches.
  // A weak hash match is not a similar product; showing it anyway is
  // how an earphone photo returned an air pump.
  $offers = [];
  foreach ($scored as $x) {
    if ($x[1]['visual_score'] < 55) continue;
    $offers[] = $x[1];
  }
  // One card per product/model, however many locales list it.
  if (function_exists('dedupe_product_rows')) $offers = dedupe_product_rows($offers, $ship);
  if (function_exists('cap_merchant_rows')) $offers = cap_merchant_rows($offers);
  $offers = array_slice($offers, 0, 24);
  $completeNote=$offers
    ? 'Matches are ranked by photo similarity against the palv catalog. Brand and model are read from the matched listings, not guessed from the photo.'
    : 'No confident visual match was found among the candidates scanned. Nothing random was substituted; try a clearer product photo or the product name in search.';
  return ['method' => 'visual-similarity',
    'detected' => ['dominant_color' => $fp['color_hex'], 'width' => $fp['width'], 'height' => $fp['height']],
    'offers' => $offers] + visual_search_response_fields($scanMeta,(bool)$offers,$completeNote);
}

/* Category labels the in-browser MobileCLIP model can report. The
   browser sends only a label + score; the query used server-side is
   fixed here, never free text from the client. */
function clip_categories(): array {
  return [
    'earbuds' => ['label' => 'Earbuds', 'query' => 'earbuds earphones'],
    'in-ear-monitor' => ['label' => 'In-ear monitor', 'query' => 'in-ear monitor earphones IEM'],
    'headphones' => ['label' => 'Over-ear headphones', 'query' => 'headphones'],
    'speaker' => ['label' => 'Bluetooth speaker', 'query' => 'bluetooth speaker'],
    'smartwatch' => ['label' => 'Smartwatch', 'query' => 'smartwatch'],
    'smartphone' => ['label' => 'Smartphone', 'query' => 'smartphone'],
    'laptop' => ['label' => 'Laptop', 'query' => 'laptop'],
    'tablet' => ['label' => 'Tablet', 'query' => 'tablet'],
    'camera' => ['label' => 'Camera', 'query' => 'camera'],
    'drone' => ['label' => 'Drone', 'query' => 'drone'],
    'robot-vacuum' => ['label' => 'Robot vacuum', 'query' => 'robot vacuum'],
    'air-pump' => ['label' => 'Portable air pump / tire inflator', 'query' => 'air pump inflator'],
    'e-scooter' => ['label' => 'Electric scooter / e-bike', 'query' => 'electric scooter'],
    'sneakers' => ['label' => 'Sneakers / shoes', 'query' => 'sneakers shoes'],
    'backpack' => ['label' => 'Backpack / bag', 'query' => 'backpack'],
    'chair' => ['label' => 'Chair', 'query' => 'chair'],
    'air-fryer' => ['label' => 'Air fryer / kitchen appliance', 'query' => 'air fryer'],
    'perfume' => ['label' => 'Perfume / cosmetics', 'query' => 'perfume'],
    'sunglasses' => ['label' => 'Sunglasses / glasses', 'query' => 'sunglasses'],
    'keyboard' => ['label' => 'Keyboard / mouse', 'query' => 'keyboard'],
    'monitor' => ['label' => 'Monitor / TV', 'query' => 'monitor'],
    'console' => ['label' => 'Game console / controller', 'query' => 'game controller'],
    'power-bank' => ['label' => 'Power bank / charger', 'query' => 'power bank'],
    'watch' => ['label' => 'Watch', 'query' => 'watch'],
    'coffee' => ['label' => 'Coffee maker', 'query' => 'coffee maker'],
    'bicycle' => ['label' => 'Bicycle', 'query' => 'bicycle'],
    'guitar' => ['label' => 'Guitar / instrument', 'query' => 'guitar'],
    'microphone' => ['label' => 'Microphone', 'query' => 'microphone'],
    'massage-gun' => ['label' => 'Massage gun', 'query' => 'massage gun'],
    'toothbrush' => ['label' => 'Electric toothbrush', 'query' => 'electric toothbrush'],
    'hair-dryer' => ['label' => 'Hair dryer', 'query' => 'hair dryer'],
  ];
}

function ocr_keywords(string $ocr): string {
  // Only trust OCR tokens that look like brand/model: letter+digit
  // (KZ ZSN, HT18, X5) or a known brand. Plain words from packaging
  // (GRACE, Saar, SSE, NaN) are garbage and discarded entirely.
  $brands = ['kz','qcy','baseus','xiaomi','samsung','apple','sony','jbl','anker','soundcore','edifier','moondrop','truthear','cca','fiio','huawei','realme','oppo','vivo','lg','philips','logitech','razer','hyperx','gamesir','dji','gopro'];
  $out = [];
  foreach (preg_split('/[^A-Za-z0-9.\-]+/', $ocr) as $w) {
    $lw = strtolower($w);
    if (in_array($lw, $brands, true)) { $out[] = $w; }
    elseif (preg_match('/[A-Za-z]/', $w) && preg_match('/\d/', $w) && strlen($w) >= 3) { $out[] = $w; }
    if (count($out) >= 3) break;
  }
  // No brand and no model token = no confidence, use nothing.
  return $out ? implode(' ', array_unique($out)) : '';
}

function offer_in_category(array $row, string $clipLabel): bool {
  $t = strtolower((string)($row['title'] ?? '') . ' ' . (string)($row['category'] ?? ''));
  // Never battery/cell/phone junk unless that is the category.
  if ($clipLabel !== 'smartphone' && preg_match('/\b(iphone|smartphone|lifepo4|lithium battery|battery cell|18650|power station)\b/', $t)) return false;
  $must = [
    'earbuds' => '/earbud|earphone|in-ear|iem\b|tws/',
    'in-ear-monitor' => '/in-ear|iem\b|earphone|earbud|monitor earphone/',
    'headphones' => '/headphone|headset/',
    'speaker' => '/speaker|soundbar/',
    'smartwatch' => '/smartwatch|smart watch/',
    'smartphone' => '/iphone|smartphone|galaxy|pixel/',
    'laptop' => '/laptop|notebook|macbook/',
    'tablet' => '/tablet|ipad/',
    'camera' => '/camera/',
    'drone' => '/drone/',
    'robot-vacuum' => '/robot vacuum|vacuum cleaner/',
    'sneakers' => '/sneaker|shoe/',
    'backpack' => '/backpack|bag/',
    'keyboard' => '/keyboard|mouse/',
    'monitor' => '/monitor|television|\btv\b/',
    'console' => '/controller|gamepad|console/',
    'power-bank' => '/power bank|charger/',
    'watch' => '/watch/',
    'bicycle' => '/bicycle|bike|e-bike/',
    'guitar' => '/guitar/',
    'microphone' => '/microphone/',
  ];
  if (!isset($must[$clipLabel])) return true;
  return (bool)preg_match($must[$clipLabel], $t);
}

function photo_search_gated(string $bytes, string $clipLabel, float $clipScore, string $ocrText = '', string $ship = ''): array {
  $cats = clip_categories();
  $visual = photo_search($bytes, $ship);
  $ocrKw = ocr_keywords($ocrText);
  if (!isset($cats[$clipLabel]) || $clipScore < 0.17) {
    // No confident category: honest empty, never visual-similarity junk
    // (battery, phone) and never OCR garbage.
    $scan=$visual['visual_scan']??[];
    $note='Could not recognize the product in that photo. Try a clearer photo.';
    if(($scan['truncation_reason']??'')==='comparison_limit'){
      $limit=max(0,(int)($scan['comparison_limit']??0));
      $note.=' The visual comparison was limited to '.($limit>0?$limit:'the configured limit').' eligible candidates; additional candidates were not compared.';
    }elseif(!empty($scan['truncated']))$note.=' The visual scan reached its candidate scan limit, so the search may be incomplete.';
    $status=visual_search_response_fields($scan,false,$note);
    $status['search_status']='category_not_recognized';$status['note']=$note;
    return ['method' => 'photo', 'offers' => []] + $status;
  }
  $cat = $cats[$clipLabel];
  // Category is known from the photo embedding: search that category
  // in the catalog + AliExpress live, then rank visual matches first.
  // OCR brand/model words sharpen the query when present.
  $query = $ocrKw !== '' ? $ocrKw . ' ' . $cat['query'] : $cat['query'];
  if ($bytes !== '') realtime_search($query);
  $found = search_offers(['q' => $query, 'limit' => 50, '_no_realtime' => 1, '_no_semantic' => 1, 'ship_country' => $ship]);
  if (empty($found['offers']) && $ocrKw !== '') $found = search_offers(['q' => $cat['query'], 'limit' => 50, '_no_realtime' => 1, '_no_semantic' => 1, 'ship_country' => $ship]);
  $offers = [];
  foreach (array_merge($visual['offers'] ?? [], $found['offers'] ?? []) as $row) {
    if (!offer_in_category($row, $clipLabel)) continue;
    if ($ship !== '' && !country_ok($row, $ship)) continue;
    $offers[] = $row;
  }
  if (function_exists('dedupe_product_rows')) $offers = dedupe_product_rows($offers, $ship);
  if (function_exists('cap_merchant_rows')) $offers = cap_merchant_rows($offers);
  $offers = array_slice($offers, 0, 24);
  $completeNote=$offers ? 'Similar ' . strtolower($cat['label']) . ' offers.' : 'No similar offers found yet.';
  return ['method' => 'clip-category', 'ship_country' => $ship !== '' ? $ship : null,
    'detected' => ['category' => $cat['label'], 'category_key' => $clipLabel],
    'offers' => $offers] + visual_search_response_fields($visual['visual_scan']??[],(bool)$offers,$completeNote);
}

function visual_search_response(): array {
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  $ship = function_exists('visual_ship_country') ? visual_ship_country() : '';
  if ($method === 'POST' && !empty($_FILES['photo']['tmp_name'])) {
    $f = $_FILES['photo'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['error' => 'Upload failed. Try again.'];
    if (!is_uploaded_file((string)($f['tmp_name'] ?? ''))) return ['error' => 'Upload failed. Try again.'];
    if (($f['size'] ?? 0) > 8 * 1024 * 1024) return ['error' => 'Photo is over 8 MB.'];
    $bytes = (string)@file_get_contents($f['tmp_name'], false, null, 0, 8388608);
    if (!palv_image_bytes_ok($bytes)) {
      return ['error' => 'Only JPG, PNG, WebP or GIF product photos up to 25 megapixels.'];
    }
    @unlink($f['tmp_name']); // photo is processed in memory, never stored
    $clipLabel = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($_POST['clip_label'] ?? '')));
    $clipScore = (float)($_POST['clip_score'] ?? 0);
    $ocrText = substr(preg_replace('/[^A-Za-z0-9 .\-]/', ' ', (string)($_POST['ocr_text'] ?? '')), 0, 120);
    $ship = function_exists('visual_ship_country') ? visual_ship_country($_POST) : $ship;
    if ($clipLabel !== '' || $ocrText !== '') return photo_search_gated($bytes, $clipLabel, $clipScore, $ocrText, $ship);
    return photo_search($bytes, $ship) + ['ship_country' => $ship !== '' ? $ship : null];
  }
  $input = [];
  if ($method === 'POST') { $input = palv_json_body(262144); if ($input === null) return ['error' => 'Invalid or oversized request.']; }
  if ($method === 'POST' && is_array($input)) $ship = function_exists('visual_ship_country') ? visual_ship_country($input) : $ship;
  if ($method === 'POST' && is_array($input) && isset($input['dino_embedding'])) {
    $input['ship_country'] = $ship;
    $visual = visual_vector_response($input);
    if ($visual !== null) return $visual;
  }
  if ($method === 'POST' && is_array($input) && !empty($input['clip_label'])) {
    return photo_search_gated('', preg_replace('/[^a-z0-9-]/', '', strtolower((string)$input['clip_label'])), (float)($input['clip_score'] ?? 0), substr(preg_replace('/[^A-Za-z0-9 .\-]/', ' ', (string)($input['ocr_text'] ?? '')), 0, 120), $ship);
  }
  $url = trim((string)($input['url'] ?? $_GET['url'] ?? $_POST['url'] ?? ''));
  if ($url !== '') {
    if (!preg_match('#^https?://#i', $url)) return ['error' => 'Paste a full product link starting with https://'];
    $src = link_product($url);
    if (!$src) return ['error' => 'That page could not be read. It may block bots or need login; try the product title in search.'];
    $query = search_keywords($src['title'], $src['brand'], $src['model']);
    realtime_search($query); // AliExpress live results join the catalog
    [$used, $offers] = catalog_search($query, 24, $ship);
    return ['method' => 'link-metadata', 'ship_country' => $ship !== '' ? $ship : null, 'source' => $src, 'query' => $used, 'offers' => $offers,
      'note' => 'Brand, model and title were read from the linked page metadata; offers are live catalog and AliExpress matches.'];
  }
  return ['error' => 'Send a photo upload or a product link.'];
}

/* ---------- real product description, gallery, specs ---------- */
/* Normalized identity of a product photo: same host+path ignoring
   query/fragment and CDN size suffixes (_640x640, .jpg_640x640.jpg).
   Detail sequence suffixes (_1, _2) are different photos and stay. */
function offer_image_key(string $u): string {
  $p = parse_url(trim($u));
  if (!$p || empty($p['host'])) return strtolower(trim($u));
  $host = preg_replace('/^www\./', '', strtolower($p['host']));
  $path = strtolower(urldecode($p['path'] ?? ''));
  $path = preg_replace('#(\.(?:jpe?g|png|webp))_\d+x\d+(\.(?:jpe?g|png|webp))$#', '$1', $path);
  $path = preg_replace('#[_-]\d{2,4}x\d{2,4}(?=\.(?:jpe?g|png|webp)$)#', '', $path);
  $path = preg_replace('#/(?:resize|thumb|thumbnail)/\d+x\d+/#', '/', $path);
  return $host . $path;
}

function offer_images(array $r): array {
  // Placeholder/fallback imagery never renders as a product photo.
  // Page URLs with an image-looking fragment (#photo.webp) are not
  // images; feeds that mix them in made the same photo repeat in
  // card/gallery next to the real upload URL.
  $imgs = [];
  $seen = [];
  $add = function ($u) use (&$imgs, &$seen) {
    if (!is_string($u) || !valid_image_url($u)) return;
    $p = parse_url(trim($u));
    if (!empty($p['fragment'])) return;
    $key = offer_image_key($u);
    if (isset($seen[$key])) return;
    $seen[$key] = 1;
    $imgs[] = trim($u);
  };
  if (!empty($r['image'])) $add((string)$r['image']);
  $extra = json_decode((string)($r['images'] ?? ''), true);
  if (is_array($extra)) foreach ($extra as $u) $add($u);
  return $imgs;
}

function offer_spec_array(array $r): array {
  if (is_array($r['specs'] ?? null)) return $r['specs'];
  $specs = json_decode((string)($r['specs'] ?? ''), true);
  return is_array($specs) ? $specs : [];
}

function offer_orders(array $r): ?int {
  if (isset($r['orders']) && is_numeric($r['orders']) && (int)$r['orders'] > 0) return (int)$r['orders'];
  $specs = offer_spec_array($r);
  $canonical = function_exists('canonical_signal_specs') ? canonical_signal_specs($specs) : [];
  if (isset($canonical['Recent orders'])) return parse_orders_value($canonical['Recent orders']);
  foreach ($specs as $k => $v) {
    if (!preg_match('/recent orders|orders|sold|sales|volume/i', (string)$k)) continue;
    $n = function_exists('parse_orders_value') ? parse_orders_value($v) : null;
    if ($n !== null) return $n;
  }
  return null;
}

/* Real rating only, product before store. Returns the display label
   exactly as stored/canonicalised plus a 0..1 quality for ranking;
   null when no feed ever gave one (never a placeholder star). */
function offer_rating(array $r): ?array {
  $specs = offer_spec_array($r);
  $canonical = function_exists('canonical_signal_specs') ? canonical_signal_specs($specs) : [];
  foreach (['Product rating' => 'product', 'Store rating' => 'store'] as $key => $kind) {
    $raw = $canonical[$key] ?? ($specs[$key] ?? null);
    if ($raw === null || trim((string)$raw) === '') continue;
    $parsed = function_exists('parse_rating_value') ? parse_rating_value($raw) : null;
    if ($parsed) return ['label' => $parsed[0], 'quality' => round($parsed[1], 3), 'kind' => $kind];
  }
  if (is_array($r['rating'] ?? null) && isset($r['rating']['label'])) return $r['rating'];
  return null;
}

/* Real availability only, exactly as the feed stated it (spec key
   "Availability"). Normalized to a small enum for schema.org; null
   when the source said nothing — stock is never assumed. */
function offer_availability(array $r): ?string {
  $col = strtolower(trim((string)($r['availability'] ?? '')));
  if (in_array($col, ['in_stock','out_of_stock','pre_order','back_order','limited','discontinued','stale'], true))
    return $col === 'discontinued' || $col === 'stale' ? 'out_of_stock' : $col;
  $specs = offer_spec_array($r);
  foreach ($specs as $k => $v) {
    if (!preg_match('/^availability$/i', trim((string)$k))) continue;
    $s = strtolower(trim((string)$v));
    if (preg_match('/^(in[ _-]?stock|available|instock)$/', $s)) return 'in_stock';
    if (preg_match('/^(out[ _-]?of[ _-]?stock|sold[ _-]?out|unavailable)$/', $s)) return 'out_of_stock';
    if (preg_match('/^pre[ _-]?order$/', $s)) return 'pre_order';
    if (preg_match('/^back[ _-]?order$/', $s)) return 'back_order';
    if (preg_match('/^limited/', $s)) return 'limited';
    return null;
  }
  return null;
}

/* Hotel star CLASS only, and only when the partner/feed itself sent it
   (spec key "Hotel stars", preserved by normalize() from stars/
   star_rating/hotel_stars/classification). Integer 1-5; a guest-review
   rating (8.4/10, 4.6/5) is a different signal and never becomes a star
   count here. Null = source gave no class, show no stars at all. */
function offer_hotel_stars(array $r): ?int {
  if (strtolower((string)($r['type'] ?? '')) !== 'hotel') return null;
  $specs = offer_spec_array($r);
  foreach (['Hotel stars', 'hotel_stars', 'star_rating', 'Star rating', 'stars', 'Stars', 'classification'] as $k) {
    if (!isset($specs[$k]) || trim((string)$specs[$k]) === '') continue;
    if (!preg_match('/^\s*([1-5])(?:\.0)?\s*(?:stars?|\*|\/\s*5)?\s*$/i', (string)$specs[$k], $m)) return null;
    return (int)$m[1];
  }
  return null;
}

function offer_specs(array $r): array {
  $specs = offer_spec_array($r);
  // Surface canonical Product/Store rating + Recent orders first,
  // even for rows imported before the canonical keys existed, so
  // the card star/orders and the 24-spec cap never lose them.
  $out = function_exists('canonical_signal_specs') ? canonical_signal_specs($specs) : [];
  foreach ($specs as $k => $v) {
    if (is_scalar($v) && trim((string)$v) !== '' && !isset($out[clean_utf8((string)$k)]))
      $out[clean_utf8((string)$k)] = clean_utf8((string)$v);
    if (count($out) >= 24) break;
  }
  if (!empty($r['brand']) && !isset($out['Brand'])) $out = ['Brand' => clean_utf8((string)$r['brand'])] + $out;
  if (!empty($r['category']) && !isset($out['Category'])) $out['Category'] = clean_utf8((string)$r['category']);
  return $out;
}

/* Stored store description when the source gave one; otherwise a short
   summary built only from real row data. Never invented features. */
function offer_highlights(array $r): array {
  $out = [];
  $specs=offer_specs($r);
  $normalizeHighlight=fn($value)=>preg_replace('/[^a-z0-9]+/','',strtolower(clean_utf8((string)$value)));
  $specValues=array_values(array_filter(array_map($normalizeHighlight,array_values($specs))));
  foreach ($specs as $k => $v) {
    if (preg_match('/category|subcategory|product rating|store rating|recent orders|orders|sold|shop id|brand/i', $k)) continue;
    if (mb_strlen($v) > 60) continue;
    $out[] = $k . ': ' . $v;
    if (count($out) >= 4) break;
  }
  $orig = clean_utf8((string)($r['title'] ?? ''));
  $patterns = [
    '/\b\d+(?:\.\d+)?\s?(?:GB|TB|MB|mAh|MP|Hz|W|mm|cm|kg|inch|")\b/i',
    '/\b(?:OLED|AMOLED|LCD|IPS|NVMe|PCIe\s?\d(?:\.\d)?(?:x\d)?|Bluetooth\s?\d(?:\.\d)?|USB(?:-C)?\s?\d?(?:\.\d)?|(?<![\d.])5G|(?<![\d.])4G|NFC|Face ID|IPX\d|IP\d{2}|Wi-?Fi\s?\d?|A\d{2}\s?Pro|Snapdragon\s?\w+|Dimensity\s?\w+|Ryzen\s?\d|Core i\d)\b/i',
  ];
  foreach ($patterns as $p) {
    if (preg_match_all($p, $orig, $m)) foreach ($m[0] as $hit) {
      $hit = trim(preg_replace('/\s+/', ' ', $hit));
      if (!in_array($normalizeHighlight($hit), $specValues, true)
          && !in_array(strtolower($hit), array_map('strtolower', $out), true)) $out[] = $hit;
      if (count($out) >= 6) break 2;
    }
  }
  return array_slice($out, 0, 6);
}

function offer_description(array $r): array {
  $stored = trim(html_entity_decode(strip_tags((string)($r['description'] ?? '')), ENT_QUOTES, 'UTF-8'));
  $stored = clean_utf8($stored);
  $stored = trim(preg_replace('/\s*palv is not the seller[^.]*\./i','',$stored));
  $norm = fn($x) => preg_replace('/[^a-z0-9]+/', '', strtolower(clean_utf8((string)$x)));
  $isTitle = $norm($stored) !== '' && ($norm($stored) === $norm($r['title'] ?? '')
    || (function_exists('display_title') && $norm($stored) === $norm(display_title($r))));
  if (mb_strlen($stored) >= 40 && !$isTitle) return ['text' => mb_substr($stored, 0, 4000), 'source' => 'store'];
  $title = clean_utf8(function_exists('display_title') ? display_title($r) : (string)$r['title']);
  $merchant = clean_utf8((string)($r['merchant'] ?: 'the partner store'));
  $cat = clean_utf8((string)($r['category'] ?: ''));
  $specs = offer_specs($r);
  $sub = clean_utf8((string)($specs['Subcategory'] ?? ''));
  $orders = offer_orders($r);
  $ratingInfo = offer_rating($r);
  $rating = $ratingInfo ? $ratingInfo['label'] : '';
  $ratingKind = $ratingInfo ? $ratingInfo['kind'] : 'store';
  $hl = offer_highlights($r);
  $seed = abs(crc32((string)($r['id'] ?? $title)));
  $where = $sub ?: $cat;
  $openers = [
    $title . ($where ? ' for ' . strtolower($where) : '') . ', sold through ' . $merchant . '.',
    'A ' . strtolower($where ?: 'deal') . ' pick at ' . $merchant . ': ' . $title . '.',
    $title . ' — check the current ' . $merchant . ' offer before it changes.',
    'Compare this ' . $title . ' listing from ' . $merchant . ' with similar offers below.',
  ];
  $parts = [$openers[$seed % count($openers)]];
  if ($hl) $parts[] = 'Highlights from the listing: ' . implode(', ', $hl) . '.';
  $proof = [];
  if ($orders) $proof[] = number_format($orders) . ' recent orders on the store listing';
  if ($rating) $proof[] = $ratingKind . ' rating ' . $rating;
  if ($proof) $parts[] = ucfirst(implode('; ', $proof)) . '.';
  if (!empty($r['price'])) {
    $p = money((float)$r['price'], (string)($r['currency'] ?: 'USD'));
    $old = plausible_old($r['price'], $r['old_price'] ?? null);
    $disc = $old ? (int)round((1 - (float)$r['price'] / (float)$old) * 100) : 0;
    $parts[] = $disc >= 5
      ? 'Now ' . $p . ' at ' . $merchant . ', ' . $disc . '% under the ' . money((float)$old, (string)($r['currency'] ?: 'USD')) . ' list price in the feed.'
      : 'Listed at ' . $p . ' at ' . $merchant . '.';
  }
  $signal = price_signal($r);
  if ($signal && !empty($signal['label']) && ($signal['kind'] ?? '') === 'lowest')
    $parts[] = $signal['label'] . ' in palv price tracking.';
  $parts[] = 'Final price, shipping and taxes are confirmed at checkout on ' . $merchant . '.';
  return ['text' => implode(' ', $parts), 'source' => 'palv-summary'];
}

/* Lazily pull real detail (gallery/description/specs) from the source
   when an offer page is opened and the feed row is thin. Cached in the
   row; rechecked at most weekly. Failures stay honest and silent. */
function enrich_offer_detail(array $o): array {
  $descInfo = offer_description($o);
  $hasDesc = ($descInfo['source'] ?? '') === 'store';
  $hasGallery = count(offer_images($o)) > 1;
  $hasSpecs = count(array_filter(array_keys(offer_specs($o)), fn($k) => !preg_match('/^categor/i', (string)$k))) >= 2;
  $checked = strtotime((string)($o['detail_checked_at'] ?? '')) ?: 0;
  // Crawlers never trigger a live fetch of the store page: bot offer
  // crawls are what occupied every worker in the 2026-12-22 outage.
  // The scheduled video-sweep still enriches in the background.
  if (php_sapi_name() !== 'cli'
      && (trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) === ''
      || preg_match('/bot|crawl|spider|slurp|headless|meta-external|meta-webindexer|facebookexternalhit|gptbot|chatgpt|claude|perplexity|googlebot|bingbot|duckduck|yandex|baidu|applebot|amazonbot|bytespider|ccbot|semrush|ahrefs|mj12|dotbot|petalbot|python|curl|wget|httpclient|okhttp|go-http|libwww|scrapy|phantom|selenium|puppeteer|playwright|lighthouse|pagespeed|preview|fetcher|whatsapp|telegram|discord|twitterbot|linkedinbot|slackbot|embedly|pinterest|redditbot|ia_archiver|commoncrawl|dataforseo|screaming|sitebulb|actirise|sparteo|flashbid|adsbot|mediapartners|feedfetcher/i',
        (string)($_SERVER['HTTP_USER_AGENT'] ?? '')))) return $o;
  // One live enrich per offer at a time; twins serve the cached row.
  $enrichLock = null;
  if (php_sapi_name() !== 'cli') {
    $enrichLock = @fopen(palv_cache_dir() . '/enrich-' . (int)$o['id'] . '.lock', 'c');
    if ($enrichLock && !flock($enrichLock, LOCK_EX | LOCK_NB)) { fclose($enrichLock); return $o; }
    if (!api_rate_limit(30, 'enrich')) { if ($enrichLock) { flock($enrichLock, LOCK_UN); fclose($enrichLock); } return $o; }
  }
  try { return enrich_offer_detail_locked($o, $hasDesc, $hasGallery, $hasSpecs, $checked); }
  finally { if ($enrichLock) { flock($enrichLock, LOCK_UN); fclose($enrichLock); } }
}
function enrich_offer_detail_locked(array $o, bool $hasDesc, bool $hasGallery, bool $hasSpecs, int $checked): array {
  $thin = !$hasDesc || !$hasGallery || !$hasSpecs;
  if (!$thin && !empty($o['video'])) return $o;
  if ($checked > strtotime('2026-12-21T17:45:00Z') && $checked > time() - ($thin ? 86400 : 7 * 86400)) return $o;
  $desc = (string)($o['description'] ?? '');
  $images = offer_images($o);
  $specs = offer_specs($o);
  try {
    if (($o['source'] ?? '') === 'aliexpress' && !empty($o['external_id']) && getenv('ALIEXPRESS_APP_SECRET')) {
      [$items] = aliexpress_query('aliexpress.affiliate.productdetail.get',
        ['product_ids' => (string)$o['external_id'], 'page_no' => '1', 'page_size' => '1'], 6);
      foreach ($items as $it) {
        foreach (ali_images($it) as $u) $images[] = $u;
        $d = $it['product_description'] ?? $it['description'] ?? $it['detail'] ?? null;
        if (is_string($d) && mb_strlen(strip_tags($d)) > mb_strlen($desc)) $desc = $d;
        $specs = array_merge($specs, ali_specs($it));
        if (empty($o['video'])) $o['video'] = ali_video($it);
      }
    }
    if (($thin || empty($o['video'])) && !empty($o['url']) && str_starts_with((string)$o['url'], 'https://')) {
      $src = link_product((string)$o['url'], 6);
      if ($src) {
        if (!empty($src['description']) && mb_strlen($src['description']) > mb_strlen(trim(strip_tags($desc)))) $desc = $src['description'];
        foreach ((array)($src['images'] ?? []) as $u) $images[] = $u;
        if (!empty($src['image'])) $images[] = $src['image'];
        foreach ((array)($src['specs'] ?? []) as $k => $v) if (!isset($specs[$k])) $specs[$k] = $v;
        if (!empty($src['brand']) && empty($o['brand'])) $specs['Brand'] = $src['brand'];
        if (!empty($src['model']) && !isset($specs['Model'])) $specs['Model'] = $src['model'];
        if (empty($o['video']) && !empty($src['video'])) $o['video'] = $src['video'];
      }
    }
  } catch (Throwable $e) {}
  $images = array_values(array_unique(array_filter($images, fn($u) => valid_image_url($u))));
  try {
    db()->prepare("UPDATE offers SET description=?,images=?,specs=?,video=?,detail_checked_at=? WHERE id=?")
      ->execute([mb_substr($desc, 0, 8000), json_encode(array_slice($images, 0, 12)),
        json_encode($specs, JSON_UNESCAPED_UNICODE), valid_video_url($o['video'] ?? ''), gmdate('c'), (int)$o['id']]);
    $st = db()->prepare("SELECT * FROM offers WHERE id=?");
    $st->execute([(int)$o['id']]);
    $fresh = $st->fetch();
    if ($fresh) return $fresh;
  } catch (Throwable $e) {}
  return $o;
}

/* Stratified candidate pool for the showcase. Ordering candidates
   by updated_at alone meant the last import (one store, one locale)
   crowded out proven offers; the pool now unions fresh rows with
   rows carrying real signals (video, rating, orders, clicks), and
   PHP quality scoring decides who actually shows. */
function showcase_pool_rows(string $ship = ''): array {
  $ship = preg_match('/^[A-Z]{2}$/', strtoupper($ship)) ? strtoupper($ship) : '';
  $countrySql = '';
  if ($ship !== '') {
    $name = strtolower(locale_countries()[$ship][0] ?? $ship);
    $countrySql = " AND (lower(COALESCE(o.country,'')) IN ('','global','" . strtolower($ship) . "') OR lower(o.country) = " . db()->quote($name) . ")";
  }
  // Coarse gate only in SQL. hot_where_sql() adds ~80 instr(lower(title))
  // checks per row; over 3 pool queries on the full catalog that alone
  // took 10s under load (2026-12-22) and hot timed out in the frontend.
  // Junk/commercial filtering still happens in PHP via showcase_ok()
  // before anything is displayed, exactly as before.
  $base = "SELECT o.*, COALESCE(c7.n,0) clicks7, COALESCE(ca.n,0) clicks_all
     FROM offers o
     LEFT JOIN (SELECT offer_id, COUNT(*) n FROM clicks WHERE clicked_at >= datetime('now','-7 days') GROUP BY offer_id) c7 ON c7.offer_id=o.id
     LEFT JOIN click_agg ca ON ca.offer_id=o.id
     WHERE o.demo=0 AND o.type='product'
       AND o.image LIKE 'https://%' AND o.price>=15 AND o.price<=15000
       AND (o.old_price IS NULL OR o.old_price<=3*o.price)" . $countrySql;
  $queries = [
    $base . " ORDER BY o.updated_at DESC LIMIT 1600",
    $base . " AND (o.video LIKE 'https://%.mp4%' OR o.video LIKE 'https://%.webm%' OR o.video LIKE 'https://%.m3u8%'
      OR o.specs LIKE '%\"Recent orders\"%' OR o.specs LIKE '%\"Store rating\"%' OR o.specs LIKE '%\"Product rating\"%')
      ORDER BY o.updated_at DESC LIMIT 900",
    $base . " AND (COALESCE(c7.n,0) > 0 OR COALESCE(ca.n,0) > 0)
      ORDER BY COALESCE(c7.n,0) DESC, o.updated_at DESC LIMIT 400",
  ];
  $byId = [];
  foreach ($queries as $sql) {
    try { foreach (db()->query($sql)->fetchAll() as $r) $byId[(int)$r['id']] = $r; }
    catch (Throwable $e) {}
  }
  return array_values($byId);
}

/* ---------- dynamic hot deals ----------
   Stable quality ranking (offer_rank_score: real price-history
   drop, capped store discount, orders, rating, video, clicks,
   photo/title quality, price band, recency), then coherent
   curation in diversify_scored. The seed only swaps adjacent
   near-ties (score within 0.03) and rotates every 6 hours:
   it can never promote a weak offer over a proven one. */
function hot_deals(array $f): array {
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $offset = palv_offset($f['offset'] ?? 0, 1000);
  $bucket = (int)floor(time() / 21600); // 6-hour rotation
  // Personalized hot (Pietro 2026-12-22): only with analytics consent
  // (uid + interest cats + seen ids all come from the consented
  // on-device profile). Interest boosts matching offers, offers the
  // visitor already saw in hot are demoted so the row varies instead
  // of repeating the same set, and the rotation seed is per user per
  // 6-hour bucket. No consent = the plain public ranking, untouched.
  $uid = trim((string)($f['uid'] ?? ''));
  $personal = $uid !== '' && function_exists('palv_uid_valid') && palv_uid_valid($uid)
    && function_exists('palv_analytics_consent') && palv_analytics_consent()
    && (!function_exists('palv_uid_bind_check') || palv_uid_bind_check($uid, false));
  $interest = $personal ? array_values(array_filter(array_map(
    fn($c) => mb_strtolower(trim((string)$c)), explode(',', (string)($f['cats'] ?? ''))))) : [];
  $seenIds = $personal ? array_flip(array_filter(array_map('intval', explode(',', (string)($f['seen'] ?? ''))))) : [];
  $seed = isset($f['seed']) ? (int)$f['seed'] : ($personal ? crc32($uid . ':' . $bucket) : $bucket);
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $rows = showcase_pool_rows($ship);
  price_signal_preload($rows);
  $scored = [];
  $discountFreq = [];
  foreach ($rows as $r) {
    if (!showcase_ok($r)) continue;
    $d = store_discount_percent($r);
    if ($d >= 40) $discountFreq[intdiv($d, 5) * 5] = ($discountFreq[intdiv($d, 5) * 5] ?? 0) + 1;
  }
  foreach ($rows as $r) {
    if (!showcase_ok($r) || !country_ok($r, $ship) || !showcase_big_merchant($r)) continue;
    $signal = price_signal($r);
    if (store_discount_percent($r) < 10 && empty($signal['kind']) && (offer_orders($r) ?? 0) < 100) continue;
    $shipBoost = 0;
    if ($ship !== '') {
      $country = strtolower((string)$r['country']);
      if ($country === strtolower($ship) || $country === strtolower(locale_countries()[$ship][0] ?? '')) $shipBoost = 0.12;
      elseif ($country !== 'global' && $country !== '') $shipBoost = -0.08;
    }
    // No seed in the selection score: greedy curation would amplify
    // even a tiny jitter into a different block. Rotation is applied
    // afterwards, only swapping adjacent near-ties (below).
    $baseScore = offer_rank_score($r, (int)$r['clicks7'], (int)$r['clicks_all']) + $shipBoost;
    $score = $baseScore;
    if ($personal) {
      $hay = mb_strtolower(((string)($r['title'] ?? '')) . ' ' . ((string)($r['category'] ?? '')) . ' ' . ((string)($r['brand'] ?? '')));
      $boost = 0.0;
      foreach (array_slice($interest, 0, 6) as $term) {
        if (mb_strlen($term) >= 3 && str_contains($hay, $term)) $boost += 0.22;
      }
      $score += min(0.5, $boost);
      if (isset($seenIds[(int)$r['id']])) $score -= 0.45;
    }
    // A discount bucket shared by much of the catalog is a feed default.
    $disc = store_discount_percent($r);
    if ($disc >= 40 && empty($signal['kind'])) {
      $same = $discountFreq[intdiv($disc, 5) * 5] ?? 0;
      if ($same >= 12) { $pen = min(0.28, ($same - 11) * 0.012); $score -= $pen; $baseScore -= $pen; }
    }
    // Shape the API row only for the page actually returned, not for
    // the whole ranked pool; diversify reads the raw row.
    $hotMeta[(int)$r['id']] = [round($score, 3), (int)$r['clicks7'], $r];
    $scored[] = [$score, ['id' => (int)$r['id']], $r, $baseScore];
  }
  usort($scored, fn($a, $b) => ($b[0] <=> $a[0]) ?: ((int)$a[2]['id'] <=> (int)$b[2]['id']));
  // Quality cliff guard (Pietro 2026-12-21: hot deals bugado): in BR
  // the proven offers score ~2.3-2.8 while regional feed rows score
  // ~1.0, and the per-store caps in diversify pulled those weak rows
  // into the first blocks just to fill store variety (14 of 24 were
  // Shopinfo/PCYES gabinete/fonte at 10-15% off). Hot means proven:
  // nothing scoring under 60% of the best offer enters, however much
  // variety it would add. Weak rows stay in search/store pages.
  if ($scored) {
    $bestBase = max(array_map(fn($x) => $x[3] ?? $x[0], $scored));
    $floor = $bestBase * 0.6;
    $strong = array_values(array_filter($scored, fn($x) => ($x[3] ?? $x[0]) >= $floor));
    if (count($strong) >= 24) $scored = $strong;
  }
  // Coherent ordering is built once over the whole ranked list, so
  // offset/limit pages are stable slices of one order: load-more
  // blocks never repeat or skip offers. Merchant cap is wider here:
  // after the cliff guard a country may legitimately have one proven
  // platform, and forcing 2/store only re-imports weak rows.
  // Only the blocks this page can show: diversifying the whole
  // ~3k pool for 24 cards took 11s under load and the frontend
  // timed out ("Could not load offers", 2026-12-22). The head cap
  // keeps every offer that could reach these blocks; deeper
  // load-more offsets raise it. Order of the first blocks is
  // identical, diversify is deterministic from the head.
  $poolTotal = count($scored);
  $scored = array_slice($scored, 0, max(600, $offset + $limit * 4));
  $ordered = diversify_scored($scored, ['merchant_cap' => 4, 'relax_merchant_cap' => 6, 'cat_cap' => 4, 'relax_sub_cap' => 3,
    'max_blocks' => (int)ceil(($offset + $limit) / 4) + 2]);
  // 6-hour rotation: swap adjacent pairs inside a block only when
  // their quality scores are within 0.03. Same block, same caps,
  // same set of offers; a weak offer can never rotate in.
  $scoreById = [];
  foreach ($scored as $x) $scoreById[(int)$x[1]['id']] = $x[0];
  for ($b = 0; $b < count($ordered); $b += 12) {
    for ($i = $b; $i + 1 < min($b + 12, count($ordered)); $i += 2) {
      $a = $ordered[$i]; $c = $ordered[$i + 1];
      if (abs(($scoreById[(int)$a['id']] ?? 0) - ($scoreById[(int)$c['id']] ?? 0)) <= ($personal ? 0.18 : 0.03)
        && crc32($a['id'] . ':' . $c['id'] . ':' . $seed) % 2 === 0) {
        $ordered[$i] = $c; $ordered[$i + 1] = $a;
      }
    }
  }
  $total = $poolTotal;
  $out = [];
  foreach (array_slice($ordered, $offset, $limit) as $ph) {
    $m = $hotMeta[(int)$ph['id']];
    $row = api_offer_row($m[2]);
    $row['hot_score'] = $m[0];
    $row['clicks_7d'] = $m[1];
    $out[] = $row;
  }
  return ['offers' => $out, 'generated_at' => gmdate('c'),
    'rotation_bucket' => $bucket, 'seed' => $seed, 'next_rotation_seconds' => 21600 - (time() % 21600),
    'offset' => $offset, 'total' => $total, 'has_more' => ($offset + count($out)) < $total,
    'personalized' => $personal,
    'basis' => $personal ? 'hot deals tuned to your consented interests, already-seen offers demoted so the row varies' : 'public hot ranking, no profile',
    'ranking' => 'real price-history drop, capped store discount, orders, rating, video, 7-day clicks, photo/title quality and coherent category/price curation'];
}

/* ---------- home categories + recommendations ----------
   Categories only appear with real offers behind them. Recommendations
   use the visitor's own on-device history (categories sent by the
   browser from favorites/clicks) or, without history, real trending:
   7-day clicks and proven price-history drops. Never random filler. */
/* Quality score for an already-shaped api row (search/home paths
   that do not carry the raw DB row). Same signals, same weights
   family as offer_rank_score; deterministic, no seed. */
function api_row_quality_score(array $row): float {
  if (isset($row['rank_score']) && is_numeric($row['rank_score'])) return (float)$row['rank_score'];
  $disc = min(65, max(0, (int)($row['discount_percent'] ?? 0))) / 100;
  $score = $disc * 0.22;
  if ($disc >= 0.45) $score -= 0.18; // feed-default discount band
  $orders = offer_orders($row) ?? 0;
  $score += min(1.0, log1p($orders) / log(10000)) * 0.65;
  $rating = offer_rating($row);
  if ($rating) $score += ((float)$rating['quality'] - 0.45) * 0.34;
  if (!empty($row['video'])) $score += 0.12;
  $signal = $row['price_signal'] ?? null;
  if (is_array($signal) && !empty($signal['kind'])) $score += min(0.6, (($signal['drop_percent'] ?? 10) / 100)) * 1.7;
  $usd = price_usd_approx($row['price'] ?? 0, $row['currency'] ?? 'USD');
  $score += ($usd >= 20 && $usd <= 300 ? 0.32 : ($usd < 20 ? 0.1 : max(0.02, 0.32 - log10(max(1, $usd / 300)) * 0.24)));
  $title = (string)($row['original_title'] ?? $row['title'] ?? '');
  $len = mb_strlen($title);
  $score += ($len <= 70 ? 0.22 : max(0.03, 0.22 - ($len - 70) / 1000));
  $images = is_array($row['images'] ?? null) ? count($row['images']) : 0;
  $score += $images >= 3 ? 0.2 : ($images >= 1 ? 0.14 : 0.0);
  if (function_exists('merchant_fame_boost')) $score += merchant_fame_boost((string)($row['merchant'] ?? ''));
  return round($score, 4);
}

function home_categories(array $f = []): array {
  // Each category searches several subcategories and interleaves them
  // round-robin, so Gaming is not only controllers, Beauty not only
  // perfume and Sports not only sneakers/bicycles. A row only enters
  // when its title actually is that subcategory, its inferred category
  // matches, and its approximate-USD price is under the category cap.
  $defs = [
    ['slug' => 'audio', 'label' => 'Audio', 'subs' => ['wireless earbuds', 'headphones', 'bluetooth speaker', 'in-ear monitor']],
    ['slug' => 'watches', 'label' => 'Watches', 'subs' => ['smartwatch', 'wrist watch', 'fitness tracker']],
    ['slug' => 'electronics', 'label' => 'Electronics', 'subs' => ['laptop', 'smartphone', 'tablet', 'monitor', 'keyboard']],
    ['slug' => 'home', 'label' => 'Home', 'subs' => ['robot vacuum', 'air fryer', 'coffee maker', 'air purifier', 'desk lamp']],
    ['slug' => 'gaming', 'label' => 'Gaming', 'subs' => ['game controller', 'gaming headset', 'gaming keyboard', 'gaming mouse', 'gaming chair', 'handheld console', 'vr headset', 'gaming monitor']],
    ['slug' => 'beauty', 'label' => 'Beauty', 'subs' => ['perfume', 'skincare serum', 'makeup', 'hair dryer', 'electric toothbrush', 'sunscreen', 'hair straightener', 'nail kit']],
    ['slug' => 'sports', 'label' => 'Sports & outdoors', 'subs' => ['sneakers', 'bicycle', 'dumbbell', 'yoga mat', 'camping tent', 'fishing rod', 'massage gun', 'electric scooter', 'backpack', 'sunglasses']],
    ['slug' => 'cameras-drones', 'label' => 'Cameras & drones', 'subs' => ['action camera', 'digital camera', 'drone', 'gimbal']],
  ];
  $subPatterns = [
    'wireless earbuds' => '/\b(earbuds?|earphones?)\b/', 'headphones' => '/\b(headphones?|headset)\b/',
    'bluetooth speaker' => '/\b(speaker|soundbar)\b/', 'in-ear monitor' => '/\b(in-ear|iem|earphones?|earbuds?)\b/',
    'smartwatch' => '/\bsmart ?watch\b/', 'wrist watch' => '/\b(wrist ?watch|automatic watch|mechanical watch|watch)\b/',
    'fitness tracker' => '/\b(fitness tracker|activity tracker|smart ?watch)\b/',
    'laptop' => '/\b(laptop|notebook|macbook)\b/', 'smartphone' => '/\b(smartphone|iphone|galaxy|mobile phone)\b/',
    'tablet' => '/\b(tablet|ipad)\b/', 'monitor' => '/\bmonitor\b/', 'keyboard' => '/\bkeyboard\b/',
    'robot vacuum' => '/\b(robot vacuum|vacuum cleaner)\b/', 'air fryer' => '/\bair fryer\b/',
    'coffee maker' => '/\b(coffee maker|espresso machine|coffee machine)\b/',
    'air purifier' => '/\bair purifier\b/', 'desk lamp' => '/\b(desk lamp|table lamp|floor lamp)\b/',
    'game controller' => '/\b(game controller|gamepad|controller)\b/',
    'gaming headset' => '/\b(gaming headset|headset|headphones?)\b/',
    'gaming keyboard' => '/\bkeyboard\b/', 'gaming mouse' => '/\b(mouse)\b/',
    'gaming chair' => '/\b(gaming chair|chair)\b/', 'handheld console' => '/\b(handheld|console)\b/',
    'vr headset' => '/\b(vr headset|virtual reality|vr glasses)\b/', 'gaming monitor' => '/\bmonitor\b/',
    'perfume' => '/\b(perfume|eau de parfum|edp|fragrance)\b/',
    'skincare serum' => '/\b(skincare|serum|face cream|moisturizer)\b/',
    'makeup' => '/\b(makeup|lipstick|foundation|mascara|eyeshadow|blush)\b/',
    'hair dryer' => '/\bhair (dryer|blow dryer)\b/', 'electric toothbrush' => '/\btoothbrush\b/',
    'sunscreen' => '/\b(sunscreen|sun cream|spf)\b/', 'hair straightener' => '/\bhair straightener\b/',
    'nail kit' => '/\bnail (kit|drill|polish)\b/',
    'sneakers' => '/\b(sneakers?|running shoes|shoes)\b/', 'bicycle' => '/\b(bicycle|bike|e-bike|electric bike)\b/',
    'dumbbell' => '/\b(dumbbell|kettlebell|barbell)\b/', 'yoga mat' => '/\byoga mat\b/',
    'camping tent' => '/\b(camping tent|tent)\b/', 'fishing rod' => '/\bfishing rod\b/',
    'massage gun' => '/\bmassage gun\b/', 'electric scooter' => '/\b(electric scooter|scooter)\b/',
    'backpack' => '/\bbackpack\b/', 'sunglasses' => '/\bsunglasses\b/',
    'action camera' => '/\baction camera\b/', 'digital camera' => '/\b(digital camera|mirrorless camera|camera)\b/',
    'drone' => '/\bdrone\b/', 'gimbal' => '/\bgimbal\b/',
  ];
  $accessory = '/\b(cover|case|stand|holder|mount|bracket|tray|pump|inflator|bottle|mat|pad|motor|bulb|tamper|spray bottle|battery pack|charger|cable|adapter|replacement|spare|toy|toy set|roller wheel|fitness wheel|end caps|headlight)\b/i';
  $out = []; $usedIds = [];
  foreach ($defs as $d) {
    $buckets = [];
    foreach ($d['subs'] as $sub) {
      realtime_search($sub);
      $found = search_offers(['q' => $sub, 'limit' => 48, 'ship_country' => $f['ship_country'] ?? '']);
      $bucket = [];
      foreach ($found['offers'] ?? [] as $row) {
        $raw = $row;
        $raw['title'] = (string)($row['original_title'] ?? $row['title'] ?? '');
        if (!showcase_ok($raw, $d['slug']) || !showcase_big_merchant($row)) continue;
        if (!preg_match($subPatterns[$sub] ?? '/./', strtolower($raw['title']))) continue;
        // Accessories for a product are not the product. A yoga mat is
        // the exception: mat is the product in that subcategory.
        if ($sub !== 'yoga mat' && preg_match($accessory, $raw['title'])
          && !preg_match('/\b(robot vacuum|air fryer|coffee maker|espresso machine|smartphone|laptop|tablet|action camera|digital camera)\b/i', $raw['title'])) continue;
        if ($sub === 'bicycle' && preg_match('/\b(pump|mat|bottle|holder|cover|trainer|training)\b/i', $raw['title'])) continue;
        if ($sub === 'makeup' && preg_match('/\b(spray bottle|fridge|stand)\b/i', $raw['title'])) continue;
        $row['_sub'] = $sub;
        $bucket[] = $row;
      }
      // Global fallback: a category must not vanish for one country
      // just because local rows filled the search page and failed
      // showcase filters. Retry unfiltered and keep only global or
      // same-country rows, never another country's local offers.
      if (count($bucket) < 4 && !empty($f['ship_country'])) {
        $have = [];
        foreach ($bucket as $r0) $have[(int)$r0['id']] = 1;
        $found2 = search_offers(['q' => $sub, 'limit' => 48, 'ship_country' => '']);
        foreach ($found2['offers'] ?? [] as $row) {
          if (isset($have[(int)$row['id']])) continue;
          $cc = strtolower((string)($row['country'] ?? 'global'));
          $sc = strtoupper((string)($row['ship_country'] ?? ''));
          if ($cc !== 'global' && $cc !== '' && strtoupper($cc) !== strtoupper((string)$f['ship_country']) && $sc !== strtoupper((string)$f['ship_country'])) continue;
          $raw = $row;
          $raw['title'] = (string)($row['original_title'] ?? $row['title'] ?? '');
          if (!showcase_ok($raw, $d['slug']) || !showcase_big_merchant($row)) continue;
          if (!preg_match($subPatterns[$sub] ?? '/./', strtolower($raw['title']))) continue;
          if ($sub !== 'yoga mat' && preg_match($accessory, $raw['title'])
            && !preg_match('/\b(robot vacuum|air fryer|coffee maker|espresso machine|smartphone|laptop|tablet|action camera|digital camera)\b/i', $raw['title'])) continue;
          $row['_sub'] = $sub;
          $bucket[] = $row;
        }
      }
      if ($bucket) $buckets[] = $bucket;
    }
    // Quality first, then coherent curation: max 2 per store and
    // 2 per subcategory in the row of 12, subcategory pairs grouped
    // with a price ladder (diversify_scored), repeated feed-default
    // discount buckets capped, and no offer repeated across home
    // category rows. Caps relax only inside diversify_scored when
    // a row cannot fill otherwise (e.g. Watches has 3 subcategories).
    $candidates = [];
    foreach ($buckets as $bucket) foreach ($bucket as $row) {
      if (isset($usedIds[(int)$row['id']])) continue;
      $raw = $row;
      $raw['title'] = (string)($row['original_title'] ?? $row['title'] ?? '');
      // Cap by what the product is, not which search bucket found
      // it (earbuds found via "in-ear monitor" are still earbuds).
      $raw['_sub'] = offer_subcategory($raw);
      $candidates[] = [api_row_quality_score($row), $row, $raw];
    }
    usort($candidates, fn($a, $b) => ($b[0] <=> $a[0]) ?: ((int)$a[1]['id'] <=> (int)$b[1]['id']));
    $capped = []; $deferred = []; $perDiscount = [];
    foreach ($candidates as $c) {
      $discBucket = intdiv((int)($c[1]['discount_percent'] ?? 0), 5) * 5;
      if ($discBucket >= 40 && ($perDiscount[$discBucket] ?? 0) >= 5) { $deferred[] = $c; continue; }
      $perDiscount[$discBucket] = ($perDiscount[$discBucket] ?? 0) + 1;
      $capped[] = $c;
    }
    $offers = array_slice(
      diversify_scored(array_merge($capped, $deferred),
        ['block' => 12, 'merchant_cap' => 2, 'sub_cap' => 2, 'cat_cap' => 12,
         'relax_merchant_cap' => 2, 'relax_sub_cap' => 3, 'max_blocks' => 1]),
      0, 12);
    foreach ($offers as &$row) { unset($row['_sub']); $usedIds[(int)$row['id']] = 1; }
    unset($row);
    if (count($offers) < 4) continue;
    $out[] = ['slug' => $d['slug'], 'label' => $d['label'],
      'href' => '/deals/' . $d['slug'], 'offers' => $offers];
  }
  return ['categories' => $out];
}

function recommendation_merge_page(array $primary,array $fallback,int $offset,int $limit):array{
  $seen=[];$merged=[];
  foreach(array_merge($primary['offers']??[],$fallback['offers']??[]) as $row){
    $k=preg_replace('/[^a-z0-9]+/','',substr(strtolower((string)($row['title']??'')),0,70));
    if(isset($seen['id'.($row['id']??'')])||($k!==''&&isset($seen[$k])))continue;
    $seen['id'.($row['id']??'')]=1;if($k!=='')$seen[$k]=1;
    $merged[]=$row;
    if(count($merged)>=$limit+1)break;
  }
  $hasMore=count($merged)>$limit||!empty($primary['has_more'])||!empty($fallback['has_more']);
  $page=array_slice($merged,0,$limit);
  $primary['offers']=$page;$primary['offset']=$offset;$primary['has_more']=$hasMore;
  $primary['total']=max((int)($primary['total']??0),(int)($fallback['total']??0),$offset+count($page)+($hasMore?1:0));
  $primary['total_is_estimate']=true;
  return $primary;
}

function recommendations(array $f): array {
  // Top-up: a short personalized row (Gorse >=4 but <limit, or a
  // thin interest-category search) used to return as-is, so items
  // simply went missing from Recommended. Fill the rest from the
  // deterministic trending ranking, deduped by id/title.
  $topUp = function (array $primary) use ($f): array {
    $limit = min(60, max(1, (int)($f['limit'] ?? 12)));
    $offset = palv_offset($f['offset'] ?? 0, 1000);
    if (count($primary['offers'] ?? []) >= $limit) return $primary;
    $fb = $f; $fb['uid'] = ''; $fb['cats'] = ''; $fb['offset'] = $offset;
    $fb['limit'] = min(60, $limit + 13); $fb['_no_topup'] = 1;
    $fallback = recommendations($fb);
    return recommendation_merge_page($primary,$fallback,$offset,$limit);
  };
  $gorse = function_exists('gorse_recommendations') ? gorse_recommendations($f) : null;
  if ($gorse !== null) return !empty($f['_no_topup'])?$gorse:$topUp($gorse);
  $limit = min(60, max(1, (int)($f['limit'] ?? 12)));
  $offset = palv_offset($f['offset'] ?? 0, 1000);
  $collect = min(120, $offset + $limit + 24);
  $cats = array_values(array_filter(array_map(
    fn($c) => preg_replace('/[^a-z0-9 ]/', '', strtolower(trim((string)$c))),
    explode(',', (string)($f['cats'] ?? '')))));
  $offers = []; $seen = [];
  $push = function ($row) use (&$offers, &$seen, $collect) {
    $k = preg_replace('/[^a-z0-9]+/', '', substr(strtolower((string)$row['title']), 0, 70));
    if (isset($seen[$k]) || isset($seen['id' . $row['id']]) || count($offers) >= $collect) return;
    $seen[$k] = 1; $seen['id' . $row['id']] = 1; $offers[] = $row;
  };
  if ($cats) {
    foreach (array_slice($cats, 0, 4) as $c) {
      if (strlen($c) < 3) continue;
      $found = search_offers(['q' => $c, 'limit' => 36, '_no_semantic' => 1, 'ship_country' => $f['ship_country'] ?? '']);
      foreach ($found['offers'] ?? [] as $row) {
        $raw = $row; $raw['title'] = (string)($row['original_title'] ?? $row['title'] ?? '');
        if (showcase_ok($raw) && showcase_big_merchant($row)) $push($row);
      }
    }
    if ($offers) {
      // Rank by the same quality signals, then curate coherently;
      // search order alone used to decide the whole row.
      $scoredCats = array_map(function ($row) {
        $raw = $row; $raw['title'] = (string)($row['original_title'] ?? $row['title'] ?? '');
        return [api_row_quality_score($row), $row, $raw];
      }, $offers);
      $offers = diversify_scored($scoredCats);
      $primary=['offers' => array_slice($offers, $offset, $limit), 'offset' => $offset, 'total' => count($offers), 'has_more' => ($offset + $limit) < count($offers), 'basis' => 'your favorites and clicks on this device'];
      return !empty($f['_no_topup'])?$primary:$topUp($primary);
    }
  }
  // No history: same stable quality ranking as hot deals over the
  // stratified pool, fully deterministic.
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $rows = showcase_pool_rows($ship);
  price_signal_preload($rows);
  // Anonymous context guess: no profile, no tracking. Rank by what is
  // trending in the selected country right now — category momentum
  // from aggregate clicks, plus the quality score below.
  $catTrend = [];
  foreach ($rows as $r) {
    if (!country_ok($r, $ship)) continue;
    $c = strtolower((string)($r['category'] ?? ''));
    if ($c !== '') $catTrend[$c] = ($catTrend[$c] ?? 0) + (int)($r['clicks7'] ?? 0);
  }
  $maxTrend = max(1, ...array_values($catTrend ?: [1]));
  $scored = [];
  foreach ($rows as $r) {
    if (!showcase_ok($r) || !country_ok($r, $ship) || !showcase_big_merchant($r)) continue;
    $score = offer_rank_score($r, (int)$r['clicks7'], (int)($r['clicks_all'] ?? 0))
      + 12 * (($catTrend[strtolower((string)($r['category'] ?? ''))] ?? 0) / $maxTrend);
    $recMeta[(int)$r['id']] = $r;
    $scored[] = [$score, ['id' => (int)$r['id']], $r];
  }
  usort($scored, fn($a, $b) => ($b[0] <=> $a[0]) ?: ((int)$a[2]['id'] <=> (int)$b[2]['id']));
  // Same head cap as hot: never diversify the whole pool for one row.
  $scored = array_slice($scored, 0, max(400, $collect * 4));
  foreach (diversify_scored($scored, ['max_blocks' => (int)ceil($collect / 4) + 2]) as $ph) { if (count($offers) >= $collect) break; $push(api_offer_row($recMeta[(int)$ph['id']])); }
  return ['offers' => array_slice($offers, $offset, $limit), 'offset' => $offset, 'total' => count($offers), 'has_more' => ($offset + $limit) < count($offers), 'basis' => 'trending in your country, proven price drops, no profile'];
}

/* ---------- keyword-true search ----------
   A result must actually match the keyword as a word in title, brand
   or category. Substring accidents ("oi" inside "Noise") never count,
   and an empty result stays empty with suggestions instead of being
   filled with random products. */
function search_tokens(string $q): array {
  $q = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', clean_utf8($q)) ?: $q);
  $stop = ['the','and','for','with','de','do','da','para','com','um','uma','oi','ola','hello','hi','hey','best','melhor','cheap','barato'];
  $syn = ['tech' => ['laptop','smartphone','tablet','earbuds','headphones','smartwatch','camera','drone','electronics','computer','monitor','keyboard'],
    'technology' => ['laptop','smartphone','tablet','earbuds','headphones','smartwatch','camera','drone','electronics'],
    'electronics' => ['laptop','smartphone','tablet','earbuds','headphones','smartwatch','camera','drone','computer'],
    'audio' => ['earbuds','headphones','speaker'], 'gaming' => ['controller','console','gaming','headset','keyboard','mouse','chair','vr'], 'beauty' => ['perfume','skincare','makeup','serum','sunscreen','hair'], 'sports' => ['sneakers','bicycle','dumbbell','yoga','tent','fishing','scooter','backpack'],
    'fone' => ['earbuds','headphones','earphones'], 'fones' => ['earbuds','headphones'],
    'celular' => ['smartphone','phone'], 'relogio' => ['watch','smartwatch'],
    'aspirador' => ['vacuum'], 'robo' => ['robot'], 'notebook' => ['laptop'],
    'tenis' => ['sneakers','shoes'], 'oculos' => ['sunglasses','glasses'],
    'mochila' => ['backpack'], 'cadeira' => ['chair'], 'mesa' => ['desk','table'],
    // Multilingual product words (PT/ES/FR/DE/IT/NL/PL/TR): catalog
    // titles are mostly English, so pneu must find tire.
    'pneu' => ['tire','tyre'], 'pneus' => ['tire','tyre'], 'neumatico' => ['tire','tyre'],
    'llanta' => ['tire','tyre','wheel'], 'reifen' => ['tire','tyre'], 'pneumatico' => ['tire','tyre'],
    'banden' => ['tire','tyre'], 'opona' => ['tire','tyre'], 'lastik' => ['tire','tyre'],
    'geladeira' => ['refrigerator','fridge'], 'nevera' => ['refrigerator','fridge'],
    'fogao' => ['stove','cooktop'], 'microondas' => ['microwave'], 'panela' => ['pan','pot','cooker'],
    'sofa' => ['sofa','couch'], 'cama' => ['bed'], 'colchao' => ['mattress'],
    'roupa' => ['clothing','shirt','dress'], 'vestido' => ['dress'], 'camisa' => ['shirt'],
    'calca' => ['pants','trousers'], 'sapato' => ['shoes'], 'zapatos' => ['shoes'],
    'chaussures' => ['shoes'], 'schuhe' => ['shoes'], 'scarpe' => ['shoes'],
    'perfume' => ['perfume','fragrance'], 'maquiagem' => ['makeup'], 'batom' => ['lipstick'],
    'brinquedo' => ['toy'], 'juguete' => ['toy'], 'jouet' => ['toy'], 'spielzeug' => ['toy'],
    'bicicleta' => ['bicycle','bike'], 'velo' => ['bicycle','bike'], 'fahrrad' => ['bicycle','bike'],
    'carro' => ['car'], 'coche' => ['car'], 'voiture' => ['car'], 'auto' => ['car'],
    'moto' => ['motorcycle'], 'capacete' => ['helmet'], 'casco' => ['helmet'],
    'computador' => ['computer','laptop'], 'ordenador' => ['computer','laptop'],
    'teclado' => ['keyboard'], 'clavier' => ['keyboard'], 'tastatur' => ['keyboard'],
    'tela' => ['screen','display','monitor'], 'pantalla' => ['screen','display'],
    'ecran' => ['screen','display'], 'bildschirm' => ['screen','monitor'],
    'carregador' => ['charger'], 'cargador' => ['charger'], 'chargeur' => ['charger'],
    'bateria' => ['battery'], 'pilha' => ['battery'], 'baterie' => ['battery'],
    'lampada' => ['lamp','light','bulb'], 'lampara' => ['lamp','light'],
    'ventilador' => ['fan'], 'ar' => ['air'], 'condicionado' => ['conditioner'],
    'chuveiro' => ['shower'], 'ducha' => ['shower'], 'torneira' => ['faucet','tap'],
    'ferramenta' => ['tool'], 'herramienta' => ['tool'], 'furadeira' => ['drill'],
    'parafuso' => ['screw'], 'chave' => ['wrench','key'], 'martelo' => ['hammer'],
    'relogio' => ['watch','smartwatch'], 'montre' => ['watch'], 'uhr' => ['watch'],
    'bolsa' => ['bag','handbag'], 'sac' => ['bag'], 'tasche' => ['bag'],
    'garrafa' => ['bottle'], 'botella' => ['bottle'], 'bouteille' => ['bottle'],
    'copo' => ['cup','glass'], 'prato' => ['plate'], 'talher' => ['cutlery'],
    'toalha' => ['towel'], 'lencol' => ['sheet','bedding'], 'cobertor' => ['blanket'],
    'travesseiro' => ['pillow'], 'almohada' => ['pillow'], 'oreiller' => ['pillow'],
    'escova' => ['brush'], 'pente' => ['comb'], 'secador' => ['dryer'],
    'barbeador' => ['shaver','razor'], 'afeitadora' => ['shaver'],
    'guarda' => ['wardrobe'], 'armario' => ['wardrobe','cabinet'],
    'janela' => ['window'], 'porta' => ['door'], 'parede' => ['wall']];
  $tokens = [];
  foreach (preg_split('/[^a-z0-9]+/', $q) ?: [] as $w) {
    if (strlen($w) < 3 || in_array($w, $stop, true)) continue;
    // Generic topic words never match by themselves: "tech" must not
    // pull a "high-tech broom" or "tech fleece" pants. Only the real
    // product keywords they expand to can match.
    if (!in_array($w, ['tech','technology','electronics','audio','gaming','beauty','sports'], true)) $tokens[] = $w;
    foreach ($syn[$w] ?? [] as $s) $tokens[] = $s;
  }
  return array_values(array_unique($tokens));
}

function token_variants(string $w): array {
  $v = [$w];
  if (str_ends_with($w, 'ies') && strlen($w) > 4) $v[] = substr($w, 0, -3) . 'y';
  if (str_ends_with($w, 'es') && strlen($w) > 4) $v[] = substr($w, 0, -2);
  if (str_ends_with($w, 's') && strlen($w) > 3) $v[] = substr($w, 0, -1);
  else $v[] = $w . 's';
  return array_values(array_unique($v));
}

function word_hit(string $haystack, string $token): bool {
  foreach (token_variants($token) as $v) {
    if (preg_match('/(?<![a-z0-9])' . preg_quote($v, '/') . '(?![a-z0-9])/', $haystack)) return true;
  }
  return false;
}

/* Generic topic queries ("tech") mean the real category, not the word
   in a title: "Tech Fleece" sweatpants / outdoor vest are clothing,
   never tech. Shared by SQLite and Typesense paths. */
function search_topic_guard(string $q, array $r): bool {
  $phrase = strtolower($q);
  if (!preg_match('/\b(tech|technology|electronics)\b/', $phrase)) return true;
  $title = strtolower((string)($r['title'] ?? ''));
  $cat = strtolower((string)($r['category'] ?? ''));
  if (preg_match('/clothing|apparel|fashion|men|women|shoes|jewelry|beauty|health|toys|home & garden|kitchen|sports & entertainment/', $cat)
    && !preg_match('/electronic|computer|phone|audio|camera|drone|gaming/', $cat)) return false;
  if (preg_match('/\b(sweatpants|pants|trousers|jeans|jacket|coat|vest|shirt|t-shirt|hoodie|sweater|dress|skirt|shorts|fleece|corduroy|underwear|socks|gloves|hat|cap)\b/', $title)) return false;
  $inferred = function_exists('inferred_showcase_category') ? inferred_showcase_category($r) : 'general';
  if (in_array($inferred, ['audio','electronics','gaming','watches','cameras-drones'], true)) return true;
  if (preg_match('/electronic|computer|phone|audio|camera|drone|gaming|consumer electronics/', $cat)) return true;
  foreach (search_tokens($q) as $t) if (word_hit($title, $t) || word_hit($cat, $t)) return true;
  return false;
}

function search_offers_sqlite(array $f): array {
  $q = trim((string)($f['q'] ?? ''));
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $sort = (string)($f['sort'] ?? 'recommended');
  $offset = palv_offset($f['offset'] ?? 0, 1000);
  $suggestions = ['wireless earbuds', 'smartwatch', 'laptop', 'robot vacuum', 'drone', 'headphones'];
  $tokens = search_tokens($q);
  if (!$tokens) {
    return ['query' => $q, 'offers' => [], 'total' => 0, 'suggestions' => $suggestions,
      'note' => 'Type a product keyword, brand or model.'];
  }
  $run = function () use ($tokens, $q, $limit, $offset, $sort, $f) {
    $likes = []; $args = [];
    foreach (array_slice($tokens, 0, 8) as $t) { $likes[] = "(lower(title) LIKE ? ESCAPE '\\' OR lower(category) LIKE ? ESCAPE '\\' OR lower(brand) LIKE ? ESCAPE '\\')"; $pat = palv_like_pattern($t); array_push($args, $pat, $pat, $pat); }
    $type = !empty($f['type']) ? " AND type='" . preg_replace('/[^a-z]/', '', (string)$f['type']) . "'" : '';
    $st = db()->prepare("SELECT * FROM offers WHERE demo=0$type AND " . availability_where_sql() . " AND (" . implode(' OR ', $likes) . ") ORDER BY updated_at DESC LIMIT 400");
    $st->execute($args);
    $phrase = strtolower($q);
    $need = count($tokens) >= 3 ? 2 : 1;
    $scored = [];
    foreach ($st->fetchAll() as $r) {
      $title = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$r['title']) ?: (string)$r['title']);
      $brand = strtolower((string)$r['brand']);
      $cat = strtolower((string)$r['category']);
      $hits = 0; $score = 0;
      foreach ($tokens as $t) {
        if (word_hit($title, $t)) { $hits++; $score += 10; }
        elseif (word_hit($brand, $t)) { $hits++; $score += 8; }
        elseif (word_hit($cat, $t)) { $hits++; $score += 5; }
      }
      if ($hits < $need) continue;
      // Quality floor for products: same bar as hot deals, so cheap
      // accessory junk never fills category/search pages.
      if (($r['type'] ?? 'product') === 'product' && !quality_ok((string)$r['title'], $r['price'], $r['old_price'])) continue;
      // Wrong-category guard for electronics-style queries: clothing,
      // home cleaning and similar never belong in tech results even
      // when a keyword slips into the title.
      if (!search_topic_guard($q, $r)) continue;
      if (count($tokens) > 1 && str_contains($title, $phrase)) $score += 15;
      $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
      if ($ship !== '') {
        if (!country_ok($r, $ship)) continue;
        $rc = strtolower((string)$r['country']);
        if ($rc === strtolower($ship) || $rc === strtolower(locale_countries()[$ship][0] ?? '')) $score += 6;
        elseif ($rc === 'global' || $rc === '') $score += 1;
      }
      $old = plausible_old($r['price'], $r['old_price']);
      if ($old && $r['price']) $score += min(6, ($old - $r['price']) / $old * 8);
      $ageH = max(0, (time() - (strtotime((string)$r['updated_at']) ?: time())) / 3600);
      $score += exp(-$ageH / 168) * 2;
      $row = api_offer_row($r);
      $row['relevance'] = round($score, 2);
      $scored[] = [$score, $row];
    }
    // Deduplicate identical listings (same title + price) from feeds.
    $seenD = []; $deduped = [];
    foreach ($scored as $x) {
      $k = preg_replace('/[^a-z0-9]+/', '', substr(strtolower($x[1]['title']), 0, 70));
      if (isset($seenD[$k])) continue;
      $seenD[$k] = 1; $deduped[] = $x;
    }
    $scored = $deduped;
    if ($sort === 'price') usort($scored, fn($a, $b) => ($a[1]['price'] ?? 1e9) <=> ($b[1]['price'] ?? 1e9));
    elseif ($sort === 'offers' || $sort === 'discount') usort($scored, fn($a, $b) => ($b[1]['discount_percent'] <=> $a[1]['discount_percent']) ?: ($b[0] <=> $a[0]));
    else usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
    return [array_map(fn($x) => $x[1], array_slice($scored, $offset, $limit)), count($scored)];
  };
  [$offers, $total] = $run();
  if ($offset === 0 && $total < 4) {
    // Local catalog does not cover it: ask AliExpress with the exact
    // keyword, then re-run the same relevance filter on what arrived.
    realtime_search($q);
    [$offers, $total] = $run();
  }
  return ['query' => $q, 'offers' => $offers, 'total' => $total,
    'offset' => $offset, 'has_more' => ($offset + count($offers)) < $total,
    'suggestions' => $total ? [] : $suggestions,
    'note' => $total ? 'Results match the keyword in title, brand or category.'
      : 'No relevant offers for that keyword yet. Nothing random was substituted.'];
}

/* ---------- store pages /stores/{loja} ----------
   One page per merchant in the local catalog: best right now (same
   rank score as hot deals), biggest store discounts, trending by real
   feed orders, real coupons only, and sale events only inside their
   real calendar window (11.11, 12.12, Black Friday, Cyber Monday) —
   never an invented event or date. */
function store_sale_event(string $merchant): ?array {
  $y = (int)gmdate('Y'); $now = time();
  $bf = strtotime('fourth friday of november ' . $y . ' UTC');
  $events = [];
  if (preg_match('/aliexpress|alibaba|geekbuying|sunsky|banggood|dhgate|shein|shopee/i', $merchant)) {
    $events[] = ['name' => '11.11 sale', 'starts_at' => "$y-11-11", 'ends_at' => "$y-11-11"];
    $events[] = ['name' => '12.12 sale', 'starts_at' => "$y-12-12", 'ends_at' => "$y-12-12"];
  }
  $events[] = ['name' => 'Black Friday', 'starts_at' => gmdate('Y-m-d', $bf), 'ends_at' => gmdate('Y-m-d', $bf)];
  $events[] = ['name' => 'Cyber Monday', 'starts_at' => gmdate('Y-m-d', $bf + 3 * 86400), 'ends_at' => gmdate('Y-m-d', $bf + 3 * 86400)];
  foreach ($events as $e) {
    $start = strtotime($e['starts_at'] . ' UTC'); $end = strtotime($e['ends_at'] . ' UTC') + 86400;
    // Show from 45 days before until the day ends; outside that, nothing.
    if ($now >= $start - 45 * 86400 && $now < $end) {
      $e['live'] = $now >= $start;
      $e['days_until'] = max(0, (int)ceil(($start - $now) / 86400));
      return $e;
    }
  }
  return null;
}
function api_store(string $slugIn, array $f): array {
  $slugIn = slug($slugIn);
  $merchant = null;
  foreach (db()->query("SELECT DISTINCT merchant FROM offers WHERE demo=0 AND merchant<>''")->fetchAll() as $r) {
    if (slug((string)$r['merchant']) === $slugIn) { $merchant = (string)$r['merchant']; break; }
  }
  if ($merchant === null) return ['error' => 'store not found'];
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $st = db()->prepare("SELECT o.*, COALESCE(c7.n,0) clicks7, COALESCE(ca.n,0) clicks_all FROM offers o
    LEFT JOIN (SELECT offer_id, COUNT(*) n FROM clicks WHERE clicked_at >= datetime('now','-7 days') GROUP BY offer_id) c7 ON c7.offer_id=o.id
    LEFT JOIN click_agg ca ON ca.offer_id=o.id
    WHERE o.demo=0 AND o.merchant=? ORDER BY o.updated_at DESC LIMIT 1200");
  $st->execute([$merchant]);
  // All real offer types belong on the store page: travel/service
  // merchants (Aviasales, GetYourGuide, Travelking...) have no
  // type='product' rows and some have no price, so filtering either
  // emptied their pages while the sitemap still listed them.
  // showcase_ok still gates products; non-products pass it as-is.
  $allRows = []; $rows = [];
  foreach ($st->fetchAll() as $r) {
    if (!showcase_ok($r)) continue;
    $allRows[] = $r;
    if ($ship !== '' && !country_ok($r, $ship)) continue;
    $rows[] = $r;
  }
  // Country-locked feeds (e.g. Joom ES, Friopeças BR, Intertop UA)
  // would render an empty store page for every other visitor. Fall
  // back to the store's real offers and flag it, so the page can say
  // shipping/availability is confirmed at the store instead of
  // pretending the store has nothing.
  $shipFallback = false;
  if ($ship !== '' && !$rows && $allRows) { $rows = $allRows; $shipFallback = true; }
  $best = $rows;
  usort($best, fn($a, $b) => offer_rank_score($b, (int)$b['clicks7'], (int)$b['clicks_all']) <=> offer_rank_score($a, (int)$a['clicks7'], (int)$a['clicks_all']));
  $discount = array_values(array_filter($rows, fn($r) => store_discount_percent($r) > 0));
  usort($discount, fn($a, $b) => (store_discount_percent($b) <=> store_discount_percent($a)) ?: (offer_rank_score($b) <=> offer_rank_score($a)));
  $trending = array_values(array_filter($rows, fn($r) => (offer_orders($r) ?? 0) >= 1000));
  usort($trending, fn($a, $b) => (offer_orders($b) ?? 0) <=> (offer_orders($a) ?? 0));
  $cats = []; $catLabels = [];
  foreach ($rows as $r) {
    $c = inferred_showcase_category($r);
    if ($c === 'general' || $c === '') {
      // Title inference missed (Gamesporium, Budynok ihrashok...):
      // use the real feed category instead of no category chips.
      $feed = trim((string)($r['category'] ?? ''));
      if ($feed === '' || strcasecmp($feed, 'general') === 0) continue;
      $c = slug($feed); $catLabels[$c] = $feed;
    }
    $cats[$c] = ($cats[$c] ?? 0) + 1;
  }
  arsort($cats);
  $catOut = [];
  $labels=['audio'=>'Audio','watches'=>'Watches','gaming'=>'Gaming','beauty'=>'Beauty','sports'=>'Sports','cameras-drones'=>'Cameras & drones','home'=>'Home','electronics'=>'Electronics','tools'=>'Tools','fashion'=>'Fashion'];
  foreach ($cats as $c => $n) { $catOut[] = ['slug' => slug($c), 'label' => $labels[$c] ?? $catLabels[$c] ?? ucfirst($c), 'offers' => $n]; if (count($catOut) >= 8) break; }
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $offset = palv_offset($f['offset'] ?? 0, 1000);
  $page = array_map('api_offer_row', array_slice($best, $offset, $limit));
  $coupons = function_exists('api_coupons') ? array_values(array_filter(api_coupons(['merchant' => $merchant, 'limit' => 50]),
    fn($c) => slug((string)($c['merchant'] ?? '')) === $slugIn && !empty($c['code']))) : [];
  return [
    'store' => ['name' => $merchant, 'slug' => $slugIn, 'url' => 'https://palv.org/stores/' . $slugIn,
      'offers' => count($rows), 'categories' => $catOut,
      'max_discount_percent' => $discount ? store_discount_percent($discount[0]) : 0,
      'trending' => count($trending),
      'ship_country' => $ship !== '' ? $ship : null, 'ship_fallback' => $shipFallback,
      'updated_at' => $rows ? max(array_column($rows, 'updated_at')) : null],
    'ship_fallback' => $shipFallback,
    'event' => store_sale_event($merchant),
    'coupons' => $coupons,
    'best' => array_map('api_offer_row', array_slice($best, 0, 12)),
    'biggest_discounts' => array_map('api_offer_row', array_slice($discount, 0, 12)),
    'trending_offers' => array_map('api_offer_row', array_slice($trending, 0, 12)),
    'offers' => $page, 'total' => count($best), 'offset' => $offset,
    'has_more' => ($offset + count($page)) < count($best),
    'generated_at' => gmdate('c'),
  ];
}

/* Store circles for the home: real catalog stores for the selected
   country, real max discount from feed prices, nothing invented. */
function api_stores(array $f): array {
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $rows = db()->query("SELECT merchant, country, price, old_price, title, category, image, images, description, specs, availability, currency, type FROM offers WHERE demo=0 AND type='product' AND merchant<>'' AND merchant<>'Alibaba' ORDER BY updated_at DESC LIMIT 8000")->fetchAll();
  $stores = [];
  foreach ($rows as $r) {
    if ($ship !== '' && !country_ok($r, $ship)) continue;
    if (!showcase_ok($r)) continue;
    $m = (string)$r['merchant'];
    $stores[$m] ??= ['name' => $m, 'slug' => slug($m), 'offers' => 0, 'max_discount' => 0];
    $stores[$m]['offers']++;
    $d = store_discount_percent($r);
    if ($d > $stores[$m]['max_discount'] && $d <= 90) $stores[$m]['max_discount'] = $d;
  }
  $stores = array_values(array_filter($stores, fn($s) => $s['offers'] >= 4));
  usort($stores, fn($a, $b) => ($b['offers'] <=> $a['offers']) ?: ($b['max_discount'] <=> $a['max_discount']));
  return ['stores' => array_slice($stores, 0, 18), 'country' => $ship ?: null];
}
