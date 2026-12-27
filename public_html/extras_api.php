<?php
// ============================================================================
//  ZAS Canteen — the extras the screens need, kept out of api.php
// ============================================================================
//  Everything here exists so that api.php — the file every running screen
//  depends on — does not have to be touched:
//
//    stock   the sale screen's stock tab, best-selling first, sold-out on top
//    topup   the counter puts a sold-out dish back, up to five
//    pop     how well each dish sells, so any screen can order its list by it
//    faces   which worker's face belongs to which order in the queue
//    face    that face, off this server's disk
//    auto_*  the admin's standing weekly wallet top-ups
//
//  Delete this file and undo the handful of calls in sales.php, customer.php
//  and kiosk.php, and the canteen is exactly as it was.
// ============================================================================
// ----------------------------------------------------------------------------
//  THE STOCK TOP-UP
// ----------------------------------------------------------------------------
//  When a dish runs out mid-service the counter had to wait for admin or
//  accounts to allocate more on the Sales Stock screen. This lets whoever is
//  on the sale screen put a few back on themselves:
//
//    * ONLY when the dish is at zero. One left and the button is not there.
//    * At most 5 at a time. Five sold, zero again, five more is allowed —
//      and every single add is one line in the audit log with the name of
//      whoever pressed it, so a day's worth can be read back.
//    * The stock is CREATED, not moved. The owner's decision (17 Dec 2026):
//      the cook simply made more, so nothing is taken out of another
//      kitchen's inventory and no transfer is recorded.
//
//  This lives in its own file so that api.php — the file every running screen
//  depends on — does not have to be touched. Only sales.php changes, to draw
//  the button. Delete this file and remove the three calls in sales.php and
//  the canteen is exactly as it was.
// ============================================================================

require_once __DIR__ . '/zas_link.php';     // which requires lib.php; brings the face cache
require_once __DIR__ . '/wallet_auto.php';  // the standing weekly wallet top-ups

const TOPUP_MAX = 5;   // most the counter may add in one press

// How well a dish sells: how many of it went out over the last four weeks.
// Four weeks because a canteen's week is not the same on a Monday as on a
// Friday, and four of them smooths that out without reaching back so far that
// a dish taken off the menu months ago still ranks.
//
// Cached for ten minutes. It only ever decides the ORDER of a list, so it does
// not need to be to the second, and both the sale screen and every customer's
// phone ask for it.
const POP_DAYS = 28;
function pop_ranks(): array {
  return cache_remember('pop:v' . cache_version('inventory') . ':' . POP_DAYS, 600, function () {
    $st = db()->prepare("SELECT oi.menu_item_id, SUM(oi.quantity) AS sold
                           FROM order_items oi JOIN orders o ON o.id = oi.order_id
                          WHERE oi.menu_item_id IS NOT NULL
                            AND o.created_at >= (NOW() - INTERVAL ? DAY)
                            AND LOWER(o.status) <> 'cancelled'
                          GROUP BY oi.menu_item_id");
    $st->execute([POP_DAYS]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(string)(int)$r['menu_item_id']] = (float)$r['sold'];
    return $out;
  }) ?: [];
}

$a = $_GET['a'] ?? '';
// Reads, fetched with a plain GET and so without a CSRF token. Each one still
// checks the role; auto_list is admin-only like the rest of its family.
$READ = ['stock', 'faces', 'face', 'pop', 'auto_list'];
if (!in_array($a, $READ, true)) check_csrf();

// Pay any weekly top-up that has come due. This sits here because 'pop' is
// asked for by the sale screen and by every customer opening the menu, so the
// money lands as soon as anyone uses the canteen on or after the chosen day —
// no cron job needed, though tools/run_autotopup.php is there for one.
//
// It costs one indexed look on a tiny table when nothing is set up, which is
// the usual case, and it can never pay twice. It never throws: a wallet rule
// must not be the thing that stops a dish being sold.
if ($a === 'pop' || $a === 'stock') {
  try { wauto_run(); } catch (Throwable $e) { error_log('auto top-up: ' . $e->getMessage()); }
}

switch ($a) {

// ---------------------------------------------------------------------------
//  THE STANDING WEEKLY WALLET TOP-UPS — admin only, every one of them.
//
//  A rule says: this customer (or everyone), this much, this weekday, add it
//  or bring them up to it. The paying itself lives in wallet_auto.php, which
//  is also what the cron job and the admin's "Run now" button call, so there
//  is one way money is moved and not three.
// ---------------------------------------------------------------------------
case 'auto_list': {
  require_role('admin');
  $rows = db()->query("SELECT a.*, u.name AS customer_name
                         FROM wallet_auto a
                         LEFT JOIN users u ON u.id = a.customer_id
                        ORDER BY a.active DESC, a.id")->fetchAll();
  foreach ($rows as &$r) {
    $r['who']    = $r['customer_id'] === null ? 'All customers' : (string)$r['customer_name'];
    $r['amount'] = (float)$r['amount'];
    $r['active'] = (int)$r['active'];
    $r += wauto_when($r);
  }
  unset($r);
  // Everyone who could be picked, with what they hold now.
  $cust = db()->query("SELECT id, name, wallet FROM users
                        WHERE role = 'customer' AND status = 'active' ORDER BY name")->fetchAll();
  json_out(['ok' => true, 'rows' => $rows, 'customers' => $cust, 'today' => (int)date('N')]);
}

case 'auto_save': {
  $me = require_role('admin');
  $b    = body();
  $id   = (int)($b['id'] ?? 0);
  $all  = !empty($b['all_customers']);
  $cid  = $all ? null : (int)($b['customer_id'] ?? 0);
  $amt  = round((float)($b['amount'] ?? 0), 2);
  $mode = ($b['mode'] ?? 'add') === 'upto' ? 'upto' : 'add';
  $dow  = (int)($b['day_of_week'] ?? 1);
  $note = trim((string)($b['note'] ?? '')) ?: null;

  if ($amt <= 0)                 fail('Give an amount above zero');
  if ($amt > 1000000)            fail('That amount looks wrong — check it');
  if ($dow < 1 || $dow > 7)      fail('Pick a day of the week');
  if (!$all && $cid < 1)         fail('Pick a customer, or choose all of them');
  if (!$all) {
    $c = db()->prepare("SELECT id FROM users WHERE id = ? AND role = 'customer' AND status = 'active'");
    $c->execute([$cid]);
    if (!$c->fetch()) fail('No such customer');
  }

  if ($id > 0) {
    db()->prepare('UPDATE wallet_auto SET customer_id=?, amount=?, mode=?, day_of_week=?, note=? WHERE id=?')
        ->execute([$cid, $amt, $mode, $dow, $note, $id]);
  } else {
    db()->prepare('INSERT INTO wallet_auto (customer_id, amount, mode, day_of_week, note, created_by) VALUES (?,?,?,?,?,?)')
        ->execute([$cid, $amt, $mode, $dow, $note, (int)$me['id']]);
    $id = (int)db()->lastInsertId();
  }
  audit((int)$me['id'], $me['name'],
        'Weekly top-up rule: ' . ($all ? 'all customers' : 'customer ' . $cid) . ' ' . CURRENCY . ' ' . $amt
        . ' (' . $mode . ', day ' . $dow . ')', 'wallet_auto', $id, null);
  json_out(['ok' => true, 'id' => $id]);
}

case 'auto_toggle': {
  $me = require_role('admin');
  $id = (int)(body()['id'] ?? 0);
  if ($id < 1) fail('Which rule?');
  db()->prepare('UPDATE wallet_auto SET active = 1 - active WHERE id = ?')->execute([$id]);
  $on = (int)db()->query('SELECT active FROM wallet_auto WHERE id = ' . $id)->fetchColumn();
  audit((int)$me['id'], $me['name'], 'Weekly top-up rule ' . ($on ? 'switched on' : 'switched off'),
        'wallet_auto', $id, null);
  json_out(['ok' => true, 'active' => $on]);
}

case 'auto_delete': {
  $me = require_role('admin');
  $id = (int)(body()['id'] ?? 0);
  if ($id < 1) fail('Which rule?');
  // The rule goes; what it has already paid stays in wallet_auto_runs and in
  // the wallet ledger, because that is money that really moved.
  db()->prepare('DELETE FROM wallet_auto WHERE id = ?')->execute([$id]);
  audit((int)$me['id'], $me['name'], 'Weekly top-up rule removed', 'wallet_auto', $id, null);
  json_out(['ok' => true]);
}

// Pay anything owed right now. The same call the cron job makes, so the button
// is a real run and not a rehearsal — and because a week already paid is
// refused by the database, pressing it twice costs nothing.
case 'auto_run': {
  $me = require_role('admin');
  $r  = wauto_run(null, (int)$me['id']);
  if ($r['paid'] > 0) {
    audit((int)$me['id'], $me['name'],
          'Weekly top-up run by hand: ' . $r['paid'] . ' paid, ' . CURRENCY . ' ' . $r['total'],
          'wallet_auto', 0, null);
  }
  json_out(['ok' => true] + $r);
}

// ---------------------------------------------------------------------------
//  HOW WELL EACH DISH SELLS
//  Open to customers too: it is the order of a menu, nothing private. The
//  customer screen uses it to put what people actually buy at the top.
// ---------------------------------------------------------------------------
case 'pop': {
  require_role('customer', 'sales', 'admin', 'accounts');
  json_out(['ok' => true, 'sold' => (object)pop_ranks(), 'days' => POP_DAYS]);
}

// ---------------------------------------------------------------------------
//  WHOSE FACE GOES ON WHICH ORDER
//
//  The queue card already has a place for a picture — api.php simply has no
//  picture to put in it, so it sends NULL. A card order is a ZAS worker, and
//  their face is on this server once they have tapped, so the sale screen can
//  fill that place in itself. Asked here rather than in api.php so the file
//  every screen depends on stays untouched.
//
//  Only faces ALREADY on disk are offered: this never calls ZAS, so the queue
//  can never be held up by it.
// ---------------------------------------------------------------------------
case 'faces': {
  require_role('sales', 'admin', 'accounts');
  $ids = array_slice(array_filter(array_map('intval', (array)($_GET['ids'] ?? explode(',', (string)($_GET['o'] ?? ''))))), 0, 60);
  $ids = array_values(array_filter($ids, fn($i) => $i > 0));
  if (!$ids) json_out(['ok' => true, 'faces' => (object)[]]);

  $in = implode(',', $ids);
  $rows = db()->query("SELECT id, zas_emp_id FROM orders WHERE id IN ($in) AND zas_emp_id IS NOT NULL")->fetchAll();
  $out = [];
  foreach ($rows as $r) {
    $emp = (int)$r['zas_emp_id'];
    if (zas_face_state($emp) === 'img') $out[(string)$r['id']] = 'extras_api.php?a=face&id=' . $emp;
  }
  json_out(['ok' => true, 'faces' => (object)$out]);
}

// ---------------------------------------------------------------------------
//  One face, off this server's disk, for signed-in counter staff only. The
//  same few lines as the kiosk's own, repeated on purpose so that neither
//  screen stops working because the other file was not uploaded.
// ---------------------------------------------------------------------------
case 'face': {
  require_role('sales', 'admin', 'accounts');
  $id = (int)($_GET['id'] ?? 0);
  $f  = $id > 0 ? zas_face_path($id) : '';
  if (!$f || !is_file($f)) { http_response_code(404); exit; }
  $bytes = (string)file_get_contents($f);
  $info  = @getimagesizefromstring($bytes);
  header('Content-Type: ' . ($info['mime'] ?? 'image/jpeg'));
  header('Content-Length: ' . strlen($bytes));
  header('Cache-Control: private, max-age=86400');   // a person's photograph: private
  echo $bytes;
  exit;
}

// ---------------------------------------------------------------------------
//  The stock tab's list. Driven by menu_items rather than inventory, the same
//  way the Sales Stock screen is, because a dish that has never been stocked
//  has no inventory row at all — and that dish is exactly the one the counter
//  needs to be able to top up. api.php's sales_today cannot see those, which
//  is why the stock tab asks here instead.
// ---------------------------------------------------------------------------
case 'stock': {
  require_role('sales', 'admin', 'accounts');
  $sk = sales_kitchen_id();
  if (!$sk) json_out(['ok' => true, 'rows' => [], 'max' => TOPUP_MAX]);

  $st = db()->prepare("SELECT m.id AS menu_item_id, COALESCE(i.quantity, 0) AS qty,
                              m.name, NULL AS name_urdu, c.icon AS emoji, m.price
                         FROM menu_items m
                         LEFT JOIN inventory i ON i.menu_item_id = m.id AND i.kitchen_id = ?
                         LEFT JOIN categories c ON c.name = m.category
                        WHERE m.status = 'active'
                        ORDER BY m.name");
  $st->execute([$sk]);
  $rows = $st->fetchAll();

  // The order the cook needs to read it in, owner's words (17 Dec 2026): the
  // ones that have run out first, best-seller first among them, so he can see
  // at a glance what to make next; then everything still in stock, again
  // best-seller first. Name breaks a tie, so the list never jumps about
  // between two dishes that have sold the same amount.
  $sold = pop_ranks();
  usort($rows, function ($a, $b) use ($sold) {
    $ao = ((float)$a['qty'] <= 0) ? 0 : 1;          // 0 = sold out, sorts first
    $bo = ((float)$b['qty'] <= 0) ? 0 : 1;
    if ($ao !== $bo) return $ao <=> $bo;
    $as = $sold[(string)$a['menu_item_id']] ?? 0.0;
    $bs = $sold[(string)$b['menu_item_id']] ?? 0.0;
    if ($as !== $bs) return $bs <=> $as;            // more sold, higher up
    return strcasecmp((string)$a['name'], (string)$b['name']);
  });
  foreach ($rows as &$r) $r['sold'] = (float)($sold[(string)$r['menu_item_id']] ?? 0);
  unset($r);

  json_out(['ok' => true, 'rows' => $rows, 'max' => TOPUP_MAX, 'days' => POP_DAYS]);
}

// ---------------------------------------------------------------------------
//  Put some back. The zero check is made INSIDE the transaction, on a locked
//  row, so two counters pressing at the same moment cannot both pass it and
//  turn 5 into 10.
// ---------------------------------------------------------------------------
case 'topup': {
  $me  = require_role('sales', 'admin', 'accounts');
  $b   = body();
  $mid = (int)($b['menu_item_id'] ?? 0);
  $qty = (int)($b['qty'] ?? 0);

  if ($mid < 1)                            fail('Which dish?');
  if ($qty < 1 || $qty > TOPUP_MAX)        fail('Between 1 and ' . TOPUP_MAX . ' at a time');

  $sk = sales_kitchen_id();
  if (!$sk) fail('There is no sales kitchen set up');

  $d = db();
  $d->beginTransaction();
  try {
    $mi = $d->prepare("SELECT id, name FROM menu_items WHERE id = ? AND status = 'active'");
    $mi->execute([$mid]);
    $dish = $mi->fetch();
    if (!$dish) { $d->rollBack(); fail('That dish is not on the menu'); }

    // The row may not exist at all — a dish never stocked today. Lock it if it
    // does; either way what we are checking is the same thing: is it at zero?
    $st = $d->prepare('SELECT id, quantity FROM inventory WHERE kitchen_id = ? AND menu_item_id = ? FOR UPDATE');
    $st->execute([$sk, $mid]);
    $row = $st->fetch();

    if ($row && (float)$row['quantity'] > 0) {
      $d->rollBack();
      fail($dish['name'] . ' is not finished yet — ' . rtrim(rtrim(number_format((float)$row['quantity'], 2, '.', ''), '0'), '.') . ' left');
    }

    if ($row) {
      // Set rather than add: a row sitting at a negative from some older
      // correction must not quietly swallow the five the counter just made.
      $d->prepare('UPDATE inventory SET quantity = ? WHERE id = ?')->execute([$qty, (int)$row['id']]);
    } else {
      $d->prepare("INSERT INTO inventory (kitchen_id, menu_item_id, item_name, quantity, unit) VALUES (?,?,?,?,'Pcs')")
        ->execute([$sk, $mid, $dish['name'], $qty]);
    }

    $d->commit();
  } catch (Throwable $ex) {
    if ($d->inTransaction()) $d->rollBack();
    fail('Could not add the stock: ' . $ex->getMessage(), 500);
  }

  cache_bump('inventory');   // the sale screen and the counter see it at once
  audit((int)$me['id'], $me['name'], 'Counter top-up: ' . $dish['name'] . ' +' . $qty . ' (made fresh)',
        'inventory', $sk, null);

  json_out(['ok' => true, 'qty' => $qty, 'name' => $dish['name']]);
}

default:
  fail('Unknown action');
}
