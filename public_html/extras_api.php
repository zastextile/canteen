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

require_once __DIR__ . '/zas_link.php';   // which requires lib.php; brings the face cache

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
$READ = ['stock', 'faces', 'face', 'pop'];
if (!in_array($a, $READ, true)) check_csrf();

switch ($a) {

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
