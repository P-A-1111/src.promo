<?php
declare(strict_types=1);
/* Typesense search + ranking score + short display titles.
   Original feed titles stay in offers.title (indexed, SEO); display
   uses short_title (LLM offline, validated) or the rule fallback.
   If Typesense is down every path falls back to the SQLite search. */

function short_title_rule(array $r): string {
  $title = clean_utf8((string)($r['title'] ?? ''));
  if (($r['type'] ?? 'product') !== 'product') return $title;
  if (preg_match('/headphones? in the watch of bracelets?/i', $title)) return '2-in-1 Watch Earbuds';
  if (mb_strlen($title) <= 58) return preg_replace('/\bAdator\b/i','Adapter',$title);
  $t = $title;
  // Known machine-translated Alibaba phrasing, normalized without
  // inventing specs: earbuds stored in a watch/bracelet.
  if (preg_match('/headphones? in the watch of bracelets?/i', $t)) return '2-in-1 Watch Earbuds';
  $t = preg_replace('/\bAdator\b/i', 'Adapter', $t);
  // Drop bracketed promo and trailing marketing clauses.
  $t = preg_replace('/\[[^\]]*\]|\([^)]*(sale|hot|new|free shipping|gift)[^)]*\)/i', ' ', $t);
  $t = preg_replace('/\b(black friday|christmas|holiday gift|hot sale|free shipping|best seller|new arrival|upgraded version|202[0-9] new)\b/i', ' ', $t);
  // First clause carries brand + model + what it is; the rest is stuffing.
  $parts = preg_split('/[,;|]/', $t) ?: [$t];
  $head = trim($parts[0]);
  if (str_word_count($head) < 4 && isset($parts[1])) $head .= ' ' . trim($parts[1]);
  // Cut compatibility / audience stuffing tails.
  $head = preg_replace('/\s+(for|compatible with|fit for|suitable for)\s+(iphone|android|ios|pc|macbook|laptop|desktop|home|car|men|women|adult|kids|children|gamer|gaming|switch|ps[45]|xbox).*$/i', '', $head);
  $head = preg_replace('/\s+with\s+(screen|display|remote control|tripod|battery|fast charging|bluetooth|wifi|wi-fi).*$/i', '', $head);
  // Dedupe repeated words (SSD SSD, Drone Drone).
  $words = preg_split('/\s+/', trim($head)) ?: [];
  $seen = []; $out = [];
  foreach ($words as $w) {
    $k = strtolower(preg_replace('/[^a-z0-9]/i', '', $w));
    if ($k !== '' && isset($seen[$k]) && !preg_match('/^[0-9]/', $k)) continue;
    $seen[$k] = 1; $out[] = $w;
  }
  $head = implode(' ', $out);
  // Cap at ~8 words / 60 chars on a word boundary, no dangling glue.
  $words = preg_split('/\s+/', $head) ?: [];
  if (count($words) > 9) $words = array_slice($words, 0, 9);
  $head = implode(' ', $words);
  while (mb_strlen($head) > 62 && str_contains($head, ' ')) $head = preg_replace('/\s+\S+$/', '', $head);
  $head = preg_replace('/\s+(for|with|and|the|a|an|to|of|in|on)$/i', '', trim($head));
  $brand = clean_utf8((string)($r['brand'] ?? ''));
  if ($brand !== '' && mb_strlen($brand) <= 24 && stripos($head, $brand) === false) $head = $brand . ' ' . $head;
  return mb_strlen($head) >= 8 ? $head : mb_substr($title, 0, 60);
}

function display_title(array $r): string {
  $s = clean_utf8((string)($r['short_title'] ?? ''));
  if ($s !== '' && ($r['short_title_hash'] ?? '') === md5((string)($r['title'] ?? ''))) return $s;
  return short_title_rule($r);
}

/* Ranking nota: real history drop > store discount (capped) > clicks >
   price band that actually sells > title quality > recency.
   Junk / fake-discount listings are penalised, never boosted. */
/* Bigger, well-known platforms first in the showcase (Pietro
   2026-12-21): a bounded boost by merchant recognition, never an
   invented offer and never enough to rescue a weak row. */
function merchant_fame_boost(string $merchant): float {
  $m = strtolower($merchant);
  foreach (['aliexpress' => 0.34, 'amazon' => 0.34, 'shopee' => 0.3, 'shein' => 0.28,
    'geekbuying' => 0.24, 'joom' => 0.2, 'spartoo' => 0.18, 'acer' => 0.2,
    'g-star' => 0.18, 'chicme' => 0.14, 'kenwood' => 0.16, 'brinox' => 0.14,
    'nadula' => 0.12, 'colorway' => 0.1, 'gamesporium' => 0.1] as $k => $v) {
    if (str_contains($m, $k)) return $v;
  }
  return 0.0;
}
function offer_rank_score(array $r, int $clicks7 = 0, int $clicksAll = 0): float {
  $price = (float)($r['price'] ?? 0);
  if ($price <= 0) return 0.0;
  $usd = function_exists('price_usd_approx') ? price_usd_approx($price, $r['currency'] ?? 'USD') : $price;
  $old = plausible_old($price, $r['old_price'] ?? null);
  $disc = $old ? ($old - $price) / $old : 0;
  $realDrop = 0;
  $signal = function_exists('price_signal') ? price_signal($r) : null;
  $hasRealSignal = $signal && !empty($signal['kind']);
  if ($hasRealSignal) {
    $realDrop = min(0.6, (($signal['drop_percent'] ?? 10) / 100));
    if ($signal['kind'] === 'lowest') $realDrop += 0.08;
  }
  // Store-declared discounts around 50% are the AliExpress default, not
  // evidence. Without our own price history they earn little, and the
  // exact repeated 45-65% band is actively penalised below.
  $storeDisc = $hasRealSignal ? min(0.5, $disc) : min(0.28, $disc * 0.45);
  $trend = min(1.0, log1p($clicks7 * 3 + $clicksAll) / log(50));
  $orders = function_exists('offer_orders') ? (offer_orders($r) ?? 0) : 0;
  $sales = min(1.0, log1p($orders) / log(10000));
  // Real rating only (product before store); absence is neutral,
  // a genuinely poor rating is a small penalty, never invented.
  $rating = function_exists('offer_rating') ? offer_rating($r) : null;
  $ratingTerm = $rating ? ((float)$rating['quality'] - 0.45) * 0.34 : 0.0;
  // A real product video is a curation signal worth surfacing, but
  // bounded: it can lift a good offer, not rescue a weak one.
  $videoTerm = (function_exists('valid_video_url') && valid_video_url($r['video'] ?? '') !== '') ? 0.12 : 0.0;
  // Price band in approximate USD: 20-300 sells; cheap and dear decay.
  $band = $usd < 20 ? 0.3 : ($usd <= 300 ? 1.0 : max(0.05, 1.0 - log10($usd / 300) * 0.75));
  $title = (string)($r['title'] ?? '');
  $short = function_exists('display_title') ? display_title($r) : $title;
  $len = mb_strlen($title);
  $titleQ = $len <= 70 ? 1.0 : max(0.15, 1.0 - ($len - 70) / 220);
  if (mb_strlen($short) >= 12 && mb_strlen($short) <= 65) $titleQ = min(1.0, $titleQ + 0.12);
  if (preg_match('/\b(repair|replacement|spare|adapter|converter|cable|case cover|toy set|toy|cover|stand|holder|mount|bracket|pump|inflator|motor|bulb|tamper|mattress)\b/i', $title)
    && !preg_match('/\b(robot vacuum|air fryer|coffee maker|smartphone|laptop|tablet|headphones?|earbuds?)\b/i', $title)) $titleQ *= 0.4;
  $image = (string)($r['image'] ?? '');
  $imageQ = ($image !== '' && $image !== '/fallback.svg' && str_starts_with($image, 'https://')) ? 1.0 : 0.15;
  $gallery = json_decode((string)($r['images'] ?? ''), true);
  if (is_array($gallery) && count($gallery) >= 3) $imageQ = min(1.0, $imageQ + 0.1);
  $ageH = max(0, (time() - (strtotime((string)($r['updated_at'] ?? '')) ?: time())) / 3600);
  $recency = exp(-$ageH / 168);
  $t = strtolower($title . ' ' . (string)($r['category'] ?? ''));
  $catBoost = preg_match('/laptop|smartphone|headphone|earbuds|smart ?watch|camera|vacuum|tablet|drone|electronic/', $t) ? 0.08 : 0;
  $score = $realDrop * 1.7 + $storeDisc * 0.5 + $trend * 0.5 + $sales * 0.65 + $band * 0.32
    + $titleQ * 0.22 + $imageQ * 0.18 + $recency * 0.16 + $catBoost + $ratingTerm + $videoTerm
    + merchant_fame_boost((string)($r['merchant'] ?? ''));
  if (!$hasRealSignal && $disc >= 0.45 && $disc <= 0.68) $score -= 0.22;
  if (!$hasRealSignal && $disc > 0.68) $score -= 0.3;
  if (function_exists('is_commercial_offer') && is_commercial_offer($r)) $score -= 1.2;
  if (function_exists('offer_is_out_of_stock') && offer_is_out_of_stock($r)) return 0.0;
  if (function_exists('showcase_ok') && !showcase_ok($r)) $score *= 0.18;
  if (!quality_ok($title, $price, $r['old_price'] ?? null)) $score *= 0.25;
  return round(max(0.0, $score), 4);
}

function ts_cfg(): array {
  return ['url' => rtrim((string)(getenv('TYPESENSE_URL') ?: 'http://host.docker.internal:8108'), '/'),
    'key' => (string)(getenv('TYPESENSE_API_KEY') ?: '')];
}

function ts_http(string $method, string $path, $body = null, int $timeout = 4): ?array {
  $cfg = ts_cfg();
  if ($cfg['key'] === '') return null;
  $headers = ['X-TYPESENSE-API-KEY: ' . $cfg['key'], 'Content-Type: application/json'];
  $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => $timeout,
    'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0,
    'content' => $body === null ? '' : (is_string($body) ? $body : json_encode($body))]]);
  $raw = @file_get_contents($cfg['url'] . $path, false, $ctx, 0, 16777216);
  if ($raw === false) return null;
  $status = 0;
  foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $status = (int)$m[1];
  return ['status' => $status, 'raw' => $raw, 'json' => json_decode($raw, true)];
}

function ts_collection_schema(string $name): array {
  return ['name' => $name, 'enable_nested_fields' => false, 'fields' => [
    ['name' => 'title', 'type' => 'string'],
    ['name' => 'short_title', 'type' => 'string'],
    ['name' => 'brand', 'type' => 'string', 'facet' => true, 'optional' => true],
    ['name' => 'category', 'type' => 'string', 'facet' => true],
    ['name' => 'merchant', 'type' => 'string', 'facet' => true],
    ['name' => 'country', 'type' => 'string', 'facet' => true],
    ['name' => 'type', 'type' => 'string', 'facet' => true],
    ['name' => 'price', 'type' => 'float', 'sort' => true],
    ['name' => 'old_price', 'type' => 'float', 'optional' => true],
    ['name' => 'discount', 'type' => 'int32', 'sort' => true],
    ['name' => 'rank_score', 'type' => 'float', 'sort' => true],
    ['name' => 'quality', 'type' => 'bool', 'facet' => true],
    ['name' => 'updated_at', 'type' => 'int64', 'sort' => true],
  ], 'default_sorting_field' => 'rank_score'];
}

function ts_synonyms(string $collection): void {
  $sets = [
    ['fone', 'fones', 'earbuds', 'earphones', 'headphones', 'headphone'],
    ['celular', 'smartphone', 'phone'],
    ['relogio', 'watch', 'smartwatch'],
    ['notebook', 'laptop'],
    ['aspirador', 'vacuum'],
    ['tenis', 'sneakers', 'shoes'],
    ['mochila', 'backpack'],
    ['cadeira', 'chair'],
    ['oculos', 'sunglasses', 'glasses'],
    ['controle', 'controller', 'gamepad'],
    ['carregador', 'charger'],
    ['caixa de som', 'speaker'],
  ];
  foreach ($sets as $i => $syn) {
    ts_http('PUT', '/collections/' . $collection . '/synonyms/palv-' . $i, ['synonyms' => $syn]);
  }
}

/* Full reindex into a fresh collection, alias swap, old collection
   dropped. Catalog is small; this is atomic from the reader side. */
function ts_sync(): array {
  $cfg = ts_cfg();
  if ($cfg['key'] === '') return ['typesense', 'skipped: TYPESENSE_API_KEY not set', 0];
  $lock = @fopen(palv_cache_dir() . '/palv-ts-sync.lock', 'c');
  if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) return ['typesense', 'skipped: reindex already running', 0];
  try { return ts_sync_locked(); }
  finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
}
function ts_sync_locked(): array {
  $health = ts_http('GET', '/health', null, 3);
  if (!$health || $health['status'] !== 200) return ['typesense', 'unreachable, SQLite fallback stays', 0];
  $name = 'offers_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));
  $created = ts_http('POST', '/collections', ts_collection_schema($name), 10);
  if (!$created || $created['status'] >= 300) return ['typesense', 'create failed ' . ($created['status'] ?? 'net'), 0];
  // Chunked: full-catalog fetchAll + one giant import body OOM-killed
  // the 128MB worker once the catalog passed ~21k offers.
  $ok = 0; $offset = 0;
  while (true) {
    $rows = db()->query(
      "SELECT o.id,o.title,o.brand,o.category,o.merchant,o.country,o.type,o.price,o.old_price,o.updated_at,o.specs,o.video,o.image,o.description,o.short_title, COALESCE(c7.n,0) clicks7, COALESCE(ca.n,0) clicks_all
       FROM offers o
       LEFT JOIN (SELECT offer_id, COUNT(*) n FROM clicks WHERE clicked_at >= datetime('now','-7 days') GROUP BY offer_id) c7 ON c7.offer_id=o.id
       LEFT JOIN click_agg ca ON ca.offer_id=o.id
       WHERE o.demo=0 AND COALESCE(NULLIF(lower(o.availability),''),'unknown') NOT IN ('out_of_stock','discontinued','stale') ORDER BY o.id LIMIT 2000 OFFSET " . $offset)->fetchAll();
    if (!$rows) break;
    $lines = [];
    foreach ($rows as $r) {
      $price = $r['price'] !== null ? (float)$r['price'] : 0.0;
      $old = plausible_old($price, $r['old_price']);
      $lines[] = json_encode([
        'id' => (string)$r['id'],
        'title' => clean_utf8((string)$r['title']),
        'short_title' => display_title($r),
        'brand' => clean_utf8((string)($r['brand'] ?? '')),
        'category' => clean_utf8((string)($r['category'] ?? 'general')),
        'merchant' => clean_utf8((string)($r['merchant'] ?? '')),
        'country' => strtolower((string)($r['country'] ?? 'global')),
        'type' => (string)($r['type'] ?? 'product'),
        'price' => $price,
        'old_price' => $old !== null ? (float)$old : 0.0,
        'discount' => ($old && $price) ? (int)round(100 - $price / $old * 100) : 0,
        'rank_score' => offer_rank_score($r, (int)$r['clicks7'], (int)$r['clicks_all']),
        'quality' => ($r['type'] ?? 'product') !== 'product' || quality_ok((string)$r['title'], $r['price'], $r['old_price']),
        'updated_at' => strtotime((string)$r['updated_at']) ?: time(),
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $imp = ts_http('POST', '/collections/' . $name . '/documents/import?action=upsert',
      implode("\n", $lines), 60);
    unset($rows, $lines);
    if (!$imp || $imp['status'] >= 300) {
      ts_http('DELETE', '/collections/' . $name);
      return ['typesense', 'import failed ' . ($imp['status'] ?? 'net'), 0];
    }
    foreach (explode("\n", trim($imp['raw'])) as $l) {
      $j = json_decode($l, true);
      if (!empty($j['success'])) $ok++;
    }
    $offset += 2000;
  }
  ts_synonyms($name);
  $alias = ts_http('PUT', '/aliases/offers', ['collection_name' => $name], 10);
  if (!$alias || $alias['status'] >= 300) {
    ts_http('DELETE', '/collections/' . $name);
    return ['typesense', 'alias failed ' . ($alias['status'] ?? 'net'), 0];
  }
  // Drop superseded collections, keep the live one.
  $cols = ts_http('GET', '/collections', null, 5);
  foreach (($cols['json'] ?? []) as $c) {
    $cn = (string)($c['name'] ?? '');
    if ($cn !== $name && str_starts_with($cn, 'offers_')) ts_http('DELETE', '/collections/' . $cn);
  }
  return ['typesense', 'ok indexed=' . $ok . ' collection=' . $name, $ok];
}

function ts_fetch_search_hits(array $params, int $offset, int $wanted): ?array {
  $wanted = min(1000, max(1, $wanted));
  $hits = []; $found = 0; $cursor = max(0, $offset); $first = true; $partial = false; $complete = false;
  while (count($hits) < $wanted) {
    $batch = min(250, $wanted - count($hits));
    // Offset pagination only: sending page=1 together with offset makes
    // Typesense 29 ignore the offset and repeat the first batch on every
    // loop, so any window above 250 hits was filled with duplicates.
    $page = $params; $page['offset'] = $cursor; $page['per_page'] = $batch; unset($page['page']);
    $res = ts_http('GET', '/collections/offers/documents/search?' . http_build_query($page), null, 3);
    if (!$res || $res['status'] !== 200 || !is_array($res['json'])) {
      if ($first) return null;
      $partial = true;
      break;
    }
    if ($first) { $found = (int)($res['json']['found'] ?? 0); $first = false; }
    $batchHits = $res['json']['hits'] ?? [];
    if (!is_array($batchHits) || !$batchHits) {
      if ($cursor < $found) $partial = true;
      else $complete = true;
      break;
    }
    foreach ($batchHits as $hit) $hits[] = $hit;
    $got = count($batchHits);
    $cursor += $got;
    if ($cursor >= $found) { $complete = true; break; }
    if ($got < $batch) { $partial = true; break; }
  }
  return ['hits' => $hits, 'found' => $found, 'partial' => $partial, 'complete' => $complete];
}

function ts_search_offers(array $f, bool $suggest = false): ?array {
  $q = trim((string)($f['q'] ?? ''));
  $tokens = search_tokens($q);
  if (!$tokens) return null;
  $limit = $suggest ? 6 : (isset($f['_candidate_limit'])
    ? min(1000, max(1, (int)$f['_candidate_limit']))
    : min(50, max(1, (int)($f['limit'] ?? 24))));
  $offset = $suggest ? 0 : max(0, (int)($f['offset'] ?? 0));
  $sort = (string)($f['sort'] ?? 'recommended');
  $sortBy = $sort === 'price' ? 'price:asc'
    : (($sort === 'discount' || $sort === 'offers') ? 'discount:desc,_text_match:desc'
    : '_text_match:desc,rank_score:desc');
  $type = !empty($f['type']) ? strtolower((string)preg_replace('/[^a-z]/i', '', (string)$f['type'])) : '';
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? $f['country_code'] ?? '')), 0, 2));
  $category = trim((string)($f['category'] ?? ''));
  $phrase = strtolower($q);
  $deviceQuery = preg_match('/\b(iphone|galaxy|pixel|smartphone|phone|ipad|tablet|laptop|macbook)\b/', $phrase)
    && !preg_match('/\b(cable|case|charger|controller|gamepad|cover|stand|holder|adapter)\b/', $phrase);
  // Device queries report the post-filter total, so every page must read the
  // same candidate window. The public pipeline always asks for offset 0 and a
  // window of up to 1,000 hits here; the requested page is sliced later from
  // the blended list, so total stays fixed while the offset changes.
  $fixedDeviceWindow = $deviceQuery && !$suggest && isset($f['_candidate_limit']);
  if ($fixedDeviceWindow) { $offset = 0; $limit = 1000; }
  $filter = 'quality:=true && price:>=15' . ($type ? ' && type:=' . $type : '')
    . ($ship !== '' ? ' && country:=[global,' . strtolower($ship) . ']' : '');
  $genericTopic = (bool)preg_match('/\b(tech|technology|electronics|audio|gaming|beauty|sports)\b/', strtolower($q));
  // Synonym-expanded query (pneu/reifen/llanta -> tire): search each
  // expanded token and merge, same as generic topics.
  $qWords = array_filter(preg_split('/[^a-z0-9]+/', strtolower(iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$q) ?: $q)) ?: [], fn($w) => strlen($w) >= 3);
  if (count($tokens) > count($qWords)) $genericTopic = true;
  $params = [
    // "tech" alone matches "Tech Fleece" clothing in Typesense; query
    // the expanded real product keywords instead.
    'q' => $genericTopic ? implode(' ', $tokens) : $q,
    'query_by' => 'short_title,title,brand,category,merchant',
    'query_by_weights' => '6,4,5,2,1',
    'num_typos' => $suggest ? 1 : 2,
    'prefix' => 'true',
    'prioritize_exact_match' => 'true',
    'prioritize_token_position' => 'true',
    'filter_by' => $filter,
    'sort_by' => $sortBy,
    'per_page' => min(250, $limit + 36), // headroom for dedupe/accessory/topic guard
    'offset' => $offset,
  ];
  if ($genericTopic) {
    // One query per expanded keyword, merged by rank: a single
    // multi-word Typesense query behaves like AND and returns ~nothing.
    $hits = []; $found = 0; $seenIds = [];
    $sumFound = 0; $fetchedCount = 0; $maxTokenFound = 0;
    $allTokenResultsComplete = true; $partial = false;
    // The per-token read window grows with the requested offset so later
    // pages can be filled. The announced total, however, must not depend on
    // that window: the dedupe ratio is estimated from a fixed sample (the
    // first $samplePerToken hits of every token, the same sample page 0
    // reads), otherwise the total shown would change as the visitor pages
    // down (sports US 890 at offset 0 vs 869 at offset 96).
    $samplePerToken = $suggest ? 4 : min(1000, max(1, (int)ceil(124 / max(1, count($tokens)))));
    $sampleIds = []; $sampleFetched = 0;
    // Every page reads the same fixed window per token (the whole accessible
    // cap split across the tokens). A window that grew with the offset pulled
    // new hits into the union and re-sorted it, pushing items already shown
    // on earlier pages further down, so the same offer came back on a later
    // page (sports US: 474 items, 414 unique). With a fixed window the union
    // and its order are the same on every page and each page is a slice of it.
    $perToken = $suggest ? 4 : min(1000, max(12, (int)ceil(1000 / max(1, count($tokens)))));
    foreach ($tokens as $tok) {
      $tp = $params; $tp['q'] = $tok; $tp['offset'] = 0;
      $tr = ts_fetch_search_hits($tp, 0, $perToken);
      if (!$tr) { $allTokenResultsComplete = false; $partial = true; continue; }
      if (!empty($tr['partial'])) { $allTokenResultsComplete = false; $partial = true; }
      if (empty($tr['complete'])) $allTokenResultsComplete = false;
      $tokenFound = (int)$tr['found'];
      $tokenFetched = count($tr['hits']);
      $sumFound += $tokenFound;
      $fetchedCount += $tokenFetched;
      $maxTokenFound = max($maxTokenFound, $tokenFound);
      if ($tokenFetched < $tokenFound) $allTokenResultsComplete = false;
      foreach ($tr['hits'] as $h) {
        $id = (int)$h['document']['id'];
        if (isset($seenIds[$id])) continue;
        $seenIds[$id] = 1; $hits[] = $h;
      }
      foreach (array_slice($tr['hits'], 0, $samplePerToken) as $h) {
        $sampleFetched++;
        $sampleIds[(int)$h['document']['id']] = 1;
      }
    }
    // `found` is per-token in Typesense, while results are a deduplicated
    // union. Use its exact size when all token result sets were fetched;
    // otherwise estimate the unseen union from the observed overlap of the
    // fixed sample and keep each token's reported count as a lower bound.
    $uniqueFound = count($seenIds);
    $sampleUnique = count($sampleIds);
    $estimate = $sampleFetched > 0 ? (int)ceil($sumFound * $sampleUnique / $sampleFetched) : 0;
    if ($allTokenResultsComplete && $sampleFetched >= $fetchedCount) $found = $uniqueFound;
    else $found = max($uniqueFound, $maxTokenFound, $estimate);
    usort($hits, fn($a, $b) => ((($b['document']['rank_score'] ?? 0) <=> ($a['document']['rank_score'] ?? 0)))
      ?: ((int)$a['document']['id'] <=> (int)$b['document']['id']));
    $hits = array_slice($hits, $offset);
    $complete = $allTokenResultsComplete && !$partial;
  } else {
    $res = ts_fetch_search_hits($params, $offset, min(1000, $limit + 36));
    if (!$res) return null;
    $hits = $res['hits'];
    $found = (int)$res['found'];
    $partial = !empty($res['partial']);
    $complete = !empty($res['complete']);
  }
  if (!$hits) {
    $partialEmpty = $partial && $found > 0;
    return ['query' => $q, 'offers' => [], 'total' => $partialEmpty ? $found : 0, 'offset' => $offset,
      'has_more' => false, 'partial' => $partial, 'truncated' => $partialEmpty,
      '_complete' => $partialEmpty ? false : $complete, '_offers_limited' => false,
      '_valid_beyond' => 0,
      'engine' => 'typesense',
      'suggestions' => ['wireless earbuds', 'smartwatch', 'laptop', 'robot vacuum', 'drone', 'headphones'],
      'note' => $partialEmpty ? search_note('partial', $f['lang'] ?? null) : search_note('no_results', $f['lang'] ?? null)];
  }
  $ids = array_map(fn($h) => (int)$h['document']['id'], $hits);
  $in = implode(',', array_map('intval', $ids));
  $byId = [];
  foreach (db()->query("SELECT * FROM offers WHERE id IN ($in) AND demo=0 AND COALESCE(NULLIF(lower(availability),''),'unknown') NOT IN ('out_of_stock','discontinued','stale')") as $r) $byId[(int)$r['id']] = $r;
  $offers = []; $seen = []; $offersLimited = false; $validBeyond = 0;
  foreach ($hits as $hitIndex => $h) {
    $r = $byId[(int)$h['document']['id']] ?? null;
    if (!$r) continue;
    if (($r['type'] ?? 'product') === 'product' && !quality_ok((string)$r['title'], $r['price'], $r['old_price'])) continue;
    if ($type !== '' && stripos((string)($r['type'] ?? 'product'), $type) === false) continue;
    if ($ship !== '' && function_exists('country_ok') && !country_ok($r, $ship)) continue;
    if ($category !== '' && stripos((string)($r['category'] ?? ''), $category) === false) continue;
    if (function_exists('search_topic_guard') && !search_topic_guard($q, $r)) continue;
    // "iphone" must not surface cables/controllers as the product.
    if ($deviceQuery && preg_match('/\b(cable|charging cable|phone case|case cover|controller|gamepad|gamepads|joystick|charger|charging|power bank|screen protector|holder|stand|adapter|rig|trigger|for iphone|for galaxy|for pixel|compatible with)\b/i', (string)$r['title'])) continue;
    $k = preg_replace('/[^a-z0-9]+/', '', substr(strtolower((string)$r['title']), 0, 70));
    if (isset($seen[$k])) continue;
    $seen[$k] = 1;
    // One offer that passes every filter after the requested limit was
    // already filled tells the caller the pool does not end here: the window
    // is what cut it. Stop at the first one to keep the loop short.
    if (count($offers) >= $limit) { $validBeyond = 1; break; }
    $row = api_offer_row($r);
    $row['rank_score'] = $h['document']['rank_score'] ?? null;
    $offers[] = $row;
  }
  $offersLimited = $validBeyond > 0;
  return ['query' => $q, 'offers' => $offers, 'total' => $deviceQuery ? count($offers) : max($found, count($offers)),
    'offset' => $offset, 'has_more' => ($offset + count($offers)) < $found,
    'partial' => $partial, 'truncated' => $partial,
    '_complete' => $complete, '_offers_limited' => $offersLimited,
    '_valid_beyond' => $validBeyond,
    '_device_cut' => $fixedDeviceWindow && $found > count($hits),
    // Generic topics read one fixed window per token (the same on every
    // page), so a non-partial read is already the widest pool this search
    // can reach: no later page can grow the union, and reaching its end is
    // final (closes with the partial note instead of an extra empty page).
    '_window_final' => $genericTopic && !$partial,
    'engine' => 'typesense', 'suggestions' => $offers ? [] : ['wireless earbuds', 'smartwatch', 'laptop'],
    'note' => $offers ? search_note('found', $f['lang'] ?? null) : search_note('no_results', $f['lang'] ?? null)];
}

/* Keyword engine shared by the public API and MCP, with realtime refresh
   only on an ordinary first-page search when the catalog is thin. */
function search_offers_keyword(array $f): array {
  $q = trim((string)($f['q'] ?? ''));
  if (!search_tokens($q)) return search_offers_sqlite($f);
  $ts = ts_search_offers($f);
  if ($ts !== null) {
    if (($f['offset'] ?? 0) == 0 && $ts['total'] < 4 && empty($f['_no_realtime'])) {
      realtime_search($q); // import-mode only; reindex is CLI/cron (ts_sync), never request-triggered
      $ts2 = ts_search_offers($f);
      if ($ts2 !== null && $ts2['total'] > $ts['total']) $ts = $ts2;
    }
    return $ts;
  }
  return search_offers_sqlite($f);
}

/* Public search entry: both API and MCP use this same Typesense/SQLite
   plus semantic pipeline. Semantic pages are slices of one stable ranked
   candidate window, rather than a keyword-only query after page one. */
function search_offers(array $f): array {
  unset($f['_candidate_limit']); // never trust a caller-supplied internal window
  if (isset($f['type']) && is_scalar($f['type'])) {
    $type = strtolower((string)preg_replace('/[^a-z]/i', '', (string)$f['type']));
    if ($type === '') unset($f['type']); else $f['type'] = $type;
  }
  if (isset($f['category']) && is_scalar($f['category'])) {
    $category = trim(mb_substr((string)$f['category'], 0, 80));
    if ($category === '') unset($f['category']); else $f['category'] = $category;
  }
  $hasShip = trim((string)($f['ship_country'] ?? '')) !== '' || trim((string)($f['country_code'] ?? '')) !== '';
  if (!$hasShip && isset($f['country']) && is_scalar($f['country']) && trim((string)$f['country']) !== '') {
    $country = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)$f['country']), 0, 2));
    if (strlen($country) === 2 && isset(locale_countries()[$country])) $f['ship_country'] = $country;
  }
  $q = trim((string)($f['q'] ?? ''));
  if ($q !== '' && function_exists('translate_query_live')) {
    $en = translate_query_live($q);
    if ($en !== $q) { $f['q'] = $en; $q = $en; }
  }
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $offset = max(0, (int)($f['offset'] ?? 0));
  $f['limit'] = $limit; $f['offset'] = $offset;
  if (empty($f['_no_semantic']) && function_exists('semantic_blend_search') && search_tokens($q)) {
    $candidateLimit = min(1000, max(100, $offset + $limit));
    $candidateF = $f;
    $candidateF['limit'] = $candidateLimit;
    $candidateF['offset'] = 0;
    $candidateF['_candidate_limit'] = $candidateLimit;
    if ($offset > 0) $candidateF['_no_realtime'] = 1;
    else unset($candidateF['_no_realtime']);
    $result = search_offers_keyword($candidateF);
    $result['_candidate_window_limit'] = $candidateLimit;
    $blended = semantic_blend_search($result, $f);
    // The page reached the end of the accessible pool inside a read window
    // that did not cover every announced hit. Confirm once with the widest
    // window that still fits the accessible cap (up to 1,000 hits, or the
    // announced total when smaller): only a complete read (or the 1,000-hit
    // window) proves the next page can only be empty, because filters can
    // drop hits inside a narrow window while valid offers still exist beyond
    // it. If the pool grows, the page keeps has_more=true and the next page
    // delivers the new offers; if it really ends here (white US 765/800,
    // home US 490/586), the last page with offers already closes the list
    // (has_more=false, truncated=true and the partial note) instead of an
    // extra empty click.
    if (!empty($blended['_pool_tail'])) {
      $announced = (int)($blended['total'] ?? 0);
      $wider = min(1000, max(100, (int)($blended['offset'] ?? 0) + count($blended['offers'] ?? []) + $limit, $announced));
      if ($wider > $candidateLimit) {
        $candidateF['limit'] = $wider;
        $candidateF['_candidate_limit'] = $wider;
        $result2 = search_offers_keyword($candidateF);
        $result2['_candidate_window_limit'] = $wider;
        $result2['_confirm_read'] = true;
        $blended = semantic_blend_search($result2, $f);
      }
    }
    unset($blended['_candidate_window_limit'], $blended['_complete'], $blended['_offers_limited'], $blended['_device_cut'], $blended['_pool_tail'], $blended['_confirm_read'], $blended['_valid_beyond'], $blended['_window_final']);
    return $blended;
  }
  $out = search_offers_keyword($f);
  if (!isset($out['truncated'])) $out['truncated'] = false;
  unset($out['_complete'], $out['_offers_limited'], $out['_device_cut'], $out['_valid_beyond'], $out['_window_final']);
  return $out;
}

function suggest_offers(array $f): array {
  $q = trim((string)($f['q'] ?? ''));
  if ($q !== '' && function_exists('translate_query_live')) $q = translate_query_live($q);
  if (mb_strlen($q) < 2) return ['query' => $q, 'suggestions' => []];
  $ts = ts_search_offers(['q' => $q, 'ship_country' => $f['ship_country'] ?? ''], true);
  $src = $ts['offers'] ?? null;
  if ($src === null) {
    $src = search_offers_sqlite(['q' => $q, 'limit' => 6, 'ship_country' => $f['ship_country'] ?? ''])['offers'] ?? [];
  }
  if (empty($src) && mb_strlen($q) >= 5 && function_exists('db')) {
    // Typo tolerance when Typesense is down (Humidifer -> humidifier):
    // whole-word search misses it, so match a title prefix directly.
    try {
      $prefix = mb_strtolower(mb_substr(trim(preg_split('/\s+/', $q)[0]), 0, max(5, mb_strlen($q) - 2)));
      $st = db()->prepare("SELECT * FROM offers WHERE demo=0 AND type='product' AND " . availability_where_sql() . " AND lower(title) LIKE ? ORDER BY updated_at DESC LIMIT 24");
      $st->execute(['%' . $prefix . '%']);
      $src = [];
      foreach ($st->fetchAll() as $r) {
        if (!quality_ok((string)$r['title'], $r['price'], $r['old_price'])) continue;
        $src[] = api_offer_row($r);
        if (count($src) >= 6) break;
      }
    } catch (Throwable $e) { $src = []; }
  }
  usort($src, fn($a,$b) => (!empty($b['is_src_store'])?1:0) <=> (!empty($a['is_src_store'])?1:0));
  $out = [];
  foreach (array_slice($src, 0, 6) as $o) {
    $out[] = ['id' => $o['id'], 'title' => $o['title'], 'image' => $o['image'],
      'price' => $o['price'], 'currency' => $o['currency'], 'merchant' => $o['merchant'],
      'category' => $o['category'], 'url' => $o['url']];
  }
  return ['query' => $q, 'suggestions' => $out, 'engine' => $ts ? 'typesense' : 'sqlite'];
}

/* ---------- LLM short titles, offline batch only ----------
   FreeLLMAPI local, cached in DB, validated word-by-word against the
   original so the model cannot invent brand/model/features. Any
   failure keeps the rule title. Never called from search. */
function llm_title_valid(string $short, array $r): bool {
  $short = clean_utf8($short);
  if (mb_strlen($short) < 10 || mb_strlen($short) > 70) return false;
  if (str_word_count($short) < 3 || str_word_count($short) > 10) return false;
  $orig = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE',
    (string)$r['title'] . ' ' . (string)($r['brand'] ?? '') . ' ' . (string)($r['category'] ?? '')) ?: '');
  $generic = ['wireless','bluetooth','electric','portable','mini','smart','digital','automatic',
    'rechargeable','foldable','waterproof','gaming','pro','max','ultra','plus','lite','new'];
  foreach (preg_split('/[^a-z0-9.]+/i', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $short) ?: $short)) ?: [] as $w) {
    if ($w === '' || strlen($w) < 3) continue;
    if (preg_match('/[0-9]/', $w)) {
      // Numbers/models must exist verbatim in the original.
      if (!str_contains($orig, $w)) return false;
      continue;
    }
    if (in_array($w, $generic, true)) continue;
    if (!preg_match('/(?<![a-z0-9])' . preg_quote($w, '/') . '(?![a-z0-9])/', $orig)
      && !preg_match('/(?<![a-z0-9])' . preg_quote(rtrim($w, 's'), '/') . 's?(?![a-z0-9])/', $orig)) return false;
  }
  return true;
}

function llm_short_titles(int $limit = 100): array {
  $limit = max(1, min(1000, $limit));
  $key = (string)(getenv('FREELLMAPI_API_KEY') ?: '');
  $base = rtrim((string)(getenv('FREELLMAPI_URL') ?: 'http://host.docker.internal:3001/v1'), '/');
  if ($key === '') return ['short-titles', 'skipped: FREELLMAPI_API_KEY not set', 0];
  // Quality products first, longest titles first.
  $rows = [];
  $all = db()->query("SELECT id,title,brand,category,short_title_hash FROM offers WHERE demo=0 AND type='product' AND " . hot_where_sql()
    . " ORDER BY LENGTH(title) DESC LIMIT " . min(4000, $limit * 20))->fetchAll();
  foreach ($all as $r) {
    if (($r['short_title_hash'] ?? '') !== md5((string)$r['title'])) $rows[] = $r;
    if (count($rows) >= $limit) break;
  }
  $done = 0; $rejected = 0;
  foreach (array_chunk($rows, 10) as $chunk) {
    $items = array_map(fn($r) => ['id' => (int)$r['id'], 'brand' => (string)($r['brand'] ?? ''),
      'category' => (string)$r['category'], 'title' => (string)$r['title']], $chunk);
    $prompt = "Rewrite each AliExpress product title as a short clean display title: brand/model + what it is, "
      . "max 9 words, max 65 characters. Use ONLY words, brands, models and numbers present in the original title. "
      . "Never invent features. Drop keyword stuffing, compatibility lists and marketing. "
      . "Reply ONLY a JSON array [{\"id\":123,\"short_title\":\"...\"}].\n"
      . json_encode($items, JSON_UNESCAPED_UNICODE);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 90,
      'header' => "Content-Type: application/json\r\nAuthorization: Bearer $key",
      'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0,
      'content' => json_encode(['model' => getenv('FREELLMAPI_MODEL') ?: 'auto',
        'temperature' => 0.1,
        'messages' => [['role' => 'user', 'content' => $prompt]]])]]);
    $raw = @file_get_contents($base . '/chat/completions', false, $ctx, 0, 4194304);
    $j = $raw ? json_decode($raw, true) : null;
    $text = (string)($j['choices'][0]['message']['content'] ?? '');
    if (!preg_match('/\[.*\]/s', $text, $m)) continue;
    $arr = json_decode($m[0], true);
    if (!is_array($arr)) continue;
    $byId = [];
    foreach ($chunk as $r) $byId[(int)$r['id']] = $r;
    foreach ($arr as $x) {
      $id = (int)($x['id'] ?? 0);
      $short = clean_utf8((string)($x['short_title'] ?? ''));
      if (!isset($byId[$id])) continue;
      if (!llm_title_valid($short, $byId[$id])) { $rejected++; continue; }
      db()->prepare("UPDATE offers SET short_title=?, short_title_hash=?, short_title_source='llm' WHERE id=?")
        ->execute([$short, md5((string)$byId[$id]['title']), $id]);
      $done++;
    }
  }
  return ['short-titles', 'ok llm=' . $done . ' rejected=' . $rejected . ' candidates=' . count($rows), $done];
}
