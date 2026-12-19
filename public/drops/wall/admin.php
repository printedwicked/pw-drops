<?php
/* Push the Wall — the operator's door.
 *
 * This file is the ONLY thing behind HTTP Basic, and it is the only thing that
 * defines PW_ADMIN, so the drawer markup exists on exactly one URL and that URL
 * asks for a password before PHP runs a line of the page.
 *
 * Two independent layers, deliberately:
 *   - Basic auth here decides whether the drawer is even rendered.
 *   - Every privileged call in api.php checks X-Admin-Token separately.
 * Hiding the UI is not what stops a stranger opening a drop; the token is.
 * This is what stops them knowing the control is there at all.
 */

if (is_file(__DIR__ . '/config.php')) require_once __DIR__ . '/config.php';   // missing: the 401 below says so

$user = $_SERVER['PHP_AUTH_USER'] ?? '';
$pass = $_SERVER['PHP_AUTH_PW'] ?? '';

/* Many shared hosts run PHP as FastCGI, where Apache does not populate PHP_AUTH_USER on
   its own — the Authorization header has to be handed across by the rewrite in
   .htaccess and decoded here. Without this block the prompt appears, the
   password is accepted by the browser, and PHP still sees nobody. */
if ($user === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    $hdr = (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_AUTHORIZATION']);
    if (stripos($hdr, 'basic ') === 0) {
        $raw = base64_decode(substr($hdr, 6), true);
        if ($raw !== false && str_contains($raw, ':')) {
            [$user, $pass] = explode(':', $raw, 2);
        }
    }
}

$hash = defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '' ? ADMIN_PASS_HASH : null;
$adminUser = defined('ADMIN_USER') ? (string)ADMIN_USER : '';
$ok = $adminUser !== '' && $hash !== null
   && hash_equals($adminUser, (string)$user)
   && password_verify((string)$pass, $hash);   // only ADMIN_PASS_HASH opens this page; a plaintext ADMIN_PASS is ignored

if (!$ok) {
    header('WWW-Authenticate: Basic realm="Drops admin"');
    header('HTTP/1.0 401 Unauthorized');
    exit('Not today.');
}

/* Never cached, never indexed — the page carries the admin token in a script
   tag, so a proxy or a search engine holding a copy would be the leak that the
   Basic auth was there to prevent. */
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

define('PW_ADMIN', true);
require __DIR__ . '/index.php';
