<?php
// ============================================================================
//  ZAS Canteen — weekly wallet amount
// ============================================================================
//  A plan an admin sets up once: "every Friday, Ali starts the week with
//  PKR 2,000", or the same for every customer.
//
//  EACH WEEK STARTS FRESH (owner, 27 Dec 2026). Whatever is left from the old
//  week is cleared and the wallet becomes exactly the planned amount. Nothing
//  is carried forward, and a week somebody was away does not add up: they get
//  one week's amount, not two. That includes money an admin added by hand
//  during the week; it lasts until the next week starts.
//
//  Manual top-up works beside this at any time, admin only.
//
//  Clearing money is not something to do by surprise, so:
//    * a plan does nothing before its start_on date, which is always the next
//      time its day comes round, never the middle of a week;
//    * a customer's own plan wins over the "all customers" one;
//    * card workers (users.zas_emp_id) are never included. Their food goes on
//      ZAS pay and their canteen wallet is meant to stay at zero;
//    * one customer cannot be started twice in the same week. The person's row
//      is locked first, and UNIQUE (customer_id, week_key) backs that up.
//
//  This is a library; opening it in a browser shows nothing.
// ============================================================================

require_once __DIR__ . '/lib.php';

/** The date this week began, for a plan on this weekday (1 = Mon … 7 = Sun). */
function wauto_week_key(int $dow, ?int $now = null): string {
  $now  = $now ?? time();
  $back = ((int)date('N', $now) - $dow + 7) % 7;
  return date('Y-m-d', strtotime("-$back days", $now));
}

/** The next date this weekday falls on. Today counts unless $afterToday. */
function wauto_next_day(int $dow, bool $afterToday = false, ?int $now = null): string {
  $now = $now ?? time();
  $fwd = ($dow - (int)date('N', $now) + 7) % 7;
  if ($fwd === 0 && $afterToday) $fwd = 7;
  return date('Y-m-d', strtotime("+$fwd days", $now));
}

/**
 * Start the week for everybody whose week has come round and has not been
 * started yet. One small query when no plan exists, one per plan otherwise.
 * Never throws: a wallet plan must not stop a dish being sold.
 *
 * @param bool $early start this week now even if a plan has not reached its
 *                    start date yet (the admin's "Start this week now")
 * @return array{paid:int,total:float,cleared:float,rules:int,errors:list<string>}
 */
function wauto_run(?int $actorId = null, bool $early = false, ?int $now = null): array {
  $out = ['paid' => 0, 'total' => 0.0, 'cleared' => 0.0, 'rules' => 0, 'errors' => []];
  $now = $now ?? time();
  try {
    $d = db();
    // A customer's own plan before the "all customers" one.
    $rules = $d->query('SELECT * FROM wallet_auto WHERE active = 1 ORDER BY customer_id IS NULL, id')->fetchAll();
  } catch (Throwable $e) {
    return $out;                      // migration not run yet: nothing to do
  }

  $today = date('Y-m-d', $now);
  foreach ($rules as $r) {
    $out['rules']++;
    $week = wauto_week_key((int)$r['day_of_week'], $now);
    if (!$early && $week < $r['start_on']) continue;

    try {
      $sql = "SELECT u.id FROM users u
               WHERE u.role = 'customer' AND u.status = 'active' AND u.zas_emp_id IS NULL
                 AND NOT EXISTS (SELECT 1 FROM wallet_auto_runs x
                                  WHERE x.customer_id = u.id AND x.week_key >= ?)";
      $arg = [$week];
      if ($r['customer_id'] !== null) {
        $sql .= ' AND u.id = ?';
        $arg[] = (int)$r['customer_id'];
      } else {
        // Leave out anyone with a plan of their own, once that plan has begun.
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM wallet_auto o
                                   WHERE o.customer_id = u.id AND o.active = 1 AND o.start_on <= ?)';
        $arg[] = $early ? '9999-12-31' : $today;
      }
      $st = $d->prepare($sql);
      $st->execute($arg);
      $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
      $out['errors'][] = 'plan ' . $r['id'] . ': ' . $e->getMessage();
      continue;
    }

    foreach ($ids as $cid) {
      try {
        $old = wauto_start_week($d, $r, (int)$cid, $week, $actorId);
        if ($old === null) continue;          // somebody else just did it
        $out['paid']++;
        $out['total']   += (float)$r['amount'];
        $out['cleared'] += max(0.0, $old);
      } catch (Throwable $e) {
        if ($d->inTransaction()) $d->rollBack();
        $out['errors'][] = "customer $cid: " . $e->getMessage();
      }
    }
  }
  foreach ($out['errors'] as $e) error_log('weekly wallet: ' . $e);
  return $out;
}

/**
 * One customer's new week: clear what is left, then put in the planned amount.
 * All in one transaction, so it either happens completely or not at all.
 * @return float|null the old balance, or null if this week was already started
 */
function wauto_start_week(PDO $d, array $rule, int $cid, string $week, ?int $actorId): ?float {
  $amount = round((float)$rule['amount'], 2);
  $d->beginTransaction();

  // The person first. An order or a manual top-up locks this same row, so
  // nothing can slip in between reading the balance and replacing it.
  $st = $d->prepare('SELECT wallet FROM users WHERE id = ? FOR UPDATE');
  $st->execute([$cid]);
  $bal = $st->fetchColumn();
  $st = $d->prepare('SELECT 1 FROM wallet_auto_runs WHERE customer_id = ? AND week_key >= ? LIMIT 1');
  $st->execute([$cid, $week]);
  if ($bal === false || $st->fetchColumn()) { $d->rollBack(); return null; }
  $bal = round((float)$bal, 2);

  $d->prepare('INSERT INTO wallet_auto_runs (rule_id, customer_id, week_key, amount, cleared) VALUES (?,?,?,?,?)')
    ->execute([(int)$rule['id'], $cid, $week, $amount, max(0.0, $bal)]);
  $d->prepare('UPDATE users SET wallet = ? WHERE id = ?')->execute([$amount, $cid]);

  // Two plain lines in the customer's ledger, so the statement still adds up
  // and anybody asking where the old money went can see it.
  $log = $d->prepare('INSERT INTO wallet_topups (customer_id, amount, type, note, created_by) VALUES (?,?,?,?,?)');
  if ($bal > 0) $log->execute([$cid, $bal, 'deduct', 'Weekly: old balance cleared', $actorId]);
  $log->execute([$cid, $bal < 0 ? round($amount - $bal, 2) : $amount, 'topup',
                 'Weekly amount, week from ' . date('j M Y', strtotime($week)), $actorId]);
  $d->commit();
  return $bal;
}

/** When a plan last ran and when it runs next, for the admin screen. */
function wauto_when(array $rule, ?int $now = null): array {
  $week = wauto_week_key((int)$rule['day_of_week'], $now);
  $st = db()->prepare('SELECT MAX(ran_at) AS last, MAX(week_key) AS wk FROM wallet_auto_runs WHERE rule_id = ?');
  $st->execute([(int)$rule['id']]);
  $r = $st->fetch();
  $next = date('Y-m-d', strtotime($week . ' +7 days'));
  if ($rule['start_on'] > $week)                             $next = max($rule['start_on'], $r['wk'] ? date('Y-m-d', strtotime($r['wk'] . ' +7 days')) : '');
  elseif ($r['wk'] === null || $r['wk'] < $week)             $next = $week;      // due, waiting for the next use
  return ['last' => $r['last'], 'next' => $next, 'due_now' => (int)$rule['active'] === 1 && $next <= date('Y-m-d', $now ?? time())];
}
