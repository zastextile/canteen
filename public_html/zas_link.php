<?php
// ============================================================================
//  ZAS link — the canteen's side of the invoice.thqlinen.com integration
// ============================================================================
//  Two secrets, each written into config.php on BOTH servers and never into a
//  page, into JavaScript, into git or into a chat message:
//
//    ZAS_CARD_KEY     the canteen SENDS this to ZAS on every card check.
//    ZAS_CHARGES_KEY  ZAS SENDS this to zas.php once a week; the canteen
//                     CHECKS it with hash_equals and answers 403 otherwise.
//
//  Neither app reads the other's database. Card numbers never reach this file:
//  the kiosk hashes the digits in the browser and sends only the 64-character
//  fingerprint, which is all ZAS wants.
// ============================================================================

require_once __DIR__ . '/lib.php';

// Rs 1,000 a week. Used only while ZAS has not started sending weekly_limit —
// their brief says to assume this until that update lands.
if (!defined('ZAS_DEFAULT_WEEKLY_LIMIT')) define('ZAS_DEFAULT_WEEKLY_LIMIT', 100000); // paisa

// ---------------------------------------------------------------------------
//  Money. ZAS speaks whole paisa in a BIGINT; the canteen's own columns are
//  DECIMAL(10,2) rupees and are left exactly as they are. Everything crossing
//  the link is converted here, and every limit comparison is done in integer
//  paisa, so no float rounding can ever creep into the money.
// ---------------------------------------------------------------------------
function zas_paisa($rupees): int { return (int)round((float)$rupees * 100); }
function zas_rupees(int $paisa): float { return $paisa / 100; }

// ---------------------------------------------------------------------------
//  The pay week: Friday 00:00 to Thursday 23:59:59. Returns the Friday that
//  starts the week containing $when, which is what orders.week_from holds.
//    date('N'): Mon=1 … Fri=5 … Sun=7, so Friday is 0 days back, Saturday 1,
//    Sunday 2, Monday 3 … Thursday 6.
// ---------------------------------------------------------------------------
function zas_week_from(?string $when = null): string {
  $t = $when === null ? time() : strtotime($when);
  $back = ((int)date('N', $t) + 2) % 7;
  return date('Y-m-d', strtotime("-$back days", $t));
}

// ---------------------------------------------------------------------------
//  What this employee has already spent in this pay week, in paisa.
//  Orders that are not cancelled, minus refunds raised against those orders.
//  A refund is matched to the week of the ORDER it reverses, not the week it
//  was raised in, so refunding Monday's cold tea on Saturday frees up Monday's
//  limit rather than next week's.
// ---------------------------------------------------------------------------
function zas_spent_paisa(PDO $d, int $emp, string $week): int {
  $st = $d->prepare("SELECT COALESCE(SUM(total),0) FROM orders
                     WHERE zas_emp_id = ? AND week_from = ? AND status <> 'Cancelled'");
  $st->execute([$emp, $week]);
  $spent = zas_paisa($st->fetchColumn());

  $st = $d->prepare("SELECT COALESCE(SUM(r.amount),0) FROM order_refunds r
                     JOIN orders o ON o.id = r.order_id
                     WHERE r.zas_emp_id = ? AND o.week_from = ?");
  $st->execute([$emp, $week]);
  return $spent - zas_paisa($st->fetchColumn());
}

// ---------------------------------------------------------------------------
//  Ask ZAS about one card. Called from the canteen SERVER on every tap, never
//  from the kiosk browser — the browser must never hold the link key.
//
//  Returns ['http' => int, 'body' => array|null, 'net' => string|null].
//  'net' is set only when the request never got an answer (timeout, DNS,
//  TLS, refused connection); per golden rule 12 that means no sale.
// ---------------------------------------------------------------------------
// ---------------------------------------------------------------------------
//  WORKER FACES
//
//  ZAS keeps every worker's photo in private storage and hands it out only to
//  a signed-in gatekeeper or HOD, one audit line per view. The canteen's link
//  key opens the card check and nothing else, so the canteen cannot reach a
//  photo on its own: ZAS has to offer a route that takes the SAME link key.
//  When it does, point ZAS_PHOTO_URL at it and everything below starts
//  working. Until then nothing here does any harm — zas_photo_fetch() returns
//  nothing, the counter shows initials, and no call is ever made.
//
//  The contract this is written against:
//
//      POST <ZAS_PHOTO_URL>        X-Link-Key: <the card key>
//      {"employee_ids":[12,34,56]}
//      -> {"ok":true,"photos":{"12":"data:image/webp;base64,…", "34":null}}
//
//  A face is fetched ONCE and then lives on this server's disk, so a tap never
//  waits for ZAS twice for the same person. null means "no photo on file" and
//  is remembered too, so we do not ask again and again for somebody who has
//  none.
// ---------------------------------------------------------------------------

// How many faces one request asks ZAS for, and how long it will wait. Small
// and short on purpose: the request holds a PHP worker while ZAS answers, and
// serving a customer must never queue behind a picture. Ten at a time still
// brings in a few hundred workers inside an hour.
const ZAS_FACE_BATCH   = 10;
const ZAS_FACE_TIMEOUT = 8;

/**
 * Where the faces are kept. Three things matter, in this order:
 *
 *   1. OUTSIDE public_html, so the album cannot be walked by guessing employee
 *      ids. Every candidate below is outside it.
 *   2. Somewhere that lasts. The system temp folder is emptied on a reboot and
 *      by the usual housekeeping, which would quietly undo "fetched once" and
 *      start the downloads again, so it is the last resort and not the first.
 *   3. Somewhere the web server can write, since the counter fetches a face
 *      the first time an unknown worker taps. That rules out a folder only the
 *      SSH user owns, so each candidate is actually tested, not assumed.
 *
 * Put ZAS_FACE_DIR in config.php to override all of this.
 *
 * @param list<string> $tried filled in with what was tried and why it was not
 *                            used, for warmfaces.php to show when asked
 */
function zas_face_dir(array &$tried = []): string {
  static $dir = null, $log = [];
  if ($dir !== null) { $tried = $log; return $dir; }

  $app  = dirname(__DIR__);                       // the app folder, above public_html
  $list = [];
  if (defined('ZAS_FACE_DIR') && ZAS_FACE_DIR !== '') $list[] = ZAS_FACE_DIR;
  $list[] = $app . '/empcache';                   // beside public_html — the one we want
  $list[] = $app . '/private_html/empcache';      // Cloudways keeps this off the web
  $list[] = $app . '/tmp/empcache';               // the app's own tmp, not the system one
  $list[] = sys_get_temp_dir() . '/zas_empcache'; // last resort: lasts only until a reboot

  foreach ($list as $c) {
    if (file_exists($c) && !is_dir($c)) { $log[] = "$c — something with that name is not a folder"; continue; }
    if (!is_dir($c) && !@mkdir($c, 0770, true) && !is_dir($c)) {
      $log[] = "$c — could not create it (the folder above is not writable)";
      continue;
    }
    if (!is_writable($c)) { $log[] = "$c — exists, but cannot be written to"; continue; }
    @chmod($c, 0770);                             // nobody outside this app, even on /tmp
    $log[] = "$c — USING THIS ONE";
    $tried = $log;
    return $dir = $c;
  }
  // Nothing was writable. Return the last candidate so the caller fails in one
  // clear place rather than on a null.
  $log[] = 'nothing was writable — faces cannot be stored';
  $tried = $log;
  return $dir = end($list);
}

/** The file a worker's face is kept in. '.none' marks somebody with no photo. */
function zas_face_path(int $empId, bool $none = false): string {
  return zas_face_dir() . '/' . $empId . ($none ? '.none' : '.img');
}

/** Is this face already on disk? 'img' = yes, 'none' = known to have none,
 *  '' = never asked. A .none older than a week is treated as never asked, so
 *  a photo added in ZAS later does turn up. */
function zas_face_state(int $empId): string {
  if (is_file(zas_face_path($empId))) return 'img';
  $n = zas_face_path($empId, true);
  if (is_file($n) && (time() - (int)@filemtime($n)) < 604800) return 'none';
  return '';
}

/**
 * Ask ZAS for faces we do not have yet and write them to disk.
 * Never throws and never blocks for long: if ZAS is slow or the route is not
 * there, the counter simply shows initials.
 * @param list<int> $ids
 * @return array{asked:int,saved:int,none:int,error:?string}
 */
function zas_face_fetch(array $ids): array {
  $want = [];
  foreach ($ids as $id) {
    $id = (int)$id;
    if ($id > 0 && zas_face_state($id) === '') $want[$id] = true;
  }
  $want = array_keys($want);
  if (!$want) return ['asked' => 0, 'saved' => 0, 'none' => 0, 'error' => null];

  if (!defined('ZAS_PHOTO_URL') || ZAS_PHOTO_URL === '' || !defined('ZAS_CARD_KEY') || ZAS_CARD_KEY === '') {
    return ['asked' => 0, 'saved' => 0, 'none' => 0, 'error' => 'not_configured'];
  }

  $payload = json_encode(['employee_ids' => array_slice($want, 0, ZAS_FACE_BATCH)]);
  $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-Link-Key: ' . ZAS_CARD_KEY];
  $raw = null; $code = 0;

  if (function_exists('curl_init')) {
    $ch = curl_init(ZAS_PHOTO_URL);
    curl_setopt_array($ch, [
      CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers,
      CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
      CURLOPT_TIMEOUT => ZAS_FACE_TIMEOUT,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
  } else {
    $ctx = stream_context_create(['http' => [
      'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload,
      'timeout' => ZAS_FACE_TIMEOUT, 'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents(ZAS_PHOTO_URL, false, $ctx);
    foreach ($http_response_header ?? [] as $h)
      if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
  }

  if ($raw === false || $code !== 200) {
    error_log('ZAS faces: HTTP ' . $code);
    return ['asked' => count($want), 'saved' => 0, 'none' => 0, 'error' => 'http_' . $code];
  }
  $j = json_decode((string)$raw, true);
  if (!is_array($j) || empty($j['ok']) || !isset($j['photos']) || !is_array($j['photos'])) {
    return ['asked' => count($want), 'saved' => 0, 'none' => 0, 'error' => 'bad_reply'];
  }

  $saved = 0; $none = 0;
  foreach ($j['photos'] as $id => $data) {
    $id = (int)$id;
    if ($id < 1) continue;
    $bytes = is_string($data) ? zas_face_decode($data) : null;
    if ($bytes === null) { @touch(zas_face_path($id, true)); $none++; continue; }
    // Written beside and renamed, so a half-written file is never served.
    $tmp = zas_face_path($id) . '.part';
    if (@file_put_contents($tmp, $bytes) !== false && @rename($tmp, zas_face_path($id))) {
      // A worker's photograph: readable by this app, by nobody else on the
      // server. Without this they land at 0644 and anyone with a login could
      // read them, which matters most in the shared temp folder.
      @chmod(zas_face_path($id), 0640);
      @unlink(zas_face_path($id, true));
      $saved++;
    } else {
      @unlink($tmp);
    }
  }
  // Anyone ZAS said nothing at all about has no photo.
  foreach ($want as $id) if (zas_face_state($id) === '') { @touch(zas_face_path($id, true)); $none++; }

  return ['asked' => count($want), 'saved' => $saved, 'none' => $none, 'error' => null];
}

/** A data: URL from ZAS turned back into bytes. Images only, and nothing
 *  bigger than 2 MB — a face is a few kilobytes, so anything larger is wrong. */
function zas_face_decode(string $data): ?string {
  if (!preg_match('#^data:image/(webp|jpeg|jpg|png);base64,#i', $data, $m)) return null;
  $b = base64_decode(substr($data, strlen($m[0])), true);
  if ($b === false || strlen($b) < 64 || strlen($b) > 2097152) return null;
  if (function_exists('getimagesizefromstring') && @getimagesizefromstring($b) === false) return null;
  return $b;
}

function zas_card_check(string $fp): array {
  if (!defined('ZAS_CARD_URL') || !defined('ZAS_CARD_KEY') || ZAS_CARD_KEY === '') {
    error_log('ZAS link: ZAS_CARD_URL / ZAS_CARD_KEY missing from config.php');
    return ['http' => 0, 'body' => null, 'net' => 'The card link is not configured on this server'];
  }
  $payload = json_encode(['card' => $fp]);
  $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-Link-Key: ' . ZAS_CARD_KEY];

  $raw = null; $code = 0; $net = null;
  if (function_exists('curl_init')) {
    $ch = curl_init(ZAS_CARD_URL);
    curl_setopt_array($ch, [
      CURLOPT_POST           => true,
      CURLOPT_POSTFIELDS     => $payload,
      CURLOPT_HTTPHEADER     => $headers,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 3,
      CURLOPT_TIMEOUT        => 5,    // golden rule: 5 seconds, then no sale
    ]);
    $raw = curl_exec($ch);
    if ($raw === false) $net = curl_error($ch) ?: 'could not reach ZAS';
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
  } else {
    // No curl on this PHP build — same request through the stream wrapper.
    $ctx = stream_context_create(['http' => [
      'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload,
      'timeout' => 5, 'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents(ZAS_CARD_URL, false, $ctx);
    if ($raw === false) $net = 'could not reach ZAS';
    foreach ($http_response_header ?? [] as $h)
      if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
  }

  if ($net !== null) {
    error_log('ZAS card check failed: ' . $net);              // never the fingerprint, never the card
    return ['http' => 0, 'body' => null, 'net' => $net];
  }
  $body = json_decode((string)$raw, true);
  return ['http' => $code, 'body' => is_array($body) ? $body : null, 'net' => null];
}

// ---------------------------------------------------------------------------
//  THE SAVED COPY OF THE WORKERS (owner, 30 Dec 2026: a tap must open at once)
//
//  Asking ZAS takes a second or more, every tap. So the last answer for each
//  card is kept here and a known card opens from it immediately, while ZAS is
//  asked in the background. The saved copy only ever OPENS the screen. It never
//  sells anything: an order needs a yes from ZAS less than ZAS_FRESH seconds
//  old, and gets it from that background check or, failing that, asks again.
//
//  The balance is not in here. It is always worked out from the canteen's own
//  orders at that moment.
//
//  The card fingerprint is not stored as it is: a card number is short enough to
//  be guessed back from it. What is stored is that fingerprint locked with the
//  link key, which lives in config.php and never in the database.
//
//  If anything here fails, everything falls back to asking ZAS, as before.
// ---------------------------------------------------------------------------
const ZAS_FRESH  = 120;          // seconds a yes from ZAS is good for an order
const ZAS_SAVED  = 7 * 86400;    // seconds a saved copy may still open the screen

function zas_saved_key(string $fp): string { return hash_hmac('sha256', $fp, 'saved-card|' . ZAS_CARD_KEY); }

/** Run something on the saved copy; makes the table the first time. null = not possible. */
function zas_saved_try(callable $fn) {
  if (!defined('ZAS_CARD_KEY') || ZAS_CARD_KEY === '') return null;
  try {
    try { return $fn(db()); }
    catch (PDOException $e) {
      if ($e->getCode() !== '42S02' || db()->inTransaction()) throw $e;      // 42S02 = no such table
      db()->exec("CREATE TABLE IF NOT EXISTS zas_workers (
                    card CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
                    employee_id INT NOT NULL, code VARCHAR(50) NOT NULL DEFAULT '', name VARCHAR(150) NOT NULL DEFAULT '',
                    department VARCHAR(150) NULL, weekly_limit BIGINT NOT NULL,
                    checked_at DATETIME NOT NULL, synced_at DATETIME NULL, KEY (employee_id)
                  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
      return $fn(db());
    }
  } catch (Throwable $e) { error_log('ZAS saved workers: ' . $e->getMessage()); return null; }
}

/** The saved worker for this card, if ZAS said yes within the last $age seconds. */
function zas_saved_get(string $fp, int $age): ?array {
  return zas_saved_try(function (PDO $d) use ($fp, $age) {
    $st = $d->prepare('SELECT employee_id, code, name, department, weekly_limit FROM zas_workers
                        WHERE card = ? AND checked_at >= NOW() - INTERVAL ' . $age . ' SECOND');
    $st->execute([zas_saved_key($fp)]);
    return $st->fetch() ?: null;
  });
}

function zas_saved_put(PDO $d, string $fp, array $emp, ?string $synced = null): int {
  $limit = isset($emp['weekly_limit']) ? (int)$emp['weekly_limit'] : ZAS_DEFAULT_WEEKLY_LIMIT;
  static $st = null;
  $st ??= $d->prepare('INSERT INTO zas_workers (card, employee_id, code, name, department, weekly_limit, checked_at, synced_at)
                       VALUES (?,?,?,?,?,?,NOW(),?)
                       ON DUPLICATE KEY UPDATE employee_id=VALUES(employee_id), code=VALUES(code), name=VALUES(name),
                         department=VALUES(department), weekly_limit=VALUES(weekly_limit), checked_at=VALUES(checked_at),
                         synced_at=COALESCE(VALUES(synced_at), synced_at)');
  $st->execute([zas_saved_key($fp), (int)$emp['employee_id'], mb_substr((string)($emp['code'] ?? ''), 0, 50),
                mb_substr((string)($emp['name'] ?? ''), 0, 150), isset($emp['department']) ? mb_substr((string)$emp['department'], 0, 150) : null,
                $limit, $synced]);
  return $st->rowCount();                 // 1 = new, otherwise already known
}

/**
 * Who holds this card? From the saved copy if ZAS said yes within $age seconds,
 * otherwise from ZAS itself, and the answer is saved either way: a yes is kept,
 * a clear no takes the card out so it cannot open the screen again.
 * @return array{emp:?array,msg:string,net:bool}
 */
function zas_worker(string $fp, int $age): array {
  if ($emp = zas_saved_get($fp, $age)) return ['emp' => $emp, 'msg' => '', 'net' => false];
  $r   = zas_card_check($fp);
  $msg = zas_card_message($r);
  if ($msg !== '') {
    $clear = $r['http'] === 200 && is_array($r['body']) && isset($r['body']['allowed']) && $r['body']['allowed'] === false;
    if ($clear) zas_saved_try(fn(PDO $d) => $d->prepare('DELETE FROM zas_workers WHERE card = ?')->execute([zas_saved_key($fp)]));
    return ['emp' => null, 'msg' => $msg, 'net' => !$clear];
  }
  $emp = $r['body'];
  if ((int)($emp['employee_id'] ?? 0) <= 0) {
    error_log('ZAS card check: allowed with no employee_id');
    return ['emp' => null, 'msg' => 'ZAS answered unexpectedly — try again', 'net' => true];
  }
  $emp['weekly_limit'] = isset($emp['weekly_limit']) ? (int)$emp['weekly_limit'] : ZAS_DEFAULT_WEEKLY_LIMIT;
  zas_saved_try(fn(PDO $d) => zas_saved_put($d, $fp, $emp));
  return ['emp' => $emp, 'msg' => '', 'net' => false];
}

/** When the whole list last came from ZAS, or null. */
function zas_synced_at(): ?string {
  return zas_saved_try(fn(PDO $d) => $d->query('SELECT MAX(synced_at) FROM zas_workers')->fetchColumn() ?: null);
}

/**
 * Bring the whole list of canteen workers from ZAS: new people, changed names and
 * limits, and anybody no longer allowed taken out. The address is the card check's
 * own with "workers" at the end, so config.php needs no new line. Until ZAS has
 * that address this says so, and each worker is still saved at their first tap.
 * @return array{ok:bool,total?:int,new?:int,gone?:int,at?:string,error?:string,missing?:bool}
 */
function zas_sync_workers(): array {
  $url = defined('ZAS_WORKERS_URL') ? ZAS_WORKERS_URL
       : (defined('ZAS_CARD_URL') ? str_replace('/canteen/card-check', '/canteen/workers', ZAS_CARD_URL, $n) : '');
  if ($url === '' || (!defined('ZAS_WORKERS_URL') && !$n) || !defined('ZAS_CARD_KEY') || ZAS_CARD_KEY === '' || !function_exists('curl_init'))
    return ['ok' => false, 'error' => 'The worker list is not set up on this server'];

  $lock = @fopen(zas_face_dir() . '/.sync.lock', 'c');         // one at a time, whichever screen asks
  if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'error' => 'A sync is already running'];

  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}', CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Link-Key: ' . ZAS_CARD_KEY],
    CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15]);
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($raw === false) return ['ok' => false, 'error' => 'Could not reach ZAS. Try again'];
  if ($code === 404)  return ['ok' => false, 'missing' => true, 'error' => 'ZAS does not give a worker list yet. Cards still work'];
  $j = json_decode((string)$raw, true);
  if ($code !== 200 || !is_array($j) || empty($j['ok']) || !is_array($j['workers'] ?? null)) {
    error_log('ZAS worker list: HTTP ' . $code);
    return ['ok' => false, 'error' => 'ZAS did not send the worker list. Try again'];
  }
  $list = array_filter($j['workers'], fn($w) => is_array($w) && (int)($w['employee_id'] ?? 0) > 0
                                              && preg_match('/^[0-9a-f]{64}$/', (string)($w['card'] ?? '')));
  // An empty or damaged list must never wipe a good one.
  if (!$list || count($list) !== count($j['workers'])) return ['ok' => false, 'error' => 'ZAS sent a list that could not be used. Nothing was changed'];

  zas_synced_at();                                             // makes the table if this is the first time
  $out = zas_saved_try(function (PDO $d) use ($list) {
    $d->beginTransaction();
    try {
      $at = $d->query('SELECT NOW()')->fetchColumn(); $new = 0;
      foreach ($list as $w) if (zas_saved_put($d, $w['card'], $w, $at) === 1) $new++;
      $del = $d->prepare('DELETE FROM zas_workers WHERE synced_at IS NULL OR synced_at < ?');
      $del->execute([$at]);
      $d->commit();
      return ['ok' => true, 'total' => count($list), 'new' => $new, 'gone' => $del->rowCount(), 'at' => $at];
    } catch (Throwable $e) { if ($d->inTransaction()) $d->rollBack(); throw $e; }
  });
  return $out ?? ['ok' => false, 'error' => 'The worker list could not be saved'];
}

// ---------------------------------------------------------------------------
//  Turn a card check into one message for the counter screen. The reasons are
//  exactly the ones ZAS documents; anything else is reported as a link fault
//  rather than guessed at, so a cashier is never told "card not registered"
//  because of a bug.
// ---------------------------------------------------------------------------
function zas_card_message(array $r): string {
  if ($r['net'] !== null) return 'Could not reach ZAS — try again';
  switch ($r['http']) {
    case 403: error_log('ZAS card check: link key rejected (403)');
              return 'Card link key rejected — tell the administrator';
    case 422: error_log('ZAS card check: ZAS rejected the fingerprint (422)');
              return 'Card could not be read — tap again';
    case 503: return 'ZAS has not switched the canteen link on yet — try again';
    case 200: break;
    default:  error_log('ZAS card check: unexpected HTTP ' . $r['http']);
              return 'ZAS answered unexpectedly — try again';
  }
  $b = $r['body'];
  if (!is_array($b)) return 'ZAS answered unexpectedly — try again';
  if (!empty($b['allowed'])) return '';
  switch ((string)($b['reason'] ?? '')) {
    case 'unknown_card': return 'Card not registered. See HR.';
    case 'left':         return 'This card is no longer active.';
    case 'canteen_off':  return 'Canteen not allowed. See HR.';
  }
  return (string)($b['message'] ?? 'This card cannot be used right now.');
}

// ---------------------------------------------------------------------------
//  The canteen customer row that stands for a ZAS employee. Created the first
//  time their card is accepted, so the order looks like any other order to the
//  sales queue, to Admin and to every report: it has a real customer_id with a
//  real name on it. The row can never be logged into — its password is a random
//  string nobody holds.
//
//  Name and department are refreshed from ZAS when they change, so a transfer
//  in ZAS shows up at the counter without anybody retyping anything.
// ---------------------------------------------------------------------------
function zas_shadow_customer(PDO $d, array $emp): array {
  $id   = (int)$emp['employee_id'];
  $name = trim((string)($emp['name'] ?? '')) ?: ('Employee ' . $id);
  $code = trim((string)($emp['code'] ?? (string)$id));
  $dept = trim((string)($emp['department'] ?? '')) ?: null;

  $st = $d->prepare('SELECT * FROM users WHERE zas_emp_id = ?');
  $st->execute([$id]);
  $u = $st->fetch();

  if ($u) {
    if ($u['name'] !== $name || $u['department'] !== $dept || $u['employee_id'] !== $code
        || $u['status'] !== 'active') {
      $d->prepare("UPDATE users SET name=?, department=?, employee_id=?, status='active' WHERE id=?")
        ->execute([$name, $dept, $code, (int)$u['id']]);
      $u['name'] = $name; $u['department'] = $dept; $u['employee_id'] = $code; $u['status'] = 'active';
    }
    return $u;
  }

  $username = 'zas-' . $id;
  try {
    $d->prepare("INSERT INTO users (employee_id, zas_emp_id, name, username, password, role, department, wallet, status, menu_access)
                 VALUES (?,?,?,?,?,'customer',?,0,'active','standard')")
      ->execute([$code, $id, $name, $username, password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), $dept]);
  } catch (PDOException $e) {
    // Only a username clash can land here: a canteen login already called
    // zas-<id>. Say so plainly rather than failing the sale with SQL text.
    $st = $d->prepare('SELECT * FROM users WHERE zas_emp_id = ?');
    $st->execute([$id]);
    if ($row = $st->fetch()) return $row;
    error_log('ZAS link: could not create customer row for employee ' . $id . ' — ' . $e->getMessage());
    fail('This employee could not be set up in the canteen — the username ' . $username . ' is already taken', 500);
  }
  $st->execute([$id]);
  return $st->fetch();
}
