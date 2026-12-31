<?php
// Dynamic Whop checkout: no fixed product or checkout. Each purchase
// creates a hidden product, a one-time variant and a checkout session
// through the API, with the offer price and metadata. Configuration
// comes from the environment:
//   WHOP_API_KEY_FILE — file with the API key, outside the web tree, 0600
//                       (default /opt/whop-src/api-key.txt)
//   WHOP_ACCOUNT_ID   — Whop account id that owns the products
// Without a key or account the functions return null, so the page
// stays honest and shows no dead link.
function whop_api_key(): string {
    $keyFile = (string)(getenv('WHOP_API_KEY_FILE') ?: '/opt/whop-src/api-key.txt');
    if ($keyFile === '' || !is_readable($keyFile)) return '';
    return trim((string)@file_get_contents($keyFile));
}
function whop_account_id(): string {
    return trim((string)(getenv('WHOP_ACCOUNT_ID') ?: ''));
}
function whop_sessions_file(): string {
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    return $dir . '/whop_sessions.json';
}
function whop_api(string $key, string $method, string $path, ?array $body = null): ?array {
    $ch = curl_init('https://api.whop.com/api/v1' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($code < 200 || $code >= 300 || !$resp) return null;
    $d = json_decode($resp, true);
    return is_array($d) ? $d : null;
}
/* Creates product + variant + checkout configuration for one offer.
   Returns [session_id, plan_id, purchase_url] or null. */
function whop_dynamic_checkout_create(array $offer): ?array {
    $key = whop_api_key();
    $acc = whop_account_id();
    if ($key === '' || $acc === '') return null;
    $title = mb_substr(trim((string)($offer['title'] ?? 'SRC Selected')), 0, 120);
    $price = round((float)($offer['price'] ?? 0), 2);
    if ($price <= 0) return null;
    $meta = ['offer_id' => (string)($offer['id'] ?? ''), 'source' => 'src.promo'];
    $p = whop_api($key, 'POST', '/products', ['account_id' => $acc, 'title' => $title,
        'visibility' => 'hidden', 'collect_shipping_address' => true, 'metadata' => $meta]);
    if (!$p || empty($p['id'])) return null;
    $v = whop_api($key, 'POST', '/variants', ['account_id' => $acc, 'product_id' => $p['id'],
        'billing_type' => 'one_time', 'initial_price' => $price, 'visibility' => 'hidden']);
    if (!$v || empty($v['id'])) return null;
    $c = whop_api($key, 'POST', '/checkout_configurations', ['account_id' => $acc,
        'variant_id' => $v['id'], 'metadata' => $meta,
        'redirect_url' => 'https://src.promo/account']);
    if (!is_array($c)) return null;
    return [
        'session_id' => $c['id'] ?? null,
        'plan_id' => $c['plan']['id'] ?? $v['id'],
        'purchase_url' => $c['purchase_url'] ?? ($v['purchase_url'] ?? null),
    ];
}
function whop_dynamic_checkout_url(array $offer): ?string {
    $s = whop_dynamic_checkout_create($offer);
    return $s['purchase_url'] ?? null;
}
function whop_dynamic_checkout_session(array $offer): ?array {
    $sessFile = whop_sessions_file();
    if (is_readable($sessFile)) {
        $all = json_decode((string)@file_get_contents($sessFile), true);
        $row = is_array($all) ? ($all[(string)($offer['id'] ?? '')] ?? null) : null;
        if (is_array($row) && !empty($row['plan_id'])) {
            return ['session_id' => $row['session_id'] ?? null,
                'plan_id' => $row['plan_id'],
                'purchase_url' => $row['purchase_url'] ?? null];
        }
    }
    return whop_dynamic_checkout_create($offer);
}
