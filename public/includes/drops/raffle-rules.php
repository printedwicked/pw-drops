<?php
/**
 *
 * Pulled out of /drops/raffle/api.php so they can be required and tested on
 * their own (public/drops/raffle/tests/): api.php needs config.php and runs its
 * router when it is the requested script, this file defines functions and
 * does nothing else. api.php requires it; so does anything that requires
 * api.php (the payment provider webhook).
 *
 *   tw_public_stub()       what the public `current` payload says about one stub
 *   tw_draw_needs_admin()  whether a draw request must carry the admin token
 *   tw_safe_error()        the text a caller sees when a write throws
 *   tw_hold_cap()          the per-address cap on live holds
 */

declare(strict_types=1);

/** A one-way tag of a basket token: what the page may see instead of the token itself. */
function cartTag(?string $cart): ?string {
    return ($cart !== null && $cart !== '') ? substr(hash('sha256', $cart), 0, 16) : null;
}

/**
 * One stub as the public, unauthenticated `current` payload shows it.
 *
 * $t is the entries+holders row for the slot (or null when nobody has it).
 * A name, a ticket code and a figure go on the wall once the money has
 * cleared; how to reach the holder never does. The email used to ride along
 * on every paid stub, so anyone reading ?action=current (or the answer to
 * hold / release / a draw) could collect every buyer's address. The operator
 * sees addresses in the admin drawer, which reads admin_holds (admin token).
 */
function tw_public_stub(int $index, ?array $t): array {
    $paid = $t && ($t['status'] ?? null) === 'paid';
    return [
        'index'  => $index,
        'status' => $t ? $t['status'] : 'open',
        /* A one-way tag of the basket, never the basket itself. The raw
           token is the only thing release() and checkout() ask for, so
           publishing it let anyone reading `current` drop or check out
           another buyer's holds. The browser hashes its own token the
           same way to recognise which tiles are its. */
        'cart'   => cartTag($t['cart_token'] ?? null),
        // a name only goes on the wall once the money has cleared
        'holder' => $paid ? $t['display_name'] : null,
        'code'   => $paid ? $t['ticket_code'] : null,
        'at'      => $t['purchased_at'] ?? null,
        // unix seconds, so the browser can count down against server time
        'expires' => ($t && $t['status'] === 'held') ? (int)$t['expires_ts'] : null,
        'spec'   => $paid ? [
            'hat'    => $t['hat_slug'],
            'build'  => $t['build_slug'],
            'shoes'  => $t['shoe_slug'],
            'item'   => $t['item_slug'],
        ] : null,
    ];
}

/**
 * Does this draw need the admin token?
 *
 * Without one, a draw may only settle a wall whose announced battle time has
 * come: battle_at set and not in the future, both read off the database's
 * clock (UNIX_TIMESTAMP(battle_at) and UNIX_TIMESTAMP(), the same clock the
 * scheduled sweep's `battle_at <= NOW()` uses). Before that, a sold-out wall
 * is in its hour of notice and drawing it early is the operator's call.
 *
 * Once the time has come, the old rule still applies on top: a short field
 * (a refund since the sellout) is an early draw and needs the token, unless
 * the operator booked it as a draw-early time ($scheduledEarly, the sweep).
 */
function tw_draw_needs_admin(?int $battleAt, int $now, int $sold, int $slotCount, bool $scheduledEarly = false): bool {
    if ($battleAt === null || $battleAt > $now) return true;
    return $sold < $slotCount && !$scheduledEarly;
}

/**
 * The text a caller gets when a write throws.
 *
 * A DomainException is a message written for the buyer ("Nothing to draw.",
 * "That stub is not on this wall.") and goes out as it is. Anything else is
 * the server's business — a PDOException carries SQL, a TypeError a file path
 * — so it is logged with $where and the caller gets $fallback.
 */
function tw_safe_error(Throwable $e, string $fallback, string $where): string {
    if ($e instanceof DomainException) return $e->getMessage();
    error_log('[ticketwall] ' . $where . ': ' . get_class($e) . ': ' . $e->getMessage());
    return $fallback;
}

/** Live (unexpired, unpaid) holds one visitor address may have at once. config.php may set TW_HOLD_MAX_PER_IP. */
function tw_hold_max_per_ip(): int {
    return max(1, defined('TW_HOLD_MAX_PER_IP') ? (int) TW_HOLD_MAX_PER_IP : 12);
}

/**
 * The per-address hold cap, decided from what the throttle file remembers.
 *
 * $items are the holds this address made: ['g' => game id, 's' => slot index,
 * 'c' => cartTag, 'x' => expiry, unix seconds]. Expired ones are dropped on
 * the clock alone. Only when that still leaves $max or more is $isLive asked,
 * per item, whether the hold is still on the wall unpaid (it may have been
 * paid for or given back early) — so the database is consulted only for an
 * address that is already at the cap.
 *
 * Returns ['allowed' => bool, 'items' => the items still worth remembering].
 */
function tw_hold_cap(array $items, int $now, int $max, callable $isLive): array {
    $keep = [];
    foreach ($items as $it) {
        if (!is_array($it) || !isset($it['g'], $it['s'], $it['x'])) continue;
        if ((int) $it['x'] <= $now) continue;
        /* One entry per stub: re-holding a stub (hold, release, hold again)
           replaces its entry instead of counting it twice. Newest wins. */
        $keep[(int) $it['g'] . ':' . (int) $it['s']] = $it;
    }
    $keep = array_values($keep);
    if (count($keep) >= $max) {
        $keep = array_values(array_filter($keep, static fn(array $it): bool => (bool) $isLive($it)));
    }
    return ['allowed' => count($keep) < $max, 'items' => $keep];
}

/** recover: one link mail per address per this many seconds. */
const TW_RECOVER_ADDRESS_WINDOW = 600;
/** recover: this many requests (that would send) per visitor address per hour. */
const TW_RECOVER_IP_MAX    = 5;
const TW_RECOVER_IP_WINDOW = 3600;
