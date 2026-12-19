<?php
/**
 * Last Call — API
 * ===============
 *
 * A sealed-bid auction. One item. Everyone submits ONE hidden bid. Nothing is
 * revealed until the clock runs out, and then everything is, at once.
 *
 * Second price by default: the winner pays the SECOND-highest bid plus one
 * increment, not their own. Not generosity — in a first-price sealed auction
 * the right play is to bid under what the thing is worth to you, and how far
 * under depends on guessing the field, so everybody shades and the winner is
 * whoever guessed best rather than whoever wanted it most. Under second price
 * bidding exactly your number is optimal whatever anyone else does. There is
 * nothing to game, so the whole thing reduces to one honest question.
 *
 * Endpoints (all under api.php?action=…):
 *   GET  current   → the round, the room, the commitment chain, the pool
 *   GET  catalog   → every available head, build, legs and item
 *   GET  pulse     → tiny change-signature for polling
 *   GET  history   → finished rounds from v_lastcall_log
 *   GET  chain     → the commitment chain (amounts only after the close)
 *   POST register  → { name, email, hat, build, shoes, item } → { token }
 *   POST setup_card→ { token } → not part of this release: answers 501 (README, "Taking money")
 *   POST me        → { token } → own state, INCLUDING own bid. Never another's.
 *   POST bid       → { token, amount } → seals a bid, returns its commitment
 *
 *   POST new_round   → open a round                                  (admin)
 *   POST update_round→ title/blurb only while bids exist             (admin)
 *   POST close_round → close it early                                (admin)
 *   POST cancel_round→ pull it; nobody is charged                    (admin)
 *   POST bar_bidder  → { bidder_id, barred }                         (admin)
 *   POST retry_charge→                                               (admin)
 *   POST notify      → re-send the notices                           (admin)
 *   GET  admin_state → the drawer's view. Bid AMOUNTS are withheld until the
 *                      close here too — see adminState().            (admin)
 *   GET  selfcheck   → everything that must be true before money moves
 *
 * ---------------------------------------------------------------------------
 * THE ONE RULE THIS FILE EXISTS TO ENFORCE
 *
 * NO AMOUNT LEAVES THIS FILE BEFORE THE CLOSE, to anybody, including the
 * operator. A bidder sees their own and nothing else. Every place that could
 * emit an amount checks the clock first. If that rule is broken anywhere, the
 * entire premise of the app is gone and no amount of hashing puts it back.
 * ---------------------------------------------------------------------------
 */

declare(strict_types=1);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit(json_encode(['error' => 'config.php is missing. Copy config.sample.php to config.php and fill it in.']));
}
require_once __DIR__ . '/config.php';

define('DROP_KEY',               'lastcall');
define('DROP_AUDIT',             'lc_audit');
define('DROP_AUDIT_FK',          'round_id');
define('DROP_AUDIT_IP_PACKED',   false);
define('DROP_SLUGS_WITH_RETIRED', true);
define('DROP_CATALOG_KEY',       'slug');
require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/pool.php';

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
dropHiddenWrite('/drops/lastcall/');

$lastcall_is_endpoint = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($lastcall_is_endpoint) header('Content-Type: application/json');

/* ================================================================= reading */

function currentRoundRow(): ?array {
    $r = db()->query("SELECT * FROM lc_rounds
                      WHERE status IN ('open','closed','settled')
                      ORDER BY FIELD(status,'open','closed','settled'), id DESC LIMIT 1")->fetch();
    return $r ?: null;
}

function roundById(int $id): ?array {
    $st = db()->prepare('SELECT * FROM lc_rounds WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function bidderByToken(?string $token): ?array {
    $t = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{32}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM lc_bidders WHERE token = ?');
    $st->execute([$t]);
    return $st->fetch() ?: null;
}

function bidderToken(): string { return bin2hex(random_bytes(16)); }

/** Has the clock run out? The only question that decides what may be revealed. */
function isOver(array $r): bool {
    return $r['status'] !== 'open' || strtotime($r['closes_at'] . ' UTC') <= time();
}

/* ============================================================== the chain */

/**
 * One link.
 *
 * seal_salt is in the input, so a commitment cannot be recomputed by anyone
 * until the salt is published at the close — which is what keeps the amount
 * hidden while the commitment is public.
 *
 * nonce is per bid. Without it a $25 bid from bidder 7 in the third round would always
 * hash to the same value, and once the salt was out anyone could confirm a
 * guessed amount by trying it. With it there is nothing to guess against.
 *
 * prev_hash makes this a chain rather than a pile: alter or remove a bid in the
 * middle and every commitment after it stops matching. That is the property
 * worth having, because a pile of independent commitments can be silently
 * shortened.
 */
function commitFor(string $salt, int $roundId, int $bidderId, int $amount,
                   string $nonce, string $prev): string {
    return hash('sha256', $salt . '|' . $roundId . '|' . $bidderId . '|' . $amount
                        . '|' . $nonce . '|' . $prev);
}

/** The tip of the chain, or the genesis value for an empty round. */
function chainTip(int $roundId): string {
    $st = db()->prepare('SELECT commit_hash FROM lc_bids WHERE round_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$roundId]);
    $h = $st->fetchColumn();
    // Genesis is the round's own seal hash, so the chain is anchored to
    // something that was published before any bid existed.
    if ($h) return (string)$h;
    $r = roundById($roundId);
    return (string)($r['seal_hash'] ?? str_repeat('0', 64));
}

/**
 * The chain as the public may see it.
 *
 * Before the close: the commitment, who placed it and when. Never the amount,
 * never the nonce, never the salt.
 * After: everything, so the whole chain can be recomputed in the browser.
 */
function publicChain(array $r): array {
    $over = isOver($r);
    $st = db()->prepare('SELECT b.id, b.bidder_id, b.amount_cents, b.nonce, b.prev_hash,
                                b.commit_hash, b.superseded, b.created_at, d.display_name
                           FROM lc_bids b JOIN lc_bidders d ON d.id = b.bidder_id
                          WHERE b.round_id = ? ORDER BY b.id');
    $st->execute([(int)$r['id']]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $link = [
            'id'          => (int)$row['id'],
            'bidder_id'   => (int)$row['bidder_id'],
            'name'        => $row['display_name'],
            'commit_hash' => $row['commit_hash'],
            'prev_hash'   => $row['prev_hash'],
            'superseded'  => (bool)$row['superseded'],
            'at'          => sayTime($row['created_at']),
        ];
        if ($over) {
            $link['amount_cents'] = (int)$row['amount_cents'];
            $link['amount']       = money((int)$row['amount_cents']);
            $link['nonce']        = $row['nonce'];
        }
        $out[] = $link;
    }
    return $out;
}

/* ================================================================ closing */

/**
 * Work out who won and at what, then charge them.
 *
 * Idempotent on the status column: the UPDATE only fires while the round is
 * still 'open', and its rowCount decides whether any of the rest runs. There is
 * no cron on this host, so whichever visitor loads the page after the clock ran
 * out is the one who closes it — that has to be safe to happen twice at once.
 */
function sweepClose(): void {
    $pdo = db();
    $r = $pdo->query("SELECT * FROM lc_rounds
                       WHERE status = 'open' AND closes_at <= NOW() LIMIT 1")->fetch();
    if (!$r) return;
    closeRound((int)$r['id'], 'clock');
}

function closeRound(int $roundId, string $why): void {
    $pdo = db();

    $g = $pdo->prepare("UPDATE lc_rounds SET status = 'closed', closed_at = NOW(6), seal_revealed = 1
                         WHERE id = ? AND status = 'open'");
    $g->execute([$roundId]);
    if ($g->rowCount() !== 1) return;        // somebody else closed it first

    $r = roundById($roundId);
    if (!$r) return;

    /* The live bids, best first. The tie-break is the id, which is the order
       they were accepted in — so an identical amount placed later loses, and
       that is stated on the page before anybody bids. */
    $st = $pdo->prepare('SELECT b.*, d.barred FROM lc_bids b
                           JOIN lc_bidders d ON d.id = b.bidder_id
                          WHERE b.round_id = ? AND b.superseded = 0 AND d.barred = 0
                          ORDER BY b.amount_cents DESC, b.id ASC');
    $st->execute([$roundId]);
    $bids = $st->fetchAll();

    if (!$bids) {
        audit($roundId, 'round.closed', ['why' => $why, 'bids' => 0]);
        finishNotices($roundId);
        return;
    }

    $top = $bids[0];
    $winBid = (int)$top['amount_cents'];

    if ($winBid < (int)$r['reserve_cents']) {
        $pdo->prepare("UPDATE lc_rounds SET status = 'closed' WHERE id = ?")->execute([$roundId]);
        audit($roundId, 'round.reserve_not_met', ['top' => $winBid, 'reserve' => (int)$r['reserve_cents']]);
        finishNotices($roundId);
        return;
    }

    /* The runner-up is the best bid from a DIFFERENT bidder. Not simply
       $bids[1] — a bidder who raised their own bid has two live-looking rows
       only if supersede failed, but the guard costs nothing and the day it
       matters it matters a lot: paying second price against your own earlier
       bid is paying your own bid, which is the thing second price exists to
       avoid. */
    $runnerUp = null;
    foreach ($bids as $b) {
        if ((int)$b['bidder_id'] !== (int)$top['bidder_id']) { $runnerUp = (int)$b['amount_cents']; break; }
    }

    if ($r['pricing'] === 'first') {
        $pay = $winBid;
    } else {
        $floor = max((int)$r['reserve_cents'], (int)$r['min_cents']);
        $pay = $runnerUp === null ? $floor : $runnerUp + (int)$r['increment_cents'];
        // Never more than they actually bid. With one bidder, or a runner-up
        // within an increment of the top, this is the clamp that matters.
        $pay = min($pay, $winBid);
        $pay = max($pay, $floor);
        $pay = min($pay, $winBid);
    }

    $pdo->prepare('UPDATE lc_rounds SET winner_bidder_id = ?, winner_bid_cents = ?,
                                        winner_pay_cents = ?, runner_up_cents = ?
                    WHERE id = ?')
        ->execute([(int)$top['bidder_id'], $winBid, $pay, $runnerUp, $roundId]);

    audit($roundId, 'round.closed', ['why' => $why, 'bids' => count($bids),
                                     'winner' => (int)$top['bidder_id'],
                                     'bid' => $winBid, 'pay' => $pay, 'second' => $runnerUp]);

    $bs = $pdo->prepare('SELECT * FROM lc_bidders WHERE id = ?');
    $bs->execute([(int)$top['bidder_id']]);
    $winner = $bs->fetch();
    if ($winner) chargeWinner(roundById($roundId), $winner, $pay);

    finishNotices($roundId);
}

/** Everybody hears once, and only after the result is durable. */
function finishNotices(int $roundId): void {
    $pdo = db();
    $g = $pdo->prepare('UPDATE lc_rounds SET notices_sent = 1 WHERE id = ? AND notices_sent = 0');
    $g->execute([$roundId]);
    if ($g->rowCount() !== 1) return;
    try {
        $r = roundById($roundId);
        if ($r && $r['winner_bidder_id']) {
            notifyWinner($roundId, (int)$r['winner_bidder_id'], (int)$r['winner_pay_cents'],
                         (int)$r['winner_bid_cents'], $r['recovery_url']);
            notifyLosers($roundId, (int)$r['winner_bidder_id']);
            notifyAdmin($roundId, 'Closed. Winner pays ' . money((int)$r['winner_pay_cents'])
                                . ' on a bid of ' . money((int)$r['winner_bid_cents']) . '.');
        } else {
            notifyNoSale($roundId);
        }
    } catch (Throwable $e) {
        error_log('[lastcall] close notices: ' . $e->getMessage());
    }
}

function chargeWinner(array $r, array $b, int $amount): array {
    $roundId = (int)$r['id'];
    if ($amount <= 0 || !$b['pay_customer'] || !$b['payment_method']) {
        db()->prepare("UPDATE lc_rounds SET charge_status = 'failed' WHERE id = ?")->execute([$roundId]);
        recordCharge($roundId, (int)$b['id'], 'nocard', null, $amount, 'failed');
        return ['status' => 'failed'];
    }

    $pi = payApi('payment_intents', [
        'amount'         => $amount,
        'currency'       => 'usd',
        'customer'       => (string)$b['pay_customer'],
        'payment_method' => (string)$b['payment_method'],
        'off_session'    => 'true',
        'confirm'        => 'true',
        'description'    => 'Last Call ' . $r['code'] . ' — ' . $r['title'],
        'metadata'       => ['round' => $r['code'], 'bidder' => (string)$b['id'], 'app' => 'lastcall'],
    ], 'POST', true, 'lc-' . $r['code'] . '-win');

    if (isset($pi['__error'])) {
        $err = $pi['__error'];
        recordCharge($roundId, (int)$b['id'], 'payment_intent', $err['payment_intent']['id'] ?? null,
                     $amount, 'failed', $err['message'] ?? 'declined');
        $rec = recoveryLink($r, (int)$b['id'], $amount);
        db()->prepare("UPDATE lc_rounds SET charge_status = 'failed', recovery_url = ? WHERE id = ?")
            ->execute([$rec, $roundId]);
        audit($roundId, 'charge.failed', ['bidder' => (int)$b['id']]);
        return ['status' => 'failed', 'recovery' => $rec];
    }

    $status = (string)($pi['status'] ?? 'unknown');
    recordCharge($roundId, (int)$b['id'], 'payment_intent', $pi['id'] ?? null, $amount, $status);
    if ($status === 'succeeded') {
        db()->prepare("UPDATE lc_rounds SET charge_status = 'paid', payment_intent = ? WHERE id = ?")
            ->execute([$pi['id'] ?? null, $roundId]);
        audit($roundId, 'charge.paid', ['bidder' => (int)$b['id'], 'cents' => $amount]);
        return ['status' => 'paid'];
    }
    $rec = recoveryLink($r, (int)$b['id'], $amount);
    db()->prepare("UPDATE lc_rounds SET charge_status = 'requires_action', payment_intent = ?,
                                        recovery_url = ? WHERE id = ?")
        ->execute([$pi['id'] ?? null, $rec, $roundId]);
    return ['status' => 'requires_action', 'recovery' => $rec];
}

function recoveryLink(array $r, int $bidderId, int $amount): ?string {
    try {
        $price = payApi('prices', [
            'currency'           => 'usd',
            'unit_amount'        => $amount,
            'product_data[name]' => 'Last Call ' . $r['code'] . ' — ' . $r['title'],
        ]);
        $link = payApi('payment_links', [
            'line_items[0][price]'    => $price['id'],
            'line_items[0][quantity]' => 1,
            'metadata[round]'         => $r['code'],
            'metadata[bidder]'        => (string)$bidderId,
            'metadata[app]'           => 'lastcall',
        ]);
        recordCharge((int)$r['id'], $bidderId, 'link', $link['id'] ?? null, $amount, 'open');
        return $link['url'] ?? null;
    } catch (Throwable $e) {
        error_log('[lastcall] recovery link: ' . $e->getMessage());
        return null;
    }
}

function recordCharge(?int $roundId, ?int $bidderId, string $object, ?string $ref, int $amount,
                      string $status, ?string $note = null): void {
    try {
        db()->prepare('INSERT INTO lc_payments (round_id, bidder_id, object, ref, amount_cents, status)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$roundId, $bidderId, $object, $ref, $amount,
                       $note ? substr($status . ': ' . $note, 0, 32) : $status]);
    } catch (Throwable $e) {
        error_log('[lastcall] recordCharge: ' . $e->getMessage());
    }
}

/* =============================================================== identity */

function bidderHasBid(int $bidderId): bool {
    $st = db()->prepare('SELECT 1 FROM lc_bids WHERE bidder_id = ? LIMIT 1');
    $st->execute([$bidderId]);
    return (bool)$st->fetchColumn();
}

function sendBidderLink(array $b, array $r): void {
    $link = rtrim(SITE_URL, '/') . '/drops/lastcall/?t=' . rawurlencode($b['token']);
    $msg  = "You are already in the room for " . $r['title'] . " (" . $r['code'] . ").\n\n"
          . "This link is you. Open it to change your figure, place or change your bid:\n\n"
          . $link . "\n\n"
          . "Do not forward it — anyone holding it is you, including for the card on file\n"
          . "and for seeing what you bid.\n";
    sendNotice((int)$r['id'], (string)$b['email'], 'link', 'Your link back into ' . $r['title'], $msg);
}

/**
 * Join the room, or restyle if already in it.
 *
 * An email address is not proof of identity. This endpoint in the auction once
 * took a name and an address and handed back the matching bidder's token, card
 * and ceiling — an account takeover from a guessed address, reproduced and used
 * to place a real bid before it was closed. Here it would also hand over a
 * sealed bid, so the same gate is in place: a registration for an address
 * already in the room is answered by emailing that address its link, and by
 * telling the caller nothing else.
 */
function register(array $in): array {
    sweepClose();
    $r = currentRoundRow();
    if (!$r) fail('No round is open right now.');
    if ($r['status'] !== 'open') fail('That round is finished.');

    $name  = trim((string)($in['name'] ?? ''));
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if ($name === '' || mb_strlen($name) > 40) fail('A name, up to 40 characters.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');

    $hats   = poolFor('lc_options', 'round_id', (int)$r['id'], 'hat');
    $builds = poolFor('lc_options', 'round_id', (int)$r['id'], 'build');
    $shoes  = poolFor('lc_options', 'round_id', (int)$r['id'], 'shoe');
    $items  = poolFor('lc_options', 'round_id', (int)$r['id'], 'item');

    $spec = [
        'hat'   => oneOf($hats,   $in['hat'] ?? null,   $hats[0]   ?? 'trucker'),
        'build' => oneOf($builds, $in['build'] ?? null, $builds[0] ?? 'stick'),
        'shoe'  => oneOf($shoes,  $in['shoes'] ?? null, $shoes[0]  ?? 'swoopz'),
        'item'  => oneOf($items,  $in['item'] ?? null,  $items[0]  ?? 'hammer'),
    ];

    $st = db()->prepare('SELECT * FROM lc_bidders WHERE round_id = ? AND email = ?');
    $st->execute([(int)$r['id'], $email]);
    $row = $st->fetch();

    if ($row) {
        $sent = (string)($in['token'] ?? '');
        if ($sent === '' || !hash_equals((string)$row['token'], $sent)) {
            sendBidderLink($row, $r);
            audit((int)$r['id'], 'bidder.recover', ['id' => (int)$row['id']]);
            return ['recovered' => true,
                    'message'   => 'That address is already in the room for this round. '
                                 . 'I have emailed the link that puts you back in.'];
        }
        $locked  = bidderHasBid((int)$row['id']);
        $newName = $locked ? (string)$row['display_name'] : $name;
        db()->prepare('UPDATE lc_bidders SET display_name = ?, hat_slug = ?, build_slug = ?,
                                             shoe_slug = ?, item_slug = ? WHERE id = ?')
            ->execute([$newName, $spec['hat'], $spec['build'], $spec['shoe'], $spec['item'], (int)$row['id']]);
        audit((int)$r['id'], 'bidder.restyle', ['id' => (int)$row['id'], 'name_locked' => $locked]);
        $fresh = db()->prepare('SELECT * FROM lc_bidders WHERE id = ?');
        $fresh->execute([(int)$row['id']]);
        return ['token' => $row['token'], 'bidder' => bidderSelf($fresh->fetch())];
    }

    $token = bidderToken();
    db()->prepare('INSERT INTO lc_bidders (round_id, display_name, email, token,
                                           hat_slug, build_slug, shoe_slug, item_slug)
                   VALUES (?,?,?,?,?,?,?,?)')
        ->execute([(int)$r['id'], $name, $email, $token,
                   $spec['hat'], $spec['build'], $spec['shoe'], $spec['item']]);
    $id = (int)db()->lastInsertId();
    audit((int)$r['id'], 'bidder.joined', ['id' => $id]);
    $fresh = db()->prepare('SELECT * FROM lc_bidders WHERE id = ?');
    $fresh->execute([$id]);
    return ['token' => $token, 'bidder' => bidderSelf($fresh->fetch())];
}

/** A bidder's own state. Their own bid is theirs to see; nobody else's is. */
function bidderSelf(array $b): array {
    $st = db()->prepare('SELECT amount_cents, commit_hash, created_at FROM lc_bids
                          WHERE bidder_id = ? AND superseded = 0 ORDER BY id DESC LIMIT 1');
    $st->execute([(int)$b['id']]);
    $bid = $st->fetch() ?: null;

    return [
        'id'          => (int)$b['id'],
        'name'        => $b['display_name'],
        'email'       => $b['email'],
        'has_card'    => $b['payment_method'] !== null,
        'card_brand'  => $b['card_brand'],
        'card_last4'  => $b['card_last4'],
        'barred'      => (bool)$b['barred'],
        'name_locked' => bidderHasBid((int)$b['id']),
        'my_bid'      => $bid ? (int)$bid['amount_cents'] : null,
        'my_commit'   => $bid ? $bid['commit_hash'] : null,
        'my_bid_at'   => $bid ? sayTime($bid['created_at']) : null,
        'spec'        => ['hat' => $b['hat_slug'], 'build' => $b['build_slug'],
                          'shoes' => $b['shoe_slug'], 'item' => $b['item_slug']],
    ];
}

function me(array $in): array {
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this round.', 403);
    return ['bidder' => bidderSelf($b)];
}

function setupCard(array $in): array {
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) fail('Join the room first.', 403);
    $r = roundById((int)$b['round_id']);
    if (!$r || $r['status'] !== 'open') fail('That round is not open.');

    $customer = $b['pay_customer'];
    if (!$customer) {
        $c = payApi('customers', [
            'email'    => $b['email'],
            'name'     => $b['display_name'],
            'metadata' => ['round' => $r['code'], 'bidder' => (string)$b['id'], 'app' => 'lastcall'],
        ]);
        $customer = $c['id'];
        db()->prepare('UPDATE lc_bidders SET pay_customer = ? WHERE id = ?')
            ->execute([$customer, (int)$b['id']]);
    }
    $s = payApi('checkout/sessions', [
        'mode'        => 'setup',
        // REQUIRED in setup mode even though no money moves. Leave it out and
        // the payment provider answers 400 "Missing required param: currency", which the
        // router flattens to "Server error." and the page gives no hint at all.
        'currency'    => 'usd',
        'customer'    => $customer,
        'success_url' => rtrim(SITE_URL, '/') . '/drops/lastcall/?t=' . rawurlencode($b['token']) . '&card=1',
        'cancel_url'  => rtrim(SITE_URL, '/') . '/drops/lastcall/?t=' . rawurlencode($b['token']) . '&card=0',
        'metadata'    => ['round' => $r['code'], 'bidder' => (string)$b['id'], 'app' => 'lastcall'],
        'setup_intent_data' => ['metadata' => ['bidder' => (string)$b['id'], 'app' => 'lastcall']],
    ]);
    recordCharge((int)$r['id'], (int)$b['id'], 'setup_session', $s['id'] ?? null, 0, 'open');
    audit((int)$r['id'], 'card.setup_started', ['bidder' => (int)$b['id']]);
    return ['url' => $s['url']];
}

/* =================================================================== bids */

/**
 * Seal a bid.
 *
 * THE APPEND MUST BE SERIAL. Two bids landing together could otherwise read the
 * same chain tip and both write prev_hash pointing at it — a fork, and a forked
 * chain verifies for neither branch. Unlike The Drop's claim, which a single
 * conditional UPDATE settles, this genuinely needs a lock: the new row's
 * contents DEPEND on the current tip, so the read and the write have to be one
 * unit. SELECT … FOR UPDATE on the round row is that unit; every bid in a round
 * queues behind the same row and the chain comes out linear.
 *
 * A bidder may change their mind until the close. A change APPENDS — it never
 * edits the old row, because that row has a commitment somebody already holds.
 * The old row is marked superseded and stays in the chain, which is the point:
 * removing it would break every link after it.
 */
function placeBid(array $in): array {
    $pdo = db();
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this round.', 403);
    if ($b['barred']) fail('You cannot bid on this round.', 403);
    if (!$b['payment_method']) {
        fail('Put a card down first. The winner is charged the moment the clock stops — '
           . 'there is no pay-later here.');
    }

    sweepClose();
    $amount = toCents($in['amount'] ?? 0);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM lc_rounds WHERE id = ? FOR UPDATE');
        $st->execute([(int)$b['round_id']]);
        $r = $st->fetch();
        if (!$r) { $pdo->rollBack(); fail('That round is gone.', 404); }
        if ($r['status'] !== 'open') { $pdo->rollBack(); fail('That round is closed. Bids are sealed until they all open at once.'); }
        if (strtotime($r['closes_at'] . ' UTC') <= time()) {
            $pdo->rollBack();
            sweepClose();
            fail('The clock ran out while that was in flight. Nothing was recorded.');
        }
        if (strtotime($r['opens_at'] . ' UTC') > time()) { $pdo->rollBack(); fail('It has not opened yet.'); }
        if ($amount < (int)$r['min_cents']) {
            $pdo->rollBack();
            fail('The lowest bid this round takes is ' . money((int)$r['min_cents']) . '.');
        }

        // The tip, read inside the lock so nothing can append between here and
        // the INSERT below.
        $tipSt = $pdo->prepare('SELECT commit_hash FROM lc_bids WHERE round_id = ? ORDER BY id DESC LIMIT 1');
        $tipSt->execute([(int)$r['id']]);
        $prev = (string)($tipSt->fetchColumn() ?: $r['seal_hash']);

        $nonce  = bin2hex(random_bytes(16));
        $commit = commitFor((string)$r['seal_salt'], (int)$r['id'], (int)$b['id'], $amount, $nonce, $prev);

        $pdo->prepare('UPDATE lc_bids SET superseded = 1 WHERE bidder_id = ? AND superseded = 0')
            ->execute([(int)$b['id']]);
        $pdo->prepare('INSERT INTO lc_bids (round_id, bidder_id, amount_cents, nonce, prev_hash,
                                            commit_hash, created_at)
                       VALUES (?,?,?,?,?,?,NOW(6))')
            ->execute([(int)$r['id'], (int)$b['id'], $amount, $nonce, $prev, $commit]);
        $bidId = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // Deliberately NOT audited with the amount. The audit trail is readable in
    // the drawer, and an operator who can see a sealed bid there has the sealed
    // auction only as a figure of speech.
    audit((int)$b['round_id'], 'bid.sealed', ['bidder' => (int)$b['id'], 'bid' => $bidId]);

    return [
        'sealed'      => true,
        'commit_hash' => $commit,
        'bid_id'      => $bidId,
        'message'     => 'Sealed. Nobody can see it — including me — until the clock stops.',
    ];
}

/* ================================================================ reading */

function publicRound(?array $r): ?array {
    if (!$r) return null;
    $over = isOver($r);
    $now  = time();

    $winner = null;
    if ($r['winner_bidder_id']) {
        $st = db()->prepare('SELECT display_name FROM lc_bidders WHERE id = ?');
        $st->execute([(int)$r['winner_bidder_id']]);
        $winner = $st->fetchColumn() ?: null;
    }

    $out = [
        'id'            => (int)$r['id'],
        'code'          => $r['code'],
        'title'         => $r['title'],
        'blurb'         => $r['blurb'],
        'status'        => $r['status'],
        'pricing'       => $r['pricing'],
        'min_cents'     => (int)$r['min_cents'],
        'increment_cents' => (int)$r['increment_cents'],
        'has_reserve'   => (int)$r['reserve_cents'] > 0,
        'opens_at'      => sayTime($r['opens_at']),
        'closes_at'     => sayTime($r['closes_at']),
        'closes_epoch'  => strtotime($r['closes_at'] . ' UTC'),
        'opens_epoch'   => strtotime($r['opens_at'] . ' UTC'),
        'seconds_left'  => max(0, strtotime($r['closes_at'] . ' UTC') - $now),
        'over'          => $over,
        // Published before a single bid existed. The salt behind it is not, until
        // the close.
        'seal_hash'     => $r['seal_hash'],
        'seal_salt'     => $over ? $r['seal_salt'] : null,
        'bid_count'     => (int)db()->query('SELECT COUNT(*) FROM lc_bids WHERE round_id = ' . (int)$r['id']
                                            . ' AND superseded = 0')->fetchColumn(),
        'room_size'     => (int)db()->query('SELECT COUNT(*) FROM lc_bidders WHERE round_id = ' . (int)$r['id'])->fetchColumn(),
        'charge_status' => $r['charge_status'],
        'photos'        => mediaPhotos($r['code']),
        'video'         => mediaVideo($r['code']),
        'video_limit'   => mediaVideoLimit(),
    ];

    /* Everything below this line is an AMOUNT, and none of it exists before the
       close. One `if`, one place, so there is a single thing to get right. */
    if ($over) {
        $out['winner_name']      = $winner;
        $out['winner_bid_cents'] = $r['winner_bid_cents'] !== null ? (int)$r['winner_bid_cents'] : null;
        $out['winner_pay_cents'] = $r['winner_pay_cents'] !== null ? (int)$r['winner_pay_cents'] : null;
        $out['runner_up_cents']  = $r['runner_up_cents']  !== null ? (int)$r['runner_up_cents']  : null;
        $out['reserve_cents']    = (int)$r['reserve_cents'];
        $out['closed_at']        = sayTime($r['closed_at']);
        $out['saved']            = ($r['winner_bid_cents'] !== null && $r['winner_pay_cents'] !== null)
                                   ? (int)$r['winner_bid_cents'] - (int)$r['winner_pay_cents'] : null;
    }
    return $out;
}

function roomOf(int $roundId): array {
    $st = db()->prepare('SELECT d.id, d.display_name, d.hat_slug, d.build_slug, d.shoe_slug, d.item_slug,
                                d.payment_method IS NOT NULL AS has_card,
                                EXISTS(SELECT 1 FROM lc_bids b WHERE b.bidder_id = d.id AND b.superseded = 0) AS has_bid
                           FROM lc_bidders d WHERE d.round_id = ? AND d.barred = 0 ORDER BY d.id');
    $st->execute([$roundId]);
    $out = [];
    foreach ($st->fetchAll() as $x) {
        // has_bid, never how much. Knowing WHO has committed is part of the
        // tension; knowing what they committed would end it.
        $out[] = [
            'id'       => (int)$x['id'],
            'name'     => $x['display_name'],
            'has_card' => (bool)$x['has_card'],
            'has_bid'  => (bool)$x['has_bid'],
            'spec'     => ['hat' => $x['hat_slug'], 'build' => $x['build_slug'],
                           'shoes' => $x['shoe_slug'], 'item' => $x['item_slug']],
        ];
    }
    return $out;
}

function currentState(): array {
    sweepClose();
    $r = currentRoundRow();
    return [
        'round' => publicRound($r),
        'now'   => time(),
        'room'  => $r ? roomOf((int)$r['id']) : [],
        'chain' => $r ? publicChain($r) : [],
        'pool'  => $r ? [
            'hat'   => poolFor('lc_options', 'round_id', (int)$r['id'], 'hat'),
            'build' => poolFor('lc_options', 'round_id', (int)$r['id'], 'build'),
            'shoe'  => poolFor('lc_options', 'round_id', (int)$r['id'], 'shoe'),
            'item'  => poolFor('lc_options', 'round_id', (int)$r['id'], 'item'),
        ] : null,
    ];
}

function pulse(): array {
    sweepClose();
    $r = currentRoundRow();
    if (!$r) return ['sig' => 'none', 'now' => time()];
    $n = (int)db()->query('SELECT COUNT(*) FROM lc_bids WHERE round_id = ' . (int)$r['id'])->fetchColumn();
    $room = (int)db()->query('SELECT COUNT(*) FROM lc_bidders WHERE round_id = ' . (int)$r['id'])->fetchColumn();
    return [
        // The bid COUNT moves the signature; no amount ever does, because the
        // signature is public and a number that tracks amounts is an amount.
        'sig'    => implode(':', [$r['code'], $r['status'], (string)$n, (string)$room, $r['charge_status']]),
        'status' => $r['status'],
        'left'   => max(0, strtotime($r['closes_at'] . ' UTC') - time()),
        'now'    => time(),
    ];
}

function history(): array {
    return ['rounds' => db()->query('SELECT * FROM v_lastcall_log LIMIT 30')->fetchAll()];
}

/* ================================================================ notices */

function sendNotice(?int $roundId, string $to, string $role, string $subject, string $msg,
                    ?string $replyTo = null): void {
    $ok = dropMail($to, $subject, $msg, $replyTo);
    try {
        db()->prepare('INSERT INTO lc_notices (round_id, to_email, role, subject, body, ok)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$roundId, $to, $role, $subject, $msg, $ok ? 1 : 0]);
    } catch (Throwable $e) {
        error_log('[lastcall] notice row: ' . $e->getMessage());
    }
}

function notifyWinner(int $roundId, int $bidderId, int $pay, int $bid, ?string $recovery): void {
    $r = roundById($roundId);
    $st = db()->prepare('SELECT * FROM lc_bidders WHERE id = ?');
    $st->execute([$bidderId]);
    $b = $st->fetch();
    if (!$r || !$b) return;

    $card = $b['card_brand'] ? $b['card_brand'] . ' ••' . $b['card_last4'] : 'the card on file';
    $msg  = "You won " . $r['title'] . ".\n\n"
          . "You bid " . money($bid) . ". You pay " . money($pay) . ".\n\n";
    if ($r['pricing'] === 'second') {
        $msg .= $pay < $bid
            ? "That is not a mistake. Second price: the winner pays one increment over the NEXT\n"
              . "highest bid, not their own. The next best was " . money((int)$r['runner_up_cents'])
              . ", so you keep the " . money($bid - $pay) . " difference.\n\n"
              . "Which is also why bidding your real number was the right move — it could only\n"
              . "ever have cost you what somebody else was genuinely willing to pay.\n\n"
            : "The next best bid was close enough that you pay your own number this time.\n\n";
    }
    $msg .= $recovery
        ? "The charge to " . $card . " did not go through on its own — cards often want their\n"
          . "owner present for a payment they did not start. Finish it here:\n\n" . $recovery . "\n\n"
          . "The item is yours; this is only the payment.\n"
        : "Charged to " . $card . ". Nothing else for you to do.\n";

    sendNotice($roundId, (string)$b['email'], 'winner',
               'You won ' . $r['title'] . ' — you pay ' . money($pay), $msg);
}

/**
 * Everybody who did not win.
 *
 * Their own bid goes in their own email, and the winning numbers go in too,
 * because they are public the moment the round closes and withholding them
 * would only make the email useless. Nobody else's losing bid is named.
 */
function notifyLosers(int $roundId, int $winnerId): void {
    $r = roundById($roundId);
    if (!$r) return;
    $st = db()->prepare('SELECT d.*, (SELECT amount_cents FROM lc_bids b
                                       WHERE b.bidder_id = d.id AND b.superseded = 0
                                       ORDER BY b.id DESC LIMIT 1) AS my_bid
                           FROM lc_bidders d
                          WHERE d.round_id = ? AND d.id <> ? AND d.barred = 0');
    $st->execute([$roundId, $winnerId]);
    $ws = db()->prepare('SELECT display_name FROM lc_bidders WHERE id = ?');
    $ws->execute([$winnerId]);
    $who = $ws->fetchColumn() ?: 'somebody';

    foreach ($st->fetchAll() as $b) {
        $msg = $r['title'] . " is decided. " . $who . " won it at "
             . money((int)$r['winner_pay_cents']) . ".\n\n";
        $msg .= $b['my_bid'] !== null
            ? "You bid " . money((int)$b['my_bid']) . ".\n\n"
            : "You did not place a bid.\n\n";
        $msg .= "Every bid is now published, along with the salt, so you can recompute the whole\n"
              . "chain yourself and confirm nothing was added, removed or altered after the fact:\n\n"
              . rtrim(SITE_URL, '/') . "/drops/lastcall/\n\n"
              . "The page does that check in your browser before it will show you a result.\n";
        sendNotice($roundId, (string)$b['email'], 'lost',
                   $r['title'] . ' went at ' . money((int)$r['winner_pay_cents']), $msg);
    }
}

function notifyNoSale(int $roundId): void {
    $r = roundById($roundId);
    if (!$r) return;
    $st = db()->prepare('SELECT * FROM lc_bidders WHERE round_id = ? AND barred = 0');
    $st->execute([$roundId]);
    foreach ($st->fetchAll() as $b) {
        $msg = $r['title'] . " closed without a sale"
             . ((int)$r['reserve_cents'] > 0 ? " — nothing reached the reserve." : ".") . "\n\n"
             . "Nobody was charged. Every bid is published now if you want to look.\n";
        sendNotice($roundId, (string)$b['email'], 'nosale', $r['title'] . ' closed unsold', $msg);
    }
    notifyAdmin($roundId, 'Closed with no sale.');
}

function notifyAdmin(int $roundId, string $line): void {
    $r = roundById($roundId);
    $msg = $line . "\n\n"
         . 'Round: ' . ($r['code'] ?? '?') . ' — ' . ($r['title'] ?? '?') . "\n"
         . 'Admin: ' . rtrim(SITE_URL, '/') . "/drops/lastcall/admin.php\n";
    sendNotice($roundId, ADMIN_EMAIL, 'admin', '[last call] ' . $line, $msg);
}

function notify(array $in): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('No round to notify about.');
    if ($r['status'] === 'open') fail('That round has not closed yet.');
    db()->prepare('UPDATE lc_rounds SET notices_sent = 0 WHERE id = ?')->execute([(int)$r['id']]);
    finishNotices((int)$r['id']);
    return ['ok' => true];
}

/* ================================================================== admin */

function roundCode(): string {
    $n = (int)db()->query('SELECT COUNT(*) FROM lc_rounds')->fetchColumn();
    do {
        $n++;
        $code = sprintf('LC%04d', $n);
        $st = db()->prepare('SELECT 1 FROM lc_rounds WHERE code = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}

function newRound(array $in): array {
    requireAdmin();
    $min   = toCents($in['min'] ?? 1);
    $inc   = toCents($in['increment'] ?? 1);
    $res   = toCents($in['reserve'] ?? 0);
    $hours = max(1, min(720, (int)($in['hours'] ?? 48)));
    $opensIn = max(0, min(30 * 86400, (int)($in['opens_in'] ?? 0)));
    $pricing = ($in['pricing'] ?? 'second') === 'first' ? 'first' : 'second';

    if ($min <= 0) fail('A minimum bid of something.');
    if ($inc <= 0) fail('The increment has to be more than nothing.');
    if ($res > 0 && $res < $min) fail('A reserve below the minimum bid can never bind. Raise it or drop it.');

    $pdo = db();
    $pdo->prepare("UPDATE lc_rounds SET status = 'cancelled' WHERE status = 'open'")->execute();

    /* The salt is 32 random bytes and its hash is published immediately, before
       a single bid can exist. That ordering is the whole claim: a salt chosen
       later could be chosen to suit the bids. */
    $salt = bin2hex(random_bytes(32));
    $salt = substr($salt, 0, 64);
    $hash = hash('sha256', $salt);

    $code = roundCode();
    $opensAt  = gmdate('Y-m-d H:i:s', time() + $opensIn);
    $closesAt = gmdate('Y-m-d H:i:s', time() + $opensIn + $hours * 3600);

    $pdo->prepare('INSERT INTO lc_rounds (code, title, blurb, pricing, min_cents, increment_cents,
                                          reserve_cents, opens_at, closes_at, seal_hash, seal_salt)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, trim((string)($in['title'] ?? '')) ?: 'Untitled round',
                   mb_substr(trim((string)($in['blurb'] ?? '')), 0, 400), $pricing,
                   $min, $inc, $res, $opensAt, $closesAt, $hash, $salt]);
    $id = (int)$pdo->lastInsertId();

    $slugs = is_array($in['pool'] ?? null) ? $in['pool'] : [];
    if ($slugs) {
        $ins = $pdo->prepare('INSERT IGNORE INTO lc_options (round_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE slug = ?');
        foreach ($slugs as $s) $ins->execute([$id, (string)$s]);
    }

    // The salt is NOT audited. The audit trail is readable in the drawer, and
    // a salt visible before the close is a sealed auction in name only.
    audit($id, 'round.opened', ['code' => $code, 'pricing' => $pricing, 'min' => $min,
                                'increment' => $inc, 'reserve' => $res, 'hours' => $hours,
                                'seal_hash' => $hash]);
    return ['round' => publicRound(roundById($id))];
}

/**
 * Change the live round.
 *
 * Title and blurb only, once a bid exists. Everything else — the minimum, the
 * increment, the reserve, the clock, the pricing rule — is a term somebody has
 * already bid under, and a sealed bid cannot be revisited in the light of a
 * changed rule because nobody can see it to revisit it. Before the first bid
 * they are all still open.
 */
function updateRound(array $in): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('No round is open.');
    if ($r['status'] !== 'open') fail('That round is finished.');

    $bids = (int)db()->query('SELECT COUNT(*) FROM lc_bids WHERE round_id = ' . (int)$r['id'])->fetchColumn();
    $sets = []; $args = [];

    if (array_key_exists('title', $in)) { $sets[] = 'title = ?'; $args[] = trim((string)$in['title']) ?: $r['title']; }
    if (array_key_exists('blurb', $in)) { $sets[] = 'blurb = ?'; $args[] = mb_substr(trim((string)$in['blurb']), 0, 400); }

    if ($bids === 0) {
        if (!empty($in['min']))       { $sets[] = 'min_cents = ?';       $args[] = toCents($in['min']); }
        if (!empty($in['increment'])) { $sets[] = 'increment_cents = ?'; $args[] = toCents($in['increment']); }
        if (array_key_exists('reserve', $in) && $in['reserve'] !== '') {
                                        $sets[] = 'reserve_cents = ?';   $args[] = toCents($in['reserve']); }
        if (!empty($in['hours'])) {
            $h = max(1, min(720, (int)$in['hours']));
            $sets[] = 'closes_at = ?';
            $args[] = gmdate('Y-m-d H:i:s', strtotime($r['opens_at'] . ' UTC') + $h * 3600);
        }
    } elseif (array_intersect(array_keys($in), ['min','increment','reserve','hours','pricing'])) {
        fail('There are sealed bids already. The terms they were placed under cannot change — '
           . 'and they cannot be revisited, because nobody can see them to revisit. '
           . 'Cancel and reopen if the rules are wrong.');
    }

    if (!$sets) fail('Nothing to change.');
    $args[] = (int)$r['id'];
    db()->prepare('UPDATE lc_rounds SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    if (array_key_exists('pool', $in) && is_array($in['pool'])) {
        db()->prepare('DELETE FROM lc_options WHERE round_id = ?')->execute([(int)$r['id']]);
        $ins = db()->prepare('INSERT IGNORE INTO lc_options (round_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE slug = ?');
        foreach ($in['pool'] as $s) $ins->execute([(int)$r['id'], (string)$s]);
    }
    audit((int)$r['id'], 'round.updated', ['sealed_bids' => $bids]);
    return ['round' => publicRound(roundById((int)$r['id']))];
}

function closeNow(): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('No round is open.');
    if ($r['status'] !== 'open') fail('Already closed.');
    closeRound((int)$r['id'], 'admin');
    return ['round' => publicRound(roundById((int)$r['id']))];
}

function cancelRound(): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('No round is open.');
    if ($r['status'] !== 'open') fail('That round is already finished. Refund in the payment provider instead.');
    db()->prepare("UPDATE lc_rounds SET status = 'cancelled', seal_revealed = 1 WHERE id = ?")
        ->execute([(int)$r['id']]);
    audit((int)$r['id'], 'round.cancelled', []);
    return ['ok' => true];
}

function barBidder(array $in): array {
    requireAdmin();
    $id = (int)($in['bidder_id'] ?? 0);
    if (!$id) fail('Which bidder?');
    db()->prepare('UPDATE lc_bidders SET barred = ? WHERE id = ?')
        ->execute([!empty($in['barred']) ? 1 : 0, $id]);
    audit(null, 'bidder.barred', ['id' => $id, 'barred' => !empty($in['barred'])]);
    return ['ok' => true];
}

function retryCharge(): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r || !$r['winner_bidder_id']) fail('Nothing to charge.');
    if ($r['charge_status'] === 'paid') fail('That one is already paid.');
    $st = db()->prepare('SELECT * FROM lc_bidders WHERE id = ?');
    $st->execute([(int)$r['winner_bidder_id']]);
    $b = $st->fetch();
    if (!$b) fail('That bidder is gone.');
    $res = chargeWinner($r, $b, (int)$r['winner_pay_cents']);
    return ['charge' => $res['status'], 'recovery' => $res['recovery'] ?? null];
}

/**
 * The drawer's view.
 *
 * BID AMOUNTS ARE WITHHELD HERE TOO until the round closes, and so is the salt.
 * The operator owns the database and can read them out of it whenever he wants
 * — this does not pretend otherwise. What it does is refuse to put them on a
 * screen he has open while the round is running, which is the difference
 * between a thing you could do and a thing you find yourself doing. The count
 * and who has bid are shown, because those are already public.
 */
function adminState(): array {
    requireAdmin();
    sweepClose();
    $r = currentRoundRow();
    $out = ['round' => publicRound($r), 'pay_mode' => payMode(), 'now' => time()];

    if ($r) {
        $over = isOver($r);
        $out['sealed'] = !$over;

        $b = db()->prepare('SELECT d.id, d.display_name, d.email, d.barred, d.card_brand, d.card_last4,
                                   d.payment_method IS NOT NULL AS ready, d.created_at,
                                   EXISTS(SELECT 1 FROM lc_bids x WHERE x.bidder_id = d.id AND x.superseded = 0) AS has_bid,
                                   (SELECT COUNT(*) FROM lc_bids x WHERE x.bidder_id = d.id) AS revisions
                              FROM lc_bidders d WHERE d.round_id = ? ORDER BY d.id');
        $b->execute([(int)$r['id']]);
        $rows = $b->fetchAll();
        if ($over) {
            $a = db()->prepare('SELECT amount_cents FROM lc_bids
                                 WHERE bidder_id = ? AND superseded = 0 ORDER BY id DESC LIMIT 1');
            foreach ($rows as &$row) {
                $a->execute([(int)$row['id']]);
                $v = $a->fetchColumn();
                $row['bid_cents'] = $v === false ? null : (int)$v;
            }
            unset($row);
        }
        $out['bidders'] = $rows;
        $out['chain']   = publicChain($r);

        $p = db()->prepare('SELECT object, ref, amount_cents, status, created_at FROM lc_payments
                             WHERE round_id = ? ORDER BY id DESC LIMIT 40');
        $p->execute([(int)$r['id']]);
        $out['payments'] = $p->fetchAll();

        $n = db()->prepare('SELECT to_email, role, subject, ok, created_at FROM lc_notices
                             WHERE round_id = ? ORDER BY id DESC LIMIT 40');
        $n->execute([(int)$r['id']]);
        $out['notices'] = $n->fetchAll();

        $t = db()->prepare('SELECT action, detail, created_at FROM lc_audit
                             WHERE round_id = ? ORDER BY id DESC LIMIT 40');
        $t->execute([(int)$r['id']]);
        $out['audit'] = $t->fetchAll();
    }
    $out['catalog'] = catalogAll();
    return $out;
}

function selfCheck(): array {
    requireAdmin();
    $rows = [];
    $add = function (string $what, bool $ok, string $note = '') use (&$rows) {
        $rows[] = ['check' => $what, 'ok' => $ok, 'note' => $note];
    };

    $add('PHP is 8.1 or newer', PHP_VERSION_ID >= 80100, PHP_VERSION);
    try { db()->query('SELECT 1'); $add('The database answers', true); }
    catch (Throwable $e) { $add('The database answers', false, $e->getMessage()); }
    foreach (['lc_rounds','lc_bidders','lc_bids','lc_options','lc_notices','lc_payments','lc_audit'] as $t) {
        try { db()->query('SELECT 1 FROM ' . $t . ' LIMIT 1'); $add('Table ' . $t . ' exists', true); }
        catch (Throwable $e) { $add('Table ' . $t . ' exists', false, 'run schema.sql'); }
    }
    try {
        $n = (int)db()->query('SELECT COUNT(*) FROM catalog WHERE retired = 0')->fetchColumn();
        $add('The shared catalog has figure pieces', $n > 0, $n . ' pieces');
    } catch (Throwable $e) { $add('The shared catalog has figure pieces', false, $e->getMessage()); }

    $add('Both clocks are on UTC', date_default_timezone_get() === 'UTC'
         && (string)db()->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00');
    $add('InnoDB is the engine (row locking is required here)',
         (string)db()->query("SELECT ENGINE FROM information_schema.TABLES
                               WHERE TABLE_NAME = 'lc_bids' AND TABLE_SCHEMA = DATABASE()")->fetchColumn() === 'InnoDB',
         'the bid chain needs SELECT … FOR UPDATE');

    $add('Payments', true, 'not part of this release: setup_card answers 501 (README, "Taking money")');
    $add('The admin token is not the sample', defined('ADMIN_TOKEN') && strlen(ADMIN_TOKEN) >= 16
         && ADMIN_TOKEN !== 'change-me');
    $add('SITE_URL is https', str_starts_with(SITE_URL, 'https://'), SITE_URL);
    $add('The shared core is loaded', defined('DROPS_CORE'), DROPS_CORE ?? '');
    $add('The shared media helpers are loaded', defined('DROPS_MEDIA'), DROPS_MEDIA ?? '');
    $add('The media folder is writable',
         (is_dir(DROP_MEDIA_DIR) && is_writable(DROP_MEDIA_DIR)) || is_writable(dirname(DROP_MEDIA_DIR)),
         DROP_MEDIA_DIR);

    /* The whole app rests on this arithmetic, so it is checked rather than
       assumed. Bids of 100/60/40: the winner bid 100, the next best is 60, the
       increment is 1, so they pay 61 — and never more than they bid. */
    $probe = function (array $amounts, int $inc, int $floor): array {
        rsort($amounts);
        $win = $amounts[0];
        $second = count($amounts) > 1 ? $amounts[1] : null;
        $pay = $second === null ? $floor : $second + $inc;
        $pay = min($pay, $win); $pay = max($pay, $floor); $pay = min($pay, $win);
        return ['win' => $win, 'pay' => $pay];
    };
    $a = $probe([10000, 6000, 4000], 100, 100);
    $b = $probe([10000], 100, 500);
    $c = $probe([10000, 9950], 100, 100);
    $add('Second price computes correctly',
         $a['pay'] === 6100 && $b['pay'] === 500 && $c['pay'] === 10000,
         '$100/$60 → pays $61; alone → the floor; $100 vs $99.50 → capped at their own bid');

    // The chain has to verify, end to end, for the round on the page.
    $r = currentRoundRow();
    if ($r) {
        $add('A round is open', $r['status'] === 'open', $r['code'] . ' — ' . $r['status']);
        $add('The seal hash matches its salt',
             !isOver($r) || hash('sha256', (string)$r['seal_salt']) === (string)$r['seal_hash'],
             isOver($r) ? 'checked' : 'salt stays sealed until the close');
        $ok = true; $why = '';
        $st = db()->prepare('SELECT * FROM lc_bids WHERE round_id = ? ORDER BY id');
        $st->execute([(int)$r['id']]);
        $prev = (string)$r['seal_hash'];
        foreach ($st->fetchAll() as $row) {
            $want = commitFor((string)$r['seal_salt'], (int)$r['id'], (int)$row['bidder_id'],
                              (int)$row['amount_cents'], (string)$row['nonce'], $prev);
            if (!hash_equals($want, (string)$row['commit_hash'])) { $ok = false; $why = 'breaks at bid ' . $row['id']; break; }
            if ((string)$row['prev_hash'] !== $prev) { $ok = false; $why = 'prev_hash wrong at bid ' . $row['id']; break; }
            $prev = (string)$row['commit_hash'];
        }
        $add('The commitment chain verifies', $ok, $why ?: 'every link recomputes');
        $ready = (int)db()->query('SELECT COUNT(*) FROM lc_bidders WHERE round_id = ' . (int)$r['id']
                                  . ' AND payment_method IS NOT NULL')->fetchColumn();
        $add('Somebody in the room can actually bid', $ready > 0, $ready . ' with a card');
    } else {
        $add('A round is open', false, 'none');
    }
    return ['ok' => !array_filter($rows, fn($x) => !$x['ok']), 'checks' => $rows];
}

/* ------------------------------------------------------- the item pool --- */

/**
 * What the pool editor draws: every item the catalogue has, and which of them
 * this round currently offers.
 */
function poolEditor(): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('Nothing running to edit.');
    return poolEditorState('lc_options', 'round_id', (int) $r['id']);
}

/**
 * Replace the pool. Removing an item somebody is already holding is allowed
 * and changes nothing for them — the pool governs the picker, not rendering,
 * so their figure keeps whatever it was saved with. See pool.php.
 */
function setPool(array $in): array {
    requireAdmin();
    $r = currentRoundRow();
    if (!$r) fail('Nothing running to edit.');
    $pool = poolReplace('lc_options', 'round_id', (int) $r['id'], (array) ($in['items'] ?? []));
    audit((int) $r['id'], 'pool.set', ['count' => count($pool)]);
    return ['pool' => $pool];
}


/* ================================================================= router */

if (!$lastcall_is_endpoint) return;

$action = (string)($_GET['action'] ?? '');
try {
    echo json_encode(match ($action) {
        'current'      => currentState(),
        'catalog'      => catalogAll(),
        'pulse'        => pulse(),
        'history'      => history(),
        'chain'        => (function () { sweepClose(); $r = currentRoundRow();
                            return ['chain' => $r ? publicChain($r) : [],
                                    'seal_hash' => $r['seal_hash'] ?? null,
                                    'seal_salt' => ($r && isOver($r)) ? $r['seal_salt'] : null]; })(),

        'register'     => register(body()),
        'me'           => me(body()),
        'setup_card'   => setupCard(body()),
        'bid'          => placeBid(body()),

        'new_round'    => newRound(body()),
        'update_round' => updateRound(body()),
        'close_round'  => closeNow(),
        'cancel_round' => cancelRound(),
        'bar_bidder'   => barBidder(body()),
        'retry_charge' => retryCharge(),
        'notify'       => notify(body()),
        'admin_state'  => adminState(),
        'pool_editor'  => poolEditor(),
        'set_pool'     => setPool(body()),

        'selfcheck'    => selfCheck(),

        'upload_photo' => (function () { requireAdmin();
                            $r = currentRoundRow(); if (!$r) fail('No round.');
                            $x = mediaUploadPhotos($r['code']);
                            audit((int)$r['id'], 'photos.uploaded', ['saved' => count($x['saved'])]);
                            return $x; })(),
        'delete_photo' => (function () { requireAdmin();
                            $r = currentRoundRow(); if (!$r) fail('No round.');
                            $x = mediaDeletePhoto($r['code'], (string)(body()['file'] ?? ''));
                            audit((int)$r['id'], 'photo.deleted', []); return $x; })(),
        'upload_video' => (function () { requireAdmin();
                            $r = currentRoundRow(); if (!$r) fail('No round.');
                            $x = mediaUploadVideo($r['code']);
                            audit((int)$r['id'], 'video.uploaded', ['bytes' => $x['bytes'] ?? 0]);
                            return $x; })(),
        'delete_video' => (function () { requireAdmin();
                            $r = currentRoundRow(); if (!$r) fail('No round.');
                            $x = mediaDeleteVideo($r['code']);
                            audit((int)$r['id'], 'video.deleted', []); return $x; })(),

        default        => fail('Unknown action.', 404),
    });
} catch (PayNotInRelease $e) {
    fail($e->getMessage(), 501);
} catch (Throwable $e) {
    error_log('[lastcall] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail('Server error.', 500);
}
