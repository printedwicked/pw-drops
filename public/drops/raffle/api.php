<?php
/**
 * Ticket Wall API
 *
 * Endpoints (all under api.php?action=…):
 *   GET  current   → the open game, its item pool, and every stub
 *   GET  catalog   → every available hat, shoe and item, grouped
 *   GET  pulse     → tiny change-signature for polling (status + counts)
 *   GET  history   → completed games from v_game_log
 *   POST hold      → { slot_index, name, email, hat, shoes, item, cart } — reserve a stub
 *   POST release   → { slot_index, cart }                                — give one back
 *   POST checkout  → not part of this release: answers 501 (see README, "Taking money")
 *   POST draw      → runs the draw once the wall is full and its battle time has come
 *                    (admin token forces it early)
 *   POST notify    → queues + sends notices for the last drawn game
 *   POST whoami    → { token } → whose restyle link this is
 *   POST restyle   → { token, hat, build, shoes, item }
 *                    restyles EVERY stub this holder has on the wall, not
 *                    just the next one -- see restyle()
 *   POST recover   → { email } → emails that holder their restyle link
 *   POST new_game  → { title, slots, price, prize, items[] }   (admin token)
 *   GET  stickers  → this run's sticker designs, read off disk
 *   POST upload_sticker → multipart "stickers[]", up to STICKER_MAX a game (admin token)
 *   POST delete_sticker → { id }                                          (admin token)
 *   POST set_prize      → { name, blurb }  what step 4 shows                 (admin token)
 *   POST upload_prize   → multipart "photo" or "photo[]", appends, max 10   (admin token)
 *   POST delete_prize_photo → { file? }  one by name, or all when absent     (admin token)
 *   POST upload_prize_video → multipart "video", one MP4, replaces any       (admin token)
 *   POST delete_prize_video →                                                (admin token)
 *
 * Sticker art is deliberately NOT in the database. The designs are a folder
 * of images per game code, and which one a buyer receives is decided by hand
 * out of a bag — there is nothing to join, so a table would only be a second
 * place for the same truth to live and go stale.
 *
 * Admin calls need:  X-Admin-Token: <ADMIN_TOKEN>
 */

declare(strict_types=1);

// All credentials live in config.php. Copy config.sample.php to config.php and
// edit that; nothing in this file needs changing between environments.
if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit(json_encode(['error' => 'config.php is missing. Copy config.sample.php to config.php and fill it in.']));
}
require_once __DIR__ . '/config.php';

/* ---- SHARED CORE ---------------------------------------------------------
 * db(), body(), fail(), audit(), the catalog reader, the
 * clock formatters, the upload guards and mail all live in
 * /includes/drops/core.php — ONE copy for every app under /drops/. They used
 * to be copied into each app's api.php, and the copies had already drifted:
 * this file's audit() could abort a draw when its INSERT failed, and the
 * auction's could not, because only one of them was wrapped.
 *
 * An app names itself before the require so the shared writers know which
 * tables belong to it. __DIR__-relative and not DOCUMENT_ROOT: this file is
 * also usable from a payment webhook of your own, or the CLI, where
 * DOCUMENT_ROOT is not set.
 */
define('DROP_KEY',               'ticketwall');
define('DROP_AUDIT',             'audit_log');
define('DROP_AUDIT_FK',          'game_id');
define('DROP_AUDIT_IP_PACKED',   true);        // this app stores inet_pton bytes
define('DROP_SLUGS_WITH_RETIRED', false);      // retired pieces are not offered
define('DROP_CATALOG_KEY',       'id');        // this app's JS reads `id`
require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/pool.php';
/* The rules that need no database (public stub, draw gate, error text, hold
   cap) and the file throttles, split out so tests can require them. */
require_once __DIR__ . '/../../includes/drops/raffle-rules.php';
require_once __DIR__ . '/../../includes/drops/throttle.php';

// A payment webhook of your own may require this file, so the router at the
// bottom only runs when api.php is the page actually being requested.
$ticketwall_is_endpoint = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($ticketwall_is_endpoint) header('Content-Type: application/json');

/* ---- ONE CLOCK -----------------------------------------------------------
 * Every countdown on this page is the browser comparing a timestamp against
 * `now`. `now` is PHP's time(). The timestamps were MySQL's — NOW(), DATE_ADD,
 * UNIX_TIMESTAMP — and MySQL was interpreting them in whatever session
 * timezone the host happened to hand it, which need not be PHP's.
 *
 * The battle scheduled an hour out arrived at the browser reading five hours
 * PAST, so the countdown opened at 0:00. Meanwhile MySQL, comparing its own
 * NOW() against its own value, correctly saw the future and never drew — which
 * is why the animation never ran either. Both halves were behaving perfectly
 * and disagreeing by exactly one timezone offset.
 *
 * Pinning both to UTC is the fix, and it has to be both: pinning PHP alone
 * leaves MySQL free, and pinning MySQL alone leaves PHP parsing its strings in
 * the wrong zone. Held tickets had the same bug for the same reason — their
 * countdown just expires fast enough that nobody had caught it.
 *
 * UTC and not a local zone on purpose: stored instants stay
 * unambiguous, and the only place a human ever reads a time is sayTime(),
 * which converts to LOCAL_TZ at the last moment. A numeric offset rather than
 * a zone name because MySQL's named-zone tables are frequently not loaded on
 * shared hosting, and a zone name would fail silently there.
 */
date_default_timezone_set('UTC');

/**
 * Everything that has to be true before real money is allowed to move, in one
 * place an operator can read. Returns findings rather than throwing: the point
 * is to see all of them at once, not to fix the first and rediscover the rest.
 *
 * Never prints a secret. Prefixes and lengths only — enough to tell a live key
 * from a test key and a pasted-with-a-space key from a good one.
 */
function selfCheck(): array {
    requireAdmin();

    $out  = [];
    $mode = 'none';

    $out[] = ['name' => 'Payments', 'ok' => true, 'state' => 'not part of this release',
              'note' => 'checkout() answers 501 until you wire a payment provider in (README, "Taking money").'];

    /* Not a wiring check — a legal one, and the reason it sits this high in
       the list. With both routes off, every entry on the wall was bought, and
       "no purchase necessary" is not true of this page. That is a decision to
       make deliberately with advice, not a thing to discover after a run. */
    $freeForm = defined('FREE_ENTRY_FORM') && FREE_ENTRY_FORM;
    $puzzle   = defined('PUZZLE_GAME') && PUZZLE_GAME;
    $routes   = ($freeForm ? 1 : 0) + ($puzzle ? 1 : 0);
    $out[] = ['name' => 'Free entry routes', 'ok' => $routes > 0,
              'state' => $routes === 0 ? 'none — purchase is the only way in'
                       : trim(($freeForm ? 'form ' : '') . ($puzzle ? 'puzzle' : '')),
              'note' => $routes === 0
                  ? 'FREE_ENTRY_FORM and PUZZLE_GAME are both false. Nothing on the page is a free entry; the footer bounty is a skill contest, not a way in.'
                  : 'At least one no-purchase route is open to the public.'];

    $https = str_starts_with(SITE_URL, 'https://');
    $out[] = ['name' => 'Site URL', 'ok' => $https && str_ends_with(SITE_URL, '/'),
              'state' => SITE_URL,
              'note' => 'Must be https and end in a slash — every link in a notice starts with it.'];

    /* The defect that fails AFTER money has moved: draw() writes 'won'/'lost',
       and a results.outcome enum that does not contain those values throws,
       rolls the draw back, and leaves paid buyers with no winner. */
    $enum = '';
    try {
        $row = db()->query("SHOW COLUMNS FROM results LIKE 'outcome'")->fetch();
        $enum = (string)($row['Type'] ?? '');
    } catch (Throwable $e) {
        $enum = 'unreadable';
    }
    $out[] = ['name' => 'results.outcome', 'ok' => str_contains($enum, "'won'") && str_contains($enum, "'lost'"),
              'state' => $enum ?: 'missing',
              'note' => "draw() writes 'won' and 'lost'. Any other enum throws after buyers have paid."];

    /* schema.sql has these. Without them hold() throws on an unknown column and
       nobody can claim a stub at all — a total, obvious outage rather than a
       subtle one, but worth naming here so the cause is one line away. */
    $hasBuild = false;
    try {
        $hasBuild = (bool)db()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'entries'
                AND COLUMN_NAME = 'build_slug'")->fetchColumn();
    } catch (Throwable $e) { /* reported as missing */ }
    $out[] = ['name' => 'entries.build_slug', 'ok' => $hasBuild,
              'state' => $hasBuild ? 'present' : 'missing',
              'note' => 'schema/schema.sql adds entries.build_slug. Claims will fail until it exists.'];

    $hasEarly = false;
    try {
        $hasEarly = (bool)db()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'games'
                AND COLUMN_NAME = 'draw_early_at'")->fetchColumn();
    } catch (Throwable $e) { /* reported as missing */ }
    $out[] = ['name' => 'games.draw_early_at', 'ok' => $hasEarly,
              'state' => $hasEarly ? 'present' : 'missing',
              'note' => 'schema/schema.sql adds games.draw_early_at. Without it the draw-early field and the scheduled sweep both fail.'];

    $liveHeads = 0;
    try {
        $liveHeads = (int)db()->query("SELECT COUNT(*) FROM catalog WHERE kind='hat' AND retired=0")->fetchColumn();
    } catch (Throwable $e) { /* reported as zero */ }
    $out[] = ['name' => 'Head styles', 'ok' => $liveHeads >= 5,
              'state' => $liveHeads . ' offered',
              'note' => 'Slugs must match HEADS in figures.js. A head the catalog does not know is silently swapped for the fallback.'];

    /* If these disagree the countdowns lie, and nothing else on the page shows
       it. Under a second is normal drift; a whole number of hours is a
       timezone, and a large odd number is a genuinely wrong clock on the
       database host, which no amount of config fixes. */
    $skew = null;
    try { $skew = time() - (int)db()->query('SELECT UNIX_TIMESTAMP()')->fetchColumn(); }
    catch (Throwable $e) { /* reported as unknown */ }
    $out[] = ['name' => 'Clocks (PHP vs database)', 'ok' => $skew !== null && abs($skew) <= 2,
              'state' => $skew === null ? 'unreadable' : sprintf('%+d sec', $skew),
              'note' => 'Countdowns compare a database time against PHP time. Any real gap here is the countdown being wrong on every page.'];

    $out[] = ['name' => 'Mail addresses', 'ok' => defined('FROM_EMAIL') && defined('ADMIN_EMAIL')
                                                  && !str_contains(ADMIN_EMAIL, 'example.com'),
              'state' => (defined('FROM_EMAIL') ? FROM_EMAIL : '?') . ' → ' . (defined('ADMIN_EMAIL') ? ADMIN_EMAIL : '?'),
              'note' => 'From, then where draw reports go. If a stray address is receiving copies, it is almost always one of these two.'];

    $out[] = ['name' => 'Admin token', 'ok' => strlen(ADMIN_TOKEN) >= 32,
              'state' => strlen(ADMIN_TOKEN) . ' chars',
              'note' => '32 or more. This is the only thing standing between a stranger and newGame().'];

    $out[] = ['name' => 'Admin login', 'ok' => defined('ADMIN_USER') && ADMIN_USER !== ''
                                               && defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '',
              'state' => defined('ADMIN_USER') && ADMIN_USER !== '' ? 'set' : 'not set',
              'note' => 'Basic auth on admin.php. Without it the drawer is open to anyone who guesses the filename.'];

    return ['mode' => $mode, 'checks' => $out,
            'allGood' => !array_filter($out, fn($c) => !$c['ok'])];
}

/**
 * The packing list (who is owed stickers, and where to post them). NOT PART OF
 * THIS RELEASE: it is built from checkout orders and the postal addresses a
 * checkout collects, and this release ships no checkout. Answers 501.
 */
function toShip(): array {
    requireAdmin();
    fail('The packing list is not part of this release: it needs checkout orders and addresses.', 501);
}

/** Ticks a package off the packing list. Not part of this release (see toShip()). */
function markShipped(array $in): array {
    requireAdmin();
    fail('The packing list is not part of this release.', 501);
}

/** Minutes between the last sale and the scuffle. */
function battleDelay(): int {
    return defined('BATTLE_DELAY_MINUTES') ? max(1, (int)BATTLE_DELAY_MINUTES) : 60;
}

/*
 * games.draw_early_at is an optional time the battle runs even if the wall
 * never sells out. Sales close earlyLead() minutes before it: a checkout
 * session may run up to 30 minutes, so a buyer who reaches
 * it one second before the close still finishes (or expires) before the
 * draw, and their ticket is either in the pile or never was.
 *
 * At the close the wall goes 'open' -> 'drawing' with battle_at set to the
 * draw time, which is the state a sold-out wall is in during its hour of
 * notice. Everything downstream - the countdown bar, the scheduled sweep, the
 * animation, the result - is the existing sold-out path. sold_out_at stays
 * NULL, and that is how the page tells the two apart.
 * --------------------------------------------------------------------------- */
function earlyLead(): int {
    return 30;
}

/** A draw-early time from the admin, as UTC SQL, or null to clear. Fails on nonsense. */
function drawEarlyFromInput($at): ?string {
    if ($at === null || $at === '' || $at === 0 || $at === '0' || $at === false) return null;
    if (!is_numeric($at)) fail('That draw time is not a time.');
    $ts = (int)$at;
    if ($ts < time() + (earlyLead() + 5) * 60) {
        fail('Pick a draw time at least ' . (earlyLead() + 5) . ' minutes out - sales close '
             . earlyLead() . ' minutes before it.');
    }
    if ($ts > time() + 366 * 86400) fail('That draw time is more than a year away.');
    return gmdate('Y-m-d H:i:s', $ts);
}

/**
 * Closes every wall whose early sales cut-off has passed and tells its ticket
 * holders when the battle is. Idempotent: the UPDATE only moves a wall that is
 * still 'open' with no battle booked, so a wall that sold out first keeps its
 * own (sooner) battle and a repeat call sends nothing.
 *
 * Never throws and never fail()s - it runs inside page loads.
 */
function closeDueEarly(): void {
    try {
        $pdo = db();
        $due = $pdo->query("SELECT id FROM games
                             WHERE status = 'open' AND archived = 0 AND battle_at IS NULL
                               AND draw_early_at IS NOT NULL
                               AND draw_early_at <= DATE_ADD(NOW(), INTERVAL " . earlyLead() . " MINUTE)")
                   ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($due as $id) {
            $id = (int)$id;
            $upd = $pdo->prepare("UPDATE games SET status = 'drawing', battle_at = draw_early_at
                                   WHERE id = ? AND status = 'open' AND battle_at IS NULL");
            $upd->execute([$id]);
            if (!$upd->rowCount()) continue;

            $g = $pdo->prepare('SELECT code, title, prize, battle_at, slot_count FROM games WHERE id = ?');
            $g->execute([$id]);
            $game = $g->fetch();
            audit($id, 'sales.closed_early', ['battle_at' => $game['battle_at'] ?? null]);
            $when = sayTime($game['battle_at'] ?? null);
            if (!$when) continue;

            $st = $pdo->prepare("SELECT DISTINCT h.email
                                   FROM entries e JOIN holders h ON h.id = e.holder_id
                                  WHERE e.game_id = ? AND e.status IN ('paid','free') AND h.email IS NOT NULL");
            $st->execute([$id]);
            $queue = $pdo->prepare('INSERT INTO notices (game_id, recipient, role, channel) VALUES (?,?,?,?)');
            $mark  = $pdo->prepare('UPDATE notices SET status=?, sent_at=NOW(), error=? WHERE id=?');
            $subject = "Sales closed - {$game['title']} battles at {$when['label']}";
            $msg = "Sales on this wall are closed, and it is going to the battle as it stands.\n\n"
                 . "The scuffle runs {$when['long']}. Your fighter is on the board and goes in with\n"
                 . "everyone else's; one ticket walks out with " . $game['prize'] . ".\n\n"
                 . "Watch it live: " . gameUrl($game['code'] ?? null) . "\n\n"
                 . "If you miss it, the result and the seed that produced it stay on the page - you can\n"
                 . "recompute the winner yourself afterwards.";
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $to) {
                $queue->execute([$id, $to, 'battle', 'email']);
                $nid = (int)$pdo->lastInsertId();
                $ok = @mail($to, $subject, $msg,
                            'From: ' . FROM_EMAIL . "\r\nReply-To: " . ADMIN_EMAIL
                                  . "\r\nContent-Type: text/plain; charset=utf-8",
                            '-f' . FROM_EMAIL);
                $mark->execute([$ok ? 'sent' : 'failed', $ok ? null : 'mail() returned false', $nid]);
            }
        }
    } catch (Throwable $e) {
        error_log('[ticketwall] early close: ' . $e->getMessage());
    }
}

/** Admin: set or clear the draw-early time on the wall in hand (while it is still selling). */
function setDrawEarly(array $in): array {
    requireAdmin();
    $g = pickGame(['open']);
    if (!$g) fail('Only a wall that is still selling can be given a draw time.');
    $at = drawEarlyFromInput($in['at'] ?? null);
    db()->prepare("UPDATE games SET draw_early_at = ? WHERE id = ? AND status = 'open'")
        ->execute([$at, (int)$g['id']]);
    audit((int)$g['id'], $at ? 'draw_early.set' : 'draw_early.cleared', ['at' => $at]);
    return gameById((int)$g['id']);
}

/**
 * The wall just filled. Schedule the scuffle and tell everyone holding a
 * ticket when it is.
 *
 * Idempotent on battle_at: the UPDATE only fires while it is still NULL, so a
 * repeated webhook delivery cannot move the time someone was already promised,
 * and rowCount() decides whether the emails go out.
 */
function scheduleBattle(int $gameId): void {
    $pdo = db();
    $upd = $pdo->prepare("UPDATE games
                             SET status = 'drawing',
                                 sold_out_at = NOW(),
                                 battle_at = DATE_ADD(NOW(), INTERVAL " . battleDelay() . " MINUTE)
                           WHERE id = ? AND status = 'open' AND battle_at IS NULL");
    $upd->execute([$gameId]);
    if (!$upd->rowCount()) return;

    $g = $pdo->prepare('SELECT code, title, prize, battle_at FROM games WHERE id = ?');
    $g->execute([$gameId]);
    $game = $g->fetch();
    $when = sayTime($game['battle_at'] ?? null);
    audit($gameId, 'battle.scheduled', ['at' => $game['battle_at'] ?? null]);
    if (!$when) return;

    $st = $pdo->prepare("SELECT DISTINCT h.display_name, h.email
                           FROM entries e JOIN holders h ON h.id = e.holder_id
                          WHERE e.game_id = ? AND e.status IN ('paid','free') AND h.email IS NOT NULL");
    $st->execute([$gameId]);

    $queue = $pdo->prepare('INSERT INTO notices (game_id, recipient, role, channel) VALUES (?,?,?,?)');
    $mark  = $pdo->prepare('UPDATE notices SET status=?, sent_at=NOW(), error=? WHERE id=?');

    $subject = "Sold out — {$game['title']} battles at {$when['label']}";
    foreach ($st->fetchAll() as $r) {
        $msg = "Every sticker in this run is gone.\n\n"
             . "The scuffle runs {$when['long']}. Your fighter is on the board and goes in with\n"
             . "everyone else's; one ticket walks out with " . $game['prize'] . ".\n\n"
             . "Watch it live: " . gameUrl($game['code'] ?? null) . "\n\n"
             . "If you miss it, the result and the seed that produced it stay on the page — you can\n"
             . "recompute the winner yourself afterwards.";
        $queue->execute([$gameId, $r['email'], 'battle', 'email']);
        $id = (int)$pdo->lastInsertId();
        $ok = @mail($r['email'], $subject, $msg,
                    'From: ' . FROM_EMAIL . "\r\nReply-To: " . ADMIN_EMAIL
                          . "\r\nContent-Type: text/plain; charset=utf-8",
                    '-f' . FROM_EMAIL);
        $mark->execute([$ok ? 'sent' : 'failed', $ok ? null : 'mail() returned false', $id]);
    }
}

/**
 * Runs the draw once the announced time has passed.
 *
 * Called from currentGame() and pulse(), which is to say: on the first request
 * that arrives after the clock runs out. On shared hosting that is worth more
 * than a cron job — there is nothing to configure, nothing to notice has
 * stopped, and by definition somebody is loading the page.
 *
 * Failures are swallowed on purpose. A draw that throws must not take down the
 * request that happened to trigger it, or the board becomes unloadable at
 * exactly the moment everyone arrives to watch.
 */
function sweepBattle(): void {
    closeDueEarly();                 // a wall whose early cut-off passed becomes 'drawing' here
    try {
        /* Every wall whose battle is due, not just the newest — with several
           running, two can sell out the same evening. */
        $due = db()->query("SELECT g.id, g.slot_count, g.draw_early_at, g.sold_out_at,
                                 (SELECT COUNT(*) FROM entries e
                                   WHERE e.game_id = g.id AND e.status = 'paid') AS paid,
                                 (SELECT COUNT(*) FROM entries e
                                   WHERE e.game_id = g.id AND e.status IN ('paid','free')) AS field,
                                 (SELECT COUNT(*) FROM entries e
                                    JOIN payments p ON p.cart_token = e.cart_token AND p.status = 'open'
                                                   AND p.created_at > DATE_SUB(NOW(), INTERVAL 35 MINUTE)
                                   WHERE e.game_id = g.id AND e.status = 'held') AS at_checkout
                            FROM games g
                           WHERE g.status = 'drawing' AND g.battle_at IS NOT NULL AND g.battle_at <= NOW()
                           ORDER BY g.id")->fetchAll();
        foreach ($due as $g) {

        /* An early close draws the field as it stands. Two guards first:
           a buyer still inside a checkout gets to finish (the sessions are
           30 minutes and sales closed 30 minutes ago, so this is a webhook
           running late, not a real wait), and a wall with nobody on it is
           cancelled rather than drawn - draw() has no one to pick. */
        $early = $g['draw_early_at'] !== null && $g['sold_out_at'] === null;
        if ($early) {
            if ((int)$g['at_checkout'] > 0) continue;
            if ((int)$g['field'] === 0) {
                db()->prepare("UPDATE games SET status = 'cancelled' WHERE id = ? AND status = 'drawing'")
                    ->execute([(int)$g['id']]);
                audit((int)$g['id'], 'game.cancelled', ['why' => 'early draw with no entries']);
                continue;
            }
            draw([], (int)$g['id'], true);
            sweepNotices((int)$g['id']);
            continue;
        }

        /* draw() treats a short field as an early draw and calls requireAdmin(),
           which does not throw — it prints a 403 and exits. Reached from here
           that would end the very request that was trying to render the board,
           so the page would go blank for everyone at the moment they arrived to
           watch. The field can genuinely shrink between sellout and the battle:
           a refund voids a payment.

           So check the count here rather than discovering it inside draw().
           A short field is left alone and logged; the operator decides whether
           to draw without the refunded ticket or cancel the run. */
        if ((int)$g['paid'] < (int)$g['slot_count']) {
            error_log(sprintf('[ticketwall] battle for game %d not run automatically: %d of %d paid'
                              . ' (a refund?). Draw it from the panel or start a new wall.',
                              (int)$g['id'], (int)$g['paid'], (int)$g['slot_count']));
            continue;
        }
        draw([], (int)$g['id']);
        sweepNotices((int)$g['id']);
        }
    } catch (Throwable $e) {
        error_log('[ticketwall] scheduled draw: ' . $e->getMessage());
    }
}

/** The sweep's own post-draw notices - nobody may be watching. Never throws. */
function sweepNotices(int $gameId): void {
    try {
        postDrawNotices($gameId);
    } catch (Throwable $e) {
        error_log('[ticketwall] post-draw notices for game ' . $gameId . ': ' . $e->getMessage());
    }
}

/**
 * Puts one free entry into the open game.
 *
 * Free entries live OUTSIDE the wall. A stub is a sticker someone bought; a
 * free entry is a name in the hat and nothing else, so it takes a slot_index
 * above slot_count where the wall never looks for it. That keeps two things
 * true at once: the free entrant has the same odds as anyone who paid, and the
 * run still sells out when the last sticker sells rather than when the last
 * freeloader arrives.
 *
 * Shared by the form and the puzzle. Returns the new entry id.
 */
function grantFreeEntry(int $gameId, string $name, string $email, string $source): int {
    $pdo = db();

    // above the wall, and dense, so the draw's ordering stays stable
    $next = (int)$pdo->query("SELECT GREATEST(
                                 (SELECT slot_count FROM games WHERE id = $gameId),
                                 COALESCE((SELECT MAX(slot_index) + 1 FROM entries WHERE game_id = $gameId), 0))")
                     ->fetchColumn();

    $st = $pdo->prepare('SELECT id FROM holders WHERE game_id = ? AND display_name = ? AND (email <=> ?)');
    $st->execute([$gameId, $name, $email ?: null]);
    $holderId = (int)$st->fetchColumn();
    if (!$holderId) {
        $pdo->prepare('INSERT INTO holders (game_id, display_name, email, token, hat_slug, build_slug, shoe_slug, item_slug)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$gameId, $name, $email ?: null, holderToken(), 'trucker', 'stick', 'swoopz', 'hammer']);
        $holderId = (int)$pdo->lastInsertId();
    }

    $pdo->prepare("INSERT INTO entries (game_id, holder_id, slot_index, ticket_code, price_cents,
                                        status, source, hat_slug, build_slug, shoe_slug, item_slug)
                   VALUES (?,?,?,?,0,'free',?, 'trucker','stick','swoopz','hammer')")
        ->execute([$gameId, $holderId, $next, ticketCode(
            (string)$pdo->query("SELECT code FROM games WHERE id = $gameId")->fetchColumn(), $next), $source]);

    return (int)$pdo->lastInsertId();
}

/**
 * running one. Now every request may name its game — ?g=TW0001 in the query
 * string, or "g" in the JSON body or a multipart form — and everything that
 * used to mean "the game" means "the game this request is about".
 *
 * A request that names no game gets what it always got: the newest one. So
 * every old link and bookmark still lands, and a single running wall behaves
 * exactly as before.
 */
function requestedGameCode(): ?string {
    static $fromBody = false;                // the JSON body is read once; $_GET is
    $c = $_GET['g'] ?? $_POST['g'] ?? null;  // re-read, because gameById() sets it
    if ($c === null && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        if ($fromBody === false) $fromBody = body()['g'] ?? null;
        $c = $fromBody;
    }
    $c = is_string($c) ? strtoupper(trim($c)) : '';
    return preg_match('/^TW\d{4,6}$/', $c) ? $c : null;
}

/**
 * The game this request is about, in one of the given statuses, or null.
 * Named → that game (if its status fits); unnamed → the newest that fits.
 */
function pickGame(array $statuses, string $order = 'created_at DESC', bool $forUpdate = false, bool $unarchived = true): ?array {
    $in   = implode(',', array_map(fn($x) => db()->quote($x), $statuses));
    $code = requestedGameCode();
    $sql  = "SELECT * FROM games WHERE status IN ($in)" . ($unarchived ? ' AND archived = 0' : '');
    $sql .= $code !== null ? ' AND code = ?' : " ORDER BY $order LIMIT 1";
    if ($forUpdate) $sql .= ' FOR UPDATE';
    $st = db()->prepare($sql);
    $st->execute($code !== null ? [$code] : []);
    return $st->fetch() ?: null;
}

/** This game's own page. Emails and checkout returns go here, never to "whichever is newest". */
function gameUrl(?string $code, string $extra = ''): string {
    $q = $code ? '?g=' . rawurlencode($code) : '';
    if ($extra !== '') $q .= ($q === '' ? '?' : '&') . $extra;
    return SITE_URL . $q;
}

/** Every wall that is selling or waiting on its battle, plus the last few
    drawn — the switcher on the page. Public: nothing the walls do not show. */
function gamesList(): array {
    $rows = db()->query("SELECT g.id, g.code, g.title, g.prize, g.status, g.slot_count, g.slot_price_cents,
                                UNIX_TIMESTAMP(g.battle_at) AS battle,
                                UNIX_TIMESTAMP(g.draw_early_at) AS early, (g.sold_out_at IS NULL) AS unsold,
                                (SELECT COUNT(*) FROM entries e WHERE e.game_id = g.id AND e.status = 'paid') AS sold
                           FROM games g
                          WHERE g.archived = 0 AND g.status IN ('open','drawing')
                          ORDER BY g.created_at DESC")->fetchAll();
    $done = db()->query("SELECT g.id, g.code, g.title, g.prize, g.status, g.slot_count, g.slot_price_cents,
                                NULL AS battle, NULL AS early, 0 AS unsold,
                                (SELECT COUNT(*) FROM entries e WHERE e.game_id = g.id AND e.status = 'paid') AS sold
                           FROM games g
                          WHERE g.archived = 0 AND g.status = 'complete'
                          ORDER BY g.drawn_at DESC LIMIT 3")->fetchAll();
    return array_map(fn($g) => [
        'code'   => $g['code'],
        'title'  => $g['title'],
        'prize'  => $g['prize'],
        'status' => $g['status'],
        'slots'  => (int)$g['slot_count'],
        'sold'   => (int)$g['sold'],
        'price'  => ((int)$g['slot_price_cents']) / 100,
        'battle' => $g['battle'] !== null ? (int)$g['battle'] : null,
        'early'  => $g['early'] !== null ? (int)$g['early'] : null,
        'closedEarly' => $g['status'] === 'drawing' && $g['early'] !== null && (int)$g['unsold'] === 1,
    ], array_merge($rows, $done));
}

/** The open game, or null. Free entry and the puzzle both need it. */
function openGameRow(): ?array {
    return pickGame(['open']);
}

/**
 * No purchase, no skill, no compute — a name and an email. This is the free
 * route that actually means something, because it is the only one everybody
 * can walk.
 */
function freeEntry(array $in): array {
    /* OFF by default. The name-and-email form this served was removed from the
       page, and an endpoint that hands out free entries with nothing on the
       site pointing at it is just an undocumented one — anybody reading app.js
       finds it. The code stays because reinstating the form is the single
       cleanest way to make "no purchase necessary" true of this page, and when
       that day comes it is one constant rather than a rewrite. */
    if (!defined('FREE_ENTRY_FORM') || !FREE_ENTRY_FORM) {
        fail('Free entry by form is not open for this game.', 403);
    }

    $name  = trim((string)($in['name'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    if ($name === '' || mb_strlen($name) > 48) fail('Give a name between 1 and 48 characters.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address will not deliver.');

    $g = openGameRow();
    if (!$g) fail('No game is open for entries right now.', 409);

    $pdo = db();
    $ip  = $_SERVER['REMOTE_ADDR'] ?? null;

    try {
        $pdo->beginTransaction();
        // uq_free_once makes "one per person per game" a fact rather than a promise
        $pdo->prepare('INSERT INTO free_entries (game_id, email, source, ip) VALUES (?,?,?,?)')
            ->execute([$g['id'], mb_strtolower($email), 'form', $ip ? @inet_pton($ip) : null]);
        // read it BEFORE grantFreeEntry inserts and moves lastInsertId
        $freeId  = (int)$pdo->lastInsertId();
        $entryId = grantFreeEntry((int)$g['id'], $name, $email, 'form');
        $pdo->prepare('UPDATE free_entries SET entry_id = ? WHERE id = ?')->execute([$entryId, $freeId]);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') fail('That email already has a free entry in this game.', 409);
        fail('Could not record that entry.');
    }

    audit((int)$g['id'], 'entry.free', ['source' => 'form']);
    return ['ok' => true, 'game' => $g['code'],
            'message' => 'You are in the draw for ' . $g['title'] . '. No sticker — those are the purchase — but the same odds as every ticket on the wall.'];
}

/**
 * The seed puzzle. Crack the published hash, take a free entry. RETIRED.
 *
 * Off by default and unreachable while PUZZLE_GAME is false, for two reasons.
 *
 * The first is that it was clutter: a second free-entry route, with its own
 * form and its own explanation, sitting under a page that already asks a buyer
 * to name a fighter and pick a stub.
 *
 * The second is that the difficulty claim was simply wrong. Six characters
 * from a 32-symbol alphabet is 32^6 = 2^30 = 1,073,741,824 candidates. Measured
 * on one ordinary CPU core: ~1.2M SHA-256/sec in Python, ~1.37M/sec in C
 * against OpenSSL — so a single core walks the whole space in about thirteen
 * minutes, and a mid-range GPU does it in well under a second. The published
 * copy said "minutes on a GPU, an evening on a laptop"; it was off by orders
 * of magnitude. In practice the first person to point hashcat at it would have
 * taken the free entry in every game, instantly and repeatedly, which is not a
 * puzzle — it is a race won by whoever owns a graphics card.
 *
 * The code stays for the same reason freeEntry() does: reinstating it (with a
 * sane work factor) is one constant rather than a rewrite.
 */
function puzzleGuess(array $in): array {
    if (!defined('PUZZLE_GAME') || !PUZZLE_GAME) {
        fail('The seed puzzle is not running for this game.', 403);
    }

    $guess = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['guess'] ?? '')));
    $name  = trim((string)($in['name'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    if ($guess === '') fail('Enter your answer.');

    $g = openGameRow();
    if (!$g) fail('No game is open right now.', 409);
    if (!empty($g['puzzle_solved_by'])) fail('Already solved, by ' . $g['puzzle_solved_by'] . '.', 409);

    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    audit((int)$g['id'], 'puzzle.guess', ['len' => strlen($guess)]);

    if (!hash_equals((string)$g['puzzle_secret'], $guess)) {
        // no hint about which part was wrong; a wrong answer is a wrong answer
        return ['ok' => false, 'message' => 'Not it.'];
    }

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => true, 'needsWho' => true,
                'message' => 'That is the answer. Give a name and email to claim the entry.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        // FOR UPDATE, because two people finishing the same crack seconds apart
        // is exactly the situation this prize creates
        $lock = $pdo->prepare('SELECT puzzle_solved_by FROM games WHERE id = ? FOR UPDATE');
        $lock->execute([$g['id']]);
        if ($lock->fetchColumn()) { $pdo->rollBack(); fail('Somebody just beat you to it.', 409); }

        $pdo->prepare('UPDATE games SET puzzle_solved_by = ?, puzzle_solved_at = NOW() WHERE id = ?')
            ->execute([mb_substr($name, 0, 48), $g['id']]);
        $pdo->prepare('INSERT INTO free_entries (game_id, email, source, ip) VALUES (?,?,?,?)')
            ->execute([$g['id'], mb_strtolower($email), 'puzzle', $ip ? @inet_pton($ip) : null]);
        grantFreeEntry((int)$g['id'], $name, $email, 'puzzle');
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') fail('That email already has a free entry in this game.', 409);
        fail('Could not record that entry.');
    }

    audit((int)$g['id'], 'puzzle.solved', ['by' => $name]);
    return ['ok' => true, 'solved' => true,
            'message' => 'Cracked it. You have a free entry in ' . $g['title'] . ', and your name goes on the board.'];
}

/** Slugs a specific game offers. No rows for that kind = everything unrestricted. */
function gamePool(int $gameId, string $kind): array {
    return poolFor('game_options', 'game_id', $gameId, $kind);
}

/** Abandoned baskets give their stubs back. Called before anything reads the wall. */
function sweepHolds(): void {
    db()->prepare("DELETE FROM entries WHERE status = 'held' AND hold_expires IS NOT NULL AND hold_expires < NOW()")
        ->execute();
    db()->prepare("UPDATE payments SET status = 'expired'
                   WHERE status = 'open' AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)")
        ->execute();
}

/* cartTag(), the public stand-in for a basket token (first 16 hex of its
   SHA-256; app.js computes the same thing with crypto.subtle — keep the two
   in step), lives in /includes/drops/raffle-rules.php with the public stub. */

function ticketCode(string $gameCode, int $index): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';  // pragma: allowlist secret (an alphabet, not a key)
    $tail = '';
    for ($i = 0; $i < 4; $i++) $tail .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return sprintf('%s-%03d-%s', $gameCode, $index + 1, $tail);
}

/* --------------------------------------------------------------- stickers */

const STICKER_MAX   = 5;                   // designs per game
const STICKER_BYTES = 4 * 1024 * 1024;

/** Game codes are generated as TW#### but this is what stands between a
 *  request and the filesystem, so it is checked rather than trusted.
 *
 *  $bucket is a folder beside this file — "stickers" for the run's designs,
 *  "prizes" for the one photo of what the winner takes. Both are uploads and
 *  both need the same guard, so they share the one function rather than the
 *  guard being written correctly in one place and forgotten in the other. */
function uploadDir(string $bucket, string $code, bool $create = false): ?string {
    if (!preg_match('/^[A-Za-z0-9_-]{2,24}$/', $code)) return null;
    $dir = __DIR__ . '/' . $bucket . '/' . $code;
    if (!is_dir($dir)) {
        if (!$create) return $dir;
        @mkdir($dir, 0755, true);
    }
    // Shared hosting will happily execute a .php sitting in an uploads folder.
    // The Apache config lives with the uploads so it cannot be forgotten.
    $guard = __DIR__ . '/' . $bucket . '/.htaccess';
    if ($create && !file_exists($guard)) {
        // php_flag MUST stay wrapped in IfModule. It is a mod_php directive, and
        // Many shared hosts run PHP as FastCGI: unguarded, Apache rejects it and returns
        // 500 for every request under this folder, images included. That broke
        // is the guard that actually does the work and needs no SAPI.
        @file_put_contents($guard,
              "Options -Indexes -ExecCGI\n"
            . "AddHandler default-handler .php .phtml .phar .cgi .pl\n"
            . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
            . "<IfModule mod_php7.c>\n    php_flag engine off\n</IfModule>\n"
            . "<FilesMatch \"\\.(?i:php[0-9]?|phtml|phar|cgi|pl)$\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n");
    }
    return $dir;
}

function stickerDir(string $code, bool $create = false): ?string {
    return uploadDir('stickers', $code, $create);
}

/** "03-crooked-halo.png" → "Crooked Halo". Naming the file names the design,
 *  which beats a text field nobody would fill in. */
function stickerLabel(string $file): string {
    $stem = pathinfo($file, PATHINFO_FILENAME);
    $stem = preg_replace('/^\d+[-_]/', '', $stem);
    $stem = trim(str_replace(['-', '_'], ' ', $stem));
    return $stem === '' ? 'Untitled design' : mb_convert_case($stem, MB_CASE_TITLE, 'UTF-8');
}

/**
 * Every design in a game's folder, in filename order. The URL carries the
 * file's mtime so a replaced design is not served from a stale cache.
 */
function stickerList(?string $code): array {
    if (!$code) return [];
    $dir = stickerDir($code);
    if (!$dir || !is_dir($dir)) return [];
    $files = glob($dir . '/*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) ?: [];
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    $out = [];
    foreach (array_slice($files, 0, STICKER_MAX) as $f) {
        $base = basename($f);
        $out[] = [
            'id'   => $base,
            'name' => stickerLabel($base),
            'url'  => 'stickers/' . rawurlencode($code) . '/' . rawurlencode($base) . '?v=' . (int)@filemtime($f),
        ];
    }
    return $out;
}

function currentGameCode(): ?string {
    $g = pickGame(['open', 'drawing', 'complete']);
    return $g ? $g['code'] : null;
}

/**
 * Take whatever came up in the file input and put the valid images in this
 * game's folder. Partial success is the norm here — five files where the
 * fourth is a 9 MB screenshot should store four and say so, not refuse the
 * lot, so each file gets its own verdict.
 */
function uploadStickers(): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open — start one before uploading its stickers.');

    $dir = stickerDir($code, true);
    if (!$dir || !is_dir($dir)) fail('Could not create the sticker folder. Check permissions on /stickers.');

    $files = $_FILES['stickers'] ?? null;
    if (!$files || !isset($files['name'])) fail('No files arrived. Try again.');

    // one file and many files arrive in different shapes; normalise to many
    $names = is_array($files['name'])     ? $files['name']     : [$files['name']];
    $tmps  = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
    $errs  = is_array($files['error'])    ? $files['error']    : [$files['error']];
    $sizes = is_array($files['size'])     ? $files['size']     : [$files['size']];

    $existing = count(stickerList($code));
    $room     = STICKER_MAX - $existing;
    $stored   = 0;
    $problems = [];

    foreach ($names as $i => $name) {
        $name = (string)$name;
        if ($room <= 0) { $problems[] = 'no room left for ' . $name; continue; }

        $slug = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', pathinfo($name, PATHINFO_FILENAME)));
        $slug = trim(substr($slug, 0, 40), '-') ?: 'design';

        // the sequence prefix keeps gallery order stable and stops two files
        // both called "sticker.png" from landing on top of each other
        $stem = sprintf('%02d-%s', $existing + $stored + 1, $slug);
        $why  = null;
        if (!storeImage($name, (string)$tmps[$i], (int)($errs[$i] ?? UPLOAD_ERR_NO_FILE), (int)($sizes[$i] ?? 0), $dir, $stem, STICKER_BYTES, $why)) {
            $problems[] = $why;
            continue;
        }
        $stored++;
        $room--;
    }

    audit(null, 'stickers.uploaded', ['code' => $code, 'stored' => $stored, 'problems' => $problems]);
    return ['stickers' => stickerList($code), 'stored' => $stored, 'problems' => $problems];
}

function deleteSticker(array $in): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open.');
    $dir = stickerDir($code);

    // basename() alone, so "../../config.php" can only ever mean "config.php",
    // and that name is not in this folder
    $id = basename((string)($in['id'] ?? ''));
    if (!$dir || $id === '' || !preg_match('/\.(png|jpe?g|webp|gif)$/i', $id)) fail('That is not a sticker.');

    $path = $dir . '/' . $id;
    if (is_file($path)) {
        @unlink($path);
        audit(null, 'sticker.deleted', ['code' => $code, 'file' => $id]);
    }
    return ['stickers' => stickerList($code)];
}

/* ------------------------------------------------------------------ prize */
/* What the winner actually takes. The short name stays on the game row — it
   is already in the draw card and in every notice email — and the longer
   description and the photograph live beside the stickers on disk, for the
   same reason the stickers do: they are content, not relations, and a column
   for them would be a second place for the same text to go stale. */

const PRIZE_BLURB_MAX = 400;
const PRIZE_PHOTO_MAX = 10;                      // photographs per prize
const PRIZE_VIDEO_BYTES = 64 * 1024 * 1024;/** The video ceiling actually in force: ours, or the server's, whichever bites first. */
function prizeVideoLimit(): int {
    return min(PRIZE_VIDEO_BYTES, uploadCeiling());
}

function prizeBlurb(?string $code): string {
    if (!$code) return '';
    $dir = uploadDir('prizes', $code);
    if (!$dir) return '';
    $txt = @file_get_contents($dir . '/blurb.txt');
    return $txt === false ? '' : trim(mb_substr($txt, 0, PRIZE_BLURB_MAX));
}

/** Every photograph, in upload order, newest last. Up to PRIZE_PHOTO_MAX. */
function prizePhotos(?string $code): array {
    if (!$code) return [];
    $dir = uploadDir('prizes', $code);
    if (!$dir || !is_dir($dir)) return [];
    $files = glob($dir . '/photo*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) ?: [];
    if (!$files) return [];

    /* Sorted by the NUMBER in the name, not by the name.
       storeImage() calls the first file "photo.png" and the rest
       "photo-2.png", "photo-3.png"... and under any string sort, natural
       included, "-" (45) beats "." (46) — so "photo-2.png" lands BEFORE
       "photo.png" and the first picture uploaded stops being the first one
       shown. That matters beyond the gallery: prizePhoto() feeds the winner
       card and the notice emails, so the lead would quietly have become
       whatever was uploaded second. */
    usort($files, static function (string $a, string $b): int {
        $idx = static function (string $f): int {
            return preg_match('/-(\d+)\.[^.]+$/', basename($f), $m) ? (int)$m[1] : 1;
        };
        return $idx($a) <=> $idx($b);
    });

    $out = [];
    foreach (array_slice($files, 0, PRIZE_PHOTO_MAX) as $f) {
        $out[] = [
            'src'  => 'prizes/' . rawurlencode($code) . '/' . rawurlencode(basename($f)) . '?v=' . (int)@filemtime($f),
            'file' => basename($f),
        ];
    }
    return $out;
}

/** The first photograph, as a bare URL. Kept because the winner card, the
 *  emails and the demo store all want one image and do not care about a set. */
function prizePhoto(?string $code): ?string {
    $all = prizePhotos($code);
    return $all ? $all[0]['src'] : null;
}

/** One clip. MP4 only -- it is the one container every phone plays with no
 *  fallback source, which is the same call the shop made for product video. */
function prizeVideo(?string $code): ?array {
    if (!$code) return null;
    $dir = uploadDir('prizes', $code);
    if (!$dir || !is_dir($dir)) return null;
    $f = $dir . '/video.mp4';
    if (!is_file($f)) return null;

    /* The poster is the first photograph. Without one the browser either shows
       black or pulls the first frames down just to draw a thumbnail, which on
       a phone is megabytes to render a still. */
    $photos = prizePhotos($code);
    return [
        'src'    => 'prizes/' . rawurlencode($code) . '/video.mp4?v=' . (int)@filemtime($f),
        'poster' => $photos ? $photos[0]['src'] : null,
        'bytes'  => (int)@filesize($f),
    ];
}

/** Name and description together, so an admin can fix a typo without opening
 *  a new wall — the old flow only let the prize be set at game creation. */
function setPrize(array $in): array {
    requireAdmin();
    $g = pickGame(['open', 'drawing', 'complete']);
    if (!$g) fail('No game to rename or attach a prize to.');

    // The game's own title. Only settable at creation until now, which meant a
    // typo could only be fixed by opening a new wall — and opening a wall
    // CANCELS the running one, taking its paid stubs with it. Renaming here
    // touches nothing but the label.
    $title = trim((string)($in['title'] ?? ''));
    if ($title !== '') {
        db()->prepare('UPDATE games SET title = ? WHERE id = ?')->execute([mb_substr($title, 0, 48), $g['id']]);
    }

    $name = trim((string)($in['name'] ?? ''));
    if ($name !== '') {
        db()->prepare('UPDATE games SET prize = ? WHERE id = ?')->execute([mb_substr($name, 0, 64), $g['id']]);
    }

    // KEY-AWARE, not value-aware. Previously an empty blurb always deleted
    // blurb.txt, so any caller sending a partial payload — a title-only rename,
    // say — silently wiped the description. Absent now means "leave it alone";
    // only an explicitly empty string clears it.
    $dir = uploadDir('prizes', $g['code'], true);
    $blurb = null;
    if (array_key_exists('blurb', $in)) {
        $blurb = trim((string)$in['blurb']);
        if ($dir && is_dir($dir)) {
            if ($blurb === '') @unlink($dir . '/blurb.txt');
            else @file_put_contents($dir . '/blurb.txt', mb_substr($blurb, 0, PRIZE_BLURB_MAX));
        }
    }

    audit((int)$g['id'], 'prize.set',
          ['title' => $title, 'name' => $name, 'blurb' => $blurb === null ? 'untouched' : mb_strlen($blurb)]);
    return currentGame();
}

/**
 * Photographs, up to PRIZE_PHOTO_MAX. They APPEND now rather than replace:
 * one picture could never show a buckle's face and its back, and the whole
 * point of step 4 is answering 'what am I playing for'.
 *
 * Several files in one go are fine -- the input is `photo[]` -- and the batch
 * is taken as far as the cap allows rather than refused whole, so dropping
 * six on a fresh prize stores five and says so.
 */
function uploadPrizePhoto(): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open.');
    $dir = uploadDir('prizes', $code, true);
    if (!$dir || !is_dir($dir)) fail('Could not create the prize folder. Check permissions on /prizes.');

    $f = $_FILES['photo'] ?? null;
    if (!$f || !isset($f['name'])) {
        /* An empty $_FILES with a POST that clearly carried one is the
           post_max_size symptom described at uploadCeiling(). Say so, rather
           than "no file arrived", which sends you looking at the wrong thing. */
        if (($_SERVER['CONTENT_LENGTH'] ?? 0) > uploadCeiling()) {
            fail('That file is bigger than this server accepts in one request ('
                 . prettyBytes(uploadCeiling()) . '). Nothing was saved.');
        }
        fail('No file arrived. Try again.');
    }

    // normalise the single-file and multi-file shapes into one list
    $names = is_array($f['name']) ? $f['name'] : [$f['name']];
    $tmps  = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
    $errs  = is_array($f['error']) ? $f['error'] : [$f['error']];
    $sizes = is_array($f['size']) ? $f['size'] : [$f['size']];

    $have = count(prizePhotos($code));
    if ($have >= PRIZE_PHOTO_MAX) {
        fail('That is already ' . PRIZE_PHOTO_MAX . ' photographs. Remove one first.');
    }

    $added = 0; $why = null; $skipped = [];
    foreach ($names as $i => $n) {
        if ($have + $added >= PRIZE_PHOTO_MAX) { $skipped[] = (string)$n; continue; }
        $one = null;
        if (storeImage((string)$n, (string)$tmps[$i], (int)$errs[$i], (int)$sizes[$i], $dir, 'photo', STICKER_BYTES, $one)) {
            $added++;
        } else {
            $why = $why ?? $one;      // first real reason wins, for the message
        }
    }

    if ($added === 0) fail($why ?: 'That image could not be saved.');

    audit(null, 'prize.photo', ['code' => $code, 'added' => $added, 'skipped' => count($skipped)]);

    $g = currentGame();
    if ($skipped) {
        $g['notice'] = 'Stored ' . $added . '. ' . count($skipped) . ' left out — '
                     . PRIZE_PHOTO_MAX . ' is the limit.';
    } elseif ($why) {
        $g['notice'] = 'Stored ' . $added . '. One was refused: ' . $why;
    }
    return $g;
}

/** One photograph by filename, or all of them when none is named. */
function deletePrizePhoto(array $in = []): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open.');
    $dir = uploadDir('prizes', $code);
    if (!$dir || !is_dir($dir)) return currentGame();

    $want = trim((string)($in['file'] ?? ''));
    if ($want !== '') {
        /* basename() and a whitelist pattern: this string came off the wire
           and is about to be joined to a path. "../../config.php" must not
           survive it. */
        $want = basename($want);
        if (!preg_match('/^photo[A-Za-z0-9_-]*\.(?i:png|jpe?g|webp|gif)$/', $want)) {
            fail('That is not one of the prize photographs.');
        }
        $target = $dir . '/' . $want;
        if (is_file($target)) @unlink($target);
        audit(null, 'prize.photo.deleted', ['code' => $code, 'file' => $want]);
        return currentGame();
    }

    foreach (glob($dir . '/photo*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) ?: [] as $old) @unlink($old);
    audit(null, 'prize.photo.deleted', ['code' => $code, 'file' => 'all']);
    return currentGame();
}

/** One clip of the prize. MP4 only, and it replaces whatever is there. */
function uploadPrizeVideo(): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open.');
    $dir = uploadDir('prizes', $code, true);
    if (!$dir || !is_dir($dir)) fail('Could not create the prize folder. Check permissions on /prizes.');

    $f = $_FILES['video'] ?? null;
    if (!$f || !isset($f['name'])) {
        if (($_SERVER['CONTENT_LENGTH'] ?? 0) > uploadCeiling()) {
            fail('That clip is bigger than this server accepts in one request ('
                 . prettyBytes(uploadCeiling()) . '). Nothing was saved.');
        }
        fail('No file arrived. Try again.');
    }
    $name = is_array($f['name']) ? (string)$f['name'][0] : (string)$f['name'];
    $tmp  = is_array($f['tmp_name']) ? (string)$f['tmp_name'][0] : (string)$f['tmp_name'];
    $err  = (int)(is_array($f['error']) ? $f['error'][0] : $f['error']);
    $size = (int)(is_array($f['size']) ? $f['size'][0] : $f['size']);

    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        fail('That clip is over the server limit of ' . prettyBytes(uploadCeiling()) . '.');
    }
    if ($err !== UPLOAD_ERR_OK) fail('The clip did not upload. Try again.');
    if ($size > prizeVideoLimit()) {
        fail('That clip is ' . prettyBytes($size) . '. The limit is ' . prettyBytes(prizeVideoLimit()) . '.');
    }

    /* What the bytes ARE, not what the name says. finfo reads the container;
       a .mp4 that is really something else stops here. */
    $mime = null;
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $mime = $fi->file($tmp) ?: null;
    }
    if ($mime !== null && !in_array($mime, ['video/mp4', 'video/quicktime', 'application/octet-stream'], true)) {
        fail('That is a ' . $mime . '. MP4 is the one every phone plays without a fallback.');
    }
    if (!is_uploaded_file($tmp)) fail('That upload did not come through the form.');

    $dest = $dir . '/video.mp4';
    @unlink($dest);
    if (!@move_uploaded_file($tmp, $dest)) fail('The clip could not be saved. Check permissions on /prizes.');
    @chmod($dest, 0644);

    audit(null, 'prize.video', ['code' => $code, 'bytes' => $size]);
    return currentGame();
}

function deletePrizeVideo(): array {
    requireAdmin();
    $code = currentGameCode();
    if (!$code) fail('No game is open.');
    $dir = uploadDir('prizes', $code);
    if ($dir && is_dir($dir) && is_file($dir . '/video.mp4')) {
        @unlink($dir . '/video.mp4');
        audit(null, 'prize.video.deleted', ['code' => $code]);
    }
    return currentGame();
}

/* ------------------------------------------------------------------ reads */

function currentGame(): ?array {
    sweepHolds();
    sweepBattle();
    $g = pickGame(['open', 'drawing', 'complete']);
    if (!$g) return null;

    $rows = db()->prepare('SELECT e.slot_index, e.ticket_code, e.purchased_at, e.status, e.cart_token,
                                  UNIX_TIMESTAMP(e.hold_expires) AS expires_ts,
                                  e.hat_slug, e.build_slug, e.shoe_slug, e.item_slug,
                                  h.display_name
                           FROM entries e JOIN holders h ON h.id = e.holder_id
                           WHERE e.game_id = ? ORDER BY e.slot_index');
    $rows->execute([$g['id']]);
    $taken = [];
    foreach ($rows as $r) $taken[(int)$r['slot_index']] = $r;

    /* Public and unauthenticated: tw_public_stub() decides what a stub shows,
       and a holder's email is not part of it (see raffle-rules.php). */
    $stubs = [];
    for ($i = 0; $i < (int)$g['slot_count']; $i++) {
        $stubs[] = tw_public_stub($i, $taken[$i] ?? null);
    }

    $winnerIndex = null;
    if ($g['winning_entry_id']) {
        $st = db()->prepare('SELECT slot_index FROM entries WHERE id = ?');
        $st->execute([$g['winning_entry_id']]);
        $winnerIndex = (int)$st->fetchColumn();
    }

    /* The epoch comes from MySQL converting its own column, so it round-trips
       through exactly the zone that wrote it; the label is the words for that
       same instant. Two derivations of one moment, never two moments. */
    $puzzleOn = defined('PUZZLE_GAME') && PUZZLE_GAME;

    $battle = sayTime($g['battle_at'] ?? null);
    if ($battle && !empty($g['battle_at'])) {
        $ts = db()->prepare('SELECT UNIX_TIMESTAMP(battle_at) FROM games WHERE id = ?');
        $ts->execute([(int)$g['id']]);
        $battle['ts'] = (int)$ts->fetchColumn();
    }

    $early = sayTime($g['draw_early_at'] ?? null);
    $close = !empty($g['draw_early_at'])
        ? sayTime(gmdate('Y-m-d H:i:s', strtotime($g['draw_early_at'] . ' UTC') - earlyLead() * 60))
        : null;

    return [
        'now'       => time(),          // lets the client correct for clock skew
        'holdMins'  => HOLD_MINUTES,
        // unix seconds plus the words to print, so the browser never has to do
        // timezone arithmetic and can't disagree with the email that went out
        'battleAt'    => $battle['ts'] ?? null,
        'battleLabel' => $battle['label'] ?? null,
        'battleLong'  => $battle['long'] ?? null,
        /* Draw early: the booked battle time and the sales cut-off before it.
           closedEarly marks a 'drawing' wall that got there by the clock
           rather than by selling out, so the page says so instead of "sold out". */
        'drawEarlyAt'    => $early['ts'] ?? null,
        'drawEarlyLabel' => $early['label'] ?? null,
        'drawEarlyLong'  => $early['long'] ?? null,
        'salesCloseAt'   => $close['ts'] ?? null,
        'salesCloseLong' => $close['long'] ?? null,
        'earlyLeadMins'  => earlyLead(),
        'closedEarly'    => $g['status'] !== 'open' && !empty($g['draw_early_at']) && empty($g['sold_out_at']),
        'pool'      => ['items' => gamePool((int)$g['id'], 'item')],
        'stickers'  => stickerList($g['code']),
        'prizeBlurb' => prizeBlurb($g['code']),
        'prizePhoto' => prizePhoto($g['code']),       // first one, for the winner card
        'prizePhotos' => prizePhotos($g['code']),
        'prizeVideo' => prizeVideo($g['code']),
        'prizePhotoMax' => PRIZE_PHOTO_MAX,
        'prizeVideoLimit' => prizeVideoLimit(),
        'id'        => (int)$g['id'],
        'games'     => gamesList(),
        'code'      => $g['code'],
        'title'     => $g['title'],
        'prize'     => $g['prize'],
        'slotCount' => (int)$g['slot_count'],
        'price'     => ((int)$g['slot_price_cents']) / 100,
        'status'    => $g['status'],
        'sealHash'  => $g['seal_hash'],
        /* Puzzle fields only exist while PUZZLE_GAME is on. With it off the
           page has no puzzle UI, so publishing the hash would advertise a
           door that is bolted shut. The secret never goes out either way. */
        'puzzleHash'   => $puzzleOn ? ($g['puzzle_hash'] ?? null) : null,
        'puzzleSolved' => $puzzleOn ? !empty($g['puzzle_solved_by']) : false,
        'puzzleWinner' => $puzzleOn ? ($g['puzzle_solved_by'] ?? null) : null,
        /* Seats ABOVE the wall: free entries.
           They never count toward sell-out — that is still the paid stickers —
           but they are on the board and in the draw at one entry each. */
        'bonus'        => bonusSeats((int)$g['id'], (int)$g['slot_count']),
        'freeEntries'  => (int)(db()->query(
            'SELECT COUNT(*) FROM entries WHERE game_id = ' . (int)$g['id'] . " AND status = 'free'"
        )->fetchColumn()),
        // Only after the draw, and only once seed_revealed is set. A hash on
        // its own proves nothing to anyone: verifying means hashing the seed
        // and comparing, so the page has to be able to hand over both.
        'seed'      => ((int)($g['seed_revealed'] ?? 0) === 1) ? $g['server_seed'] : null,
        'stubs'     => $stubs,
        'winner'    => $winnerIndex,
        // a free entry can win, and then there is no stub on the wall to mark
        'winnerOffWall' => $winnerIndex !== null && $winnerIndex >= (int)$g['slot_count'],
        'drawnAt'   => $g['drawn_at'],
    ];
}

/**
 * A deliberately cheap endpoint for polling: one row, a handful of integers.
 * Clients compare the signature and only pull the full wall when it moves.
 */
function pulse(): array {
    sweepHolds();
    sweepBattle();
    $code = requestedGameCode();
    $st = db()->prepare("SELECT g.id, g.status, g.slot_count, UNIX_TIMESTAMP(g.battle_at) AS battle,
                             SUM(e.status = 'paid') AS paid,
                             SUM(e.status = 'held') AS held,
                             UNIX_TIMESTAMP(MAX(e.purchased_at)) AS last
                      FROM games g
                      LEFT JOIN entries e ON e.game_id = g.id
                      WHERE g.archived = 0 AND g.status IN ('open','drawing','complete')"
                   . ($code !== null ? ' AND g.code = ?' : '') . "
                      GROUP BY g.id, g.status, g.slot_count, g.battle_at
                      ORDER BY g.id DESC LIMIT 1");
    $st->execute($code !== null ? [$code] : []);
    $g = $st->fetch();
    if (!$g) return ['status' => 'none', 'paid' => 0, 'held' => 0, 'last' => 0];
    return [
        'status' => $g['status'],
        'battle' => $g['battle'] ? (int)$g['battle'] : null,
        'slots'  => (int)$g['slot_count'],
        'paid'   => (int)$g['paid'],
        'held'   => (int)$g['held'],
        'last'   => (int)$g['last'],
    ];
}

/**
 * Everything needed to replay a past battle: the roster in slot order, which
 * slot won, and the seed the choreography runs off.
 *
 * No video is stored and none needs to be. The scuffle is a pure function of
 * these three things, so a fight that took ten seconds to watch is a few
 * hundred bytes to keep, and it replays identically forever.
 *
 * The seed is only ever handed out once seed_revealed is set — before the draw
 * it is the one secret that matters, and it is already published as a hash.
 * After the draw it is public by design: that is what makes the result
 * checkable. Which means this endpoint needs no admin token.
 */
function replayGame(array $in): array {
    $code = preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? $_GET['code'] ?? ''));
    if ($code === '') fail('Which game?');

    $g = db()->prepare("SELECT id, code, title, prize, server_seed, seed_revealed, winning_entry_id
                          FROM games WHERE code = ? AND status = 'complete'");
    $g->execute([$code]);
    $game = $g->fetch();
    if (!$game) fail('No drawn game with that code.', 404);

    $st = db()->prepare("SELECT e.id, e.slot_index, e.ticket_code, e.status, e.hat_slug, e.build_slug,
                                e.shoe_slug, e.item_slug, h.display_name
                           FROM entries e JOIN holders h ON h.id = e.holder_id
                          WHERE e.game_id = ? AND e.status IN ('paid','free')
                          ORDER BY e.slot_index");
    $st->execute([$game['id']]);

    $fighters = [];
    $winnerIdx = 0;
    foreach ($st->fetchAll() as $i => $r) {
        if ((int)$r['id'] === (int)$game['winning_entry_id']) $winnerIdx = $i;
        $fighters[] = [
            'name' => $r['display_name'],
            'stub' => (int)$r['slot_index'] + 1,
            'code' => $r['ticket_code'],
            'spec' => ['hat' => $r['hat_slug'], 'build' => $r['build_slug'],
                       'shoes' => $r['shoe_slug'], 'item' => $r['item_slug']],
            'free' => $r['status'] === 'free',
        ];
    }
    if (!$fighters) fail('That game has no paid entries to replay.', 404);

    return [
        'code'      => $game['code'],
        'title'     => $game['title'],
        'prize'     => $game['prize'],
        'winnerIdx' => $winnerIdx,
        'seed'      => ((int)$game['seed_revealed'] === 1) ? $game['server_seed'] : null,
        'fighters'  => $fighters,
    ];
}

/**
 * Takes a drawn game off the public ledger, or puts it back.
 *
 * A flag, never a delete: the payments rows carry the payment ids, the only link
 * between a charge and what it bought. Hiding a test run costs nothing and is undone by
 * pressing the same button again.
 */
function archiveGame(array $in): array {
    requireAdmin();
    $code = preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? ''));
    if ($code === '') fail('Which game?');
    $hide = !array_key_exists('hide', $in) || (bool)$in['hide'];

    $st = db()->prepare('UPDATE games SET archived = ? WHERE code = ?');
    $st->execute([$hide ? 1 : 0, $code]);
    if (!$st->rowCount()) fail('No game with that code.', 404);

    audit(null, $hide ? 'game.archived' : 'game.restored', ['code' => $code]);
    return ['history' => history(), 'archived' => historyArchived()];
}

/** Drawn games currently hidden. Admin-only, so the operator can put one back. */
function historyArchived(): array {
    $out = [];
    $rows = db()->query("SELECT code, title, drawn_at FROM games
                          WHERE status = 'complete' AND archived = 1
                          ORDER BY drawn_at DESC LIMIT 50");
    foreach ($rows as $r) $out[] = ['code' => $r['code'], 'title' => $r['title'], 'drawnAt' => $r['drawn_at']];
    return $out;
}

function history(): array {
    $out = [];
    foreach (db()->query('SELECT * FROM v_game_log LIMIT 50') as $r) {
        $out[] = [
            'code'        => $r['code'],
            'title'       => $r['title'],
            'drawnAt'     => $r['drawn_at'],
            'winner'      => $r['winner'],
            'winningStub' => (int)$r['winning_stub'],
            'field'       => (int)$r['field'],
            'losers'      => $r['losers'] ? explode(', ', $r['losers']) : [],
            'winnerSpec'  => ['hat' => $r['winner_hat'], 'build' => $r['winner_build'],
                              'shoes' => $r['winner_shoes'], 'item' => $r['winner_item']],
            // both halves, because the check is sha256(seed) === seal
            'seal'        => $r['seal_hash'],
            'proof'       => $r['proof_seed'],
        ];
    }
    return $out;
}

/* ----------------------------------------------------------------- writes */

function newGame(array $in): array {
    requireAdmin();
    $slots = max(2, min(120, (int)($in['slots'] ?? 24)));
    $seed  = bin2hex(random_bytes(16));

    /* TWO SECRETS, and the difference between them is the whole design.
       $seed decides the winner: 128 bits, published as a hash before sales
       open, revealed after, never guessable in between.
       $puzzle exists to BE guessable — six characters from an alphabet of 32,
       2^30 combinations, which is about thirteen minutes on one CPU core and
       under a second on a GPU. That is far too easy to be a contest, which is
       why PUZZLE_GAME defaults to false and nothing publishes the hash; the
       value is still generated so the columns stay populated and turning the
       game back on (at a sane length) is a config change. It decides nothing
       either way — reusing $seed for it would make the winner predictable. */
    $puzzleAlphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';  // pragma: allowlist secret (an alphabet, not a key)
    $puzzle = '';
    for ($i = 0; $i < 6; $i++) $puzzle .= $puzzleAlphabet[random_int(0, 31)];

    do {
        $code = 'TW' . random_int(1000, 9999);
        $st = db()->prepare('SELECT 1 FROM games WHERE code = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());

    /* Opening a wall used to CANCEL the running one here, paid stubs and all.
       */

    $drawEarly = drawEarlyFromInput($in['draw_early'] ?? null);   // optional; validated before anything is written

    db()->prepare('INSERT INTO games (code, title, prize, slot_count, slot_price_cents, server_seed, seal_hash,
                                     puzzle_secret, puzzle_hash, draw_early_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $code,
            trim((string)($in['title'] ?? 'Untitled game')) ?: 'Untitled game',
            trim((string)($in['prize'] ?? 'the artwork')) ?: 'the artwork',
            $slots,
            (int)round(((float)($in['price'] ?? 0)) * 100),
            $seed,
            hash('sha256', $seed),
            $puzzle,
            hash('sha256', $puzzle),
            $drawEarly,
        ]);

    $gameId = (int)db()->lastInsertId();

    // items the admin ticked; anything not in the catalog is ignored rather
    // than fatal, so a stale admin page can't block a game from opening
    $wanted = is_array($in['items'] ?? null) ? $in['items'] : [];
    if ($wanted) {
        $ins = db()->prepare('INSERT IGNORE INTO game_options (game_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE kind = \'item\' AND slug = ? AND retired = 0');
        foreach ($wanted as $slug) {
            if (is_string($slug)) $ins->execute([$gameId, $slug]);
        }
    }

    audit($gameId, 'game.created', ['code' => $code, 'slots' => $slots, 'items' => $wanted, 'draw_early_at' => $drawEarly]);

    $_GET['g'] = $code;                       // hand back the wall just opened, not another
    return gameById($gameId);
}

function hold(array $in): array {
    $name  = trim((string)($in['name'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    $index = (int)($in['slot_index'] ?? -1);
    $cart  = preg_replace('/[^a-f0-9]/', '', (string)($in['cart'] ?? ''));
    if (strlen($cart) !== 32) fail('Missing basket reference. Reload and start again.');
    sweepHolds();
    closeDueEarly();                 // past the early cut-off, the wall is no longer 'open'
    if ($name === '' || mb_strlen($name) > 48) fail('Give a name between 1 and 48 characters.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address will not deliver.');

    /* The fallbacks have to be slugs that are still LIVE in the catalog.
       'marigold' was retired when the colour caps came off the
       menu, and oneOf() hands back its fallback unchecked — so leaving it here
       would have quietly written a retired slug into every entry whose head
       failed validation. */
    $hat   = oneOf(catalogSlugs('hat'),   $in['hat']   ?? null, 'trucker');
    $build = oneOf(catalogSlugs('build'), $in['build'] ?? null, 'stick');
    $shoes = oneOf(catalogSlugs('shoe'),  $in['shoes'] ?? null, 'swoopz');
    $item  = is_string($in['item'] ?? null) ? $in['item'] : '';

    /*
       blocks a stub for HOLD_MINUTES, so without one a script could keep the
       whole wall "held" and nobody could buy. The entries table has no IP
       column, so the holds each visitor address made are remembered in a
       throttle file (includes/drops/throttle.php) and only re-checked against
       the wall when the address is already at the cap. The file stays locked
       until this hold is written, so parallel requests cannot all slip under
       it. Fails open: no address, no writable directory, no cap. The admin
       token is never capped. */
    $gate = null;
    $gateItems = [];
    $ipKey = isAdminRequest() ? '' : drops_client_ip();
    if ($ipKey !== '') $gate = drops_throttle_open('ticketwall-holds', $ipKey);
    if ($gate) {
        $cap = tw_hold_cap(drops_throttle_read($gate), time(), tw_hold_max_per_ip(), 'holdStillLive');
        $gateItems = $cap['items'];
        if (!$cap['allowed']) {
            drops_throttle_write($gate, $gateItems);
            drops_throttle_close($gate);
            fail('That is as many stubs as one connection can hold at once. Check out or let some go first.', 429);
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        /* DomainException = a message written for the buyer, passed through by
           tw_safe_error(); anything else is logged and answered with fixed text. */
        $g = pickGame(['open'], 'created_at DESC', true, false);
        if (!$g) throw new DomainException('No game is open for claims.');
        if ($index < 0 || $index >= (int)$g['slot_count']) throw new DomainException('That stub is not on this wall.');

        // the pool is a rule, not a UI hint — a hand-rolled POST gets refused
        $pool = gamePool((int)$g['id'], 'item');
        if (!in_array($item, $pool, true)) throw new DomainException("That item isn't on offer in this game.");

        $st = $pdo->prepare('SELECT id FROM holders WHERE game_id = ? AND display_name = ? AND (email <=> ?)');
        $st->execute([$g['id'], $name, $email ?: null]);
        $holderId = $st->fetchColumn();
        if (!$holderId) {
            $pdo->prepare('INSERT INTO holders (game_id, display_name, email, token, hat_slug, build_slug, shoe_slug, item_slug)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$g['id'], $name, $email ?: null, holderToken(), $hat, $build, $shoes, $item]);
            $holderId = (int)$pdo->lastInsertId();
        } else {
            // a returning player can restyle; later stubs carry the newer build
            $pdo->prepare('UPDATE holders SET hat_slug=?, build_slug=?, shoe_slug=?, item_slug=? WHERE id=?')
                ->execute([$hat, $build, $shoes, $item, $holderId]);
        }

        // uq_slot makes the double-claim impossible even under a stampede
        $pdo->prepare('INSERT INTO entries (game_id, holder_id, slot_index, ticket_code, price_cents,
                                            status, cart_token, hold_expires,
                                            hat_slug, build_slug, shoe_slug, item_slug)
                       VALUES (?,?,?,?,?,\'held\',?,DATE_ADD(NOW(), INTERVAL ' . HOLD_MINUTES . ' MINUTE),?,?,?,?)')
            ->execute([$g['id'], $holderId, $index, ticketCode($g['code'], $index),
                       (int)$g['slot_price_cents'], $cart, $hat, $build, $shoes, $item]);

        $pdo->commit();
        if ($gate) {
            $gateItems[] = ['g' => (int)$g['id'], 's' => $index, 'c' => cartTag($cart),
                            'x' => time() + HOLD_MINUTES * 60];
            drops_throttle_write($gate, $gateItems);
            drops_throttle_close($gate);
            $gate = null;
        }
        audit((int)$g['id'], 'entry.held',
              ['slot' => $index, 'name' => $name, 'fighter' => compact('hat', 'build', 'shoes', 'item')]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() !== '23000') error_log('[ticketwall] hold: ' . $e->getMessage());
        fail($e->getCode() === '23000' ? 'Someone just took that stub.' : 'Could not reserve that stub.', 409);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail(tw_safe_error($e, 'Could not reserve that stub. Try again in a moment.', 'hold'));
    }
    return currentGame();
}

/** For the hold cap: is this remembered hold still on the wall, unpaid and unexpired? Errors count as no (fail open). */
function holdStillLive(array $it): bool {
    try {
        $st = db()->prepare("SELECT cart_token FROM entries
                              WHERE game_id = ? AND slot_index = ? AND status = 'held'
                                AND (hold_expires IS NULL OR hold_expires > NOW())");
        $st->execute([(int)$it['g'], (int)$it['s']]);
        $tok = $st->fetchColumn();
        return $tok !== false && cartTag((string)$tok) === ($it['c'] ?? null);
    } catch (Throwable $e) {
        error_log('[ticketwall] hold cap check: ' . $e->getMessage());
        return false;
    }
}

/** Give a held stub back before paying for it. */
function release(array $in): array {
    $cart  = preg_replace('/[^a-f0-9]/', '', (string)($in['cart'] ?? ''));
    $index = (int)($in['slot_index'] ?? -1);
    db()->prepare("DELETE FROM entries WHERE cart_token = ? AND slot_index = ? AND status = 'held'")
        ->execute([$cart, $index]);
    return currentGame();
}

/**
 * Pay for the basket. NOT PART OF THIS RELEASE.
 *
 * The published version ships no payment provider: this answers 501 and the
 * page shows the buyer that message. To sell tickets, make this start a
 * checkout with your provider for the rows WHERE cart_token = \$in['cart'] AND
 * status = 'held' (sum the price from those rows, never from the browser),
 * record it in `payments`, and have the provider's webhook mark those entries
 * paid and call scheduleBattle() when the wall is full. See README, "Taking money".
 */
function checkout(array $in): array {
    fail('Checkout is not part of this release.', 501);
}

/* --------------------------------------------- admin: stranded holds ---- */

/**
 * Every basket holding stubs on the wall on screen, for the drawer.
 *
 * A hold belongs to whichever browser has the basket token, and a refresh
 * used to mint a new one — so an operator testing the wall could strand
 * their own stubs for the full HOLD_MINUTES. This is the way to see them.
 */
function adminHolds(): array {
    requireAdmin();
    sweepHolds();
    $g = pickGame(['open', 'drawing']);
    if (!$g) return ['holds' => []];

    $st = db()->prepare("SELECT e.cart_token, e.slot_index, UNIX_TIMESTAMP(e.hold_expires) AS exp,
                                h.display_name, h.email
                         FROM entries e JOIN holders h ON h.id = e.holder_id
                         WHERE e.game_id = ? AND e.status = 'held'
                         ORDER BY e.cart_token, e.slot_index");
    $st->execute([(int)$g['id']]);

    $carts = [];
    foreach ($st as $r) {
        $c = $r['cart_token'];
        $carts[$c] ??= ['tag' => cartTag($c), 'name' => $r['display_name'], 'email' => $r['email'],
                        'slots' => [], 'expires' => (int)$r['exp'], 'checkout' => false];
        $carts[$c]['slots'][] = (int)$r['slot_index'] + 1;
        $carts[$c]['expires'] = min($carts[$c]['expires'], (int)$r['exp']);
    }
    foreach ($carts as $c => &$row) $row['checkout'] = cartAtCheckout($c);
    unset($row);

    return ['now' => time(), 'code' => $g['code'], 'holds' => array_values($carts)];
}

/** A checkout opened for this basket that could still complete. */
function cartAtCheckout(string $cart): bool {
    // checkout() sets expires_at = now + 1800, so 30 minutes is the outer bound
    $st = db()->prepare("SELECT 1 FROM payments
                         WHERE cart_token = ? AND status = 'open'
                           AND created_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE) LIMIT 1");
    $st->execute([$cart]);
    return (bool)$st->fetchColumn();
}

/**
 * Put a basket's held stubs back on the wall now.
 *
 * Refuses a basket with an open payment record: the provider's webhook marks every
 * held row under that cart paid, so freeing them underneath an open record is how
 * a buyer ends up paying for a ticket somebody else then claims. Those wait
 * for the record to expire (the provider's expiry webhook deletes them).
 */
function adminRelease(array $in): array {
    requireAdmin();
    $tag = preg_replace('/[^a-f0-9]/', '', (string)($in['tag'] ?? ''));
    if (strlen($tag) !== 16) fail('Which basket?');

    $g = pickGame(['open', 'drawing']);
    if (!$g) fail('No wall is open.');

    $st = db()->prepare("SELECT DISTINCT cart_token FROM entries WHERE game_id = ? AND status = 'held'");
    $st->execute([(int)$g['id']]);
    $cart = null;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) {
        if (hash_equals($tag, (string)cartTag($c))) { $cart = $c; break; }
    }
    if (!$cart) return adminHolds();                 // already expired or released
    if (cartAtCheckout($cart)) {
        fail('That basket is at checkout. It frees itself when the session expires (30 min at most).', 409);
    }

    $del = db()->prepare("DELETE FROM entries WHERE game_id = ? AND cart_token = ? AND status = 'held'");
    $del->execute([(int)$g['id'], $cart]);
    audit((int)$g['id'], 'admin.hold_released', ['tag' => $tag, 'stubs' => $del->rowCount()]);
    return adminHolds();
}

/* ------------------------------------------------------- restyling ------ */

/**
 * A holder's own way back to their figure.
 *
 * Until now a raffle holder carried no credential at all: the only way to
 * recognise a returning player was game + display name + email, and both of
 * those are printed on a public wall. The auction's bidders have had a token
 * since day one; this gives holders the same thing, and the same recovery
 * link, so there is one idea to understand rather than two.
 */
function holderToken(): string {
    return bin2hex(random_bytes(16));
}

function holderByToken(?string $token): ?array {
    $t = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{32}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM holders WHERE token = ?');
    $st->execute([$t]);
    return $st->fetch() ?: null;
}

/** Who this token is, and what their figure currently looks like. */
function whoAmI(array $in): array {
    $h = holderByToken($in['token'] ?? null);
    if (!$h) fail('That link is not valid for this board.', 403);
    $gs = db()->prepare('SELECT title, code, status FROM games WHERE id = ?');
    $gs->execute([(int)$h['game_id']]);
    $g = $gs->fetch() ?: [];
    $tc = db()->prepare('SELECT COUNT(*) FROM entries WHERE holder_id = ?');
    $tc->execute([(int)$h['id']]);
    return [
        'holder' => [
            'name' => $h['display_name'],
            'spec' => ['hat' => $h['hat_slug'], 'build' => $h['build_slug'],
                       'shoes' => $h['shoe_slug'], 'item' => $h['item_slug']],
            'tickets' => (int)$tc->fetchColumn(),
            'game'    => $g['title'] ?? null,
            'code'    => $g['code'] ?? null,
            /* A drawn run is a record, not a board -- restyle() refuses it and
               the page needs to know before it offers the controls. */
            'editable' => ($g['status'] ?? '') !== 'complete',
        ],
    ];
}

/**
 * Restyle everything this holder has on the wall.
 *
 * THE WHOLE POINT IS THE SECOND UPDATE. `entries` carries its own frozen copy
 * of the four slugs and the wall draws each stub from the ENTRY, not from the
 * holder -- so updating holders alone, which is what a returning buyer has
 * always done, changed nothing anybody could see. Both, or it is not an edit.
 *
 * Held rows are updated too, not just paid ones: a hold is a stub somebody is
 * looking at right now.
 */
function restyle(array $in): array {
    $h = holderByToken($in['token'] ?? null);
    if (!$h) fail('That link is not valid for this board.', 403);

    /* The holder's OWN run, not whatever is open now: a holder row belongs to
       one game, and somebody restyling from an old link must not be judged
       against a different run's status. */
    $gs = db()->prepare('SELECT status FROM games WHERE id = ?');
    $gs->execute([(int)$h['game_id']]);
    if (($gs->fetchColumn() ?: '') === 'complete') {
        fail('That run has been drawn — the wall is the record of it now and does not change.');
    }

    $hat   = oneOf(catalogSlugs('hat'),   $in['hat']   ?? null, (string)$h['hat_slug']);
    $build = oneOf(catalogSlugs('build'), $in['build'] ?? null, (string)$h['build_slug']);
    $shoes = oneOf(catalogSlugs('shoe'),  $in['shoes'] ?? null, (string)$h['shoe_slug']);
    $pool  = gamePool((int)$h['game_id'], 'item');
    $item  = oneOf($pool, $in['item'] ?? null, (string)$h['item_slug']);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE holders SET hat_slug=?, build_slug=?, shoe_slug=?, item_slug=? WHERE id=?')
            ->execute([$hat, $build, $shoes, $item, (int)$h['id']]);
        $pdo->prepare('UPDATE entries SET hat_slug=?, build_slug=?, shoe_slug=?, item_slug=?
                       WHERE holder_id = ?')
            ->execute([$hat, $build, $shoes, $item, (int)$h['id']]);
        /* Counted, not taken from rowCount(). MySQL reports rows CHANGED, so
           saving a figure identical to the one already stored came back as
           zero -- and the page then told a holder with two stickers that all
           zero of them had been restyled. */
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE holder_id = ?');
        $cnt->execute([(int)$h['id']]);
        $touched = (int)$cnt->fetchColumn();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit((int)$h['game_id'], 'holder.restyle',
          ['holder' => (int)$h['id'], 'stubs' => $touched,
           'spec' => [$hat, $build, $shoes, $item]]);

    return ['ok' => true, 'stubs' => $touched,
            'spec' => ['hat' => $hat, 'build' => $build, 'shoes' => $shoes, 'item' => $item]];
}

/**
 * Email a holder their own link.
 *
 * Answers identically whether or not that address is on the wall, so the form
 * cannot be used to find out who is playing. An address with several holders
 * across several runs gets one link per run, newest first, capped -- a holder
 * row is per game.
 */
function recoverHolder(array $in): array {
    $mail = strtolower(trim((string)($in['email'] ?? '')));
    $same = ['sent' => true,
             'message' => 'If that address is on the wall, the link is on its way to it.'];
    if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) return $same;

    /*
       an address a stranger typed. TW_RECOVER_IP_MAX asks an hour per visitor
       address, and one link mail per address per TW_RECOVER_ADDRESS_WINDOW.
       Counted whether or not the address is on a wall, and a throttled ask
       gets the same answer as any other, so neither limit says who is
       playing. File-backed (includes/drops/throttle.php); fails open. */
    $ipKey = drops_client_ip();
    if ($ipKey !== '' && !drops_throttle_take('ticketwall-recover-ip', $ipKey, TW_RECOVER_IP_MAX, TW_RECOVER_IP_WINDOW)) {
        return $same;
    }
    if (!drops_throttle_take('ticketwall-recover-address', $mail, 1, TW_RECOVER_ADDRESS_WINDOW)) return $same;

    $st = db()->prepare('SELECT h.*, g.title, g.code FROM holders h
                         JOIN games g ON g.id = h.game_id
                         WHERE h.email = ? AND h.token IS NOT NULL
                         ORDER BY h.id DESC LIMIT 3');
    $st->execute([$mail]);
    $rows = $st->fetchAll();
    if (!$rows) return $same;

    foreach ($rows as $h) {
        $url = gameUrl($h['code'], 't=' . rawurlencode((string)$h['token']));
        $msg = sprintf("%s, this link opens your figure on %s (%s) so you can restyle it:

%s

"
                     . "It changes every sticker you already have on that wall, not just the next one.

"
                     . "If you did not ask for this, somebody typed your address into the board.
"
                     . "Nothing has changed and nobody can buy anything as you — ignore it.
",
                       $h['display_name'], $h['title'], $h['code'], $url);
        sendHolderMail((string)$mail, sprintf('Your figure on %s', $h['title']), $msg, (int)$h['game_id']);
    }
    return $same;
}

/** One place for the notices row plus the send, so a failure is recorded. */
function sendHolderMail(string $to, string $subject, string $msg, ?int $gameId = null): bool {
    $pdo = db();
    $pdo->prepare('INSERT INTO notices (game_id, recipient, role, channel) VALUES (?,?,?,?)')
        ->execute([$gameId, $to, 'restyle', 'email']);
    $id = (int)$pdo->lastInsertId();
    $ok = @mail($to, $subject, $msg,
                'From: ' . FROM_EMAIL . "\r\nReply-To: " . ADMIN_EMAIL
                      . "\r\nContent-Type: text/plain; charset=utf-8",
                '-f' . FROM_EMAIL);
    $pdo->prepare('UPDATE notices SET status = ?, sent_at = NOW(), error = ? WHERE id = ?')
        ->execute([$ok ? 'sent' : 'failed', $ok ? null : 'mail() returned false', $id]);
    return (bool)$ok;
}

/* --------------------------------------------------------- bonus seats --- */

/** Free seats above the wall, for the board. Names and figures only. */
function bonusSeats(int $gameId, int $slotCount): array {
    /* Guarded: without entries.source this query cannot run, and a missing
       column must not blank the wall. */
    try {
        $st = db()->prepare("SELECT e.slot_index, e.ticket_code, e.source, e.hat_slug, e.build_slug, e.shoe_slug, e.item_slug,
                                h.display_name
                           FROM entries e JOIN holders h ON h.id = e.holder_id
                          WHERE e.game_id = ? AND e.status = 'free' AND e.slot_index >= ?
                          ORDER BY e.slot_index");
        $st->execute([$gameId, $slotCount]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    return array_map(fn($r) => [
        'index'  => (int)$r['slot_index'],
        'holder' => $r['display_name'],
        'code'   => $r['ticket_code'],
        'spec'   => ['hat' => $r['hat_slug'], 'build' => $r['build_slug'],
                     'shoes' => $r['shoe_slug'], 'item' => $r['item_slug']],
    ], $rows);
}

/**
 * The winner is derived, not rolled: HMAC(server_seed, final board) mod field.
 * The seed's hash was published before claims opened, so anyone can recompute
 * the same stub afterwards and see it was never steered.
 */
function draw(array $in, ?int $gameId = null, bool $scheduledEarly = false): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($gameId !== null) {              // the battle sweep, one due game at a time
            $st = $pdo->prepare("SELECT * FROM games WHERE id = ? AND status IN ('open','drawing') FOR UPDATE");
            $st->execute([$gameId]);
            $g = $st->fetch() ?: null;
        } else {
            $g = pickGame(['open', 'drawing'], 'created_at DESC', true, false);
        }
        if (!$g) throw new DomainException('Nothing to draw.');

        /* The battle's time, and now, both off the database's clock: the same
           comparison as the sweep's `battle_at <= NOW()`. */
        $clk = $pdo->prepare('SELECT UNIX_TIMESTAMP(battle_at) AS battle_ts, UNIX_TIMESTAMP() AS db_now
                                FROM games WHERE id = ?');
        $clk->execute([(int)$g['id']]);
        $clock = $clk->fetch() ?: ['battle_ts' => null, 'db_now' => 0];
        $battleTs = $clock['battle_ts'] !== null ? (int)$clock['battle_ts'] : null;

        /* Held-but-unpaid stubs are not in the draw. Free entries ARE, at the
           same odds as a bought one — a free way in that quietly drew from a
           smaller hat would be worse than not offering one. */
        $st = $pdo->prepare("SELECT e.id, e.slot_index, e.holder_id, e.status, h.display_name, h.email
                             FROM entries e JOIN holders h ON h.id = e.holder_id
                             WHERE e.game_id = ? AND e.status IN ('paid','free')
                             ORDER BY e.slot_index");
        $st->execute([$g['id']]);
        $entries = $st->fetchAll();
        if (!$entries) throw new DomainException('No entries yet.');

        // "sold out" still counts stickers sold, never free entries
        $sold = 0;
        foreach ($entries as $e) if ($e['status'] === 'paid') $sold++;
        /* Without the admin token a draw only settles a wall whose announced
           anyone during its hour of notice). After that, a short field is
           still an early draw and an admin act, unless the admin booked it as
           a draw-early time. The sweep only ever passes walls already due. */
        if (tw_draw_needs_admin($battleTs, (int)$clock['db_now'], $sold, (int)$g['slot_count'], $scheduledEarly)) {
            requireAdmin();
        }

        $fingerprint = implode('|', array_map(
            fn($e) => $e['slot_index'] . ':' . $e['display_name'], $entries
        ));
        $digest = hash_hmac('sha256', $fingerprint, $g['server_seed']);
        $winner = $entries[hexdec(substr($digest, 0, 8)) % count($entries)];

        $pdo->prepare("UPDATE games SET status='complete', drawn_at=NOW(),
                       winning_entry_id=?, seed_revealed=1 WHERE id=?")
            ->execute([$winner['id'], $g['id']]);

        $ins = $pdo->prepare('INSERT INTO results (game_id, entry_id, holder_id, outcome) VALUES (?,?,?,?)');
        foreach ($entries as $e) {
            $ins->execute([$g['id'], $e['id'], $e['holder_id'], $e['id'] === $winner['id'] ? 'won' : 'lost']);
        }

        $pdo->commit();
        audit((int)$g['id'], 'game.drawn', ['winner' => $winner['display_name'], 'slot' => $winner['slot_index'], 'digest' => $digest]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fail(tw_safe_error($e, 'The draw did not run. Nothing was changed; try again in a minute.', 'draw'));
    }
    return $gameId !== null ? ['drawn' => $gameId] : gameById((int)$g['id']);
}

/** currentGame() for one specific wall. */
function gameById(int $id): ?array {
    $st = db()->prepare('SELECT code FROM games WHERE id = ?');
    $st->execute([$id]);
    $code = $st->fetchColumn();
    if ($code) $_GET['g'] = $code;
    return currentGame();
}

/**
 * POST notify: the draw panel calls this when its animation lands.
 *
 * The scheduled sweep sends the same notices itself now (see sweepBattle), so
 * this is mostly a no-op that answers "how many went". Only the admin token
 * may redirect the report or skip the holders: the report carries the
 * winner's postal address, and a stranger's browser must not be able to
 * choose where that goes.
 */
function notify(array $in): array {
    $g = pickGame(['complete'], 'drawn_at DESC', false, false);
    if (!$g) fail('No drawn game to report.');

    $admin = isAdminRequest();
    $adminTo = $admin ? trim((string)($in['admin_email'] ?? '')) : '';
    if ($adminTo !== '' && !filter_var($adminTo, FILTER_VALIDATE_EMAIL)) fail('That admin address will not deliver.');
    $notifyAll = $admin ? (bool)($in['notify_all'] ?? true) : true;

    return ['sent' => postDrawNotices((int)$g['id'], $notifyAll, $adminTo ?: null)];
}

/** notify() needs to know without the 403-and-exit requireAdmin() does. */
function isAdminRequest(): bool {
    $sent = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    return $sent !== '' && defined('ADMIN_TOKEN') && strlen((string)ADMIN_TOKEN) >= 32
        && hash_equals((string)ADMIN_TOKEN, $sent);
}

/**
 * The after-the-draw emails for one wall: the winner, every other holder, and
 * the report to the admin with what is needed to post the prize - who won,
 * where it goes, and what it is.
 *
 * wall drawn by the scheduled sweep with nobody on the page told no one.
 * The sweep calls this now, and the panel and any viewer
 * still call it through notify() - so it is idempotent: a recipient who
 * already has a sent post-draw notice for this wall is skipped, and a named
 * lock stops the sweep and a browser racing each other into double sends.
 *
 * The admin report is role 'draw_admin'; plain 'admin' is the per-sale seller
 * copy, and the two must not count against each other.
 */
function postDrawNotices(int $gameId, bool $notifyAll = true, ?string $adminTo = null): int {
    $pdo  = db();
    $lock = 'ticketwall_notify_' . $gameId;
    if ((int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ', 0)')->fetchColumn() !== 1) return 0;   // someone else is sending this wall's
    try {
        $st = $pdo->prepare("SELECT * FROM games WHERE id = ? AND status = 'complete'");
        $st->execute([$gameId]);
        $g = $st->fetch();
        if (!$g) return 0;

        $st = $pdo->prepare('SELECT h.display_name, h.email, r.outcome, e.slot_index, e.ticket_code
                             FROM results r
                             JOIN holders h ON h.id = r.holder_id
                             JOIN entries e ON e.id = r.entry_id
                             WHERE r.game_id = ?
                             ORDER BY r.outcome = \'won\' DESC, e.slot_index');   // a winner's losing tickets must not book them as a holder
        $st->execute([$gameId]);
        $rows = $st->fetchAll();

        $winner = null;
        foreach ($rows as $r) if ($r['outcome'] === 'won') $winner = $r;
        if (!$winner) return 0;

        /* Done, by role + address: sent once, or failed three times - notify is
           public, and a dead address must not become an unlimited mail loop. */
        $st = $pdo->prepare("SELECT role, LOWER(recipient) AS rcpt,
                                    SUM(status = 'sent') AS sent, SUM(status = 'failed') AS failed
                               FROM notices
                              WHERE game_id = ? AND role IN ('winner','holder','draw_admin')
                              GROUP BY role, LOWER(recipient)");
        $st->execute([$gameId]);
        $done = [];
        foreach ($st->fetchAll() as $n) {
            if ((int)$n['sent'] > 0 || (int)$n['failed'] >= 3) $done[$n['role'] . '|' . $n['rcpt']] = true;
        }

        $recipients = [];
        if ($notifyAll) {
            $seen = [];
            foreach ($rows as $r) {
                $key = strtolower((string)$r['email']);
                if ($key === '' || isset($seen[$key])) continue;
                $seen[$key] = true;
                $recipients[] = [$r['email'], $r['outcome'] === 'won' ? 'winner' : 'holder', $r];
            }
        }
        $recipients[] = [$adminTo ?: ADMIN_EMAIL, 'draw_admin', $winner];

        $queue = $pdo->prepare('INSERT INTO notices (game_id, recipient, role, channel) VALUES (?,?,?,?)');
        $mark  = $pdo->prepare('UPDATE notices SET status=?, sent_at=NOW(), error=? WHERE id=?');
        $sent  = 0;

        foreach ($recipients as [$to, $role, $r]) {
            if (isset($done[$role . '|' . strtolower($to)])) continue;
            $queue->execute([$gameId, $to, $role, 'email']);
            $noticeId = (int)$pdo->lastInsertId();

            if ($role === 'draw_admin') {
                [$subject, $msg] = drawReport($g, $winner);
            } elseif ($role === 'winner') {
                $subject = "You took {$g['title']}";
                $msg = "Ticket " . ($r['slot_index'] + 1) . " ({$r['ticket_code']}) came out of the drum.\n"
                     . "Your prize: {$g['prize']}.\n\n"
                     . "Check the board: " . gameUrl($g['code']);
            } else {
                $subject = "{$g['title']} has been drawn";
                $offWall = (int)$r['slot_index'] >= (int)$g['slot_count'];   // a bonus seat, no sticker
                $msg = "{$winner['display_name']} took this one on ticket " . ($winner['slot_index'] + 1) . ".\n"
                     . ($offWall
                         ? "Your free entry ({$r['ticket_code']}) did not come out this time. Thanks for fighting.\n\n"
                         : "Your ticket " . ($r['slot_index'] + 1) . " ({$r['ticket_code']}) did not come out — the sticker is yours to keep.\n\n")
                     . "Verify the draw — seed {$g['server_seed']} hashes to {$g['seal_hash']}.\n"
                     . gameUrl($g['code']);
            }

            $ok = @mail($to, $subject, $msg, 'From: ' . FROM_EMAIL . "\r\nReply-To: " . ADMIN_EMAIL
                              . "\r\nContent-Type: text/plain; charset=utf-8",
                        '-f' . FROM_EMAIL);
            $mark->execute([$ok ? 'sent' : 'failed', $ok ? null : 'mail() returned false', $noticeId]);
            if ($ok) $sent++;
        }

        if ($sent) audit($gameId, 'notice.sent', ['count' => $sent]);
        return $sent;
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')');
    }
}

/**
 * The admin's copy of a draw: everything needed to put the prize in the post.
 * This release has no checkout, so no postal address is on file: the report
 * says so and gives the winner's email instead.
 *
 * @return array{0:string,1:string} subject, body
 */
function drawReport(array $g, array $winner): array {
    $p = null;        // no checkout in this release, so nothing has collected an address

    $name    = $p['name']  ?? $winner['display_name'];
    $email   = $p['email'] ?? $winner['email'];
    $address = ($p && !$p['noAddress'])
        ? '  ' . str_replace("\n", "\n  ", $p['address'])
        : "  (no mailing address on file - a free entry, or Checkout did not collect one.\n"
        . "   Ask the winner at {$email} before posting.)";

    $photos = array_map(fn($f) => '  ' . SITE_URL . $f['src'], prizePhotos($g['code']));
    $blurb  = trim(prizeBlurb($g['code']));
    $when   = sayTime($g['drawn_at']);

    $subject = "[{$g['code']}] {$g['title']} drawn — {$winner['display_name']} wins — post the prize";
    $lines = [
        "Game:   {$g['title']} ({$g['code']})",
        'Drawn:  ' . ($when['long'] ?? ($g['drawn_at'] . ' UTC')),
        '',
        "Winner: {$winner['display_name']}" . ($name !== $winner['display_name'] ? " ({$name})" : ''),
        'Email:  ' . ($email ?: '(none)'),
        'Ticket: ' . ($winner['slot_index'] + 1) . ", {$winner['ticket_code']}",
        '',
        'Post to:',
        $address,
        '',
        "Prize:  {$g['prize']}",
    ];
    if ($blurb !== '') { $lines[] = ''; $lines[] = wordwrap($blurb, 76); }
    if ($photos) {
        $lines[] = '';
        $lines[] = 'Prize photo' . (count($photos) === 1 ? '' : 's') . ':';
        array_push($lines, ...$photos);
    }
    array_push($lines, '',
        "Field:  {$g['slot_count']} stickers",
        "Sealed hash: {$g['seal_hash']}",
        "Revealed seed: {$g['server_seed']}",
        'Full log: ' . gameUrl($g['code']));

    return [$subject, implode("\n", $lines)];
}

/* ------------------------------------------------------- the item pool --- */

/**
 * What the pool editor draws: every item the catalogue has, and which of them
 * this game currently offers.
 */
function poolEditor(): array {
    requireAdmin();
    $r = currentGame();
    if (!$r) fail('Nothing running to edit.');
    return poolEditorState('game_options', 'game_id', (int) $r['id']);
}

/**
 * Replace the pool. Removing an item somebody is already holding is allowed
 * and changes nothing for them — the pool governs the picker, not rendering,
 * so their figure keeps whatever it was saved with. See pool.php.
 */
function setPool(array $in): array {
    requireAdmin();
    $r = currentGame();
    if (!$r) fail('Nothing running to edit.');
    $pool = poolReplace('game_options', 'game_id', (int) $r['id'], (array) ($in['items'] ?? []));
    audit((int) $r['id'], 'pool.set', ['count' => count($pool)]);
    return ['pool' => $pool];
}


/* ------------------------------------------------------------------ route */

if (!$ticketwall_is_endpoint) return;   // included, not called

try {
    $action = $_GET['action'] ?? '';
    echo json_encode(match ($action) {
        'current'  => currentGame(),
        'catalog'  => catalogAll(),
        'pulse'    => pulse(),
        'history'  => history(),
        'games'    => ['games' => gamesList()],
        'replay'   => replayGame(body()),
        'archive_game'   => archiveGame(body()),
        'archived'       => ['archived' => historyArchived()],
        'free_entry'     => freeEntry(body()),
        'whoami'         => whoAmI(body()),
        'restyle'        => restyle(body()),
        'recover'        => recoverHolder(body()),
        'puzzle_guess'   => puzzleGuess(body()),
        'new_game' => newGame(body()),
        'hold'     => hold(body()),
        'release'  => release(body()),
        'checkout' => checkout(body()),
        'draw'     => draw(body()),
        'notify'   => notify(body()),
        'stickers' => ['stickers' => stickerList(currentGameCode())],
        'upload_sticker' => uploadStickers(),
        'delete_sticker' => deleteSticker(body()),
        'set_prize'      => setPrize(body()),
        'set_draw_early' => setDrawEarly(body()),
        'upload_prize'   => uploadPrizePhoto(),
        'delete_prize_photo' => deletePrizePhoto(body()),
        'upload_prize_video' => uploadPrizeVideo(),
        'delete_prize_video' => deletePrizeVideo(),
        'pool_editor'  => poolEditor(),
        'set_pool'     => setPool(body()),

        'selfcheck'      => selfCheck(),
        'to_ship'        => toShip(),
        'mark_shipped'   => markShipped(body()),
        'admin_holds'    => adminHolds(),
        'admin_release'  => adminRelease(body()),
        default    => fail('Unknown action.', 404),
    });
} catch (PayNotInRelease $e) {
    fail($e->getMessage(), 501);
} catch (Throwable $e) {
    error_log('[ticketwall] ' . $e->getMessage());
    fail('Server error.', 500);
}
