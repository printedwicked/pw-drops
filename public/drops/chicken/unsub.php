<?php
/**
 * /drops/chicken/unsub.php — one click, no questions.
 * ===================================================
 *
 * Linked at the foot of every reminder. The token is per row and random, so a
 * link in one person's inbox cannot unsubscribe anybody else.
 *
 * No confirmation step. Somebody who clicked "not interested" has already
 * confirmed; making them click twice is a dark pattern with a friendly face.
 */

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("config.php is missing. Copy config.sample.php to config.php and fill it in.\n");
}
require_once __DIR__ . '/config.php';

define('DROP_KEY',   'chicken');
define('DROP_AUDIT', '');

require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/remind.php';

$gone = null;
try { $gone = remindOff('drp_reminders', (string)($_GET['t'] ?? '')); }
catch (Throwable $e) { error_log('[chicken unsub] ' . $e->getMessage()); }

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/../../includes/escape.php';
$h = h(...);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Reminder off</title>
<script>try{var t=localStorage.getItem('pw-theme');if(t!=='light')t='dark';document.documentElement.setAttribute('data-theme',t)}catch(e){}</script>
<style>:root{color-scheme:dark}
 body{background:#0b0b0e;color:#8b857a;font:16px/1.7 "Space Grotesk",system-ui,sans-serif;
      margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;
      text-align:center;padding:24px}
 h1{color:#e8c98a;font-size:19px;letter-spacing:.08em;text-transform:uppercase;margin:0 0 10px}
 a{color:#e8c98a}
 html[data-theme=light]{color-scheme:light}html[data-theme=light] body{background:#f3eee3;color:#5d584f}html[data-theme=light] h1,html[data-theme=light] a{color:#7a5d1c}</style></head><body><div>
<?php if ($gone !== null): ?>
  <h1>Done</h1>
  <p>No reminder will be sent to <strong><?= $h($gone) ?></strong>.<br>
     There was no list to be on &mdash; that was the only thing queued.</p>
<?php else: ?>
  <h1>Nothing to switch off</h1>
  <p>That link has already been used, or the drop it belonged to is over.</p>
<?php endif; ?>
  <p><a href="/drops/chicken/">Back to the drop</a></p>
</div></body></html>
