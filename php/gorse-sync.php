<?php
declare(strict_types=1);
/* CLI-only incremental Gorse item sync. Run from cron on the VPS;
   unchanged catalog rows are skipped through a small state file. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
require __DIR__ . '/features.php';
require __DIR__ . '/recommend.php';

$statePath = getenv('GORSE_SYNC_STATE') ?: '/opt/gorse-palv/sync-state.json';
$state = [];
if (is_file($statePath)) $state = json_decode((string)file_get_contents($statePath), true) ?: [];
$lock = @fopen(palv_cache_dir() . '/palv-gorse-sync.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { echo json_encode(['skipped' => 'already running']) . PHP_EOL; exit(0); }
$rows = db()->query("SELECT id,title,brand,category,merchant,country,updated_at,specs,video,image,price,old_price,currency,type FROM offers WHERE demo=0 AND type='product' AND price IS NOT NULL ORDER BY id");
$batch = []; $done = 0; $skip = 0; $fail = 0;
$flush = function () use (&$batch, &$state, &$done, &$fail, $statePath) {
  if (!$batch) return;
  if (gorse_sync_items($batch)) {
    foreach ($batch as $r) $state[(string)$r['id']] = hash('sha256', implode("\0", ['tags-v3',
      $r['title'] ?? '', $r['category'] ?? '', $r['brand'] ?? '', $r['merchant'] ?? '', $r['country'] ?? '', $r['updated_at'] ?? ''
    ]));
    $done += count($batch);
    palv_atomic_write($statePath, json_encode($state), 0600);
  } else {
    $fail += count($batch);
  }
  $batch = [];
};
foreach ($rows as $r) {
  $hash = hash('sha256', implode("\0", ['tags-v3',
    $r['title'] ?? '', $r['category'] ?? '', $r['brand'] ?? '', $r['merchant'] ?? '', $r['country'] ?? '', $r['updated_at'] ?? ''
  ]));
  if (($state[(string)$r['id']] ?? '') === $hash) { $skip++; continue; }
  $batch[] = $r;
  if (count($batch) >= 500) $flush();
}
$flush();
echo json_encode(['catalog' => $done + $skip + $fail, 'synced' => $done, 'skipped' => $skip, 'failed' => $fail]) . PHP_EOL;
exit($fail ? 1 : 0);
