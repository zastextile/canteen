# What the canteen needs from ZAS: one new address, the canteen worker list

**Nothing that exists in ZAS changes.** No screen, no table, no migration, no
setting. This adds one `case` to the route switch and touches nothing else. It
only reads. If it is never added, the canteen keeps working: each worker is
remembered at their first card tap instead.

## Why

A card tap at the canteen counter has to open at once. The canteen keeps a copy
of the last answer for each card, opens the screen from it, and asks
`/canteen/card-check` in the background as before. An order is still never saved
without a yes from ZAS that is less than two minutes old.

With this address the canteen can also fetch new workers, changed limits and
removed workers in one go, each morning and when somebody presses "Sync workers".

## The contract

    POST /api/v1/index.php?route=/canteen/workers
    X-Link-Key: <the same canteen_link_key as the card check>

    -> { "ok": true, "workers": [
           { "card": "<card_hash, 64 hex>", "employee_id": 12, "code": "620",
             "name": "…", "department": "…", "weekly_limit": 100000 } ] }

* Only workers the card check would answer `allowed: true` for: card linked,
  canteen on, still active.
* `weekly_limit` in whole paisa, the same as the card check.
* Called a few times a day at most.

## The code

Goes directly under the existing `/canteen/photos` case in
`public_html/api/v1/index.php`:

```php
        /* THE CANTEEN COUNTER'S WORKER LIST — server to server, same key lock as the card
           check. Everyone the card check would say yes to, in one read, so the counter can
           open a card at once. It changes nothing. */
        case $method === 'POST' && $route === '/canteen/workers':
            $key = (string) ($GLOBALS['config']['canteen_link_key'] ?? '');
            if (strlen($key) < 32) {
                Http::fail('NOT_SET_UP', 'The canteen link is not switched on.', 503);
            }
            if (!hash_equals($key, (string) ($_SERVER['HTTP_X_LINK_KEY'] ?? ''))) {
                Http::fail('FORBIDDEN', 'Wrong or missing key.', 403);
            }
            if (!CardService::ready()) {
                Http::fail('NOT_READY', 'Cards are not set up on the server yet.', 503);
            }
            $workers = Db::all('SELECT c.card_hash AS card, e.id AS employee_id, e.code, e.full_name AS name, d.name AS department, '
                . (CardService::hasLimit() ? 'c.weekly_limit_paisa' : CardService::DEFAULT_LIMIT) . ' AS weekly_limit
                  FROM att_emp_cards c JOIN att_employees e ON e.id = c.employee_id JOIN att_departments d ON d.id = e.department_id
                 WHERE c.card_hash IS NOT NULL AND c.canteen_ok = 1 AND e.active = 1 ORDER BY e.id');
            foreach ($workers as &$w) {
                $w['employee_id'] = (int) $w['employee_id'];
                $w['weekly_limit'] = (int) $w['weekly_limit'];
            }
            unset($w);
            Http::json(['ok' => true, 'workers' => $workers]);
            break;
```

Nothing to set on the canteen side: it finds this address from the card check's.
