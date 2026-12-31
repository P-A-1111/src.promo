<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/palv-mcp-contract-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$checks = 0;
$failures = 0;
$server = null;

function check_mcp_contract(bool $condition, string $message): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        echo "FAIL: {$message}\n";
        return;
    }
    echo "PASS: {$message}\n";
}

function remove_mcp_tree(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $child = $path . DIRECTORY_SEPARATOR . $entry;
        is_dir($child) ? remove_mcp_tree($child) : @unlink($child);
    }
    @rmdir($path);
}

function raw_http_request(string $url, string $method = 'GET', ?string $body = null, array $headers = []): array
{
    $options = [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'timeout' => 5,
        'ignore_errors' => true,
    ];
    if ($body !== null) {
        $options['content'] = $body;
        $hasLength = false;
        foreach ($headers as $h) {
            if (stripos($h, 'Content-Length:') === 0) $hasLength = true;
        }
        if (!$hasLength) {
            $options['header'] .= ($options['header'] === '' ? '' : "\r\n") . 'Content-Length: ' . strlen($body);
        }
    }
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $options]));
    if (!is_string($raw)) throw new RuntimeException("Local HTTP request failed: {$method} {$url}");
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    $map = [];
    foreach ($responseHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int)$m[1];
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) continue;
        $name = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        $map[$name][] = $value;
    }
    return ['status' => $status, 'headers' => $map, 'body' => $raw];
}

function response_header(array $response, string $name): string
{
    return implode(', ', $response['headers'][strtolower($name)] ?? []);
}

function mcp_post_raw(string $baseUrl, string $body, array $headers = [], string $path = '/mcp'): array
{
    $headers[] = 'Content-Type: application/json';
    return raw_http_request($baseUrl . $path, 'POST', $body, $headers);
}

function mcp_rpc(string $baseUrl, string $method, array $params = [], $id = 1, string $path = '/mcp'): array
{
    $payload = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
    if ($params !== []) $payload['params'] = $params;
    return mcp_post_raw($baseUrl, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [], $path);
}

function mcp_call(string $baseUrl, string $name, $arguments = null, bool $includeArguments = true, string $path = '/mcp'): array
{
    $params = ['name' => $name];
    if ($includeArguments) $params['arguments'] = $arguments;
    return mcp_rpc($baseUrl, 'tools/call', $params, 1, $path);
}

function decoded_json(array $response): ?array
{
    $decoded = json_decode($response['body'], true);
    return is_array($decoded) ? $decoded : null;
}

function rpc_error(array $response): ?array
{
    $json = decoded_json($response);
    return is_array($json['error'] ?? null) ? $json['error'] : null;
}

function check_rpc_error(array $response, int $code, string $message, string $label, int $status = 200): void
{
    $error = rpc_error($response);
    check_mcp_contract(
        $response['status'] === $status
            && ($error['code'] ?? null) === $code
            && ($error['message'] ?? null) === $message,
        "{$label} → HTTP {$status}, JSON-RPC {$code} \"{$message}\""
    );
}

function rpc_result(array $response): ?array
{
    $json = decoded_json($response);
    return is_array($json['result'] ?? null) ? $json['result'] : null;
}

try {
    $env = array_merge(getenv(), [
        'SRC_DB' => $tmp . '/fixture.sqlite',
        'TYPESENSE_API_KEY' => '',
        'TYPESENSE_URL' => 'http://127.0.0.1:1',
        'PALV_EMBED_URL' => 'http://127.0.0.1:1',
        'QDRANT_URL' => 'http://127.0.0.1:1',
        'LIBRETRANSLATE_URL' => 'http://127.0.0.1:1',
        'PALV_IMPORT_MODE' => '1',
        'PALV_API_KEY' => '',
        'ALIEXPRESS_APP_SECRET' => '',
        'TAKEADS_PUBLIC_KEY' => '',
        'AWIN_FEED_LIST_URL' => '',
        'AWIN_COUPON_FEED_URL' => '',
        'CJ_COUPON_FEED_URL' => '',
        'ALIEXPRESS_COUPON_FEED_URL' => '',
        'TRAVELPAYOUTS_COUPON_FEED_URL' => '',
    ]);
    foreach ($env as $key => $value) putenv($key . '=' . $value);
    require $root . '/lib.php';
    require $root . '/translate.php';
    require $root . '/recommend.php';
    $pdo = db();
    $insert = $pdo->prepare("INSERT INTO offers(source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,updated_at) VALUES('mcp-contract',?,'product',?,'Northstar Audio',?,?,'USD',?,?,?,?,'global',0,?)");
    for ($i = 1; $i <= 7; $i++) {
        $price = 90 + $i * 7;
        $insert->execute([
            'quiet-' . $i,
            'Quiet ANC Headphones for Long Flights Model ' . chr(64 + $i),
            $i <= 5 ? 'Audio' : 'Travel',
            $price,
            $price * 1.45,
            'https://cdn.example.invalid/headphones-' . $i . '.jpg',
            'https://example.invalid/offer/' . $i,
            'Fixture Audio',
            gmdate('Y-m-d\TH:i:s\Z', time() - $i),
        ]);
    }
    $insert->execute([
        'laptop-1',
        'Laptop Pro 14',
        'Electronics',
        1200,
        1800,
        'https://cdn.example.invalid/laptop-1.jpg',
        'https://example.invalid/offer/laptop-1',
        'Fixture Electronics',
        gmdate('Y-m-d\TH:i:s\Z', time() - 10),
    ]);
    $firstOfferId = (int)$pdo->query("SELECT id FROM offers ORDER BY id LIMIT 1")->fetchColumn();
    $history = $pdo->prepare("INSERT INTO price_history(offer_id,price,currency,seen_at) VALUES(?,?,'USD',?)");
    $history->execute([$firstOfferId, 100.0, gmdate('Y-m-d\TH:i:s\Z')]);

    ensure_coupons();
    ensure_translation_cache();
    $couponTitle = 'Fixture Audio coupon';
    $couponTerms = 'Fixture coupon terms for testing';
    $pdo->prepare("INSERT INTO coupons(source,external_id,merchant,title,code,url,terms,expires_at,updated_at) VALUES('mcp-contract','coupon-1','Fixture Audio',?,?,?,?, '2099-01-01T00:00:00Z',?)")
        ->execute([$couponTitle, 'MCPFIX', 'https://example.invalid/coupon', $couponTerms, gmdate('Y-m-d\TH:i:s\Z')]);
    $couponTitlePt = 'Cupom de áudio de teste';
    $couponTermsPt = 'Termos do cupom de teste';
    $translation = $pdo->prepare("INSERT INTO translation_cache(source_hash,source_lang,target_lang,source_text,translated_text,status,priority,updated_at) VALUES(?,'en','pt',?,?,'done',0,?)");
    $translation->execute([hash('sha256', $couponTitle), $couponTitle, $couponTitlePt, gmdate('c')]);
    $translation->execute([hash('sha256', $couponTerms), $couponTerms, $couponTermsPt, gmdate('c')]);

    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$listener) throw new RuntimeException("Cannot reserve local port: {$errstr} ({$errno})");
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

    // CORS / preflight / 405.
    $preflight = raw_http_request($baseUrl . '/mcp', 'OPTIONS', null, [
        'Origin: https://client.example',
        'Access-Control-Request-Method: POST',
        'Access-Control-Request-Headers: content-type, accept, mcp-protocol-version',
    ]);
    $allowMethods = response_header($preflight, 'Access-Control-Allow-Methods');
    $allowHeaders = response_header($preflight, 'Access-Control-Allow-Headers');
    check_mcp_contract($preflight['status'] === 204, 'preflight OPTIONS /mcp responde 204');
    check_mcp_contract(stripos($allowMethods, 'POST') !== false, 'preflight Allow-Methods contém POST');
    check_mcp_contract(
        stripos($allowHeaders, 'Accept') !== false && stripos($allowHeaders, 'Mcp-Protocol-Version') !== false,
        'preflight Allow-Headers contém Accept e Mcp-Protocol-Version'
    );
    check_mcp_contract(
        stripos($allowHeaders, 'Content-Type') !== false
            && stripos($allowHeaders, 'Authorization') !== false
            && stripos($allowHeaders, 'X-API-Key') !== false,
        'preflight Allow-Headers contém Content-Type, Authorization e X-API-Key'
    );
    check_mcp_contract(response_header($preflight, 'Access-Control-Allow-Origin') === '*', 'preflight mantém Allow-Origin *');

    $get = raw_http_request($baseUrl . '/mcp', 'GET');
    $getJson = decoded_json($get);
    $getAllowMethods = response_header($get, 'Access-Control-Allow-Methods');
    $getAllow = response_header($get, 'Allow');
    check_mcp_contract($get['status'] === 405, 'GET /mcp responde 405');
    check_mcp_contract(($getJson['error']['code'] ?? null) === -32600, 'GET /mcp devolve corpo JSON-RPC -32600');
    check_mcp_contract(stripos($getAllowMethods, 'POST') !== false, 'GET 405 Allow-Methods contém POST');
    check_mcp_contract(
        stripos($getAllow, 'POST') !== false && stripos($getAllow, 'OPTIONS') !== false,
        'GET 405 inclui cabeçalho Allow: POST, OPTIONS'
    );

    $init = mcp_rpc($baseUrl, 'initialize', ['protocolVersion' => '2024-11-05']);
    check_mcp_contract(
        $init['status'] === 200 && response_header($init, 'Access-Control-Allow-Origin') === '*',
        'POST normal em /mcp mantém Allow-Origin *'
    );

    $toolsList = mcp_rpc($baseUrl, 'tools/list');
    $toolsResult = rpc_result($toolsList);
    $toolsByName = [];
    foreach (($toolsResult['tools'] ?? []) as $tool) {
        if (is_array($tool) && is_string($tool['name'] ?? null)) $toolsByName[$tool['name']] = $tool;
    }
    $searchLangSchema = $toolsByName['search_offers']['inputSchema']['properties']['lang'] ?? null;
    $couponLangSchema = $toolsByName['list_coupons']['inputSchema']['properties']['lang'] ?? null;
    check_mcp_contract(
        is_array($searchLangSchema)
            && ($searchLangSchema['type'] ?? null) === 'string'
            && ($searchLangSchema['maxLength'] ?? null) === 8
            && !array_key_exists('enum', $searchLangSchema)
            && str_contains(strtolower((string)($searchLangSchema['description'] ?? '')), 'pt-br')
            && str_contains(strtolower((string)($searchLangSchema['description'] ?? '')), 'normalized')
            && str_contains(strtolower((string)($searchLangSchema['description'] ?? '')), '?lang=')
            && str_contains(strtolower((string)($searchLangSchema['description'] ?? '')), 'english'),
        'tools/list anuncia lang em search_offers (string, maxLength 8, sem enum, variantes normalizadas)'
    );
    check_mcp_contract(
        is_array($couponLangSchema)
            && ($couponLangSchema['type'] ?? null) === 'string'
            && ($couponLangSchema['maxLength'] ?? null) === 8
            && !array_key_exists('enum', $couponLangSchema)
            && str_contains(strtolower((string)($couponLangSchema['description'] ?? '')), 'pt-br')
            && str_contains(strtolower((string)($couponLangSchema['description'] ?? '')), 'normalized')
            && str_contains(strtolower((string)($couponLangSchema['description'] ?? '')), '?lang=')
            && str_contains(strtolower((string)($couponLangSchema['description'] ?? '')), 'english'),
        'tools/list anuncia lang em list_coupons (string, maxLength 8, sem enum, variantes normalizadas)'
    );
    check_mcp_contract(
        !array_key_exists('lang', $toolsByName['hot_deals']['inputSchema']['properties'] ?? [])
            && !array_key_exists('lang', $toolsByName['offer_history']['inputSchema']['properties'] ?? []),
        'tools/list não anuncia lang em hot_deals nem offer_history'
    );
    $api = raw_http_request($baseUrl . '/api/search?q=quiet&limit=1');
    check_mcp_contract(
        $api['status'] === 200
            && stripos(response_header($api, 'Access-Control-Allow-Methods'), 'GET') !== false
            && stripos(response_header($api, 'Access-Control-Allow-Methods'), 'POST') === false,
        'rotas /api mantêm o CORS anterior (GET, OPTIONS)'
    );

    // arguments shape.
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', 'x'), -32602, 'invalid argument: arguments', 'arguments string');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', ['a']), -32602, 'invalid argument: arguments', 'arguments lista');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', []), -32602, 'invalid argument: arguments', 'arguments lista vazia');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', true), -32602, 'invalid argument: arguments', 'arguments booleano');
    $nullArgs = mcp_call($baseUrl, 'list_coupons', null, true);
    $nullResult = rpc_result($nullArgs);
    check_mcp_contract(
        $nullArgs['status'] === 200 && is_array($nullResult['structuredContent']['coupons'] ?? null),
        'arguments null funciona como objeto vazio'
    );
    $absentArgs = mcp_call($baseUrl, 'list_coupons', null, false);
    $absentResult = rpc_result($absentArgs);
    check_mcp_contract(
        $absentArgs['status'] === 200 && is_array($absentResult['structuredContent']['coupons'] ?? null),
        'arguments ausente funciona como objeto vazio'
    );

    // Integer validation and limits.
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 'abc']), -32602, 'invalid argument: limit', 'limit string');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 0]), -32602, 'limit must be between 1 and 50', 'limit 0');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 51]), -32602, 'limit must be between 1 and 50', 'limit 51');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'offset' => 'abc']), -32602, 'invalid argument: offset', 'offset string');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'offset' => -5]), -32602, 'invalid argument: offset', 'offset negativo');
    $offsetClamp = mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 2, 'offset' => 5000]);
    $offsetClampResult = rpc_result($offsetClamp);
    check_mcp_contract(
        $offsetClamp['status'] === 200 && ($offsetClampResult['structuredContent']['offset'] ?? null) === 1079,
        'search_offers limita offset acima de 1079 ao teto documentado'
    );
    check_rpc_error(mcp_call($baseUrl, 'hot_deals', ['offset' => 1001]), -32602, 'invalid argument: offset', 'hot_deals offset acima de 1000');

    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => 'abc']), -32602, 'invalid argument: id', 'id string não numérica');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => 0]), -32602, 'id required', 'id 0');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => -3]), -32602, 'id required', 'id negativo');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => 1707.9]), -32602, 'invalid argument: id', 'id float');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => '5']), -32602, 'invalid argument: id', 'id string numérica');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', null, false), -32602, 'id required', 'offer_history sem id');
    $historyOk = mcp_call($baseUrl, 'offer_history', ['id' => $firstOfferId]);
    $historyResult = rpc_result($historyOk);
    $mcpHistory = $historyResult['structuredContent'] ?? null;
    $apiHistory = raw_http_request($baseUrl . '/api/offer/' . $firstOfferId . '/history');
    $apiHistoryJson = decoded_json($apiHistory);
    check_mcp_contract(
        $historyOk['status'] === 200 && $apiHistory['status'] === 200
            && is_array($mcpHistory)
            && ($mcpHistory['offer']['id'] ?? null) === $firstOfferId
            && $mcpHistory === $apiHistoryJson,
        'offer_history devolve offer e history iguais a /api/offer/{id}/history'
    );
    check_rpc_error(
        mcp_call($baseUrl, 'offer_history', ['id' => $firstOfferId + 1000000]),
        -32602,
        'offer not found',
        'offer_history id inexistente'
    );

    check_rpc_error(mcp_call($baseUrl, 'list_coupons', ['limit' => 500]), -32602, 'limit must be between 1 and 100', 'list_coupons limit 500');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', ['limit' => 101]), -32602, 'limit must be between 1 and 100', 'list_coupons limit 101');
    $coupons100 = mcp_call($baseUrl, 'list_coupons', ['limit' => 100]);
    $coupons100Result = rpc_result($coupons100);
    check_mcp_contract(
        $coupons100['status'] === 200 && is_array($coupons100Result['structuredContent']['coupons'] ?? null),
        'list_coupons limit 100 funciona'
    );

    // String length and enum validation.
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => str_repeat('a', 121), 'limit' => 2]), -32602, 'invalid argument: q', 'q com 121 caracteres');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => str_repeat('a', 300), 'limit' => 2]), -32602, 'invalid argument: q', 'q com 300 caracteres');
    $q120 = mcp_call($baseUrl, 'search_offers', ['q' => str_repeat('a', 120), 'limit' => 2]);
    check_mcp_contract($q120['status'] === 200 && rpc_result($q120) !== null, 'q com 120 caracteres funciona');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet', 'category' => str_repeat('c', 81)]), -32602, 'invalid argument: category', 'category com 81 caracteres');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet', 'country' => str_repeat('c', 81)]), -32602, 'invalid argument: country', 'country com 81 caracteres');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', ['merchant' => str_repeat('m', 81)]), -32602, 'invalid argument: merchant', 'merchant com 81 caracteres');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 2, 'type' => 'bogus']), -32602, 'invalid argument: type', 'type fora do enum');
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 2, 'type' => 'zzz']), -32602, 'invalid argument: type', 'type zzz');
    $typeOk = mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 2, 'type' => 'product']);
    $typeResult = rpc_result($typeOk);
    check_mcp_contract(
        $typeOk['status'] === 200 && is_array($typeResult['structuredContent']['offers'] ?? null),
        'type válido funciona'
    );

    // lang: only search_offers and list_coupons; non-string is invalid, unknown code falls back.
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet', 'lang' => 123]), -32602, 'invalid argument: lang', 'search_offers lang numérico');
    check_rpc_error(mcp_call($baseUrl, 'list_coupons', ['lang' => 123]), -32602, 'invalid argument: lang', 'list_coupons lang numérico');
    check_rpc_error(mcp_call($baseUrl, 'hot_deals', ['lang' => 'pt']), -32602, 'invalid argument: lang', 'hot_deals lang continua argumento desconhecido');
    check_rpc_error(mcp_call($baseUrl, 'offer_history', ['id' => $firstOfferId, 'lang' => 'pt']), -32602, 'invalid argument: lang', 'offer_history lang continua argumento desconhecido');

    $noResultQuery = 'zzz-no-such-offer-20261224';
    $apiPtSearch = raw_http_request($baseUrl . '/api/search?q=' . rawurlencode($noResultQuery) . '&limit=5&lang=pt');
    $apiPtJson = decoded_json($apiPtSearch);
    $mcpPtSearch = mcp_call($baseUrl, 'search_offers', ['q' => $noResultQuery, 'limit' => 5, 'lang' => 'pt']);
    $mcpPtResult = rpc_result($mcpPtSearch);
    $mcpPtNote = $mcpPtResult['structuredContent']['note'] ?? null;
    check_mcp_contract(
        $mcpPtSearch['status'] === 200 && $apiPtSearch['status'] === 200
            && is_string($mcpPtNote) && $mcpPtNote !== ''
            && $mcpPtNote === ($apiPtJson['note'] ?? null)
            && str_contains($mcpPtNote, 'Ainda não há ofertas'),
        'search_offers lang=pt devolve a mesma nota em português de /api/search?lang=pt'
    );
    foreach (['pt-BR', 'PT', 'pt_BR'] as $langVariant) {
        $variantSearch = mcp_call($baseUrl, 'search_offers', ['q' => $noResultQuery, 'limit' => 5, 'lang' => $langVariant]);
        $variantResult = rpc_result($variantSearch);
        check_mcp_contract(
            $variantSearch['status'] === 200
                && ($variantResult['structuredContent']['note'] ?? null) === $mcpPtNote
                && ($variantResult['structuredContent']['note'] ?? null) === ($apiPtJson['note'] ?? null),
            "search_offers lang={$langVariant} normaliza para pt e devolve a mesma nota de /api/search?lang=pt"
        );
    }
    $apiEnSearch = raw_http_request($baseUrl . '/api/search?q=' . rawurlencode($noResultQuery) . '&limit=5');
    $apiEnJson = decoded_json($apiEnSearch);
    $apiXxSearch = raw_http_request($baseUrl . '/api/search?q=' . rawurlencode($noResultQuery) . '&limit=5&lang=xx');
    $apiXxJson = decoded_json($apiXxSearch);
    $mcpXxSearch = mcp_call($baseUrl, 'search_offers', ['q' => $noResultQuery, 'limit' => 5, 'lang' => 'xx']);
    $mcpXxResult = rpc_result($mcpXxSearch);
    $mcpXxNote = $mcpXxResult['structuredContent']['note'] ?? null;
    check_mcp_contract(
        $mcpXxSearch['status'] === 200 && $apiEnSearch['status'] === 200 && $apiXxSearch['status'] === 200
            && is_string($mcpXxNote) && $mcpXxNote !== ''
            && $mcpXxNote === ($apiEnJson['note'] ?? null)
            && $mcpXxNote === ($apiXxJson['note'] ?? null)
            && str_contains($mcpXxNote, 'No relevant offers'),
        'search_offers lang=xx cai em inglês e devolve a mesma nota de /api/search sem lang ou ?lang=xx'
    );
    $xxUrlPtSearch = mcp_call($baseUrl, 'search_offers', ['q' => $noResultQuery, 'limit' => 5, 'lang' => 'xx'], true, '/mcp?lang=pt');
    $xxUrlPtResult = rpc_result($xxUrlPtSearch);
    check_mcp_contract(
        $xxUrlPtSearch['status'] === 200
            && ($xxUrlPtResult['structuredContent']['note'] ?? null) === $mcpPtNote,
        'lang desconhecido cai em request_lang() da URL (?lang=pt)'
    );
    $urlPtSearch = mcp_call($baseUrl, 'search_offers', ['q' => $noResultQuery, 'limit' => 5], true, '/mcp?lang=pt');
    $urlPtResult = rpc_result($urlPtSearch);
    check_mcp_contract(
        $urlPtSearch['status'] === 200
            && ($urlPtResult['structuredContent']['note'] ?? null) === $mcpPtNote,
        '?lang=pt na URL continua funcionando para search_offers'
    );

    $couponPt = mcp_call($baseUrl, 'list_coupons', ['limit' => 10, 'lang' => 'pt']);
    $couponPtResult = rpc_result($couponPt);
    $couponsPt = $couponPtResult['structuredContent']['coupons'] ?? null;
    $apiCouponPt = raw_http_request($baseUrl . '/api/coupons?lang=pt&limit=10');
    $apiCouponPtJson = decoded_json($apiCouponPt);
    check_mcp_contract(
        $couponPt['status'] === 200 && $apiCouponPt['status'] === 200
            && is_array($couponsPt) && count($couponsPt) >= 1
            && ($couponsPt[0]['title'] ?? null) === $couponTitlePt
            && ($couponsPt[0]['terms'] ?? null) === $couponTermsPt
            && $couponsPt === ($apiCouponPtJson['coupons'] ?? null),
        'list_coupons lang=pt traduz título e termos iguais a /api/coupons?lang=pt'
    );
    $couponPtBr = mcp_call($baseUrl, 'list_coupons', ['limit' => 10, 'lang' => 'pt-BR']);
    $couponPtBrResult = rpc_result($couponPtBr);
    check_mcp_contract(
        $couponPtBr['status'] === 200
            && ($couponPtBrResult['structuredContent']['coupons'] ?? null) === $couponsPt,
        'list_coupons lang=pt-BR normaliza para pt e devolve os mesmos cupons traduzidos'
    );
    $couponEn = mcp_call($baseUrl, 'list_coupons', ['limit' => 10, 'lang' => 'en']);
    $couponEnResult = rpc_result($couponEn);
    check_mcp_contract(
        $couponEn['status'] === 200
            && ($couponEnResult['structuredContent']['coupons'][0]['title'] ?? null) === $couponTitle
            && ($couponEnResult['structuredContent']['coupons'][0]['terms'] ?? null) === $couponTerms,
        'list_coupons lang=en mantém título e termos originais'
    );
    $couponXx = mcp_call($baseUrl, 'list_coupons', ['limit' => 10, 'lang' => 'xx']);
    $couponXxResult = rpc_result($couponXx);
    check_mcp_contract(
        $couponXx['status'] === 200
            && ($couponXxResult['structuredContent']['coupons'][0]['title'] ?? null) === $couponTitle
            && ($couponXxResult['structuredContent']['coupons'][0]['terms'] ?? null) === $couponTerms,
        'list_coupons lang=xx cai em inglês e mantém título e termos originais'
    );

    // Existing error contracts.
    check_rpc_error(mcp_call($baseUrl, 'search_offers', ['q' => 'quiet', 'bogus' => 1]), -32602, 'invalid argument: bogus', 'argumento desconhecido');
    $searchOk = mcp_call($baseUrl, 'search_offers', ['q' => 'quiet headphones', 'limit' => 2]);
    $searchResult = rpc_result($searchOk);
    check_mcp_contract(
        $searchOk['status'] === 200
            && is_array($searchResult['structuredContent']['offers'] ?? null)
            && count($searchResult['structuredContent']['offers']) === 2,
        'busca válida com limit 2 devolve 200 com resultado'
    );

    // type=hotel must not return product offers, including through semantic fusion.
    $laptopProduct = mcp_call($baseUrl, 'search_offers', ['q' => 'laptop', 'type' => 'product', 'limit' => 24]);
    $laptopProductResult = rpc_result($laptopProduct);
    check_mcp_contract(
        $laptopProduct['status'] === 200
            && count($laptopProductResult['structuredContent']['offers'] ?? []) >= 1
            && ($laptopProductResult['structuredContent']['offers'][0]['type'] ?? '') === 'product',
        'busca q=laptop com type=product encontra oferta product do fixture'
    );
    $hotelSearch = mcp_call($baseUrl, 'search_offers', ['q' => 'laptop', 'type' => 'hotel', 'limit' => 24]);
    $hotelResult = rpc_result($hotelSearch);
    $apiHotelSearch = raw_http_request($baseUrl . '/api/search?q=laptop&type=hotel&limit=24');
    $apiHotelJson = decoded_json($apiHotelSearch);
    check_mcp_contract(
        $hotelSearch['status'] === 200 && $apiHotelSearch['status'] === 200
            && ($hotelResult['structuredContent']['offers'] ?? null) === []
            && (int)($hotelResult['structuredContent']['total'] ?? -1) === 0
            && ($apiHotelJson['offers'] ?? null) === []
            && (int)($apiHotelJson['total'] ?? -1) === 0,
        'type=hotel com q=laptop devolve 0 itens e total 0 em MCP e API'
    );
    $hotelBase = ['query' => 'laptop', 'offers' => [
        ['id' => 9001, 'title' => 'Laptop Product A', 'type' => 'product', 'category' => 'Electronics'],
    ], 'total' => 1, 'offset' => 0, 'has_more' => false, 'engine' => 'typesense', '_complete' => true];
    $hotelSemantic = [
        ['id' => 9002, 'title' => 'Laptop Semantic Product B', 'type' => 'product', 'category' => 'Electronics', 'semantic_score' => 0.95],
    ];
    $hotelBlend = semantic_blend_candidates($hotelBase,
        ['q' => 'laptop', 'limit' => 24, 'offset' => 0, 'type' => 'hotel'], $hotelSemantic);
    $productBlend = semantic_blend_candidates($hotelBase,
        ['q' => 'laptop', 'limit' => 24, 'offset' => 0, 'type' => 'product'], $hotelSemantic);
    check_mcp_contract(
        ($hotelBlend['offers'] ?? null) === []
            && (int)($hotelBlend['total'] ?? -1) === 0
            && ($hotelBlend['has_more'] ?? null) === false
            && ($hotelBlend['truncated'] ?? null) === false
            && count($productBlend['offers'] ?? []) === 2,
        'fusão semântica com type=hotel descarta product do pool exato e semântico (product preservado no controle)'
    );
    check_rpc_error(mcp_call($baseUrl, 'nope', new stdClass), -32602, 'unknown tool', 'ferramenta desconhecida');
    $notification = mcp_post_raw($baseUrl, json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
    check_mcp_contract($notification['status'] === 204 && $notification['body'] === '', 'notification responde 204');
    $invalidJson = mcp_post_raw($baseUrl, '{');
    check_rpc_error($invalidJson, -32600, 'invalid request', 'JSON inválido');
    $unknownMethod = mcp_rpc($baseUrl, 'bogus/method');
    check_rpc_error($unknownMethod, -32601, 'method not found', 'método desconhecido');

    echo "\n{$checks} checks, {$failures} falha(s).\n";
    if ($failures > 0) exit(1);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    remove_mcp_tree($tmp);
}
