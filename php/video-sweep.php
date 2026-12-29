<?php
declare(strict_types=1);
/* Light product-video sweep (Pietro 2026-12-21): visit the store's own
   product page for offers without a video, keep only a real direct
   video URL the page itself publishes (og:video / JSON-LD VideoObject
   / <video src> via link_product). The file is never downloaded or
   republished; the offer indexes the store URL and the card/offer
   page show the video icon/player from it.
   Manners: robots.txt honoured per host, one request at a time,
   2s between hits on the same host, small batch, big stores first,
   each offer rechecked at most weekly (detail_checked_at).
   Usage: php video-sweep.php [--limit=40] [--apply]  (dry-run default) */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
require __DIR__ . '/features.php';

$apply = in_array('--apply', $argv ?? [], true);
$limit = 40;
foreach ($argv ?? [] as $a) if (preg_match('/^--limit=(\d+)$/', $a, $m)) $limit = max(1, min(120, (int)$m[1]));

function robots_allows(string $url, array &$cache): bool {
  $parts = parse_url($url);
  $host = strtolower((string)($parts['host'] ?? ''));
  $path = (string)($parts['path'] ?? '/');
  if ($host === '') return false;
  if (!array_key_exists($host, $cache)) {
    $cache[$host] = [];
    $page = safe_fetch('https://' . $host . '/robots.txt', 200000, 8);
    if ($page) {
      $agents = [];
      foreach (preg_split('/\r?\n/', $page['body']) ?: [] as $line) {
        $line = trim(preg_replace('/#.*$/', '', $line));
        if (preg_match('/^user-agent:\s*(.+)$/i', $line, $m)) { $agents = [strtolower(trim($m[1]))]; continue; }
        if (preg_match('/^disallow:\s*(\S*)$/i', $line, $m) && $m[1] !== ''
            && (in_array('*', $agents, true) || in_array('palv.org', $agents, true)))
          $cache[$host][] = $m[1];
      }
    }
  }
  foreach ($cache[$host] as $dis) if (str_starts_with($path, $dis)) return false;
  return true;
}

$rows = db()->query(
  "SELECT * FROM offers WHERE demo=0 AND type='product'
     AND (video IS NULL OR video='')
     AND url LIKE 'https://%'
     AND (detail_checked_at IS NULL OR detail_checked_at < datetime('now','-7 days'))
   ORDER BY updated_at DESC LIMIT 600")->fetchAll();
// Big platforms first, then freshest.
usort($rows, fn($a, $b) =>
  (showcase_big_merchant($b) <=> showcase_big_merchant($a))
  ?: strcmp((string)$b['updated_at'], (string)$a['updated_at']));
$rows = array_slice($rows, 0, $limit);

$robots = []; $lastHit = []; $checked = 0; $found = 0; $skipped = 0;
$upd = db()->prepare("UPDATE offers SET video=?, detail_checked_at=? WHERE id=?");
foreach ($rows as $r) {
  $url = (string)$r['url'];
  // AliExpress video comes from the official affiliate API, never by
  // scraping the affiliate redirect or the storefront.
  if (($r['source'] ?? '') === 'aliexpress') {
    $checked++;
    $before = (string)($r['video'] ?? '');
    try { $fresh = enrich_offer_detail($r); } catch (Throwable $e) { $fresh = $r; }
    if ($before === '' && !empty($fresh['video'])) { $found++; echo 'video id=', (int)$r['id'], ' merchant=', $r['merchant'], PHP_EOL; }
    continue;
  }
  $host0 = strtolower((string)parse_url($url, PHP_URL_HOST));
  if (preg_match('/^(s\.click|click|go|track|redirect|affiliate)\./', $host0)) { $skipped++; continue; }
  if (!robots_allows($url, $robots)) { $skipped++; continue; }
  $host = strtolower((string)parse_url($url, PHP_URL_HOST));
  $wait = 2 - (time() - ($lastHit[$host] ?? 0));
  if ($wait > 0) sleep($wait);
  $lastHit[$host] = time();
  $checked++;
  $src = null;
  try { $src = link_product($url); } catch (Throwable $e) {}
  $video = valid_video_url($src['video'] ?? '');
  if ($video !== '') {
    $found++;
    echo 'video id=', (int)$r['id'], ' merchant=', $r['merchant'], PHP_EOL;
    if ($apply) $upd->execute([$video, gmdate('c'), (int)$r['id']]);
  } elseif ($apply) {
    // Mark checked so the sweep moves on; retry in a week.
    $upd->execute(['', gmdate('c'), (int)$r['id']]);
  }
}
echo "checked=$checked found=$found robots_skipped=$skipped ", $apply ? "APPLIED\n" : "DRY-RUN (pass --apply to write)\n";
