<?php
/**
 * /includes/drops/hidden.php — "not announced yet" enforcement.
 * =============================================================
 *
 * Taking a thing out of the nav makes it unlisted. It does not make it shut:
 * the URL still answers, and anyone who has it — or guesses it, or finds it in
 * a referrer log — can walk straight in. For a page that takes real money
 * that is the wrong default. So one switch
 * closes the door as well as hiding the sign: an empty file named .hidden in
 * the app's folder (public/drops/<app>/.hidden). Delete it to open the app.
 *
 * TWO GATES, because they protect different things:
 *
 *   dropHiddenPage()   the public page answers 404. You still see it in full
 *                      at this app's admin.php, which requires index.php with
 *                      the admin flag set — so hiding costs you no preview.
 *
 *   dropHiddenWrite()  api.php refuses anything that CHANGES something. Reads
 *                      stay open, because the page you are previewing through
 *                      admin.php fetches its own state with ordinary
 *                      unauthenticated GETs and would otherwise show nothing.
 *
 * Why method and not an action allowlist: every state-changing call in these
 * apps is a POST and every read is a GET. A list of action names would have to
 * be kept in step with three apps forever, and the first one anybody forgot to
 * add would be the hole. The method cannot be forgotten.
 */

/** True while public/drops/<app>/.hidden exists ($href is the app's URL path). */
function dropIsHidden(string $href): bool
{
    $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/' . DIRECTORY_SEPARATOR);
    return $root !== '' && is_file($root . $href . '.hidden');
}

/** 404 the public page unless this request is the operator's own preview. */
function dropHiddenPage(string $href, bool $isAdmin): void
{
    if ($isAdmin) return;
    if (!dropIsHidden($href)) return;

    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    $label = 'This';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>Not open yet</title>'
       . '<script>try{var t=localStorage.getItem(\'pw-theme\');if(t!==\'light\')t=\'dark\';document.documentElement.setAttribute(\'data-theme\',t)}catch(e){}</script>'
       . '<style>:root{color-scheme:dark}body{background:#0b0b0e;color:#8b857a;'
       . 'font:16px/1.7 "Space Grotesk",system-ui,sans-serif;margin:0;display:flex;'
       . 'min-height:100vh;align-items:center;justify-content:center;text-align:center;padding:24px}'
       . 'h1{color:#e8c98a;font-size:19px;letter-spacing:.08em;text-transform:uppercase;margin:0 0 8px}'
       . 'a{color:#e8c98a}html[data-theme=light]{color-scheme:light}html[data-theme=light] body{background:#f3eee3;color:#5d584f}html[data-theme=light] h1,html[data-theme=light] a{color:#7a5d1c}</style></head><body><div><h1>Not open yet</h1>'
       . '<p>' . $label . ' one is still being built.<br>'
       . '<a href="/">See what is running</a></p></div></body></html>';
    exit;
}

/**
 * Refuse writes while hidden. Anything carrying the right admin token is the
 * operator and goes through — that is the same key the drawer already sends.
 */
function dropHiddenWrite(string $href): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;

    /* A payment webhook is a POST too and does not send the admin token. If
       you add one (README, "Taking money"), have it prove itself with the
       provider's signature before it writes anything; it is let through here
       by name and everything else stays gated. */
    if (basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'pay-webhook.php') return;

    $sent = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if ($sent !== '' && defined('ADMIN_TOKEN') && strlen((string)ADMIN_TOKEN) >= 32
        && hash_equals((string)ADMIN_TOKEN, $sent)) return;

    if (!dropIsHidden($href)) return;

    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'This one is not open yet.']);
    exit;
}
