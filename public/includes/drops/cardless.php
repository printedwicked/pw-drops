<?php
/**
 * /includes/drops/cardless.php — "you're in the room, but you can't bid yet".
 * ===========================================================================
 *
 * A lot can close with no bids while people stand in the room with finished
 * figures and no card on file. None of them could have bid, and nothing tells
 * them so after they leave the page. This sends each such
 * bidder ONE email per lot, about a day before the clock runs out, with their
 * own room link so the card step is one click away.
 *
 * WHEN. The window opens 24h before ends_at and shuts when an hour or less is
 * left: inside the last hour, adding a card and coming back is
 * a race, and a mail that arrives after the hammer is noise. Somebody who joins
 * inside the window (say 6h out) is mailed on the next sweep, which is "right
 * away" for practical purposes.
 *
 * WHO. A bidder row on a live lot, not barred, with no payment_method, an
 * email address, and reminded_at still NULL.
 *
 * NO CRON. The auction already sweeps at the top of every read and every
 * pulse poll (sweepClose() in drops/auction/api.php), which is within seconds
 * of real time whenever anyone is looking at the lot. That is good enough for a
 * reminder with a 23-hour window, so this hangs off that sweep.
 *
 * SEND ONCE. reminded_at is claimed by a conditional UPDATE before the mail
 * goes, the same as remindSweep() in remind.php: two overlapping polls cannot
 * both win the same row, and a mail lost to a failing mail server is not
 * retried. A duplicate nag is worse than a missing one.
 *
 * BEFORE THE MIGRATION. reminded_at is in
 * schema/schema.sql. On a database without it
 * the SELECT fails on the missing column; the sweep catches that and quietly
 * does nothing, so every read keeps working.
 *
 * Everything here except cardlessSweep() is pure, and the sweep takes the PDO
 * and the mail/link callables as arguments, so
 * public/includes/drops/tests/cardless-test.php runs it with no database and
 * no mail server.
 */

declare(strict_types=1);

/** The window opens this long before ends_at… */
const CARDLESS_LEAD_SECS     = 86400;
/** …and shuts once this much or less is left. */
const CARDLESS_MIN_LEFT_SECS = 3600;
/** Rows per sweep. The sweep runs on every poll, so keep it small. */
const CARDLESS_BATCH         = 100;

/** A MySQL DATETIME string, read as UTC → epoch seconds. Null if unreadable. */
function cardlessEpoch(?string $sql): ?int
{
    if ($sql === null || trim($sql) === '') return null;
    try {
        return (new DateTimeImmutable($sql, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Is a lot inside the reminder window right now?
 * True when it has opened (no start time counts as open), at most 24h is left,
 * and MORE than 1h is left. Ended lots are never inside it.
 */
function cardlessInWindow(int $endsAt, int $now, ?int $startsAt = null): bool
{
    if ($startsAt !== null && $now < $startsAt) return false;
    $left = $endsAt - $now;
    return $left > CARDLESS_MIN_LEFT_SECS && $left <= CARDLESS_LEAD_SECS;
}

/** Should this bidder row be reminded? (Window is checked separately.) */
function cardlessEligible(array $row): bool
{
    if (!empty($row['barred'])) return false;
    if (isset($row['payment_method']) && (string)$row['payment_method'] !== '') return false;
    if (isset($row['reminded_at']) && (string)$row['reminded_at'] !== '') return false;
    $email = trim((string)($row['email'] ?? ''));
    return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/** "about 23 hours", "about an hour". Only ever called inside the window. */
function cardlessTimeLeft(int $secs): string
{
    $h = (int)round(max(0, $secs) / 3600);
    if ($h <= 1) {
        $m = (int)round(max(0, $secs) / 60);
        return $m >= 50 ? 'about an hour' : 'about ' . max(1, $m) . ' minutes';
    }
    return "about {$h} hours";
}

/**
 * Subject and body. Plain text, the same voice as the auction's other notices
 * (outbid / winner / recover in drops/auction/api.php).
 *
 * @param array $r    lot + bidder columns: display_name, title, code, open_bid_cents
 * @return array{0:string,1:string} [subject, body]
 */
function cardlessMessage(array $r, int $secsLeft, string $link): array
{
    $title = (string)($r['title'] ?? '');
    $code  = (string)($r['code'] ?? '');
    $name  = (string)($r['display_name'] ?? '');
    $open  = (int)($r['open_bid_cents'] ?? 0);
    $left  = cardlessTimeLeft($secsLeft);

    $subject = sprintf("You can't bid on %s yet: no card on file", $title);
    $body = sprintf(
        "%s, you're in the room for %s (%s), but you can't bid until a card is on file.\n\n"
      . "It closes in %s. Bidding opens at %s.\n\n"
      . "This link puts you back in your place on the floor. Step 2, \"Add a card with the payment provider\", takes about a minute:\n\n"
      . "%s\n\n"
      . "The payment provider holds the card; this site never sees the number. Nothing is charged unless you win.\n\n"
      . "This is the only reminder for this lot. If you have changed your mind, ignore it and nothing happens.\n",
        $name !== '' ? $name : 'Hi', $title, $code, $left, money($open), $link
    );
    return [$subject, $body];
}

/**
 * Remind every cardless bidder now inside the window, once each.
 *
 * @param object   $pdo  PDO (or anything with prepare() returning execute/fetchAll/rowCount)
 * @param callable $send fn(array $row, string $subject, string $body): bool
 * @param callable $link fn(array $row): string  — the bidder's own room link
 * @return array{due:int,sent:int,failed:int,skipped:bool}
 */
function cardlessSweep(object $pdo, callable $send, callable $link, ?int $now = null): array
{
    $now = $now ?? time();
    $out = ['due' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => false];

    /* Bounds computed here and passed in, so the SQL is plain comparisons that
       mean the same on MySQL and SQLite (the test), and no NOW() vs PHP clock
       disagreement can creep in: the auction pins both to UTC anyway. */
    $fmt  = static fn(int $t): string => gmdate('Y-m-d H:i:s', $t);
    $sql  = "SELECT b.id, b.lot_id, b.display_name, b.email, b.token, b.payment_method,
                    b.barred, b.reminded_at,
                    l.code, l.title, l.ends_at, l.starts_at, l.open_bid_cents
               FROM auc_bidders b
               JOIN auc_lots l ON l.id = b.lot_id
              WHERE l.status = 'live'
                AND l.ends_at >  ?
                AND l.ends_at <= ?
                AND (l.starts_at IS NULL OR l.starts_at <= ?)
                AND b.barred = 0
                AND b.payment_method IS NULL
                AND b.reminded_at IS NULL
              ORDER BY b.id
              LIMIT " . CARDLESS_BATCH;

    try {
        $st = $pdo->prepare($sql);
        $st->execute([$fmt($now + CARDLESS_MIN_LEFT_SECS), $fmt($now + CARDLESS_LEAD_SECS), $fmt($now)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Before the migration: reminded_at does not exist. Stay quiet — this
        // runs on every poll and the log would fill with the same line.
        if (stripos($e->getMessage(), 'reminded_at') === false) {
            error_log('[cardless] sweep query failed (' . (string)$e->getCode() . ')');
        }
        $out['skipped'] = true;
        return $out;
    }

    foreach ($rows as $r) {
        $endsAt = cardlessEpoch((string)$r['ends_at']);
        if ($endsAt === null) continue;
        if (!cardlessInWindow($endsAt, $now, cardlessEpoch($r['starts_at'] ?? null))) continue;
        if (!cardlessEligible($r)) continue;
        $out['due']++;

        /* Claim first; whoever loses this UPDATE sends nothing. Re-checks the
           card and the bar so a card that landed a moment ago wins. */
        $claim = $pdo->prepare('UPDATE auc_bidders SET reminded_at = ?
                                 WHERE id = ? AND reminded_at IS NULL
                                   AND payment_method IS NULL AND barred = 0');
        $claim->execute([$fmt($now), (int)$r['id']]);
        if ($claim->rowCount() !== 1) continue;

        [$subject, $body] = cardlessMessage($r, $endsAt - $now, (string)$link($r));
        if ($send($r, $subject, $body)) $out['sent']++;
        else $out['failed']++;
    }
    return $out;
}
