<?php
/**
 * /includes/drops/remind.php — 'tell me before it starts'.
 * ========================================================
 *
 * A drop can be scheduled: opens_at in the future, price pinned at start_cents
 * until then. Anyone can leave an address and be told a few minutes before the
 * clock starts, without building a figure first.
 *
 * THE HARD PART IS NOT THE MAIL, IT IS THE CLOCK.
 *
 * There is no cron on this host. Everything else in these apps sweeps at the
 * top of a read, which works because somebody is always looking at a running
 * drop. That reasoning collapses here: the people who asked to be reminded are
 * by definition NOT on the page, so a read-triggered sweep would fire whenever
 * the next visitor happened to wander in — possibly an hour late, possibly
 * after the drop had already opened.
 *
 * So the sweep is an endpoint (drops/chicken/sweep.php) meant to be hit every
 * few minutes by an external pinger. That turns "no cron" into "somebody
 * else's cron", for free, with no dependency inside the request path: if the
 * pinger dies, reminders stop; nothing else notices, and nothing breaks.
 *
 * WHY sent_at IS CLAIMED BEFORE THE MAIL IS SENT. Two sweeps can overlap — a
 * slow one and the next tick. The claim is a conditional UPDATE, so exactly one
 * of them wins each row, and the loser sends nothing. That means a mail lost to
 * a failing mail server is not retried. Deliberate: a duplicate "it starts in
 * ten minutes" is worse than a missing one, because the missing one is just
 * silence and the duplicate looks like the site is broken.
 */

/** Sign up, or change an existing lead time. Returns what was stored. */
function remindSignUp(string $table, int $dropId, string $email, int $leadMinutes): array
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('That does not look like an email address.');
    }
    if (strlen($email) > 190) fail('That address is too long.');

    /* A handful of sane choices rather than a free number: it keeps the UI a
       dropdown, and it stops 'remind me 0 minutes before', which is just the
       drop opening. */
    $allowed = [5, 10, 15, 30, 60, 120, 1440];
    if (!in_array($leadMinutes, $allowed, true)) {
        fail('Pick one of the offered lead times.');
    }

    $token = bin2hex(random_bytes(16));

    /* Asking twice updates rather than queueing a second mail, and clears
       sent_at so a changed lead time is honoured — moving 10 minutes out to an
       hour after the 10-minute mail already went is a request to be told
       again. The token is NOT reset: an unsubscribe link already in somebody's
       inbox must keep working. */
    db()->prepare("INSERT INTO $table (drop_id, email, lead_minutes, off_token)
                   VALUES (?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE lead_minutes = VALUES(lead_minutes),
                                           sent_at      = NULL")
        ->execute([$dropId, $email, $leadMinutes, $token]);

    return ['email' => $email, 'lead_minutes' => $leadMinutes];
}

/** Remove one row by its unsubscribe token. Returns the address, or null. */
function remindOff(string $table, string $token): ?string
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) return null;
    $st = db()->prepare("SELECT id, email FROM $table WHERE off_token = ?");
    $st->execute([$token]);
    $row = $st->fetch();
    if (!$row) return null;
    db()->prepare("DELETE FROM $table WHERE id = ?")->execute([(int)$row['id']]);
    return (string)$row['email'];
}

/**
 * Send everything now due. Returns a small tally for the endpoint to print.
 *
 * "Due" means: the drop has not finished, and we are inside the lead window.
 * A late sweep still sends — the mail says "opening now" rather than "in ten
 * minutes" — because somebody who asked to be told would rather hear late than
 * not at all.
 */
function remindSweep(string $table, string $dropsTable): array
{
    $now  = time();
    $sent = 0; $failed = 0;

    $rows = db()->query("
        SELECT r.id, r.email, r.lead_minutes, r.off_token,
               d.code, d.title, d.start_cents, d.floor_cents, d.opens_at, d.ends_at
          FROM $table r
          JOIN $dropsTable d ON d.id = r.drop_id
         WHERE r.sent_at IS NULL
           AND d.status = 'live'
           AND d.ends_at > UTC_TIMESTAMP()
           AND UTC_TIMESTAMP() >= DATE_SUB(d.opens_at, INTERVAL r.lead_minutes MINUTE)
         ORDER BY d.opens_at
         LIMIT 200
    ")->fetchAll();

    foreach ($rows as $r) {
        /* Claim it first. Whoever loses this UPDATE sends nothing. */
        $claim = db()->prepare("UPDATE $table SET sent_at = NOW(6)
                                 WHERE id = ? AND sent_at IS NULL");
        $claim->execute([(int)$r['id']]);
        if ($claim->rowCount() !== 1) continue;

        $opens   = strtotime($r['opens_at'] . ' UTC');
        $mins    = (int) round(($opens - $now) / 60);
        $when    = $mins > 1  ? "in about {$mins} minutes"
                 : ($mins === 1 ? 'in about a minute'
                 : ($mins >= -1 ? 'right now' : 'a few minutes ago — it is already running'));

        $url = rtrim(SITE_URL, '/') . '/drops/chicken/';
        $off = $url . '?off=' . $r['off_token'];

        $body = "{$r['title']} ({$r['code']}) starts {$when}.\n\n"
              . "It opens at " . money((int)$r['start_cents']) . " and falls from there. "
              . "The first person to click takes it at whatever it says at that instant — "
              . "it never sells itself, somebody has to decide.\n\n"
              . "It will not go below " . money((int)$r['floor_cents']) . ".\n\n"
              . $url . "\n\n"
              . "---\n"
              . "You asked to be told {$r['lead_minutes']} minutes before this one drop.\n"
              . "There is no list and nothing else will be sent.\n"
              . "Not interested after all: {$off}\n";

        if (dropMail((string)$r['email'], "Starts {$when}: {$r['title']}", $body)) $sent++;
        else $failed++;
    }

    return ['due' => count($rows), 'sent' => $sent, 'failed' => $failed];
}
