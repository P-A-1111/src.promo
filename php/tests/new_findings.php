<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/palv-new-findings-' . bin2hex(random_bytes(6));
if (!mkdir($tmp, 0700, true) && !is_dir($tmp)) {
    throw new RuntimeException('Could not create isolated test directory');
}
$dbPath = $tmp . '/catalog.sqlite';
putenv('SRC_DB=' . $dbPath);
putenv('PALV_FEED_DECIMAL_MARKS=');
$checks = 0;

function locale_countries(): array
{
    return ['BR' => ['Brazil', 'BRL'], 'DE' => ['Germany', 'EUR']];
}

function nf_check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: {$message}\n";
}

function nf_run_php(string $code, array $env): array
{
    $process = proc_open([PHP_BINARY, '-r', $code], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated PHP process');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return [$status, (string)$stdout, (string)$stderr];
}

function nf_index(string $path, array $get = []): array
{
    global $root, $dbPath;
    $code = '$_SERVER["REQUEST_URI"]=' . var_export($path, true) . ';'
        . '$_SERVER["REQUEST_METHOD"]="GET";'
        . '$_SERVER["REMOTE_ADDR"]="127.0.0.1";'
        . '$_SERVER["HTTP_USER_AGENT"]="Mozilla/5.0 isolated regression test";'
        . '$_GET=' . var_export($get, true) . ';'
        . '$_COOKIE=[];'
        . 'require ' . var_export($root . '/index.php', true) . ';';
    return nf_run_php($code, array_merge(getenv(), ['SRC_DB' => $dbPath]));
}

function nf_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $child = $path . DIRECTORY_SEPARATOR . $entry;
        is_dir($child) ? nf_remove_tree($child) : @unlink($child);
    }
    @rmdir($path);
}

function gorse_recommendations(array $f): ?array
{
    $GLOBALS['nf_gorse_calls'][] = $f;
    if (!empty($f['_no_topup'])) {
        return ['offers' => [
            ['id' => 9502, 'title' => 'Fallback two'],
            ['id' => 9503, 'title' => 'Fallback three'],
        ], 'offset' => (int)($f['offset'] ?? 0), 'total' => 20, 'has_more' => true];
    }
    return ['offers' => [['id' => 9501, 'title' => 'Primary one']],
        'offset' => (int)($f['offset'] ?? 0), 'total' => 1, 'has_more' => false];
}

try {
    require $root . '/lib.php';
    require $root . '/travel.php';
    require $root . '/features.php';
    require $root . '/translate.php';
    $pdo = db();

    // 1. Partial Takeads imports must preserve the prior snapshot.
    ensure_coupons();
    $pdo->exec("INSERT INTO coupons(source,external_id,merchant,title,code,url,updated_at) VALUES
      ('takeads','keep-me','Store','Kept coupon','KEEP','https://example.test/keep','2026-01-01'),
      ('takeads','old-snapshot','Store','Old coupon','OLD','https://example.test/old','2026-01-01')");
    nf_check(reconcile_takeads_coupons(['keep-me'], false) === false
        && (int)$pdo->query("SELECT COUNT(*) FROM coupons WHERE source='takeads'")->fetchColumn() === 2,
        'partial Takeads reconciliation preserves the existing snapshot');
    nf_check(reconcile_takeads_coupons(['keep-me'], true) === true
        && (int)$pdo->query("SELECT COUNT(*) FROM coupons WHERE source='takeads'")->fetchColumn() === 1,
        'complete Takeads reconciliation removes coupons absent from the full snapshot');

    // 2 and 4. Currency-safe history and explicit/ambiguous decimal parsing.
    $GLOBALS['palv_price_signal_cache'] = [];
    $GLOBALS['palv_price_history_raw'] = [88001 => [
        ['price' => 120, 'currency' => 'EUR', 'seen_at' => '2025-01-01T00:00:00Z'],
        ['price' => 95, 'currency' => 'USD', 'seen_at' => '2025-02-01T00:00:00Z'],
        ['price' => 70, 'currency' => 'BRL', 'seen_at' => '2025-03-01T00:00:00Z'],
        ['price' => 90, 'currency' => 'USD', 'seen_at' => '2025-04-01T00:00:00Z'],
    ]];
    $signal = price_signal(['id' => 88001, 'price' => 80, 'currency' => 'USD']);
    nf_check(($signal['checks'] ?? -1) === 2 && ($signal['kind'] ?? null) === null,
        'price history ignores points recorded in other currencies');
    nf_check(parse_money_value('1.234') === null && parse_money_value('1,234') === null,
        'ambiguous three-digit separators stay unknown without a feed convention');
    nf_check(parse_money_value('1.234', '.') === 1.234
        && parse_money_value('1.234', ',') === 1234.0
        && parse_money_value('1,234.56', '.') === 1234.56,
        'explicit decimal marks distinguish decimal and grouping separators');
    putenv('PALV_FEED_DECIMAL_MARKS={"decimal-fixture":"."}');
    $normalized = normalize(['id' => 'decimal-1', 'title' => 'Decimal fixture', 'price' => '1.234', 'currency' => 'EUR'], 'decimal-fixture');
    putenv('PALV_FEED_DECIMAL_MARKS=');
    nf_check($normalized['price'] === 1.234, 'feed-specific decimal convention reaches offer normalization');

    // 5. Personalized recommendation top-up must keep the requested page offset.
    $GLOBALS['nf_gorse_calls'] = [];
    $recommendation = recommendations(['uid' => 'fixture-user', 'limit' => 2, 'offset' => 8]);
    $calls = $GLOBALS['nf_gorse_calls'];
    nf_check(count($calls) === 2 && ($calls[1]['offset'] ?? null) === 8
        && ($calls[1]['uid'] ?? 'x') === '' && !empty($calls[1]['_no_topup']),
        'recommendation fallback requests the same offset without personalized identity');
    nf_check(array_column($recommendation['offers'], 'id') === [9501, 9502]
        && $recommendation['offset'] === 8 && $recommendation['has_more'] === true
        && $recommendation['total_is_estimate'] === true,
        'recommendation top-up deduplicates and returns coherent page metadata');

    // 8. Visual candidate scan continues beyond an incompatible first batch.
    $targetId = upsert_offer(['source' => 'visual-fixture', 'external_id' => 'br-target',
        'type' => 'product', 'title' => 'Visual eligible reference item', 'category' => 'electronics',
        'price' => 100, 'currency' => 'BRL', 'image' => 'https://cdn.example.com/visual.jpg',
        'url' => 'https://example.test/visual', 'merchant' => 'Fixture Store', 'country' => 'BR']);
    for ($i = 1; $i <= 501; $i++) {
        upsert_offer(['source' => 'visual-fixture', 'external_id' => 'de-' . $i,
            'type' => 'product', 'title' => 'Visual other-country item ' . $i, 'category' => 'electronics',
            'price' => 100, 'currency' => 'EUR', 'image' => 'https://cdn.example.com/de-' . $i . '.jpg',
            'url' => 'https://example.test/de-' . $i, 'merchant' => 'Fixture Store', 'country' => 'DE']);
    }
    $pdo->prepare("UPDATE offers SET updated_at='2000-01-01T00:00:00Z' WHERE id=?")->execute([$targetId]);
    $visualScan = catalog_fingerprint_scan(1, 'BR', false);
    $visualRows = $visualScan['rows'];
    nf_check(count($visualRows) === 1 && (int)$visualRows[0]['id'] === $targetId
        && $visualScan['scanned'] > 500,
        'visual-search candidate scan reaches an eligible country result beyond the first batch');
    $pdo->exec("DELETE FROM offers WHERE source='visual-fixture'");

    // A 400-row comparison must look ahead to candidate 401 and disclose the cap.
    $pdo->beginTransaction();
    $comparisonInsert = $pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,img_hash,updated_at,description,images,specs,video)
      VALUES(?,?,'product',?,'','general',100,'USD',NULL,?,'#','Fixture Store','US',0,'',?,'','','{}','')");
    $comparisonStamp = gmdate('c');
    for ($i = 1; $i <= 1000; $i++) {
        $comparisonInsert->execute(['comparison-limit-fixture', (string)$i,
            'Synthetic comparison-limit candidate ' . str_pad((string)$i, 4, '0', STR_PAD_LEFT),
            'https://cdn.example.com/comparison-' . $i . '.jpg', $comparisonStamp]);
    }
    $pdo->commit();
    $eligibleComparisonCount = (int)$pdo->query("SELECT COUNT(*) FROM offers WHERE source='comparison-limit-fixture' AND " . hot_where_sql())->fetchColumn();
    nf_check($eligibleComparisonCount === 1000,
        'comparison-limit fixture contains 1,000 candidates that pass the catalog eligibility gate');
    $comparisonScan = catalog_fingerprint_scan(400, '', false);
    nf_check(count($comparisonScan['rows']) === 400 && $comparisonScan['comparison_limit'] === 400
        && $comparisonScan['truncated'] === true && $comparisonScan['truncation_reason'] === 'comparison_limit',
        'visual scan returns only 400 rows and detects the eligible 401st candidate');
    $comparisonMeta = [];
    $comparisonRows = catalog_fingerprint_rows(400, '', false, $comparisonMeta);
    $comparisonResponse = visual_search_response_fields($comparisonMeta, false, 'Complete scan.');
    nf_check(count($comparisonRows) === 400 && $comparisonMeta['truncation_reason'] === 'comparison_limit'
        && $comparisonResponse['search_status'] === 'comparison_limit_reached'
        && str_contains($comparisonResponse['note'], 'first 400 eligible candidates'),
        'empty visual result discloses that only the first 400 eligible candidates were compared');
    $pdo->exec("DELETE FROM offers WHERE source='comparison-limit-fixture'");

    $pdo->beginTransaction();
    $scanInsert = $pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,img_hash,updated_at,description,images,specs,video)
      VALUES(?,?,'product',?,'','general',100,'EUR',NULL,?,'#','Fixture Store','DE',0,'',?,'','','{}','')");
    $scanStamp = gmdate('c');
    for ($i = 1; $i <= 10000; $i++) {
        $scanInsert->execute(['scan-cap-fixture', (string)$i, 'Synthetic Germany item ' . $i,
            'https://cdn.example.com/scan.jpg', $scanStamp]);
    }
    $pdo->commit();
    $boundedScan = catalog_fingerprint_scan(1, 'ZZ', false);
    nf_check($boundedScan['rows'] === [] && $boundedScan['scanned'] === 2000
        && $boundedScan['scan_limit'] === 2000 && $boundedScan['truncated'] === true
        && $boundedScan['truncation_reason'] === 'scan_limit',
        '10,000 Germany-only candidates with no ZZ match stop at the explicit 2,000-row scan cap');
    $rowScanMeta = [];
    $rowScan = catalog_fingerprint_rows(1, 'ZZ', false, $rowScanMeta);
    nf_check($rowScan === [] && $rowScanMeta['scanned'] === 2000
        && $rowScanMeta['scan_limit'] === 2000 && $rowScanMeta['truncated'] === true,
        'catalog_fingerprint_rows propagates truncation metadata for an empty result');
    $fingerprintScanMeta = [];
    $fingerprintRows = catalog_fingerprints(1, 'ZZ', $fingerprintScanMeta);
    nf_check($fingerprintRows === [] && $fingerprintScanMeta['scanned'] === 2000
        && $fingerprintScanMeta['truncated'] === true,
        'catalog_fingerprints preserves scan-limit metadata for an empty result');
    $truncatedEmpty = visual_search_response_fields($fingerprintScanMeta, false,
        'No confident visual match was found among the candidates scanned.');
    $completeEmpty = visual_search_response_fields(
        ['scanned' => 1200, 'scan_limit' => 2000, 'truncated' => false], false,
        'No confident visual match was found among the candidates scanned.');
    nf_check($truncatedEmpty['search_status'] === 'incomplete_scan_limit'
        && $truncatedEmpty['visual_scan']['truncated'] === true
        && str_contains($truncatedEmpty['note'], 'may exist'),
        'empty visual response explicitly warns that offers may exist beyond the truncated scan');
    nf_check($completeEmpty['search_status'] === 'no_confident_match'
        && $completeEmpty['visual_scan']['truncated'] === false
        && !str_contains($completeEmpty['note'], 'may exist'),
        'empty visual response without truncation has a distinct complete-scan status');
    $pdo->exec("DELETE FROM offers WHERE source='scan-cap-fixture'");
    $indexSource = (string)file_get_contents($root . '/index.php');
    $photoFormMatch = [];
    preg_match('/<form id="photo-search-form"[^>]*>(.*?)<\\/form>/s', $indexSource, $photoFormMatch);
    nf_check(str_contains($indexSource, 'action="/api/visual-search"')
        && str_contains($indexSource, 'name="photo"') && str_contains($indexSource, 'id="visual-search-panel"')
        && str_contains($indexSource, '<button id="photo-search-trigger" type="button" class="photo-btn"')
        && !str_contains($indexSource, '<label class="photo-btn" for="photo-search"')
        && !str_contains($photoFormMatch[1] ?? '', ' hidden')
        && str_contains($photoFormMatch[1] ?? '', '<input id="photo-search" type="file" name="photo" accept="image/*">')
        && str_contains($photoFormMatch[1] ?? '', '<button id="photo-search-submit" type="submit">Search</button>')
        && str_contains($indexSource, '/anim/visual-search.js?v=20261223'),
        'layout keeps a native no-JavaScript upload form and enables the keyboard-focusable photo button as progressive enhancement');
    [$status, $uiScript, $stderr] = nf_index('/anim/visual-search.js');
    nf_check($status === 0 && str_contains($uiScript, "fetch('/api/visual-search'")
        && str_contains($uiScript, 'status.textContent = typeof data.note')
        && str_contains($uiScript, 'input.click()') && str_contains($uiScript, "control.value = ''")
        && str_contains($uiScript, 'visual-search-results')
        && str_contains($uiScript, "trigger.focus()")
        && str_contains($uiScript, "offerPagePath(offer.url)"),
        'served photo-search UI opens the picker from its button, clears the file input, displays notes and renders offers' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 10. Real calendar and date order validation is shared by travel links.
    nf_check(!tp_valid_iso_date('2026-02-31') && tp_valid_iso_date('2028-02-29')
        && !tp_travel_dates_valid('hotels', ['checkin' => '2026-04-12', 'checkout' => '2026-04-11'])
        && !tp_travel_dates_valid('cars', ['pickup' => '2026-02-31', 'dropoff' => '2026-03-02'])
        && !tp_travel_dates_valid('flights', ['departure' => '2026-04-12', 'return' => '2026-04-11']),
        'travel validation rejects impossible calendar dates and reversed periods');
    nf_check(tp_brand_url('hotels', ['city' => 'Test City', 'checkin' => '2026-04-12', 'checkout' => '2026-04-11']) === null
        && tp_ddmm('2026-02-31') === '', 'invalid dates cannot generate a partner link or ddmm date');
    [$flightRows, $flightError] = tp_flights('MIA', 'LAX', '2026-02-31');
    nf_check($flightRows === [] && $flightError === 'invalid_dates',
        'flight price lookup returns before calling a provider for an impossible date');
    [$status, $body, $stderr] = nf_index('/api/flights/search', [
        'origin' => 'MIA', 'destination' => 'LAX', 'departure' => '2026-02-31']);
    $invalidFlights = json_decode($body, true);
    nf_check($status === 0 && ($invalidFlights['status'] ?? '') === 'invalid'
        && ($invalidFlights['flights'] ?? null) === [],
        'flight API returns an explicit invalid-date response' . ($stderr !== '' ? ': ' . trim($stderr) : ''));
    [$status, $body, $stderr] = nf_index('/hotels', ['dates_error' => '1']);
    nf_check($status === 0 && str_contains($body, 'role="alert"') && str_contains($body, 'valid calendar dates'),
        'travel form renders a visible date validation error' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 11. Source availability is normalized, including the unknown-data policy.
    nf_check(feed_availability(['specs' => ['Availability' => 'out of stock']]) === 'out_of_stock'
        && feed_availability(['specs' => ['Availability' => 'InStock']]) === 'in_stock'
        && feed_availability(['specs' => ['Availability' => 'pre-order']]) === 'preorder'
        && feed_availability([]) === 'out_of_stock',
        'availability uses source status and maps unknown status to the conservative out-of-stock policy');
    $merchantId = upsert_offer(['source' => 'availability-fixture', 'external_id' => 'merchant-feed',
        'type' => 'product', 'title' => 'Wireless headphones fixture product', 'brand' => 'Fixture Brand', 'category' => 'audio',
        'price' => 370, 'currency' => 'AED', 'old_price' => 500,
        'image' => 'https://cdn.example.com/headphones.jpg', 'url' => 'https://example.test/headphones',
        'merchant' => 'Amazon', 'country' => 'AE', 'specs' => ['Availability' => 'out of stock']]);
    [$status, $body, $stderr] = nf_index('/feed-all.xml');
    nf_check($status === 0 && str_contains($body, '<g:availability>out_of_stock</g:availability>'),
        'complete catalog feed exports normalized availability' . ($stderr !== '' ? ': ' . trim($stderr) : ''));
    [$status, $body, $stderr] = nf_index('/merchant-feed.xml');
    nf_check($status === 0 && str_contains($body, 'palv-' . $merchantId . '-ae')
        && str_contains($body, '<g:availability>out_of_stock</g:availability>'),
        'Merchant feed exports normalized availability for a qualifying product' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 12. Video sitemap count/page eligibility and emitted URLs share media validation.
    $validVideoId = upsert_offer(['source' => 'video-fixture', 'external_id' => 'valid-video',
        'type' => 'product', 'title' => 'Valid video fixture', 'category' => 'electronics',
        'price' => 40, 'currency' => 'USD', 'image' => 'https://cdn.example.com/video-thumb.jpg',
        'url' => 'https://example.test/video', 'merchant' => 'Fixture Store', 'country' => 'global',
        'video' => 'https://cdn.example.com/fixture.mp4']);
    $pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,img_hash,updated_at,description,images,specs,video)
      VALUES('video-fixture','invalid-thumb','product','Invalid thumbnail fixture','', 'electronics',40,'USD',NULL,'https://cdn.example.com/no-image.png','https://example.test/no-image','Fixture Store','global',0,'',?,'', '', '{}','https://cdn.example.com/invalid.mp4')")
        ->execute([gmdate('c')]);
    [$status, $body, $stderr] = nf_index('/sitemaps/videos.xml');
    nf_check($status === 0 && str_contains($body, '/offer/' . $validVideoId . '-')
        && !str_contains($body, 'Invalid thumbnail fixture') && substr_count($body, '<url>') === 1,
        'video sitemap pages only rows with valid video and thumbnail media' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 13. Landing pages with no reliable per-page timestamp omit lastmod.
    [$status, $body, $stderr] = nf_index('/sitemaps/deals.xml');
    nf_check($status === 0 && str_contains($body, '<urlset') && !str_contains($body, '<lastmod>'),
        'broad landing-page sitemap omits catalog-wide lastmod values' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 14. OpenAPI describes the real visual methods and flight route.
    [$status, $body, $stderr] = nf_index('/openapi.json');
    $openapi = json_decode($body, true);
    $visual = $openapi['paths']['/api/visual-search'] ?? [];
    $flights = $openapi['paths']['/api/flights/search']['get']['parameters'] ?? [];
    $flightNames = array_column($flights, 'name');
    nf_check($status === 0 && isset($visual['get'], $visual['post'])
        && isset($visual['post']['requestBody']['content']['multipart/form-data'], $visual['post']['requestBody']['content']['application/json'])
        && isset($openapi['paths']['/api/flights/search']['get'])
        && in_array('origin', $flightNames, true) && in_array('departure', $flightNames, true),
        'OpenAPI documents visual GET/POST payloads and flight search parameters' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 3. Price filters/sorts never compare nominal prices across currencies.
    $usdId = upsert_offer(['source' => 'currency-fixture', 'external_id' => 'usd', 'type' => 'product',
        'title' => 'CurrencyFixture alpha USD', 'category' => 'general', 'price' => 25, 'currency' => 'USD',
        'image' => 'https://cdn.example.com/currency-usd.jpg', 'url' => 'https://example.test/usd', 'merchant' => 'Fixture Store']);
    upsert_offer(['source' => 'currency-fixture', 'external_id' => 'eur', 'type' => 'product',
        'title' => 'CurrencyFixture beta EUR', 'category' => 'general', 'price' => 5, 'currency' => 'EUR',
        'image' => 'https://cdn.example.com/currency-eur.jpg', 'url' => 'https://example.test/eur', 'merchant' => 'Fixture Store']);
    $usdSecondId = upsert_offer(['source' => 'currency-fixture', 'external_id' => 'usd-2', 'type' => 'product',
        'title' => 'CurrencyFixture gamma USD', 'category' => 'general', 'price' => 15, 'currency' => 'USD',
        'image' => 'https://cdn.example.com/currency-usd-2.jpg', 'url' => 'https://example.test/usd-2', 'merchant' => 'Fixture Store']);
    [$status, $body, $stderr] = nf_index('/api/offers', ['q' => 'CurrencyFixture', 'limit' => 10,
        'sort' => 'price', 'min_price' => 10, 'currency' => 'USD']);
    $priceResult = json_decode($body, true);
    $priceOffers = $priceResult['offers'] ?? [];
    nf_check($status === 0 && count($priceOffers) === 2
        && array_column($priceOffers, 'id') === [$usdSecondId, $usdId]
        && array_unique(array_column($priceOffers, 'currency')) === ['USD'],
        'price sorting and bounds constrain results to the requested currency' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 15. Short API descriptions use the same translation cache as other text.
    $description = 'This product description is deliberately long enough to be returned as store text.';
    $descriptionId = upsert_offer(['source' => 'translation-fixture', 'external_id' => 'description',
        'type' => 'product', 'title' => 'Translation fixture product', 'category' => 'general',
        'price' => 35, 'currency' => 'USD', 'image' => 'https://cdn.example.com/translation.jpg',
        'url' => 'https://example.test/translation', 'merchant' => 'Fixture Store', 'description' => $description]);
    ensure_translation_cache();
    $shortText = mb_substr($description, 0, 320);
    $pdo->prepare("INSERT OR REPLACE INTO translation_cache(source_hash,source_lang,target_lang,source_text,translated_text,status,priority,attempts,updated_at)
      VALUES(?,'en','pt',?,'Descrição traduzida no cache','done',15,0,?)")
        ->execute([hash('sha256', $shortText), $shortText, gmdate('c')]);
    [$status, $body, $stderr] = nf_index('/api/offers', ['q' => 'Translation fixture product', 'lang' => 'pt', 'limit' => 5]);
    $detail = json_decode($body, true);
    nf_check($status === 0 && ($detail['offers'][0]['description'] ?? '') === 'Descrição traduzida no cache',
        'short API description passes through cached translation' . ($stderr !== '' ? ': ' . trim($stderr) : ''));

    // 17. Summary attributes deduplicate normalized spec values against title text.
    $highlights = offer_highlights(['title' => 'OLED laptop with 16GB memory', 'brand' => 'Fixture',
        'category' => 'electronics', 'specs' => ['Display' => 'OLED']]);
    $oledMentions = 0;
    foreach ($highlights as $highlight) $oledMentions += preg_match_all('/OLED/i', $highlight);
    nf_check($oledMentions === 1, 'generated highlights do not repeat a spec value already present in the title');

    echo "\n{$checks} new-findings checks passed. Partial findings 6, 7, 9 and 16 are intentionally not asserted.\n";
} finally {
    nf_remove_tree($tmp);
}
