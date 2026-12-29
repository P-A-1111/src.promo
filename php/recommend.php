<?php
declare(strict_types=1);

/* Gorse personalization + Qdrant semantic/visual similarity.
   Everything is self-hosted on the VPS bridge network. Every call has
   a short timeout and every caller keeps the previous palv ranking as
   fallback, so a stopped recommender never breaks search or offers. */

function palv_analytics_consent(): bool {
  if (($_SERVER['HTTP_SEC_GPC'] ?? '') === '1') return false;
  if (($_COOKIE['palv-optout'] ?? '') === '1') return false;
  $raw = (string)($_COOKIE['cookieyes-consent'] ?? '');
  if ($raw === '') return false;
  $cats = [];
  foreach (explode(',', urldecode($raw)) as $part) {
    $kv = explode(':', trim($part), 2);
    if (count($kv) === 2) $cats[trim($kv[0])] = trim($kv[1]) === 'yes';
  }
  return ($cats['analytics'] ?? false) || ($cats['performance'] ?? false);
}

function palv_uid_valid(string $uid): bool {
  return (bool)preg_match('/^[A-Za-z0-9_-]{16,80}$/', $uid);
}

function palv_http_json(string $method, string $url, ?array $body = null, array $headers = [], float $timeout = 1.2): ?array {
  if (!function_exists('curl_init')) return null;
  $ch = curl_init($url);
  $h = array_merge(['Accept: application/json'], $headers);
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => 300,
    CURLOPT_TIMEOUT_MS => (int)max(200, $timeout * 1000),
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => $h,
  ];
  if ($body !== null) {
    $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $h[] = 'Content-Type: application/json';
    $opts[CURLOPT_HTTPHEADER] = $h;
  }
  $raw = ''; $tooBig = false;
  $opts[CURLOPT_WRITEFUNCTION] = function ($ch, $chunk) use (&$raw, &$tooBig) {
    if (strlen($raw) + strlen($chunk) > 4194304) { $tooBig = true; return 0; }
    $raw .= $chunk; return strlen($chunk);
  };
  unset($opts[CURLOPT_RETURNTRANSFER]);
  curl_setopt_array($ch, $opts);
  $okExec = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($okExec === false || $tooBig || $code < 200 || $code >= 300) return null;
  $data = json_decode((string)$raw, true);
  return is_array($data) ? $data : ['ok' => true];
}

function gorse_base(): string { return rtrim((string)(getenv('GORSE_URL') ?: 'http://172.17.0.1:8088'), '/'); }
function gorse_headers(): array {
  $key = (string)(getenv('GORSE_API_KEY') ?: '');
  return $key !== '' ? ['X-API-Key: ' . $key] : [];
}
function qdrant_base(): string { return rtrim((string)(getenv('QDRANT_URL') ?: 'http://172.17.0.1:6333'), '/'); }
function qdrant_headers(): array {
  $key = (string)(getenv('QDRANT_API_KEY') ?: '');
  return $key !== '' ? ['api-key: ' . $key] : [];
}
function embed_base(): string { return rtrim((string)(getenv('PALV_EMBED_URL') ?: 'http://172.17.0.1:6335'), '/'); }

function gorse_item_payload(array $r): array {
  $tags = [];
  foreach ([$r['brand'] ?? ''] as $v) {
    $v = trim((string)$v);
    if ($v !== '') $tags[] = mb_strtolower($v);
  }
  if (function_exists('inferred_showcase_category')) {
    $c = inferred_showcase_category($r);
    if ($c !== '') $tags[] = $c;
  }
  $title = mb_strtolower((string)($r['title'] ?? ''));
  foreach (['earbuds','earphones','headphones','speaker','smartwatch','watch','smartphone','laptop','tablet','camera','drone','robot vacuum','air fryer','perfume','sneakers','controller','keyboard','mouse','monitor','bicycle','guitar','backpack','chair','coffee','massage gun','toothbrush','hair dryer','power bank','console','microphone'] as $word) {
    if (str_contains($title, $word)) $tags[] = $word;
  }
  $ts = strtotime((string)($r['updated_at'] ?? '')) ?: time();
  return [
    'ItemId' => (string)(int)$r['id'],
    'IsHidden' => false,
    'Categories' => array_values(array_unique($tags)),
    'Timestamp' => gmdate('c', $ts),
    'Labels' => ['tags' => array_values(array_unique($tags)), 'merchant' => [(string)($r['merchant'] ?? '')], 'country' => [(string)($r['country'] ?? 'global')]],
    'Comment' => mb_substr((string)($r['title'] ?? ''), 0, 300),
  ];
}

function gorse_sync_items(array $rows): bool {
  if (!$rows) return true;
  $items = array_map('gorse_item_payload', $rows);
  return palv_http_json('POST', gorse_base() . '/api/items', $items, gorse_headers(), 30.0) !== null;
}

function offers_by_ids(array $ids, string $ship = '', bool $showcase = true): array {
  $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0))), 0, 200);
  if (!$ids) return [];
  $ph = implode(',', array_fill(0, count($ids), '?'));
  $st = db()->prepare("SELECT * FROM offers WHERE demo=0 AND id IN ($ph)");
  $st->execute($ids);
  $byId = [];
  foreach ($st->fetchAll() as $r) $byId[(int)$r['id']] = $r;
  $out = [];
  foreach ($ids as $id) {
    $r = $byId[$id] ?? null;
    if (!$r) continue;
    if ($ship !== '' && function_exists('country_ok') && !country_ok($r, $ship)) continue;
    if ($showcase && ($r['type'] ?? 'product') === 'product' && function_exists('showcase_ok') && !showcase_ok($r)) continue;
    $row = api_offer_row($r);
    $row['_raw'] = $r; // product identity for dedupe; stripped inside
    $out[] = $row;
  }
  // Same product in several locales/languages collapses to one card;
  // a row for the selected country wins over the global duplicate.
  return function_exists('dedupe_product_rows') ? dedupe_product_rows($out, $ship) : $out;
}

function gorse_recommendations(array $f): ?array {
  $uid = trim((string)($f['uid'] ?? ''));
  if (!palv_uid_valid($uid) || !palv_analytics_consent()) return null;
  if (!palv_uid_bind_check($uid, false)) return null;
  $limit = min(24, max(1, (int)($f['limit'] ?? 12)));
  $offset = palv_offset($f['offset'] ?? 0, 500);
  $n = min(100, $offset + $limit + 24);
  $data = palv_http_json('GET', gorse_base() . '/api/recommend/' . rawurlencode($uid) . '?n=' . $n, null, gorse_headers(), 1.0);
  if ($data === null) return null;
  $ids = [];
  foreach ($data as $row) {
    if (is_string($row) || is_numeric($row)) $ids[] = (int)$row;
    elseif (is_array($row)) $ids[] = (int)($row['Id'] ?? $row['id'] ?? $row['ItemId'] ?? 0);
  }
  $offers = offers_by_ids($ids, strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2)));
  // Profile re-rank on top of Gorse: consented interest categories and
  // search terms boost matching category/title, a real discount and a
  // sane price band break ties. No consent, no profile: this function
  // already returned null above for anyone who refused analytics.
  $cats = array_filter(array_map(fn($c) => mb_strtolower(trim((string)$c)), explode(',', (string)($f['cats'] ?? ''))));
  $user = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 0.8);
  $terms = is_array($user['Labels']['search_terms'] ?? null) ? array_map('strval', $user['Labels']['search_terms']) : [];
  $scored = [];
  foreach ($offers as $i => $row) {
    if (function_exists('showcase_big_merchant') && !showcase_big_merchant($row)) continue;
    $score = max(0, 40 - $i);
    $hay = mb_strtolower(($row['original_title'] ?? $row['title'] ?? '') . ' ' . ($row['category'] ?? ''));
    foreach ($cats as $c) if ($c !== '' && str_contains($hay, $c)) $score += 18;
    foreach (array_slice($terms, 0, 8) as $t) if (mb_strlen($t) >= 3 && str_contains($hay, mb_strtolower($t))) $score += 12;
    $price = (float)($row['price'] ?? 0); $old = (float)($row['old_price'] ?? 0);
    if ($old > $price && $price > 0) $score += min(15, (1 - $price / $old) * 30);
    if ($price >= 15 && $price <= 600) $score += 5;
    if (!empty($row['video'])) $score += 3;
    $scored[] = [$score, $row, ['title' => $row['original_title'] ?? $row['title'], 'merchant' => $row['merchant'] ?? '', 'category' => $row['category'] ?? '']];
  }
  usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
  $offers = function_exists('diversify_scored') ? diversify_scored($scored) : array_map(fn($s) => $s[1], $scored);
  if (count($offers) < min(4, $limit)) return null;
  return [
    'offers' => array_slice($offers, $offset, $limit),
    'offset' => $offset,
    'total' => count($offers),
    'has_more' => ($offset + $limit) < count($offers),
    'basis' => 'personalized from your consented views, clicks and searches',
    'engine' => 'gorse',
  ];
}


/* Anonymous uid binding: first consented event binds the uid to a random
   HttpOnly cookie token (only its hash is stored). Later events/forget
   for that uid must present the cookie, so a leaked uid alone cannot be
   used to poison or delete someone else's profile. */
function palv_uid_bind_check(string $uid, bool $create): bool {
  try {
    db()->exec("CREATE TABLE IF NOT EXISTS palv_uid_bind(uid_hash TEXT PRIMARY KEY, token_hash TEXT NOT NULL, created_at TEXT NOT NULL, last_at TEXT NOT NULL)");
    $uidHash = hash('sha256', $uid);
    $st = db()->prepare("SELECT token_hash,last_at FROM palv_uid_bind WHERE uid_hash=?");
    $st->execute([$uidHash]); $row = $st->fetch();
    $cookie = (string)($_COOKIE['palv-uid-bind'] ?? '');
    if ($row) {
      if ($cookie !== '' && hash_equals((string)$row['token_hash'], hash('sha256', $cookie))) {
        db()->prepare("UPDATE palv_uid_bind SET last_at=? WHERE uid_hash=?")->execute([gmdate('c'), $uidHash]);
        return true;
      }
      // Cookie lost and binding long dormant: allow one rebind so a
      // cleared browser is not locked out of its own profile forever.
      if (!$create || strtotime((string)$row['last_at']) > time() - 90 * 86400) return false;
      db()->prepare("DELETE FROM palv_uid_bind WHERE uid_hash=?")->execute([$uidHash]);
      $row = null;
    }
    if (!$create) return true; // never bound: nothing to protect yet
    $token = bin2hex(random_bytes(32));
    db()->prepare("INSERT INTO palv_uid_bind(uid_hash,token_hash,created_at,last_at) VALUES(?,?,?,?)")
      ->execute([$uidHash, hash('sha256', $token), gmdate('c'), gmdate('c')]);
    if (!headers_sent()) header('Set-Cookie: palv-uid-bind=' . $token
      . '; Max-Age=31536000; Path=/; Secure; HttpOnly; SameSite=Lax');
    $_COOKIE['palv-uid-bind'] = $token;
    return true;
  } catch (Throwable $e) { return false; }
}
function palv_event_response(): array {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); return ['ok' => false, 'error' => 'POST required']; }
  if (!palv_same_site_request()) { http_response_code(403); return ['ok' => false, 'error' => 'same-site request required']; }
  $input = palv_json_body(16384);
  if ($input === null) { http_response_code(413); return ['ok' => false, 'error' => 'invalid or oversized json']; }
  $uid = trim((string)($input['uid'] ?? ''));
  $type = preg_replace('/[^a-z]/', '', strtolower((string)($input['type'] ?? '')));
  if (!palv_uid_valid($uid)) return ['ok' => false, 'error' => 'invalid uid'];
  if (!api_rate_limit(60, 'events-uid-' . hash('sha256', $uid))) { http_response_code(429); return ['ok' => false, 'error' => 'rate limit']; }
  if ($type === 'forget') {
    if (!palv_uid_bind_check($uid, false)) { http_response_code(403); return ['ok' => false, 'error' => 'uid binding required']; }
    palv_http_json('DELETE', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 1.0);
    try { db()->prepare("DELETE FROM palv_uid_bind WHERE uid_hash=?")->execute([hash('sha256', $uid)]); } catch (Throwable $e) {}
    return ['ok' => true, 'forgotten' => true];
  }
  if (!palv_analytics_consent()) return ['ok' => false, 'error' => 'analytics consent required'];
  if (!palv_uid_bind_check($uid, true)) { http_response_code(403); return ['ok' => false, 'error' => 'uid binding required']; }
  if (!in_array($type, ['view', 'click', 'search', 'favorite'], true)) return ['ok' => false, 'error' => 'invalid type'];

  if ($type === 'search') {
    $q = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($input['query'] ?? ''))), 0, 80);
    if (mb_strlen($q) < 2) return ['ok' => false, 'error' => 'query too short'];
    $existing = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 0.8);
    $labels = is_array($existing['Labels'] ?? null) ? $existing['Labels'] : [];
    $terms = is_array($labels['search_terms'] ?? null) ? $labels['search_terms'] : [];
    $terms = array_values(array_unique(array_merge([mb_strtolower($q)], array_map('strval', $terms))));
    $labels['search_terms'] = array_slice($terms, 0, 20);
    $user = ['UserId' => $uid, 'Labels' => $labels, 'Comment' => 'palv anonymous consented visitor'];
    $ok = palv_http_json('POST', gorse_base() . '/api/user', $user, gorse_headers(), 1.0) !== null;
    return ['ok' => $ok, 'stored' => $ok ? 'search_terms' : null];
  }

  $offerId = (int)($input['offer_id'] ?? 0);
  if ($offerId <= 0) return ['ok' => false, 'error' => 'invalid offer'];
  $st = db()->prepare('SELECT * FROM offers WHERE id=? AND demo=0');
  $st->execute([$offerId]);
  $row = $st->fetch();
  if (!$row) return ['ok' => false, 'error' => 'offer not found'];
  gorse_sync_items([$row]);
  $feedback = [[
    'FeedbackType' => $type === 'view' ? 'view' : 'click',
    'UserId' => $uid,
    'ItemId' => (string)$offerId,
    'Value' => $type === 'favorite' ? 5.0 : ($type === 'click' ? 3.0 : 1.0),
    'Timestamp' => gmdate('c'),
    'Comment' => $type,
  ]];
  $ok = palv_http_json('PUT', gorse_base() . '/api/feedback', $feedback, gorse_headers(), 1.0) !== null;
  return ['ok' => $ok];
}

function embed_text_vector(string $text, string $kind = 'query'): ?array {
  $text = trim($text);
  if ($text === '') return null;
  $data = palv_http_json('POST', embed_base() . '/embed/text', ['texts' => [$text], 'kind' => $kind], [], 1.4);
  $v = $data['vectors'][0] ?? null;
  return is_array($v) && count($v) === 384 ? array_map('floatval', $v) : null;
}

function qdrant_query(string $collection, $query, int $limit = 50, ?float $threshold = null): array {
  $body = ['query' => $query, 'limit' => max(1, min(100, $limit)), 'with_payload' => true];
  if ($threshold !== null) $body['score_threshold'] = $threshold;
  $data = palv_http_json('POST', qdrant_base() . '/collections/' . rawurlencode($collection) . '/points/query', $body, qdrant_headers(), 1.2);
  $points = $data['result']['points'] ?? [];
  return is_array($points) ? $points : [];
}

function semantic_offer_ids(string $query, int $limit = 50, float $threshold = 0.84): array {
  // Catalog titles are mostly English. Translate a non-English natural
  // query with the self-hosted LibreTranslate before embedding; any
  // failure keeps the original query.
  $lang = function_exists('request_lang') ? request_lang() : 'en';
  $looksPt = (bool)preg_match('/\b(de|para|quem|sem|com|uma|coisa|casa|presente|ouvido|limpar|gosta)\b/iu', $query);
  if ($lang !== 'en' || $looksPt) {
    $base = rtrim((string)(getenv('LIBRETRANSLATE_URL') ?: 'http://172.17.0.1:5000'), '/');
    $translated = palv_http_json('POST', $base . '/translate', [
      'q' => $query, 'source' => $lang !== 'en' ? $lang : 'auto', 'target' => 'en', 'format' => 'text',
    ], [], 1.5);
    $text = trim((string)($translated['translatedText'] ?? ''));
    if ($text !== '') $query = $text;
  }
  $vector = embed_text_vector($query, 'query');
  if ($vector === null) return [];
  $out = [];
  foreach (qdrant_query('offers_text', $vector, $limit, $threshold) as $p) {
    $id = (int)($p['payload']['offer_id'] ?? $p['id'] ?? 0);
    if ($id > 0) $out[] = ['id' => $id, 'score' => (float)($p['score'] ?? 0)];
  }
  if ($out) {
    $top = max(array_column($out, 'score'));
    $out = array_values(array_filter($out, fn($x) => $x['score'] >= $top - 0.03));
  }
  return $out;
}

function semantic_blend_search(array $result, array $f): array {
  $q = trim((string)($f['q'] ?? $result['query'] ?? ''));
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $offset = palv_offset($f['offset'] ?? 0, 1000);
  $words = count(preg_split('/\s+/u', trim($q)) ?: []);
  if ($q === '' || $offset > 0 || (count($result['offers'] ?? []) >= $limit && $words < 3)) return $result;
  // Exact keyword results stay first. Semantic search only fills a thin
  // result set, which prevents meaning-neighbours from polluting a
  // precise brand/model search.
  $semantic = semantic_offer_ids($q, 80, 0.84);
  if (!$semantic) return $result;
  $seen = [];
  foreach ($result['offers'] ?? [] as $o) $seen[(int)$o['id']] = true;
  $ids = [];
  $scores = [];
  foreach ($semantic as $s) {
    if (isset($seen[$s['id']])) continue;
    $ids[] = $s['id']; $scores[$s['id']] = $s['score'];
  }
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $extra = offers_by_ids($ids, $ship);
  foreach ($extra as &$o) {
    $o['semantic_score'] = round($scores[(int)$o['id']] ?? 0, 4);
    if (function_exists('search_topic_guard') && !search_topic_guard($q, ['title' => $o['original_title'] ?? $o['title'], 'category' => $o['category'] ?? ''])) {
      $o = null;
    }
  }
  unset($o);
  $extra = array_values(array_filter($extra));
  if (!$extra) return $result;
  // Natural-language searches get strong semantic matches first;
  // short keyword searches keep exact matches first and only fill gaps.
  $merged = $words >= 3
    ? array_merge($extra, array_values(array_filter($result['offers'] ?? [], fn($o) => !isset($scores[(int)$o['id']]))))
    : array_merge($result['offers'] ?? [], $extra);
  $result['offers'] = array_slice($merged, 0, $limit);
  $result['total'] = max((int)($result['total'] ?? 0), count($result['offers']));
  $result['has_more'] = count($result['offers']) >= $limit;
  $result['engine'] = trim((string)($result['engine'] ?? 'keyword') . '+qdrant');
  $result['note'] = $words >= 3 ? 'Semantic matches from the local catalog, then exact keyword matches.' : 'Exact matches first, then semantic matches from the local catalog.';
  return $result;
}

function qdrant_neighbor_ids(int $offerId, int $limit = 50): array {
  $scores = [];
  foreach (['offers_text' => 0.82, 'offers_image' => 0.45] as $collection => $threshold) {
    foreach (qdrant_query($collection, $offerId, $limit, $threshold) as $p) {
      $id = (int)($p['payload']['offer_id'] ?? $p['id'] ?? 0);
      if ($id <= 0 || $id === $offerId) continue;
      $score = (float)($p['score'] ?? 0);
      $scores[$id] = max($scores[$id] ?? 0, $collection === 'offers_image' ? $score : $score - 0.25);
    }
  }
  arsort($scores);
  return array_map('intval', array_keys($scores));
}

function visual_vector_response(array $input): ?array {
  $vector = $input['dino_embedding'] ?? null;
  if (!is_array($vector) || count($vector) !== 384) return null;
  $clean = [];
  $norm = 0.0;
  foreach ($vector as $v) {
    if (!is_numeric($v) || !is_finite((float)$v)) return ['error' => 'Invalid photo embedding.'];
    $f = (float)$v; $clean[] = $f; $norm += $f * $f;
  }
  $norm = sqrt($norm);
  if ($norm < 0.5 || $norm > 2.0) return ['error' => 'Invalid photo embedding.'];
  $clean = array_map(fn($v) => $v / $norm, $clean);
  $label = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($input['clip_label'] ?? '')));
  $score = (float)($input['clip_score'] ?? 0);
  $ocr = substr(preg_replace('/[^A-Za-z0-9 .\-]/', ' ', (string)($input['ocr_text'] ?? '')), 0, 120);
  $cats = function_exists('clip_categories') ? clip_categories() : [];
  if ($label !== '' && (!isset($cats[$label]) || $score < 0.17)) {
    return ['method' => 'photo', 'offers' => [], 'note' => 'Could not recognize the product in that photo. Try a clearer photo.'];
  }
  // Same country rule as normal search: offers for another locale
  // stay out, global offers stay in. Fetch a wider candidate pool so
  // the country filter + product dedupe still leave a full grid.
  $ship = function_exists('visual_ship_country') ? visual_ship_country($input) : '';
  $ids = [];
  foreach (qdrant_query('offers_image', $clean, 100, 0.42) as $p) {
    $id = (int)($p['payload']['offer_id'] ?? $p['id'] ?? 0);
    if ($id > 0) $ids[] = $id;
  }
  $offers = offers_by_ids($ids, $ship);
  if ($label !== '') {
    $offers = array_values(array_filter($offers, fn($o) => offer_in_category(
      ['title' => $o['original_title'] ?? $o['title'], 'category' => $o['category'] ?? ''], $label)));
  }
  // MobileCLIP label + OCR still sharpen the result through semantic
  // text search when the image index is thin or has not caught up yet.
  if (count($offers) < 12 && $label !== '') {
    $ocrKw = function_exists('ocr_keywords') ? ocr_keywords($ocr) : '';
    $query = trim($ocrKw . ' ' . ($cats[$label]['query'] ?? $label));
    $seen = [];
    foreach ($offers as $o) $seen[(int)$o['id']] = true;
    $extraIds = [];
    foreach (semantic_offer_ids($query, 60, 0.84) as $s) if (!isset($seen[$s['id']])) $extraIds[] = $s['id'];
    foreach (offers_by_ids($extraIds, $ship) as $o) {
      if (offer_in_category(['title' => $o['original_title'] ?? $o['title'], 'category' => $o['category'] ?? ''], $label)) $offers[] = $o;
      if (count($offers) >= 24) break;
    }
  }
  if (function_exists('dedupe_product_rows')) $offers = dedupe_product_rows($offers, $ship);
  if (function_exists('cap_merchant_rows')) $offers = cap_merchant_rows($offers);
  $offers = array_slice($offers, 0, 24);
  return [
    'method' => 'dinov2-qdrant',
    'ship_country' => $ship !== '' ? $ship : null,
    'detected' => $label !== '' ? ['category' => $cats[$label]['label'] ?? $label, 'category_key' => $label] : null,
    'note' => $offers ? 'Similar offers found from the photo embedding computed on your device.' : 'No similar offers found yet. Try a clearer product photo.',
    'offers' => $offers,
  ];
}
