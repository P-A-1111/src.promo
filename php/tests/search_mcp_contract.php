<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/palv-search-mcp-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$checks = 0;
$server = null;
$mockServer = null;

function check_search_contract(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: {$message}\n";
}

function remove_search_tree(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $child = $path . DIRECTORY_SEPARATOR . $entry;
        is_dir($child) ? remove_search_tree($child) : @unlink($child);
    }
    @rmdir($path);
}

function local_json_request(string $url, string $method = 'GET', ?array $payload = null, array $headers = []): array
{
    $headers[] = 'Accept: application/json';
    $options = ['method' => $method, 'header' => implode("\r\n", $headers), 'timeout' => 3, 'ignore_errors' => true];
    if ($payload !== null) {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $options['content'] = $body;
        $options['header'] .= "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body);
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => $options]));
    if (!is_string($body)) throw new RuntimeException("Local HTTP request failed: $method $url");
    $json = json_decode($body, true);
    if (!is_array($json)) throw new RuntimeException("Invalid JSON from local endpoint: $url; body=" . substr($body, 0, 500));
    return $json;
}
if (!function_exists('locale_countries')) {
    function locale_countries(): array
    {
        return ['BR' => ['Brazil', 'BRL'], 'US' => ['United States', 'USD']];
    }
}
if (!function_exists('api_offer_row')) {
    function api_offer_row(array $r): array
    {
        $price = (float)($r['price'] ?? 0);
        $old = (float)($r['old_price'] ?? 0);
        return [
            'id' => (int)($r['id'] ?? 0),
            'title' => (string)($r['title'] ?? ''),
            'original_title' => (string)($r['title'] ?? ''),
            'type' => (string)($r['type'] ?? 'product'),
            'brand' => (string)($r['brand'] ?? ''),
            'category' => (string)($r['category'] ?? ''),
            'price' => $price,
            'old_price' => $old,
            'currency' => (string)($r['currency'] ?? 'USD'),
            'discount_percent' => $old > $price && $old > 0 ? (int)round((1 - $price / $old) * 100) : 0,
            'image' => (string)($r['image'] ?? ''),
            'url' => (string)($r['url'] ?? ''),
            'merchant' => (string)($r['merchant'] ?? ''),
            'country' => (string)($r['country'] ?? 'global'),
        ];
    }
}

try {
    $env = array_merge(getenv(), [
        'SRC_DB' => $tmp . '/fixture.sqlite',
        'TYPESENSE_API_KEY' => 'fixture-key',
        'TYPESENSE_URL' => 'http://127.0.0.1:1',
        'PALV_EMBED_URL' => 'http://127.0.0.1:1',
        'QDRANT_URL' => 'http://127.0.0.1:1',
        'LIBRETRANSLATE_URL' => 'http://127.0.0.1:1',
        'PALV_IMPORT_MODE' => '1',
        'ALIEXPRESS_APP_SECRET' => '',
        'TAKEADS_PUBLIC_KEY' => '',
        'AWIN_FEED_LIST_URL' => '',
        'AWIN_COUPON_FEED_URL' => '',
        'CJ_COUPON_FEED_URL' => '',
        'ALIEXPRESS_COUPON_FEED_URL' => '',
        'TRAVELPAYOUTS_COUPON_FEED_URL' => '',
    ]);
    foreach ($env as $key => $value) putenv($key . '=' . $value);

    require $root . '/translate.php';
    require $root . '/lib.php';
    require $root . '/recommend.php';
    require $root . '/features.php';
    require $root . '/typesense.php';
    $capEn = 'We’re showing up to 1,080 offers for this search. Refine your search or change the delivery country to see others.';
    $capPt = 'Mostramos até 1.080 ofertas desta busca. Refine a busca ou mude o país de entrega para ver outras.';
    $partialEn = 'We’re showing only part of the offers for this search. To narrow it down, refine your search or change the delivery country.';
    $partialPt = 'Mostramos só parte das ofertas desta busca. Para afinar o resultado, refine a busca ou mude o país de entrega.';
    check_search_contract(search_note('cap', 'en') === $capEn && search_note('cap', 'pt') === $capPt,
        'notas de teto em inglês e português usam exatamente o texto aprovado');
    check_search_contract(search_note('partial', 'en') === $partialEn && search_note('partial', 'pt') === $partialPt,
        'nota de leitura parcial em inglês e português usa o texto aprovado sem número');
    $allLangs = palv_langs();
    check_search_contract(count($allLangs) === 15, 'catálogo de notas de busca cobre os quinze idiomas');
    foreach ($allLangs as $lang) {
        foreach (['found', 'no_results', 'suggestions', 'semantic_long', 'semantic_short', 'cap', 'partial'] as $key) {
            check_search_contract(search_note($key, $lang) !== '', "nota '$key' existe em $lang");
        }
        check_search_contract(preg_match('/1[.,]080/', search_note('cap', $lang)) === 1,
            "nota de teto em $lang mantém o número 1.080 no formato local");
        check_search_contract(search_note('partial', $lang) !== search_note('cap', $lang)
            && preg_match('/\d/u', search_note('partial', $lang)) === 0,
            "nota de leitura parcial em $lang não usa número nem repete a nota de 1.080");
    }
    $pdo = db();
    $insert = $pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,updated_at) VALUES('contract-fixture',?,'product',?,'Northstar Audio',?,?,'USD',? ,?,?,?,?,0,?)");
    for ($i = 1; $i <= 7; $i++) {
        $title = 'Quiet ANC Headphones for Long Flights Model ' . chr(64 + $i);
        $price = 90 + $i * 7;
        $category = $i <= 5 ? 'Audio' : 'Travel';
        $country = $i === 6 ? 'BR' : ($i === 7 ? 'US' : 'global');
        $insert->execute([
            'quiet-' . $i,
            $title,
            $category,
            $price,
            $price * 1.45,
            'https://cdn.example.invalid/headphones-' . $i . '.jpg',
            'https://example.invalid/offer/' . $i,
            'Fixture Audio',
            $country,
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
    }
    $capacityIds = [];
    for ($i = 1; $i <= 1200; $i++) {
        $price = 35 + ($i % 90);
        $insert->execute([
            'capacity-' . $i,
            'CapacityFixture Headphones Model ' . $i,
            'Audio',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/capacity-' . $i . '.jpg',
            'https://example.invalid/capacity/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $capacityIds[] = (int)$pdo->lastInsertId();
    }
    // Pool-tail fixture: Typesense announces 280 hits; 40 are below the
    // quality floor, so the filtered pool ends at 240 while the announced
    // total stays 280 (same shape as white US 800/765 and home US 586/490).
    $tailIds = [];
    for ($i = 1; $i <= 240; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'tail-' . $i,
            'TailFixture Smart Lamp Model ' . $i,
            'Home',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/tail-' . $i . '.jpg',
            'https://example.invalid/tail/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $tailIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 1; $i <= 40; $i++) {
        $insert->execute([
            'tail-junk-' . $i,
            'TailFixture Cheap Lamp Model ' . $i,
            'Home',
            5.0,
            7.0,
            'https://cdn.example.invalid/tail-junk-' . $i . '.jpg',
            'https://example.invalid/tail-junk/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 300 - $i),
        ]);
        $tailIds[] = (int)$pdo->lastInsertId();
    }
    // Pool-tail gap fixture: 100 valid hits, then 10 below the quality
    // floor, then 50 more valid hits. At offset 76 with limit 24 the narrow
    // window (100) looks like the end of the pool; the confirmation read
    // (124) finds 114 valid offers, so that page must keep has_more=true.
    $tailGapIds = [];
    for ($i = 1; $i <= 100; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'tailgap-' . $i,
            'TailGapFixture Desk Lamp Model ' . $i,
            'Home',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/tailgap-' . $i . '.jpg',
            'https://example.invalid/tailgap/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $tailGapIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 1; $i <= 10; $i++) {
        $insert->execute([
            'tailgap-junk-' . $i,
            'TailGapFixture Cheap Lamp Model ' . $i,
            'Home',
            5.0,
            7.0,
            'https://cdn.example.invalid/tailgap-junk-' . $i . '.jpg',
            'https://example.invalid/tailgap-junk/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 200 - $i),
        ]);
        $tailGapIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 101; $i <= 150; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'tailgap-' . $i,
            'TailGapFixture Desk Lamp Model ' . $i,
            'Home',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/tailgap-' . $i . '.jpg',
            'https://example.invalid/tailgap/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 300 - $i),
        ]);
        $tailGapIds[] = (int)$pdo->lastInsertId();
    }
    // Pool-tail late fixture (home US shape): 140 valid hits, then 60 hits
    // below the quality floor, then 20 more valid hits; 220 announced. At
    // offset 116 the narrow window (140) ends at the last valid hit of its
    // block, and even the next page's window (164, which reads 200 hits)
    // still ends there because the gap is 60 hits wide; only a read up to
    // the announced total finds the 20 offers after the gap: that page must
    // keep has_more=true instead of closing early.
    $tailLateIds = [];
    $tailLateAllIds = [];
    for ($i = 1; $i <= 140; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'taillate-' . $i,
            'TailLateFixture Floor Lamp Model ' . $i,
            'Home',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/taillate-' . $i . '.jpg',
            'https://example.invalid/taillate/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $tailLateIds[] = (int)$pdo->lastInsertId();
        $tailLateAllIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 1; $i <= 60; $i++) {
        $insert->execute([
            'taillate-junk-' . $i,
            'TailLateFixture Cheap Lamp Model ' . $i,
            'Home',
            5.0,
            7.0,
            'https://cdn.example.invalid/taillate-junk-' . $i . '.jpg',
            'https://example.invalid/taillate-junk/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 200 - $i),
        ]);
        $tailLateAllIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 141; $i <= 160; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'taillate-' . $i,
            'TailLateFixture Floor Lamp Model ' . $i,
            'Home',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/taillate-' . $i . '.jpg',
            'https://example.invalid/taillate/' . $i,
            'Fixture Home',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 300 - $i),
        ]);
        $tailLateIds[] = (int)$pdo->lastInsertId();
        $tailLateAllIds[] = (int)$pdo->lastInsertId();
    }
    // Generic-topic fixture (sports US shape): eight expanded tokens, each
    // returning a 120-hit list over a shared pool of 260 offers (15-id shift
    // per token, so neighbouring lists overlap). The per-token window grows
    // with the offset, but the announced total must stay the same on every
    // page.
    $genericIds = [];
    for ($i = 1; $i <= 260; $i++) {
        $price = 40 + ($i % 60);
        $insert->execute([
            'generic-' . $i,
            'GenericFixture Sports Gear Model ' . $i,
            'Sports',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/generic-' . $i . '.jpg',
            'https://example.invalid/generic/' . $i,
            'Fixture Sports',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $genericIds[] = (int)$pdo->lastInsertId();
    }
    $thinPrice = 79.0;
    $insert->execute(['thin-1', 'ThinFixture Headphones Model A', 'Audio', $thinPrice, $thinPrice * 1.4,
        'https://cdn.example.invalid/thin.jpg', 'https://example.invalid/thin', 'Fixture Audio', 'global', gmdate('c')]);
    $thinId = (int)$pdo->lastInsertId();
    $windowIds = [];
    for ($i = 1; $i <= 245; $i++) {
        $price = 40 + ($i % 50);
        $insert->execute([
            'window-' . $i,
            'WindowFixture Headphones Model ' . $i,
            'Audio',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/window-' . $i . '.jpg',
            'https://example.invalid/window/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $windowIds[] = (int)$pdo->lastInsertId();
    }
    // Five missing IDs complete the 250-hit first batch; they mimic hits
    // filtered out before the offer pool, leaving 245 usable offers.
    for ($i = 1; $i <= 5; $i++) $windowIds[] = 900000000 + $i;
    // Device-query fixture: 300 hits announced, 260 usable phones and 40
    // accessories (cases/chargers) that the device filter must drop. Enough
    // hits to cross the 250-hit batch boundary and expose page/offset reuse.
    $deviceIds = [];
    for ($i = 1; $i <= 260; $i++) {
        $price = 180 + ($i % 70);
        $insert->execute([
            'device-' . $i,
            'DeviceFixture Smart Phone Model ' . $i,
            'Electronics',
            $price,
            $price * 1.3,
            'https://cdn.example.invalid/device-' . $i . '.jpg',
            'https://example.invalid/device/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $deviceIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 1; $i <= 40; $i++) {
        $price = 20 + ($i % 15);
        $insert->execute([
            'device-acc-' . $i,
            'DeviceFixture Charger Cable Case for Phone ' . $i,
            'Electronics',
            $price,
            $price * 1.3,
            'https://cdn.example.invalid/device-acc-' . $i . '.jpg',
            'https://example.invalid/device-acc/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $deviceIds[] = (int)$pdo->lastInsertId();
    }
    $completeIds = [];
    for ($i = 1; $i <= 51; $i++) {
        $price = 45 + ($i % 40);
        $insert->execute([
            'complete-' . $i,
            'CompleteFixture Headphones Model ' . $i,
            'Audio',
            $price,
            $price * 1.4,
            'https://cdn.example.invalid/complete-' . $i . '.jpg',
            'https://example.invalid/complete/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
        $completeIds[] = (int)$pdo->lastInsertId();
    }
    // Ten cheap hits fail the product quality floor and 31 IDs are absent:
    // Typesense announces 92 hits, but only 51 offers survive the filters.
    for ($i = 1; $i <= 10; $i++) {
        $insert->execute([
            'complete-cheap-' . $i,
            'CompleteFixture Cheap Accessory Model ' . $i,
            'Audio',
            5.0,
            7.0,
            'https://cdn.example.invalid/complete-cheap-' . $i . '.jpg',
            'https://example.invalid/complete-cheap/' . $i,
            'Fixture Audio',
            'global',
            gmdate('Y-m-d\TH:i:s\Z', time() - 100 - $i),
        ]);
        $completeIds[] = (int)$pdo->lastInsertId();
    }
    for ($i = 1; $i <= 31; $i++) $completeIds[] = 910000000 + $i;
    check_search_contract(count($windowIds) === 250
        && (int)$pdo->query("SELECT COUNT(*) FROM offers WHERE external_id LIKE 'window-%'")->fetchColumn() === 245,
        'fixture de janela contém 245 ofertas reais e um primeiro lote de 250 hits');
    check_search_contract(count($completeIds) === 92
        && (int)$pdo->query("SELECT COUNT(*) FROM offers WHERE external_id LIKE 'complete-%'")->fetchColumn() === 61,
        'fixture de leitura completa anuncia 92 hits com 51 ofertas válidas após os filtros');
    check_search_contract((int)$pdo->query("SELECT COUNT(*) FROM offers WHERE external_id LIKE 'quiet-%'")->fetchColumn() === 7,
        'fixture SQLite isolado contém sete resultados de fones');
    check_search_contract(count($tailIds) === 280
        && (int)$pdo->query("SELECT COUNT(*) FROM offers WHERE external_id LIKE 'tail-%' AND external_id NOT LIKE 'tail-junk-%'")->fetchColumn() === 240,
        'fixture de fim de pool anuncia 280 hits com 240 ofertas válidas após os filtros');
    $quietIds = array_map('intval', $pdo->query("SELECT id FROM offers WHERE external_id LIKE 'quiet-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    check_search_contract(count($capacityIds) === 1200 && $thinId > 0,
        'fixture local inclui 1.200 matches para testar o limite e um item thin para o fallback');
    // SQLite fallback contract: no Typesense, no embedding, no network.
    $savedTsKey = getenv('TYPESENSE_API_KEY');
    putenv('TYPESENSE_API_KEY=');
    try {
        $sqAll = search_offers(['q' => 'capacityfixture', 'limit' => 50, 'offset' => 0]);
        $sqIds = array_map('intval', array_column($sqAll['offers'], 'id'));
        $sq0 = search_offers(['q' => 'capacityfixture', 'limit' => 5, 'offset' => 0]);
        $sq1 = search_offers(['q' => 'capacityfixture', 'limit' => 5, 'offset' => 1]);
        $sq5 = search_offers(['q' => 'capacityfixture', 'limit' => 5, 'offset' => 5]);
        check_search_contract(array_map('intval', array_column($sq0['offers'], 'id')) === array_slice($sqIds, 0, 5)
            && array_map('intval', array_column($sq1['offers'], 'id')) === array_slice($sqIds, 1, 5)
            && array_map('intval', array_column($sq5['offers'], 'id')) === array_slice($sqIds, 5, 5),
            'fallback SQLite preserva a mesma ordem nas páginas 0/1/5');
        check_search_contract((int)$sq0['total'] === 1200 && (int)$sq1['total'] === 1200 && (int)$sq5['total'] === 1200
            && ($sq0['engine'] ?? '') === 'sqlite',
            'fallback SQLite mantém total e engine estáveis nas páginas 0/1/5');
        $sqEdge = search_offers(['q' => 'capacityfixture', 'limit' => 50, 'offset' => 1000]);
        check_search_contract(count($sqEdge['offers']) === 0 && (int)$sqEdge['total'] === 1200
            && ($sqEdge['has_more'] ?? null) === false && ($sqEdge['truncated'] ?? null) === true
            && ($sqEdge['note'] ?? '') === $capEn,
            'fallback SQLite na borda 1.000/1.200 retorna 0 ofertas, total=1200, has_more=false e truncated=true');
        $sqEdgePt = search_offers(['q' => 'capacityfixture', 'limit' => 50, 'offset' => 1000, 'lang' => 'pt']);
        check_search_contract(($sqEdgePt['note'] ?? '') === $capPt && ($sqEdgePt['truncated'] ?? null) === true,
            'fallback SQLite usa a nota de teto aprovada em pt-BR e mantém truncated=true');
        $sqQuietAll = search_offers(['q' => 'quiet headphones for long flights', 'limit' => 10, 'offset' => 0]);
        $sqQuietIds = array_map('intval', array_column($sqQuietAll['offers'] ?? [], 'id'));
        $sqAudio = search_offers(['q' => 'quiet headphones for long flights', 'category' => 'audio', 'limit' => 10, 'offset' => 0]);
        $sqTravel = search_offers(['q' => 'quiet headphones for long flights', 'category' => 'travel', 'limit' => 10, 'offset' => 0]);
        $sqBr = search_offers(['q' => 'quiet headphones for long flights', 'country' => 'BR', 'limit' => 10, 'offset' => 0]);
        $sqUs = search_offers(['q' => 'quiet headphones for long flights', 'country' => 'US', 'limit' => 10, 'offset' => 0]);
        $sqCombined = search_offers(['q' => 'quiet headphones for long flights', 'category' => 'travel', 'country' => 'BR', 'limit' => 10, 'offset' => 0]);
        check_search_contract(count($sqQuietIds) === 7 && (int)($sqQuietAll['total'] ?? 0) === 7
            && ($sqQuietAll['truncated'] ?? null) === false,
            'fallback SQLite sem filtros mantém os sete resultados e truncated=false');
        $sqAudioIds = array_map('intval', array_column($sqAudio['offers'] ?? [], 'id'));
        $sqAudioExpected = array_values(array_intersect($sqQuietIds, array_slice($quietIds, 0, 5)));
        sort($sqAudioIds); sort($sqAudioExpected);
        check_search_contract(count($sqAudio['offers'] ?? []) === 5 && (int)($sqAudio['total'] ?? 0) === 5
            && $sqAudioIds === $sqAudioExpected,
            'fallback SQLite filtra category=audio por LIKE case-insensitive');
        $sqTravelIds = array_map('intval', array_column($sqTravel['offers'] ?? [], 'id'));
        $sqTravelExpected = array_values(array_intersect($sqQuietIds, array_slice($quietIds, 5, 2)));
        sort($sqTravelIds); sort($sqTravelExpected);
        check_search_contract(count($sqTravel['offers'] ?? []) === 2 && (int)($sqTravel['total'] ?? 0) === 2
            && $sqTravelIds === $sqTravelExpected,
            'fallback SQLite filtra category=travel');
        $sqBrIds = array_map('intval', array_column($sqBr['offers'] ?? [], 'id'));
        $sqBrExpected = array_values(array_intersect($sqQuietIds, array_merge(array_slice($quietIds, 0, 5), [$quietIds[5]])));
        sort($sqBrIds); sort($sqBrExpected);
        check_search_contract(count($sqBr['offers'] ?? []) === 6 && (int)($sqBr['total'] ?? 0) === 6
            && $sqBrIds === $sqBrExpected,
            'fallback SQLite normaliza country=BR para ship_country');
        $sqUsIds = array_map('intval', array_column($sqUs['offers'] ?? [], 'id'));
        $sqUsExpected = array_values(array_intersect($sqQuietIds, array_merge(array_slice($quietIds, 0, 5), [$quietIds[6]])));
        sort($sqUsIds); sort($sqUsExpected);
        check_search_contract(count($sqUs['offers'] ?? []) === 6 && (int)($sqUs['total'] ?? 0) === 6
            && $sqUsIds === $sqUsExpected,
            'fallback SQLite normaliza country=US para ship_country');
        check_search_contract(count($sqCombined['offers'] ?? []) === 1 && (int)($sqCombined['total'] ?? 0) === 1
            && (int)($sqCombined['offers'][0]['id'] ?? 0) === $quietIds[5],
            'fallback SQLite combina category e country');
        $sqPtFound = search_offers(['q' => 'quiet headphones for long flights', 'limit' => 10, 'offset' => 0, 'lang' => 'pt']);
        check_search_contract(($sqPtFound['note'] ?? '') === search_note('found', 'pt')
            && str_starts_with((string)($sqPtFound['note'] ?? ''), 'Resultados correspondem'),
            'fallback SQLite localiza a nota de resultados encontrados em pt-BR');
        $sqNone = search_offers(['q' => 'quiet headphones for long flights', 'category' => 'nonexistent', 'limit' => 10, 'offset' => 0, '_no_realtime' => 1, 'lang' => 'pt']);
        check_search_contract(($sqNone['offers'] ?? []) === [] && ($sqNone['note'] ?? '') === search_note('no_results', 'pt')
            && ($sqNone['truncated'] ?? null) === false,
            'fallback SQLite localiza a nota de nenhum resultado em pt-BR e mantém truncated=false');
        $sqSuggest = search_offers(['q' => '', 'limit' => 10, 'offset' => 0, 'lang' => 'pt']);
        check_search_contract(($sqSuggest['note'] ?? '') === search_note('suggestions', 'pt')
            && ($sqSuggest['truncated'] ?? null) === false,
            'fallback SQLite localiza a nota de sugestões em pt-BR e mantém truncated=false');
    } finally {
        putenv('TYPESENSE_API_KEY=' . ($savedTsKey === false ? '' : $savedTsKey));
    }

    // Pure fusion test: explicit semantic rows make the ranking deterministic
    // without embedding, Qdrant or any external service.
    $query = 'quiet headphones for long flights';
    $exact = [];
    for ($i = 1; $i <= 7; $i++) $exact[] = ['id' => $i, 'title' => 'Keyword result ' . $i];
    $semanticRows = [
        ['id' => 90, 'title' => 'Semantic result A', 'semantic_score' => 0.96],
        ['id' => 91, 'title' => 'Semantic result B', 'semantic_score' => 0.94],
        ['id' => 3, 'title' => 'Semantic result overlapping keyword', 'semantic_score' => 0.93],
    ];
    $base = ['query' => $query, 'offers' => $exact, 'total' => 7, 'offset' => 0,
        'has_more' => true, 'engine' => 'typesense', 'suggestions' => []];
    $canonicalIds = [90, 91, 3, 1, 2, 4, 5, 6, 7];
    foreach ([0, 1, 5] as $offset) {
        $merged = semantic_blend_candidates($base, ['q' => $query, 'limit' => 5, 'offset' => $offset], $semanticRows);
        $ids = array_map('intval', array_column($merged['offers'], 'id'));
        check_search_contract($ids === array_slice($canonicalIds, $offset, 5),
            "fusão semântica mantém a ordem canônica no offset=$offset");
        check_search_contract(($merged['total'] ?? null) === 9 && ($merged['offset'] ?? null) === $offset,
            "total e offset permanecem estáveis na fusão semântica, offset=$offset");
        check_search_contract(($merged['engine'] ?? '') === 'typesense+qdrant'
            && ($merged['has_more'] ?? null) === (($offset + count($ids)) < 9),
            "mecanismo e has_more refletem a página combinada, offset=$offset");
        check_search_contract(($merged['truncated'] ?? null) === false,
            "fusão semântica sem teto mantém truncated=false, offset=$offset");
    }

    $bigExact = [];
    for ($i = 1; $i <= 1000; $i++) $bigExact[] = ['id' => $i, 'title' => 'Exact candidate ' . $i];
    $bigSemantic = [];
    for ($i = 1; $i <= 80; $i++) $bigSemantic[] = ['id' => 2000 + $i, 'title' => 'Semantic candidate ' . $i];
    $bigBase = ['query' => 'capacity headphones long flights', 'offers' => $bigExact, 'total' => 1005,
        'offset' => 0, 'has_more' => true, 'engine' => 'typesense', 'suggestions' => [],
        '_candidate_window_limit' => 1000];
    $bigCanonicalIds = array_merge(array_column($bigSemantic, 'id'), array_column($bigExact, 'id'));
    foreach ([999, 1000, 1001, 1079, 1080, 5000] as $offset) {
        $merged = semantic_blend_candidates($bigBase,
            ['q' => 'capacity headphones long flights', 'limit' => 5, 'offset' => $offset], $bigSemantic);
        $ids = array_map('intval', array_column($merged['offers'], 'id'));
        check_search_contract($ids === array_slice($bigCanonicalIds, $offset, 5),
            "janela semântica de até 1.080 candidatos preserva a página em offset=$offset");
        check_search_contract(($merged['total'] ?? null) === 1080
            && ($merged['has_more'] ?? null) === (($offset + count($ids)) < 1080)
            && ($merged['truncated'] ?? null) === true,
            "offset alto respeita total, disponibilidade real de semântica e truncated=true, offset=$offset");
    }
    $qaCapBase = ['query' => 'capacity headphones long flights', 'offers' => $bigExact, 'total' => 1200,
        'offset' => 0, 'has_more' => true, 'engine' => 'typesense', 'suggestions' => []];
    $qaExactIds = array_column($bigExact, 'id');
    foreach ([999, 1000, 1079, 1080, 5000] as $offset) {
        $merged = semantic_blend_candidates($qaCapBase,
            ['q' => 'capacity headphones long flights', 'limit' => 50, 'offset' => $offset], []);
        $ids = array_map('intval', array_column($merged['offers'], 'id'));
        $expected = array_slice($qaExactIds, $offset, 50);
        check_search_contract($ids === $expected && count($ids) === ($offset === 999 ? 1 : 0),
            "fixture QA sem semântica termina no candidato 1.000, offset=$offset");
        check_search_contract(($merged['total'] ?? null) === 1200 && ($merged['has_more'] ?? null) === false
            && ($merged['truncated'] ?? null) === true,
            "fixture QA mantém total backend, has_more=false e truncated=true ao fim do cap, offset=$offset");
        check_search_contract(($merged['note'] ?? '') === $capEn,
            "fixture QA explica truncamento da janela acessível, offset=$offset");
    }
    $qaCapPt = semantic_blend_candidates($qaCapBase,
        ['q' => 'capacity headphones long flights', 'limit' => 50, 'offset' => 1080, 'lang' => 'pt'], []);
    check_search_contract(($qaCapPt['note'] ?? '') === $capPt && ($qaCapPt['truncated'] ?? null) === true,
        'fusão semântica usa a nota de teto aprovada em pt-BR e mantém truncated=true');

    $fixtureIds = $quietIds;
    $mockStateFile = $tmp . '/typesense-state.json';
    file_put_contents($mockStateFile, json_encode(['health_calls' => 0, 'imports' => 0, 'searches' => []]));
    $mockRouter = $tmp . '/typesense-mock.php';
    file_put_contents($mockRouter, <<<'PHP'
<?php
header('Content-Type: application/json; charset=utf-8');
$stateFile = (string)getenv('MOCK_STATE_FILE');
$state = json_decode((string)@file_get_contents($stateFile), true) ?: ['health_calls' => 0, 'imports' => 0, 'searches' => []];
$saveState = static function () use (&$state, $stateFile): void { file_put_contents($stateFile, json_encode($state)); };
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($path === '/health') { $state['health_calls']++; $saveState(); echo '{"ok":true}'; exit; }
if (str_contains($path, '/documents/import')) { $state['imports']++; $saveState(); echo "{\"success\":true}\n"; exit; }
if ($path === '/collections' && $method === 'GET') { echo '[]'; exit; }
if ($path === '/collections' && $method === 'POST') { echo '{}'; exit; }
if ($path === '/aliases/offers' || (str_contains($path, '/collections/') && $method === 'DELETE')) { echo '{}'; exit; }
if (!str_ends_with($path, '/documents/search')) { echo '{}'; exit; }
$q = strtolower(trim((string)($_GET['q'] ?? '')));
$state['searches'][$q] = ($state['searches'][$q] ?? 0) + 1;
$saveState();
$idsFromEnv = static fn(string $key): array => array_values(array_filter(array_map('intval', explode(',', (string)getenv($key)))));
$foundOverride = null;
if ($q === 'capacityfixture') $ids = $idsFromEnv('MOCK_TS_CAPACITY_IDS');
elseif ($q === 'completefixture') $ids = $idsFromEnv('MOCK_TS_COMPLETE_IDS');
elseif ($q === 'tailfixture') $ids = $idsFromEnv('MOCK_TS_TAIL_IDS');
elseif ($q === 'tailgapfixture') $ids = $idsFromEnv('MOCK_TS_TAILGAP_IDS');
elseif ($q === 'taillatefixture') $ids = $idsFromEnv('MOCK_TS_TAILLATE_IDS');
elseif (in_array($q, ['sneakers', 'bicycle', 'dumbbell', 'yoga', 'tent', 'fishing', 'scooter', 'backpack'], true)) {
    $genericPool = $idsFromEnv('MOCK_TS_GENERIC_IDS');
    $genericIdx = array_search($q, ['sneakers', 'bicycle', 'dumbbell', 'yoga', 'tent', 'fishing', 'scooter', 'backpack'], true);
    $ids = array_slice($genericPool, (int)$genericIdx * 15, 120);
}
elseif ($q === 'iphone') $ids = $idsFromEnv('MOCK_TS_DEVICE_IDS');
elseif ($q === 'ipad') $ids = $idsFromEnv('MOCK_TS_CAPACITY_IDS');
elseif ($q === 'windowfixture' || $q === 'windowfailfixture') {
    $ids = $idsFromEnv('MOCK_TS_WINDOW_IDS');
    $foundOverride = 886;
} elseif ($q === 'thinfixture') $ids = (int)$state['imports'] > 0 ? $idsFromEnv('MOCK_TS_THIN_IDS') : [];
else $ids = $idsFromEnv('MOCK_TS_IDS');
$perPage = min(250, max(1, (int)($_GET['per_page'] ?? 24)));
// Typesense 29 gives `page` precedence over `offset`: page=1 together with
// offset=250 repeats the first batch. The mock reproduces that so a client
// sending both parameters is caught here instead of only in production.
if (isset($_GET['page']) && $_GET['page'] !== '') {
    $offset = (max(1, (int)$_GET['page']) - 1) * $perPage;
} else {
    $offset = max(0, (int)($_GET['offset'] ?? 0));
}
if ($foundOverride !== null && $offset >= 250) {
    if ($q === 'windowfailfixture') {
        http_response_code(500);
        echo json_encode(['message' => 'mock second batch failure']);
        exit;
    }
    echo json_encode(['found' => $foundOverride, 'hits' => []]);
    exit;
}
$hits = [];
foreach (array_slice($ids, $offset, $perPage) as $index => $id) {
    $hits[] = ['document' => ['id' => (string)$id, 'rank_score' => 1000 - $offset - $index]];
}
echo json_encode(['found' => $foundOverride ?? count($ids), 'hits' => $hits], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
PHP
    );
    $mockListener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$mockListener) throw new RuntimeException("Cannot reserve mock port: $errstr ($errno)");
    $mockAddress = stream_socket_get_name($mockListener, false);
    $mockPort = (int)substr(strrchr((string)$mockAddress, ':'), 1);
    fclose($mockListener);
    $env['MOCK_TS_IDS'] = implode(',', $fixtureIds);
    $env['MOCK_TS_CAPACITY_IDS'] = implode(',', $capacityIds);
    $env['MOCK_TS_COMPLETE_IDS'] = implode(',', $completeIds);
    $env['MOCK_TS_TAIL_IDS'] = implode(',', $tailIds);
    $env['MOCK_TS_TAILGAP_IDS'] = implode(',', $tailGapIds);
    $env['MOCK_TS_TAILLATE_IDS'] = implode(',', $tailLateAllIds);
    $env['MOCK_TS_GENERIC_IDS'] = implode(',', $genericIds);
    $env['MOCK_TS_WINDOW_IDS'] = implode(',', $windowIds);
    $env['MOCK_TS_DEVICE_IDS'] = implode(',', $deviceIds);
    $env['MOCK_TS_THIN_IDS'] = (string)$thinId;
    $env['MOCK_STATE_FILE'] = $mockStateFile;
    $env['TYPESENSE_URL'] = 'http://127.0.0.1:' . $mockPort;
    putenv('MOCK_TS_IDS=' . $env['MOCK_TS_IDS']);
    putenv('MOCK_TS_CAPACITY_IDS=' . $env['MOCK_TS_CAPACITY_IDS']);
    putenv('MOCK_TS_COMPLETE_IDS=' . $env['MOCK_TS_COMPLETE_IDS']);
    putenv('MOCK_TS_TAIL_IDS=' . $env['MOCK_TS_TAIL_IDS']);
    putenv('MOCK_TS_TAILGAP_IDS=' . $env['MOCK_TS_TAILGAP_IDS']);
    putenv('MOCK_TS_TAILLATE_IDS=' . $env['MOCK_TS_TAILLATE_IDS']);
    putenv('MOCK_TS_GENERIC_IDS=' . $env['MOCK_TS_GENERIC_IDS']);
    putenv('MOCK_TS_WINDOW_IDS=' . $env['MOCK_TS_WINDOW_IDS']);
    putenv('MOCK_TS_DEVICE_IDS=' . $env['MOCK_TS_DEVICE_IDS']);
    putenv('MOCK_TS_THIN_IDS=' . $env['MOCK_TS_THIN_IDS']);
    putenv('MOCK_STATE_FILE=' . $env['MOCK_STATE_FILE']);
    putenv('TYPESENSE_URL=' . $env['TYPESENSE_URL']);
    $mockLog = $tmp . '/typesense-mock.log';
    $mockServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $mockPort, $mockRouter], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $mockLog, 'a'],
        2 => ['file', $mockLog, 'a'],
    ], $mockPipes, $tmp, $env);
    if (!is_resource($mockServer)) throw new RuntimeException('Could not start local Typesense mock');
    $mockReady = false;
    for ($i = 0; $i < 60; $i++) {
        $socket = @fsockopen('127.0.0.1', $mockPort, $socketErrno, $socketError, 0.1);
        if (is_resource($socket)) { fclose($socket); $mockReady = true; break; }
        usleep(100000);
    }
    if (!$mockReady) throw new RuntimeException('Local Typesense mock did not start: ' . (@file_get_contents($mockLog) ?: 'no log'));

    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$listener) throw new RuntimeException("Cannot reserve local port: $errstr ($errno)");
    $address = stream_socket_get_name($listener, false);
    $port = (int)substr(strrchr((string)$address, ':'), 1);
    fclose($listener);
    $log = $tmp . '/php-server.log';
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/index.php'], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ], $pipes, $root, $env);
    if (!is_resource($server)) throw new RuntimeException('Could not start isolated PHP server');

    $ready = false;
    for ($i = 0; $i < 60; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $socketErrno, $socketError, 0.1);
        if (is_resource($socket)) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('Isolated PHP server did not start: ' . (@file_get_contents($log) ?: 'no log'));
    $baseUrl = 'http://127.0.0.1:' . $port;
    check_search_contract(str_starts_with((string)@file_get_contents($baseUrl . '/healthz'), 'ok'),
        'servidor de integração atende apenas em loopback');

    $toolList = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list',
    ]);
    $searchTool = null;
    foreach (($toolList['result']['tools'] ?? []) as $tool) {
        if (($tool['name'] ?? '') === 'search_offers') $searchTool = $tool;
    }
    $mcpOffsetSchema = $searchTool['inputSchema']['properties']['offset'] ?? [];
    check_search_contract(($mcpOffsetSchema['minimum'] ?? null) === 0 && ($mcpOffsetSchema['maximum'] ?? null) === 1079,
        'schema MCP documenta offset entre 0 e 1.079 para a janela combinada');
    $openapi = local_json_request($baseUrl . '/openapi.json');
    $apiOffsetSchema = null;
    foreach (($openapi['paths']['/api/search']['get']['parameters'] ?? []) as $parameter) {
        if (($parameter['name'] ?? '') === 'offset') $apiOffsetSchema = $parameter['schema'] ?? null;
    }
    check_search_contract(($apiOffsetSchema['minimum'] ?? null) === 0 && ($apiOffsetSchema['maximum'] ?? null) === 1079,
        'OpenAPI documenta o mesmo limite de offset da ferramenta MCP');
    $mcpOffsetDescription = strtolower((string)($mcpOffsetSchema['description'] ?? ''));
    $mcpToolDescription = strtolower((string)($searchTool['description'] ?? ''));
    $apiOffsetDescription = strtolower((string)($apiOffsetSchema['description'] ?? ''));
    check_search_contract(str_contains($mcpOffsetDescription, 'maximum offset is 1,079')
        && str_contains($mcpOffsetDescription, 'larger values are limited to 1,079'),
        'descrição do offset MCP diz máximo 1.079 e que valores maiores são limitados a 1.079');
    check_search_contract(str_contains($mcpToolDescription, 'maximum offset is 1,079')
        && str_contains($mcpToolDescription, 'larger values are limited to 1,079')
        && str_contains($mcpToolDescription, 'truncated=true'),
        'descrição da ferramenta MCP diz máximo 1.079, limite para valores maiores e campo truncated');
    check_search_contract(str_contains($apiOffsetDescription, 'maximum offset is 1,079')
        && str_contains($apiOffsetDescription, 'larger values are limited to 1,079'),
        'descrição do offset no OpenAPI diz máximo 1.079 e que valores maiores são limitados a 1.079');

    $reference = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => $query, 'limit' => 10, 'offset' => 0,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    $referenceIds = array_map('intval', array_column($reference['offers'] ?? [], 'id'));
    check_search_contract(count($referenceIds) === 7 && ($reference['total'] ?? null) === 7,
        'API local retorna sete resultados do catálogo fixture');
    check_search_contract(($reference['note'] ?? '') === search_note('found', 'en')
        && ($reference['truncated'] ?? null) === false,
        'API sem lang usa a nota de resultados encontrados em inglês e truncated=false');
    $referencePtArgs = ['q' => $query, 'limit' => 10, 'offset' => 0, 'lang' => 'pt'];
    $referencePt = local_json_request($baseUrl . '/api/search?' . http_build_query($referencePtArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $referencePtRpc = local_json_request($baseUrl . '/mcp?lang=pt', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'reference-pt', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => ['q' => $query, 'limit' => 10, 'offset' => 0]],
    ]);
    $referencePtMcp = $referencePtRpc['result']['structuredContent'] ?? null;
    $referencePtIds = array_map('intval', array_column($referencePt['offers'] ?? [], 'id'));
    check_search_contract($referencePtIds === $referenceIds
        && ($referencePt['note'] ?? '') === search_note('found', 'pt')
        && str_starts_with((string)($referencePt['note'] ?? ''), 'Resultados correspondem')
        && ($referencePtMcp['note'] ?? '') === ($referencePt['note'] ?? '')
        && ($referencePt['truncated'] ?? null) === false && ($referencePtMcp['truncated'] ?? null) === false,
        'API e MCP com lang=pt retornam os mesmos IDs, a nota de resultados em pt-BR e truncated=false');
    $filterCases = [
        ['name' => 'category=audio', 'args' => ['category' => 'audio'], 'allowed' => array_slice($quietIds, 0, 5)],
        ['name' => 'category=travel', 'args' => ['category' => 'travel'], 'allowed' => array_slice($quietIds, 5, 2)],
        ['name' => 'country=BR', 'args' => ['country' => 'BR'], 'allowed' => array_merge(array_slice($quietIds, 0, 5), [$quietIds[5]])],
        ['name' => 'country=US', 'args' => ['country' => 'US'], 'allowed' => array_merge(array_slice($quietIds, 0, 5), [$quietIds[6]])],
        ['name' => 'category=travel&country=BR', 'args' => ['category' => 'travel', 'country' => 'BR'], 'allowed' => [$quietIds[5]]],
    ];
    foreach ($filterCases as $case) {
        $args = array_merge(['q' => $query, 'limit' => 10, 'offset' => 0], $case['args']);
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'filter-' . $case['name'], 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $expectedIds = array_values(array_intersect($referenceIds, $case['allowed']));
        $actualIds = array_map('intval', array_column($api['offers'] ?? [], 'id'));
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && ($api['total'] ?? null) === ($mcp['total'] ?? null)
            && ($api['has_more'] ?? null) === ($mcp['has_more'] ?? null)
            && ($api['truncated'] ?? null) === false && ($mcp['truncated'] ?? null) === false,
            "filtro {$case['name']} mantém ofertas e metadados iguais entre API e MCP, sem truncamento");
        check_search_contract($actualIds === $expectedIds && $actualIds !== $referenceIds
            && count($actualIds) === count($case['allowed']),
            "filtro {$case['name']} aplica categoria/país e difere do resultado sem filtro");
    }

    foreach ([0, 1, 5] as $offset) {
        $args = ['q' => $query, 'limit' => 5, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'search-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp), "MCP search_offers executa a consulta no offset=$offset");
        check_search_contract(($api['offers'] ?? null) === ($mcp['offers'] ?? null),
            "API e MCP retornam os mesmos resultados no offset=$offset");
        foreach (['query', 'total', 'offset', 'has_more', 'truncated', 'engine', 'note', 'suggestions'] as $key) {
            check_search_contract(($api[$key] ?? null) === ($mcp[$key] ?? null),
                "API e MCP compartilham metadado '$key' no offset=$offset");
        }
        check_search_contract(($api['truncated'] ?? null) === false && ($mcp['truncated'] ?? null) === false,
            "página sem teto mantém truncated=false em API e MCP, offset=$offset");
        $expectedIds = array_slice($referenceIds, $offset, 5);
        $actualIds = array_map('intval', array_column($api['offers'] ?? [], 'id'));
        check_search_contract($actualIds === $expectedIds,
            "API mantém continuidade da sequência para limit=5 offset=$offset");
        check_search_contract(($api['total'] ?? null) === 7 && ($api['engine'] ?? null) === 'typesense',
            "total e mecanismo Typesense permanecem estáveis no offset=$offset");
    }

    $capacityWindowTruncated = [];
    foreach ([0, 1, 5] as $offset) {
        $args = ['q' => 'capacityfixture', 'limit' => 5, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'capacity-window-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $capacityWindowTruncated[] = $api['truncated'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && ($api['total'] ?? null) === 1200 && ($api['truncated'] ?? null) === false
            && ($mcp['truncated'] ?? null) === false,
            "página inicial da fixture de capacidade mantém truncated=false em API e MCP, offset=$offset");
    }
    check_search_contract(count($capacityWindowTruncated) === 3
        && $capacityWindowTruncated[0] === false && $capacityWindowTruncated[1] === false
        && $capacityWindowTruncated[2] === false,
        'truncated permanece estável e false nas páginas 0/1/5 do mesmo conjunto sem teto');

    foreach ([995, 999, 1000, 1001, 1079, 1080, 5000] as $offset) {
        $args = ['q' => 'capacityfixture', 'limit' => 5, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'capacity-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $expectedCount = $offset === 995 ? 5 : ($offset === 999 ? 1 : 0);
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null),
            "API e MCP preservam resultados iguais perto/acima do teto no offset=$offset");
        check_search_contract(count($api['offers'] ?? []) === $expectedCount && ($api['total'] ?? null) === 1200
            && ($api['has_more'] ?? null) === false,
            "janela keyword encerra corretamente em 1.000 resultados no offset=$offset");
        check_search_contract(($api['note'] ?? '') === $capEn,
            "resposta usa a nota de teto aprovada quando a janela acaba, offset=$offset");
        if ($offset > 1079) {
            check_search_contract(($api['offers'] ?? []) === [] && ($api['has_more'] ?? null) === false
                && ($api['note'] ?? '') === $capEn
                && ($api['offset'] ?? null) === 1079 && ($mcp['offset'] ?? null) === 1079,
                "offset $offset é limitado a 1.079 e retorna página vazia terminal com nota");
        }
        foreach (['query', 'total', 'offset', 'has_more', 'truncated', 'engine', 'note', 'suggestions'] as $key) {
            check_search_contract(($api[$key] ?? null) === ($mcp[$key] ?? null),
                "API e MCP compartilham '$key' em offset alto $offset");
        }
        check_search_contract(($api['truncated'] ?? null) === true && ($mcp['truncated'] ?? null) === true,
            "resposta no teto expõe truncated=true em API e MCP, offset=$offset");
    }

    $ptCapArgs = ['q' => 'capacityfixture', 'limit' => 5, 'offset' => 1080, 'lang' => 'pt'];
    $ptCapApi = local_json_request($baseUrl . '/api/search?' . http_build_query($ptCapArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $ptCapRpc = local_json_request($baseUrl . '/mcp?lang=pt', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'capacity-pt', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => ['q' => 'capacityfixture', 'limit' => 5, 'offset' => 1080]],
    ]);
    $ptCapMcp = $ptCapRpc['result']['structuredContent'] ?? null;
    check_search_contract(($ptCapApi['note'] ?? '') === $capPt && ($ptCapMcp['note'] ?? '') === $capPt
        && ($ptCapApi['truncated'] ?? null) === true && ($ptCapMcp['truncated'] ?? null) === true,
        'API e MCP com lang=pt usam a nota de teto aprovada em pt-BR e truncated=true');

    // Explicit requested QA edge: 1,000 candidates, total=1200, no semantic
    // rows, limit=50&offset=1000 must be an empty terminal page.
    $edgeArgs = ['q' => 'capacityfixture', 'limit' => 50, 'offset' => 1000];
    $edgeApi = local_json_request($baseUrl . '/api/search?' . http_build_query($edgeArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $edgeRpc = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'capacity-edge-1000', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => $edgeArgs],
    ]);
    $edgeMcp = $edgeRpc['result']['structuredContent'] ?? null;
    check_search_contract(($edgeApi['offers'] ?? null) === [] && ($edgeApi['total'] ?? null) === 1200
        && ($edgeApi['offset'] ?? null) === 1000 && ($edgeApi['has_more'] ?? null) === false
        && ($edgeApi['truncated'] ?? null) === true && ($edgeApi['note'] ?? '') === $capEn,
        'fixture 1.000 candidatos/total=1200/sem semântica/limit=50&offset=1000 retorna 0 ofertas, has_more=false e truncated=true');
    check_search_contract(is_array($edgeMcp) && ($edgeMcp['offers'] ?? null) === ($edgeApi['offers'] ?? null)
        && ($edgeMcp['total'] ?? null) === ($edgeApi['total'] ?? null)
        && ($edgeMcp['has_more'] ?? null) === ($edgeApi['has_more'] ?? null)
        && ($edgeMcp['truncated'] ?? null) === ($edgeApi['truncated'] ?? null)
        && ($edgeMcp['note'] ?? null) === ($edgeApi['note'] ?? null),
        'borda de 1.000 candidatos é idêntica entre API e MCP');

    // Regressão da janela de busca: primeiro lote traz 250 hits (245 ofertas
    // reais + 5 IDs ausentes), found=886, e o segundo lote (offset>=250) volta
    // vazio ou falha. O pool real para em 245 e não pode anunciar mais páginas.
    $windowFetch = ts_fetch_search_hits(['q' => 'windowfixture'], 0, 305);
    check_search_contract(is_array($windowFetch) && count($windowFetch['hits'] ?? []) === 250
        && (int)($windowFetch['found'] ?? 0) === 886 && ($windowFetch['partial'] ?? null) === true
        && ($windowFetch['complete'] ?? null) === false,
        'ts_fetch_search_hits sinaliza partial=true quando o segundo lote volta vazio');
    $windowFetchComplete = ts_fetch_search_hits(['q' => 'windowfixture'], 0, 136);
    check_search_contract(is_array($windowFetchComplete) && count($windowFetchComplete['hits'] ?? []) === 136
        && (int)($windowFetchComplete['found'] ?? 0) === 886 && ($windowFetchComplete['partial'] ?? null) === false
        && ($windowFetchComplete['complete'] ?? null) === false,
        'ts_fetch_search_hits mantém partial=false quando a janela pedida cabe no primeiro lote');
    $windowFailFetch = ts_fetch_search_hits(['q' => 'windowfailfixture'], 0, 305);
    check_search_contract(is_array($windowFailFetch) && count($windowFailFetch['hits'] ?? []) === 250
        && (int)($windowFailFetch['found'] ?? 0) === 886 && ($windowFailFetch['partial'] ?? null) === true
        && ($windowFailFetch['complete'] ?? null) === false,
        'ts_fetch_search_hits sinaliza partial=true quando o segundo lote falha');
    $completeFetch = ts_fetch_search_hits(['q' => 'completefixture'], 0, 136);
    check_search_contract(is_array($completeFetch) && count($completeFetch['hits'] ?? []) === 92
        && (int)($completeFetch['found'] ?? 0) === 92 && ($completeFetch['partial'] ?? null) === false
        && ($completeFetch['complete'] ?? null) === true,
        'ts_fetch_search_hits sinaliza complete=true quando todos os hits anunciados foram buscados');
    $complete0 = search_offers(['q' => 'completefixture', 'limit' => 10, 'offset' => 0]);
    $complete50 = search_offers(['q' => 'completefixture', 'limit' => 10, 'offset' => 50]);
    $complete51 = search_offers(['q' => 'completefixture', 'limit' => 10, 'offset' => 51]);
    $complete60 = search_offers(['q' => 'completefixture', 'limit' => 10, 'offset' => 60]);
    check_search_contract(count($complete0['offers'] ?? []) === 10 && (int)($complete0['total'] ?? 0) === 51
        && ($complete0['has_more'] ?? null) === true && ($complete0['truncated'] ?? null) === false,
        'leitura completa usa o total pós-filtro (51, não os 92 hits) e mantém a primeira página íntegra');
    check_search_contract(count($complete50['offers'] ?? []) === 1 && (int)($complete50['total'] ?? 0) === 51
        && ($complete50['has_more'] ?? null) === false && ($complete50['truncated'] ?? null) === false,
        'leitura completa entrega o último item no offset 50 com has_more=false e total pós-filtro');
    check_search_contract(($complete51['offers'] ?? null) === [] && ($complete60['offers'] ?? null) === []
        && (int)($complete51['total'] ?? 0) === 51 && (int)($complete60['total'] ?? 0) === 51
        && ($complete51['has_more'] ?? null) === false && ($complete60['has_more'] ?? null) === false
        && ($complete51['truncated'] ?? null) === false && ($complete60['truncated'] ?? null) === false,
        'leitura completa após o fim da lista não anuncia mais páginas nem truncamento');
    $windowKeywordArgs = ['q' => 'windowfixture', 'limit' => 269, 'offset' => 0, '_candidate_limit' => 269];
    $windowTs = ts_search_offers($windowKeywordArgs);
    check_search_contract(is_array($windowTs) && count($windowTs['offers'] ?? []) === 245
        && (int)($windowTs['total'] ?? 0) === 886 && ($windowTs['partial'] ?? null) === true
        && ($windowTs['truncated'] ?? null) === true,
        'ts_search_offers propaga partial=true e o teto real de 245 ofertas');
    $windowKeyword = search_offers_keyword($windowKeywordArgs);
    check_search_contract(($windowKeyword['partial'] ?? null) === true
        && count($windowKeyword['offers'] ?? []) === 245,
        'search_offers_keyword preserva a sinalização partial');
    $windowAt245 = search_offers(['q' => 'windowfixture', 'limit' => 24, 'offset' => 245]);
    check_search_contract(($windowAt245['offers'] ?? []) === [] && (int)($windowAt245['total'] ?? 0) === 886
        && ($windowAt245['has_more'] ?? null) === false && ($windowAt245['truncated'] ?? null) === true
        && ($windowAt245['note'] ?? '') === $partialEn,
        'pool parcial em 245: offset 245 retorna 0 ofertas, has_more=false, truncated=true e nota sem número');
    $windowAt220 = search_offers(['q' => 'windowfixture', 'limit' => 24, 'offset' => 220]);
    $windowAt230 = search_offers(['q' => 'windowfixture', 'limit' => 24, 'offset' => 230]);
    check_search_contract(count($windowAt220['offers'] ?? []) === 24 && ($windowAt220['has_more'] ?? null) === true
        && ($windowAt220['truncated'] ?? null) === false
        && count($windowAt230['offers'] ?? []) === 15 && ($windowAt230['has_more'] ?? null) === false
        && ($windowAt230['truncated'] ?? null) === true && ($windowAt230['note'] ?? '') === $partialEn,
        'pool parcial reproduz a borda observada: offset 220 entrega 24 com janela completa e offset 230 entrega 15 com has_more=false/truncated=true');
    foreach ([0, 1, 5] as $offset) {
        $args = ['q' => 'windowfixture', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'window-low-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && count($api['offers'] ?? []) === 24 && (int)($api['total'] ?? 0) === 886
            && ($api['has_more'] ?? null) === true && ($api['truncated'] ?? null) === false
            && ($mcp['truncated'] ?? null) === false,
            "janela completa nas páginas baixas mantém truncated=false em API e MCP, offset=$offset");
    }
    foreach (['windowfixture', 'windowfailfixture'] as $q) {
        $args = ['q' => $q, 'limit' => 24, 'offset' => 245];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'window-edge-' . $q, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === [] && ($mcp['offers'] ?? null) === []
            && (int)($api['total'] ?? 0) === 886 && (int)($mcp['total'] ?? 0) === 886
            && ($api['has_more'] ?? null) === false && ($mcp['has_more'] ?? null) === false
            && ($api['truncated'] ?? null) === true && ($mcp['truncated'] ?? null) === true
            && ($api['note'] ?? '') === $partialEn && ($mcp['note'] ?? '') === $partialEn,
            "pool parcial ($q) no offset 245 retorna 0 ofertas, has_more=false, truncated=true e nota sem número em API e MCP");
    }

    $partialBaseOffers = [];
    for ($i = 1; $i <= 245; $i++) $partialBaseOffers[] = ['id' => $i, 'title' => 'Window helper ' . $i, 'type' => 'product', 'category' => 'Audio'];
    $partialBase = ['query' => 'windowfixture', 'offers' => $partialBaseOffers, 'total' => 886, 'offset' => 0,
        'has_more' => true, 'partial' => true, '_candidate_window_limit' => 269];
    foreach ($allLangs as $lang) {
        $partialBlend = semantic_blend_candidates($partialBase,
            ['q' => 'windowfixture', 'limit' => 24, 'offset' => 245, 'lang' => $lang], []);
        $note = (string)($partialBlend['note'] ?? '');
        check_search_contract(($partialBlend['offers'] ?? null) === [] && (int)($partialBlend['total'] ?? 0) === 886
            && ($partialBlend['has_more'] ?? null) === false && ($partialBlend['truncated'] ?? null) === true
            && $note === search_note('partial', $lang) && preg_match('/\d/u', $note) === 0,
            "página vazia após o fim do pool parcial usa a nota sem número em $lang");
    }
    $typeBase = ['query' => 'laptop', 'offers' => [
        ['id' => 701, 'title' => 'Laptop Product A', 'type' => 'product', 'category' => 'Electronics'],
    ], 'total' => 31, 'offset' => 0, 'has_more' => true, 'engine' => 'typesense', '_complete' => true];
    $typeSemanticRows = [
        ['id' => 702, 'title' => 'Laptop Semantic B', 'type' => 'product', 'category' => 'Electronics', 'semantic_score' => 0.95],
    ];
    $hotelBlend = semantic_blend_candidates($typeBase,
        ['q' => 'laptop', 'limit' => 24, 'offset' => 0, 'type' => 'hotel'], $typeSemanticRows);
    check_search_contract(($hotelBlend['offers'] ?? null) === [] && (int)($hotelBlend['total'] ?? 0) === 0
        && ($hotelBlend['has_more'] ?? null) === false && ($hotelBlend['truncated'] ?? null) === false,
        'fusão semântica com type=hotel descarta ofertas product do ramo exato e do Qdrant');
    $productBlend = semantic_blend_candidates($typeBase,
        ['q' => 'laptop', 'limit' => 24, 'offset' => 0, 'type' => 'product'], $typeSemanticRows);
    $noTypeBlend = semantic_blend_candidates($typeBase,
        ['q' => 'laptop', 'limit' => 24, 'offset' => 0], $typeSemanticRows);
    check_search_contract(count($productBlend['offers'] ?? []) === 2 && (int)($productBlend['total'] ?? 0) === 2
        && ($productBlend['offers'] ?? null) === ($noTypeBlend['offers'] ?? null)
        && ($productBlend['offers'][0]['type'] ?? '') === 'product'
        && ($productBlend['offers'][1]['type'] ?? '') === 'product',
        'type=product e busca sem type preservam as ofertas product na fusão semântica');

    foreach ([0, 60] as $offset) {
        $args = ['q' => 'completefixture', 'limit' => 10, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'complete-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $expectedOffers = $offset === 0 ? 10 : 0;
        check_search_contract(is_array($mcp) && count($api['offers'] ?? []) === $expectedOffers
            && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && (int)($api['total'] ?? 0) === 51 && (int)($mcp['total'] ?? 0) === 51
            && ($api['has_more'] ?? null) === ($offset === 0) && ($mcp['has_more'] ?? null) === ($offset === 0)
            && ($api['truncated'] ?? null) === false && ($mcp['truncated'] ?? null) === false,
            "leitura completa mantém total pós-filtro e resultados iguais em API e MCP, offset=$offset");
    }
    foreach (['hotel', 'car', 'tours', 'flights', 'service', 'travel'] as $type) {
        $args = ['q' => 'laptop', 'type' => $type, 'limit' => 24, 'offset' => 0];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $offersApi = local_json_request($baseUrl . '/api/offers?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'type-' . $type, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === [] && ($mcp['offers'] ?? null) === []
            && ($offersApi['offers'] ?? null) === []
            && (int)($api['total'] ?? -1) === 0 && (int)($mcp['total'] ?? -1) === 0
            && ($api['has_more'] ?? null) === false && ($mcp['has_more'] ?? null) === false
            && ($api['truncated'] ?? null) === false && ($mcp['truncated'] ?? null) === false,
            "type=$type com q=laptop fica vazio e igual a /api/offers?type= em API e MCP");
    }
    $noTypeArgs = ['q' => 'laptop', 'limit' => 24, 'offset' => 0];
    $productArgs = ['q' => 'laptop', 'type' => 'product', 'limit' => 24, 'offset' => 0];
    $noTypeApi = local_json_request($baseUrl . '/api/search?' . http_build_query($noTypeArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $productApi = local_json_request($baseUrl . '/api/search?' . http_build_query($productArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $productMcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'type-product', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => $productArgs],
    ]);
    $productMcp = $productMcpRpc['result']['structuredContent'] ?? null;
    check_search_contract(count($productApi['offers'] ?? []) === 7
        && ($productApi['offers'] ?? null) === ($noTypeApi['offers'] ?? null)
        && ($productApi['offers'] ?? null) === ($productMcp['offers'] ?? null)
        && (int)($productApi['total'] ?? 0) === 7 && (int)($productMcp['total'] ?? 0) === 7,
        'type=product e busca sem type continuam retornando os produtos em API e MCP');

    // The mock intentionally returns the same IDs for every expanded token.
    // This catches per-token `found` sums being mistaken for unique offers.
    foreach ([0, 5] as $offset) {
        $args = ['q' => 'audio', 'limit' => 5, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'generic-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null),
            "consulta genericTopic mantém resultados iguais entre API e MCP no offset=$offset");
        check_search_contract(($api['total'] ?? null) === 7 && ($mcp['total'] ?? null) === 7,
            "genericTopic conta IDs únicos, não soma resultados repetidos, no offset=$offset");
        check_search_contract(($api['has_more'] ?? null) === ($offset === 0),
            "genericTopic não anuncia página vazia devido a duplicatas, offset=$offset");
    }

    // Generic-topic total must not depend on the offset: the per-token
    // window grows with the page, but the dedupe ratio used for the total is
    // measured from the same fixed sample on every page.
    $genericTotals = [];
    foreach ([0, 96] as $offset) {
        $args = ['q' => 'sports', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'generictotal-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $genericTotals[$offset] = (int)($api['total'] ?? -1);
        check_search_contract(is_array($mcp) && count($api['offers'] ?? []) === 24
            && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && (int)($mcp['total'] ?? -1) === $genericTotals[$offset]
            && ($api['has_more'] ?? null) === true && ($api['truncated'] ?? null) === false,
            "consulta genérica preenche a página e mantém API e MCP iguais no offset=$offset");
    }
    check_search_contract($genericTotals[0] === $genericTotals[96] && $genericTotals[0] > 0,
        'consulta genérica mantém o total estável entre offsets (offset 0 = ' . $genericTotals[0] . ', offset 96 = ' . $genericTotals[96] . ')');

    // Deduplication across pages on generic topics: every page must be a
    // fresh slice of one fixed union. The old per-token window grew with the
    // offset, pulled new hits into the union and re-sorted it, so offers
    // already shown came back on later pages (sports US: 474 items, 414
    // unique). Walking the whole list, no id may repeat, the total must stay
    // the same on every page and the last page with offers must close the
    // list (has_more=false, truncated=true) instead of asking for one more
    // empty click.
    $genericSeen = []; $genericDup = []; $genericWalk = 0; $genericOffset = 0;
    $genericLast = null; $genericPageTotals = [];
    while ($genericWalk < 20) {
        $args = ['q' => 'sports', 'limit' => 24, 'offset' => $genericOffset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $pageIds = array_map('intval', array_column($api['offers'] ?? [], 'id'));
        foreach ($pageIds as $id) {
            if (isset($genericSeen[$id])) $genericDup[] = $id;
            $genericSeen[$id] = 1;
        }
        $genericPageTotals[] = (int)($api['total'] ?? -1);
        $genericLast = $api; $genericWalk++;
        if (!$pageIds || ($api['has_more'] ?? null) !== true) break;
        $genericOffset += count($pageIds);
    }
    check_search_contract($genericWalk >= 2 && !$genericDup && count($genericSeen) === 225,
        'consulta genérica não repete ofertas entre páginas (únicas = ' . count($genericSeen)
        . ', repetidas = ' . count($genericDup) . ', páginas = ' . $genericWalk . ')');
    check_search_contract(count(array_unique($genericPageTotals)) === 1 && $genericPageTotals[0] === 908,
        'consulta genérica mantém o total (908) em todas as páginas da lista');
    check_search_contract(($genericLast['has_more'] ?? null) === false && ($genericLast['truncated'] ?? null) === true,
        'consulta genérica fecha na última página com ofertas (has_more=false, truncated=true)');
    $genericLastArgs = ['q' => 'sports', 'limit' => 24, 'offset' => $genericOffset];
    $genericLastMcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'generic-last', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => $genericLastArgs],
    ]);
    $genericLastMcp = $genericLastMcpRpc['result']['structuredContent'] ?? null;
    check_search_contract(is_array($genericLastMcp)
        && ($genericLastMcp['offers'] ?? null) === ($genericLast['offers'] ?? null)
        && ($genericLastMcp['has_more'] ?? null) === false && ($genericLastMcp['truncated'] ?? null) === true,
        'consulta genérica na última página devolve o mesmo resultado em API e MCP');

    $stateBeforeThin = json_decode((string)file_get_contents($mockStateFile), true);
    $thinApi = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'thinfixture', 'limit' => 5, 'offset' => 0,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    $stateAfterThin = json_decode((string)file_get_contents($mockStateFile), true);
    $thinCache = $pdo->prepare('SELECT checked_at FROM search_cache WHERE q=?');
    $thinCache->execute(['v2:thinfixture']);
    $thinCheckedAt = (int)$thinCache->fetchColumn();
    check_search_contract(($stateBeforeThin['health_calls'] ?? 0) === 0
        && ($stateAfterThin['health_calls'] ?? 0) === 0 && ($stateAfterThin['imports'] ?? 0) === 0,
        'consulta thin no offset 0 não dispara sincronização/reindexação no request (base atual)');
    check_search_contract(($stateAfterThin['searches']['thinfixture'] ?? 0) === 2,
        'consulta thin no offset 0 busca e reconsulta Typesense uma vez após o fallback realtime');
    check_search_contract(($thinApi['offers'] ?? []) === [] && ($thinApi['total'] ?? null) === 0
        && ($thinApi['has_more'] ?? null) === false && ($thinApi['truncated'] ?? null) === false
        && $thinCheckedAt >= time() - 10,
        'fallback de primeira página atualiza o cache de busca sem item novo no índice e truncated=false');

    foreach ([1, 5] as $offset) {
        $staleCheckedAt = time() - 700 - $offset;
        $pdo->prepare('UPDATE search_cache SET checked_at=? WHERE q=?')->execute([$staleCheckedAt, 'v2:thinfixture']);
        $before = json_decode((string)file_get_contents($mockStateFile), true);
        $args = ['q' => 'thinfixture', 'limit' => 5, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'thin-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $after = json_decode((string)file_get_contents($mockStateFile), true);
        $thinCache->execute(['v2:thinfixture']);
        $checkedAtAfter = (int)$thinCache->fetchColumn();
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && ($api['offers'] ?? []) === [] && ($api['total'] ?? null) === 0
            && ($api['has_more'] ?? null) === false && ($api['truncated'] ?? null) === false
            && ($mcp['truncated'] ?? null) === false,
            "página thin offset=$offset é vazia, consistente entre API/MCP e truncated=false");
        check_search_contract(($after['health_calls'] ?? 0) === ($before['health_calls'] ?? 0)
            && ($after['imports'] ?? 0) === ($before['imports'] ?? 0)
            && ($after['searches']['thinfixture'] ?? 0) === ($before['searches']['thinfixture'] ?? 0) + 2,
            "offset=$offset consulta uma vez por interface sem disparar ingestão ou reconsulta realtime");
        check_search_contract($checkedAtAfter === $staleCheckedAt,
            "offset=$offset não chama o fallback realtime nem atualiza o cache de fallback");
    }

    // Device queries report the post-filter total of one fixed candidate
    // window, so the total must not grow with the offset, has_more must match
    // the sliced pool and no new item may appear after it turns false.
    $deviceCounts = $pdo->query("SELECT SUM(CASE WHEN external_id LIKE 'device-acc-%' THEN 1 ELSE 0 END) AS acc, SUM(CASE WHEN external_id LIKE 'device-%' AND external_id NOT LIKE 'device-acc-%' THEN 1 ELSE 0 END) AS dev FROM offers WHERE source='contract-fixture'")->fetch(PDO::FETCH_ASSOC);
    check_search_contract((int)($deviceCounts['dev'] ?? 0) === 260 && (int)($deviceCounts['acc'] ?? 0) === 40,
        'fixture de aparelho tem 260 ofertas utilizáveis e 40 acessórios que o filtro deve descartar');
    $deviceSeen = [];
    $deviceDup = 0;
    $deviceTotals = [];
    foreach (range(0, 264, 24) as $offset) {
        $args = ['q' => 'iphone', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'device-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $ids = array_map('intval', array_column($api['offers'] ?? [], 'id'));
        $expectedCount = max(0, min(24, 260 - $offset));
        $deviceTotals[] = $api['total'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && ($api['total'] ?? null) === ($mcp['total'] ?? null)
            && ($api['has_more'] ?? null) === ($mcp['has_more'] ?? null)
            && ($api['truncated'] ?? null) === false && ($mcp['truncated'] ?? null) === false,
            "consulta de aparelho (iphone) mantém ofertas e metadados iguais entre API e MCP no offset=$offset");
        check_search_contract(count($ids) === $expectedCount
            && ($api['has_more'] ?? null) === ($offset + $expectedCount < 260),
            "consulta de aparelho (iphone) devolve a fatia certa e has_more coerente no offset=$offset");
        foreach ($ids as $id) {
            if (isset($deviceSeen[$id])) $deviceDup++;
            $deviceSeen[$id] = $offset;
        }
    }
    check_search_contract(count(array_unique($deviceTotals)) === 1 && reset($deviceTotals) === 260,
        'consulta de aparelho (iphone) mantém total pós-filtro 260 em todos os offsets');
    check_search_contract(count($deviceSeen) === 260 && $deviceDup === 0,
        'consulta de aparelho (iphone) percorre 260 ofertas distintas sem repetir nem esconder itens');
    $ipadTotals = [];
    $ipadTruncated = [];
    foreach ([0, 96, 120, 960, 1000, 1079] as $offset) {
        $args = ['q' => 'ipad', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'device-cut-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $expectedCount = $offset >= 1000 ? 0 : min(24, 1000 - $offset);
        $ipadTotals[] = $api['total'] ?? null;
        $ipadTruncated[] = $api['truncated'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && ($api['total'] ?? null) === ($mcp['total'] ?? null)
            && ($api['has_more'] ?? null) === ($mcp['has_more'] ?? null),
            "consulta de aparelho com found acima da janela mantém API e MCP iguais no offset=$offset");
        check_search_contract(count($api['offers'] ?? []) === $expectedCount
            && ($api['has_more'] ?? null) === ($offset + $expectedCount < 1000),
            "janela fixa de 1.000 hits encerra a consulta de aparelho (ipad) no offset=$offset");
        if ($offset >= 1000) {
            check_search_contract(($api['offers'] ?? []) === [] && ($api['has_more'] ?? null) === false
                && ($api['truncated'] ?? null) === true && ($api['note'] ?? '') === $partialEn,
                "fim da janela fixa da consulta de aparelho usa a nota parcial sem número, offset=$offset");
        }
    }
    check_search_contract(count(array_unique($ipadTotals)) === 1 && reset($ipadTotals) === 1000,
        'consulta de aparelho com found 1.200 acima da janela mantém total 1.000 em todos os offsets');
    check_search_contract(count(array_unique($ipadTruncated)) === 1 && reset($ipadTruncated) === true,
        'consulta de aparelho com found 1.200 acima da janela marca truncated=true em todos os offsets');

    // Pool-tail contract (white US 800/765, home US 586/490): the last page
    // that still has offers already reports has_more=false, truncated=true
    // and the partial note when the next page would be empty. Earlier pages
    // keep has_more=true/truncated=false and the wider confirmation read must
    // not change their offers.
    foreach ([0, 192] as $offset) {
        $args = ['q' => 'tailfixture', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'tail-open-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && count($api['offers'] ?? []) === 24 && (int)($api['total'] ?? 0) === 280
            && ($api['has_more'] ?? null) === true && ($api['truncated'] ?? null) === false
            && ($mcp['has_more'] ?? null) === true && ($mcp['truncated'] ?? null) === false,
            "fim de pool: página intermediária mantém has_more=true/truncated=false em API e MCP, offset=$offset");
    }
    foreach ([216, 220] as $offset) {
        $args = ['q' => 'tailfixture', 'limit' => 24, 'offset' => $offset];
        $api = local_json_request($baseUrl . '/api/search?' . http_build_query($args), 'GET', null,
            ['X-Palv-Cache-Refresh: 1']);
        $mcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
            'jsonrpc' => '2.0', 'id' => 'tail-end-' . $offset, 'method' => 'tools/call',
            'params' => ['name' => 'search_offers', 'arguments' => $args],
        ]);
        $mcp = $mcpRpc['result']['structuredContent'] ?? null;
        $expectedCount = 240 - $offset;
        $ids = array_map('intval', array_column($api['offers'] ?? [], 'id'));
        check_search_contract(is_array($mcp) && ($api['offers'] ?? null) === ($mcp['offers'] ?? null)
            && count($api['offers'] ?? []) === $expectedCount && $ids === array_slice($tailIds, $offset, $expectedCount)
            && (int)($api['total'] ?? 0) === 280 && (int)($mcp['total'] ?? 0) === 280
            && ($api['has_more'] ?? null) === false && ($mcp['has_more'] ?? null) === false
            && ($api['truncated'] ?? null) === true && ($mcp['truncated'] ?? null) === true
            && ($api['note'] ?? '') === $partialEn && ($mcp['note'] ?? '') === $partialEn,
            "fim de pool: última página com itens já devolve has_more=false, truncated=true e nota parcial em API e MCP, offset=$offset");
    }
    $tailNext = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'tailfixture', 'limit' => 24, 'offset' => 240,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    check_search_contract(($tailNext['offers'] ?? null) === [] && (int)($tailNext['total'] ?? 0) === 280
        && ($tailNext['has_more'] ?? null) === false && ($tailNext['truncated'] ?? null) === true
        && ($tailNext['note'] ?? '') === $partialEn,
        'fim de pool: página seguinte continua vazia, has_more=false, truncated=true e nota parcial');

    $tailGapArgs = ['q' => 'tailgapfixture', 'limit' => 24, 'offset' => 76];
    $tailGapApi = local_json_request($baseUrl . '/api/search?' . http_build_query($tailGapArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $tailGapMcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'tailgap-76', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => $tailGapArgs],
    ]);
    $tailGapMcp = $tailGapMcpRpc['result']['structuredContent'] ?? null;
    check_search_contract(is_array($tailGapMcp) && count($tailGapApi['offers'] ?? []) === 24
        && ($tailGapApi['offers'] ?? null) === ($tailGapMcp['offers'] ?? null)
        && (int)($tailGapApi['total'] ?? 0) === 160
        && ($tailGapApi['has_more'] ?? null) === true && ($tailGapApi['truncated'] ?? null) === false
        && ($tailGapMcp['has_more'] ?? null) === true && ($tailGapMcp['truncated'] ?? null) === false,
        'fim de pool com lacuna: página 76 não fecha quando a janela seguinte ainda traz ofertas (has_more=true)');
    $tailGapNext = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'tailgapfixture', 'limit' => 24, 'offset' => 100,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    check_search_contract(count($tailGapNext['offers'] ?? []) === 24 && (int)($tailGapNext['total'] ?? 0) === 160
        && ($tailGapNext['has_more'] ?? null) === true && ($tailGapNext['truncated'] ?? null) === false,
        'fim de pool com lacuna: página 100 confirma a janela seguinte, enche os 24 itens e mantém has_more=true');
    $tailGapEnd = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'tailgapfixture', 'limit' => 24, 'offset' => 126,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    check_search_contract(count($tailGapEnd['offers'] ?? []) === 24 && (int)($tailGapEnd['total'] ?? 0) === 160
        && ($tailGapEnd['has_more'] ?? null) === false && ($tailGapEnd['truncated'] ?? null) === true
        && ($tailGapEnd['note'] ?? '') === $partialEn,
        'fim de pool com lacuna: última página com itens (126..149) fecha com has_more=false, truncated=true e nota parcial');

    // Late pool tail (home US shape): a narrow window that ends at the last
    // valid hit before a gap of filtered hits must not close the list; the
    // wider confirmation read finds the remaining offers and keeps
    // has_more=true. Only the real last page closes with truncated=true.
    $tailLateArgs = ['q' => 'taillatefixture', 'limit' => 24, 'offset' => 116];
    $tailLateApi = local_json_request($baseUrl . '/api/search?' . http_build_query($tailLateArgs), 'GET', null,
        ['X-Palv-Cache-Refresh: 1']);
    $tailLateMcpRpc = local_json_request($baseUrl . '/mcp', 'POST', [
        'jsonrpc' => '2.0', 'id' => 'taillate-116', 'method' => 'tools/call',
        'params' => ['name' => 'search_offers', 'arguments' => $tailLateArgs],
    ]);
    $tailLateMcp = $tailLateMcpRpc['result']['structuredContent'] ?? null;
    check_search_contract(is_array($tailLateMcp) && count($tailLateApi['offers'] ?? []) === 24
        && ($tailLateApi['offers'] ?? null) === ($tailLateMcp['offers'] ?? null)
        && (int)($tailLateApi['total'] ?? 0) === 220
        && ($tailLateApi['has_more'] ?? null) === true && ($tailLateApi['truncated'] ?? null) === false
        && ($tailLateMcp['has_more'] ?? null) === true && ($tailLateMcp['truncated'] ?? null) === false,
        'fim de pool tardio: página 116 não fecha quando a leitura ampla acha ofertas depois da lacuna (has_more=true)');
    $tailLateEnd = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'taillatefixture', 'limit' => 24, 'offset' => 140,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    check_search_contract(count($tailLateEnd['offers'] ?? []) === 20
        && array_map('intval', array_column($tailLateEnd['offers'] ?? [], 'id')) === array_slice($tailLateIds, 140, 20)
        && (int)($tailLateEnd['total'] ?? 0) === 220
        && ($tailLateEnd['has_more'] ?? null) === false && ($tailLateEnd['truncated'] ?? null) === true
        && ($tailLateEnd['note'] ?? '') === $partialEn,
        'fim de pool tardio: última página com itens (140..159) fecha com has_more=false, truncated=true e nota parcial');
    $tailLateNext = local_json_request($baseUrl . '/api/search?' . http_build_query([
        'q' => 'taillatefixture', 'limit' => 24, 'offset' => 160,
    ]), 'GET', null, ['X-Palv-Cache-Refresh: 1']);
    check_search_contract(($tailLateNext['offers'] ?? null) === [] && (int)($tailLateNext['total'] ?? 0) === 220
        && ($tailLateNext['has_more'] ?? null) === false && ($tailLateNext['truncated'] ?? null) === true
        && ($tailLateNext['note'] ?? '') === $partialEn,
        'fim de pool tardio: página 160 (depois do fim) vem vazia com has_more=false, truncated=true e nota parcial');

    // /api/locale must honor the saved preference before the IP-based guess.
    $localeUs = local_json_request($baseUrl . '/api/locale', 'GET', null,
        ['Cookie: palv-country=US', 'Accept-Language: en-US,en;q=0.9', 'CF-IPCountry: BR']);
    check_search_contract(($localeUs['detected_country'] ?? '') === 'US' && ($localeUs['detected_currency'] ?? '') === 'USD',
        '/api/locale respeita cookie palv-country=US mesmo com CF-IPCountry=BR');
    $localeBr = local_json_request($baseUrl . '/api/locale', 'GET', null,
        ['Cookie: palv-country=BR', 'Accept-Language: en-US', 'CF-IPCountry: US']);
    check_search_contract(($localeBr['detected_country'] ?? '') === 'BR' && ($localeBr['detected_currency'] ?? '') === 'BRL',
        '/api/locale respeita cookie palv-country=BR antes do Accept-Language e do IP');
    $localeLang = local_json_request($baseUrl . '/api/locale', 'GET', null,
        ['Accept-Language: en-US,en;q=0.9', 'CF-IPCountry: BR']);
    check_search_contract(($localeLang['detected_country'] ?? '') === 'US' && ($localeLang['detected_currency'] ?? '') === 'USD',
        '/api/locale usa Accept-Language antes do CF-IPCountry quando não há cookie');
    $localeIp = local_json_request($baseUrl . '/api/locale', 'GET', null,
        ['CF-IPCountry: BR']);
    check_search_contract(($localeIp['detected_country'] ?? '') === 'BR' && ($localeIp['detected_currency'] ?? '') === 'BRL',
        '/api/locale cai no CF-IPCountry quando não há cookie nem Accept-Language');

    echo "\n{$checks} search/MCP contract checks passed.\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($mockServer)) {
        proc_terminate($mockServer);
        proc_close($mockServer);
    }
    remove_search_tree($tmp);
}
