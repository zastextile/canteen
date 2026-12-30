<?php
// ============================================================================
//  ZAS Canteen — kiosk endpoint (everything the counter screen calls)
// ============================================================================
//  This file exists so that api.php — the file every running screen depends on
//  — does not have to be touched at all. Nothing here is reachable from any
//  existing page, and nothing existing is reachable from here. If the kiosk is
//  ever switched off, deleting kiosk.php and this file leaves the canteen
//  exactly as it is today.
//
//  A card order is still an ORDINARY canteen order: a row in `orders` with rows
//  in `order_items`, and sales-kitchen stock coming down the same way. It shows
//  up in the sales queue, in Admin and in every report with no change to any of
//  them. What marks it as a card order is simply that orders.zas_emp_id is set.
//
//  Roles: the cashier signs in (sales, accounts or admin). The EMPLOYEE never
//  signs in: their card is checked with ZAS on every single tap. A card seen
//  before opens from a saved copy while that check runs (see zas_link.php).
// ============================================================================

// The counter stays signed in until somebody presses Sign out. These two lines
// are the same ones at the top of kiosk.php, and the note there explains them;
// they are repeated rather than shared so that neither file depends on the
// other being uploaded. They must come before lib.php, which starts the
// session, and they apply to kiosk requests only — no other screen is affected.
const KIOSK_STAY = 86400;                                 // one day, in seconds
ini_set('session.gc_maxlifetime', (string)KIOSK_STAY);
ini_set('session.cookie_lifetime', (string)KIOSK_STAY);

require_once __DIR__ . '/zas_link.php';     // which requires lib.php

// Always change one value, so the session is written back on every counter
// request and its expiry keeps moving (see the note in kiosk.php). This has to
// happen before the session_write_close() below, which is what saves it.
if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['kiosk_seen'] = time();

$a = $_GET['a'] ?? '';
$READ = ['kiosk_menu', 'kiosk_orders', 'kiosk_ping', 'kiosk_face', 'kiosk_face_warm'];
if (!in_array($a, $READ, true)) check_csrf();
// Read-only calls never write to the session, so the session lock is let go
// early and the counter's polling cannot serialize behind itself.
if (in_array($a, $READ, true) && !empty($_SESSION['csrf'])) session_write_close();
// These may wait for ZAS, and must not hold up the cashier's next request.
if (in_array($a, ['kiosk_card', 'kiosk_check', 'kiosk_sync'], true)) session_write_close();

// A menu query that reads the Urdu dish name (m.name_urdu). Until Admin has saved a
// dish for the first time that column is not there, and it reads as empty. The same
// lines as in api.php, repeated so that this file works whichever was uploaded first.
function dish_rows(string $sql, array $args): array {
  try { $st = db()->prepare($sql); $st->execute($args); }
  catch (PDOException $e) {
    if ($e->getCode() !== '42S22') throw $e;
    $st = db()->prepare(str_replace('m.name_urdu', 'NULL AS name_urdu', $sql)); $st->execute($args);
  }
  return $st->fetchAll();
}

/** The card fingerprint this request is about. */
function kiosk_fp(): string {
  $fp = strtolower(trim((string)(body()['card'] ?? '')));
  if (!preg_match('/^[0-9a-f]{64}$/', $fp)) fail('Card could not be read — tap again');
  return $fp;
}
/** What the screen shows about a worker. The balance is worked out here, now. */
function kiosk_worker(array $emp, array $cu): array {
  $id    = (int)$emp['employee_id'];
  $limit = (int)$emp['weekly_limit'];
  $week  = zas_week_from();
  $spent = zas_spent_paisa(db(), $id, $week);
  return ['ok'=>true, 'allowed'=>true, 'employee_id'=>$id, 'customer_id'=>(int)$cu['id'],
          'name'=>$cu['name'], 'code'=>(string)$cu['employee_id'], 'department'=>$cu['department'],
          'limit'=>zas_rupees($limit), 'spent'=>zas_rupees($spent),
          'remaining'=>zas_rupees(max(0, $limit - $spent)), 'week_from'=>$week,
          'face'=>zas_face_state($id) === 'img' ? 'kiosk_api.php?a=kiosk_face&id=' . $id : null];
}

switch ($a) {

// ---------------------------------------------------------------------------
//  Keep-alive. The counter calls this every ten minutes. It does nothing and
//  says nothing; being a request is the whole point, because that is what keeps
//  the cashier's session from ageing out while the counter is quiet.
// ---------------------------------------------------------------------------
case 'kiosk_ping': {
  json_out(['ok' => true, 'signed_in' => (bool)current_user()]);
}

// Sign out from the counter. Its own, because a counter sign-in opens no other address.
case 'kiosk_logout': { session_destroy(); json_out(['ok' => true]); }

// ---------------------------------------------------------------------------
//  The dish buttons: what the sales kitchen has in stock right now, best seller
//  first, with the dish photo if one has been uploaded. A finished dish is not
//  sent at all (owner, 30 Dec 2026: "do not show, even dim"), and neither is a
//  Special or Executive one: the counter sells the Standard menu only.
// ---------------------------------------------------------------------------
case 'kiosk_menu': {
  require_role('sales', 'admin', 'accounts');
  $sk = sales_kitchen_id();
  $rows = [];
  if ($sk) {
    $rows = dish_rows("SELECT m.id, m.name, m.name_urdu, m.price, m.category, c.icon AS emoji,
                           COALESCE(i.quantity,0) AS stock
                         FROM menu_items m
                         LEFT JOIN categories c ON c.name = m.category
                         LEFT JOIN inventory i ON i.menu_item_id = m.id AND i.kitchen_id = ?
                         WHERE m.status = 'active' AND m.menu_group = 'standard' AND i.quantity >= 1
                         ORDER BY m.name", [$sk]);
    // Pieces sold in four weeks, kept ten minutes: the order hardly moves.
    $sold = cache_remember('kiosk:sold28', 600, function () {
      $out = [];
      foreach (db()->query("SELECT oi.menu_item_id id, SUM(oi.quantity) n
                              FROM orders o JOIN order_items oi ON oi.order_id = o.id
                             WHERE o.created_at >= NOW() - INTERVAL 28 DAY AND oi.menu_item_id IS NOT NULL
                               AND o.status NOT IN ('Cancelled','Reversed')
                             GROUP BY oi.menu_item_id") as $r) $out[(string)(int)$r['id']] = (float)$r['n'];
      return $out;
    }) ?: [];
    // "Most selling" is earned: one of the ten best of the whole Standard menu,
    // finished dishes counted too, and at least 20 pieces in the four weeks. Without
    // that, a slow dish moved up whenever the real best sellers were finished.
    $all = array_flip(array_map('strval', db()->query("SELECT id FROM menu_items WHERE status = 'active' AND menu_group = 'standard'")->fetchAll(PDO::FETCH_COLUMN)));
    $top = array_filter(array_intersect_key($sold, $all), fn($n) => $n >= 20);
    arsort($top);
    $top = array_slice($top, 0, 10, true);
    foreach ($rows as &$r) {
      $r['sold'] = (float)($sold[(string)$r['id']] ?? 0);
      $r['top']  = isset($top[(string)$r['id']]);
    }
    unset($r);
    usort($rows, fn($x, $y) => ($y['sold'] <=> $x['sold']) ?: strcasecmp($x['name'], $y['name']));
  }
  // Same convention as the rest of the app: dish/<id>.webp on disk, no column
  // in the database, and a missing file just falls back to the category emoji.
  $photos = [];
  foreach ($rows as $r) {
    foreach (['webp','jpg','png'] as $ext) {
      $f = __DIR__ . '/dish/' . $r['id'] . '.' . $ext;
      if (is_file($f)) { $photos[(string)$r['id']] = 'dish/' . $r['id'] . '.' . $ext; break; }
    }
  }
  json_out(['ok'=>true, 'rows'=>$rows, 'photos'=>$photos, 'kitchen_id'=>$sk]);
}

// ---------------------------------------------------------------------------
//  A card was tapped. A card ZAS has said yes to in the last week opens at once
//  from the saved copy; the screen then calls kiosk_check. Any other card waits
//  for ZAS here, once.
// ---------------------------------------------------------------------------
case 'kiosk_card': {
  require_role('sales', 'admin', 'accounts');
  $fp = kiosk_fp();
  $w  = zas_worker($fp, ZAS_SAVED);
  // A refusal is a normal answer, not an error: the screen shows ZAS's own
  // wording and goes back to waiting for the next card.
  if (!$w['emp']) json_out(['ok'=>true, 'allowed'=>false, 'message'=>$w['msg']]);

  $d  = db();
  $cu = zas_shadow_customer($d, $w['emp']);
  // What this worker takes most, for the first row of the menu.
  $fv = $d->prepare("SELECT oi.menu_item_id FROM orders o JOIN order_items oi ON oi.order_id = o.id
                      WHERE o.customer_id = ? AND o.created_at >= NOW() - INTERVAL 90 DAY
                        AND o.status NOT IN ('Cancelled','Reversed') AND oi.menu_item_id IS NOT NULL
                      GROUP BY oi.menu_item_id ORDER BY SUM(oi.quantity) DESC, MAX(o.id) DESC LIMIT 10");
  $fv->execute([(int)$cu['id']]);
  json_out(kiosk_worker($w['emp'], $cu) + ['favs'=>array_map('intval', $fv->fetchAll(PDO::FETCH_COLUMN))]);
}

// ---------------------------------------------------------------------------
//  The check behind the scenes, straight after a tap: ask ZAS now, unless it
//  has just said yes, and fetch a face we do not have. `allowed` is false when
//  ZAS says no, and null when ZAS could not be asked.
// ---------------------------------------------------------------------------
case 'kiosk_check': {
  require_role('sales', 'admin', 'accounts');
  $w = zas_worker(kiosk_fp(), ZAS_FRESH);
  if (!$w['emp']) json_out(['ok'=>true, 'allowed'=>$w['net'] ? null : false, 'message'=>$w['msg']]);
  $id = (int)$w['emp']['employee_id'];
  if (zas_face_state($id) === '') zas_face_fetch([$id]);
  json_out(kiosk_worker($w['emp'], zas_shadow_customer(db(), $w['emp'])));
}

// ---------------------------------------------------------------------------
//  Bring the whole worker list from ZAS. The Sync button always does it; the
//  screen also asks by itself (auto) on opening and every hour, and that does
//  something only when the list is more than six hours old.
// ---------------------------------------------------------------------------
case 'kiosk_sync': {
  $me   = require_role('sales', 'admin', 'accounts');
  $last = zas_synced_at();
  if (!empty(body()['auto']) && $last && time() - strtotime($last) < 21600)
    json_out(['ok'=>true, 'done'=>false, 'at'=>$last]);
  $r = zas_sync_workers();
  if (!$r['ok']) json_out(['ok'=>true, 'done'=>false, 'at'=>$last, 'message'=>$r['error']]);
  if (empty(body()['auto']))
    audit((int)$me['id'], $me['name'], "Workers synced from ZAS: {$r['total']} ({$r['new']} new, {$r['gone']} removed)", 'zas', 0, null);
  json_out(['done'=>true] + $r);
}

// ---------------------------------------------------------------------------
//  One worker's face, off this server's disk. Never a call to ZAS: if it is
//  not cached the counter gets a 404 and draws initials. Signed-in counter
//  staff only — the faces are deliberately kept outside public_html so that
//  the album cannot be walked by guessing employee ids.
// ---------------------------------------------------------------------------
case 'kiosk_face': {
  require_role('sales', 'admin', 'accounts');
  $id = (int)($_GET['id'] ?? 0);
  $f  = $id > 0 ? zas_face_path($id) : '';
  if (!$f || !is_file($f)) { http_response_code(404); exit; }

  $bytes = (string)file_get_contents($f);
  $info  = @getimagesizefromstring($bytes);
  header('Content-Type: ' . ($info['mime'] ?? 'image/jpeg'));
  header('Content-Length: ' . strlen($bytes));
  // The counter may show the same face many times a day; let the browser keep
  // it. Private, because it is a person's photograph.
  header('Cache-Control: private, max-age=86400');
  echo $bytes;
  exit;
}

// ---------------------------------------------------------------------------
//  Warm-up. Fetches the faces of everyone who has tapped here before but has
//  no face on disk yet, a batch at a time, so the counter never waits for a
//  first tap. Safe to call again and again: once everybody is cached it does
//  nothing and says so. The screen calls it quietly after sign-in.
// ---------------------------------------------------------------------------
case 'kiosk_face_warm': {
  require_role('sales', 'admin', 'accounts');
  if (!defined('ZAS_PHOTO_URL') || ZAS_PHOTO_URL === '')
    json_out(['ok'=>true, 'done'=>true, 'saved'=>0, 'left'=>0, 'off'=>true]);

  // ONE warm-up at a time on this whole server. A warm request holds a PHP
  // worker while ZAS answers, and the counter screen may be open in several
  // places at once — without this lock each of them would start its own and
  // they would queue up behind each other, which is enough to make taking an
  // order feel slow. Whoever holds the lock does the work; everybody else is
  // told there is nothing to do and stops asking.
  $lock = @fopen(zas_face_dir() . '/.warm.lock', 'c');
  if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB))
    json_out(['ok'=>true, 'done'=>true, 'saved'=>0, 'left'=>0, 'busy'=>true]);

  $ids = db()->query('SELECT DISTINCT zas_emp_id FROM users WHERE zas_emp_id IS NOT NULL')
             ->fetchAll(PDO::FETCH_COLUMN);
  $todo = [];
  foreach ($ids as $i) if (zas_face_state((int)$i) === '') $todo[] = (int)$i;
  if (!$todo) json_out(['ok'=>true, 'done'=>true, 'saved'=>0, 'left'=>0]);

  $r = zas_face_fetch(array_slice($todo, 0, ZAS_FACE_BATCH));
  $left = max(0, count($todo) - ZAS_FACE_BATCH);
  // A failure stops the run rather than hammering a route that is not there.
  json_out(['ok'=>true, 'done'=>$left === 0 || $r['error'] !== null, 'saved'=>$r['saved'],
            'none'=>$r['none'], 'left'=>$left, 'error'=>$r['error']]);
}

// ---------------------------------------------------------------------------
//  Confirm. Saves the order the same way place_order does, minus the wallet:
//  a card order is paid out of ZAS pay, so users.wallet is never touched and
//  no wallet_topups row is written. Your own wallet customers are unaffected.
// ---------------------------------------------------------------------------
case 'kiosk_order': {
  $me   = require_role('sales', 'admin', 'accounts');
  $b    = body();
  $fp   = strtolower(trim((string)($b['card'] ?? '')));
  $cart = $b['items'] ?? [];
  if (!preg_match('/^[0-9a-f]{64}$/', $fp)) fail('Tap the card again to confirm');
  if (!$cart || !is_array($cart)) fail('Nothing selected');
  if (count($cart) > 30) fail('Too many lines on one order');
  $sk = sales_kitchen_id();
  if (!$sk) fail('Canteen is closed (no active sales kitchen)');

  // An order needs a yes from ZAS itself, never just the saved copy. The check
  // made as the card was tapped counts for two minutes; after that, or if it did
  // not get through, ZAS is asked again now. No answer, no sale.
  $w = zas_worker($fp, ZAS_FRESH);
  if (!$w['emp']) fail($w['msg']);
  $emp   = $w['emp'];
  $eid   = (int)$emp['employee_id'];
  $limit = (int)$emp['weekly_limit'];

  $merged = [];
  foreach ($cart as $c) {
    $mid = (int)($c['menu_item_id'] ?? 0); $q = (int)($c['qty'] ?? 0);
    if (!$mid || $q <= 0 || $q > 50) fail('Bad order line');
    $merged[$mid] = ($merged[$mid] ?? 0) + $q;
    if ($merged[$mid] > 50) fail('Max 50 per item');
  }

  $d  = db();
  $cu = zas_shadow_customer($d, $emp);   // outside the transaction: it may insert a row
  $d->beginTransaction();
  try {
    // Lock the employee's own row first. Two counters ringing up the same card
    // in the same second then queue here instead of both passing the limit.
    $d->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([(int)$cu['id']]);

    $sel = $d->prepare("SELECT m.id, m.name, m.price, i.id iid, i.quantity stock
                        FROM menu_items m
                        LEFT JOIN inventory i ON i.menu_item_id = m.id AND i.kitchen_id = ?
                        WHERE m.id = ? AND m.status = 'active' AND m.menu_group = 'standard' FOR UPDATE");
    $total = 0.0; $lines = [];
    foreach ($merged as $mid => $q) {
      $sel->execute([$sk, $mid]);
      $m = $sel->fetch();
      if (!$m) { $d->rollBack(); fail('That item is not on the counter menu'); }
      if ((float)($m['stock'] ?? 0) < $q) { $d->rollBack(); fail($m['name'] . ' is out of stock'); }
      $total += (float)$m['price'] * $q;
      $lines[] = ['m'=>$m, 'q'=>$q];
    }

    // The weekly limit, checked here inside the transaction and not only on the
    // screen, entirely in whole paisa so no rounding can let a rupee through.
    $week  = zas_week_from();
    $spent = zas_spent_paisa($d, $eid, $week);
    $cost  = zas_paisa($total);
    if ($spent + $cost > $limit) {
      $d->rollBack();
      $left = max(0, $limit - $spent);
      fail('Weekly limit reached — only ' . CURRENCY . ' ' . number_format(zas_rupees($left))
           . ' left of ' . CURRENCY . ' ' . number_format(zas_rupees($limit)));
    }

    order_turn($d, $sk);
    $d->prepare("INSERT INTO orders (customer_id,zas_emp_id,week_from,total,status,settle_state)
                 VALUES (?,?,?,?,'Pending','unsettled')")
      ->execute([(int)$cu['id'], $eid, $week, $total]);
    $oid = (int)$d->lastInsertId();

    $insItem = $d->prepare('INSERT INTO order_items (order_id,menu_item_id,item_name,price,quantity,subtotal,is_comp) VALUES (?,?,?,?,?,?,0)');
    $updInv  = $d->prepare('UPDATE inventory SET quantity = quantity - ? WHERE id = ?');
    $out = [];
    foreach ($lines as $l) {
      $price = (float)$l['m']['price'];
      $insItem->execute([$oid, (int)$l['m']['id'], $l['m']['name'], $price, $l['q'], $price * $l['q']]);
      $updInv->execute([$l['q'], (int)$l['m']['iid']]);
      $out[] = ['name'=>$l['m']['name'], 'qty'=>$l['q'], 'amount'=>$price * $l['q']];
    }
    $d->commit();
    cache_bump('inventory');   // the sales kitchen just gave up stock
    audit((int)$me['id'], $me['name'], 'Kiosk order ' . CURRENCY . ' ' . $total . ' — employee ' . $eid, 'orders', $oid, null);
    json_out(['ok'=>true, 'order_id'=>$oid, 'token'=>order_numbers([$oid])[$oid] ?? $oid, 'placed_at'=>date('Y-m-d H:i:s'), 'total'=>$total, 'items'=>$out,
              'name'=>$cu['name'], 'remaining'=>zas_rupees(max(0, $limit - $spent - $cost))]);
  } catch (Throwable $ex) {
    if ($d->inTransaction()) $d->rollBack();
    fail('Order failed: ' . $ex->getMessage(), 500);
  }
}

// ---------------------------------------------------------------------------
//  Today's card orders, for the counter to look back at and for a supervisor
//  to put right. `left_to_refund` is what the screen uses to decide which of
//  the two fixes to offer.
// ---------------------------------------------------------------------------
case 'kiosk_orders': {
  require_role('sales', 'admin', 'accounts');
  $orders = db()->query("SELECT o.id, LOWER(o.status) AS status, o.total, o.created_at AS placed_at,
                           o.settle_state, o.sheet_ref, o.cancel_reason, o.zas_emp_id,
                           c.name AS customer, c.employee_id AS code,
                           COALESCE((SELECT SUM(r.amount) FROM order_refunds r WHERE r.order_id = o.id),0) AS refunded
                         FROM orders o JOIN users c ON c.id = o.customer_id
                         WHERE o.zas_emp_id IS NOT NULL AND o.created_at >= CURDATE()
                         ORDER BY o.id DESC LIMIT 30")->fetchAll();
  if ($orders) {
    $ids = implode(',', array_map(fn($o) => (int)$o['id'], $orders));
    $items = db()->query("SELECT order_id, item_name AS name, quantity AS qty, subtotal
                          FROM order_items WHERE order_id IN ($ids)")->fetchAll();
    $no = order_numbers(array_column($orders, 'id'));
    foreach ($orders as &$o) {
      $o['token'] = $no[$o['id']] ?? $o['id'];
      $o['items'] = array_values(array_filter($items, fn($i) => (int)$i['order_id'] === (int)$o['id']));
      $o['left_to_refund'] = max(0, (float)$o['total'] - (float)$o['refunded']);
    }
  }
  json_out(['ok'=>true, 'rows'=>$orders]);
}

// ---------------------------------------------------------------------------
//  Cancel — only while the order is not yet on a pay sheet AND the food has
//  not gone out. Nothing was ever charged, so there is nothing to refund: the
//  stock goes back and ZAS never sees the order at all.
// ---------------------------------------------------------------------------
case 'kiosk_cancel': {
  $me = require_role('admin', 'accounts');   // supervisor only, per the ZAS brief
  $b  = body(); $id = (int)($b['id'] ?? 0); $reason = trim((string)($b['reason'] ?? ''));
  if ($reason === '') fail('Cancel reason required');
  $sk = sales_kitchen_id();
  $d  = db(); $d->beginTransaction();
  try {
    $st = $d->prepare('SELECT * FROM orders WHERE id = ? AND zas_emp_id IS NOT NULL FOR UPDATE');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o)                                { $d->rollBack(); fail('That is not a card order'); }
    if ($o['status'] === 'Cancelled')        { $d->rollBack(); fail('That order is already cancelled'); }
    if ($o['settle_state'] !== 'unsettled')  { $d->rollBack(); fail('Already on pay sheet ' . $o['sheet_ref'] . ' — use Refund instead'); }
    if (!in_array($o['status'], ['Pending','Preparing'], true))
                                             { $d->rollBack(); fail('The food has already been handed over — use Refund instead'); }
    $its = $d->prepare('SELECT menu_item_id, quantity FROM order_items WHERE order_id = ?');
    $its->execute([$id]);
    $back = $d->prepare('UPDATE inventory SET quantity = quantity + ? WHERE kitchen_id = ? AND menu_item_id = ?');
    foreach ($its->fetchAll() as $it) $back->execute([(int)$it['quantity'], $sk, (int)$it['menu_item_id']]);
    $d->prepare("UPDATE orders SET status='Cancelled', cancel_reason=? WHERE id=?")->execute([$reason, $id]);
    $d->commit();
    cache_bump('inventory');
    audit((int)$me['id'], $me['name'], 'Cancel kiosk order (nothing charged, stock restored)', 'orders', $id, $reason);
    json_out(['ok'=>true]);
  } catch (Throwable $ex) { if ($d->inTransaction()) $d->rollBack(); fail('Cancel failed: ' . $ex->getMessage(), 500); }
}

// ---------------------------------------------------------------------------
//  Refund — for an order already on a pay sheet, or already handed over. The
//  order itself is never edited: a refund is a new row, and ZAS takes it off
//  the next canteen pay line. It can never exceed what is left of the order.
// ---------------------------------------------------------------------------
case 'kiosk_refund': {
  $me = require_role('admin', 'accounts');   // supervisor only, per the ZAS brief
  $b  = body(); $id = (int)($b['id'] ?? 0);
  $amt = (float)($b['amount'] ?? 0); $reason = trim((string)($b['reason'] ?? ''));
  if ($reason === '') fail('Refund reason required');
  if ($amt <= 0) fail('Refund amount must be more than zero');
  $d = db(); $d->beginTransaction();
  try {
    $st = $d->prepare('SELECT * FROM orders WHERE id = ? AND zas_emp_id IS NOT NULL FOR UPDATE');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o)                          { $d->rollBack(); fail('That is not a card order'); }
    if ($o['status'] === 'Cancelled') { $d->rollBack(); fail('That order was cancelled — nothing was ever charged'); }
    $done = $d->prepare('SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id = ?');
    $done->execute([$id]);
    $left = zas_paisa($o['total']) - zas_paisa($done->fetchColumn());
    if (zas_paisa($amt) > $left) {
      $d->rollBack();
      fail('Only ' . CURRENCY . ' ' . number_format(zas_rupees($left), 2) . ' is left to refund on that order');
    }
    $d->prepare('INSERT INTO order_refunds (order_id,zas_emp_id,amount,reason,created_by) VALUES (?,?,?,?,?)')
      ->execute([$id, (int)$o['zas_emp_id'], $amt, $reason, (int)$me['id']]);
    $d->commit();
    audit((int)$me['id'], $me['name'], 'Refund kiosk order ' . CURRENCY . ' ' . $amt, 'orders', $id, $reason);
    json_out(['ok'=>true]);
  } catch (Throwable $ex) { if ($d->inTransaction()) $d->rollBack(); fail('Refund failed: ' . $ex->getMessage(), 500); }
}

default: fail('Unknown action', 404);
}
