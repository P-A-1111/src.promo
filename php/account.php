<?php
// palv account: Clerk session JWT verified against the instance JWKS
// (RS256). The Clerk secret key lives only in the server .env; favorites,
// price alerts and the future cashback ledger stay in the local catalog DB.
function clerk_issuer(): string {
  $iss = rtrim((string)(getenv('CLERK_FRONTEND_API') ?: 'https://clerk.palv.org'), '/');
  return palv_safe_https_url($iss) !== null ? $iss : 'https://clerk.palv.org';
}
function b64url_decode(string $s): string {
  return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)) ?: '';
}
function clerk_jwks(): array {
  $cache = palv_cache_dir() . '/clerk-jwks.json';
  $read = function () use ($cache): array {
    if (!is_file($cache) || filesize($cache) > 262144) return [];
    $d = json_decode((string)@file_get_contents($cache), true);
    $keys = is_array($d['keys'] ?? null) ? array_slice($d['keys'], 0, 20) : [];
    return array_values(array_filter($keys, fn($k) => is_array($k) && ($k['kty'] ?? '') === 'RSA'
      && is_string($k['kid'] ?? null) && strlen($k['kid']) <= 128
      && is_string($k['n'] ?? null) && strlen($k['n']) >= 100 && strlen($k['n']) <= 2048
      && is_string($k['e'] ?? null) && strlen($k['e']) <= 16));
  };
  if (is_file($cache) && time() - filemtime($cache) < 3600 && ($keys = $read())) return $keys;
  $lock = @fopen($cache . '.lock', 'c');
  if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    $keys = $read(); if ($keys) { fclose($lock); return $keys; }
    flock($lock, LOCK_EX);
  }
  try {
    if (is_file($cache) && time() - filemtime($cache) < 3600 && ($keys = $read())) return $keys;
    $r = palv_safe_http_fetch(clerk_issuer() . '/.well-known/jwks.json',
      ['Accept: application/json'], 3, 262144);
    if ($r !== null && $r['status'] === 200) {
      $d = json_decode($r['body'], true);
      if (!empty($d['keys']) && is_array($d['keys'])) {
        palv_atomic_write($cache, $r['body'], 0600);
        $keys = $read(); if ($keys) return $keys;
      }
    }
    // Stale fallback is bounded: a week-old key set is not trusted forever.
    if (is_file($cache) && time() - filemtime($cache) < 7 * 86400) return $read();
    return [];
  } finally {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
  }
}
function jwk_to_pem(array $jwk): ?string {
  if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) return null;
  $n = b64url_decode($jwk['n']); $e = b64url_decode($jwk['e']);
  $derInt = function (string $v): string {
    if ($v !== '' && ord($v[0]) > 0x7f) $v = "\0" . $v;
    $len = strlen($v);
    $lenDer = $len < 128 ? chr($len) : chr(0x81) . chr($len);
    if ($len > 255) $lenDer = chr(0x82) . chr($len >> 8) . chr($len & 0xff);
    return "\x02" . $lenDer . $v;
  };
  $rsa = $derInt($n) . $derInt($e);
  $rsaLen = strlen($rsa);
  $rsaDer = "\x30" . ($rsaLen < 128 ? chr($rsaLen) : ($rsaLen > 255 ? chr(0x82) . chr($rsaLen >> 8) . chr($rsaLen & 0xff) : chr(0x81) . chr($rsaLen))) . $rsa;
  $alg = hex2bin('300d06092a864886f70d0101010500');
  $bit = "\x03" . chr(0x82) . chr((strlen($rsaDer) + 1) >> 8) . chr((strlen($rsaDer) + 1) & 0xff) . "\0" . $rsaDer;
  $spki = $alg . $bit;
  $spkiDer = "\x30" . chr(0x82) . chr(strlen($spki) >> 8) . chr(strlen($spki) & 0xff) . $spki;
  return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spkiDer), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
// Returns the Clerk user id (sub) or null. Checks signature, issuer, expiry.
function clerk_user_id(): ?string {
  $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
  if (strlen($auth) > 8192 || !preg_match('/^Bearer\s+(\S+)$/', $auth, $m)) return null;
  $parts = explode('.', $m[1]);
  if (count($parts) !== 3) return null;
  [$h, $p, $sig] = $parts;
  $head = json_decode(b64url_decode($h), true);
  $claims = json_decode(b64url_decode($p), true);
  if (!is_array($head) || !is_array($claims)) return null;
  if (($head['alg'] ?? '') !== 'RS256') return null;
  if (isset($head['typ']) && strcasecmp((string)$head['typ'], 'JWT') !== 0) return null;
  if (empty($head['kid']) || !is_string($head['kid']) || strlen($head['kid']) > 128) return null;
  if (($claims['iss'] ?? '') !== clerk_issuer()) return null;
  if (empty($claims['sub']) || !is_string($claims['sub']) || strlen($claims['sub']) > 128) return null;
  if (empty($claims['exp']) || !is_numeric($claims['exp']) || (int)$claims['exp'] < time() - 30) return null;
  if (!empty($claims['nbf']) && (int)$claims['nbf'] > time() + 30) return null;
  if (!empty($claims['iat']) && (int)$claims['iat'] > time() + 300) return null;
  // aud: required to match when configured; when present it must name us.
  $auds = isset($claims['aud']) ? (array)$claims['aud'] : [];
  $wantAud = array_filter(array_map('trim', explode(',', (string)(getenv('CLERK_JWT_AUDIENCE') ?: ''))));
  if ($wantAud && !array_intersect($wantAud, array_map('strval', $auds))) return null;
  if (!$wantAud && $auds && !array_intersect(['https://palv.org', 'palv.org', clerk_issuer()], array_map('strval', $auds))) return null;
  // azp (authorized party): Clerk sets it to the requesting origin.
  if (!empty($claims['azp'])) {
    $azpHost = strtolower((string)parse_url((string)$claims['azp'], PHP_URL_HOST));
    if ($azpHost !== 'palv.org' && !str_ends_with($azpHost, '.palv.org')) return null;
  }
  foreach (clerk_jwks() as $jwk) {
    if (!empty($head['kid']) && ($jwk['kid'] ?? '') !== $head['kid']) continue;
    $pem = jwk_to_pem($jwk);
    if (!$pem) continue;
    if (openssl_verify("$h.$p", b64url_decode($sig), $pem, OPENSSL_ALGO_SHA256) === 1) return (string)$claims['sub'];
  }
  return null;
}
function ensure_account_tables(): void {
  db()->exec("CREATE TABLE IF NOT EXISTS user_favorites(user_id TEXT NOT NULL, offer_id INTEGER NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY(user_id, offer_id))");
  db()->exec("CREATE TABLE IF NOT EXISTS user_alerts(user_id TEXT NOT NULL, offer_id INTEGER NOT NULL, target_price REAL, active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, PRIMARY KEY(user_id, offer_id))");
  db()->exec("CREATE TABLE IF NOT EXISTS user_cashback(user_id TEXT NOT NULL, offer_id INTEGER, store TEXT, amount REAL NOT NULL DEFAULT 0, currency TEXT NOT NULL DEFAULT 'USD', status TEXT NOT NULL DEFAULT 'pending', created_at TEXT NOT NULL)");
}
function account_response(string $path): array {
  ensure_account_tables();
  $uid = clerk_user_id();
  if (!$uid) { http_response_code(401); return ['error' => 'sign in required']; }
  $pdo = db();
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = palv_json_body(16384); if ($body === null) { http_response_code(413); return ['error' => 'invalid or oversized body']; }
    $offerId = (int)($body['offer_id'] ?? 0);
    if ($offerId <= 0) { http_response_code(422); return ['error' => 'offer_id required']; }
    $exists = $pdo->prepare("SELECT id FROM offers WHERE id=? AND demo=0");
    $exists->execute([$offerId]);
    if (!$exists->fetchColumn()) { http_response_code(404); return ['error' => 'offer not found']; }
    if ($path === '/api/account/favorite') {
      $st = $pdo->prepare("SELECT 1 FROM user_favorites WHERE user_id=? AND offer_id=?");
      $st->execute([$uid, $offerId]);
      if ($st->fetchColumn()) { $pdo->prepare("DELETE FROM user_favorites WHERE user_id=? AND offer_id=?")->execute([$uid, $offerId]); $on = false; }
      else { $pdo->prepare("INSERT INTO user_favorites(user_id,offer_id,created_at) VALUES(?,?,?)")->execute([$uid, $offerId, gmdate('c')]); $on = true; }
      return ['favorite' => $on, 'offer_id' => $offerId];
    }
    if ($path === '/api/account/alert') {
      $st = $pdo->prepare("SELECT active FROM user_alerts WHERE user_id=? AND offer_id=?");
      $st->execute([$uid, $offerId]);
      $cur = $st->fetchColumn();
      if ($cur !== false && (int)$cur === 1) { $pdo->prepare("UPDATE user_alerts SET active=0 WHERE user_id=? AND offer_id=?")->execute([$uid, $offerId]); $on = false; }
      else {
        $price = $pdo->prepare("SELECT price FROM offers WHERE id=?"); $price->execute([$offerId]);
        $pdo->prepare("INSERT INTO user_alerts(user_id,offer_id,target_price,active,created_at) VALUES(?,?,?,1,?) ON CONFLICT(user_id,offer_id) DO UPDATE SET active=1,target_price=excluded.target_price")
          ->execute([$uid, $offerId, $price->fetchColumn() ?: null, gmdate('c')]);
        $on = true;
      }
      return ['alert' => $on, 'offer_id' => $offerId];
    }
    http_response_code(404); return ['error' => 'not found'];
  }
  $fav = $pdo->prepare("SELECT o.* FROM user_favorites f JOIN offers o ON o.id=f.offer_id WHERE f.user_id=? AND o.demo=0 ORDER BY f.created_at DESC LIMIT 100");
  $fav->execute([$uid]);
  $favorites = array_map(fn($r) => api_offer_row($r), $fav->fetchAll());
  $al = $pdo->prepare("SELECT offer_id,target_price FROM user_alerts WHERE user_id=? AND active=1 LIMIT 200");
  $al->execute([$uid]);
  $alerts = array_map(fn($r) => ['offer_id' => (int)$r['offer_id'], 'target_price' => $r['target_price'] !== null ? (float)$r['target_price'] : null], $al->fetchAll());
  $cb = $pdo->prepare("SELECT status,COALESCE(SUM(amount),0) total FROM user_cashback WHERE user_id=? GROUP BY status");
  $cb->execute([$uid]);
  $cashback = ['pending' => 0.0, 'confirmed' => 0.0, 'paid' => 0.0];
  foreach ($cb->fetchAll() as $r) if (isset($cashback[$r['status']])) $cashback[$r['status']] = (float)$r['total'];
  return ['favorites' => $favorites, 'alerts' => $alerts, 'cashback' => $cashback, 'cashback_soon' => true];
}
