<?php
// Checkout 100% dinâmico Whop: nenhum produto/checkout fixo.
// A cada compra cria produto+variante+sessão via API com preço e
// metadata do pedido. Chave em /opt/whop-src/api-key.txt (600).
// Sem chave ou erro -> null (página honesta, sem link morto).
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
function whop_dynamic_checkout_url(array $offer): ?string {
    $keyFile = '/opt/whop-src/api-key.txt';
    if (!is_readable($keyFile)) return null;
    $key = trim((string)file_get_contents($keyFile));
    if ($key === '') return null;
    $acc = 'biz_qhpe9S9a6e79Ix';
    $title = mb_substr(trim((string)($offer['title'] ?? 'SRC Selected')), 0, 120);
    $price = round((float)($offer['price'] ?? 0), 2);
    if ($price <= 0) return null;
    $p = whop_api($key, 'POST', '/products', ['account_id' => $acc, 'title' => $title,
        'visibility' => 'hidden', 'collect_shipping_address' => true,
        'metadata' => ['offer_id' => (string)$offer['id'], 'source' => 'src.promo']]);
    if (!$p || empty($p['id'])) return null;
    $v = whop_api($key, 'POST', '/variants', ['account_id' => $acc, 'product_id' => $p['id'],
        'billing_type' => 'one_time', 'initial_price' => $price, 'visibility' => 'hidden']);
    if (!$v || empty($v['id'])) return null;
    $c = whop_api($key, 'POST', '/checkout_configurations', ['account_id' => $acc,
        'variant_id' => $v['id'],
        'metadata' => ['offer_id' => (string)$offer['id'], 'source' => 'src.promo'],
        'redirect_url' => 'https://src.promo/account']);
    return $c['purchase_url'] ?? ($v['purchase_url'] ?? null);
}
function whop_dynamic_checkout_session(array $offer): ?array {
    $sessFile = __DIR__ . '/whop_sessions.json';
    if (is_readable($sessFile)) {
        $all = json_decode((string)file_get_contents($sessFile), true);
        $row = $all[(string)($offer['id'] ?? '')] ?? null;
        if (is_array($row) && !empty($row['plan_id'])) {
            return ['session_id' => $row['session_id'] ?? null,
                'plan_id' => $row['plan_id'],
                'purchase_url' => $row['purchase_url'] ?? null];
        }
    }
    $keyFile = '/opt/whop-src/api-key.txt';
    if (!is_readable($keyFile)) return null;
    $key = trim((string)file_get_contents($keyFile));
    if ($key === '') return null;
    $acc = 'biz_qhpe9S9a6e79Ix';
    $title = mb_substr(trim((string)($offer['title'] ?? 'SRC Selected')), 0, 120);
    $price = round((float)($offer['price'] ?? 0), 2);
    if ($price <= 0) return null;
    $p = whop_api($key, 'POST', '/products', ['account_id' => $acc, 'title' => $title,
        'visibility' => 'hidden', 'collect_shipping_address' => true,
        'metadata' => ['offer_id' => (string)$offer['id'], 'source' => 'src.promo']]);
    if (!$p || empty($p['id'])) return null;
    $v = whop_api($key, 'POST', '/variants', ['account_id' => $acc, 'product_id' => $p['id'],
        'billing_type' => 'one_time', 'initial_price' => $price, 'visibility' => 'hidden']);
    if (!$v || empty($v['id'])) return null;
    $c = whop_api($key, 'POST', '/checkout_configurations', ['account_id' => $acc,
        'variant_id' => $v['id'],
        'metadata' => ['offer_id' => (string)$offer['id'], 'source' => 'src.promo'],
        'redirect_url' => 'https://src.promo/account']);
    return ['session_id' => $c['id'] ?? null,
        'plan_id' => $c['plan']['id'] ?? $v['id'],
        'purchase_url' => $c['purchase_url'] ?? ($v['purchase_url'] ?? null)];
}
