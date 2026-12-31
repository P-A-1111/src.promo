<?php
declare(strict_types=1);
/* palv promoter program, click side (Pietro 2026-12-23): short links
   palv.org/r/{code}[/{offerId}], 50/50 split of the net
   commission a network confirms and pays palv — never of the product
   price. Attribution cookie only with analytics consent, last click
   wins, 30 days. Payouts are manual in this version: request in
   the panel, Pietro pays outside the system and marks it paid.
   Portal, partner approval, ledger and manual payout live in
   OpenPartner self-hosted at aff.palv.org (Pietro 2026-12-23);
   this file is only the click, attribution and adapter side.
   The adapter posts clicks and network-confirmed conversions to
   OpenPartner by API; amount is always the net commission the
   network confirmed, never the product price, and the program
   there is configured at 50%. Tremendous is out for now. */

function aff_op_request(string $method, string $path, ?array $body): ?array {
  $base = rtrim((string)(getenv('OPENPARTNER_API_URL') ?: ''), '/');
  $key = (string)(getenv('OPENPARTNER_API_KEY') ?: '');
  if ($base === '' || $key === '') return null;
  $ch = curl_init($base . $path);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
  if ($raw === false || $code >= 400) { error_log('openpartner adapter ' . $method . ' ' . $path . ' -> ' . $code); return null; }
  $d = json_decode((string)$raw, true); return is_array($d) ? $d : [];
}
function aff_op_click_id(): string {
  // 26-char Crockford-style id, ULID-shaped for OpenPartner.
  $abc = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'; $s = '';
  foreach (str_split(bin2hex(random_bytes(26)), 2) as $h) $s .= $abc[hexdec($h) % 32];
  return substr($s, 0, 26);
}

function aff_db(): PDO {
  // Separate database file from the catalog: the public aff panel
  // gets write access only here plus read-only catalog, never the
  // whole catalog database. Staff is the only approver.
  static $pdo = null; if ($pdo) return $pdo;
  $path = getenv('AFF_DB') ?: __DIR__ . '/data/aff.sqlite';
  $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec("PRAGMA journal_mode=WAL"); $pdo->exec("PRAGMA busy_timeout=5000");
  aff_tables($pdo);
  return $pdo;
}
function aff_tables(PDO $pdo): void {
  static $done = false; if ($done) return; $done = true;
  $pdo->exec("CREATE TABLE IF NOT EXISTS aff_promoters(id INTEGER PRIMARY KEY,code TEXT UNIQUE NOT NULL,name TEXT NOT NULL,email TEXT UNIQUE NOT NULL,pass_hash TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'pending',country TEXT,channel TEXT,created_at TEXT,approved_at TEXT)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS aff_sessions(token_hash TEXT PRIMARY KEY,promoter_id INTEGER NOT NULL,csrf TEXT NOT NULL,expires_at INTEGER NOT NULL)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS aff_click_agg(promoter_id INTEGER NOT NULL,offer_id INTEGER NOT NULL DEFAULT 0,day TEXT NOT NULL,n INTEGER NOT NULL DEFAULT 0,PRIMARY KEY(promoter_id,offer_id,day))");
  $pdo->exec("CREATE TABLE IF NOT EXISTS aff_ledger(id INTEGER PRIMARY KEY,promoter_id INTEGER NOT NULL,network TEXT,transaction_id TEXT,click_id TEXT,offer_id INTEGER,commission REAL,currency TEXT,share_amount REAL,status TEXT NOT NULL DEFAULT 'pending',is_test INTEGER DEFAULT 0,created_at TEXT,updated_at TEXT,UNIQUE(network,transaction_id))");
  $pdo->exec("CREATE TABLE IF NOT EXISTS aff_payouts(id INTEGER PRIMARY KEY,promoter_id INTEGER NOT NULL,amount REAL NOT NULL,currency TEXT NOT NULL DEFAULT 'USD',method TEXT NOT NULL,fee_percent REAL NOT NULL DEFAULT 0,net_amount REAL NOT NULL,status TEXT NOT NULL DEFAULT 'pending_approval',provider_ref TEXT,external_id TEXT UNIQUE NOT NULL,created_at TEXT,decided_at TEXT,note TEXT)");
}
function aff_min_payout(): float { return 25.0; }
function aff_promoter_by_code(PDO $pdo, string $code): ?array {
  if (!preg_match('/^[a-z0-9][a-z0-9_-]{2,31}$/', $code)) return null;
  $st = $pdo->prepare("SELECT * FROM aff_promoters WHERE code=?"); $st->execute([$code]);
  $r = $st->fetch(); return $r ?: null;
}
/* ---- short link redirect: palv.org/r/{code}[/{offerId}] ---- */
function aff_handle_redirect(PDO $pdo, string $path): void {
  $aff = aff_db();
  if (!preg_match('#^/r/([a-z0-9][a-z0-9_-]{2,31})(?:/(\d+))?$#', $path, $m)) {
    header('Location: https://palv.org/', true, 302); exit;
  }
  $p = aff_promoter_by_code($aff, $m[1]);
  $offerId = isset($m[2]) ? (int)$m[2] : 0;
  $dest = 'https://palv.org/';
  if ($offerId > 0) {
    $st = $pdo->prepare("SELECT id,title FROM offers WHERE id=? AND demo=0"); $st->execute([$offerId]);
    if ($o = $st->fetch()) $dest = 'https://palv.org/offer/' . (int)$o['id'] . '-' . slug((string)$o['title']);
    else $offerId = 0;
  }
  if ($p && $p['status'] === 'approved') {
    // Aggregate click count only: no IP, no UA stored.
    if (api_rate_limit(120, 'affr')) {
      $aff->prepare("INSERT INTO aff_click_agg(promoter_id,offer_id,day,n) VALUES(?,?,date('now'),1) ON CONFLICT(promoter_id,offer_id,day) DO UPDATE SET n=n+1")
        ->execute([(int)$p['id'], $offerId]);
    }
    // Persistent attribution only with analytics consent already given.
    if (function_exists('palv_analytics_consent') && palv_analytics_consent()) {
      if (function_exists('matomo_event') && function_exists('matomo_visitor_id')) {
        matomo_event(matomo_visitor_id(), 'ShortLink', 'click', (string)$p['code'] . ($offerId ? '/' . $offerId : ''), null, [106 => (string)$p['code']]);
      }
      setcookie('palv-ref', (string)$p['code'], [
        'expires' => time() + 30 * 86400, 'path' => '/', 'domain' => '.palv.org',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
      ]);
      // Register the click in OpenPartner under the partner link
      // key (= promoter code) so a later network conversion can be
      // credited by click id. Fail-soft with a short timeout.
      $opClick = aff_op_click_id();
      setcookie('palv-ref-click', $opClick, [
        'expires' => time() + 30 * 86400, 'path' => '/', 'domain' => '.palv.org',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
      ]);
      aff_op_request('POST', '/clicks', [
        'id' => $opClick, 'linkKey' => (string)$p['code'],
        'landingUrl' => $dest, 'ts' => gmdate('Y-m-d\TH:i:s\Z'),
        'subId' => $offerId > 0 ? 'offer:' . $offerId : null,
        'country' => preg_match('/^[A-Z]{2}$/', (string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')) ? $_SERVER['HTTP_CF_IPCOUNTRY'] : null,
      ]);
    }
  }
  header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
  header('Location: ' . $dest, true, 302); exit;
}
/* Promoter attributed to this visitor at /go time, or null. */
function aff_attributed_promoter(PDO $pdo): ?array {
  $code = (string)($_COOKIE['palv-ref'] ?? '');
  if ($code === '') return null;
  if (!(function_exists('palv_analytics_consent') && palv_analytics_consent())) return null;
  $p = aff_promoter_by_code(aff_db(), $code);
  return ($p && $p['status'] === 'approved') ? $p : null;
}
/* ---- ledger sync from the authenticated network postback ---- */
function aff_ledger_sync(PDO $pdo, string $network, string $tid, string $clickId, $offerId, $commission, string $currency, string $status, bool $isTest): void {
  if ($commission === null || !is_numeric($commission)) return;
  $aff = aff_db();
  $promoterId = null;
  if ($clickId !== '') {
    try {
      $st = $pdo->prepare("SELECT promoter_id FROM clicks WHERE click_id=? AND promoter_id IS NOT NULL LIMIT 1");
      $st->execute([$clickId]); $promoterId = $st->fetchColumn() ?: null;
    } catch (Throwable $ex) {}
    if (!$promoterId && preg_match('/^aff(\d+)x/', $clickId, $mm)) $promoterId = (int)$mm[1];
  }
  if (!$promoterId) return;
  $st = $aff->prepare("SELECT status FROM aff_promoters WHERE id=?"); $st->execute([$promoterId]);
  if (!$st->fetchColumn()) return;
  $lstatus = $status === 'approved' ? 'approved' : ($status === 'declined' ? 'cancelled' : 'pending');
  $share = round(((float)$commission) * 0.5, 2);
  $now = gmdate('c');
  // A paid entry is never silently rewritten by a late network update;
  // a cancellation after payout is a manual clawback case for staff.
  $aff->prepare("INSERT INTO aff_ledger(promoter_id,network,transaction_id,click_id,offer_id,commission,currency,share_amount,status,is_test,created_at,updated_at)
    VALUES(?,?,?,?,?,?,?,?,?,?,?,?)
    ON CONFLICT(network,transaction_id) DO UPDATE SET commission=excluded.commission,share_amount=excluded.share_amount,currency=excluded.currency,
      status=CASE WHEN aff_ledger.status='paid' THEN 'paid' ELSE excluded.status END,updated_at=excluded.updated_at")
    ->execute([(int)$promoterId, $network, $tid, $clickId, $offerId, (float)$commission, $currency ?: 'USD', $share, $lstatus, $isTest ? 1 : 0, $now, $now]);
  // Mirror into OpenPartner, the ledger of record: conversion value
  // is the net commission the network confirmed, program pays 50%.
  // Idempotent per network transaction; a decline becomes a refund.
  $opClick = null;
  try {
    $st = $pdo->prepare("SELECT op_click_id FROM clicks WHERE click_id=? AND op_click_id IS NOT NULL ORDER BY rowid DESC LIMIT 1");
    $st->execute([$clickId]); $opClick = $st->fetchColumn() ?: null;
  } catch (Throwable $ex) {}
  if ($opClick && !$isTest) {
    $ext = $network . ':' . $tid;
    if ($status === 'declined') {
      aff_op_request('POST', '/attribution/refunds', [
        'conversionExternalEventId' => $ext, 'externalEventId' => $ext . ':refund',
        'kind' => 'refund', 'reason' => 'network declined ' . $network . ' ' . $tid,
      ]);
    } else {
      aff_op_request('POST', '/attribution/conversions', [
        'clickId' => (string)$opClick, 'type' => 'network_commission',
        'value' => (float)$commission, 'currency' => $currency ?: 'USD',
        'externalEventId' => $ext,
        'metadata' => ['network' => $network, 'palv_click_id' => $clickId, 'offer_id' => $offerId, 'network_status' => $status],
      ]);
    }
  }
}
function aff_balances(PDO $pdo, int $pid): array {
  $pdo = aff_db();
  $out = ['pending' => [], 'approved' => [], 'paid' => [], 'available_usd' => 0.0];
  $st = $pdo->prepare("SELECT status,currency,SUM(share_amount) s FROM aff_ledger WHERE promoter_id=? AND is_test=0 GROUP BY status,currency");
  $st->execute([$pid]);
  foreach ($st as $r) $out[$r['status']][$r['currency']] = round((float)$r['s'], 2);
  $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM aff_payouts WHERE promoter_id=? AND currency='USD' AND status IN ('pending_approval','approved','sent')");
  $st->execute([$pid]);
  $out['available_usd'] = round(($out['approved']['USD'] ?? 0) - (float)$st->fetchColumn(), 2);
  return $out;
}
/* ---- manual payout marking (provider plugs in here later) ---- */
function aff_mark_payout_paid(PDO $pdo, int $payoutId): bool {
  $pdo = aff_db();
  $st=$pdo->prepare("SELECT * FROM aff_payouts WHERE id=? AND status IN ('pending_approval','approved')");
  $st->execute([$payoutId]); $pay=$st->fetch(); if(!$pay) return false;
  $remaining=(float)$pay['amount'];
  $st=$pdo->prepare("SELECT id,share_amount FROM aff_ledger WHERE promoter_id=? AND is_test=0 AND status='approved' AND currency=? ORDER BY id");
  $st->execute([(int)$pay['promoter_id'],$pay['currency']]);
  foreach($st->fetchAll() as $row){
    if($remaining<=0.004) break;
    if((float)$row['share_amount']<=$remaining+0.004){
      $pdo->prepare("UPDATE aff_ledger SET status='paid',updated_at=? WHERE id=?")->execute([gmdate('c'),(int)$row['id']]);
      $remaining-=(float)$row['share_amount'];
    }
  }
  $pdo->prepare("UPDATE aff_payouts SET status='paid',decided_at=? WHERE id=?")->execute([gmdate('c'),$payoutId]);
  return true;
}

/* ---- product search for promoters: aff.palv.org/produtos ----
   Any catalog product can be promoted: the link is always
   https://palv.org/r/{code}/{offerId}, which lands on the offer page
   with 30-day consented attribution. Served by palv PHP behind the
   aff vhost (Angie location = /produtos), outside the OpenPartner
   portal so no fork of the portal is needed. */
function aff_product_search_page(PDO $pdo): void {
  header('Content-Type: text/html; charset=utf-8');
  header('Cache-Control: no-store');
  header('X-Robots-Tag: noindex, nofollow');
  $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
  $code = strtolower(trim((string)($_GET['code'] ?? '')));
  if (!preg_match('/^[a-z0-9][a-z0-9_-]{2,31}$/', $code)) $code = '';
  $promoter = $code !== '' ? aff_promoter_by_code(aff_db(), $code) : null;
  $approved = $promoter && $promoter['status'] === 'approved';
  $offers = [];
  if ($q !== '' && api_rate_limit(60, 'affprod')) {
    $res = function_exists('search_offers') ? search_offers(['q' => $q, 'limit' => 24, 'type' => 'product', '_no_realtime' => 1]) : search_offers_sqlite(['q' => $q, 'limit' => 24, 'type' => 'product']);
    $offers = $res['offers'] ?? [];
  }
  if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['query' => $q, 'code' => $code ?: null,
      'promoter_approved' => (bool)$approved,
      'offers' => array_map(fn($o) => [
        'id' => (int)$o['id'], 'title' => $o['title'], 'merchant' => $o['merchant'],
        'price' => $o['price'], 'currency' => $o['currency'],
        'link' => $code !== '' ? 'https://palv.org/r/' . $code . '/' . (int)$o['id'] : null,
        'offer_url' => 'https://palv.org/offer/' . (int)$o['id'] . '-' . slug((string)$o['title']),
      ], $offers)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return;
  }
  $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<meta name="robots" content="noindex,nofollow">'
    . '<title>Buscar produto para divulgar — palv parceiros</title>'
    . '<style>body{margin:0;background:#0b0714;color:#f4f0ff;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}'
    . 'main{max-width:880px;margin:0 auto;padding:28px 18px 48px}h1{font-size:26px;margin:8px 0}'
    . 'p{color:#c9bfe8;line-height:1.55}form{display:grid;grid-template-columns:1fr 180px auto;gap:8px;margin:18px 0}'
    . '@media(max-width:640px){form{grid-template-columns:1fr}}input{background:#17102a;border:1px solid #3b2a63;color:#fff;'
    . 'border-radius:12px;padding:13px 14px;font-size:16px}button{background:#7c3aed;color:#fff;border:0;border-radius:12px;'
    . 'padding:13px 20px;font-weight:700;cursor:pointer}.card{background:#17102a;border:1px solid #3b2a63;border-radius:16px;'
    . 'padding:16px;margin:12px 0;display:grid;grid-template-columns:84px 1fr;gap:14px}.card img{width:84px;height:84px;'
    . 'object-fit:cover;border-radius:12px;background:#241743}.price{font-weight:800}.muted{color:#9d8fc7;font-size:14px}'
    . '.link{word-break:break-all;background:#0b0714;border:1px solid #3b2a63;border-radius:10px;padding:10px;margin-top:8px}'
    . '.warn{background:#3a2a10;border:1px solid #8a6d2f;border-radius:12px;padding:12px 14px;color:#ffe1a8}'
    . 'a{color:#c4b5fd}</style></head><body><main>'
    . '<p><a href="https://aff.palv.org/">← Voltar ao portal do parceiro</a></p>'
    . '<h1>Buscar produto para divulgar</h1>'
    . '<p>Qualquer produto do catálogo palv pode ser divulgado. Informe seu código de promotor, '
    . 'busque o produto e copie o link: ele abre a página da oferta e a atribuição vale por 30 dias '
    . '(só com consentimento de analytics do visitante). Você recebe 50% da comissão líquida que a rede confirmar.</p>'
    . '<form method="get" action="/produtos">'
    . '<input name="q" value="' . $h($q) . '" placeholder="Produto, marca ou modelo (ex.: laptop, fone bluetooth)" autocomplete="off">'
    . '<input name="code" value="' . $h($code) . '" placeholder="Seu código" autocomplete="off">'
    . '<button type="submit">Buscar</button></form>';
  if ($code !== '' && !$approved) {
    echo '<div class="warn">Código <strong>' . $h($code) . '</strong> não está aprovado agora'
      . ($promoter ? ' (status: ' . $h($promoter['status']) . ')' : ' (não encontrado)')
      . '. O link só atribui comissão para promotor aprovado no portal.</div>';
  }
  if ($q !== '' && !$offers) echo '<p>Nenhum produto relevante para “' . $h($q) . '”. Tente marca/modelo ou termo em inglês.</p>';
  foreach ($offers as $o) {
    $link = $code !== '' ? 'https://palv.org/r/' . $code . '/' . (int)$o['id'] : '';
    echo '<div class="card">'
      . (!empty($o['image']) ? '<img src="' . $h($o['image']) . '" alt="" loading="lazy">' : '<div></div>')
      . '<div><strong>' . $h($o['title']) . '</strong>'
      . '<div class="muted">' . $h($o['merchant']) . ' · <span class="price">'
      . $h(number_format((float)$o['price'], 2, ',', '.')) . ' ' . $h($o['currency']) . '</span></div>'
      . ($link !== ''
          ? '<div class="link">' . $h($link) . '</div>'
            . '<button type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(\'' . $h($link) . '\');this.textContent=\'Copiado\'">Copiar meu link</button>'
          : '<p class="muted">Informe seu código acima para gerar o link deste produto.</p>')
      . '</div></div>';
  }
  echo '<script>try{var c=new URLSearchParams(location.search).get("code");'
    . 'if(c)localStorage.setItem("palv-aff-code",c);'
    . 'else{var s=localStorage.getItem("palv-aff-code");'
    . 'if(s)document.querySelector("input[name=code]").value=s;}}catch(e){}</script>'
    . '</main></body></html>';
}
