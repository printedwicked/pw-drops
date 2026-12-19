<?php
/**
 * Ticket Wall — the operator's door.
 *
 * This file is the ONLY page that emits the admin drawer. It is the same wall
 * the buyer sees, with the drawer markup switched on, so the operator works
 * against live state rather than a second copy of it.
 *
 * Two independent locks, and they are independent on purpose:
 *
 *   1. HTTP Basic auth, right here, before index.php is included. Nothing is
 *      rendered — not even the page shell — until the browser sends
 *      credentials that match config.php. A stranger sees a password box.
 *
 *   2. X-Admin-Token on every privileged call in api.php, checked server-side
 *      against ADMIN_TOKEN. This is what actually protects the database. If
 *      lock 1 were bypassed entirely, a stranger would still be looking at a
 *      panel whose every button returns 403.
 *
 * Losing lock 1 is a privacy problem. Losing lock 2 is a money problem. Do not
 * treat them as redundant.
 */

declare(strict_types=1);
require_once __DIR__ . '/../../includes/escape.php';

if (is_file(__DIR__ . '/config.php')) require_once __DIR__ . '/config.php';   // missing: the 401 below says so

/**
 * Under FastCGI — common on shared hosting — Apache does not populate
 * PHP_AUTH_USER by itself; the Authorization header has to be handed through
 * explicitly. The .htaccess in this folder does that with a RewriteRule, and
 * mod_rewrite may deliver it under either name depending on whether the
 * request was internally redirected. Read all three, in order of directness.
 */
function sb_basic_credentials(): array
{
    if (isset($_SERVER['PHP_AUTH_USER'])) {
        return [(string)$_SERVER['PHP_AUTH_USER'], (string)($_SERVER['PHP_AUTH_PW'] ?? '')];
    }

    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (stripos((string)$header, 'basic ') === 0) {
        $decoded = base64_decode(substr((string)$header, 6), true);
        if ($decoded !== false && strpos($decoded, ':') !== false) {
            [$u, $p] = explode(':', $decoded, 2);
            return [$u, $p];
        }
    }

    return ['', ''];
}

function sb_deny(string $why): never
{
    header('WWW-Authenticate: Basic realm="Drops admin", charset="UTF-8"');
    header('HTTP/1.0 401 Unauthorized');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><meta charset="utf-8"><title>Ticket Wall admin</title>';
    echo '<body style="background:#050505;color:#F2EDE1;font:16px/1.5 system-ui;padding:3rem">';
    echo '<p>' . h($why) . '</p>';
    echo '<p style="color:#A39C8C">The wall itself is at <a style="color:#E8C874" href="index.php">index.php</a>.</p>';
    exit;
}

if (!defined('ADMIN_USER') || ADMIN_USER === '' ) {
    sb_deny('The admin login is not configured. Set ADMIN_USER and ADMIN_PASS_HASH in config.php.');
}

$hasHash  = defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '';
$hasPlain = false;   // a plaintext ADMIN_PASS is not honoured in this release: set ADMIN_PASS_HASH
if (!$hasHash && !$hasPlain) {
    sb_deny('The admin login is not configured. Set ADMIN_PASS_HASH in config.php.');
}

[$user, $pass] = sb_basic_credentials();

if ($user === '' && $pass === '') {
    /* Either the browser has not been asked yet, or Apache is swallowing the
       Authorization header. Both look the same from here, so the challenge is
       sent either way — a browser that keeps re-prompting after a correct
       password means the RewriteRule in .htaccess is not firing. */
    sb_deny('Sign in to run the wall.');
}

/* hash_equals on the username too: a plain === leaks its length through timing,
   and a username is not a secret but it is a hint. */
$userOk = hash_equals(ADMIN_USER, $user);
$passOk = $hasHash && password_verify($pass, ADMIN_PASS_HASH);

if (!$userOk || !$passOk) {
    /* Not a rate limiter — a shared host cannot give you a real one without
       shared state. It is enough to make an online guessing run tediously slow
       while costing a legitimate typo half a second. */
    usleep(600000);
    sb_deny('Wrong username or password.');
}

/* Past the door. Nothing below here is cacheable and nothing below here should
   ever be indexed. */
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

define('SB_ADMIN', true);
require __DIR__ . '/index.php';
