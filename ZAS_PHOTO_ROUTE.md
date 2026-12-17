# What the canteen needs from ZAS: one new address for worker faces

**Nothing in the ZAS app changes.** No screen, no existing route, no table, no
migration, no setting. This adds one `case` to the route switch and touches
nothing else. If it is never added, the canteen simply shows each worker's
initials instead of their photo, and everything else carries on exactly as it
does today.

## Why it is needed

The canteen counter shows the worker's face when their card is tapped, so the
cashier can see they are handing food to the right person, and the sale screen
shows it on the order card for the cook.

ZAS keeps those photos in private storage and hands them out only through
`GET /employees/{code}/photo`, which requires a signed-in gatekeeper or HOD.
The canteen has no ZAS user — it is a server talking to a server with the
`canteen_link_key`, which today opens `/canteen/card-check` and nothing else.
So the canteen cannot reach a photo at all. Hence this address.

## The contract the canteen is already written to

    POST /api/v1/index.php?route=/canteen/photos
    X-Link-Key: <the same canteen_link_key as the card check>
    Content-Type: application/json

    { "employee_ids": [12, 34, 56] }

    -> { "ok": true, "photos": { "12": "data:image/webp;base64,…",
                                 "34": null,
                                 "56": "data:image/webp;base64,…" } }

* `null` means "no photo on file". The canteen remembers that and stops asking
  about that person for a week, so nobody is asked for over and over.
* At most 10 ids arrive in one call. The canteen never sends more.
* The reply should name **every** id that was asked about, with `null` where
  there is no photo — otherwise the canteen cannot tell "no photo" from "not
  answered" and will keep asking.
* A small face is all that is wanted — the existing 120×150 thumbnail is
  exactly right. Full-size photos are not needed and would be slower.

## Suggested code, in the style of the card check above it

Goes directly under the existing `/canteen/card-check` case in
`public_html/api/v1/index.php`:

```php
/* THE CANTEEN APP'S WORKER FACES — server to server, no user session.
   Same key as the card check above, and the same small face the Live tab
   already uses, so nothing new is stored or built. Limited to people the
   canteen may actually charge, so the key cannot be used to walk the album.
   Each face sent is still one line in the audit log, exactly as a view from
   a phone is. */
case $method === 'POST' && $route === '/canteen/photos':
    $key = (string) ($GLOBALS['config']['canteen_link_key'] ?? '');
    if (strlen($key) < 32) {
        Http::fail('NOT_SET_UP', 'The canteen link is not switched on.', 503);
    }
    if (!hash_equals($key, (string) ($_SERVER['HTTP_X_LINK_KEY'] ?? ''))) {
        Http::fail('FORBIDDEN', 'Wrong or missing key.', 403);
    }
    $ids = array_slice(array_values(array_unique(array_filter(
        array_map('intval', (array) Http::input('employee_ids', [])),
        static fn(int $i): bool => $i > 0
    ))), 0, 10);
    if ($ids === []) {
        Http::json(['ok' => true, 'photos' => (object) []]);
    }
    // Only employees with the canteen switched on: the canteen has no business
    // with anybody else, and this is what stops the key being a skeleton key.
    $ph    = implode(',', array_fill(0, count($ids), '?'));
    $rows  = Db::all("SELECT employee_id FROM att_emp_cards
                       WHERE employee_id IN ($ph) AND canteen_ok = 1", $ids);
    $may   = array_map('intval', array_column($rows, 'employee_id'));
    $faces = $may === [] ? [] : PhotoService::thumbs($may, 0, 'canteen counter');
    // Answer for every id asked about, so the canteen knows who has no photo
    // and stops asking about them.
    $out = [];
    foreach ($ids as $i) {
        $out[(string) $i] = $faces[$i] ?? null;
    }
    Http::json(['ok' => true, 'photos' => (object) $out]);
    break;
```

### Notes on that code

* `PhotoService::thumbs()` already exists and is already used by the Live tab.
  It makes the 120×150 face once and keeps it in `att_photo_thumbs` while the
  reference photo is current, so a second request never goes back to the
  bucket. Nothing new is cached and no table is added. It also works on a
  server where `att_photo_thumbs` does not exist, so **no migration is needed**.
* The `0` is the actor id for the audit line. `att_audit_logs.actor_id` is
  nullable with no foreign key, so a `0` is harmless — but if you would rather
  the audit line read a true "no user", widen the signature to
  `thumbs(array $ids, ?int $actorId, string $purpose)` and pass `null`. That
  is the only change to an existing file, it is one character, and the canteen
  does not care either way.
* No rate limit is suggested, because the canteen is not a phone: it asks for
  each worker once, ever, and then serves the face off its own disk. A whole
  factory is a few hundred faces in total, fetched ten at a time, once.

## What the canteen does with it

* Asks once per worker, in batches of ten, no faster than one batch every five
  seconds, never while a customer is at the till, and only one run at a time
  across the whole canteen server.
* Keeps each face on the canteen's own server, **outside `public_html`**, so it
  has no web address. It is served only to a signed-in cashier through the
  canteen's own endpoint. A second phone, or a second cashier signing in,
  downloads nothing again.
* Waits at most 8 seconds for a reply and gives up quietly. A slow or missing
  ZAS never holds up an order; the counter shows initials and carries on.

## Switching it on, once the route exists

One line in the canteen's `config.php` — nothing on the ZAS side:

    define('ZAS_PHOTO_URL', 'https://invoice.thqlinen.com/api/v1/index.php?route=/canteen/photos');

Until that line is there the canteen never sends a single request.

## How it was tested on the canteen side

The whole canteen half is built and tested already, against a stand-in written
to exactly this contract: 32 server-side checks and 25 in a real browser,
including that a worker with no photo falls back to initials, that the faces
folder cannot be reached from the web by any path, and that a second phone
causes no second download — one download before, one after.
