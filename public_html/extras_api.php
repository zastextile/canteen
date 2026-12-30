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
//    auto_*  the admin's weekly wallet plans
//    access_*  which customers the canteen manager may top up, set by admin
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
//    * At most 5, and ONCE A DAY for each dish (owner, 27 Dec 2026). When those
//      are sold it stays finished until the manager or admin adds more. Every
//      add is in inv_allocations and in the audit log with who pressed it.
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
require_once __DIR__ . '/wallet_auto.php';  // the weekly wallet plans

const TOPUP_MAX = 5;   // most the counter may add in one press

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

// What each dish sold: today, and since the canteen opened. Pieces handed out
// (free ones too) and rupees taken. Cancelled and reversed orders do not count.
// Everything before today is kept for ten minutes; today is always fresh.
function dish_sales(): array {
  $q = function (string $when): array {
    $out = [];
    foreach (db()->query("SELECT oi.menu_item_id id, SUM(oi.quantity) n, SUM(CASE WHEN oi.is_comp = 1 THEN 0 ELSE oi.subtotal END) rs
                            FROM orders o JOIN order_items oi ON oi.order_id = o.id
                           WHERE o.created_at $when AND o.status NOT IN ('Cancelled','Reversed') AND oi.menu_item_id IS NOT NULL
                           GROUP BY oi.menu_item_id") as $r) $out[(string)(int)$r['id']] = [(float)$r['n'], (float)$r['rs']];
    return $out;
  };
  return ['today' => $q('>= CURDATE()'),
          'before' => cache_remember('dishsales:' . date('Y-m-d'), 600, fn() => $q('< CURDATE()')) ?: []];
}

// What the counter itself has added today: [dish name => how many]. Only the
// sales role adds from this screen; the manager and admin use Allocate, so a row
// by a sales login is a counter add.
function counter_adds(int $kitchen): array {
  $st = db()->prepare("SELECT a.item_name, SUM(a.quantity) FROM inv_allocations a
                         JOIN users u ON u.id = a.allocated_by AND u.role = 'sales'
                        WHERE a.kitchen_id = ? AND a.created_at >= CURDATE() GROUP BY a.item_name");
  $st->execute([$kitchen]);
  return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

$a = $_GET['a'] ?? '';
// Reads, fetched with a plain GET and so without a CSRF token. Each one still
// checks the role; auto_list and access_list are admin-only.
$READ = ['stock', 'faces', 'face', 'pop', 'auto_list', 'access_list'];
if (!in_array($a, $READ, true)) check_csrf();

switch ($a) {

// ---------------------------------------------------------------------------
//  THE WEEKLY WALLET PLANS — admin only, every one of them.
//  A plan says who, which day and how much. What it does is in wallet_auto.php.
// ---------------------------------------------------------------------------
case 'auto_list': {
  require_role('admin');
  try {
    $rows = db()->query("SELECT a.*, u.name AS customer_name
                           FROM wallet_auto a LEFT JOIN users u ON u.id = a.customer_id
                          ORDER BY a.active DESC, a.customer_id IS NOT NULL, a.id")->fetchAll();
  } catch (PDOException $e) {
    fail($e->getCode() === '42S02' ? 'the tables are not there yet, run migration_wallet_auto.sql in Database Manager'
                                   : 'database error', 500);
  }
  foreach ($rows as &$r) {
    $r['who']    = $r['customer_id'] === null ? 'All customers' : (string)$r['customer_name'];
    $r['amount'] = (float)$r['amount'];
    $r['active'] = (int)$r['active'];
    $r += wauto_when($r);
  }
  unset($r);
  // Card workers are left out: their food goes on ZAS pay, not on a wallet.
  $cust = db()->query("SELECT id, name, wallet FROM users
                        WHERE role = 'customer' AND status = 'active' AND zas_emp_id IS NULL ORDER BY name")->fetchAll();
  $starts = [];
  for ($i = 1; $i <= 7; $i++) $starts[$i] = wauto_next_day($i);
  json_out(['ok' => true, 'rows' => $rows, 'customers' => $cust, 'today' => date('Y-m-d'), 'starts' => $starts]);
}

case 'auto_save': {
  $me   = require_role('admin');
  $b    = body();
  $id   = (int)($b['id'] ?? 0);
  $all  = !empty($b['all_customers']);
  $cid  = $all ? null : (int)($b['customer_id'] ?? 0);
  $amt  = round((float)($b['amount'] ?? 0), 2);
  $dow  = (int)($b['day_of_week'] ?? 0);
  $note = mb_substr(trim((string)($b['note'] ?? '')), 0, 200) ?: null;

  if ($amt <= 0)            fail('Give an amount above zero');
  if ($amt > 1000000)       fail('That amount looks wrong, please check it');
  if ($dow < 1 || $dow > 7) fail('Pick a day of the week');
  if (!$all) {
    $c = db()->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'customer' AND status = 'active' AND zas_emp_id IS NULL");
    $c->execute([$cid]);
    if (!$c->fetchColumn()) fail('Pick a customer, or choose all of them');
  }
  // One plan each. Two for the same person would be two answers to one question.
  $c = db()->prepare('SELECT 1 FROM wallet_auto WHERE customer_id <=> ? AND id <> ?');
  $c->execute([$cid, $id]);
  if ($c->fetchColumn()) fail(($all ? 'There is already a plan for all customers' : 'This customer already has a plan') . ', edit that one');

  $start = wauto_next_day($dow);
  if ($id > 0) {
    $c = db()->prepare('SELECT * FROM wallet_auto WHERE id = ?');
    $c->execute([$id]);
    $was = $c->fetch();
    if (!$was) fail('That plan is no longer there');
    // Only a change of day or person moves the start. A new amount simply
    // applies from the next week, and this week is left as it is.
    if ((int)$was['day_of_week'] === $dow && $was['customer_id'] == $cid) $start = $was['start_on'];
    db()->prepare('UPDATE wallet_auto SET customer_id=?, amount=?, day_of_week=?, start_on=?, note=? WHERE id=?')
        ->execute([$cid, $amt, $dow, $start, $note, $id]);
  } else {
    db()->prepare('INSERT INTO wallet_auto (customer_id, amount, day_of_week, start_on, note, created_by) VALUES (?,?,?,?,?,?)')
        ->execute([$cid, $amt, $dow, $start, $note, (int)$me['id']]);
    $id = (int)db()->lastInsertId();
  }
  audit((int)$me['id'], $me['name'], 'Weekly wallet plan: ' . ($all ? 'all customers' : 'customer ' . $cid)
        . ' ' . CURRENCY . ' ' . $amt . ' from ' . $start, 'wallet_auto', $id, null);
  json_out(['ok' => true, 'id' => $id, 'start_on' => $start]);
}

case 'auto_toggle': {
  $me = require_role('admin');
  $id = (int)(body()['id'] ?? 0);
  $c  = db()->prepare('SELECT * FROM wallet_auto WHERE id = ?');
  $c->execute([$id]);
  $r  = $c->fetch();
  if (!$r) fail('That plan is no longer there');
  $on = (int)$r['active'] === 1 ? 0 : 1;
  // Switched back on, it waits for its next day instead of clearing wallets now.
  db()->prepare('UPDATE wallet_auto SET active = ?, start_on = ? WHERE id = ?')
      ->execute([$on, $on ? wauto_next_day((int)$r['day_of_week']) : $r['start_on'], $id]);
  audit((int)$me['id'], $me['name'], 'Weekly wallet plan switched ' . ($on ? 'on' : 'off'), 'wallet_auto', $id, null);
  json_out(['ok' => true, 'active' => $on]);
}

case 'auto_delete': {
  $me = require_role('admin');
  $id = (int)(body()['id'] ?? 0);
  // The plan goes. What it already did stays in the ledger: that money moved.
  db()->prepare('DELETE FROM wallet_auto WHERE id = ?')->execute([$id]);
  audit((int)$me['id'], $me['name'], 'Weekly wallet plan removed', 'wallet_auto', $id, null);
  json_out(['ok' => true]);
}

// Start this week now, without waiting for the day. Anyone whose week has
// already started is left alone, so pressing it twice changes nothing.
case 'auto_run': {
  $me = require_role('admin');
  $r  = wauto_run((int)$me['id'], true);
  if ($r['paid'] > 0)
    audit((int)$me['id'], $me['name'], 'Weekly wallet started by hand: ' . $r['paid'] . ' customers, '
          . CURRENCY . ' ' . $r['cleared'] . ' cleared, ' . CURRENCY . ' ' . $r['total'] . ' given', 'wallet_auto', 0, null);
  json_out(['ok' => true] + $r);
}

// ---------------------------------------------------------------------------
//  WHICH CUSTOMERS THE CANTEEN MANAGER MAY TOP UP — set by admin, one tick each.
//  The manager is whoever has the accounts role. api.php enforces it.
// ---------------------------------------------------------------------------
case 'access_list': {
  require_role('admin');
  try {
    $rows = db()->query("SELECT u.id, u.name, u.username, COALESCE(a.can_topup,0) AS can_topup
                           FROM users u LEFT JOIN accounts_customers a ON a.customer_id = u.id
                          WHERE u.role = 'customer' AND u.status = 'active' AND u.zas_emp_id IS NULL ORDER BY u.name")->fetchAll();
  } catch (PDOException $e) {
    fail($e->getCode() === '42S02' ? 'the tables are not there yet, run migration_wallet_auto.sql in Database Manager'
                                   : 'database error', 500);
  }
  $who = db()->query("SELECT name FROM users WHERE role = 'accounts' AND status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
  json_out(['ok' => true, 'rows' => $rows, 'managers' => $who]);
}

// The whole list as ticked on the screen replaces the old one, in one step.
case 'access_save': {
  $me  = require_role('admin');
  $ok  = array_map('intval', db()->query("SELECT id FROM users WHERE role = 'customer' AND zas_emp_id IS NULL")->fetchAll(PDO::FETCH_COLUMN));
  $ids = array_values(array_intersect($ok, array_map('intval', (array)(body()['topup'] ?? []))));
  $d = db();
  $d->beginTransaction();
  try {
    $d->exec('DELETE FROM accounts_customers');
    $st = $d->prepare('INSERT INTO accounts_customers (customer_id, can_topup) VALUES (?,1)');
    foreach ($ids as $i) $st->execute([$i]);
    $d->commit();
  } catch (Throwable $e) {
    if ($d->inTransaction()) $d->rollBack();
    error_log('manager top-up: ' . $e->getMessage());
    fail('Could not save, nothing was changed', 500);
  }
  audit((int)$me['id'], $me['name'], 'Manager top-up: ' . count($ids) . ' customers allowed', 'accounts_customers', null, null);
  json_out(['ok' => true, 'topup' => count($ids)]);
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

  $rows = dish_rows("SELECT m.id AS menu_item_id, COALESCE(i.quantity, 0) AS qty,
                              m.name, m.name_urdu, c.icon AS emoji, m.price
                         FROM menu_items m
                         LEFT JOIN inventory i ON i.menu_item_id = m.id AND i.kitchen_id = ?
                         LEFT JOIN categories c ON c.name = m.category
                        WHERE m.status = 'active'
                        ORDER BY m.name", [$sk]);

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
  $ds = dish_sales();
  $added = counter_adds($sk);
  foreach ($rows as &$r) {
    $k = (string)$r['menu_item_id'];
    $t = $ds['today'][$k] ?? [0, 0];
    $b = $ds['before'][$k] ?? [0, 0];
    $r += ['today_qty' => $t[0], 'today_rs' => $t[1], 'total_qty' => $t[0] + $b[0], 'total_rs' => $t[1] + $b[1],
           'added' => $added[$r['name']] ?? 0];
  }
  unset($r);
  $day = db()->query("SELECT COUNT(*) orders, COALESCE(SUM(total),0) rs FROM orders
                       WHERE created_at >= CURDATE() AND status NOT IN ('Cancelled','Reversed')")->fetch();

  json_out(['ok' => true, 'rows' => $rows, 'max' => TOPUP_MAX,
            'today' => ['orders' => (int)$day['orders'], 'rs' => (float)$day['rs'], 'qty' => array_sum(array_column($ds['today'], 0))]]);
}

// ---------------------------------------------------------------------------
//  Put some back. The zero check is made INSIDE the transaction, on a locked
//  row, so two counters pressing at the same moment cannot both pass it and
//  turn 5 into 10.
// ---------------------------------------------------------------------------
case 'topup': {
  $me  = require_role('sales');     // the manager and admin have Allocate, with no limit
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
    $mi = $d->prepare("SELECT id, name FROM menu_items WHERE id = ? AND status = 'active' FOR UPDATE");   // one press at a time per dish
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

    if (!empty(counter_adds($sk)[$dish['name']])) {
      $d->rollBack();
      fail($dish['name'] . ' was already added once today. Ask the manager for more');
    }

    if ($row) {
      // Set rather than add: a row sitting at a negative from some older
      // correction must not quietly swallow the five the counter just made.
      $d->prepare('UPDATE inventory SET quantity = ? WHERE id = ?')->execute([$qty, (int)$row['id']]);
    } else {
      $d->prepare("INSERT INTO inventory (kitchen_id, menu_item_id, item_name, quantity, unit) VALUES (?,?,?,?,'Pcs')")
        ->execute([$sk, $mid, $dish['name'], $qty]);
    }

    // In the same step as the stock, so the once-a-day rule cannot be missed, and
    // the Daily Stock Movement report counts these too.
    $d->prepare("INSERT INTO inv_allocations (kitchen_id, item_name, quantity, unit, allocated_by) VALUES (?,?,?,'Pcs',?)")
      ->execute([$sk, $dish['name'], $qty, (int)$me['id']]);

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
