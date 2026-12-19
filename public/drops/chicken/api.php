<?php
/**
 * Chicken — API
 * ==============
 *
 * A Dutch auction. One lot. The price starts high and falls on a clock; the
 * first person to claim it pays whatever it says at that instant. Reach the
 * floor with nobody claiming and the drop expires unsold.
 *
 * Why this is not the auction with the numbers reversed: an ascending auction
 * is a contest of willingness to pay, and it rewards patience — the right play
 * is to wait and answer. A descending one is a contest of nerve, and it
 * punishes patience: every second you wait the price improves and the odds of
 * it still being there get worse. Same room, same figures, opposite instinct.
 *
 * Endpoints (all under api.php?action=…):
 *   GET  current    → the live drop, the price right now, the room, the pool
 *   GET  catalog    → every available head, build, legs and item
 *   GET  pulse      → tiny change-signature for polling
 *   GET  history    → finished drops from v_drop_log
 *   POST register   → { name, email, hat, build, shoes, item } → { token }
 *                     Returning buyer: add their { token } to restyle. Without
 *                     it the link is EMAILED and the reply says only that. An
 *                     email address is not proof of identity.
 *   POST setup_card → { token } → not part of this release: answers 501 (README, "Taking money")
 *   POST me         → { token } → this buyer's own state
 *   POST take       → { token } → claim it at the current price. Charged now.
 *   POST alert      → { token, amount|null } → email me when it reaches this
 *
 *   POST new_drop    → open a drop                                   (admin)
 *   POST update_drop → change the live drop's ladder or copy         (admin)
 *   POST cancel_drop → pull it; nobody is charged                    (admin)
 *   POST bar_buyer   → { buyer_id, barred }                          (admin)
 *   POST retry_charge→ charge the claimer again after a failure      (admin)
 *   POST notify      → re-send the notices for the last finished drop(admin)
 *   GET  admin_state → the drawer's whole view, secrets included     (admin)
 *   GET  selfcheck   → everything that must be true before money moves
 *
 * Admin calls need:  X-Admin-Token: <ADMIN_TOKEN>
 *
 * ---------------------------------------------------------------------------
 * THE TWO RULES THIS FILE EXISTS TO ENFORCE
 *
 * 1. THE PRICE IS DERIVED FROM THE CLOCK, NEVER STORED AND NEVER TRUSTED FROM
 *    THE BROWSER. priceNow() is the only authority. The page runs the same
 *    arithmetic so the number ticks without polling, but what the buyer is
 *    charged is what the server computes at the instant the claim lands.
 *
 *    This is safe in one direction only, which is the direction that matters:
 *    the price can only fall, so a server recomputation can only ever charge
 *    LESS than the browser was showing. A buyer is never surprised upward.
 *
 * 2. EXACTLY ONE PERSON CAN CLAIM. Two clicks in the same millisecond are the
 *    normal case here, not the edge case, because everyone is watching the
 *    same number cross the same threshold. The whole race is settled by one
 *    conditional UPDATE — see take(). No SELECT-then-UPDATE, no application
 *    lock, no "check if it is still available" round trip, all three of which
 *    lose the race they are trying to win.
 * ---------------------------------------------------------------------------
 */

declare(strict_types=1);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit(json_encode(['error' => 'config.php is missing. Copy config.sample.php to config.php and fill it in.']));
}
require_once __DIR__ . '/config.php';

/* ---- SHARED CORE ---------------------------------------------------------
 * db(), body(), fail(), audit(), money(), toCents(), the payment seam, the
 * catalog reader, the clock formatters and mail all live in
 * /includes/drops/core.php — one copy for every app under /drops/.
 */
define('DROP_KEY',               'chicken');
define('DROP_AUDIT',             'drp_audit');
define('DROP_AUDIT_FK',          'drop_id');
define('DROP_AUDIT_IP_PACKED',   false);
define('DROP_SLUGS_WITH_RETIRED', true);
define('DROP_CATALOG_KEY',       'slug');
require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/pool.php';
require_once __DIR__ . '/../../includes/drops/remind.php';

/* Photographs and one clip per drop. The shared helpers need to be told where
   this app keeps them and what its ceilings are. */
define('DROP_MEDIA_DIR',   __DIR__ . '/shot');
define('DROP_MEDIA_URL',   'shot/');
define('DROP_PHOTO_MAX',   5);
define('DROP_PHOTO_BYTES', 4 * 1024 * 1024);
define('DROP_VIDEO_BYTES', 64 * 1024 * 1024);
require_once __DIR__ . '/../../includes/drops/media.php';
require_once __DIR__ . '/../../includes/drops/hidden.php';
/* While this app is hidden, reads stay open (your admin.php preview
   fetches state with plain GETs) but nothing may be CHANGED except by
   a request carrying the admin token. */
dropHiddenWrite('/drops/chicken/');

// A payment webhook of your own may require this file, so the router at the
// bottom only runs when api.php is the page actually being requested.
$chicken_is_endpoint = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($chicken_is_endpoint) header('Content-Type: application/json');

/* ================================================================ the ladder */

/**
 * The price, right now, in cents. The only authority on what anything costs.
 *
 * intdiv on the elapsed seconds and not a float division: the boundary has to
 * land in exactly the same place every time it is asked, including when it is
 * asked twice in the same second by two different requests. A float would
 * occasionally put those two on opposite sides of a tick.
 */
function priceNow(array $d, ?int $at = null): int {
    $now  = $at ?? time();
    $open = strtotime($d['opens_at'] . ' UTC');
    if ($now < $open) return (int)$d['start_cents'];

    $step = max(1, (int)$d['step_seconds']);
    $ticks = intdiv($now - $open, $step);
    $price = (int)$d['start_cents'] - $ticks * (int)$d['step_cents'];
    return max((int)$d['floor_cents'], $price);
}

/** Seconds until the price falls again; 0 once it is resting on the floor. */
function nextTickIn(array $d, ?int $at = null): int {
    $now = $at ?? time();
    if (priceNow($d, $now) <= (int)$d['floor_cents']) return 0;
    $open = strtotime($d['opens_at'] . ' UTC');
    if ($now < $open) return $open - $now;
    $step = max(1, (int)$d['step_seconds']);
    return $step - (($now - $open) % $step);
}

/**
 * When the ladder reaches the floor. Computed once, on insert, and stored so
 * SQL can sort and filter on it.
 *
 * ceil() and not floor(): with a start of $50, a floor of $20 and a $7 step the
 * rungs are 50, 43, 36, 29, 22, and then 20 — five steps, because the last one
 * is clamped rather than skipped. floor() would end the drop while it was still
 * asking $22.
 */
function ladderSeconds(int $start, int $floor, int $step, int $stepSeconds): int {
    if ($step <= 0 || $start <= $floor) return $stepSeconds;
    return (int)ceil(($start - $floor) / $step) * $stepSeconds;
}

/* ================================================================== reading */

function currentDropRow(): ?array {
    // 'sold' and 'expired' count as current: the page has to keep showing the
    // result until the next drop opens, or the room empties the moment the
    // hammer falls and nobody sees who won.
    $r = db()->query("SELECT * FROM drp_drops
                      WHERE status IN ('live','sold','expired')
                      ORDER BY FIELD(status,'live','sold','expired'), id DESC LIMIT 1")->fetch();
    return $r ?: null;
}

function dropById(int $id): ?array {
    $st = db()->prepare('SELECT * FROM drp_drops WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function buyerByToken(?string $token): ?array {
    $t = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{32}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM drp_buyers WHERE token = ?');
    $st->execute([$t]);
    return $st->fetch() ?: null;
}

function buyerToken(): string {
    return bin2hex(random_bytes(16));
}

/** The room, in the order people arrived. */
function roomOf(int $dropId): array {
    $st = db()->prepare('SELECT id, display_name, hat_slug, build_slug, shoe_slug, item_slug,
                                payment_method IS NOT NULL AS has_card
                           FROM drp_buyers WHERE drop_id = ? AND barred = 0 ORDER BY id');
    $st->execute([$dropId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'       => (int)$r['id'],
            'name'     => $r['display_name'],
            'has_card' => (bool)$r['has_card'],
            'spec'     => ['hat' => $r['hat_slug'], 'build' => $r['build_slug'],
                           'shoes' => $r['shoe_slug'], 'item' => $r['item_slug']],
        ];
    }
    return $out;
}

function publicDrop(?array $d): ?array {
    if (!$d) return null;
    $now   = time();
    $price = priceNow($d, $now);
    $sold  = $d['status'] === 'sold';

    $takerName = null;
    if ($d['taken_by']) {
        $st = db()->prepare('SELECT display_name FROM drp_buyers WHERE id = ?');
        $st->execute([(int)$d['taken_by']]);
        $takerName = $st->fetchColumn() ?: null;
    }

    return [
        'id'            => (int)$d['id'],
        'code'          => $d['code'],
        'title'         => $d['title'],
        'blurb'         => $d['blurb'],
        'status'        => $d['status'],
        'start_cents'   => (int)$d['start_cents'],
        'floor_cents'   => (int)$d['floor_cents'],
        'step_cents'    => (int)$d['step_cents'],
        'step_seconds'  => (int)$d['step_seconds'],
        'opens_at'      => sayTime($d['opens_at']),
        'ends_at'       => sayTime($d['ends_at']),
        // The browser needs the raw epoch of the opening instant to run the
        // same arithmetic locally. Everything else it can derive.
        'opens_epoch'   => strtotime($d['opens_at'] . ' UTC'),
        'ends_epoch'    => strtotime($d['ends_at'] . ' UTC'),
        'price_cents'   => $sold ? (int)$d['taken_cents'] : $price,
        'live_price'    => $price,
        'at_floor'      => $price <= (int)$d['floor_cents'],
        'next_tick_in'  => $sold ? 0 : nextTickIn($d, $now),
        'rungs_left'    => (int)$d['step_cents'] > 0
                             ? intdiv(max(0, $price - (int)$d['floor_cents']), (int)$d['step_cents'])
                             : 0,
        'taken_by'      => $d['taken_by'] ? (int)$d['taken_by'] : null,
        'taken_by_name' => $takerName,
        'taken_cents'   => $d['taken_cents'] !== null ? (int)$d['taken_cents'] : null,
        'taken_at'      => sayTime($d['taken_at']),
        'charge_status' => $d['charge_status'],
        'room_size'     => (int)db()->query('SELECT COUNT(*) FROM drp_buyers WHERE drop_id = ' . (int)$d['id'])->fetchColumn(),
        'photos'        => mediaPhotos($d['code']),
        'video'         => mediaVideo($d['code']),
        'video_limit'   => mediaVideoLimit(),
    ];
}

function currentState(): array {
    sweepExpire();
    sweepAlerts();
    $d = currentDropRow();
    return [
        'drop' => publicDrop($d),
        'now'  => time(),
        'room' => $d ? roomOf((int)$d['id']) : [],
        'pool' => $d ? [
            'hat'   => poolFor('drp_options', 'drop_id', (int)$d['id'], 'hat'),
            'build' => poolFor('drp_options', 'drop_id', (int)$d['id'], 'build'),
            'shoe'  => poolFor('drp_options', 'drop_id', (int)$d['id'], 'shoe'),
            'item'  => poolFor('drp_options', 'drop_id', (int)$d['id'], 'item'),
        ] : null,
    ];
}

/**
 * A signature the page can poll cheaply.
 *
 * The price is IN the signature, which means a poll returns "changed" on every
 * tick. That is deliberate — it is the only thing on the page that moves on its
 * own, and a stale price is the one error this app cannot afford.
 */
function pulse(): array {
    sweepExpire();
    $d = currentDropRow();
    if (!$d) return ['sig' => 'none', 'now' => time()];
    $price = priceNow($d);
    $room  = (int)db()->query('SELECT COUNT(*) FROM drp_buyers WHERE drop_id = ' . (int)$d['id'])->fetchColumn();
    return [
        'sig'    => implode(':', [$d['code'], $d['status'], (string)$price, (string)$room,
                                  (string)(int)$d['taken_by'], $d['charge_status']]),
        'status' => $d['status'],
        'price'  => $price,
        'now'    => time(),
    ];
}

function history(): array {
    return ['drops' => db()->query('SELECT * FROM v_drop_log LIMIT 30')->fetchAll()];
}

/* ================================================================== sweeps */

/**
 * A drop whose ladder has run out with nobody claiming it.
 *
 * Called at the top of every read. There is no cron on this host, so the
 * visitor who happens to load the page after the clock ran out is the one who
 * closes it — which is fine, because the conditional UPDATE makes it
 * idempotent and the notices are gated on notices_sent.
 */
function sweepExpire(): void {
    $pdo = db();
    $st = $pdo->prepare("UPDATE drp_drops SET status = 'expired'
                          WHERE status = 'live' AND taken_by IS NULL AND ends_at <= NOW()");
    $st->execute();
    if ($st->rowCount() === 0) return;

    // Whichever rows just flipped, tell their rooms once.
    foreach ($pdo->query("SELECT * FROM drp_drops
                           WHERE status = 'expired' AND notices_sent = 0")->fetchAll() as $d) {
        $g = $pdo->prepare('UPDATE drp_drops SET notices_sent = 1 WHERE id = ? AND notices_sent = 0');
        $g->execute([(int)$d['id']]);
        if ($g->rowCount() !== 1) continue;           // someone else already sent them
        try { notifyUnsold((int)$d['id']); } catch (Throwable $e) {
            error_log('[chicken] unsold notices: ' . $e->getMessage());
        }
        audit((int)$d['id'], 'drop.expired', ['floor' => (int)$d['floor_cents']]);
    }
}

/**
 * 'Tell me when it reaches $X.'
 *
 * Also called on every read, for the same no-cron reason. The guard is a
 * conditional UPDATE on alerted_at rather than a check-then-send: two visitors
 * loading the page in the same second would both pass a check, and the buyer
 * would get the same email twice.
 *
 * Deliberately NOT an automatic purchase. A falling price only works as a game
 * if stopping it is a decision somebody makes; a silent auto-buy for everyone
 * who set a number is a sealed-bid auction wearing a countdown, and the highest
 * number always wins at its own price. The alert exists so the drop is playable
 * from another timezone, not so it plays itself.
 */
function sweepAlerts(): void {
    $pdo = db();
    $d = currentDropRow();
    if (!$d || $d['status'] !== 'live') return;
    $price = priceNow($d);

    $st = $pdo->prepare('SELECT * FROM drp_buyers
                          WHERE drop_id = ? AND barred = 0
                            AND alert_cents IS NOT NULL AND alerted_at IS NULL
                            AND alert_cents >= ?');
    $st->execute([(int)$d['id'], $price]);
    foreach ($st->fetchAll() as $b) {
        $g = $pdo->prepare('UPDATE drp_buyers SET alerted_at = NOW() WHERE id = ? AND alerted_at IS NULL');
        $g->execute([(int)$b['id']]);
        if ($g->rowCount() !== 1) continue;
        try { notifyAlert((int)$d['id'], $b, $price); } catch (Throwable $e) {
            error_log('[chicken] alert mail: ' . $e->getMessage());
        }
    }
}

/* ================================================================ identity */

function buyerHasClaimed(int $buyerId): bool {
    $st = db()->prepare('SELECT 1 FROM drp_drops WHERE taken_by = ? LIMIT 1');
    $st->execute([$buyerId]);
    return (bool)$st->fetchColumn();
}

function sendBuyerLink(array $b, array $d): void {
    $link = rtrim(SITE_URL, '/') . '/drops/chicken/?t=' . rawurlencode($b['token']);
    $msg  = "You are already in the room for " . $d['title'] . " (" . $d['code'] . ").\n\n"
          . "This link is you. Open it to change your figure, set a price alert, or claim:\n\n"
          . $link . "\n\n"
          . "Do not forward it — anyone holding it is you, including for the card on file.\n";
    sendNotice((int)$d['id'], (string)$b['email'], 'link', 'Your link back into ' . $d['title'], $msg);
}

/**
 * Join the room, or restyle if already in it.
 *
 * THE RULE, AND WHY IT IS THE RULE
 *
 * An email address is not proof of identity. This endpoint once took a name and
 * an address and handed back the matching bidder's token, card details and
 * proxy ceiling — which is an account takeover from a guessed address, and it
 * was reproduced and used to place an accepted bid before it was closed. The
 * auction carries the same fix and the same comment.
 *
 * So: a registration for an address ALREADY in this room is answered by
 * emailing that address its link, and by telling the caller nothing except that
 * this happened. No token, no card, no figure, no name.
 */
function register(array $in): array {
    sweepExpire();
    $d = currentDropRow();
    if (!$d) fail('No drop is open right now.');
    if ($d['status'] !== 'live') fail('That drop is finished.');

    $name  = trim((string)($in['name'] ?? ''));
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if ($name === '' || mb_strlen($name) > 40) fail('A name, up to 40 characters.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');

    $hats   = poolFor('drp_options', 'drop_id', (int)$d['id'], 'hat');
    $builds = poolFor('drp_options', 'drop_id', (int)$d['id'], 'build');
    $shoes  = poolFor('drp_options', 'drop_id', (int)$d['id'], 'shoe');
    $items  = poolFor('drp_options', 'drop_id', (int)$d['id'], 'item');

    $spec = [
        'hat'   => oneOf($hats,   $in['hat'] ?? null,    $hats[0]   ?? 'trucker'),
        'build' => oneOf($builds, $in['build'] ?? null,  $builds[0] ?? 'stick'),
        'shoe'  => oneOf($shoes,  $in['shoes'] ?? null,  $shoes[0]  ?? 'swoopz'),
        'item'  => oneOf($items,  $in['item'] ?? null,   $items[0]  ?? 'hammer'),
    ];

    $st = db()->prepare('SELECT * FROM drp_buyers WHERE drop_id = ? AND email = ?');
    $st->execute([(int)$d['id'], $email]);
    $row = $st->fetch();

    if ($row) {
        $sent = (string)($in['token'] ?? '');
        if ($sent === '' || !hash_equals((string)$row['token'], $sent)) {
            sendBuyerLink($row, $d);
            audit((int)$d['id'], 'buyer.recover', ['id' => (int)$row['id']]);
            return ['recovered' => true,
                    'message'   => 'That address is already in the room for this drop. '
                                 . 'I have emailed the link that puts you back in.'];
        }

        /* Name freezes once they have claimed something, figure never does.
           A name is how the room and the notices refer to them and how a
           settlement is identified; the figure is decoration. */
        $locked  = buyerHasClaimed((int)$row['id']);
        $newName = $locked ? (string)$row['display_name'] : $name;

        db()->prepare('UPDATE drp_buyers SET display_name = ?, hat_slug = ?, build_slug = ?,
                                             shoe_slug = ?, item_slug = ? WHERE id = ?')
            ->execute([$newName, $spec['hat'], $spec['build'], $spec['shoe'], $spec['item'], (int)$row['id']]);
        audit((int)$d['id'], 'buyer.restyle', ['id' => (int)$row['id'], 'name_locked' => $locked]);

        $fresh = db()->prepare('SELECT * FROM drp_buyers WHERE id = ?');
        $fresh->execute([(int)$row['id']]);
        return ['token' => $row['token'], 'buyer' => buyerSelf($fresh->fetch())];
    }

    $token = buyerToken();
    db()->prepare('INSERT INTO drp_buyers (drop_id, display_name, email, token,
                                           hat_slug, build_slug, shoe_slug, item_slug)
                   VALUES (?,?,?,?,?,?,?,?)')
        ->execute([(int)$d['id'], $name, $email, $token,
                   $spec['hat'], $spec['build'], $spec['shoe'], $spec['item']]);
    $id = (int)db()->lastInsertId();
    audit((int)$d['id'], 'buyer.joined', ['id' => $id]);

    $fresh = db()->prepare('SELECT * FROM drp_buyers WHERE id = ?');
    $fresh->execute([$id]);
    return ['token' => $token, 'buyer' => buyerSelf($fresh->fetch())];
}

/** What a buyer is allowed to know about themselves. Never anyone else. */
function buyerSelf(array $b): array {
    return [
        'id'          => (int)$b['id'],
        'name'        => $b['display_name'],
        'email'       => $b['email'],
        'has_card'    => $b['payment_method'] !== null,
        'card_brand'  => $b['card_brand'],
        'card_last4'  => $b['card_last4'],
        'barred'      => (bool)$b['barred'],
        'alert_cents' => $b['alert_cents'] !== null ? (int)$b['alert_cents'] : null,
        'alerted'     => $b['alerted_at'] !== null,
        'name_locked' => buyerHasClaimed((int)$b['id']),
        'spec'        => ['hat' => $b['hat_slug'], 'build' => $b['build_slug'],
                          'shoes' => $b['shoe_slug'], 'item' => $b['item_slug']],
    ];
}

function me(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this drop.', 403);
    return ['buyer' => buyerSelf($b)];
}

function setAlert(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this drop.', 403);
    $d = dropById((int)$b['drop_id']);
    if (!$d || $d['status'] !== 'live') fail('That drop is not open.');

    if (($in['amount'] ?? null) === null || $in['amount'] === '') {
        db()->prepare('UPDATE drp_buyers SET alert_cents = NULL, alerted_at = NULL WHERE id = ?')
            ->execute([(int)$b['id']]);
        return ['alert_cents' => null];
    }

    $cents = toCents($in['amount']);
    if ($cents < (int)$d['floor_cents']) {
        fail('It never goes below ' . money((int)$d['floor_cents']) . ', so that alert would never fire.');
    }
    if ($cents > (int)$d['start_cents']) {
        fail('It starts at ' . money((int)$d['start_cents']) . '. Pick that or lower.');
    }

    /* alerted_at back to NULL: changing the number is asking to be told again.
       If the new number is one the price has ALREADY passed, the next read
       fires it immediately, which is the honest answer to 'tell me at $30'
       when it is already $28. */
    db()->prepare('UPDATE drp_buyers SET alert_cents = ?, alerted_at = NULL WHERE id = ?')
        ->execute([$cents, (int)$b['id']]);
    audit((int)$d['id'], 'buyer.alert', ['id' => (int)$b['id'], 'cents' => $cents]);
    return ['alert_cents' => $cents];
}

function setupCard(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('Join the room first.', 403);
    $d = dropById((int)$b['drop_id']);
    if (!$d || $d['status'] !== 'live') fail('That drop is not open.');

    $customer = $b['pay_customer'];
    if (!$customer) {
        $c = payApi('customers', [
            'email'    => $b['email'],
            'name'     => $b['display_name'],
            'metadata' => ['drop' => $d['code'], 'buyer' => (string)$b['id'], 'app' => 'chicken'],
        ]);
        $customer = $c['id'];
        db()->prepare('UPDATE drp_buyers SET pay_customer = ? WHERE id = ?')
            ->execute([$customer, (int)$b['id']]);
    }

    $s = payApi('checkout/sessions', [
        'mode' => 'setup',
        // REQUIRED in setup mode, and not obviously so, because no money moves
        // here. Leave it out and the payment provider answers 400 parameter_missing: "Missing
        // required param: currency", which the router flattens to "Server
        // error." and the page gives no hint at all. It sets the currency the
        // SAVED card will later be charged in, so it must match the charge in
        // chargeClaim(). Both are 'usd'; change them together.
        'currency'    => 'usd',
        'customer'    => $customer,
        'success_url' => rtrim(SITE_URL, '/') . '/drops/chicken/?t=' . rawurlencode($b['token']) . '&card=1',
        'cancel_url'  => rtrim(SITE_URL, '/') . '/drops/chicken/?t=' . rawurlencode($b['token']) . '&card=0',
        // The webhook needs to know WHOSE card this is, and the session is the
        // only thing that crosses the gap.
        'metadata'    => ['drop' => $d['code'], 'buyer' => (string)$b['id'], 'app' => 'chicken'],
        'setup_intent_data' => ['metadata' => ['buyer' => (string)$b['id'], 'app' => 'chicken']],
    ]);

    recordCharge((int)$d['id'], (int)$b['id'], 'setup_session', $s['id'] ?? null, 0, 'open');
    audit((int)$d['id'], 'card.setup_started', ['buyer' => (int)$b['id']]);
    return ['url' => $s['url']];
}

/* =================================================================== claim */

/**
 * Take it, at whatever it costs right now.
 *
 * THE RACE IS THE WHOLE PROBLEM
 *
 * Everybody in the room is watching the same number cross the same threshold,
 * so two clicks in the same millisecond is the ordinary case rather than the
 * edge case. Exactly one of them must win, and the loser must be told so
 * clearly enough that they do not think it is a bug.
 *
 * The three tempting ways to do it are all wrong:
 *   - SELECT to check it is still free, then UPDATE. Both requests pass the
 *     SELECT. Both UPDATE. The second silently overwrites the first, and two
 *     people are each told they bought it.
 *   - A transaction around that pair. Without FOR UPDATE it changes nothing;
 *     REPEATABLE READ is happy to let both read taken_by IS NULL.
 *   - An application-level lock, or a file lock. Works, and adds a second
 *     failure mode with no upside over the line below.
 *
 * What actually settles it is one conditional UPDATE. InnoDB takes an exclusive
 * row lock for the duration of the statement, so the second request's UPDATE
 * waits, then evaluates `taken_by IS NULL` against the FIRST one's committed
 * result and matches nothing. rowCount() is 1 for the winner and 0 for
 * everybody else, and there is no window between the check and the write
 * because they are the same statement.
 *
 * rowCount() reporting rows CHANGED rather than matched is exactly right here:
 * taken_by going from NULL to an id is always a change. (It was the wrong thing
 * to rely on in the raffle's restyle, where re-saving the same figure changes
 * nothing and the count has to come from a separate SELECT. Same function,
 * opposite answer, depending on whether the new value can equal the old.)
 */
function take(array $in): array {
    $pdo = db();
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this drop.', 403);
    if ($b['barred']) fail('You cannot claim on this drop.', 403);
    if (!$b['payment_method']) {
        fail('Put a card down first. A claim is charged the moment you make it — '
           . 'there is no pay-later state here.');
    }

    // Close it if the clock ran out while nobody was looking, then re-read:
    // sweepExpire() may have just changed the row underneath us.
    sweepExpire();
    $d = dropById((int)$b['drop_id']);
    if (!$d) fail('That drop is gone.', 404);

    if ($d['status'] === 'sold') {
        return missedIt($d, 'Somebody was faster.');
    }
    if ($d['status'] !== 'live') fail('That drop is finished.');
    if (strtotime($d['opens_at'] . ' UTC') > time()) fail('It has not opened yet.');

    /* The price the SERVER says, not the one the browser was showing. Because
       the price only ever falls, a recomputation here can only be lower than
       what they saw — so a buyer is never charged more than they expected, and
       no confirmation round trip is needed to make that true. */
    $price = priceNow($d);

    $st = $pdo->prepare("UPDATE drp_drops
                            SET taken_by = ?, taken_at = NOW(6), taken_cents = ?,
                                status = 'sold', sold_via = 'claim'
                          WHERE id = ? AND status = 'live' AND taken_by IS NULL");
    $st->execute([(int)$b['id'], $price, (int)$d['id']]);

    if ($st->rowCount() !== 1) {
        $fresh = dropById((int)$d['id']) ?: $d;
        return missedIt($fresh, 'Somebody was faster.');
    }

    audit((int)$d['id'], 'drop.taken', ['buyer' => (int)$b['id'], 'cents' => $price]);

    /* Charging is deliberately OUTSIDE the statement above and after the claim
       is already recorded. The claim is the fact; the charge is a consequence
       that can fail and be retried. Doing them together would mean a payment provider
       timeout could roll back somebody's win. */
    $charge = chargeClaim($d, $b, $price);

    // Everyone hears about it once, and only after the claim is durable.
    $g = $pdo->prepare('UPDATE drp_drops SET notices_sent = 1 WHERE id = ? AND notices_sent = 0');
    $g->execute([(int)$d['id']]);
    if ($g->rowCount() === 1) {
        try {
            notifyWinner((int)$d['id'], (int)$b['id'], $price, $charge['recovery'] ?? null);
            notifyMissed((int)$d['id'], (int)$b['id'], $price);
            notifyAdmin((int)$d['id'], $b['display_name'] . ' took ' . $d['title']
                                     . ' at ' . money($price) . ' (' . $charge['status'] . ')');
        } catch (Throwable $e) {
            error_log('[chicken] claim notices: ' . $e->getMessage());
        }
    }

    return [
        'taken'  => true,
        'cents'  => $price,
        'price'  => money($price),
        'charge' => $charge['status'],
        'recovery' => $charge['recovery'] ?? null,
        'drop'   => publicDrop(dropById((int)$d['id'])),
    ];
}

/** The answer for everyone who clicked a fraction too late. */
function missedIt(array $d, string $why): array {
    $name = null;
    if ($d['taken_by']) {
        $st = db()->prepare('SELECT display_name FROM drp_buyers WHERE id = ?');
        $st->execute([(int)$d['taken_by']]);
        $name = $st->fetchColumn() ?: null;
    }
    // The number and the name, not a bare "too late". Told nothing, a person
    // assumes the button was broken; told "Dana took it at $28" they know
    // exactly what happened and how close it was.
    return [
        'taken' => false,
        'why'   => $why,
        'by'    => $name,
        'cents' => $d['taken_cents'] !== null ? (int)$d['taken_cents'] : null,
        'price' => $d['taken_cents'] !== null ? money((int)$d['taken_cents']) : null,
        'drop'  => publicDrop($d),
    ];
}

/**
 * The off-session charge, immediately.
 *
 * $soft on the payment provider call: a 402 here is not a bug, it is the expected answer
 * for a card that wants its owner present. Throwing would lose the recovery
 * path, which is the only recovery there is — a hosted payment link, emailed.
 *
 * The idempotency key is the drop code, so a retried request cannot charge
 * twice for one claim.
 */
function chargeClaim(array $d, array $b, int $amount): array {
    $dropId = (int)$d['id'];
    if ($amount <= 0) {
        db()->prepare("UPDATE drp_drops SET charge_status = 'paid' WHERE id = ?")->execute([$dropId]);
        return ['status' => 'paid'];
    }

    $pi = payApi('payment_intents', [
        'amount'         => $amount,
        'currency'       => 'usd',
        'customer'       => (string)$b['pay_customer'],
        'payment_method' => (string)$b['payment_method'],
        'off_session'    => 'true',
        'confirm'        => 'true',
        'description'    => 'Chicken ' . $d['code'] . ' — ' . $d['title'],
        'metadata'       => ['drop' => $d['code'], 'buyer' => (string)$b['id'], 'app' => 'chicken'],
    ], 'POST', true, 'drp-' . $d['code'] . '-claim');

    if (isset($pi['__error'])) {
        $err = $pi['__error'];
        recordCharge($dropId, (int)$b['id'], 'payment_intent', $err['payment_intent']['id'] ?? null,
                     $amount, 'failed', $err['message'] ?? 'declined');
        $recovery = recoveryLink($d, (int)$b['id'], $amount, (string)$b['email']);
        db()->prepare("UPDATE drp_drops SET charge_status = 'failed', recovery_url = ? WHERE id = ?")
            ->execute([$recovery, $dropId]);
        audit($dropId, 'charge.failed', ['buyer' => (int)$b['id'], 'why' => $err['code'] ?? null]);
        return ['status' => 'failed', 'recovery' => $recovery];
    }

    $status = (string)($pi['status'] ?? 'unknown');
    recordCharge($dropId, (int)$b['id'], 'payment_intent', $pi['id'] ?? null, $amount, $status);

    if ($status === 'succeeded') {
        db()->prepare("UPDATE drp_drops SET charge_status = 'paid', payment_intent = ? WHERE id = ?")
            ->execute([$pi['id'] ?? null, $dropId]);
        audit($dropId, 'charge.paid', ['buyer' => (int)$b['id'], 'cents' => $amount]);
        return ['status' => 'paid'];
    }

    // requires_action, processing, anything else: not paid, not failed either.
    $recovery = recoveryLink($d, (int)$b['id'], $amount, (string)$b['email']);
    db()->prepare("UPDATE drp_drops SET charge_status = 'requires_action', payment_intent = ?,
                                        recovery_url = ? WHERE id = ?")
        ->execute([$pi['id'] ?? null, $recovery, $dropId]);
    audit($dropId, 'charge.requires_action', ['buyer' => (int)$b['id'], 'status' => $status]);
    return ['status' => 'requires_action', 'recovery' => $recovery];
}

/** A hosted page the buyer can pay on with their owner present. */
function recoveryLink(array $d, int $buyerId, int $amount, string $email): ?string {
    try {
        $price = payApi('prices', [
            'currency'            => 'usd',
            'unit_amount'         => $amount,
            'product_data[name]'  => 'Chicken ' . $d['code'] . ' — ' . $d['title'],
        ]);
        $link = payApi('payment_links', [
            'line_items[0][price]'    => $price['id'],
            'line_items[0][quantity]' => 1,
            'metadata[drop]'          => $d['code'],
            'metadata[buyer]'         => (string)$buyerId,
            'metadata[app]'           => 'chicken',
        ]);
        recordCharge((int)$d['id'], $buyerId, 'link', $link['id'] ?? null, $amount, 'open');
        return $link['url'] ?? null;
    } catch (Throwable $e) {
        error_log('[chicken] recovery link: ' . $e->getMessage());
        return null;
    }
}

function recordCharge(?int $dropId, ?int $buyerId, string $object, ?string $ref, int $amount,
                     string $status, ?string $note = null): void {
    try {
        db()->prepare('INSERT INTO drp_payments (drop_id, buyer_id, object, ref, amount_cents, status)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$dropId, $buyerId, $object, $ref, $amount,
                       $note ? substr($status . ': ' . $note, 0, 32) : $status]);
    } catch (Throwable $e) {
        error_log('[chicken] recordCharge: ' . $e->getMessage());
    }
}

/* ================================================================ notices */

function sendNotice(?int $dropId, string $to, string $role, string $subject, string $msg,
                    ?string $replyTo = null): void {
    $ok = dropMail($to, $subject, $msg, $replyTo);
    try {
        db()->prepare('INSERT INTO drp_notices (drop_id, to_email, role, subject, body, ok)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$dropId, $to, $role, $subject, $msg, $ok ? 1 : 0]);
    } catch (Throwable $e) {
        error_log('[chicken] notice row: ' . $e->getMessage());
    }
}

function notifyWinner(int $dropId, int $buyerId, int $amount, ?string $recovery): void {
    $d = dropById($dropId);
    $st = db()->prepare('SELECT * FROM drp_buyers WHERE id = ?');
    $st->execute([$buyerId]);
    $b = $st->fetch();
    if (!$d || !$b) return;

    $card = $b['card_brand'] ? $b['card_brand'] . ' ••' . $b['card_last4'] : 'the card on file';
    $msg  = "You stopped the clock on " . $d['title'] . " at " . money($amount) . ".\n\n"
          . "It started at " . money((int)$d['start_cents']) . " and would have gone down to "
          . money((int)$d['floor_cents']) . ". You took it with "
          . (int)ceil(max(0, $amount - (int)$d['floor_cents']) / max(1, (int)$d['step_cents']))
          . " rungs still to go.\n\n";
    $msg .= $recovery
        ? "The charge to " . $card . " did not go through on its own — cards often want their "
          . "owner present for a payment they did not start. Finish it here:\n\n" . $recovery . "\n\n"
          . "The item is yours; this is only the payment.\n"
        : "Charged to " . $card . ". Nothing else for you to do.\n";

    sendNotice($dropId, (string)$b['email'], 'winner',
               'You took ' . $d['title'] . ' at ' . money($amount), $msg);
}

/**
 * Everyone who was in the room and did not get it.
 *
 * The price it went for goes IN the email. That number is the whole story — it
 * tells them how close they were and teaches them how this game works, which
 * is the only reason they would come back for the next one.
 */
function notifyMissed(int $dropId, int $winnerId, int $amount): void {
    $d = dropById($dropId);
    if (!$d) return;
    $st = db()->prepare('SELECT * FROM drp_buyers WHERE drop_id = ? AND id <> ? AND barred = 0');
    $st->execute([$dropId, $winnerId]);
    $ws = db()->prepare('SELECT display_name FROM drp_buyers WHERE id = ?');
    $ws->execute([$winnerId]);
    $who = $ws->fetchColumn() ?: 'somebody';

    foreach ($st->fetchAll() as $b) {
        $msg = $d['title'] . " is gone. " . $who . " took it at " . money($amount) . ".\n\n"
             . "It opened at " . money((int)$d['start_cents']) . " and the floor was "
             . money((int)$d['floor_cents']) . ".\n\n"
             . "That is the whole game: every rung down is a better price and a worse chance. "
             . "Next one will be announced the same way.\n";
        sendNotice($dropId, (string)$b['email'], 'missed',
                   $d['title'] . ' went at ' . money($amount), $msg);
    }
}

function notifyAlert(int $dropId, array $b, int $price): void {
    $d = dropById($dropId);
    if (!$d) return;
    $link = rtrim(SITE_URL, '/') . '/drops/chicken/?t=' . rawurlencode((string)$b['token']);
    $left = nextTickIn($d);
    $msg  = $d['title'] . " has reached " . money($price) . " — you asked to be told at "
          . money((int)$b['alert_cents']) . ".\n\n"
          . ($left > 0
              ? "It falls another " . money((int)$d['step_cents']) . " in about "
                . max(1, (int)round($left / 60)) . " minute(s), down to a floor of "
                . money((int)$d['floor_cents']) . ".\n\n"
              : "It is resting on its floor of " . money((int)$d['floor_cents'])
                . " and will not get any cheaper.\n\n")
          . "Nobody has taken it yet. This link claims it:\n\n" . $link . "\n\n"
          . "It is not automatic and never will be — somebody has to decide to stop the clock.\n";
    sendNotice($dropId, (string)$b['email'], 'alert',
               $d['title'] . ' is down to ' . money($price), $msg);
}

function notifyUnsold(int $dropId): void {
    $d = dropById($dropId);
    if (!$d) return;
    $st = db()->prepare('SELECT * FROM drp_buyers WHERE drop_id = ? AND barred = 0');
    $st->execute([$dropId]);
    foreach ($st->fetchAll() as $b) {
        $msg = $d['title'] . " reached its floor of " . money((int)$d['floor_cents'])
             . " and nobody took it, so it goes back on the shelf.\n\n"
             . "Nobody was charged. Watch for the next one.\n";
        sendNotice($dropId, (string)$b['email'], 'unsold',
                   $d['title'] . ' went unsold', $msg);
    }
    notifyAdmin($dropId, $d['title'] . ' expired at the floor, unsold.');
}

function notifyAdmin(int $dropId, string $line): void {
    $d = dropById($dropId);
    $room = (int)db()->query('SELECT COUNT(*) FROM drp_buyers WHERE drop_id = ' . $dropId)->fetchColumn();
    $msg  = $line . "\n\n"
          . 'Drop: ' . ($d['code'] ?? '?') . ' — ' . ($d['title'] ?? '?') . "\n"
          . 'Room: ' . $room . " registered\n"
          . 'Admin: ' . rtrim(SITE_URL, '/') . "/drops/chicken/admin.php\n";
    sendNotice($dropId, ADMIN_EMAIL, 'admin', '[the drop] ' . $line, $msg);
}

function notify(array $in): array {
    requireAdmin();
    $d = currentDropRow();
    if (!$d) fail('No drop to notify about.');
    db()->prepare('UPDATE drp_drops SET notices_sent = 0 WHERE id = ?')->execute([(int)$d['id']]);
    if ($d['status'] === 'sold' && $d['taken_by']) {
        notifyWinner((int)$d['id'], (int)$d['taken_by'], (int)$d['taken_cents'], $d['recovery_url']);
        notifyMissed((int)$d['id'], (int)$d['taken_by'], (int)$d['taken_cents']);
    } elseif ($d['status'] === 'expired') {
        notifyUnsold((int)$d['id']);
    } else {
        fail('That drop has not finished yet.');
    }
    db()->prepare('UPDATE drp_drops SET notices_sent = 1 WHERE id = ?')->execute([(int)$d['id']]);
    return ['ok' => true];
}

/* ================================================================== admin */

function dropCode(): string {
    $n = (int)db()->query('SELECT COUNT(*) FROM drp_drops')->fetchColumn();
    do {
        $n++;
        $code = sprintf('CK%04d', $n);
        $st = db()->prepare('SELECT 1 FROM drp_drops WHERE code = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}

/**
 * Open a drop.
 *
 * ONE AT A TIME is enforced here and in currentDropRow(), not by the schema:
 * the page shows a single drop, so a second live row would be invisible and
 * could be claimed by nobody. Opening a new one cancels whatever was live.
 */
function newDrop(array $in): array {
    requireAdmin();
    $start = toCents($in['start'] ?? 0);
    $floor = toCents($in['floor'] ?? 0);
    $step  = toCents($in['step'] ?? 0);
    $every = max(5, min(86400, (int)($in['step_seconds'] ?? 60)));

    if ($start <= 0)      fail('The opening price has to be something.');
    if ($floor >= $start) fail('The floor has to be below the opening price.');
    if ($step <= 0)       fail('The step has to be more than nothing, or the price never moves.');
    if ($step > $start - $floor) {
        fail('A step of ' . money($step) . ' jumps straight past the floor. Use '
           . money($start - $floor) . ' or less.');
    }
    /* A ladder of two thousand rungs is a typo, not a plan, and it would make
       the page's countdown meaningless. Caught here rather than discovered
       three days into a drop that will not end. */
    $rungs = (int)ceil(($start - $floor) / $step);
    if ($rungs > 2000) fail('That is ' . $rungs . ' price steps. Make the step bigger.');

    $title = trim((string)($in['title'] ?? '')) ?: 'Untitled drop';
    $blurb = mb_substr(trim((string)($in['blurb'] ?? '')), 0, 400);
    $opensIn = max(0, min(30 * 86400, (int)($in['opens_in'] ?? 0)));   // seconds from now

    $pdo = db();
    $pdo->prepare("UPDATE drp_drops SET status = 'cancelled' WHERE status = 'live'")->execute();

    $code    = dropCode();
    $opensAt = gmdate('Y-m-d H:i:s', time() + $opensIn);
    $endsAt  = gmdate('Y-m-d H:i:s', time() + $opensIn + ladderSeconds($start, $floor, $step, $every));

    $pdo->prepare('INSERT INTO drp_drops (code, title, blurb, start_cents, floor_cents,
                                          step_cents, step_seconds, opens_at, ends_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$code, $title, $blurb, $start, $floor, $step, $every, $opensAt, $endsAt]);
    $id = (int)$pdo->lastInsertId();

    // Pieces the admin ticked. Anything not in the catalog is ignored rather
    // than fatal, so a stale admin page cannot stop a drop from opening.
    $slugs = is_array($in['pool'] ?? null) ? $in['pool'] : [];
    if ($slugs) {
        $ins = $pdo->prepare('INSERT IGNORE INTO drp_options (drop_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE slug = ?');
        foreach ($slugs as $s) $ins->execute([$id, (string)$s]);
    }

    audit($id, 'drop.opened', ['code' => $code, 'start' => $start, 'floor' => $floor,
                               'step' => $step, 'every' => $every, 'rungs' => $rungs]);
    return ['drop' => publicDrop(dropById($id))];
}

/**
 * Change the live drop.
 *
 * The ladder can only be made GENTLER, never steeper, and the floor can only go
 * down. Anything else moves the price a watching room has already seen in the
 * direction that costs them — somebody who was waiting for $30 would find the
 * rung had been deleted, or the floor raised above the number they were
 * promised. A drop whose terms need real surgery should be cancelled and
 * reopened, in public.
 */
function updateDrop(array $in): array {
    requireAdmin();
    $d = currentDropRow();
    if (!$d) fail('No drop is open.');
    if ($d['status'] !== 'live') fail('That drop is finished.');

    $sets = []; $args = [];
    if (array_key_exists('title', $in)) {
        $sets[] = 'title = ?'; $args[] = trim((string)$in['title']) ?: $d['title'];
    }
    if (array_key_exists('blurb', $in)) {
        $sets[] = 'blurb = ?'; $args[] = mb_substr(trim((string)$in['blurb']), 0, 400);
    }
    if (array_key_exists('floor', $in) && $in['floor'] !== '') {
        $floor = toCents($in['floor']);
        if ($floor > (int)$d['floor_cents']) {
            fail('The floor can come down but not go up — the room has already been shown '
               . money((int)$d['floor_cents']) . ' as the lowest it goes.');
        }
        if ($floor >= (int)$d['start_cents']) fail('The floor has to stay below the opening price.');
        $sets[] = 'floor_cents = ?'; $args[] = $floor;
        $sets[] = 'ends_at = ?';
        $args[] = gmdate('Y-m-d H:i:s', strtotime($d['opens_at'] . ' UTC')
                  + ladderSeconds((int)$d['start_cents'], $floor, (int)$d['step_cents'], (int)$d['step_seconds']));
    }
    if (array_key_exists('step_seconds', $in) && $in['step_seconds'] !== '') {
        $every = max(5, min(86400, (int)$in['step_seconds']));
        if ($every < (int)$d['step_seconds']) {
            fail('The clock can be slowed down but not sped up — speeding it up skips past prices '
               . 'people are waiting for.');
        }
        $sets[] = 'step_seconds = ?'; $args[] = $every;
        $sets[] = 'ends_at = ?';
        $args[] = gmdate('Y-m-d H:i:s', strtotime($d['opens_at'] . ' UTC')
                  + ladderSeconds((int)$d['start_cents'], (int)$d['floor_cents'], (int)$d['step_cents'], $every));
    }
    if (!$sets) fail('Nothing to change.');

    $args[] = (int)$d['id'];
    db()->prepare('UPDATE drp_drops SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    if (array_key_exists('pool', $in) && is_array($in['pool'])) {
        db()->prepare('DELETE FROM drp_options WHERE drop_id = ?')->execute([(int)$d['id']]);
        $ins = db()->prepare('INSERT IGNORE INTO drp_options (drop_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE slug = ?');
        foreach ($in['pool'] as $s) $ins->execute([(int)$d['id'], (string)$s]);
    }

    audit((int)$d['id'], 'drop.updated', array_intersect_key($in, array_flip(['title','blurb','floor','step_seconds'])));
    return ['drop' => publicDrop(dropById((int)$d['id']))];
}

function cancelDrop(): array {
    requireAdmin();
    $d = currentDropRow();
    if (!$d) fail('No drop is open.');
    if ($d['status'] === 'sold') fail('That one is already sold. Refund it in the payment provider instead.');
    db()->prepare("UPDATE drp_drops SET status = 'cancelled' WHERE id = ?")->execute([(int)$d['id']]);
    audit((int)$d['id'], 'drop.cancelled', []);
    return ['ok' => true];
}

function barBuyer(array $in): array {
    requireAdmin();
    $id = (int)($in['buyer_id'] ?? 0);
    $barred = !empty($in['barred']) ? 1 : 0;
    if (!$id) fail('Which buyer?');
    db()->prepare('UPDATE drp_buyers SET barred = ? WHERE id = ?')->execute([$barred, $id]);
    audit(null, 'buyer.barred', ['id' => $id, 'barred' => (bool)$barred]);
    return ['ok' => true];
}

function retryCharge(): array {
    requireAdmin();
    $d = currentDropRow();
    if (!$d || $d['status'] !== 'sold' || !$d['taken_by']) fail('Nothing to charge.');
    if ($d['charge_status'] === 'paid') fail('That one is already paid.');
    $st = db()->prepare('SELECT * FROM drp_buyers WHERE id = ?');
    $st->execute([(int)$d['taken_by']]);
    $b = $st->fetch();
    if (!$b) fail('That buyer is gone.');
    $res = chargeClaim($d, $b, (int)$d['taken_cents']);
    return ['charge' => $res['status'], 'recovery' => $res['recovery'] ?? null];
}

function adminState(): array {
    requireAdmin();
    sweepExpire();
    $d = currentDropRow();
    $out = ['drop' => publicDrop($d), 'pay_mode' => payMode(), 'now' => time()];

    if ($d) {
        $b = db()->prepare('SELECT id, display_name, email, barred, alert_cents, alerted_at,
                                   card_brand, card_last4, payment_method IS NOT NULL AS ready,
                                   created_at
                              FROM drp_buyers WHERE drop_id = ? ORDER BY id');
        $b->execute([(int)$d['id']]);
        $out['buyers'] = $b->fetchAll();

        $p = db()->prepare('SELECT object, ref, amount_cents, status, created_at
                              FROM drp_payments WHERE drop_id = ? ORDER BY id DESC LIMIT 40');
        $p->execute([(int)$d['id']]);
        $out['payments'] = $p->fetchAll();

        $n = db()->prepare('SELECT to_email, role, subject, ok, created_at
                              FROM drp_notices WHERE drop_id = ? ORDER BY id DESC LIMIT 40');
        $n->execute([(int)$d['id']]);
        $out['notices'] = $n->fetchAll();

        $a = db()->prepare('SELECT action, detail, created_at FROM drp_audit
                             WHERE drop_id = ? ORDER BY id DESC LIMIT 40');
        $a->execute([(int)$d['id']]);
        $out['audit'] = $a->fetchAll();

        // The whole ladder, so the drawer can show what the price will be and when
        // rather than making the operator do the arithmetic.
        $rungs = [];
        $price = (int)$d['start_cents'];
        $open  = strtotime($d['opens_at'] . ' UTC');
        for ($i = 0; $price > (int)$d['floor_cents'] && $i < 400; $i++) {
            $rungs[] = ['cents' => $price, 'money' => money($price),
                        'at' => sayTime(gmdate('Y-m-d H:i:s', $open + $i * (int)$d['step_seconds']))];
            $price = max((int)$d['floor_cents'], $price - (int)$d['step_cents']);
        }
        $rungs[] = ['cents' => (int)$d['floor_cents'], 'money' => money((int)$d['floor_cents']),
                    'at' => sayTime($d['ends_at']), 'floor' => true];
        $out['ladder'] = $rungs;
    }
    $out['catalog'] = catalogAll();
    return $out;
}

/**
 * Everything that must be true before money can move, each as a plain sentence.
 *
 * The point is that an operator can read the list and know, rather than finding
 * out at the moment somebody's card is charged.
 */
function selfCheck(): array {
    requireAdmin();
    $rows = [];
    $add = function (string $what, bool $ok, string $note = '') use (&$rows) {
        $rows[] = ['check' => $what, 'ok' => $ok, 'note' => $note];
    };

    $add('PHP is 8.1 or newer', PHP_VERSION_ID >= 80100, PHP_VERSION);
    try { db()->query('SELECT 1'); $add('The database answers', true); }
    catch (Throwable $e) { $add('The database answers', false, $e->getMessage()); }

    foreach (['drp_drops','drp_buyers','drp_options','drp_notices','drp_payments','drp_audit'] as $t) {
        try { db()->query('SELECT 1 FROM ' . $t . ' LIMIT 1'); $add('Table ' . $t . ' exists', true); }
        catch (Throwable $e) { $add('Table ' . $t . ' exists', false, 'run schema.sql'); }
    }
    try {
        $n = (int)db()->query('SELECT COUNT(*) FROM catalog WHERE retired = 0')->fetchColumn();
        $add('The shared catalog has figure pieces', $n > 0, $n . ' pieces');
    } catch (Throwable $e) { $add('The shared catalog has figure pieces', false, $e->getMessage()); }

    $add('Both clocks are on UTC', date_default_timezone_get() === 'UTC'
         && (string)db()->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00',
         date_default_timezone_get() . ' / ' . db()->query('SELECT @@session.time_zone')->fetchColumn());

    $add('Payments', true, 'not part of this release: setup_card answers 501 (README, "Taking money")');
    $add('The admin token is not the sample', defined('ADMIN_TOKEN') && strlen(ADMIN_TOKEN) >= 16
         && ADMIN_TOKEN !== 'change-me');
    $add('SITE_URL is https', str_starts_with(SITE_URL, 'https://'), SITE_URL);
    $add('The shared core is loaded', defined('DROPS_CORE'), DROPS_CORE ?? '');
    $add('The shared media helpers are loaded', defined('DROPS_MEDIA'), DROPS_MEDIA ?? '');

    $dir = DROP_MEDIA_DIR;
    $add('The media folder is writable',
         (is_dir($dir) && is_writable($dir)) || is_writable(dirname($dir)), $dir);
    $add('Uploads bigger than this are silently discarded', true, prettyBytes(uploadCeiling()));

    // The price function has to agree with itself at a boundary. Cheap to check,
    // and the one piece of arithmetic everything else rests on.
    $fake = ['start_cents' => 5000, 'floor_cents' => 2000, 'step_cents' => 700,
             'step_seconds' => 60, 'opens_at' => gmdate('Y-m-d H:i:s', 1000000)];
    $ok = priceNow($fake, 1000000) === 5000
       && priceNow($fake, 1000059) === 5000
       && priceNow($fake, 1000060) === 4300
       && priceNow($fake, 1000299) === 2200
       && priceNow($fake, 1000300) === 2000
       && priceNow($fake, 9999999) === 2000;
    $add('The price ladder computes correctly', $ok,
         '$50 → $20 in $7 steps lands on $22 then the floor');

    $d = currentDropRow();
    if ($d) {
        $add('A drop is open', $d['status'] === 'live', $d['code'] . ' — ' . $d['status']);
        $ready = (int)db()->query('SELECT COUNT(*) FROM drp_buyers WHERE drop_id = ' . (int)$d['id']
                                  . ' AND payment_method IS NOT NULL')->fetchColumn();
        $room = (int)db()->query('SELECT COUNT(*) FROM drp_buyers WHERE drop_id = ' . (int)$d['id'])->fetchColumn();
        $add('Somebody in the room can actually claim', $ready > 0, $ready . ' of ' . $room . ' have a card');
    } else {
        $add('A drop is open', false, 'none');
    }

    return ['ok' => !array_filter($rows, fn($r) => !$r['ok']), 'checks' => $rows];
}

/* ------------------------------------------------------- the item pool --- */

/**
 * What the pool editor draws: every item the catalogue has, and which of them
 * this drop currently offers.
 */
function poolEditor(): array {
    requireAdmin();
    $r = currentDropRow();
    if (!$r) fail('Nothing running to edit.');
    return poolEditorState('drp_options', 'drop_id', (int) $r['id']);
}

/**
 * Replace the pool. Removing an item somebody is already holding is allowed
 * and changes nothing for them — the pool governs the picker, not rendering,
 * so their figure keeps whatever it was saved with. See pool.php.
 */
function setPool(array $in): array {
    requireAdmin();
    $r = currentDropRow();
    if (!$r) fail('Nothing running to edit.');
    $pool = poolReplace('drp_options', 'drop_id', (int) $r['id'], (array) ($in['items'] ?? []));
    audit((int) $r['id'], 'pool.set', ['count' => count($pool)]);
    return ['pool' => $pool];
}

/* --------------------------------------------------- start reminders --- */

/**
 * 'Tell me before it starts.' No figure, no account — somebody who wants to be
 * at the opening bell should not have to build a stick figure first.
 *
 * Only offered while the drop has NOT opened. A reminder for something already
 * running is just a slower way of saying "it is running".
 */
function remindMe(array $in): array {
    $d = currentDropRow();
    if (!$d) fail('Nothing scheduled.');
    if ($d['status'] !== 'live') fail('That drop is not open for reminders.');
    if (strtotime($d['opens_at'] . ' UTC') <= time()) {
        fail('That one has already started \u2014 the page is live right now.');
    }
    return remindSignUp('drp_reminders', (int) $d['id'],
                        (string) ($in['email'] ?? ''), (int) ($in['lead'] ?? 10));
}



/* ================================================================= router */

if (!$chicken_is_endpoint) return;

$action = (string)($_GET['action'] ?? '');
try {
    echo json_encode(match ($action) {
        'current'      => currentState(),
        'catalog'      => catalogAll(),
        'pulse'        => pulse(),
        'history'      => history(),
        'photos'       => ['photos' => mediaPhotos(currentDropRow()['code'] ?? null)],

        'register'     => register(body()),
        'me'           => me(body()),
        'setup_card'   => setupCard(body()),
        'alert'        => setAlert(body()),
        'take'         => take(body()),

        'new_drop'     => newDrop(body()),
        'update_drop'  => updateDrop(body()),
        'cancel_drop'  => cancelDrop(),
        'bar_buyer'    => barBuyer(body()),
        'retry_charge' => retryCharge(),
        'notify'       => notify(body()),
        'admin_state'  => adminState(),
        'remind'       => remindMe(body()),
        'pool_editor'  => poolEditor(),
        'set_pool'     => setPool(body()),

        'selfcheck'    => selfCheck(),

        'upload_photo' => (function () { requireAdmin();
                            $d = currentDropRow(); if (!$d) fail('No drop.');
                            $r = mediaUploadPhotos($d['code']);
                            audit((int)$d['id'], 'photos.uploaded', ['saved' => count($r['saved'])]);
                            return $r; })(),
        'delete_photo' => (function () { requireAdmin();
                            $d = currentDropRow(); if (!$d) fail('No drop.');
                            $r = mediaDeletePhoto($d['code'], (string)(body()['file'] ?? ''));
                            audit((int)$d['id'], 'photo.deleted', []);
                            return $r; })(),
        'upload_video' => (function () { requireAdmin();
                            $d = currentDropRow(); if (!$d) fail('No drop.');
                            $r = mediaUploadVideo($d['code']);
                            audit((int)$d['id'], 'video.uploaded', ['bytes' => $r['bytes'] ?? 0]);
                            return $r; })(),
        'delete_video' => (function () { requireAdmin();
                            $d = currentDropRow(); if (!$d) fail('No drop.');
                            $r = mediaDeleteVideo($d['code']);
                            audit((int)$d['id'], 'video.deleted', []);
                            return $r; })(),

        default        => fail('Unknown action.', 404),
    });
} catch (PayNotInRelease $e) {
    fail($e->getMessage(), 501);
} catch (Throwable $e) {
    error_log('[chicken] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail('Server error.', 500);
}
