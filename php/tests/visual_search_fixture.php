<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$mode = (string)($argv[1] ?? '');
$dbPath = (string)($argv[2] ?? '');
$matchedImagePath = (string)($argv[3] ?? '');
$noMatchImagePath = (string)($argv[4] ?? '');
if (!in_array($mode, ['comparison', 'complete', 'scan-limit'], true)
    || $dbPath === '' || $matchedImagePath === '' || $noMatchImagePath === '') {
    fwrite(STDERR, "Usage: php visual_search_fixture.php MODE DB MATCH_PNG NO_MATCH_PNG\n");
    exit(2);
}
if (!extension_loaded('gd')) {
    fwrite(STDERR, "GD is required to generate the local image fixture.\n");
    exit(2);
}

putenv('SRC_DB=' . $dbPath);
putenv('PALV_FEED_DECIMAL_MARKS=');
require $root . '/lib.php';
require $root . '/features.php';

function visual_fixture_png(bool $pattern): string
{
    $image = imagecreatetruecolor(64, 64);
    if (!$image) throw new RuntimeException('Could not allocate fixture image');
    $black = imagecolorallocate($image, 0, 0, 0);
    $white = imagecolorallocate($image, 255, 255, 255);
    if ($pattern) {
        for ($y = 0; $y < 64; $y++) {
            for ($x = 0; $x < 64; $x++) {
                $cell = (intdiv($x, 8) + intdiv($y, 8)) % 2;
                imagesetpixel($image, $x, $y, $cell === 0 ? $black : $white);
            }
        }
    } else {
        imagefill($image, 0, 0, $white);
    }
    ob_start();
    imagepng($image);
    $bytes = (string)ob_get_clean();
    imagedestroy($image);
    return $bytes;
}

try {
    $pdo = db();
    ensure_image_columns();
    $matchedPng = visual_fixture_png(true);
    $noMatchPng = visual_fixture_png(false);
    if (file_put_contents($matchedImagePath, $matchedPng) === false
        || file_put_contents($noMatchImagePath, $noMatchPng) === false) {
        throw new RuntimeException('Could not save local image fixtures');
    }
    $fingerprint = image_fingerprint($matchedPng);
    if (!$fingerprint || strlen((string)($fingerprint['hash'] ?? '')) !== 512
        || count($fingerprint['hist'] ?? []) !== 64) {
        throw new RuntimeException('Could not fingerprint the generated image fixture');
    }

    $rowCount = match ($mode) {
        'comparison' => 401,
        'complete' => 1,
        'scan-limit' => 2001,
    };
    $source = 'visual-ui-fixture-' . $mode;
    $stamp = gmdate('c');
    $colorHistogram = implode(',', $fingerprint['hist']);
    $insert = $pdo->prepare("INSERT INTO offers
        (source,external_id,type,title,brand,category,price,currency,old_price,image,url,merchant,country,demo,img_hash,img_color,updated_at,description,images,specs,video)
        VALUES(?,?,'product',?,'Fixture','electronics',39.99,'USD',NULL,?,?,'Local Visual Fixture','US',0,?,?,?,'','[]','{}','')");
    $pdo->beginTransaction();
    for ($i = 1; $i <= $rowCount; $i++) {
        $suffix = str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        $insert->execute([
            $source,
            (string)$i,
            'Visual fixture product ' . $mode . ' item-' . $suffix,
            'https://cdn.example.com/visual-fixture/' . $mode . '-' . $suffix . '.png',
            'https://example.test/visual-fixture/' . $mode . '/' . $suffix,
            $fingerprint['hash'],
            $colorHistogram,
            $stamp,
        ]);
    }
    $pdo->commit();
    echo "Fixture ready: {$mode}, {$rowCount} local offers.\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
