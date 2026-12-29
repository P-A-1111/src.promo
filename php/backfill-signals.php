<?php
declare(strict_types=1);
/* Canonicalise rating/orders/video already stored under alternate
   feed keys into the spec keys the card reads (Product rating /
   Store rating / Recent orders) and a valid https video URL.
   Dry-run by default; nothing is invented, only renamed/normalised
   from values the feed already gave us.
   Usage: php backfill-signals.php [--apply]   (SRC_DB env honoured) */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';

$apply = in_array('--apply', $argv ?? [], true);
$pdo = db();
$rows = $pdo->query("SELECT id,source,merchant,specs,video FROM offers WHERE demo=0");
$stats = [];
$upd = $pdo->prepare("UPDATE offers SET specs=?,video=? WHERE id=?");
foreach ($rows as $r) {
  $specs = json_decode((string)($r['specs'] ?? ''), true);
  if (!is_array($specs)) $specs = [];
  $canonical = canonical_signal_specs($specs);
  $changed = [];
  foreach ($canonical as $k => $v) {
    if (($specs[$k] ?? null) !== $v) { $specs[$k] = $v; $changed[] = $k; }
  }
  $video = valid_video_url($r['video'] ?? '');
  if ($video === '' && !empty($r['video'])) $changed[] = 'video-cleared-invalid';
  elseif ($video !== '' && $video !== (string)$r['video']) $changed[] = 'video-normalised';
  $key = ($r['source'] ?? '?') . '|' . ($r['merchant'] ?? '?');
  $stats[$key] ??= ['total' => 0, 'changed' => 0, 'rating' => 0, 'orders' => 0, 'video' => 0];
  $stats[$key]['total']++;
  if (isset($canonical['Product rating']) || isset($canonical['Store rating'])) $stats[$key]['rating']++;
  if (isset($canonical['Recent orders'])) $stats[$key]['orders']++;
  if ($video !== '') $stats[$key]['video']++;
  if ($changed) {
    $stats[$key]['changed']++;
    if ($apply) $upd->execute([json_encode($specs, JSON_UNESCAPED_UNICODE), $video, (int)$r['id']]);
  }
}
foreach ($stats as $key => $s) {
  echo $key, ' total=', $s['total'], ' rating=', $s['rating'], ' orders=', $s['orders'],
    ' video=', $s['video'], ' would_change=', $s['changed'], PHP_EOL;
}
echo $apply ? "APPLIED\n" : "DRY-RUN (pass --apply to write)\n";
