<?php
// ============================================================================
//  ZAS Canteen — automatic weekly wallet top-up
// ============================================================================
//  A standing instruction an admin sets up once: "every Monday, put PKR 2,000
//  in Ali's wallet", or "every Friday, bring every customer up to PKR 1,000".
//  Manual top-up is untouched and still works exactly as it did.
//
//  THE ONE RULE THIS FILE EXISTS TO KEEP: nobody is ever paid twice for the
//  same week. That is not left to careful code — every payment writes a row in
//  wallet_auto_runs under a UNIQUE key of (rule, customer, week), so a second
//  attempt is refused by the database itself, whether it comes a second later
//  from another browser or a month later from a cron job.
//
//  Nothing here is reachable from the web: it is a library. extras_api.php
//  offers it to the admin screen, and tools/run_autotopup.php runs it from
//  the command line or a Cloudways cron job.
// ============================================================================

require_once __DIR__ . '/lib.php';

/**
 * The date of a rule's own weekday, in the week we are in now.
 *
 * A rule for Friday, read on a Sunday, belongs to the Friday just gone. Read
 * on a Thursday, it belongs to the Friday a week ago — which was already paid,
 * so nothing happens. That is what keeps "once a week" honest without storing
 * a schedule.
 *
 * @param int $dow 1 = Monday ... 7 = Sunday
 */
function wauto_week_key(int $dow, ?int $now = null): string {
  $now  = $now ?? time();
  $back = ((int)date('N', $now) - $dow + 7) % 7;      // days since that weekday
  return date('Y-m-d', strtotime("-$back days", $now));
}

/** Is anything set up at all? One count on a tiny table — cheap enough to ask
 *  on an ordinary page load, and it answers no on almost every canteen. */
function wauto_any(): bool {
  static $any = null;
  if ($any !== null) return $any;
  try {
    return $any = (bool)db()->query('SELECT 1 FROM wallet_auto WHERE active = 1 LIMIT 1')->fetchColumn();
  } catch (Throwable $e) {
    return $any = false;        // migration not run yet: simply nothing to do
  }
}

/**
 * Pay whatever is owed and not yet paid.
 *
 * Safe to call as often as you like: on an ordinary request it does one small
 * query and returns. Never throws — a wallet top-up must not be the thing that
 * takes a page down — and a failure on one customer does not stop the rest.
 *
 * @return array{paid:int, total:float, skipped:int, rules:int, errors:list<string>}
 */
function wauto_run(?int $now = null, ?int $actorId = null): array {
  $out = ['paid' => 0, 'total' => 0.0, 'skipped' => 0, 'rules' => 0, 'errors' => []];
  if (!wauto_any()) return $out;

  $now = $now ?? time();
  $d   = db();

  try {
    $rules = $d->query('SELECT * FROM wallet_auto WHERE active = 1 ORDER BY id')->fetchAll();
  } catch (Throwable $e) {
    $out['errors'][] = 'could not read the rules: ' . $e->getMessage();
    return $out;
  }

  foreach ($rules as $r) {
    $week = wauto_week_key((int)$r['day_of_week'], $now);
    $out['rules']++;

    // Who this rule is for. No customer id means everyone active, so somebody
    // taken on last week is included without the rule being touched.
    try {
      if ($r['customer_id'] === null) {
        $people = $d->query("SELECT id, wallet FROM users WHERE role = 'customer' AND status = 'active'")->fetchAll();
      } else {
        $st = $d->prepare("SELECT id, wallet FROM users WHERE id = ? AND role = 'customer' AND status = 'active'");
        $st->execute([(int)$r['customer_id']]);
        $people = $st->fetchAll();
      }
    } catch (Throwable $e) {
      $out['errors'][] = 'rule ' . $r['id'] . ': ' . $e->getMessage();
      continue;
    }

    foreach ($people as $p) {
      $cid = (int)$p['id'];
      $res = wauto_pay($d, (int)$r['id'], $cid, (float)$r['amount'], (string)$r['mode'],
                       $week, (string)($r['note'] ?? ''), $actorId);
      if ($res === 'paid')      { $out['paid']++; }      // the amount is read back below
      elseif ($res === 'done')  { $out['skipped']++; }
      else                      { $out['errors'][] = "customer $cid: $res"; }
    }
  }
  // The amounts are read back rather than summed above, so the figure shown is
  // what the ledger actually holds and not what we believe we wrote.
  if ($out['paid'] > 0) {
    try {
      $st = $d->prepare('SELECT COALESCE(SUM(amount),0) FROM wallet_auto_runs WHERE ran_at >= ?');
      $st->execute([date('Y-m-d H:i:s', $now - 5)]);
      $out['total'] = (float)$st->fetchColumn();
    } catch (Throwable $e) { /* the count is still right */ }
  }
  return $out;
}

/**
 * One customer, one rule, one week. Returns 'paid', 'done' (already had it),
 * or a message explaining why not.
 */
function wauto_pay(PDO $d, int $ruleId, int $cid, float $amount, string $mode,
                   string $week, string $note, ?int $actorId): string {
  try {
    $d->beginTransaction();

    // Claim the week FIRST. If this row already exists the unique key refuses
    // it and we stop here, having touched no money. Claiming before paying is
    // what makes a crash halfway through safe: the worst case is a claimed
    // week with no payment, which is visible, rather than a payment nobody
    // recorded, which is not.
    $ins = $d->prepare('INSERT INTO wallet_auto_runs (rule_id, customer_id, week_key, amount) VALUES (?,?,?,0)');
    try {
      $ins->execute([$ruleId, $cid, $week]);
    } catch (PDOException $e) {
      $d->rollBack();
      if ((string)$e->getCode() === '23000') return 'done';   // already paid this week
      throw $e;
    }
    $runId = (int)$d->lastInsertId();

    // Lock the person's row, then work out what they are actually owed.
    $st = $d->prepare('SELECT wallet FROM users WHERE id = ? FOR UPDATE');
    $st->execute([$cid]);
    $bal = $st->fetchColumn();
    if ($bal === false) { $d->rollBack(); return 'no such customer'; }

    $give = $mode === 'upto' ? max(0.0, $amount - (float)$bal) : $amount;
    $give = round($give, 2);

    if ($give > 0) {
      $d->prepare('UPDATE users SET wallet = wallet + ? WHERE id = ?')->execute([$give, $cid]);
      // The same ledger the manual top-up writes to, so the money shows up in
      // every existing report and on the customer's own history with no change
      // to any of them.
      $d->prepare('INSERT INTO wallet_topups (customer_id, amount, type, note, created_by) VALUES (?,?,?,?,?)')
        ->execute([$cid, $give, 'topup',
                   'Automatic weekly' . ($note !== '' ? ' — ' . $note : '') . ' (' . $week . ')',
                   $actorId]);
    }
    $d->prepare('UPDATE wallet_auto_runs SET amount = ? WHERE id = ?')->execute([$give, $runId]);

    $d->commit();
    if ($give > 0) cache_bump('users');
    return 'paid';
  } catch (Throwable $e) {
    if ($d->inTransaction()) $d->rollBack();
    return $e->getMessage();
  }
}

/**
 * What a rule will do next, for the admin screen: when it last paid and when
 * it is next due, in plain words.
 * @return array{last:?string, next:string, due_now:bool}
 */
function wauto_when(array $rule, ?int $now = null): array {
  $now  = $now ?? time();
  $week = wauto_week_key((int)$rule['day_of_week'], $now);
  $last = null;
  try {
    $st = $d2 = db()->prepare('SELECT MAX(ran_at) FROM wallet_auto_runs WHERE rule_id = ?');
    $st->execute([(int)$rule['id']]);
    $last = $st->fetchColumn() ?: null;
  } catch (Throwable $e) { /* no runs table yet */ }

  // Due now if this week's turn has arrived and nobody has been paid for it.
  $dueNow = false;
  try {
    $st = db()->prepare('SELECT 1 FROM wallet_auto_runs WHERE rule_id = ? AND week_key = ? LIMIT 1');
    $st->execute([(int)$rule['id'], $week]);
    $dueNow = !$st->fetchColumn();
  } catch (Throwable $e) { /* ignore */ }

  $next = $dueNow ? 'now' : date('D j M', strtotime($week . ' +7 days'));
  return ['last' => $last, 'next' => $next, 'due_now' => $dueNow && (int)$rule['active'] === 1];
}
