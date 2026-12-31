<?php
declare(strict_types=1);

/* Gorse personalization + Qdrant semantic/visual similarity.
   Everything is self-hosted on the VPS bridge network. Every call has
   a short timeout and every caller keeps the previous palv ranking as
   fallback, so a stopped recommender never breaks search or offers. */

function palv_tcf_purposes(): ?array {
  // IAB TCF v2 core string in the standard euconsent-v2 cookie set by
  // the removed third-party CMP. Purpose consents are 24 bits starting
  // at bit 152 of the core segment. Fail-closed on anything malformed.
  $raw = (string)($_COOKIE['euconsent-v2'] ?? '');
  if ($raw === '') return null;
  $seg = explode('.', $raw)[0];
  $b64 = strtr($seg, '-_', '+/');
  $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
  $bin = base64_decode($b64, true);
  if ($bin === false || strlen($bin) < 23) return null;
  $bit = function (int $i) use ($bin): bool {
    return ((ord($bin[intdiv($i, 8)]) >> (7 - ($i % 8))) & 1) === 1;
  };
  $version = 0;
  for ($i = 0; $i < 6; $i++) $version = ($version << 1) | ($bit($i) ? 1 : 0);
  if ($version !== 2) return null;
  $purposes = [];
  for ($purpose = 1; $purpose <= 24; $purpose++) $purposes[$purpose] = $bit(151 + $purpose);
  return $purposes;
}

function palv_consent_required_geo(): bool {
  // Consent banner zone (Pietro 2026-12-27): EEA (EU + Norway, Iceland,
  // Liechtenstein) and the UK, by Cloudflare IP country. Unknown geo
  // stays fail-closed (consent required).
  $cc = strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
  if (!preg_match('/^[A-Z]{2}$/', $cc) || $cc === 'XX' || $cc === 'T1') return true;
  static $zone = ['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE','GB','NO','IS','LI'];
  return in_array($cc, $zone, true);
}

function palv_analytics_consent(): bool {
  if (($_SERVER['HTTP_SEC_GPC'] ?? '') === '1') return false;
  if (($_COOKIE['palv-optout'] ?? '') === '1') return false;
  // Current CMP: open-source vanilla-cookieconsent, first-party
  // cc_cookie with granular categories. A stored choice is respected
  // in every country.
  $rawCc = (string)($_COOKIE['cc_cookie'] ?? '');
  if ($rawCc !== '') {
    $data = json_decode(urldecode($rawCc), true);
    $cats = is_array($data) && is_array($data['categories'] ?? null) ? $data['categories'] : null;
    if ($cats !== null) return in_array('analytics', $cats, true);
  }
  // Outside EEA/UK with no stored choice: analytics functional by
  // default, opt-out/GPC above already honored, no blocking banner.
  if (!palv_consent_required_geo()) return true;
  // Legacy TCF euconsent-v2 from the removed CMP, only for visitors
  // who still carry it inside the consent zone.
  $purposes = palv_tcf_purposes();
  if ($purposes !== null) {
    return ($purposes[1] ?? false)
      && (($purposes[8] ?? false) || ($purposes[9] ?? false) || ($purposes[10] ?? false));
  }
  // Legacy CookieYes cookie, kept only for visitors who still carry it.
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
    'Timestamp' => gmdate('Y-m-d\TH:i:s\Z', $ts),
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
  $data = palv_http_json('GET', gorse_base() . '/api/recommend/' . rawurlencode($uid) . '?n=' . $n, null, gorse_headers(), 2.5);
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
  $user = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 1.5);
  $terms = is_array($user['Labels']['search_terms'] ?? null) ? array_map('strval', $user['Labels']['search_terms']) : [];
  $plabel = fn(string $k): string => is_array($user['Labels']['profile_' . $k] ?? null)
    ? (string)($user['Labels']['profile_' . $k][0] ?? '') : '';
  $deviceClass = $plabel('device_class');
  $gpuTier = $plabel('gpu_tier');
  $ipCountry = strtoupper($plabel('ip_country'));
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
    // Unified-profile boosts: device class, GPU tier and IP country
    // from the consented FingerprintJS/device/ipinfo profile labels.
    if ($deviceClass === 'mobile' && preg_match('/smartphone|phone case|charger|earbuds|power bank|smartwatch/', $hay)) $score += 6;
    if ($deviceClass === 'desktop' && preg_match('/laptop|monitor|keyboard|mouse|desk|chair/', $hay)) $score += 6;
    if ($gpuTier === 'high' && preg_match('/gaming|console|controller|graphics|monitor/', $hay)) $score += 6;
    if ($gpuTier === 'high' && $price > 100) $score += 3;
    if ($ipCountry !== '' && strtoupper((string)($row['country'] ?? '')) === $ipCountry) $score += 5;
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
    'basis' => 'personalized from your consented views, clicks, searches and device profile',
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

/* Unified visitor profile (Pietro 2026-12-27): FingerprintJS id and
   components + advanced device signals (WebGL/canvas/audio/fonts/
   lies, CreepJS-style, collected first-party) + ipinfo.zip network/
   geo merge into ONE profile per anonymous uid. The fingerprint id
   links the same device across browsers/uids: search terms and the
   stored profile of the older uid merge into the current one. The
   profile lives in sqlite (palv_profile) and as Gorse user labels,
   and the re-rank below reads those labels. Analytics consent is
   enforced by the caller (EEA/UK fail-closed, opt-out/GPC off); the
   raw IP is never accepted or stored. */
function palv_profile_sanitize($raw): array {
  if (!is_array($raw)) return [];
  $strKeys = ['fp_id'=>64,'platform'=>40,'timezone'=>60,'screen'=>20,'vendor'=>40,
    'color_gamut'=>20,'contrast'=>20,'font_prefs'=>60,'math_hash'=>32,'ua_brands'=>80,
    'connection'=>10,'viewport'=>20,'pointer'=>10,'gpu_vendor'=>60,'gpu_renderer'=>80,
    'webgl_hash'=>32,'canvas_hash'=>32,'audio_hash'=>32,'ip_country'=>2,'ip_city'=>60,
    'ip_region'=>60,'ip_continent'=>20,'ip_currency'=>8,'isp'=>60,'asn_org'=>60,
    'usage_type'=>30,'connection_type'=>30];
  $numKeys = ['cores','memory_gb','touch_points','color_depth','monochrome','downlink',
    'dpr','lies','asn','threat_score'];
  $boolKeys = ['hdr','reduced_motion','forced_colors','mobile_hint','hover','dark_mode',
    'is_vpn','is_proxy','is_tor','is_mobile','is_datacenter','is_anonymous','is_relay'];
  $out = [];
  foreach ($strKeys as $k => $max) {
    if (!isset($raw[$k]) || !is_string($raw[$k])) continue;
    $v = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $raw[$k]));
    if ($v !== '') $out[$k] = mb_substr($v, 0, $max);
  }
  foreach ($numKeys as $k) {
    if (isset($raw[$k]) && is_numeric($raw[$k])) $out[$k] = $raw[$k] + 0;
  }
  foreach ($boolKeys as $k) {
    if (isset($raw[$k]) && is_bool($raw[$k])) $out[$k] = $raw[$k];
  }
  foreach (['languages' => 5, 'fonts' => 15] as $k => $max) {
    if (!isset($raw[$k]) || !is_array($raw[$k])) continue;
    $vals = [];
    foreach (array_slice($raw[$k], 0, $max) as $v) {
      if (!is_string($v)) continue;
      $v = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $v));
      if ($v !== '') $vals[] = mb_substr($v, 0, 40);
    }
    if ($vals) $out[$k] = $vals;
  }
  if (isset($out['fp_id']) && !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $out['fp_id'])) unset($out['fp_id']);
  if (isset($out['ip_country']) && !preg_match('/^[A-Z]{2}$/', strtoupper($out['ip_country']))) unset($out['ip_country']);
  elseif (isset($out['ip_country'])) $out['ip_country'] = strtoupper($out['ip_country']);
  return $out;
}

function palv_profile_labels(array $profile): array {
  $labels = [];
  $put = function (string $k, $v) use (&$labels) {
    $v = is_bool($v) ? ($v ? 'yes' : 'no') : trim((string)$v);
    if ($v !== '') $labels['profile_' . $k] = [mb_substr($v, 0, 80)];
  };
  $mobile = !empty($profile['mobile_hint']) || !empty($profile['is_mobile'])
    || (($profile['pointer'] ?? '') === 'coarse' && (int)($profile['touch_points'] ?? 0) > 0);
  $put('device_class', $mobile ? 'mobile' : 'desktop');
  foreach (['platform','timezone','screen','connection','ip_country','ip_city','ip_region',
            'isp','usage_type','connection_type','gpu_vendor','gpu_renderer','color_gamut'] as $k) {
    if (isset($profile[$k])) $put($k, $profile[$k]);
  }
  foreach (['is_vpn','is_proxy','is_tor','is_mobile','is_datacenter','hdr','dark_mode'] as $k) {
    if (isset($profile[$k])) $put($k, $profile[$k]);
  }
  if (isset($profile['cores'])) $put('cores', (string)(int)$profile['cores']);
  if (isset($profile['memory_gb'])) $put('memory_gb', (string)$profile['memory_gb']);
  if (!empty($profile['languages']) && is_array($profile['languages'])) {
    $labels['profile_languages'] = array_slice(array_map('strval', $profile['languages']), 0, 5);
  }
  $gpu = mb_strtolower((string)($profile['gpu_renderer'] ?? ''));
  $tier = 'standard';
  if (preg_match('/rtx|radeon rx|apple m[1-9]|adreno \(tm\) [78]|mali-g7|geforce gtx 1[6-9]/', $gpu)) $tier = 'high';
  elseif (preg_match('/intel.*(uhd|hd graphics)|mali-g5|adreno \(tm\) [56]/', $gpu)) $tier = 'integrated';
  $put('gpu_tier', $tier);
  return $labels;
}

function palv_profile_store(string $uid, array $profile): bool {
  try {
    db()->exec("CREATE TABLE IF NOT EXISTS palv_profile(uid TEXT PRIMARY KEY, fp_hash TEXT, profile_json TEXT NOT NULL, updated_at TEXT NOT NULL)");
    db()->exec("CREATE INDEX IF NOT EXISTS palv_profile_fp ON palv_profile(fp_hash)");
    $fpHash = isset($profile['fp_id']) ? hash('sha256', (string)$profile['fp_id']) : null;
    // Same device seen under another uid: merge that profile and its
    // Gorse search terms into this uid, so the person stays one.
    $mergedTerms = [];
    if ($fpHash !== null) {
      $st = db()->prepare("SELECT uid, profile_json FROM palv_profile WHERE fp_hash=? AND uid<>? ORDER BY updated_at DESC LIMIT 1");
      $st->execute([$fpHash, $uid]);
      $other = $st->fetch();
      if ($other) {
        $old = json_decode((string)$other['profile_json'], true);
        if (is_array($old)) $profile = array_merge($old, $profile);
        $otherUser = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode((string)$other['uid']), null, gorse_headers(), 1.5);
        if (is_array($otherUser['Labels']['search_terms'] ?? null)) {
          $mergedTerms = array_map('strval', $otherUser['Labels']['search_terms']);
        }
      }
    }
    $st = db()->prepare("SELECT profile_json FROM palv_profile WHERE uid=?");
    $st->execute([$uid]);
    $prev = $st->fetch();
    if ($prev) {
      $old = json_decode((string)$prev['profile_json'], true);
      if (is_array($old)) $profile = array_merge($old, $profile);
    }
    $profile['updated_at'] = gmdate('c');
    db()->prepare("INSERT INTO palv_profile(uid,fp_hash,profile_json,updated_at) VALUES(?,?,?,?)
      ON CONFLICT(uid) DO UPDATE SET fp_hash=excluded.fp_hash, profile_json=excluded.profile_json, updated_at=excluded.updated_at")
      ->execute([$uid, $fpHash, json_encode($profile, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), gmdate('c')]);
    // Mirror into Gorse user labels, preserving search terms.
    $existing = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 1.5);
    $labels = is_array($existing['Labels'] ?? null) ? $existing['Labels'] : [];
    $terms = is_array($labels['search_terms'] ?? null) ? array_map('strval', $labels['search_terms']) : [];
    $labels = array_merge($labels, palv_profile_labels($profile));
    $terms = array_values(array_unique(array_merge($terms, $mergedTerms)));
    if ($terms) $labels['search_terms'] = array_slice($terms, 0, 20);
    $user = ['UserId' => $uid, 'Labels' => $labels, 'Comment' => 'palv anonymous consented visitor'];
    return palv_http_json('POST', gorse_base() . '/api/user', $user, gorse_headers(), 3.0) !== null;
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
    palv_http_json('DELETE', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 3.0);
    try { db()->prepare("DELETE FROM palv_uid_bind WHERE uid_hash=?")->execute([hash('sha256', $uid)]); } catch (Throwable $e) {}
    try { db()->prepare("DELETE FROM palv_profile WHERE uid=?")->execute([$uid]); } catch (Throwable $e) {}
    return ['ok' => true, 'forgotten' => true];
  }
  if (!palv_analytics_consent()) return ['ok' => false, 'error' => 'analytics consent required'];
  if (!palv_uid_bind_check($uid, true)) { http_response_code(403); return ['ok' => false, 'error' => 'uid binding required']; }
  if (!in_array($type, ['view', 'click', 'search', 'favorite', 'profile'], true)) return ['ok' => false, 'error' => 'invalid type'];

  if ($type === 'profile') {
    $profile = palv_profile_sanitize($input['profile'] ?? null);
    if (count($profile) < 3) return ['ok' => false, 'error' => 'profile too small'];
    $ok = palv_profile_store($uid, $profile);
    return ['ok' => $ok, 'stored' => $ok ? 'profile' : null, 'fields' => count($profile)];
  }

  if ($type === 'search') {
    $q = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($input['query'] ?? ''))), 0, 80);
    if (mb_strlen($q) < 2) return ['ok' => false, 'error' => 'query too short'];
    $existing = palv_http_json('GET', gorse_base() . '/api/user/' . rawurlencode($uid), null, gorse_headers(), 1.5);
    $labels = is_array($existing['Labels'] ?? null) ? $existing['Labels'] : [];
    $terms = is_array($labels['search_terms'] ?? null) ? $labels['search_terms'] : [];
    $terms = array_values(array_unique(array_merge([mb_strtolower($q)], array_map('strval', $terms))));
    $labels['search_terms'] = array_slice($terms, 0, 20);
    $user = ['UserId' => $uid, 'Labels' => $labels, 'Comment' => 'palv anonymous consented visitor'];
    $ok = palv_http_json('POST', gorse_base() . '/api/user', $user, gorse_headers(), 3.0) !== null;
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
    'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    'Comment' => $type,
  ]];
  $ok = palv_http_json('PUT', gorse_base() . '/api/feedback', $feedback, gorse_headers(), 3.0) !== null;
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
    $base = rtrim((string)(getenv('LIBRETRANSLATE_URL') ?: 'http://172.17.0.1:5001'), '/');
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

function semantic_blend_candidates(array $result, array $f, array $semanticRows): array {
  $q = trim((string)($f['q'] ?? $result['query'] ?? ''));
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $offset = max(0, (int)($f['offset'] ?? 0));
  $lang = $f['lang'] ?? null;
  $category = trim((string)($f['category'] ?? ''));
  $type = strtolower((string)preg_replace('/[^a-z]/i', '', (string)($f['type'] ?? '')));
  $words = count(preg_split('/\s+/u', trim($q)) ?: []);
  $base = array_values($result['offers'] ?? []);
  if ($type !== '') $base = array_values(array_filter($base,
    fn($row) => stripos((string)($row['type'] ?? 'product'), $type) !== false));
  $semantic = []; $semanticIds = [];
  foreach ($semanticRows as $row) {
    $id = (int)($row['id'] ?? 0);
    if ($id <= 0 || isset($semanticIds[$id])) continue;
    if ($category !== '' && stripos((string)($row['category'] ?? ''), $category) === false) continue;
    if ($type !== '' && stripos((string)($row['type'] ?? 'product'), $type) === false) continue;
    $semanticIds[$id] = true;
    $semantic[] = $row;
  }
  $baseIds = [];
  foreach ($base as $row) $baseIds[(int)($row['id'] ?? 0)] = true;
  if ($words >= 3) {
    $merged = array_merge($semantic, array_values(array_filter($base,
      fn($row) => !isset($semanticIds[(int)($row['id'] ?? 0)]))));
  } else {
    $merged = array_merge($base, array_values(array_filter($semantic,
      fn($row) => !isset($baseIds[(int)($row['id'] ?? 0)]))));
  }
  // Keep the total stable when later pages request a larger exact-search
  // window: the semantic union is counted against the same first 100 exact
  // candidates on every page. Larger backend totals remain authoritative.
  $probeIds = [];
  foreach (array_slice($base, 0, 100) as $row) {
    $id = (int)($row['id'] ?? 0);
    if ($id > 0) $probeIds[$id] = true;
  }
  foreach ($semantic as $row) {
    $id = (int)($row['id'] ?? 0);
    if ($id > 0) $probeIds[$id] = true;
  }
  $backendTotal = (int)($result['total'] ?? count($base));
  // When Typesense returned every hit announced by `found` and the candidate
  // list was not cut by the requested limit, the filtered list is the real
  // result set: report its size instead of the raw pre-filter found count.
  // That only holds when the complete read fit in the first-page window
  // (100 candidates, the window every offset-0 request uses). A larger
  // offset widens the candidate window up to 1,000; if the raw `found` is
  // bigger than 100 the complete read only happens on later pages, and
  // trusting it there would change `total` between pages of the same search.
  $completeList = !empty($result['_complete']) && empty($result['_offers_limited'])
    && $backendTotal <= 100;
  $total = $completeList ? count($merged) : max($backendTotal, count($probeIds), count($merged));
  $candidateWindowLimit = (int)($result['_candidate_window_limit'] ?? 0);
  // A short read from Typesense (failed/empty/incomplete later batch) is a
  // real ceiling only when the candidate window itself fell short. If the
  // fetched base already fills the requested window, keep the complete-window
  // behavior (e.g. offset 220 with limit 24 still has a valid next page).
  // A confirmation read (wider window used to verify the end of the pool)
  // only matters up to what this page itself needs (offset + limit); its
  // larger probe window must not make an earlier page look truncated.
  $pageWindowNeeded = !empty($result['_confirm_read'])
    ? min($offset + $limit, $candidateWindowLimit > 0 ? $candidateWindowLimit : $offset + $limit)
    : $candidateWindowLimit;
  $candidateWindowPartial = !$completeList && !empty($result['partial'])
    && ($candidateWindowLimit <= 0 || count($base) < $pageWindowNeeded);
  $page = array_slice($merged, $offset, $limit);
  $pageEmpty = count($page) === 0;
  $pageEnd = $offset + count($page);
  // The fixed product cap only applies when the accessible window really
  // filled up to 1,000 exact candidates. A filtered pool that ends earlier is
  // a partial read, not the 1.080 ceiling.
  $capCeiling = !$completeList && count($base) >= 1000 && $backendTotal > count($base);
  // Last page that still has offers: when it already reaches the end of the
  // accessible pool but the announced total is larger, the next page can only
  // be empty. Report that on this page (has_more=false, truncated=true and
  // the partial note) instead of making the visitor click once more just to
  // receive an empty page. The end is only final when the read really covered
  // every announced hit (_complete) or already used the largest accessible
  // window (1,000 hits). A narrower window can end before the real pool
  // (filters drop hits inside the window while valid offers still exist
  // beyond it), so in that case search_offers() first confirms with a wider
  // window (up to the announced total or 1,000) before treating it as final.
  $readComplete = !empty($result['_complete']) && empty($result['_offers_limited']);
  $readConclusive = $readComplete || $candidateWindowLimit >= 1000 || !empty($result['_window_final']);
  // A window that was cut by the requested limit still had valid offers
  // beyond it (_valid_beyond), so the pool does not end on this page.
  $poolTailRaw = !$completeList && !$capCeiling && $total > count($merged)
    && !$pageEmpty && $pageEnd >= count($merged) && empty($result['_valid_beyond']);
  $pagePastEndRaw = !$completeList && !$capCeiling && $total > count($merged)
    && $pageEmpty && $offset > 0 && $offset < $total && $offset >= count($merged);
  $poolTailFinal = $poolTailRaw && $readConclusive;
  $pagePastEndFinal = $pagePastEndRaw && $readConclusive;
  $partialCeiling = !$completeList && !$capCeiling && $total > count($merged)
    && ($candidateWindowPartial || $pagePastEndFinal || $poolTailFinal);
  // Device queries always read the same window of up to 1,000 hits; when
  // Typesense announced more hits than that window, the pool is only part of
  // the result even though its post-filter total is stable across pages.
  $deviceCut = !empty($result['_device_cut']);
  $candidateCapReached = $capCeiling || $partialCeiling || $deviceCut;
  $result['offers'] = $page;
  $result['offset'] = $offset;
  $result['total'] = $total;
  $result['has_more'] = $pageEmpty ? false : ($candidateCapReached
    ? $pageEnd < count($merged)
    : $pageEnd < $total);
  $result['truncated'] = $candidateCapReached;
  $result['_pool_tail'] = ($poolTailRaw || $pagePastEndRaw) && !$readConclusive;
  if ($semantic) {
    $result['suggestions'] = [];
    $result['engine'] = trim((string)($result['engine'] ?? 'keyword') . '+qdrant');
    $result['note'] = $words >= 3
      ? search_note('semantic_long', $lang)
      : search_note('semantic_short', $lang);
  }
  if ($capCeiling && $pageEnd >= count($merged)) {
    $result['note'] = search_note('cap', $lang);
  } elseif (($partialCeiling || $deviceCut) && $pageEnd >= count($merged)) {
    $result['note'] = search_note('partial', $lang);
  }
  return $result;
}

function semantic_blend_search(array $result, array $f): array {
  $q = trim((string)($f['q'] ?? $result['query'] ?? ''));
  $limit = min(50, max(1, (int)($f['limit'] ?? 24)));
  $words = count(preg_split('/\s+/u', trim($q)) ?: []);
  $firstPageCount = count(array_slice(array_values($result['offers'] ?? []), 0, $limit));
  // Long natural-language queries always use semantic ranking. Short
  // keyword searches only use it to fill an incomplete first page.
  if ($q === '' || ($words < 3 && $firstPageCount >= $limit)) {
    return semantic_blend_candidates($result, $f, []);
  }
  $semantic = semantic_offer_ids($q, 80, 0.84);
  if (!$semantic) return semantic_blend_candidates($result, $f, []);
  $ids = []; $scores = [];
  foreach ($semantic as $row) {
    $id = (int)($row['id'] ?? 0);
    if ($id <= 0 || isset($scores[$id])) continue;
    $ids[] = $id; $scores[$id] = (float)($row['score'] ?? 0);
  }
  $ship = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($f['ship_country'] ?? '')), 0, 2));
  $extra = offers_by_ids($ids, $ship);
  foreach ($extra as &$row) {
    $row['semantic_score'] = round($scores[(int)$row['id']] ?? 0, 4);
    if (function_exists('search_topic_guard') && !search_topic_guard($q, [
      'title' => $row['original_title'] ?? $row['title'],
      'category' => $row['category'] ?? '',
    ])) $row = null;
  }
  unset($row);
  return semantic_blend_candidates($result, $f, array_values(array_filter($extra)));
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
