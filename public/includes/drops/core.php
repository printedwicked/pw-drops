<?php
/**
 * /includes/drops/core.php — the plumbing every /drops app shares.
 * ================================================================
 *
 * The wall and the room grew up separately and ended up with two copies of the
 * same fifteen functions, which then drifted. Three more apps would have made
 * five copies. This is the one copy.
 *
 * WHAT BELONGS HERE: anything whose behaviour should be identical in every
 * drop — the PDO handle, the JSON in/out shims, the payment seam, the catalog
 * reader, the money and clock formatters, the upload guards, mail.
 *
 * WHAT DOES NOT: anything that knows what a lot, a game, a bid or a ticket is.
 * That stays in the app's own api.php. The moment this file grows an `if the
 * app is the auction` it has stopped being shared code.
 *
 * HOW AN APP USES IT
 *   require __DIR__ . '/config.php';                        // credentials
 *   define('DROP_KEY',   'auction');                        // log tag
 *   define('DROP_AUDIT', 'auc_audit');                      // audit table
 *   define('DROP_AUDIT_FK', 'lot_id');                      // its owner column
 *   require $_SERVER['DOCUMENT_ROOT'] . '/includes/drops/core.php';
 *
 * The config constants this file reads are the ones every app already defines
 * under the same names: DB_DSN, DB_USER, DB_PASS, ADMIN_TOKEN,
 * FROM_EMAIL, ADMIN_EMAIL, SITE_URL, and optionally LOCAL_TZ.
 *
 * This directory is `Require all denied` in /includes/.htaccess, which costs
 * nothing because `require` reads off the filesystem where .htaccess has no say.
 */

if (defined('DROPS_CORE')) return;          // two requires, one definition
define('DROPS_CORE', '1.0');

/* ---------------------------------------------------------- app identity --- */

/**
 * Each app names itself. Defaults exist so a half-wired app fails in its own
 * log rather than by fatal-erroring on an undefined constant, but every real
 * app should define all four.
 */
if (!defined('DROP_KEY'))       define('DROP_KEY', 'drops');
if (!defined('DROP_AUDIT'))     define('DROP_AUDIT', '');          // '' = no audit trail
if (!defined('DROP_AUDIT_FK'))  define('DROP_AUDIT_FK', 'ref_id');
/** Auction stores the IP as text, the raffle as inet_pton bytes. Keep each. */
if (!defined('DROP_AUDIT_IP_PACKED')) define('DROP_AUDIT_IP_PACKED', false);
/**
 * The auction validates a submitted slug against every catalog row including
 * retired ones; the raffle excludes retired. That difference is deliberate —
 * see catalogSlugs() — so it is a setting, not something to normalise away.
 */
if (!defined('DROP_SLUGS_WITH_RETIRED')) define('DROP_SLUGS_WITH_RETIRED', true);
/** The key the figure catalog uses for a piece: the auction's JS reads `slug`,
 *  the raffle's reads `id`. Both are the same string. */
if (!defined('DROP_CATALOG_KEY')) define('DROP_CATALOG_KEY', 'slug');

/**
 * Everything is stored and compared in UTC; LOCAL_TZ is applied once, on the
 * way out, by sayTime(). MySQL's named-zone tables are frequently not loaded
 * on shared hosting and a zone name fails there silently, so the
 * offset is set numerically in db() instead.
 */
date_default_timezone_set('UTC');

/* ------------------------------------------------------------------ db --- */

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        if (str_starts_with((string)DB_DSN, 'mysql:')) $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

/* ---------------------------------------------------------------- i/o --- */

function body(): array {
    $raw = file_get_contents('php://input');
    return json_decode($raw ?: '[]', true) ?: [];
}

function fail(string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function requireAdmin(): void {
    $sent = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if (!defined('ADMIN_TOKEN') || strlen((string)ADMIN_TOKEN) < 32) {
        fail('ADMIN_TOKEN is not configured: set 32 or more characters in config.php.', 503);
    }
    if (!hash_equals((string)ADMIN_TOKEN, $sent)) fail('Admin token missing or wrong.', 403);
}

/**
 * An audit row that cannot be written must never take down the thing it was
 * auditing. The auction always understood this; the raffle used to let a
 * failed INSERT here abort a draw. Both are wrapped now.
 */
function audit(?int $refId, string $action, array $detail = []): void {
    if (DROP_AUDIT === '') return;
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $val = DROP_AUDIT_IP_PACKED ? ($ip ? @inet_pton($ip) : null) : $ip;
        db()->prepare('INSERT INTO ' . DROP_AUDIT
                       . ' (' . DROP_AUDIT_FK . ', action, detail, ip) VALUES (?,?,?,?)')
            ->execute([$refId, $action, json_encode($detail), $val]);
    } catch (Throwable $e) {
        error_log('[' . DROP_KEY . '] audit: ' . $e->getMessage());
    }
}

/* -------------------------------------------------------------- money --- */

/** Cents → "$45" / "$45.50". The ONLY place a decimal point is allowed. */
function money(int $cents): string {
    $s = number_format($cents / 100, 2, '.', ',');
    return '$' . (str_ends_with($s, '.00') ? substr($s, 0, -3) : $s);
}

/**
 * A dollars figure from the browser → integer cents.
 *
 * round() and not (int) — (int)(0.29 * 100) is 28, because 0.29 has no exact
 * binary representation and the cast truncates the 28.999999999999996 that
 * comes out. A bid one cent low is a bid that loses, and nobody would ever
 * find out why.
 */
function toCents($dollars): int {
    if (!is_numeric($dollars)) fail('That is not an amount.');
    $c = (int)round(((float)$dollars) * 100);
    if ($c < 0) fail('That is not an amount.');
    return $c;
}

/* -------------------------------------------------------------- clock --- */

/**
 * A UTC SQL datetime rendered for a human, in LOCAL_TZ.
 *
 * Six keys, not three: the auction's JS reads iso/epoch/human and the raffle's
 * reads ts/label/long. Emitting the union is what let one function replace two
 * without touching either front end.
 */
function sayTime(?string $sqlTime): ?array {
    if (!$sqlTime) return null;
    try {
        $utc   = new DateTimeImmutable($sqlTime, new DateTimeZone('UTC'));
        $local = $utc->setTimezone(new DateTimeZone(defined('LOCAL_TZ') ? LOCAL_TZ : 'UTC'));
    } catch (Throwable $e) {
        return null;
    }
    return [
        'iso'   => $utc->format('c'),
        'epoch' => $utc->getTimestamp(),
        'ts'    => $utc->getTimestamp(),
        'human' => $local->format('D j M, g:ia T'),
        'label' => $local->format('g:i A T'),
        'long'  => $local->format('l j F, g:i A T'),
    ];
}

/**
 * "2d 3h left", "5h 48m left", "44s left".
 *
 * A closing TIME answers "when"; a duration answers the question somebody
 * reading a notice on a phone is actually asking, which is whether they have
 * to look now. Both go in the notice, because either one alone is the wrong
 * one half the time.
 */
function sayLeft(int $seconds): string {
    if ($seconds <= 0) return 'closing now';
    $d = intdiv($seconds, 86400);
    $h = intdiv($seconds % 86400, 3600);
    $m = intdiv($seconds % 3600, 60);
    if ($d) return $d . 'd ' . $h . 'h left';
    if ($h) return $h . 'h ' . $m . 'm left';
    if ($m) return $m . 'm left';
    return $seconds . 's left';
}

/* ------------------------------------------------------------ payments --- */

/**
 * The payment seam. NOT PART OF THIS RELEASE.
 *
 * Every app reaches its payment provider through payApi() and nothing else:
 * saving a card (setup_card), charging a winner off-session, a retry, a
 * recovery link. This release ships no provider, so payApi() throws
 * PayNotInRelease and each app's router answers 501. With $soft it returns the
 * error array instead, which the callers that want a soft failure already read.
 * To take money, implement these two functions against your provider (README,
 * "Taking money") and add a webhook that records what the provider confirms.
 */
class PayNotInRelease extends RuntimeException {}

function payMode(): string { return 'none'; }

function payApi(string $path, array $params = [], string $method = 'POST', bool $soft = false,
                ?string $idempotencyKey = null): array {
    $msg = 'Payments are not part of this release (see README, "Taking money").';
    if ($soft) return ['__error' => ['message' => $msg, 'code' => 'not_in_release']];
    throw new PayNotInRelease($msg);
}

/* ------------------------------------------------------------ catalog --- */

/**
 * Figure parts come from the shared `catalog` table, not a hard-coded list, so
 * the variety can grow without touching any app. figures.js still needs a
 * matching renderer for each slug — that pairing is the one manual step.
 *
 * Every drop reads the SAME catalog, which is the whole reason a new app gets
 * 134 pieces and 32 ready-made characters on its first day.
 *
 * Retired rows: DROP_SLUGS_WITH_RETIRED keeps them in the list this function
 * returns. That list is used for validation, and dropping a retired slug from
 * it means anyone still wearing that piece gets silently reset to the fallback
 * the next time they save. The auction keeps them for exactly that reason. The
 * raffle excludes them and always has.
 */
function catalogSlugs(string $kind): array {
    static $cache = [];
    if (!isset($cache[$kind])) {
        $sql = DROP_SLUGS_WITH_RETIRED
            ? 'SELECT slug FROM catalog WHERE kind = ? ORDER BY sort_order, id'
            : 'SELECT slug FROM catalog WHERE kind = ? AND retired = 0 ORDER BY sort_order, id';
        $st = db()->prepare($sql);
        $st->execute([$kind]);
        $cache[$kind] = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    return $cache[$kind];
}

/**
 * The pieces ONE round offers, from its own options table. No rows recorded for
 * a kind = everything unrestricted, which is what makes the options table
 * opt-in: an admin who never opens that panel still gets a working picker.
 */
function poolFor(string $optionsTable, string $fkColumn, int $refId, string $kind): array {
    $st = db()->prepare('SELECT c.slug FROM ' . $optionsTable . ' o
                         JOIN catalog c ON c.id = o.catalog_id
                         WHERE o.' . $fkColumn . ' = ? AND c.kind = ? AND c.retired = 0
                         ORDER BY c.sort_order, c.id');
    $st->execute([$refId, $kind]);
    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($rows) return $rows;

    $st = db()->prepare('SELECT slug FROM catalog WHERE kind = ? AND retired = 0 AND restricted = 0
                         ORDER BY sort_order, id');
    $st->execute([$kind]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** The whole picker, grouped by kind, for the front end to render. */
function catalogAll(): array {
    $key  = DROP_CATALOG_KEY;                   // 'slug' or 'id' — same string
    $rows = db()->query('SELECT kind, slug, label, grouping, tagline, restricted
                         FROM catalog WHERE retired = 0 ORDER BY kind, sort_order, id')->fetchAll();
    $out = ['hat' => [], 'build' => [], 'shoe' => [], 'item' => []];
    foreach ($rows as $r) {
        if (!isset($out[$r['kind']])) continue;
        $out[$r['kind']][] = [
            $key         => $r['slug'],
            'label'      => $r['label'],
            'group'      => $r['grouping'],
            'tagline'    => $r['tagline'],
            'restricted' => (bool)$r['restricted'],
        ];
    }
    return $out;
}

/** Whatever the browser sent, coerced to something the catalog actually has. */
function oneOf(array $allowed, $value, string $fallback): string {
    $v = is_string($value) ? $value : '';
    return in_array($v, $allowed, true) ? $v : $fallback;
}

/* ------------------------------------------------------------ uploads --- */

function prettyBytes(int $n): string {
    if ($n >= 1024 * 1024 * 1024) return round($n / 1073741824, 1) . ' GB';
    if ($n >= 1024 * 1024)        return round($n / 1048576, 1) . ' MB';
    if ($n >= 1024)               return round($n / 1024) . ' KB';
    return $n . ' B';
}

/**
 * What the SERVER will actually accept, whatever we ask for.
 *
 * post_max_size is the cruel one: exceed it and PHP discards the entire
 * request body before any of our code runs, so $_FILES is empty and the
 * handler reports a missing file rather than an oversized one. Quoting the
 * real ceiling in the UI is the only way that error ever makes sense.
 */
function uploadCeiling(): int {
    $toBytes = static function (string $v): int {
        $v = trim($v);
        if ($v === '') return 0;
        $unit = strtolower($v[strlen($v) - 1]);
        $n = (int)$v;
        return match ($unit) { 'g' => $n * 1024 * 1024 * 1024,
                               'm' => $n * 1024 * 1024,
                               'k' => $n * 1024,
                               default => $n };
    };
    $vals = array_filter([$toBytes((string)ini_get('upload_max_filesize')),
                          $toBytes((string)ini_get('post_max_size'))]);
    return $vals ? min($vals) : 2 * 1024 * 1024;
}

/** The image types we accept, and the extension each is stored under.
 *  NOT imageTypes() — PHP function names are case-insensitive and GD already
 *  owns imagetypes(). That collision is a fatal error on every host with GD,
 *  which is all of them. */
function dropImageTypes(): array {
    return [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF  => 'gif',
    ];
}

/**
 * One uploaded image onto disk, or null and a reason.
 *
 * The browser's declared MIME type is ignored. getimagesize() reads the actual
 * header, which is the only claim about a file worth believing, and the stored
 * extension comes from that rather than from the name the browser sent.
 */
function storeImage(string $name, string $tmp, int $err, int $size, string $dir, string $stem,
                    int $maxBytes, ?string &$why = null): ?string {
    $types = dropImageTypes();

    if ($err !== UPLOAD_ERR_OK) { $why = $name . ' did not upload'; return null; }
    if ($size > $maxBytes)      { $why = $name . ' is over ' . prettyBytes($maxBytes); return null; }

    $info = @getimagesize($tmp);
    $kind = $info[2] ?? null;
    if (!$kind || !isset($types[$kind])) { $why = $name . ' is not a PNG, JPG, WebP or GIF'; return null; }

    $dest = $dir . '/' . $stem . '.' . $types[$kind];
    $n = 1;
    while (file_exists($dest)) $dest = sprintf('%s/%s-%d.%s', $dir, $stem, ++$n, $types[$kind]);

    if (!@move_uploaded_file($tmp, $dest)) { $why = 'could not save ' . $name; return null; }
    @chmod($dest, 0644);
    return basename($dest);
}

/** "03-crooked-halo.png" → "Crooked Halo". Naming the file names the thing,
 *  which beats a text field nobody would fill in. */
function fileLabel(string $file, string $fallback = 'Untitled'): string {
    $stem = pathinfo($file, PATHINFO_FILENAME);
    $stem = preg_replace('/^\d+[-_]/', '', $stem);
    $stem = trim(str_replace(['-', '_'], ' ', $stem));
    return $stem === '' ? $fallback : mb_convert_case($stem, MB_CASE_TITLE, 'UTF-8');
}

/* --------------------------------------------------------------- mail --- */

/**
 * One outbound message.
 *
 * $replyTo is stripped of CR and LF before it goes near a header. A header
 * value is terminated by a newline, so an address containing one lets the
 * sender append headers of their own — a Bcc, most obviously — and the address
 * here came from a form.
 */
function dropMail(string $to, string $subject, string $message, ?string $replyTo = null): bool {
    $to = trim($to);
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

    $headers = [
        'From: ' . FROM_EMAIL,
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: pwdrops/' . DROP_KEY,
    ];
    if ($replyTo) {
        $clean = trim(str_replace(["\r", "\n"], '', $replyTo));
        if (filter_var($clean, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $clean;
    }
    $subject = trim(str_replace(["\r", "\n"], ' ', $subject));

    $ok = @mail($to, $subject, $message, implode("\r\n", $headers), '-f' . FROM_EMAIL);
    if (!$ok) error_log('[' . DROP_KEY . '] mail to ' . $to . ' failed: ' . $subject);
    return $ok;
}
