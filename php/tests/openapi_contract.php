<?php
declare(strict_types=1);
/**
 * Contrato do OpenAPI contra os handlers reais de /api/*.
 *
 * Uso:
 *   php tests/openapi_contract.php /caminho/da/base/src-src
 *
 * O script sobe um servidor PHP local (php -S 127.0.0.1:<porta>) apontando para
  * index.php of the given base, with a temporary SQLite, and compares:
  *   - each /openapi.json path with the EXPECTED table (method and parameters);
  *   - the top-level keys and list item keys of each real response with the schema
  *     declared in /openapi.json itself (minimal SQLite fixture, no network).
  * It never touches the external network or production.
 *
 * A tabela EXPECTED foi levantada lendo os handlers na base ativa de 24/12/2026
 * (index.php, features.php, typesense.php, recommend.php). Ver TABELA-OPENAPI.md.
 */

$root = $argv[1] ?? (dirname(__DIR__) . '/base');
$root = rtrim($root, '/');
if (!is_file($root . '/index.php')) {
    fwrite(STDERR, "index.php não encontrado em $root\n");
    exit(2);
}

/**
  * method: main HTTP method that can be documented.
  * query:  query string parameters accepted by the handler (besides id/slug in the path).
 * body:   campos de corpo (apenas POST /api/visual-search).
  * note:   observations the test prints but does not fail on.
 */
const EXPECTED = [
    '/api/search' => [
        'method' => 'get',
        'query' => ['q', 'limit', 'offset', 'sort', 'type', 'category', 'country', 'country_code', 'ship_country', 'lang'],
        'note' => 'offset máx 1079, truncated; filtros type/category/country/country_code/ship_country e lang lidos por search_offers/api_offer_row',
    ],
    '/api/offers' => [
        'method' => 'get',
        'query' => ['q', 'limit', 'offset', 'sort', 'type', 'category', 'country', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang'],
        'note' => 'currency não é lido por api_query; city apenas prioriza',
    ],
    '/api/hot' => [
        'method' => 'get',
        'query' => ['limit', 'offset', 'ship_country', 'seed'],
        'note' => 'uid/cats/seen apenas por cabeçalho; sort não existe',
    ],
    '/api/trending' => [
        'method' => 'get',
        'query' => ['limit', 'offset', 'ship_country', 'seed'],
        'note' => 'uid/cats/seen apenas por cabeçalho; sort não existe',
    ],
    '/api/high-ticket' => [
        'method' => 'get',
        'query' => ['q', 'category', 'country_code', 'ship_country', 'merchant', 'brand', 'city'],
        'note' => 'api_high_ticket fixa limit=50, min_price=90 e sort=high e recorta em 24; limit/offset/currency não são lidos',
    ],
    '/api/locale' => ['method' => 'get', 'query' => []],
    '/api/products' => ['method' => 'get', 'query' => ['q', 'limit', 'offset', 'sort', 'category', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang']],
    '/api/travel' => ['method' => 'get', 'query' => ['q', 'limit', 'offset', 'category', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang'], 'note' => 'a rota força travel_only=1 e sort=new; departure/destination/origin/return são de /api/flights/search e não são lidos aqui'],
    '/api/hotels' => ['method' => 'get', 'query' => ['q', 'limit', 'offset', 'category', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang']],
    '/api/tours' => ['method' => 'get', 'query' => ['q', 'limit', 'offset', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang']],
    '/api/cars' => ['method' => 'get', 'query' => ['q', 'limit', 'offset', 'category', 'country_code', 'ship_country', 'merchant', 'brand', 'city', 'min_price', 'max_price', 'lang']],
    '/api/coupons' => ['method' => 'get', 'query' => ['q', 'merchant', 'limit', 'lang'], 'note' => 'api_coupons lê q, merchant e limit; sem limit o handler usa 100, com limit a rota corta em 50; lang traduz via request_lang; offset/category/type/sort/currency não são lidos'],
    '/api/store/{slug}' => ['method' => 'get', 'query' => ['limit', 'offset', 'ship_country'], 'path' => ['slug']],
    '/api/categories' => ['method' => 'get', 'query' => []],
    '/api/countries' => ['method' => 'get', 'query' => []],
    '/api/cities' => ['method' => 'get', 'query' => []],
    '/api/offer/{id}' => ['method' => 'get', 'query' => [], 'path' => ['id']],
    '/api/offer/{id}/similar' => ['method' => 'get', 'query' => ['limit', 'offset'], 'path' => ['id'], 'note' => 'q e sort são ignorados'],
    '/api/offer/{id}/history' => ['method' => 'get', 'query' => [], 'path' => ['id']],
    '/api/visual-search' => [
        'method' => 'post',
        'query' => [],
        'body' => ['photo (multipart)', 'dino_embedding', 'clip_label', 'clip_score', 'ocr_text', 'url', 'ship_country'],
        'note' => 'POST JSON ou multipart; same-site (Origin/Sec-Fetch-Site) ou X-API-Key; GET ?url= também é lido pelo handler, GET ?q= devolve 422',
    ],
];

/** /api routes that exist in the handler but are not in OpenAPI (suggestion, not a failure). */
const ROUTES_NOT_DOCUMENTED = [
    '/api/suggest' => 'GET q, ship_country',
    '/api/stores' => 'GET ship_country',
    '/api/home-categories' => 'GET (sem params relevantes)',
    '/api/flights/search' => 'GET origin, destination, departure, return, currency',
    '/api/events' => 'POST eventos de clique/impressão (no-store)',
    '/api/recommendations' => 'GET uid, cats, seen (cabeçalho ou query)',
    '/api/pref' => 'POST/GET country, lang (same-site)',
    '/api/docs' => 'GET índice de documentação',
];

$tmp = sys_get_temp_dir() . '/src-openapi-' . bin2hex(random_bytes(5));
mkdir($tmp, 0700, true);
$checks = 0;
$fails = [];
$server = null;

function check(bool $ok, string $message): void
{
    global $checks, $fails;
    $checks++;
    if ($ok) {
        echo "PASS: $message\n";
    } else {
        $fails[] = $message;
        echo "FAIL: $message\n";
    }
}

function http_json(string $url, string $method = 'GET', ?array $payload = null, array $headers = []): array
{
    $headers[] = 'Accept: application/json';
    $opts = ['method' => $method, 'header' => implode("\r\n", $headers), 'timeout' => 5, 'ignore_errors' => true];
    if ($payload !== null) {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $opts['content'] = $body;
        $opts['header'] .= "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body);
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => $opts]));
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
    }
    $json = is_string($body) ? json_decode($body, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'raw' => (string)$body];
}

function resolve_schema(array $doc, ?array $schema): array
{
    if (!is_array($schema)) return [];
    if (isset($schema['$ref'])) {
        $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
        $schema = $doc['components']['schemas'][$name] ?? [];
    }
    return is_array($schema) ? $schema : [];
}

function prop_schema(array $doc, ?array $schema, string $key): ?array
{
    $schema = resolve_schema($doc, $schema);
    $prop = $schema['properties'][$key] ?? null;
    return is_array($prop) ? resolve_schema($doc, $prop) : null;
}

/** @return array{0: array<int,string>, 1: array<int,string>} */
function shape_diff(array $doc, ?array $schema, array $value): array
{
    $schema = resolve_schema($doc, $schema);
    $keys = array_keys($value);
    $props = array_keys($schema['properties'] ?? []);
    $extra = array_values(array_diff($keys, $props));
    $missing = array_values(array_diff($schema['required'] ?? [], $keys));
    return [$extra, $missing];
}

function check_object(array $doc, ?array $schema, array $value, string $label): void
{
    [$extra, $missing] = shape_diff($doc, $schema, $value);
    check(!$extra && !$missing, "$label: chaves batem com o schema (sobando no real: " . implode(',', $extra) . '; required ausente: ' . implode(',', $missing) . ')');
}

function check_list_items(array $doc, ?array $itemsSchema, array $list, string $label, bool $requireNonEmpty = false): void
{
    if ($requireNonEmpty) {
        check(count($list) > 0, "$label: lista tem ao menos 1 item no fixture (n=" . count($list) . ')');
    }
    if (!$list) {
        check(true, "$label: lista vazia, sem item para comparar");
        return;
    }
    $extra = [];
    $missing = [];
    foreach ($list as $item) {
        if (!is_array($item)) {
            check(false, "$label: item não é objeto JSON");
            return;
        }
        [$e, $m] = shape_diff($doc, $itemsSchema, $item);
        $extra = array_values(array_unique(array_merge($extra, $e)));
        $missing = array_values(array_unique(array_merge($missing, $m)));
    }
    check(!$extra && !$missing, "$label: chaves dos itens batem com o schema (sobando no real: " . implode(',', $extra) . '; required ausente: ' . implode(',', $missing) . ')');
}

try {
    $env = array_merge(getenv(), [
        'SRC_DB' => $tmp . '/fixture.sqlite',
        'TYPESENSE_API_KEY' => 'fixture-key',
        'TYPESENSE_URL' => 'http://127.0.0.1:1',
        'SRC_EMBED_URL' => 'http://127.0.0.1:1',
        'QDRANT_URL' => 'http://127.0.0.1:1',
        'LIBRETRANSLATE_URL' => 'http://127.0.0.1:1',
        'SRC_IMPORT_MODE' => '1',
    ]);
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$listener) throw new RuntimeException("sem porta local: $errstr");
    $address = stream_socket_get_name($listener, false);
    $port = (int)substr(strrchr((string)$address, ':'), 1);
    fclose($listener);
    $log = $tmp . '/php-server.log';
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/index.php'], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ], $pipes, $root, $env);
    if (!is_resource($server)) throw new RuntimeException('não subiu o servidor PHP local');
    $ready = false;
    for ($i = 0; $i < 80; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
        if (is_resource($s)) { fclose($s); $ready = true; break; }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('servidor local não respondeu: ' . (@file_get_contents($log) ?: 'sem log'));
    $base = 'http://127.0.0.1:' . $port;

    $oa = http_json($base . '/openapi.json');
    check($oa['status'] === 200 && is_array($oa['json']), 'GET /openapi.json responde 200 com JSON');
    $doc = $oa['json'] ?? [];
    $paths = $doc['paths'] ?? [];

    check(($doc['openapi'] ?? '') === '3.1.0', 'versão OpenAPI 3.1.0 declarada');
    check(!empty($doc['components']['schemas']), 'components.schemas existe (Offer/SearchResponse/SimilarResponse/Error)');
    foreach (['Offer', 'SearchResponse', 'SimilarResponse', 'Error', 'StoreResponse', 'CouponsResponse'] as $schema) {
        check(isset($doc['components']['schemas'][$schema]), "schema '$schema' definido em components.schemas");
    }

    foreach (EXPECTED as $path => $contract) {
        check(isset($paths[$path]), "path $path documentado no OpenAPI");
        if (!isset($paths[$path])) continue;
        $ops = $paths[$path];
        $methods = array_map('strtolower', array_keys($ops));
        check($methods === [$contract['method']], "$path usa método {$contract['method']} (documentado: " . implode(',', $methods) . ')');
        $op = $ops[$contract['method']] ?? reset($ops);
        $documented = [];
        foreach (($op['parameters'] ?? []) as $p) {
            $documented[] = ($p['in'] ?? '?') . ':' . ($p['name'] ?? '?');
        }
        sort($documented);
        $expected = [];
        foreach (($contract['path'] ?? []) as $pp) $expected[] = 'path:' . $pp;
        foreach ($contract['query'] as $qp) $expected[] = 'query:' . $qp;
        sort($expected);
        $missing = array_diff($expected, $documented);
        $extra = array_diff($documented, $expected);
        check(!$missing && !$extra, "$path tem exatamente os parâmetros do handler (faltando: " . implode(',', $missing) . '; sobrando: ' . implode(',', $extra) . ')');
    }

    // Parameters the handlers really read. The EXPECTED loop above already
    // requires equality; these checks make explicit what cannot be advertised.
    $documentedQuery = function (string $path) use ($paths): array {
        $op = $paths[$path]['get'] ?? [];
        $out = [];
        foreach (($op['parameters'] ?? []) as $p) {
            if (($p['in'] ?? '') === 'query') $out[] = (string)($p['name'] ?? '');
        }
        return $out;
    };

    // /api/coupons: api_coupons() (index.php ~490) only reads q, merchant and limit;
    // lang is read by request_lang(). Without limit the handler uses 100; when
    // informado, a rota /api/* corta em 50 (index.php:508).
    $couponIgnored = array_values(array_diff($documentedQuery('/api/coupons'), ['q', 'merchant', 'limit', 'lang']));
    check(!$couponIgnored, '/api/coupons only documents parameters the handler reads (extra: ' . implode(',', $couponIgnored) . ')');
    $couponLimit = null;
    foreach (($paths['/api/coupons']['get']['parameters'] ?? []) as $p) {
        if (($p['in'] ?? '') === 'query' && ($p['name'] ?? '') === 'limit') $couponLimit = $p['schema'] ?? null;
    }
    check(($couponLimit['default'] ?? null) === 100 && ($couponLimit['maximum'] ?? null) === 100,
        '/api/coupons documents default 100 and max 100 (with limit passed the route caps at 50)');

    // /api/high-ticket: api_high_ticket() (index.php:432) sobrescreve limit=50,
    // min_price=90 and sort=high, trimmed to 24; offset only shifts the internal
    // window and currency is not read by api_query().
    $highTicketIgnored = array_values(array_intersect($documentedQuery('/api/high-ticket'), ['limit', 'offset', 'currency']));
    check(!$highTicketIgnored, '/api/high-ticket does not document limit/offset/currency (extra: ' . implode(',', $highTicketIgnored) . ')');

    // currency is not read by api_query() nor by the listing handlers.
    $currencyRoutes = [];
    foreach (['/api/offers', '/api/products', '/api/travel', '/api/hotels', '/api/tours', '/api/cars'] as $route) {
        if (in_array('currency', $documentedQuery($route), true)) $currencyRoutes[] = $route;
    }
    check(!$currencyRoutes, 'offer routes do not document currency (extra in: ' . implode(',', $currencyRoutes) . ')');

    // /api/travel: the route forces travel_only=1 and sort=new; departure,
    // destination, origin and return belong to /api/flights/search (index.php:582)
    // and are not read by api_query().
    $travelFlightIgnored = array_values(array_intersect($documentedQuery('/api/travel'), ['departure', 'destination', 'origin', 'return']));
    check(!$travelFlightIgnored, '/api/travel does not document departure/destination/origin/return (extra: ' . implode(',', $travelFlightIgnored) . ')');

    foreach (array_keys($paths) as $path) {
        check(isset(EXPECTED[$path]), "documented path $path is in the contract table (not invented)");
    }

    // References: every $ref must point to an existing schema. Catches the key
    // '$ref' without quotes in PHP (becomes variable $ref => empty key in JSON) and typos.
    $refs = [];
    $walk = function ($node) use (&$walk, &$refs) {
        if (!is_array($node)) return;
        foreach ($node as $k => $v) {
            if ($k === '$ref' && is_string($v)) $refs[] = $v;
            elseif ($k === '' && is_string($v) && str_starts_with($v, '#/')) $refs[] = $v; // chave vazia = $ref sem aspas
            $walk($v);
        }
    };
    $walk($doc);
    $broken = [];
    foreach (array_unique($refs) as $r) {
        $name = str_starts_with($r, '#/components/schemas/') ? substr($r, strlen('#/components/schemas/')) : null;
        if ($name === null || !isset($doc['components']['schemas'][$name])) $broken[] = $r;
    }
    check(count($refs) >= 20 && !$broken, 'todas as $ref apontam para components.schemas (' . count($refs) . ' refs, quebradas: ' . implode(',', $broken) . ')');
    $opsWithoutSchema = [];
    foreach ($paths as $path => $ops) {
        foreach ($ops as $m => $op) {
            foreach (($op['responses'] ?? []) as $code => $resp) {
                if ($code === '200' && empty($resp['content']['application/json']['schema'])) $opsWithoutSchema[] = "$m $path";
            }
        }
    }
    check(!$opsWithoutSchema, 'toda resposta 200 declara schema JSON (' . implode(',', $opsWithoutSchema) . ')');

    // Sondas de comportamento do handler (protegem contra doc bonita e handler diferente).
    $vsGet = http_json($base . '/api/visual-search?q=laptop');
    check($vsGet['status'] === 422 && str_contains((string)($vsGet['json']['error'] ?? ''), 'Send a photo upload'),
        'GET /api/visual-search?q=laptop returns 422 "Send a photo upload or a product link." (q is not a parameter)');
    $vsPost = http_json($base . '/api/visual-search', 'POST', []);
    check(in_array($vsPost['status'], [403, 422], true), 'POST /api/visual-search without same-site/API key returns no offers (403/422)');
    $hist404 = http_json($base . '/api/offer/999999999/history');
    check($hist404['status'] === 404, 'GET /api/offer/{id}/history com id inexistente devolve 404');

    // --- Minimal fixture: one product (enters hot/store), one hotel, one tour,
    // one car, price history (price_signal) and a coupon. ------------------
    http_json($base . '/api/categories'); // creates offers/price_history in the temporary SQLite
    http_json($base . '/api/coupons');    // cria coupons
    $pdo = new PDO('sqlite:' . $tmp . '/fixture.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $insert = $pdo->prepare("INSERT INTO offers(id,source,external_id,type,title,brand,category,price,currency,old_price,image,merchant,country,demo,availability,updated_at,specs,video) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $insert->execute([9001, 'contract', 'x', 'product', 'Contract test wireless laptop stand', 'Amazon Basics', 'laptops', 100, 'USD', 200, 'https://example.com/a.jpg', 'Amazon', 'US', 0, 'in_stock', gmdate('c'), json_encode(['Product rating' => '4.6 out of 5', 'Recent orders' => '1200+ sold']), 'https://example.com/v.mp4']);
    $insert->execute([9002, 'contract', 'y', 'hotel', 'Contract test hotel', 'TestBrand', 'hotels', 300, 'USD', 500, 'https://example.com/b.jpg', 'Booking', 'US', 0, 'in_stock', gmdate('c'), json_encode(['Hotel stars' => '4']), null]);
    $insert->execute([9003, 'contract', 'z', 'tours', 'Contract test city tour', 'TestBrand', 'tours', 200, 'USD', 250, 'https://example.com/c.jpg', 'GetYourGuide', 'US', 0, 'in_stock', gmdate('c'), null, null]);
    $insert->execute([9004, 'contract', 'w', 'car', 'Contract test car rental', 'TestBrand', 'cars', 150, 'USD', 180, 'https://example.com/d.jpg', 'Rentalcars', 'US', 0, 'in_stock', gmdate('c'), null, null]);
    $pdo->exec("INSERT INTO price_history(offer_id,price,currency,seen_at) VALUES(9001,180,'USD',datetime('now','-20 days')),(9001,150,'USD',datetime('now','-10 days')),(9001,100,'USD',datetime('now','-1 days'))");
    $pdo->exec("INSERT INTO coupons(source,external_id,merchant,title,code,url,terms,expires_at,updated_at) VALUES('contract','c1','Amazon','Contract coupon','ABC10','https://example.com/coupon','Terms here','',datetime('now'))");
    $pdo = null;

    // --- Chaves de resposta contra o schema declarado -----------------------
    $samples = [
        '/api/search' => '/api/search?q=laptop&limit=2',
        '/api/offers' => '/api/offers?limit=2',
        '/api/hot' => '/api/hot?limit=2',
        '/api/trending' => '/api/trending?limit=2',
        '/api/high-ticket' => '/api/high-ticket',
        '/api/locale' => '/api/locale',
        '/api/products' => '/api/products?limit=2',
        '/api/travel' => '/api/travel?limit=2',
        '/api/hotels' => '/api/hotels?limit=2',
        '/api/tours' => '/api/tours?limit=2',
        '/api/cars' => '/api/cars?limit=2',
        '/api/coupons' => '/api/coupons?limit=2',
        '/api/store/{slug}' => '/api/store/amazon?limit=2',
        '/api/categories' => '/api/categories',
        '/api/countries' => '/api/countries',
        '/api/cities' => '/api/cities',
        '/api/offer/{id}' => '/api/offer/9001',
        '/api/offer/{id}/similar' => '/api/offer/9001/similar?limit=2',
        '/api/offer/{id}/history' => '/api/offer/9001/history',
    ];
    $requireNonEmpty = [
        '/api/search' => ['offers'],
        '/api/offers' => ['offers'],
        '/api/hot' => ['offers'],
        '/api/trending' => ['offers'],
        '/api/high-ticket' => ['offers'],
        '/api/products' => ['offers'],
        '/api/travel' => ['offers'],
        '/api/hotels' => ['offers'],
        '/api/tours' => ['offers'],
        '/api/cars' => ['offers'],
        '/api/coupons' => ['coupons'],
        '/api/store/{slug}' => ['offers', 'best', 'biggest_discounts', 'trending_offers', 'coupons'],
        '/api/offer/{id}/history' => ['history'],
    ];
    $offerSchema = $doc['components']['schemas']['Offer'] ?? [];
    $listKeys = ['offers', 'best', 'biggest_discounts', 'trending_offers', 'same_product', 'similar', 'coupons'];
    foreach ($samples as $path => $url) {
        $op = $paths[$path]['get'] ?? $paths[$path]['post'] ?? null;
        $schema = $op['responses']['200']['content']['application/json']['schema'] ?? null;
        if (!$schema) { check(false, "$path has no 200 schema to compare keys"); continue; }
        $res = http_json($base . $url);
        $json = $res['json'];
        check($res['status'] === 200 && is_array($json), "$path responde 200 com JSON");
        if (!is_array($json)) continue;
        $sch = resolve_schema($doc, $schema);
        check_object($doc, $schema, $json, "$path: topo");

        foreach ($listKeys as $listKey) {
            if (!isset($json[$listKey]) || !is_array($json[$listKey])) continue;
            $itemsSchema = $sch['properties'][$listKey]['items'] ?? null;
            $mustHave = in_array($listKey, $requireNonEmpty[$path] ?? [], true);
            check_list_items($doc, $itemsSchema, $json[$listKey], "$path: item de $listKey", $mustHave);
        }

        if ($path === '/api/store/{slug}') {
            $store = $json['store'] ?? null;
            $storeSchema = prop_schema($doc, $schema, 'store');
            if (is_array($store)) {
                check_object($doc, $storeSchema, $store, "$path: objeto store");
                $storeCats = $store['categories'] ?? [];
                if (is_array($storeCats)) {
                    check_list_items($doc, prop_schema($doc, $storeSchema, 'categories')['items'] ?? null, $storeCats, "$path: store.categories", true);
                }
                check(isset($store['categories'][0]['offers']) && is_int($store['categories'][0]['offers']), "$path: store.categories[].offers is an integer count");
            } else {
                check(false, "$path: store missing or not an object");
            }
            check(is_bool($json['ship_fallback'] ?? null), "$path: ship_fallback is boolean");
            $eventSchema = prop_schema($doc, $schema, 'event');
            if (($json['event'] ?? null) !== null) {
                check_object($doc, $eventSchema, $json['event'], "$path: objeto event");
            }
            $eventProps = array_keys($eventSchema['properties'] ?? []);
            sort($eventProps);
            check($eventProps === ['days_until', 'ends_at', 'live', 'name', 'starts_at'],
                "$path: schema de event documenta as 5 chaves de store_sale_event (evento null fora da janela de sale)");
        }

        if ($path === '/api/high-ticket') {
            $cats = $json['categories'] ?? [];
            $catsSchema = prop_schema($doc, $schema, 'categories');
            if (is_array($cats)) {
                check_list_items($doc, $catsSchema['items'] ?? null, $cats, "$path: item de categories", true);
                if (!empty($cats[0]['offers'][0]) && is_array($cats[0]['offers'][0])) {
                    $catOfferSchema = prop_schema($doc, $catsSchema['items'] ?? null, 'offers')['items'] ?? null;
                    check_list_items($doc, $catOfferSchema, $cats[0]['offers'], "$path: offers dentro de categories[0]", true);
                }
            }
        }

        if ($path === '/api/locale') {
            $countriesSchema = prop_schema($doc, $schema, 'countries');
            check_list_items($doc, $countriesSchema['items'] ?? null, $json['countries'] ?? [], "$path: item de countries", true);
            $fx = $json['fx'] ?? null;
            if (is_array($fx)) {
                check_object($doc, prop_schema($doc, $schema, 'fx'), $fx, "$path: objeto fx");
                check(is_array($fx['rates'] ?? null) && count($fx['rates']) > 0, "$path: fx.rates is an object with rates");
            }
        }

        if (in_array($path, ['/api/offer/{id}', '/api/offer/{id}/similar', '/api/offer/{id}/history'], true)) {
            $offer = $json['offer'] ?? null;
            if (is_array($offer)) {
                check_object($doc, $offerSchema, $offer, "$path: objeto offer");
            } else {
                check(false, "$path: offer missing or not an object");
            }
        }

        if ($path === '/api/offer/{id}/history') {
            $histSchema = prop_schema($doc, $schema, 'history');
            check_list_items($doc, $histSchema['items'] ?? null, $json['history'] ?? [], "$path: item de history", true);
        }
    }

    // --- Types and fields the old test did not see --------------------------
    $hot = http_json($base . '/api/hot?limit=2');
    $hotJson = $hot['json'] ?? [];
    $hotSeed = $hotJson['seed'] ?? null;
    $hotSchema = resolve_schema($doc, $paths['/api/hot']['get']['responses']['200']['content']['application/json']['schema'] ?? []);
    $seedType = $hotSchema['properties']['seed']['type'] ?? '?';
    check($seedType === 'integer' && is_int($hotSeed), "/api/hot: seed is integer in schema and real (schema=$seedType, real=" . gettype($hotSeed) . ')');
    $hotOffer = $hotJson['offers'][0] ?? null;
    check(is_array($hotOffer) && array_key_exists('hot_score', $hotOffer) && array_key_exists('clicks_7d', $hotOffer),
        '/api/hot: item de offers traz hot_score e clicks_7d');
    check(is_array($hotOffer) && is_numeric($hotOffer['hot_score'] ?? null) && is_int($hotOffer['clicks_7d'] ?? null),
        '/api/hot: hot_score is a number and clicks_7d is an integer');

    $search = http_json($base . '/api/search?q=laptop&limit=2');
    $searchOffer = $search['json']['offers'][0] ?? null;
    check(is_bool($search['json']['truncated'] ?? null), '/api/search: truncated is boolean');
    check(is_array($searchOffer) && array_key_exists('relevance', $searchOffer) && is_numeric($searchOffer['relevance']),
        '/api/search: offers item carries numeric relevance in the SQLite path');

    $offerRes = http_json($base . '/api/offer/9001');
    $offer = $offerRes['json']['offer'] ?? null;
    check(is_array($offer), '/api/offer/9001: offer is an object');
    if (is_array($offer)) {
        $expectedOfferKeys = ['price_signal', 'orders', 'trending_orders', 'rating', 'hotel_stars', 'has_video', 'video', 'video_hls'];
        $missingOfferKeys = array_values(array_diff($expectedOfferKeys, array_keys($offer)));
        check(!$missingOfferKeys, 'Offer 9001 traz os 8 campos antes ausentes no schema (faltando: ' . implode(',', $missingOfferKeys) . ')');
        check(is_array($offer['price_signal'] ?? null), 'Offer 9001: price_signal is an object (3 history points)');
        if (is_array($offer['price_signal'] ?? null)) {
            $psSchema = prop_schema($doc, $offerSchema, 'price_signal');
            check_object($doc, $psSchema, $offer['price_signal'], 'Offer 9001: price_signal');
        }
        check(($offer['orders'] ?? null) === 1200 && is_int($offer['orders']), 'Offer 9001: orders is integer 1200');
        check(($offer['trending_orders'] ?? null) === true, 'Offer 9001: trending_orders is true (orders >= 1000)');
        check(is_array($offer['rating'] ?? null), 'Offer 9001: rating is an object');
        if (is_array($offer['rating'] ?? null)) {
            check_object($doc, prop_schema($doc, $offerSchema, 'rating'), $offer['rating'], 'Offer 9001: rating');
        }
        check(($offer['has_video'] ?? null) === true, 'Offer 9001: has_video is true');
        check(is_string($offer['video'] ?? null) && is_string($offer['video_hls'] ?? null), 'Offer 9001: video and video_hls are strings');
    }

    $hotelRes = http_json($base . '/api/offer/9002');
    $hotel = $hotelRes['json']['offer'] ?? null;
    check(is_array($hotel) && ($hotel['hotel_stars'] ?? null) === 4 && is_int($hotel['hotel_stars']),
        'Offer 9002 (hotel): hotel_stars is integer 4');

    echo "\nHandler routes still missing from OpenAPI (suggestion):\n";
    foreach (ROUTES_NOT_DOCUMENTED as $r => $desc) echo "  - $r ($desc)\n";

    echo "\n{$checks} checks, " . count($fails) . " falha(s).\n";
    exit($fails ? 1 : 0);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (scandir($tmp) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') @unlink($tmp . '/' . $f);
    }
    @rmdir($tmp);
}
