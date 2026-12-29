<?php
// LibreTranslate self-hosted (VPS, internal bridge). The page never waits
// for a translation: it reads the SQLite cache, queues what is missing, and
// the offline worker (--translate in import.php, cron) translates in batches
// with 1 worker.
function palv_langs(): array { return ['en','pt','es','fr','de','it','ja','ko','zh','ar','hi','ru','tr','nl','pl']; }
function request_lang(): string {
  $l = strtolower(substr(preg_replace('/[^A-Za-z]/', '', (string)($_GET['lang'] ?? '')), 0, 2));
  return in_array($l, palv_langs(), true) ? $l : 'en';
}
function ensure_translation_cache(): void {
  static $done = false; if ($done) return; $done = true;
  try {
    db()->exec("CREATE TABLE IF NOT EXISTS translation_cache(source_hash TEXT NOT NULL,source_lang TEXT NOT NULL DEFAULT 'en',target_lang TEXT NOT NULL,source_text TEXT NOT NULL,translated_text TEXT,status TEXT NOT NULL DEFAULT 'pending',priority INTEGER NOT NULL DEFAULT 0,attempts INTEGER NOT NULL DEFAULT 0,updated_at TEXT,PRIMARY KEY(source_hash,target_lang))");
    db()->exec("CREATE INDEX IF NOT EXISTS translation_cache_queue ON translation_cache(status,priority DESC,updated_at)");
    db()->exec("CREATE INDEX IF NOT EXISTS translation_cache_worker ON translation_cache(status,attempts,priority DESC,updated_at,target_lang)");
  } catch (Throwable $e) {}
}
function translation_enqueue(string $text, string $target, int $priority = 0): void {
  $text = trim($text);
  if ($text === '' || $target === 'en' || !in_array($target, palv_langs(), true) || mb_strlen($text) > 1800) return;
  static $perRequest = 0;
  if (php_sapi_name() !== 'cli' && ++$perRequest > 20) return;
  ensure_translation_cache();
  // Serving path: one cheap insert-or-ignore, no COUNT(*) over a
  // 60k-row queue and no write when the row already exists. The
  // offline worker owns queue size; priority bumps are CLI-only.
  try {
    if (php_sapi_name() === 'cli') {
      db()->prepare("INSERT INTO translation_cache(source_hash,source_lang,target_lang,source_text,status,priority,updated_at) VALUES(?,'en',?,?,'pending',?,?) ON CONFLICT(source_hash,target_lang) DO UPDATE SET priority=MAX(priority,excluded.priority)")
        ->execute([hash('sha256', $text), $target, $text, $priority, gmdate('c')]);
    } else {
      db()->prepare("INSERT OR IGNORE INTO translation_cache(source_hash,source_lang,target_lang,source_text,status,priority,updated_at) VALUES(?,'en',?,?,'pending',?,?)")
        ->execute([hash('sha256', $text), $target, $text, $priority, gmdate('c')]);
    }
  } catch (Throwable $e) {}
}
// Cache-first: returns the ready translation or the original (and queues it).
function translate_cached(?string $text, ?string $target = null, int $priority = 0): string {
  $text = trim((string)$text);
  $target = $target ?: request_lang();
  if ($text === '' || $target === 'en' || !in_array($target, palv_langs(), true)) return $text;
  static $memo = [];
  $key = $target . '|' . hash('sha256', $text);
  if (isset($memo[$key])) return $memo[$key];
  ensure_translation_cache();
  $out = $text;
  try {
    $st = db()->prepare("SELECT translated_text FROM translation_cache WHERE source_hash=? AND target_lang=? AND status='done'");
    $st->execute([hash('sha256', $text), $target]);
    $hit = $st->fetchColumn();
    if (is_string($hit) && trim($hit) !== '') $out = $hit;
    else translation_enqueue($text, $target, $priority);
  } catch (Throwable $e) {}
  return $memo[$key] = $out;
}
function translate_query_cached(string $q, string $lang): string {
  $q=trim(preg_replace('/[\x00-\x1f\x7f]/u',' ',$q));
  if($q===''||$lang==='en'||mb_strlen($q)>120||!in_array($lang,array_merge(palv_langs(),['auto']),true))return $q;
  ensure_translation_cache();
  try{ $st=db()->prepare("SELECT translated_text FROM translation_cache WHERE source_hash=? AND source_lang=? AND target_lang='en' AND status='done'");
    $st->execute([hash('sha256',$q),$lang]); $hit=$st->fetchColumn();
    if(is_string($hit)&&trim($hit)!=='')return $hit;
    $pending=(int)db()->query("SELECT COUNT(*) FROM translation_cache WHERE status='pending'")->fetchColumn();
    if($pending<=30000)db()->prepare("INSERT INTO translation_cache(source_hash,source_lang,target_lang,source_text,status,priority,updated_at) VALUES(?,?,'en',?,'pending',30,?) ON CONFLICT(source_hash,target_lang) DO UPDATE SET priority=MAX(priority,30)")
      ->execute([hash('sha256',$q),$lang,$q,gmdate('c')]);
  }catch(Throwable $e){}
  return $q;
}
function libretranslate_batch(array $texts, string $target, string $source='en'): ?array {
  $base = rtrim((string)(getenv('LIBRETRANSLATE_URL') ?: 'http://172.17.0.1:5001'), '/');
  $map = fn($c) => $c === 'zh' ? 'zh-Hans' : $c;
  $payload = json_encode(['q' => array_values($texts), 'source' => $map($source), 'target' => $map($target), 'format' => 'text'], JSON_UNESCAPED_UNICODE);
  $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $payload, 'timeout' => 180, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0]]);
  $body = @file_get_contents($base . '/translate', false, $ctx, 0, 4194304);
  if ($body === false) return null;
  $j = json_decode($body, true);
  $out = $j['translatedText'] ?? null;
  if (is_string($out)) $out = [$out];
  return is_array($out) && count($out) === count($texts) ? array_values($out) : null;
}
// A batch that fails (e.g. the worker restarting from memory pressure while
// loading a new model) is split until the item is isolated, instead of
// burning 16/32 items and adding an attempt to all of them.
function libretranslate_batch_retry(array $texts, string $target, string $source='en'): array {
  $out = libretranslate_batch($texts, $target, $source);
  if ($out !== null) return $out;
  if (count($texts) <= 1) return [null];
  usleep(500000);
  $half = intdiv(count($texts), 2);
  return array_merge(
    libretranslate_batch_retry(array_slice($texts, 0, $half), $target, $source),
    libretranslate_batch_retry(array_slice($texts, $half), $target, $source)
  );
}
// Offline worker: translates the queue in batches by language. Lock so cron runs do not pile up.
function translate_queue(int $limit = 256): array {
  $limit = max(1, min(1000, $limit));
  ensure_translation_cache();
  $lock = @fopen(palv_cache_dir() . '/palv-translate.lock', 'c');
  if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) return ['translate', 'skipped (worker running)', 0];
  $pdo = db();
  // Rotation by language group: loading all 14 models in the same
  // round took the worker to 2.37 GiB. One group at a time keeps few
  // models resident and still serves every language over the cycle.
  $groups = [['de','fr','ru','tr'],['pt','es','it','nl'],['ja','ko','zh','ar'],['hi','pl','en']];
  $stateFile = palv_cache_dir() . '/palv-translate-group.txt';
  $groupIdx = is_file($stateFile) ? ((int)file_get_contents($stateFile) % count($groups)) : 0;
  $group = $groups[$groupIdx];
  @file_put_contents($stateFile, (string)(($groupIdx + 1) % count($groups)));
  $marks = implode(',', array_fill(0, count($group), '?'));
  $st = $pdo->prepare("SELECT source_hash,source_lang,target_lang,source_text FROM translation_cache WHERE status='pending' AND attempts<5 AND target_lang IN ($marks) ORDER BY priority DESC,length(source_text) ASC,updated_at ASC,target_lang ASC LIMIT ?");
  foreach ($group as $i => $g) $st->bindValue($i + 1, $g);
  $st->bindValue(count($group) + 1, max(1, $limit), PDO::PARAM_INT); $st->execute();
  $rows = $st->fetchAll();
  if (count($rows) < $limit) {
    $seen = [];
    foreach ($rows as $r) $seen[$r['source_hash'] . '|' . $r['target_lang']] = true;
    $st2 = $pdo->prepare("SELECT source_hash,source_lang,target_lang,source_text FROM translation_cache WHERE status='pending' AND attempts<5 ORDER BY priority DESC,length(source_text) ASC,updated_at ASC,target_lang ASC LIMIT ?");
    $st2->bindValue(1, $limit * 2, PDO::PARAM_INT); $st2->execute();
    foreach ($st2->fetchAll() as $r) {
      if (count($rows) >= $limit) break;
      if (!isset($seen[$r['source_hash'] . '|' . $r['target_lang']])) $rows[] = $r;
    }
  }
  $byLang = [];
  foreach ($rows as $r) $byLang[$r['source_lang'].'>'.$r['target_lang']][] = $r;
  $done = 0; $failed = 0;
  $updDone = $pdo->prepare("UPDATE translation_cache SET translated_text=?,status='done',attempts=attempts+1,updated_at=? WHERE source_hash=? AND target_lang=?");
  $updFail = $pdo->prepare("UPDATE translation_cache SET attempts=attempts+1,updated_at=? WHERE source_hash=? AND target_lang=?");
  foreach ($byLang as $pair => $items) { [$srcLang,$lang]=explode('>',$pair);
    // Full LibreTranslate batch (32), but with a character cap so
    // long text does not turn into a memory spike in the worker.
    $chunks = []; $chunk = []; $chars = 0;
    foreach ($items as $r) {
      $len = mb_strlen((string)$r['source_text']);
      if ($chunk && (count($chunk) >= 32 || $chars + $len > 6000)) { $chunks[] = $chunk; $chunk = []; $chars = 0; }
      $chunk[] = $r; $chars += $len;
    }
    if ($chunk) $chunks[] = $chunk;
    foreach ($chunks as $chunk) {
      $texts = array_map(fn($r) => $r['source_text'], $chunk);
      $out = libretranslate_batch_retry($texts, $lang, $srcLang);
      $pdo->beginTransaction();
      foreach ($chunk as $i => $r) {
        if (isset($out[$i]) && trim((string)$out[$i]) !== '') {
          $updDone->execute([trim((string)$out[$i]), gmdate('c'), $r['source_hash'], $lang]);
          $done++;
        } else {
          $updFail->execute([gmdate('c'), $r['source_hash'], $lang]);
          $failed++;
        }
      }
      $pdo->commit();
    }
  }
  if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
  $pending = (int)$pdo->query("SELECT COUNT(*) FROM translation_cache WHERE status='pending'")->fetchColumn();
  return ['translate', "done=$done failed=$failed pending=$pending", $done];
}
// Seeds the queue with titles/categories from the visible catalog (hot/recent),
// in every language, so the first visit already hits the cache.
function translate_seed(int $offers = 300): array {
  ensure_translation_cache();
  $rows = db()->query("SELECT title,short_title,category FROM offers WHERE demo=0 AND type='product' AND price IS NOT NULL ORDER BY updated_at DESC LIMIT " . max(1, min(2000, $offers)))->fetchAll();
  $n = 0;
  foreach ($rows as $r) {
    $title = trim((string)($r['short_title'] ?: $r['title']));
    foreach (palv_langs() as $lang) {
      if ($lang === 'en') continue;
      translation_enqueue($title, $lang, 10);
      if (!empty($r['category'])) translation_enqueue((string)$r['category'], $lang, 5);
      $n++;
    }
  }
  return ['translate-seed', 'queued', $n];
}

/* Live query translation for search: cache first, then the local
   LibreTranslate with a short timeout, result cached as done.
   Failure keeps the original query (synonyms still apply). */
function translate_query_live(string $q, string $lang = ''): string {
  $q = trim($q);
  if ($q === '' || mb_strlen($q) > 120) return $q;
  $lang = $lang !== '' ? $lang : (function_exists('request_lang') ? request_lang() : 'en');
  // A query that is already an English product word must never be
  // "translated" from the page language: pt laptop -> "home" was
  // cached and sent laptop searches to home goods (stage 2).
  $englishWords = ['laptop','notebook','smartphone','phone','headphones','earbuds','smartwatch','tablet','monitor','keyboard','mouse','camera','drone','speaker','console','controller','charger','cable','shoes','sneakers','backpack','watch','perfume','skincare','bicycle','scooter','vacuum','air fryer','coffee maker','hair dryer','sunglasses','jacket','dress','sofa','desk','chair','lamp','toy','game','gaming','wireless','bluetooth','usb','led','tv','fridge','washing machine'];
  if (in_array(strtolower($q), $englishWords, true)) return $q;
  if (!in_array($lang, palv_langs(), true)) $lang = 'en';
  // Plain ASCII English (brand/model) never waits on translation.
  if ($lang === 'en' && !preg_match('/[^\x00-\x7F]/', $q)
      && !preg_match('/\b(pneu|celular|relogio|aspirador|tenis|oculos|mochila|cadeira|geladeira|fogao|panela|vestido|camisa|calca|sapato|maquiagem|brinquedo|bicicleta|carro|capacete|computador|teclado|carregador|bateria|lampada|ventilador|chuveiro|torneira|ferramenta|furadeira|garrafa|toalha|travesseiro|escova|secador|barbeador|janela|porta|neumatico|llanta|reifen|zapatos|chaussures|schuhe|scarpe|jouet|spielzeug|fahrrad|coche|voiture|ordenador|clavier|tastatur|pantalla|ecran|bildschirm|cargador|chargeur|montre|uhr|botella|bouteille|almohada|oreiller)\b/i', $q)) return $q;
  // Known product word in any language: synonyms expand it to the
  // English catalog term (pneu/reifen/llanta -> tire). Translating
  // first can pick the wrong sense (reifen -> mature), so skip it.
  if (function_exists('search_tokens')) {
    $words = array_filter(preg_split('/[^a-z0-9]+/i', strtolower(iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$q) ?: $q)) ?: [], fn($w) => strlen($w) >= 3);
    if (count(search_tokens($q)) > count($words)) return $q;
  }
  $cached = translate_query_cached($q, $lang === 'en' ? 'auto' : $lang);
  if ($cached !== $q) return $cached;
  $base = rtrim((string)(getenv('LIBRETRANSLATE_URL') ?: 'http://172.17.0.1:5001'), '/');
  $src = $lang === 'en' ? 'auto' : ($lang === 'zh' ? 'zh-Hans' : $lang);
  $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 2.5,
    'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0,
    'content' => json_encode(['q' => $q, 'source' => $src, 'target' => 'en', 'format' => 'text'], JSON_UNESCAPED_UNICODE)]]);
  $body = @file_get_contents($base . '/translate', false, $ctx, 0, 262144);
  $j = $body ? json_decode($body, true) : null;
  $text = trim((string)($j['translatedText'] ?? ''));
  if ($text === '' || strcasecmp($text, $q) === 0) return $q;
  try {
    ensure_translation_cache();
    db()->prepare("INSERT INTO translation_cache(source_hash,source_lang,target_lang,source_text,translated_text,status,priority,updated_at) VALUES(?,?,'en',?,?,'done',30,?) ON CONFLICT(source_hash,target_lang) DO UPDATE SET translated_text=excluded.translated_text,status='done'")
      ->execute([hash('sha256', $q), $lang === 'en' ? 'auto' : $lang, $q, $text, gmdate('c')]);
  } catch (Throwable $e) {}
  return $text;
}
