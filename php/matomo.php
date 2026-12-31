<?php
declare(strict_types=1);
/* Matomo On-Premise server-side tracking (track.src.promo).
   Consent rule: an identified event is sent only when analytics
   consent is present AND a Matomo visitor ID from the consented
   first-party cookie is known. Purchase exists only here, from the
   authenticated network postback, never from a click. */
function matomo_visitor_id(): string {
  foreach ($_COOKIE as $k => $v) {
    if (preg_match('/^_pk_id\.\d+\./', (string)$k) && preg_match('/^([a-f0-9]{16})\./i', (string)$v, $m)) {
      return strtolower($m[1]);
    }
  }
  $mv = strtolower((string)($_GET['mv'] ?? ''));
  return preg_match('/^[a-f0-9]{16}$/', $mv) ? $mv : '';
}
function matomo_send(array $params): bool {
  $token = (string)(getenv('MATOMO_TOKEN') ?: '');
  $url = (string)(getenv('MATOMO_URL') ?: 'http://127.0.0.1:9480/matomo.php');
  if ($token === '' || !function_exists('curl_init')) return false;
  $params = array_merge([
    'idsite' => (int)(getenv('MATOMO_SITE_ID') ?: 1),
    'rec' => 1,
    'apiv' => 1,
    'token_auth' => $token,
    'send_image' => 0,
  ], $params);
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($params),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => 300,
    CURLOPT_TIMEOUT_MS => 1500,
    CURLOPT_HTTPHEADER => ['Host: track.src.promo', 'X-Forwarded-Proto: https'],
  ]);
  curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return $code >= 200 && $code < 300;
}
function matomo_event(string $visitorId, string $category, string $action, string $name = '', $value = null, array $dims = []): bool {
  if (!preg_match('/^[a-f0-9]{16}$/', $visitorId)) return false;
  if (!(function_exists('src_analytics_consent') && src_analytics_consent())) return false;
  $p = [
    '_id' => $visitorId,
    'e_c' => mb_substr($category, 0, 60),
    'e_a' => mb_substr($action, 0, 60),
    'url' => 'https://src.promo' . mb_substr((string)($_SERVER['REQUEST_URI'] ?? '/'), 0, 200),
  ];
  if ($name !== '') $p['e_n'] = mb_substr($name, 0, 120);
  if (is_numeric($value)) $p['e_v'] = (float)$value;
  foreach ($dims as $i => $v) {
    if ($v !== null && $v !== '') $p['dimension' . (int)$i] = mb_substr((string)$v, 0, 100);
  }
  return matomo_send($p);
}
function matomo_purchase(string $visitorId, string $network, string $tid, $offerId, $amount, $commission, string $currency, string $status, bool $isTest, array $offer = []): bool {
  if (!preg_match('/^[a-f0-9]{16}$/', $visitorId)) return false;
  if ($status !== 'approved') {
    return matomo_event($visitorId, 'Purchase', 'postback_' . $status, $network . ':' . $tid,
      is_numeric($commission) ? (float)$commission : null, [104 => $network]);
  }
  $revenue = is_numeric($amount) ? (float)$amount : (is_numeric($commission) ? (float)$commission : 0.0);
  $items = [];
  if ($offerId) {
    $items[] = [
      (string)$offerId,
      mb_substr((string)($offer['title'] ?? ('Offer ' . $offerId)), 0, 120),
      mb_substr((string)($offer['category'] ?? ''), 0, 100),
      is_numeric($offer['price'] ?? null) ? (float)$offer['price'] : $revenue,
      1,
    ];
  }
  return matomo_send([
    '_id' => $visitorId,
    'url' => 'https://src.promo/offer/' . (int)$offerId,
    'idgoal' => 0,
    'ec_id' => ($isTest ? 'test-' : '') . $network . '-' . $tid,
    'revenue' => $revenue,
    'ec_items' => json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    'dimension101' => mb_substr((string)($offer['category'] ?? ''), 0, 100),
    'dimension103' => mb_substr((string)($offer['merchant'] ?? ''), 0, 100),
    'dimension104' => $network,
    'dimension105' => mb_substr((string)($offer['country'] ?? ''), 0, 8),
    'dimension201' => mb_substr((string)($offer['category'] ?? ''), 0, 100),
    'dimension202' => mb_substr((string)($offer['brand'] ?? ''), 0, 100),
  ]);
}

/* GA4 Measurement Protocol purchase, only from authenticated network
   postback and only when a consented GA client_id was stored at click
   time. Disabled until GA4_API_SECRET exists in server .env (created
   in GA4 Admin > Data Streams > Measurement Protocol API secrets).
   Never sends click as purchase; pending/declined are separate events. */
function ga4_client_id(): string {
  if (!(function_exists('src_analytics_consent') && src_analytics_consent())) return '';
  $ga = (string)($_COOKIE['_ga'] ?? '');
  return preg_match('/^GA\d+\.\d+\.(\d+\.\d+)$/', $ga, $m) ? $m[1] : '';
}
function ga4_purchase(string $clientId, string $network, string $tid, $offerId, $amount, $commission, string $currency, string $status, bool $isTest, array $offer = []): bool {
  $mid = (string)(getenv('GA4_MEASUREMENT_ID') ?: 'G-FBERH4QJVC');
  $secret = (string)(getenv('GA4_API_SECRET') ?: '');
  if ($secret === '' || !preg_match('/^\d+\.\d+$/', $clientId) || !function_exists('curl_init')) return false;
  $value = is_numeric($amount) ? (float)$amount : (is_numeric($commission) ? (float)$commission : 0.0);
  $params = [
    'transaction_id' => ($isTest ? 'test-' : '') . $network . '-' . $tid,
    'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'USD',
    'value' => $value,
    'affiliate_network' => $network,
    'commission' => is_numeric($commission) ? (float)$commission : null,
    'items' => [[
      'item_id' => (string)($offerId ?: $tid),
      'item_name' => mb_substr((string)($offer['title'] ?? ('Offer ' . $offerId)), 0, 100),
      'item_category' => mb_substr((string)($offer['category'] ?? ''), 0, 100),
      'item_brand' => mb_substr((string)($offer['brand'] ?? ''), 0, 100),
      'price' => is_numeric($offer['price'] ?? null) ? (float)$offer['price'] : $value,
      'quantity' => 1,
    ]],
  ];
  $event = $status === 'approved' ? 'purchase' : 'affiliate_' . $status;
  $body = json_encode(['client_id' => $clientId, 'events' => [['name' => $event, 'params' => $params]]]);
  $ch = curl_init('https://www.google-analytics.com/mp/collect?measurement_id=' . urlencode($mid) . '&api_secret=' . urlencode($secret));
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => 300, CURLOPT_TIMEOUT_MS => 1500,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
  return $code >= 200 && $code < 300;
}
