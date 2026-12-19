<?php
/**
 * Smoke test: serves the exported tree with PHP's built-in server and checks
 * the pages and the API answer the way the README says.
 *
 *   php tests/smoke.php          exit 0 = all passed
 *
 * Nothing in the repository is written to. The public/ tree is copied to a
 * temp folder; a config.php pointing at a throwaway SQLite database (catalog
 * seeded from schema/catalog-seed.sql) is written THERE, and the folder is
 * removed at the end. Needs pdo_sqlite and mbstring: when this PHP has them as
 * DLLs that are not loaded (a Windows build with no php.ini), the test re-runs
 * itself once with them switched on from PHP's own ext/ folder.
 *
 * What it proves, for each of the five machines
 *   - without config.php the API says so (JSON error) and admin.php is shut (401)
 *   - with config.php: the public page renders (200, its title) with no admin
 *     markup; catalog (from the seed) and history answer JSON; adding a card
 *     (the raffle: checkout) is 501 with the "not part of this release"
 *     message; every admin action is 403 without the token and with a wrong
 *     one; admin.php is 401 with no credentials and with wrong ones, and 200
 *     with the drawer, no-store and noindex for the right ones; an empty
 *     ADMIN_TOKEN never opens the admin API (503)
 *   - an empty .hidden file in a machine's folder 404s its public page
 *
 * The live clocks (current, pulse) use MySQL's NOW() and FIELD(), so they are
 * not exercised here; they need a MySQL or MariaDB database.
 */
declare(strict_types=1);
error_reporting(E_ALL);

$need = array_values(array_filter(['pdo_sqlite', 'mbstring'], fn($x) => !extension_loaded($x)));
$extFlags = '';
if ($need) {
    $extFlags = ' -d extension_dir=' . escapeshellarg(dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext');
    foreach ($need as $x) $extFlags .= ' -d extension=' . $x;
    if (getenv('TW_SMOKE_REEXEC')) { echo 'needs ' . implode(' and ', $need) . "\n"; exit(1); }
    putenv('TW_SMOKE_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . $extFlags . ' ' . escapeshellarg(__FILE__), $rc);
    exit($rc);
}
if (getenv('TW_SMOKE_REEXEC')) {            // re-run: the server needs the same flags
    $extFlags = ' -d extension_dir=' . escapeshellarg(dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext')
              . ' -d extension=pdo_sqlite -d extension=mbstring';
}

$root = dirname(__DIR__);
$fail = 0;
function check(string $what, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : '  -- ' . $detail) . "\n";
    if (!$ok) $fail++;
}

/* ------------------------------------------------------------ a copy to serve */
$tmp = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'tw-smoke-' . bin2hex(random_bytes(4));
function copyTree(string $from, string $to): void {
    mkdir($to, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::SELF_FIRST) as $p) {
        $dest = $to . DIRECTORY_SEPARATOR . substr((string)$p, strlen($from) + 1);
        $p->isDir() ? mkdir($dest, 0777, true) : copy((string)$p, $dest);
    }
}
function rmTree(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $p) {
        $p->isDir() ? rmdir((string)$p) : unlink((string)$p);
    }
    rmdir($dir);
}
copyTree($root . '/public', $tmp . '/public');
$app = $tmp . '/public/drops/raffle';
$apps = ['auction', 'chicken', 'lastcall', 'wall', 'raffle'];
check('exported tree has no config.php', !array_filter($apps, fn($a) => is_file($root . "/public/drops/$a/config.php")));

/* --------------------------------------------------------------- the server */
$port = random_int(8900, 8999);
$cmd = escapeshellarg(PHP_BINARY) . $extFlags . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($tmp . '/public');
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']],
                  $pipes, $tmp, null, ['bypass_shell' => true]);
if (!is_resource($proc)) { echo "could not start php -S\n"; rmTree($tmp); exit(1); }

function http(string $method, string $path, ?string $body = null, array $headers = []): array {
    global $port;
    $h = array_merge(['Connection: close'], $headers);
    if ($body !== null) $h[] = 'Content-Type: application/json';
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h),
                                             'content' => $body ?? '', 'ignore_errors' => true, 'timeout' => 10]]);
    $out = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = 0; $hdrs = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) $status = (int)$m[1];
        elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $hdrs[strtolower(trim($k))] = trim($v); }
    }
    return [$status, (string)$out, $hdrs];
}
function json(string $s): ?array { $j = json_decode($s, true); return is_array($j) ? $j : null; }

for ($i = 0; $i < 50; $i++) {            // up to 5 s for the server to come up
    [$st] = http('GET', '/drops/raffle/index.php');
    if ($st) break;
    usleep(100000);
}

try {
    /* ------------------------------------------------ without a config.php */
    [$st, $body] = http('GET', '/drops/raffle/api.php?action=catalog');
    $j = json($body);
    check('api without config.php: 500 and a JSON error naming config.php', $st === 500 && $j !== null
          && str_contains((string)($j['error'] ?? ''), 'config.php'), "$st $body");
    [$st, , $h] = http('GET', '/drops/raffle/admin.php');
    check('admin.php without config.php: 401 with a Basic challenge', $st === 401 && isset($h['www-authenticate']), (string)$st);
    foreach (['auction', 'chicken', 'lastcall', 'wall'] as $a) {
        [$st, $body] = http('GET', "/drops/$a/api.php?action=catalog");
        $j = json($body);
        check("$a api without config.php: a JSON error naming config.php", $st >= 500 && $j !== null
              && str_contains((string)($j['error'] ?? ''), 'config.php'), "$st " . substr($body, 0, 120));
        [$st, , $h] = http('GET', "/drops/$a/admin.php");
        check("$a admin.php without config.php: 401", $st === 401 && isset($h['www-authenticate']), (string)$st);
    }

    /* ------------------------------------------------- a throwaway database */
    $dbFile = str_replace('\\', '/', $tmp . '/tw.sqlite');
    $pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE catalog (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, slug TEXT, label TEXT, grouping TEXT,
                tagline TEXT, sort_order INTEGER, retired INTEGER, restricted INTEGER)');
    $pdo->exec('CREATE TABLE games (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, title TEXT, status TEXT, drawn_at TEXT,
                seal_hash TEXT, server_seed TEXT, seed_revealed INTEGER, archived INTEGER)');
    $pdo->exec("CREATE VIEW v_game_log AS SELECT code, title, drawn_at, '' AS winner, 0 AS winning_stub, 0 AS field,
                '' AS losers, '' AS winner_hat, '' AS winner_build, '' AS winner_shoes, '' AS winner_item,
                seal_hash, server_seed AS proof_seed FROM games WHERE status = 'complete'");
    /* just enough of each card-on-file machine for its read paths and its card step */
    foreach (['auc_lots' => 'auc_bidders:lot_id', 'drp_drops' => 'drp_buyers:drop_id',
              'lc_rounds' => 'lc_bidders:round_id', 'psh_runs' => 'psh_buyers:run_id'] as $sale => $buyers) {
        [$bt, $fk] = explode(':', $buyers);
        $pdo->exec("CREATE TABLE $sale (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT, title TEXT, status TEXT)");
        $pdo->exec("CREATE TABLE $bt (id INTEGER PRIMARY KEY AUTOINCREMENT, $fk INTEGER, token TEXT, email TEXT,
                    display_name TEXT, pay_customer TEXT, payment_method TEXT, barred INTEGER DEFAULT 0)");
    }
    foreach (['v_auction_log', 'v_drop_log', 'v_lastcall_log', 'v_wall_log'] as $v) {
        $pdo->exec("CREATE TABLE $v (code TEXT, status TEXT, hammer_cents INTEGER, ended_at TEXT)");
    }
    $seed = (string)file_get_contents($root . '/schema/catalog-seed.sql');
    $pdo->exec($seed);
    $rows = (int)$pdo->query('SELECT COUNT(*) FROM catalog')->fetchColumn();
    check('catalog-seed.sql loads (plain SQL) and has rows', $rows > 100, (string)$rows);
    check('seed carries the builder defaults (trucker, stick, swoopz, hammer)',
          (int)$pdo->query("SELECT COUNT(*) FROM catalog WHERE (kind='hat' AND slug='trucker') OR (kind='build' AND slug='stick')
                            OR (kind='shoe' AND slug='swoopz') OR (kind='item' AND slug='hammer')")->fetchColumn() === 4);
    $pdo = null;

    $token = bin2hex(random_bytes(24));
    file_put_contents($app . '/config.php', "<?php\n"
        . "const DB_DSN = 'sqlite:" . $dbFile . "'; const DB_USER = ''; const DB_PASS = '';\n"
        . "const ADMIN_TOKEN = '" . $token . "'; const ADMIN_USER = 'op';\n"
        . "const ADMIN_PASS_HASH = '" . password_hash('right-password', PASSWORD_DEFAULT) . "';\n"
        . "const FROM_EMAIL = 'tickets@example.com'; const ADMIN_EMAIL = 'you@example.com';\n"
        . "const SITE_URL = 'https://www.example.com/drops/raffle/'; const LOCAL_TZ = 'UTC';\n"
        . "const HOLD_MINUTES = 10; const BATTLE_DELAY_MINUTES = 60; const FREE_ENTRY_FORM = false; const PUZZLE_GAME = false;\n");

    /* ------------------------------------------- the four card-on-file machines */
    $machines = [
        //  folder      title            page's admin token   sale table   live    buyer table    its sale    history key
        'auction'  => ['Auction',       'AUC_ADMIN_TOKEN', 'auc_lots',  'live', 'auc_bidders', 'lot_id',   'lots',
                       ['new_lot', 'update_lot', 'close_lot', 'cancel_lot', 'bar_bidder', 'retry_charge', 'notify', 'upload_photo',
                        'delete_photo', 'upload_lot_video', 'delete_lot_video', 'admin_state', 'pool_editor', 'set_pool', 'ask_address', 'selfcheck']],
        'chicken'  => ['Chicken',       'DRP_ADMIN_TOKEN', 'drp_drops', 'live', 'drp_buyers',  'drop_id',  'drops',
                       ['new_drop', 'update_drop', 'cancel_drop', 'bar_buyer', 'retry_charge', 'notify', 'admin_state', 'pool_editor',
                        'set_pool', 'selfcheck', 'upload_photo', 'delete_photo', 'upload_video', 'delete_video']],
        'lastcall' => ['Last Call',     'LC_ADMIN_TOKEN',  'lc_rounds', 'open', 'lc_bidders',  'round_id', 'rounds',
                       ['new_round', 'update_round', 'close_round', 'cancel_round', 'bar_bidder', 'retry_charge', 'notify', 'admin_state',
                        'pool_editor', 'set_pool', 'selfcheck', 'upload_photo', 'delete_photo', 'upload_video']],
        'wall'     => ['Push the Wall', 'PSH_ADMIN_TOKEN', 'psh_runs',  'open', 'psh_buyers',  'run_id',   'runs',
                       ['new_run', 'update_run', 'close_run', 'cancel_run', 'bar_buyer', 'retry_charge', 'notify', 'admin_state',
                        'pool_editor', 'set_pool', 'selfcheck', 'upload_photo', 'delete_photo', 'upload_video', 'delete_video']],
    ];
    $pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    foreach ($machines as $a => [$title, $tokVar, $sale, $live, $bt, $fk, $histKey, $adminActions]) {
        $tok = bin2hex(random_bytes(24));
        $siteUrl = $a === 'auction' ? 'https://www.example.com/drops/auction/' : 'https://www.example.com';
        $cfg = $tmp . "/public/drops/$a/config.php";
        file_put_contents($cfg, "<?php\n"
            . "const DB_DSN = 'sqlite:" . $dbFile . "'; const DB_USER = ''; const DB_PASS = '';\n"
            . "const ADMIN_TOKEN = '" . $tok . "'; const ADMIN_USER = 'op';\n"
            . "const ADMIN_PASS_HASH = '" . password_hash('right-password', PASSWORD_DEFAULT) . "';\n"
            . "const FROM_EMAIL = 'drops@example.com'; const ADMIN_EMAIL = 'you@example.com';\n"
            . "const SITE_URL = '$siteUrl'; const LOCAL_TZ = 'UTC'; const BID_NOTIFY = false;\n");

        [$st, $body] = http('GET', "/drops/$a/");
        check("$a page: 200 and its title", $st === 200 && str_contains($body, "<title>$title"), "$st " . substr($body, 0, 160));
        check("$a page: no admin token on the public page", !str_contains($body, $tokVar) && !str_contains($body, $tok));

        [$st, $body] = http('GET', "/drops/$a/api.php?action=catalog");
        $j = json($body);
        check("$a api catalog: 200 JSON with the seed's pieces", $st === 200 && $j !== null && count($j['hat'] ?? []) > 10
              && count($j['item'] ?? []) > 10 && in_array('trucker', array_column($j['hat'], 'slug'), true), "$st " . substr($body, 0, 120));
        [$st, $body] = http('GET', "/drops/$a/api.php?action=history");
        check("$a api history: 200 and an empty list", $st === 200 && (json($body)[$histKey] ?? null) === [], "$st " . substr($body, 0, 120));
        [$st, $body] = http('GET', "/drops/$a/api.php?action=nope");
        check("$a api unknown action: 4xx JSON", $st >= 400 && $st < 500 && json($body) !== null, (string)$st);

        [$st, $body] = http('POST', "/drops/$a/api.php?action=setup_card", json_encode(['token' => str_repeat('0', 32)]));
        check("$a api setup_card for a stranger: 403", $st === 403 && json($body) !== null, "$st " . substr($body, 0, 120));
        $pdo->prepare("INSERT INTO $sale (code, title, status) VALUES (?, 'A test sale', ?)")->execute(['T' . strtoupper($a), $live]);
        $saleId = (int)$pdo->lastInsertId();
        $buyerTok = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO $bt ($fk, token, email, display_name) VALUES (?, ?, 'buyer@example.com', 'Buyer')")
            ->execute([$saleId, $buyerTok]);
        [$st, $body] = http('POST', "/drops/$a/api.php?action=setup_card", json_encode(['token' => $buyerTok]));
        $j = json($body);
        check("$a api setup_card: 501 \"not part of this release\"", $st === 501 && $j !== null
              && str_contains((string)($j['error'] ?? ''), 'not part of this release'), "$st " . substr($body, 0, 160));

        foreach ($adminActions as $act) {
            [$st, $body] = http('POST', "/drops/$a/api.php?action=$act", '{}');
            check("$a api $act without the admin token: 403", $st === 403 && json($body) !== null, "$st " . substr($body, 0, 100));
        }
        [$st] = http('POST', "/drops/$a/api.php?action={$adminActions[0]}", '{}', ['X-Admin-Token: ' . bin2hex(random_bytes(24))]);
        check("$a api {$adminActions[0]} with a wrong token: 403", $st === 403, (string)$st);

        [$st, $body, $h] = http('GET', "/drops/$a/admin.php");
        check("$a admin.php without credentials: 401, no token in the body", $st === 401 && isset($h['www-authenticate'])
              && !str_contains($body, $tok), (string)$st);
        [$st, $body] = http('GET', "/drops/$a/admin.php", null, ['Authorization: Basic ' . base64_encode('op:wrong-password')]);
        check("$a admin.php with the wrong password: 401", $st === 401 && !str_contains($body, $tok), (string)$st);
        [$st, $body, $h] = http('GET', "/drops/$a/admin.php", null, ['Authorization: Basic ' . base64_encode('op:right-password')]);
        check("$a admin.php with the right login: 200 and the drawer", $st === 200 && str_contains($body, "window.$tokVar"), (string)$st);
        check("$a admin.php is sent no-store and noindex", str_contains($h['cache-control'] ?? '', 'no-store')
              && str_contains($h['x-robots-tag'] ?? '', 'noindex'));

        $good = (string)file_get_contents($cfg);
        file_put_contents($cfg, preg_replace("/const ADMIN_TOKEN = '[0-9a-f]+'/", "const ADMIN_TOKEN = ''", $good));
        [$st, $body] = http('POST', "/drops/$a/api.php?action={$adminActions[0]}", '{}', ['X-Admin-Token: ']);
        check("$a: an empty ADMIN_TOKEN never opens the admin API (503)", $st === 503, "$st " . substr($body, 0, 100));
        file_put_contents($cfg, $good);
    }
    $pdo = null;

    /* -------------------------------------------------- the .hidden switch */
    touch($tmp . '/public/drops/chicken/.hidden');
    [$st] = http('GET', '/drops/chicken/');
    check('chicken with an empty .hidden file: the public page is a 404', $st === 404, (string)$st);
    [$st, $body] = http('GET', '/drops/chicken/admin.php', null, ['Authorization: Basic ' . base64_encode('op:right-password')]);
    check('chicken with .hidden: admin.php still shows the page', $st === 200 && str_contains($body, 'window.DRP_ADMIN_TOKEN'), (string)$st);
    unlink($tmp . '/public/drops/chicken/.hidden');
    [$st] = http('GET', '/drops/chicken/');
    check('chicken without .hidden: open again', $st === 200, (string)$st);

    /* ------------------------------------------------------------ the board */
    [$st, $body] = http('GET', '/drops/raffle/index.php');
    check('index.php: 200', $st === 200, (string)$st);
    check('index.php: the title', str_contains($body, '<title>Ticket Wall'));
    check('index.php: the wall, the builder and the stand-in nav are on the page',
          str_contains($body, 'id="wall"') && str_contains($body, 'id="preview"') && str_contains($body, 'class="pw-nav"'));
    check('index.php: no admin drawer on the public page', !str_contains($body, 'id="drawer"') && !str_contains($body, 'SB_ADMIN_TOKEN'));
    check('index.php: the pay step says checkout is not part of this release', str_contains($body, 'not part of this release'));
    foreach (['/drops/raffle/app.js', '/drops/raffle/styles.css', '/drops/shared/figures.js', '/drops/shared/escape.js', '/drops/shared/drops.css'] as $f) {
        [$st] = http('GET', $f);
        check("$f: 200", $st === 200, (string)$st);
    }

    /* -------------------------------------------------------------- the API */
    [$st, $body, $h] = http('GET', '/drops/raffle/api.php?action=catalog');
    $j = json($body);
    check('api catalog: 200 JSON', $st === 200 && $j !== null && str_starts_with($h['content-type'] ?? '', 'application/json'), "$st " . substr($body, 0, 120));
    check('api catalog: hat, build, shoe and item lists from the seed',
          $j !== null && count($j['hat'] ?? []) > 10 && count($j['build'] ?? []) > 5 && count($j['shoe'] ?? []) > 5 && count($j['item'] ?? []) > 10);
    check('api catalog: retired caps are not offered',
          $j !== null && !in_array('marigold', array_column($j['hat'] ?? [], 'id'), true) && in_array('trucker', array_column($j['hat'] ?? [], 'id'), true));
    [$st, $body] = http('GET', '/drops/raffle/api.php?action=history');
    check('api history: 200 and an empty JSON list', $st === 200 && json_decode($body, true) === [], "$st $body");
    [$st, $body] = http('GET', '/drops/raffle/api.php?action=nope');
    check('api unknown action: 404 JSON', $st === 404 && json($body) !== null, (string)$st);

    $cart = bin2hex(random_bytes(16));
    [$st, $body] = http('POST', '/drops/raffle/api.php?action=checkout', json_encode(['cart' => $cart]));
    $j = json($body);
    check('api checkout: 501 "not part of this release"', $st === 501 && $j !== null
          && str_contains((string)($j['error'] ?? ''), 'not part of this release'), "$st $body");

    foreach (['new_game', 'selfcheck', 'to_ship', 'mark_shipped', 'admin_holds', 'admin_release', 'archive_game', 'set_prize',
              'set_draw_early', 'upload_sticker', 'delete_sticker', 'upload_prize', 'delete_prize_photo',
              'upload_prize_video', 'delete_prize_video', 'pool_editor', 'set_pool'] as $a) {
        [$st, $body] = http('POST', "/drops/raffle/api.php?action=$a", '{}');
        check("api $a without the admin token: 403 JSON", $st === 403 && json($body) !== null, "$st " . substr($body, 0, 100));
    }
    [$st] = http('POST', '/drops/raffle/api.php?action=new_game', '{}', ['X-Admin-Token: ' . bin2hex(random_bytes(24))]);
    check('api new_game with a wrong token: 403', $st === 403, (string)$st);
    [$st, $body] = http('POST', '/drops/raffle/api.php?action=to_ship', '{}', ['X-Admin-Token: ' . $token]);
    check('api to_ship with the token: 501 (packing list is not part of this release)', $st === 501, "$st $body");

    /* ------------------------------------------------------------ admin.php */
    [$st, $body, $h] = http('GET', '/drops/raffle/admin.php');
    check('admin.php without credentials: 401 with a Basic challenge', $st === 401 && isset($h['www-authenticate']), (string)$st);
    check('admin.php without credentials: no drawer, no token in the body', !str_contains($body, 'id="drawer"') && !str_contains($body, $token));
    [$st, $body] = http('GET', '/drops/raffle/admin.php', null, ['Authorization: Basic ' . base64_encode('op:wrong-password')]);
    check('admin.php with the wrong password: 401', $st === 401 && !str_contains($body, 'id="drawer"'), (string)$st);
    [$st, $body] = http('GET', '/drops/raffle/admin.php', null, ['Authorization: Basic ' . base64_encode('op:right-password')]);
    check('admin.php with the right login: 200 and the drawer', $st === 200 && str_contains($body, 'id="drawer"')
          && str_contains($body, 'window.SB_ADMIN_TOKEN'), (string)$st);
    [$st, , $h] = http('GET', '/drops/raffle/admin.php', null, ['Authorization: Basic ' . base64_encode('op:right-password')]);
    check('admin.php is sent no-store and noindex', str_contains($h['cache-control'] ?? '', 'no-store') && str_contains($h['x-robots-tag'] ?? '', 'noindex'));

    /* ----------------------------------------------- an unconfigured token */
    file_put_contents($app . '/config.php', preg_replace("/const ADMIN_TOKEN = '[0-9a-f]+'/", "const ADMIN_TOKEN = ''", (string)file_get_contents($app . '/config.php')));
    [$st, $body] = http('POST', '/drops/raffle/api.php?action=new_game', '{}', ['X-Admin-Token: ']);
    check('an empty ADMIN_TOKEN never opens the admin API (503, not 200)', $st === 503, "$st $body");
} finally {
    proc_terminate($proc);
    proc_close($proc);
    rmTree($tmp);
}

echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
