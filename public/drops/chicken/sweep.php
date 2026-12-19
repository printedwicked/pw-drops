<?php
/**
 * /drops/chicken/sweep.php — the thing that makes reminders punctual.
 * ===================================================================
 *
 * There is no cron on this host, so this is a URL for something else's cron to
 * hit. Point a free uptime pinger at it every 5 minutes and reminders land
 * within five minutes of the right moment, whether or not a single person is
 * on the site. That is the whole trick: somebody else's scheduler, for nothing,
 * with no dependency inside the request path.
 *
 * IT IS DELIBERATELY UNAUTHENTICATED, and that is safe because of what it can
 * do rather than who can call it: it sends mail that is already owed, to
 * addresses that asked for it, exactly once each. Calling it a thousand times
 * sends nothing extra — every row is claimed with a conditional UPDATE before
 * its mail goes out. There is no input, so there is nothing to inject. The
 * worst a stranger achieves is making reminders arrive on time.
 *
 * A key would have to live in the pinger's URL, which means in that service's
 * logs and in anyone's browser history who ever pasted it — real exposure to
 * remove an imaginary risk.
 *
 * It answers in plain text so a pinger can string-match it, and always 200 so
 * an empty sweep is not reported as an outage.
 */

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("config.php is missing. Copy config.sample.php to config.php and fill it in.\n");
}
require_once __DIR__ . '/config.php';

define('DROP_KEY',   'chicken');
define('DROP_AUDIT', '');            // nothing here is worth an audit row

require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/remind.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

try {
    $r = remindSweep('drp_reminders', 'drp_drops');
    echo "ok due={$r['due']} sent={$r['sent']} failed={$r['failed']}\n";
} catch (Throwable $e) {
    /* Still 200. A pinger treating a quiet failure as downtime would page you
       about a mail server, which is not what the pinger is for. The detail
       goes where detail belongs. */
    error_log('[chicken sweep] ' . $e->getMessage());
    echo "ok due=0 sent=0 failed=0 note=deferred\n";
}
