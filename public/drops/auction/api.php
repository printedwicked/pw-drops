<?php
/**
 * Auction API
 *
 * Endpoints (all under api.php?action=…):
 *   GET  current    → the live lot, its figure pool, the board, the bid log
 *   GET  catalog    → every available head, build, shoe and item
 *   GET  pulse      → tiny change-signature for polling
 *   GET  history    → finished lots from v_auction_log
 *   GET  photos     → this lot's photographs, read off disk
 *   POST register   → { name, email, hat, build, shoes, item } → { token }
 *                     Returning bidder: add their { token } to restyle or
 *                     rename. Without it the link is EMAILED to them and the
 *                     reply is { recovered: true } and nothing else — an email
 *                     address is not proof of identity. See register().
 *   POST setup_card → { token } → not part of this release: answers 501 (README, "Taking money")
 *   POST me         → { token } → this bidder's own state, including their max
 *   POST bid        → { token, amount }     place a bid / set a proxy ceiling
 *   POST buy_now    → { token }             take it at the buy-it-now price
 *   POST notify     → re-send the notices for the last finished lot  (admin)
 *
 *   Every accepted bid also emails ADMIN_EMAIL, unless config.php sets
 *   BID_NOTIFY = false. Reply-To on that one is the bidder.
 *
 *   POST new_lot      → open a lot                                   (admin)
 *   POST update_lot   → change the settings of the live lot          (admin)
 *   POST close_lot    → drop the hammer early                        (admin)
 *   POST cancel_lot   → pull it; nobody is charged                   (admin)
 *   POST bar_bidder   → { bidder_id, barred }                        (admin)
 *   POST retry_charge → charge the winner again after a failure      (admin)
 *   POST upload_photo → multipart "photos[]", up to LOT_PHOTO_MAX     (admin)
 *   POST delete_photo → { id }                                       (admin)
 *   POST upload_lot_video → multipart "video", one MP4, replaces any  (admin)
 *   POST delete_lot_video →                                          (admin)
 *   GET  admin_state  → the drawer's whole view, secrets included    (admin)
 *   GET  selfcheck    → everything that must be true before money moves
 *
 * Admin calls need:  X-Admin-Token: <ADMIN_TOKEN>
 *
 * ---------------------------------------------------------------------------
 * THE ONE RULE THIS FILE EXISTS TO ENFORCE
 *
 * A bid is a promise to pay, and it is only worth taking from someone who has
 * already handed over a card. So: no bid is accepted from a bidder whose
 * payment_method is NULL, and the winner is charged off-session the moment the
 * hammer falls. There is no "please pay within 3 days" state, no second-chance
 * offer, and no unpaid-item saga — those exist on eBay because eBay cannot
 * hold a card, and this can.
 *
 * The cost of that choice is the off-session charge failing anyway (3-D
 * Secure, a decline, a card expired since the lot opened). settle() handles it
 * by minting a hosted payment link and emailing it, which is the only recovery
 * path there is. In this release payApi() answers 501, so no card is ever on
 * file and no bid is accepted until a provider is wired in (README, "Taking money").
 * ---------------------------------------------------------------------------
 */

declare(strict_types=1);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit(json_encode(['error' => 'config.php is missing. Copy config.sample.php to config.php and fill it in.']));
}
require_once __DIR__ . '/config.php';

/* ---- SHARED CORE ---------------------------------------------------------
 * db(), body(), fail(), audit(), money(), the payment seam, the catalog reader,
 * the clock formatters, the upload guards and mail all live in
 * /includes/drops/core.php — ONE copy for every app under /drops/. They used
 * to be copied into each app's api.php, and the copies had already drifted:
 * two different audit() bodies, two sayTime() shapes, two payApi() signatures.
 *
 * An app names itself before the require so the shared writers know which
 * tables belong to it. __DIR__-relative and not DOCUMENT_ROOT: this file is
 * also usable from a payment webhook of your own, or the CLI, where
 * DOCUMENT_ROOT is not set.
 */
define('DROP_KEY',               'auction');
define('DROP_AUDIT',             'auc_audit');
define('DROP_AUDIT_FK',          'lot_id');
define('DROP_AUDIT_IP_PACKED',   false);       // auction stores the IP as text
define('DROP_SLUGS_WITH_RETIRED', true);       // validate against retired too
define('DROP_CATALOG_KEY',       'slug');      // this app's JS reads `slug`
require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/pool.php';
require_once __DIR__ . '/../../includes/drops/cardless.php';

// A payment webhook of your own may require this file, so the router at the
// bottom only runs when api.php is the page actually being requested.
$auction_is_endpoint = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($auction_is_endpoint) header('Content-Type: application/json');

/* ---- ONE CLOCK -----------------------------------------------------------
 * Everything is stored and compared in UTC, in both PHP and MySQL, and the
 * conversion to a human timezone happens once at the very edge in sayTime().
 *
 * This is not a stylistic preference. Ticket Wall shipped with PHP on one
 * timezone and MySQL on whatever the host handed its session, and the two
 * disagreed by exactly one offset: a countdown scheduled an hour out arrived
 * at the browser reading five hours PAST, so it opened at 0:00 — while MySQL,
 * comparing its own NOW() against its own value, correctly saw the future and
 * never fired. Both halves behaved perfectly and the feature did not work.
 *
 * An auction is that failure with money attached: a lot that closes at the
 * wrong instant either robs the last bidder of their answer or runs for five
 * extra hours. Pin both, and pin them to a numeric offset rather than a zone
 * name — MySQL's named-zone tables are frequently not loaded on shared hosting
 * and a zone name fails there silently.
 */
date_default_timezone_set('UTC');

/* --------------------------------------------------------------- money --- *//* --------------------------------------------------------------- clock --- *//* ------------------------------------------------------------- catalog --- *//** The items THIS lot offers. No rows recorded = everything unrestricted. */
function lotPool(int $lotId, string $kind): array {
    return poolFor('auc_lot_options', 'lot_id', $lotId, $kind);
}

/* ------------------------------------------------------------------ lots -- */

/**
 * and in newLot(). Now every request may name its lot — ?lot=AU0001 in the
 * query string, or "lot" in the JSON body or a multipart form — and everything
 * that used to mean "the lot" means "the lot this request is about".
 *
 * A request that names no lot gets what it always got: the newest live lot, or
 * failing that the last one to finish. So every link and bookmark from before
 * still lands somewhere sensible, and a single running lot behaves exactly as
 * it did.
 *
 * Bids, buy-it-now and card setup never used this: they follow the bidder
 * token, and a token belongs to exactly one lot.
 */
function requestedLotCode(): ?string {
    static $code = false;
    if ($code !== false) return $code;
    $c = $_GET['lot'] ?? $_POST['lot'] ?? null;
    if ($c === null && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $c = body()['lot'] ?? null;
    }
    $c = is_string($c) ? strtoupper(trim($c)) : '';
    return $code = (preg_match('/^AU\d{4,8}$/', $c) ? $c : null);
}

function currentLotRow(): ?array {
    $code = requestedLotCode();
    if ($code !== null) {
        $st = db()->prepare("SELECT * FROM auc_lots WHERE code = ? AND status IN ('live','ended','settled')");
        $st->execute([$code]);
        return $st->fetch() ?: null;
    }
    $r = db()->query("SELECT * FROM auc_lots
                      WHERE status IN ('live','ended','settled')
                      ORDER BY (status = 'live') DESC, created_at DESC LIMIT 1")->fetch();
    return $r ?: null;
}

/** This lot's own page. Every email and the payment provider return URL goes here now, so a
    link never lands on a different lot than the one it was about. */
function lotUrl(?array $lot, string $extra = ''): string {
    $q = $lot && !empty($lot['code']) ? '?lot=' . rawurlencode((string)$lot['code']) : '';
    if ($extra !== '') $q .= ($q === '' ? '?' : '&') . $extra;
    return SITE_URL . $q;
}

/**
 * Every lot that is running, soonest to close first, plus the last few to
 * finish — the switcher on the page and the drawer's lot list. Public: it
 * shows nothing the lot pages do not already show.
 */
function lotsList(): array {
    $out = [];
    $rows = db()->query("SELECT id, code, title, status, ends_at, current_cents, open_bid_cents
                         FROM auc_lots WHERE status = 'live' ORDER BY ends_at IS NULL, ends_at, id")->fetchAll();
    $done = db()->query("SELECT id, code, title, status, ends_at, current_cents, open_bid_cents
                         FROM auc_lots WHERE status IN ('ended','settled')
                         ORDER BY COALESCE(ended_at, ends_at) DESC LIMIT 4")->fetchAll();
    foreach (array_merge($rows, $done) as $r) {
        $n = db()->prepare('SELECT COUNT(*) FROM auc_bids WHERE lot_id = ?');
        $n->execute([(int)$r['id']]);
        $out[] = [
            'code'   => $r['code'],
            'title'  => $r['title'],
            'status' => $r['status'],
            'ends'   => sayTime($r['ends_at']),
            'price'  => (int)$r['current_cents'] ?: (int)$r['open_bid_cents'],
            'bids'   => (int)$n->fetchColumn(),
        ];
    }
    return $out;
}

function lotById(int $id): ?array {
    $st = db()->prepare('SELECT * FROM auc_lots WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function lotCode(): string {
    $n = (int)db()->query('SELECT COUNT(*) FROM auc_lots')->fetchColumn();
    do {
        $n++;
        $code = sprintf('AU%04d', $n);
        $st = db()->prepare('SELECT 1 FROM auc_lots WHERE code = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}

/* --------------------------------------------------------- photographs --- *//**
 * lot/<CODE>/ , created on demand, with an .htaccess that stops the folder
 * executing anything.
 *
 * The php_flag lines MUST stay wrapped in IfModule. php_flag is a mod_php
 * directive and the host runs PHP as FastCGI: unguarded, Apache rejects the file
 * and returns 500 for EVERY request under the folder — images included. That
 * exact mistake broke all sticker and prize display on Ticket Wall until it
 * actually does the work and needs no particular SAPI.
 */
function photoDir(string $code, bool $create = false): ?string {
    if (!preg_match('/^[A-Za-z0-9_-]{2,24}$/', $code)) return null;
    $dir = __DIR__ . '/lot/' . $code;
    if (!is_dir($dir)) {
        if (!$create) return $dir;
        @mkdir($dir, 0755, true);
    }
    $guard = __DIR__ . '/lot/.htaccess';
    if ($create && !file_exists($guard)) {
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

/* One clip per lot, 64 MB nominal. Kept here rather than in config.php so an
   un-updated config.php needs no edit for this to work — the real ceiling is
   whatever PHP will actually accept, which uploadCeiling() reads below. */
const LOT_VIDEO_BYTES = 64 * 1024 * 1024;

function lotVideoLimit(): int {
    return min(LOT_VIDEO_BYTES, uploadCeiling());
}

/**
 * The lot's clip, if there is one. Always video.mp4, so there is one path and
 * uploading again replaces rather than accumulates.
 *
 * The poster is the first photograph. Without one, a phone either draws black
 * or pulls the opening frames down purely to render a thumbnail — megabytes
 * spent on a still, on page load, for every visitor.
 */
function lotVideo(?string $code): ?array {
    if (!$code) return null;
    $dir = photoDir($code);
    if (!$dir || !is_dir($dir)) return null;
    $f = $dir . '/video.mp4';
    if (!is_file($f)) return null;
    $shots = photoList($code);
    return [
        'url'    => 'lot/' . rawurlencode($code) . '/video.mp4?v=' . (int)@filemtime($f),
        'poster' => $shots ? $shots[0]['url'] : null,
        'bytes'  => (int)@filesize($f),
    ];
}

function uploadLotVideo(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot) fail('No lot to attach a clip to.');
    $dir = photoDir($lot['code'], true);
    if (!$dir || !is_dir($dir)) fail('Could not create the lot folder.');

    $f = $_FILES['video'] ?? null;
    if (!$f || !isset($f['name'])) {
        /* The silent-discard case described on uploadCeiling(). CONTENT_LENGTH
           survives it, so the size that was actually attempted can still be
           reported instead of "no file arrived", which would be a lie. */
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > uploadCeiling()) {
            fail('That clip is bigger than this server accepts in one request ('
                 . prettyBytes(uploadCeiling()) . '). Nothing was saved.');
        }
        fail('No file arrived. Try again.');
    }
    $name = is_array($f['name'])     ? (string)$f['name'][0]     : (string)$f['name'];
    $tmp  = is_array($f['tmp_name']) ? (string)$f['tmp_name'][0] : (string)$f['tmp_name'];
    $err  = (int)(is_array($f['error']) ? $f['error'][0] : $f['error']);
    $size = (int)(is_array($f['size'])  ? $f['size'][0]  : $f['size']);

    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        fail('That clip is over the server limit of ' . prettyBytes(uploadCeiling()) . '.');
    }
    if ($err !== UPLOAD_ERR_OK) fail('The clip did not upload. Try again.');
    if ($size > lotVideoLimit()) {
        fail('That clip is ' . prettyBytes($size) . '. The limit here is ' . prettyBytes(lotVideoLimit()) . '.');
    }
    if (!is_uploaded_file($tmp)) fail('That upload did not come through the form.');

    /* What the bytes ARE, not what the filename claims — the same rule the
       photographs go through with getimagesize(). A .mp4 that is really a
       script stops here. */
    $mime = null;
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $mime = $fi->file($tmp) ?: null;
    }
    if ($mime !== null && !in_array($mime, ['video/mp4', 'video/quicktime', 'application/octet-stream'], true)) {
        fail('That is a ' . $mime . '. MP4 is the one every phone plays without a fallback.');
    }

    $dest = $dir . '/video.mp4';
    @unlink($dest);
    if (!@move_uploaded_file($tmp, $dest)) fail('The clip could not be saved. Check permissions on /lot.');
    @chmod($dest, 0644);

    audit((int)$lot['id'], 'lot.video', ['name' => $name, 'bytes' => $size]);
    return ['video' => lotVideo($lot['code']), 'photos' => photoList($lot['code'])];
}

function deleteLotVideo(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot) fail('No lot.');
    $dir = photoDir($lot['code']);
    if ($dir && is_file($dir . '/video.mp4')) {
        @unlink($dir . '/video.mp4');
        audit((int)$lot['id'], 'lot.video.deleted', ['code' => $lot['code']]);
    }
    return ['video' => null, 'photos' => photoList($lot['code'])];
}

function photoLabel(string $file): string {
    $stem = pathinfo($file, PATHINFO_FILENAME);
    $stem = preg_replace('/^\d+[-_]/', '', $stem);
    $stem = trim(str_replace(['-', '_'], ' ', $stem));
    return $stem === '' ? 'Lot photograph' : mb_convert_case($stem, MB_CASE_TITLE, 'UTF-8');
}

function photoList(?string $code): array {
    if (!$code) return [];
    $dir = photoDir($code);
    if (!$dir || !is_dir($dir)) return [];
    $files = glob($dir . '/*.{png,jpg,jpeg,webp,gif}', GLOB_BRACE) ?: [];
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    $out = [];
    foreach (array_slice($files, 0, LOT_PHOTO_MAX) as $f) {
        $base = basename($f);
        $out[] = [
            'id'   => $base,
            'name' => photoLabel($base),
            'url'  => 'lot/' . rawurlencode($code) . '/' . rawurlencode($base) . '?v=' . (int)@filemtime($f),
        ];
    }
    return $out;
}

function uploadPhotos(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot) fail('No lot to attach photographs to.');
    $dir = photoDir($lot['code'], true);
    if (!$dir || !is_dir($dir)) fail('Could not create the lot folder.');

    $have = count(photoList($lot['code']));
    $room = LOT_PHOTO_MAX - $have;
    if ($room <= 0) fail('That lot already has ' . LOT_PHOTO_MAX . ' photographs.');

    $files = $_FILES['photos'] ?? null;
    if (!$files || !is_array($files['name'] ?? null)) fail('No files arrived.');

    $saved = [];
    $why   = [];
    $types = dropImageTypes();
    for ($i = 0; $i < count($files['name']) && count($saved) < $room; $i++) {
        $name = (string)$files['name'][$i];
        if ($files['error'][$i] !== UPLOAD_ERR_OK) { $why[] = $name . ' did not upload'; continue; }
        if ($files['size'][$i] > LOT_PHOTO_BYTES)  { $why[] = $name . ' is over ' . (int)(LOT_PHOTO_BYTES / 1048576) . ' MB'; continue; }

        // Checked by what the bytes ARE, not by the type the browser claimed,
        // so a .php renamed to .png cannot get through.
        $info = @getimagesize($files['tmp_name'][$i]);
        $kind = $info[2] ?? null;
        if (!$kind || !isset($types[$kind])) { $why[] = $name . ' is not a PNG, JPG, WebP or GIF'; continue; }

        $stem = preg_replace('/[^a-z0-9]+/i', '-', pathinfo($name, PATHINFO_FILENAME));
        $stem = trim(strtolower((string)$stem), '-') ?: 'photo';
        $stem = sprintf('%02d-%s', $have + count($saved) + 1, substr($stem, 0, 40));

        $dest = $dir . '/' . $stem . '.' . $types[$kind];
        $n = 1;
        while (file_exists($dest)) $dest = sprintf('%s/%s-%d.%s', $dir, $stem, ++$n, $types[$kind]);
        if (!@move_uploaded_file($files['tmp_name'][$i], $dest)) { $why[] = 'could not save ' . $name; continue; }
        @chmod($dest, 0644);
        $saved[] = basename($dest);
    }

    audit((int)$lot['id'], 'photo.upload', ['saved' => $saved, 'skipped' => $why]);
    return ['photos' => photoList($lot['code']), 'saved' => count($saved), 'skipped' => $why];
}

function deletePhoto(array $in): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot) fail('No lot.');
    $id = (string)($in['id'] ?? '');
    // basename() and a whitelist: the id comes from the browser, and "id" here
    // is a filename. ../../config.php is a filename too.
    if ($id === '' || $id !== basename($id) || !preg_match('/\.(png|jpe?g|webp|gif)$/i', $id)) fail('No such photograph.');
    $dir = photoDir($lot['code']);
    $path = $dir . '/' . $id;
    if (!$dir || !is_file($path)) fail('No such photograph.');
    @unlink($path);
    audit((int)$lot['id'], 'photo.delete', ['file' => $id]);
    return ['photos' => photoList($lot['code'])];
}

/* ============================================================== CLOSING === */

/**
 * Close any live lot whose clock has run out.
 *
 * Called at the top of every read, which is what makes a cron job unnecessary:
 * the lot ends on the first request that arrives after its end time, and since
 * every open tab is polling, that is within a second or two of the real
 * moment. No browser has to be open for the result to be real, and if none is,
 * the next visitor triggers it.
 */
function sweepClose(): void {
    $ids = db()->query("SELECT id FROM auc_lots WHERE status = 'live' AND ends_at IS NOT NULL AND ends_at <= NOW()")
              ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) doClose((int)$id, 'clock');

    // The day-before "you can't bid yet: no card on file" mail rides the same
    // sweep (see /includes/drops/cardless.php). It must never break a read.
    try {
        cardlessSweep(db(), 'cardlessSendAuction', 'cardlessLinkAuction');
    } catch (Throwable $e) {
        error_log('[auction] cardless reminder sweep failed: ' . get_class($e));
    }
}

/** The bidder's own room link, token and all, the way sendBidderLink() builds it. */
function cardlessLinkAuction(array $r): string {
    return lotUrl(['code' => (string)$r['code']], 't=' . rawurlencode((string)$r['token']));
}

/**
 * Through sendNotice() like every other auction mail, so it lands in
 * auc_notices with the rest. If the role column will not take 'cardless'
 * (an ENUM on a strict server), fall back to 'recover': the mail is the same
 * kind of thing, a bidder's own way back in.
 */
function cardlessSendAuction(array $r, string $subject, string $body): bool {
    try {
        return sendNotice((int)$r['lot_id'], (string)$r['email'], 'cardless', $subject, $body);
    } catch (PDOException $e) {
        return sendNotice((int)$r['lot_id'], (string)$r['email'], 'recover', $subject, $body);
    }
}

/**
 * Drop the hammer.
 *
 * Everything up to the decision runs inside a transaction with the lot row
 * locked, so two simultaneous requests cannot both close it. The CHARGE
 * deliberately runs after the commit: a payment provider call can take seconds, and
 * holding a row lock across a network round trip is how a busy auction
 * deadlocks at the exact moment it matters most.
 */
function doClose(int $lotId, string $why = 'clock'): void {
    $pdo = db();
    $settleFor = null;

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM auc_lots WHERE id = ? FOR UPDATE');
        $st->execute([$lotId]);
        $lot = $st->fetch();
        if (!$lot || $lot['status'] !== 'live') { $pdo->rollBack(); return; }

        $winning = null;
        $sold    = null;
        $status  = 'settled';

        if ($lot['leader_bid_id'] === null) {
            // Nobody bid. Not a failure, just a quiet room.
            $outcome = 'no_bids';
        } elseif ($lot['reserve_cents'] !== null && (int)$lot['current_cents'] < (int)$lot['reserve_cents']) {
            // Bids, but not enough of them. The lot does not sell and NOBODY
            // is charged — the reserve is a promise to the seller, and
            // charging the high bidder anyway would break the promise the
            // other way round.
            $outcome = 'reserve_not_met';
        } else {
            $winning = (int)$lot['leader_bid_id'];
            $sold    = 'bid';
            $status  = 'ended';        // becomes 'settled' when the money lands
            $outcome = 'sold';
        }

        $pdo->prepare('UPDATE auc_lots SET status = ?, ended_at = NOW(), winning_bid_id = ?, sold_via = ?
                       WHERE id = ?')
            ->execute([$status, $winning, $sold, $lotId]);
        $pdo->commit();

        audit($lotId, 'lot.close', ['why' => $why, 'outcome' => $outcome, 'price' => (int)$lot['current_cents']]);
        if ($winning) $settleFor = $lotId;
        else          notifyUnsold($lotId, $outcome);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[auction] doClose: ' . $e->getMessage());
        return;
    }

    if ($settleFor !== null) settle($settleFor);
}

/**
 * Charge the winner, off-session, on the card they registered with.
 *
 * Idempotent by construction: it does nothing unless the lot is 'ended' with
 * no succeeded charge already recorded, and the payment provider is given an idempotency key
 * derived from the winning bid, so a double call cannot become a double
 * charge even if this function is somehow entered twice.
 */
function settle(int $lotId): array {
    $pdo = db();
    $lot = lotById($lotId);
    if (!$lot)                      return ['ok' => false, 'why' => 'no such lot'];
    if ($lot['status'] === 'settled') return ['ok' => true,  'why' => 'already settled'];
    if (!$lot['winning_bid_id'])    return ['ok' => false, 'why' => 'nothing to charge'];

    // b.* already carries bidder_id; do not re-alias br.id onto it.
    $st = $pdo->prepare('SELECT b.*, br.display_name, br.email,
                                br.pay_customer, br.payment_method
                         FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id
                         WHERE b.id = ?');
    $st->execute([(int)$lot['winning_bid_id']]);
    $w = $st->fetch();
    if (!$w) return ['ok' => false, 'why' => 'winning bid missing'];

    $already = $pdo->prepare("SELECT 1 FROM auc_payments
                              WHERE lot_id = ? AND kind = 'charge' AND status = 'succeeded' LIMIT 1");
    $already->execute([$lotId]);
    if ($already->fetchColumn()) {
        $pdo->prepare("UPDATE auc_lots SET status = 'settled' WHERE id = ?")->execute([$lotId]);
        return ['ok' => true, 'why' => 'already paid'];
    }

    $amount = (int)$w['amount_cents'];
    if ($amount <= 0) {
        // A lot that opened at zero and drew a zero bid. Legal, and there is
        // nothing to charge — mark it done rather than sending the payment provider a $0.
        $pdo->prepare("UPDATE auc_lots SET status = 'settled' WHERE id = ?")->execute([$lotId]);
        notifyWinner($lotId, (int)$w['bidder_id'], $amount, null);
        return ['ok' => true, 'why' => 'nothing to charge'];
    }

    if (!$w['pay_customer'] || !$w['payment_method']) {
        // Should be impossible — bidding requires a card — but a row can be
        // edited by hand and a null here would otherwise become a confusing
        // the payment provider error rather than a clear one.
        recordCharge($lotId, (int)$w['bidder_id'], 'nocard:' . $lot['code'], null, $amount, 'failed',
                     'Bidder has no card on file.', null);
        notifyAdmin($lotId, 'Winner has no card on file — charge not attempted.');
        return ['ok' => false, 'why' => 'no card'];
    }

    $pi = payApi('payment_intents', [
        'amount'         => $amount,
        'currency'       => 'usd',
        'customer'       => $w['pay_customer'],
        'payment_method' => $w['payment_method'],
        'off_session'    => 'true',
        'confirm'        => 'true',
        'description'    => sprintf('%s — lot %s', $lot['title'], $lot['code']),
        'metadata'       => ['lot' => $lot['code'], 'bid' => (string)$w['id'], 'app' => 'auction'],
    // Same winning bid → same key → the payment provider returns the SAME PaymentIntent
    // rather than making a second one. This is the actual guard against a
    // double charge; the status check above is only the cheap one.
    ], 'POST', true, 'auc-' . $lot['code'] . '-' . $w['id']);

    if (isset($pi['__error'])) {
        $err  = $pi['__error'];
        $code = (string)($err['code'] ?? '');
        $msg  = (string)($err['message'] ?? 'The card was declined.');

        // The recovery path: a hosted Checkout page for the same amount, which
        // CAN prompt for 3-D Secure because the winner is present at it.
        $url = recoveryLink($lot, (int)$w['bidder_id'], $amount, (string)$w['email']);
        $obj = (string)($err['payment_intent']['id'] ?? ('failed:' . $lot['code'] . '-' . $w['id']));
        recordCharge($lotId, (int)$w['bidder_id'], $obj, $obj, $amount,
                     $code === 'authentication_required' ? 'requires_action' : 'failed', $msg, $url);

        notifyWinner($lotId, (int)$w['bidder_id'], $amount, $url);
        notifyAdmin($lotId, 'Off-session charge failed (' . ($code ?: 'declined') . '): ' . $msg
                          . ' — recovery link sent to ' . $w['email']);
        audit($lotId, 'charge.failed', ['code' => $code, 'amount' => $amount]);
        return ['ok' => false, 'why' => $msg, 'recovery' => $url];
    }

    $ok = ($pi['status'] ?? '') === 'succeeded';
    recordCharge($lotId, (int)$w['bidder_id'], (string)$pi['id'], (string)$pi['id'], $amount,
                 $ok ? 'succeeded' : 'open', null, null);
    if ($ok) {
        $pdo->prepare("UPDATE auc_lots SET status = 'settled' WHERE id = ?")->execute([$lotId]);
        notifyWinner($lotId, (int)$w['bidder_id'], $amount, null);
        notifyUnderbidders($lotId, (int)$w['bidder_id']);
        notifyAdmin($lotId, sprintf('%s sold to %s for %s.', $lot['code'], $w['display_name'], money($amount)));
        audit($lotId, 'charge.ok', ['amount' => $amount, 'pi' => $pi['id']]);
    }
    return ['ok' => $ok, 'status' => $pi['status'] ?? 'unknown'];
}

/** A hosted page the winner can pay on when the off-session charge would not go. */
function recoveryLink(array $lot, int $bidderId, int $amount, string $email): ?string {
    try {
        $s = payApi('checkout/sessions', [
            'mode'                 => 'payment',
            'customer_email'       => $email,
            'success_url'          => lotUrl($lot, 'paid=1'),
            'cancel_url'           => lotUrl($lot, 'paid=0'),
            'line_items'           => [[
                'quantity'   => 1,
                'price_data' => [
                    'currency'     => 'usd',
                    'unit_amount'  => $amount,
                    'product_data' => ['name' => sprintf('%s — lot %s', $lot['title'], $lot['code'])],
                ],
            ]],
            'metadata' => ['lot' => $lot['code'], 'bidder' => (string)$bidderId, 'app' => 'auction', 'recovery' => '1'],
        ]);
        return $s['url'] ?? null;
    } catch (Throwable $e) {
        error_log('[auction] recoveryLink: ' . $e->getMessage());
        return null;
    }
}

function recordCharge(int $lotId, ?int $bidderId, string $object, ?string $intent, int $amount,
                      string $status, ?string $error, ?string $recovery): void {
    db()->prepare('INSERT INTO auc_payments
                     (lot_id, bidder_id, kind, pay_object, payment_intent, amount_cents, status, last_error, recovery_url, paid_at)
                   VALUES (?,?,?,?,?,?,?,?,?,' . ($status === 'succeeded' ? 'NOW()' : 'NULL') . ')
                   ON DUPLICATE KEY UPDATE
                     status = VALUES(status), last_error = VALUES(last_error),
                     recovery_url = VALUES(recovery_url),
                     paid_at = IF(VALUES(status) = \'succeeded\', NOW(), paid_at)')
        ->execute([$lotId, $bidderId, 'charge', $object, $intent, $amount, $status, $error, $recovery]);
}

/* ------------------------------------------------------------- notices --- */

/**
 * $replyTo defaults to ADMIN_EMAIL, which is right for every notice that goes
 * OUT to a bidder. It is wrong for the one that comes IN to the seller: a
 * notice about a bid that replies to the seller's own address is a dead end,
 * and one that replies to the bidder answers the question the seller actually
 * has. Optional, so every existing call is unchanged.
 */
function sendNotice(int $lotId, string $to, string $role, string $subject, string $msg,
                    ?string $replyTo = null): bool {
    if (!$to) return false;
    $pdo = db();
    $pdo->prepare('INSERT INTO auc_notices (lot_id, recipient, role, channel) VALUES (?,?,?,?)')
        ->execute([$lotId, $to, $role, 'email']);
    $id = (int)$pdo->lastInsertId();
    // A header must not carry a newline: a Reply-To built from a database
    // column is untrusted until it has been through this.
    $reply = preg_replace('/[\r\n]+/', ' ', trim((string)($replyTo ?: ADMIN_EMAIL)));
    if (!filter_var($reply, FILTER_VALIDATE_EMAIL)) $reply = ADMIN_EMAIL;
    $ok = @mail($to, $subject, $msg,
                'From: ' . FROM_EMAIL . "\r\nReply-To: " . $reply . "\r\nContent-Type: text/plain; charset=utf-8",
                '-f' . FROM_EMAIL);
    $pdo->prepare('UPDATE auc_notices SET status = ?, sent_at = NOW(), error = ? WHERE id = ?')
        ->execute([$ok ? 'sent' : 'failed', $ok ? null : 'mail() returned false', $id]);
    return (bool)$ok;
}

function notifyOutbid(int $lotId, int $bidderId, int $newPrice): void {
    $lot = lotById($lotId);
    $st = db()->prepare('SELECT display_name, email FROM auc_bidders WHERE id = ?');
    $st->execute([$bidderId]);
    $b = $st->fetch();
    if (!$b || !$lot) return;
    $ends = sayTime($lot['ends_at']);
    sendNotice($lotId, $b['email'], 'outbid',
        sprintf('Outbid on %s', $lot['title']),
        sprintf("%s, you are no longer the high bidder on %s (%s).\n\nStanding at %s.\nCloses %s.\n\n%s\n",
                $b['display_name'], $lot['title'], $lot['code'], money($newPrice),
                $ends['human'] ?? 'soon', lotUrl($lot)));
}

function notifyWinner(int $lotId, int $bidderId, int $amount, ?string $recovery): void {
    $lot = lotById($lotId);
    $st = db()->prepare('SELECT display_name, email, card_brand, card_last4, token FROM auc_bidders WHERE id = ?');
    $st->execute([$bidderId]);
    $b = $st->fetch();
    if (!$b || !$lot) return;
    $shipLine = "\nWhere should it go? Add your shipping address here (only you can see this page):\n"
              . shipLink($lot, (string)$b['token']) . "\n";

    if ($recovery) {
        $msg = sprintf("%s, you won %s (%s) at %s.\n\n"
                     . "Your card would not go through on its own — that usually means your bank wants to\n"
                     . "see you approve it in person. Finish here:\n\n%s\n\n"
                     . "The lot is yours; this is only the payment step.\n" . $shipLine,
                       $b['display_name'], $lot['title'], $lot['code'], money($amount), $recovery);
        $subject = sprintf('You won %s — one more step to pay', $lot['title']);
    } else {
        $card = $b['card_brand'] ? sprintf(' (%s ••%s)', $b['card_brand'], $b['card_last4']) : '';
        $msg = sprintf("%s, you won %s (%s) at %s.\n\nYour card%s has been charged.\n"
                     . $shipLine . "\n%s\n",
                       $b['display_name'], $lot['title'], $lot['code'], money($amount), $card, lotUrl($lot));
        $subject = sprintf('You won %s at %s', $lot['title'], money($amount));
    }
    sendNotice($lotId, $b['email'], 'winner', $subject, $msg);
}

function notifyUnderbidders(int $lotId, int $winnerId): void {
    $lot = lotById($lotId);
    if (!$lot) return;
    $st = db()->prepare('SELECT DISTINCT br.display_name, br.email
                         FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id
                         WHERE b.lot_id = ? AND br.id <> ?');
    $st->execute([$lotId, $winnerId]);
    foreach ($st->fetchAll() as $b) {
        sendNotice($lotId, $b['email'], 'underbidder',
            sprintf('%s has sold', $lot['title']),
            sprintf("%s, %s (%s) closed at %s and went to another bidder.\n\n"
                  . "Your card was not charged and no card details were kept here.\n\n%s\n",
                    $b['display_name'], $lot['title'], $lot['code'], money((int)$lot['current_cents']), lotUrl($lot)));
    }
}

function notifyUnsold(int $lotId, string $outcome): void {
    $lot = lotById($lotId);
    if (!$lot) return;
    $line = $outcome === 'reserve_not_met'
        ? sprintf('%s closed at %s, below the reserve. Nobody was charged.', $lot['code'], money((int)$lot['current_cents']))
        : sprintf('%s closed with no bids.', $lot['code']);
    notifyAdmin($lotId, $line);

    if ($outcome === 'reserve_not_met') {
        $st = db()->prepare('SELECT DISTINCT br.display_name, br.email
                             FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id WHERE b.lot_id = ?');
        $st->execute([$lotId]);
        foreach ($st->fetchAll() as $b) {
            sendNotice($lotId, $b['email'], 'underbidder',
                sprintf('%s did not sell', $lot['title']),
                sprintf("%s, %s (%s) closed below its reserve, so it did not sell and nobody was charged.\n\n"
                      . "Your card was never charged and no card details were kept here.\n\n%s\n",
                        $b['display_name'], $lot['title'], $lot['code'], lotUrl($lot)));
        }
    }
}

function notifyAdmin(int $lotId, string $line): void {
    $lot = lotById($lotId);
    sendNotice($lotId, ADMIN_EMAIL, 'admin',
        sprintf('[%s] %s', $lot['code'] ?? '?', $lot['title'] ?? 'lot'),
        $line . "\n\n" . lotUrl($lot ?: null));
}

/**
 * Tell the seller a bid landed.
 *
 * The auction emailed the admin when a lot SETTLED and never when anybody bid
 * — so the one event there is still time to do something about was the one
 * this is that gap, not a nicety.
 *
 * Four rules it keeps:
 *
 *  - THE SUBJECT CARRIES THE STORY. A phone lock screen shows the subject and
 *    nothing else, so the money goes first, then the single fact that changes
 *    what the seller would do: first bid, reserve just crossed, or neither.
 *
 *  - IT NEVER THROWS. By the time this runs the bid is committed and the
 *    bidder is holding a promise to pay. A mail server having a bad minute
 *    must not come back to them as a rejected bid, so every path is inside
 *    one try/catch and the worst case is a missing email.
 *
 *  - IT IS CALLED OUTSIDE THE TRANSACTION. Same reason notifyOutbid() is:
 *    mail is slow and a row lock held across it would block every other
 *    bidder on the lot.
 *
 *  - NO PROXY MAXIMUM GOES IN IT. The seller is entitled to see ceilings and
 *    the admin drawer shows them; email is a different thing, because email
 *    gets forwarded, quoted and left open. A leaked ceiling does not embarrass
 *    anyone, it just quietly ends the auction as a contest.
 */
function notifyBid(int $lotId, int $bidderId, int $before, int $price, bool $extended): void {
    /* Off only if someone explicitly sets it false, so a config.php that
       predates the constant keeps working and keeps notifying. */
    if (defined('BID_NOTIFY') && BID_NOTIFY === false) return;
    if (!defined('ADMIN_EMAIL') || ADMIN_EMAIL === '') return;

    try {
        $lot = lotById($lotId);
        if (!$lot) return;

        $st = db()->prepare('SELECT display_name, email, card_brand, card_last4 FROM auc_bidders WHERE id = ?');
        $st->execute([$bidderId]);
        $b = $st->fetch();
        if (!$b) return;

        $reserve   = $lot['reserve_cents'] === null ? null : (int)$lot['reserve_cents'];
        $metNow    = $reserve !== null && $price  >= $reserve;
        $metBefore = $reserve !== null && $before >= $reserve;
        // bid_count has already been incremented by the time this runs, so the
        // opening bid reads as 1 rather than 0.
        $first     = (int)$lot['bid_count'] <= 1;

        // Raises are deliberately excluded: they are private ceiling changes
        // and counting them here would make "N bids from M bidders" disagree
        // with the same phrase on the board.
        $hc = db()->prepare("SELECT COUNT(DISTINCT bidder_id) FROM auc_bids WHERE lot_id = ? AND kind <> 'raise'");
        $hc->execute([$lotId]);
        $bidders = (int)$hc->fetchColumn();

        /* Who is high NOW, which under proxy bidding is often not the person
           who just bid — their bid was answered automatically by a standing
           ceiling. Saying "Ada bid" and leaving it there would read as Ada
           leading when she does not. */
        $leader   = leaderBidderId($lot);
        $leadName = null;
        if ($leader !== null && $leader !== $bidderId) {
            $ls = db()->prepare('SELECT display_name FROM auc_bidders WHERE id = ?');
            $ls->execute([$leader]);
            $leadName = (string)($ls->fetchColumn() ?: '');
        }

        $left = $lot['ends_at'] ? max(0, strtotime((string)$lot['ends_at']) - time()) : null;
        $code = (string)$lot['code'];
        $ttl  = (string)$lot['title'];

        if ($metNow && !$metBefore) {
            $subject = money($price) . ' - RESERVE MET - ' . $code . ' ' . $ttl;
        } elseif ($first) {
            $subject = 'First bid ' . money($price) . ' - ' . $code . ' ' . $ttl;
        } else {
            $subject = money($price) . ' bid - ' . $code . ' ' . $ttl;
        }

        $lines = [
            sprintf('%s bid. Standing at %s.', $b['display_name'], money($price)),
            '',
            'Lot:      ' . $code . ' - ' . $ttl,
            'Bids:     ' . (int)$lot['bid_count'] . ' from ' . $bidders
                          . ' bidder' . ($bidders === 1 ? '' : 's'),
        ];

        if ($reserve === null) {
            $lines[] = 'Reserve:  none - it sells to the highest bid, whatever that is';
        } elseif ($metNow) {
            $lines[] = 'Reserve:  MET' . ($metBefore ? '' : ' - this is the bid that did it');
        } else {
            $lines[] = 'Reserve:  NOT met - it will not sell at this price';
        }

        $lines[] = 'Closes:   ' . (sayTime($lot['ends_at'])['human'] ?? '-')
                                . ($left === null ? '' : ' (' . sayLeft($left) . ')');

        if ($extended) {
            $lines[] = 'Soft close pushed the end out by ' . (int)$lot['antisnipe_extend']
                     . 's - extension ' . (int)$lot['extensions'] . '.';
        }

        $card = $b['card_brand'] ? sprintf(' (%s ..%s)', $b['card_brand'], $b['card_last4']) : '';
        $lines[] = '';
        $lines[] = 'Bidder:   ' . $b['display_name'] . ' <' . $b['email'] . '>' . $card;
        if ($leadName !== null && $leadName !== '') {
            $lines[] = 'High now: ' . $leadName . ' - a standing maximum answered this bid on its own.';
        }

        $lines[] = '';
        $lines[] = 'Hitting reply on this reaches the bidder.';
        $lines[] = '';
        $lines[] = 'The room: ' . lotUrl($lot);

        sendNotice($lotId, ADMIN_EMAIL, 'admin', $subject, implode("\n", $lines), (string)$b['email']);

    } catch (Throwable $e) {
        error_log('[auction] bid notice: ' . $e->getMessage());
    }
}

/** Re-send the last finished lot's notices by hand. */
function notify(array $in): array {
    requireAdmin();
    $code = requestedLotCode();
    if ($code !== null) {
        $st = db()->prepare("SELECT * FROM auc_lots WHERE code = ? AND status IN ('ended','settled')");
        $st->execute([$code]);
        $lot = $st->fetch();
    } else {
        $lot = db()->query("SELECT * FROM auc_lots WHERE status IN ('ended','settled')
                            ORDER BY ended_at DESC LIMIT 1")->fetch();
    }
    if (!$lot) fail('No finished lot to report.');
    if ($lot['winning_bid_id']) {
        $st = db()->prepare('SELECT bidder_id, amount_cents FROM auc_bids WHERE id = ?');
        $st->execute([(int)$lot['winning_bid_id']]);
        $w = $st->fetch();
        if ($w) {
            notifyWinner((int)$lot['id'], (int)$w['bidder_id'], (int)$w['amount_cents'], null);
            notifyUnderbidders((int)$lot['id'], (int)$w['bidder_id']);
        }
    } else {
        notifyUnsold((int)$lot['id'], $lot['bid_count'] > 0 ? 'reserve_not_met' : 'no_bids');
    }
    return ['ok' => true];
}

/* ============================================================ REGISTER === */

/**
 * Become a bidder on the live lot: a name for the board, an email that can be
 * reached, and a stick figure to stand there.
 *
 * Coming back with an email that already registered returns THAT bidder's
 * existing token rather than making a second one. A cleared localStorage must
 * not put a second figure on the board with the same person's name, and the
 * unique key on (lot_id, email) makes it a matter of arithmetic rather than
 * good intentions.
 *
 * NOTE that this hands the token to whoever types the email. That is a real
 * limitation and it is deliberate: the alternative is an emailed magic link,
 * which is another round trip in front of a countdown, and the blast radius
 * here is bounded — a guessed email lets someone bid AS you, on a card that is
 * yours, and the notices land in YOUR inbox the instant it happens. If you
 * ever sell something where that trade is wrong, this is the function to
 * change.
 */
/**
 * Has this bidder got anything standing on the board?
 *
 * 'raise' is excluded on purpose. A raise is a private ceiling change that
 * appears nowhere, so it is not a public act anybody's name is attached to,
 * and freezing a name over one would be freezing it over nothing.
 */
function bidderHasBids(int $bidderId): bool {
    $st = db()->prepare("SELECT 1 FROM auc_bids WHERE bidder_id = ? AND kind <> 'raise' LIMIT 1");
    $st->execute([$bidderId]);
    return (bool)$st->fetchColumn();
}

/**
 * Mail a bidder their own way back in.
 *
 * The bidding token lives in localStorage, which a cleared browser or a new
 * and have register() hand the token over — which meant an email address alone
 * was enough to learn a rival's proxy ceiling, bid on their saved card, and
 * rename them on the public board. It was tested and it worked; see register().
 *
 * So the token goes to the MAILBOX and not to whoever typed the address. The
 * link carries it as ?t=, which app.js reads once and strips from the URL with
 * replaceState so it does not sit in the address bar or travel in a shared
 * link. A token in a query string is a real if small exposure; the alternative
 * is asking people to paste 32 hex characters into the right box, which they
 * will not do. It is scoped to one lot and dies with it.
 */
function sendBidderLink(array $b, array $lot): void {
    $url = lotUrl($lot, 't=' . rawurlencode((string)$b['token']));
    sendNotice((int)$lot['id'], (string)$b['email'], 'recover',
        sprintf('Your bidding link for %s', $lot['title']),
        sprintf("%s, you are already on the floor for %s (%s).\n\n"
              . "This link puts you back in and keeps your card and your bids:\n\n%s\n\n"
              . "If you did not ask for this, somebody typed your address into the join form.\n"
              . "Nothing changed on your account and nobody can bid as you — ignore it.\n",
                $b['display_name'], $lot['title'], $lot['code'], $url));
}

function register(array $in): array {
    $pdo = db();
    sweepClose();
    $lot = currentLotRow();
    if (!$lot || $lot['status'] !== 'live') fail('No lot is open right now.');

    $endsIn = strtotime((string)$lot['ends_at']) - time();
    if ($endsIn < REGISTRATION_CUTOFF) {
        fail('This lot closes too soon to register — adding a card takes longer than that.');
    }

    $name = trim((string)($in['name'] ?? ''));
    $mail = strtolower(trim((string)($in['email'] ?? '')));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 48) fail('Give a name between 2 and 48 characters.');
    if (!filter_var($mail, FILTER_VALIDATE_EMAIL))     fail('That email address does not look right.');

    $hat   = oneOf(catalogSlugs('hat'),   $in['hat']   ?? null, 'trucker');
    $build = oneOf(catalogSlugs('build'), $in['build'] ?? null, 'stick');
    $shoes = oneOf(catalogSlugs('shoe'),  $in['shoes'] ?? null, 'swoopz');
    $pool  = lotPool((int)$lot['id'], 'item');
    $item  = oneOf($pool, $in['item'] ?? null, $pool[0] ?? 'hammer');

    $st = $pdo->prepare('SELECT * FROM auc_bidders WHERE lot_id = ? AND email = ?');
    $st->execute([(int)$lot['id'], $mail]);
    $row = $st->fetch();

    if ($row) {
        /* ------------------------------------------------------------------
           WHO IS ASKING.

           This branch used to take the email address as proof and return
           $row['token']. It was not proof of anything: the addresses are
           typed into a public form, and the response also carries has_card,
           the card brand and last four, and my_max_cents — the bidder's
           standing proxy ceiling, the one figure in a proxy auction that
           must never leak. With the token you could then bid on their saved
           card or hit Buy It Now in their name. Reproduced against a real

           So: prove it with the token, or get the link emailed to you.
           hash_equals, not ==, because this is a secret comparison.
        ------------------------------------------------------------------ */
        $sent = (string)($in['token'] ?? '');
        if ($sent === '' || !hash_equals((string)$row['token'], $sent)) {
            sendBidderLink($row, $lot);
            audit((int)$lot['id'], 'bidder.recover', ['id' => (int)$row['id']]);
            // No token, no card details, no ceiling. Deliberately says the
            // same thing whether or not that address was registered, so the
            // form cannot be used to test who is in the room.
            return ['recovered' => true,
                    'message'   => 'That address is already on the floor for this lot. '
                                 . 'I have emailed the link that puts you back in.'];
        }

        /* Their figure is theirs to restyle whenever they like. Their NAME is
           only theirs until they have bid: bidLog() and the board read the
           current display_name, so a rename after bidding retroactively
           relabels every bid already in the ticker and the ledger. The record
           of who did what is not the subject's to edit. */
        $locked = bidderHasBids((int)$row['id']);
        $newName = $locked ? (string)$row['display_name'] : $name;

        $pdo->prepare('UPDATE auc_bidders SET display_name = ?, hat_slug = ?, build_slug = ?, shoe_slug = ?, item_slug = ?
                       WHERE id = ?')
            ->execute([$newName, $hat, $build, $shoes, $item, (int)$row['id']]);

        /* Written whether or not the name moved. "Rigo became incognito guy"
           is exactly the question an audit log exists to answer, and before
           today this branch logged nothing at all. */
        if ($newName !== (string)$row['display_name'] || $locked) {
            audit((int)$lot['id'], 'bidder.rename', [
                'id'      => (int)$row['id'],
                'from'    => (string)$row['display_name'],
                'to'      => $newName,
                'refused' => $locked && $name !== (string)$row['display_name'],
            ]);
        }

        $row = array_merge($row, ['display_name' => $newName, 'hat_slug' => $hat, 'build_slug' => $build,
                                  'shoe_slug' => $shoes, 'item_slug' => $item]);
    } else {
        $token = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO auc_bidders (lot_id, display_name, email, token, hat_slug, build_slug, shoe_slug, item_slug)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([(int)$lot['id'], $name, $mail, $token, $hat, $build, $shoes, $item]);
        $id = (int)$pdo->lastInsertId();
        audit((int)$lot['id'], 'bidder.register', ['id' => $id, 'name' => $name]);
        $st->execute([(int)$lot['id'], $mail]);
        $row = $st->fetch();
    }

    return ['token' => $row['token'], 'bidder' => bidderSelf($row)];
}

/** A bidder's own view of themselves. Includes their proxy max; nobody else's. */
function bidderSelf(array $b): array {
    $st = db()->prepare('SELECT MAX(max_cents) FROM auc_bids WHERE bidder_id = ?');
    $st->execute([(int)$b['id']]);
    $myMax = $st->fetchColumn();
    return [
        'id'          => (int)$b['id'],
        'name'        => $b['display_name'],
        'email'       => $b['email'],
        'spec'        => ['hat' => $b['hat_slug'], 'build' => $b['build_slug'],
                          'shoes' => $b['shoe_slug'], 'item' => $b['item_slug']],
        'has_card'    => (bool)$b['payment_method'],
        'card_brand'  => $b['card_brand'],
        'card_last4'  => $b['card_last4'],
        'barred'      => (bool)$b['barred'],
        // Once they have bid, the name they bid under is the name that stands.
        // The page reads this to relabel its own button rather than offering a
        // field the server is going to ignore.
        'name_locked' => bidderHasBids((int)$b['id']),
        'my_max_cents'=> $myMax === null || $myMax === false ? null : (int)$myMax,
        // Their OWN charge, and only ever their own — this is reached through
        // the me endpoint, which is gated on a token, and recovery_url is a
        // live payment link. It must never be added to publicLot() or to the
        // board: anyone holding that URL can open the winner's checkout.
        'settlement'  => settlementFor((int)$b['id']),
        /* The address form is for the winner only; see shipAddress(). */
        'won'         => ($wl = winnerLot($b)) !== null,
        'ship'        => $wl ? shipFor((int)$wl['id']) : null,
    ];
}

/**
 * The bidder's own charge row for the lot they are standing in, or null.
 *
 * Only the fields the page has to act on. 'status' is the payment provider's language kept
 * deliberately intact ('succeeded' / 'failed' / 'requires_action') rather than
 * flattened to a boolean, because "declined" and "needs authentication" send
 * the winner to two different places, and last_error is what the page shows
 * them instead of a generic apology.
 */
function settlementFor(int $bidderId): ?array {
    $st = db()->prepare("SELECT p.status, p.amount_cents, p.last_error, p.recovery_url
                         FROM auc_payments p
                         WHERE p.bidder_id = ? AND p.kind = 'charge'
                         ORDER BY p.id DESC LIMIT 1");
    $st->execute([$bidderId]);
    $r = $st->fetch();
    if (!$r) return null;
    return [
        'status'       => $r['status'],
        'amount_cents' => (int)$r['amount_cents'],
        'error'        => $r['last_error'],
        'recovery_url' => in_array($r['status'], ['failed', 'requires_action'], true)
                            ? $r['recovery_url'] : null,
    ];
}

function bidderByToken(?string $token): ?array {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    $st = db()->prepare('SELECT * FROM auc_bidders WHERE token = ?');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/* ------------------------------------------------- the winner's address --
 *
 * to bid, so no checkout page ever asked where to send the lot. Now the winner
 * — and ONLY the winner, proved by their bidder token — gets a short address
 * form on the lot page, linked from the "You won" email. It lands in auc_ship
 * (auction-fix-winner-address.sql) and shows in the drawer; the owner is emailed a
 * copy the moment it is saved. Nobody else ever sees it: it is returned only on
 * the token-gated me endpoint and to the admin.
 */

/** The lot, if this bidder won it; otherwise null. */
function winnerLot(array $b): ?array {
    $lot = lotById((int)$b['lot_id']);
    if (!$lot || !in_array($lot['status'], ['ended', 'settled'], true) || !$lot['winning_bid_id']) return null;
    $st = db()->prepare('SELECT bidder_id FROM auc_bids WHERE id = ?');
    $st->execute([(int)$lot['winning_bid_id']]);
    return (int)$st->fetchColumn() === (int)$b['id'] ? $lot : null;
}

/** The saved address for a lot, or null (also null before the migration). */
function shipFor(int $lotId): ?array {
    try {
        $st = db()->prepare('SELECT name, line1, line2, city, region, postal, country, phone, note, updated_at
                             FROM auc_ship WHERE lot_id = ?');
        $st->execute([$lotId]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function shipLink(array $lot, string $token): string {
    return lotUrl($lot, 't=' . rawurlencode($token) . '&ship=1');
}

function shipAddress(array $in): array {
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) fail('That link has expired. Use the one in your "You won" email.', 403);
    $lot = winnerLot($b);
    if (!$lot) fail('Only the winner of this lot can add a shipping address.', 403);

    $t = static fn($k, int $max) => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')) ?? '');
    $f = [
        'name'    => $t('name', 120),   'line1' => $t('line1', 160), 'line2' => $t('line2', 160),
        'city'    => $t('city', 100),   'region' => $t('region', 100), 'postal' => $t('postal', 20),
        'country' => strtoupper($t('country', 2)) ?: 'US',
        'phone'   => $t('phone', 40),   'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 500),
    ];
    foreach (['name' => 120, 'line1' => 160, 'line2' => 160, 'city' => 100, 'region' => 100, 'phone' => 40] as $k => $max) {
        if (mb_strlen($f[$k]) > $max) fail('That ' . $k . ' is too long.');
    }
    if (mb_strlen($f['name']) < 2)   fail('Who should it be addressed to?');
    if (mb_strlen($f['line1']) < 3)  fail('The street address is missing.');
    if (mb_strlen($f['city']) < 2)   fail('The city is missing.');
    if (!preg_match('/^[A-Za-z0-9 \-]{3,12}$/', $f['postal'])) fail('That ZIP / postal code does not look right.');
    if (!preg_match('/^[A-Z]{2}$/', $f['country'])) fail('Pick a country.');
    if ($f['country'] === 'US' && $f['region'] === '') fail('Which state?');

    try {
        db()->prepare('INSERT INTO auc_ship (lot_id, bidder_id, name, line1, line2, city, region, postal, country, phone, note)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE bidder_id = VALUES(bidder_id), name = VALUES(name), line1 = VALUES(line1),
                         line2 = VALUES(line2), city = VALUES(city), region = VALUES(region), postal = VALUES(postal),
                         country = VALUES(country), phone = VALUES(phone), note = VALUES(note)')
            ->execute([(int)$lot['id'], (int)$b['id'], $f['name'], $f['line1'], $f['line2'] ?: null, $f['city'],
                       $f['region'] ?: null, $f['postal'], $f['country'], $f['phone'] ?: null, $f['note'] ?: null]);
    } catch (Throwable $e) {
        error_log('[auction] ship address: ' . $e->getMessage());
        fail('Addresses cannot be saved yet — the shop needs one more setup step. Reply to your "You won" email with it instead.', 503);
    }
    audit((int)$lot['id'], 'ship.saved', ['bidder' => (int)$b['id']]);
    notifyAdmin((int)$lot['id'], sprintf("Shipping address in for %s (%s):\n\n%s\n%s%s\n%s, %s %s  %s%s%s",
        $lot['code'], $b['email'], $f['name'], $f['line1'], $f['line2'] ? "\n" . $f['line2'] : '',
        $f['city'], $f['region'], $f['postal'], $f['country'],
        $f['phone'] ? "\nPhone: " . $f['phone'] : '', $f['note'] ? "\nNote: " . $f['note'] : ''));
    return ['ship' => shipFor((int)$lot['id'])];
}

/** Drawer: email the winner the address link again (or for the first time,
    for lots that closed before this form existed). */
function askAddress(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot || !$lot['winning_bid_id']) fail('This lot has no winner.');
    $st = db()->prepare('SELECT br.display_name, br.email, br.token FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id WHERE b.id = ?');
    $st->execute([(int)$lot['winning_bid_id']]);
    $w = $st->fetch();
    if (!$w) fail('The winning bidder could not be found.');
    $ok = sendNotice((int)$lot['id'], (string)$w['email'], 'winner',
        sprintf('Where should I send %s?', $lot['title']),
        sprintf("%s, thank you again for winning %s (%s).\n\nWhere should it go? Add your shipping address here (only you can see this page):\n%s\n",
                $w['display_name'], $lot['title'], $lot['code'], shipLink($lot, (string)$w['token'])));
    audit((int)$lot['id'], 'ship.asked', []);
    return ['sent' => $ok, 'to' => $w['email']];
}

function me(array $in): array {
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) return ['bidder' => null];
    return ['bidder' => bidderSelf($b)];
}

/**
 * Send the bidder to the payment provider to put a card on file.
 *
 * mode=setup, not mode=payment: no money moves here, and none is authorised
 * either. A card saved this way is a card the house may charge later, which is
 * exactly what an auction needs and what a pre-authorisation hold does badly —
 * a hold ties up a real amount on a real card for days and has to be for a
 * number nobody knows yet.
 */
function setupCard(array $in): array {
    $b = bidderByToken($in['token'] ?? null);
    if (!$b) fail('Register first.', 403);
    $lot = lotById((int)$b['lot_id']);
    if (!$lot || $lot['status'] !== 'live') fail('That lot is not open.');

    $customer = $b['pay_customer'];
    if (!$customer) {
        $c = payApi('customers', [
            'email'    => $b['email'],
            'name'     => $b['display_name'],
            'metadata' => ['lot' => $lot['code'], 'bidder' => (string)$b['id'], 'app' => 'auction'],
        ]);
        $customer = $c['id'];
        db()->prepare('UPDATE auc_bidders SET pay_customer = ? WHERE id = ?')->execute([$customer, (int)$b['id']]);
    }

    $s = payApi('checkout/sessions', [
        'mode'        => 'setup',
        // REQUIRED in setup mode, and not obviously so — no money moves here,
        // which is exactly why it is easy to leave out. The payment provider answers
        //   400 parameter_missing: "Missing required param: currency."
        // and api.php's router turns that into a flat "Server error.", so the
        // request log; the POST /v1/customers immediately before it was 200,
        // which is what ruled out the key and the account.
        //
        // It sets the currency the SAVED CARD will later be charged in, so it
        // has to match the charge in settle(). Both are 'usd'; change them
        // together or the card is set up for one currency and billed in
        // another.
        'currency'    => 'usd',
        'customer'    => $customer,
        'success_url' => lotUrl($lot, 'card=1'),
        'cancel_url'  => lotUrl($lot, 'card=0'),
        // The webhook needs to know WHOSE card this is, and the session is the
        // only thing that crosses the gap.
        'metadata'    => ['lot' => $lot['code'], 'bidder' => (string)$b['id'], 'app' => 'auction'],
        'setup_intent_data' => [
            'metadata' => ['bidder' => (string)$b['id'], 'app' => 'auction'],
        ],
    ]);

    db()->prepare('UPDATE auc_bidders SET setup_session = ? WHERE id = ?')->execute([$s['id'], (int)$b['id']]);
    audit((int)$lot['id'], 'card.setup_started', ['bidder' => (int)$b['id']]);
    return ['url' => $s['url']];
}

/* ================================================================ BIDS === */

/**
 * The increment a bid has to clear.
 *
 * One configurable step rather than a sliding table. A table (a dollar under
 * $25, five dollars under $500, and so on) is what the big houses use and it
 * is genuinely better at high prices — but it is also four numbers an operator
 * cannot see and cannot explain to a bidder who asks why their bid bounced.
 * One number, shown on the page, is the honest version at this scale.
 */
function increment(array $lot): int {
    return max(1, (int)$lot['increment_cents']);
}

/** The least a NEW bidder may bid right now, in cents. */
function minBid(array $lot): int {
    return (int)$lot['bid_count'] === 0
        ? (int)$lot['open_bid_cents']
        : (int)$lot['current_cents'] + increment($lot);
}

/**
 * Place a bid.
 *
 * In PROXY mode `amount` is a ceiling — the most the bidder will go — and the
 * house bids the minimum needed on their behalf, up to it.
 * In PLAIN mode `amount` is the bid, exactly.
 *
 * The whole thing runs inside one transaction with the lot row locked. Two
 * bids arriving in the same millisecond is the normal case at the end of an
 * auction, not an edge case, and without the lock both would read the same
 * `current_cents` and both would be accepted at the same price.
 */
/**
 * Lift a computed price to the reserve when the bidder can actually afford it.
 *
 * A reserve is the floor the seller will sell at — not a secret the price has
 * to creep up on. Without this, proxy bidding produces a result nobody wants:
 * a $5 reserve, a bidder whose ceiling is $7, and a lot that closes UNSOLD at
 * $4 because $4 was one increment over the underbidder. Buyer willing, seller
 * willing, no sale, purely because of where the increment landed. That is the
 * behaviour this guards against.
 *
 * The rule, which is eBay's and most reserve houses':
 *   - ceiling below the reserve -> price stands where the increment put it.
 *     They genuinely cannot meet the reserve and the lot genuinely fails.
 *   - ceiling at or above it    -> price jumps straight to the reserve.
 *
 * Never above the reserve and never above their ceiling: this only closes the
 * gap the increment opened, it does not charge anyone their maximum.
 */
function reserveFloor(array $lot, int $price, int $bidderMax): int {
    if ($lot['reserve_cents'] === null) return $price;
    $reserve = (int)$lot['reserve_cents'];
    if ($bidderMax < $reserve)          return $price;
    return max($price, $reserve);
}

function placeBid(array $in): array {
    $pdo = db();
    sweepClose();

    $b = bidderByToken($in['token'] ?? null);
    if (!$b)              fail('Register before bidding.', 403);
    if ($b['barred'])     fail('This account cannot bid.', 403);
    if (!$b['payment_method']) fail('Add a card before bidding.', 402);

    $amount = toCents($in['amount'] ?? null);
    if ($amount > MAX_BID_CENTS) fail('That is over the ' . money(MAX_BID_CENTS) . ' bid ceiling.');

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM auc_lots WHERE id = ? FOR UPDATE');
        $st->execute([(int)$b['lot_id']]);
        $lot = $st->fetch();
        if (!$lot)                    { $pdo->rollBack(); fail('That lot is gone.'); }
        if ($lot['status'] !== 'live'){ $pdo->rollBack(); fail('Bidding on this lot has closed.'); }
        if (strtotime((string)$lot['ends_at']) <= time()) {
            // The clock ran out between sweepClose() above and the lock here.
            $pdo->rollBack();
            doClose((int)$lot['id'], 'clock');
            fail('The hammer fell while that was in flight.');
        }

        $inc      = increment($lot);
        $leaderId = null;
        $leaderMax = 0;
        if ($lot['leader_bid_id']) {
            $ls = $pdo->prepare('SELECT bidder_id, max_cents FROM auc_bids WHERE id = ?');
            $ls->execute([(int)$lot['leader_bid_id']]);
            $lead = $ls->fetch();
            $leaderId  = $lead ? (int)$lead['bidder_id'] : null;
            $leaderMax = $lead ? (int)$lead['max_cents'] : 0;
        }
        $iLead   = $leaderId !== null && $leaderId === (int)$b['id'];
        // Set false by the raise branch when the raise actually moved the
        // price to the reserve — that one counts and shows like a real bid.
        $iLeadSilent = true;
        $current = (int)$lot['current_cents'];
        $first   = (int)$lot['bid_count'] === 0;

        $ins = $pdo->prepare('INSERT INTO auc_bids (lot_id, bidder_id, amount_cents, max_cents, kind)
                              VALUES (?,?,?,?,?)');
        $newLeaderBid = null;
        $newPrice     = $current;
        $outbidWho    = null;

        if ($lot['engine'] === 'plain') {
            /* ---- Plain: what you type is what you bid --------------------- */
            if ($iLead) { $pdo->rollBack(); fail('You are already the high bidder.'); }
            $need = $first ? (int)$lot['open_bid_cents'] : $current + $inc;
            if ($amount < $need) { $pdo->rollBack(); fail('Bid at least ' . money($need) . '.'); }

            $ins->execute([(int)$lot['id'], (int)$b['id'], $amount, $amount, 'bid']);
            $newLeaderBid = (int)$pdo->lastInsertId();
            $newPrice     = $amount;
            $outbidWho    = $leaderId;
        } else {
            /* ---- Proxy: you set a ceiling, the house bids for you ---------- */
            if ($first) {
                $need = (int)$lot['open_bid_cents'];
                if ($amount < $need) { $pdo->rollBack(); fail('The opening bid is ' . money($need) . '.'); }
                // The first bid sits AT the opening price, not at the bidder's
                // ceiling. Charging someone their maximum for being first is
                // the one thing everybody understands proxy bidding not to do.
                // Opens AT the reserve if this bidder's ceiling covers it, rather
                // than at the opening bid — otherwise a lone bidder good for $10
                // sits at $1 against a $5 reserve and the lot fails for nothing.
                $newPrice = reserveFloor($lot, $need, $amount);
                $ins->execute([(int)$lot['id'], (int)$b['id'], $newPrice, $amount, 'bid']);
                $newLeaderBid = (int)$pdo->lastInsertId();
            } elseif ($iLead) {
                // Raising your own ceiling. The price does not move — there is
                // nobody to push it against — and the point is to survive a
                // challenge you will not be awake for.
                if ($amount <= $leaderMax) { $pdo->rollBack(); fail('Your maximum is already ' . money($leaderMax) . '.'); }
                // 'raise', not 'bid'. Nothing happened in public: the price did
                // not move and no one was outbid. Written as its own kind so
                // bidLog() can keep it out of the ticker while the row itself
                // survives — the ceiling someone committed to is the first
                // thing you would want in a dispute, and it is not recoverable
                // from anywhere else.
                // Normally a no-op in public. The exception is a raise that now
                // covers the reserve: the price really does move, so it is a
                // 'bid' and belongs in the ticker like any other price change.
                $newPrice = reserveFloor($lot, $current, $amount);
                $moved    = $newPrice !== $current;
                $ins->execute([(int)$lot['id'], (int)$b['id'], $newPrice, $amount,
                               $moved ? 'bid' : 'raise']);
                $newLeaderBid = (int)$pdo->lastInsertId();
                if ($moved) $iLeadSilent = false;
            } elseif ($amount > $leaderMax) {
                // The challenger's ceiling beats the leader's. They take the
                // lead at one increment over what the leader was actually
                // willing to pay — or at their own ceiling, if that is lower.
                $need = $current + $inc;
                if ($amount < $need) { $pdo->rollBack(); fail('Bid at least ' . money($need) . '.'); }
                $newPrice = reserveFloor($lot, min($amount, $leaderMax + $inc), $amount);
                $ins->execute([(int)$lot['id'], (int)$b['id'], $newPrice, $amount, 'bid']);
                $newLeaderBid = (int)$pdo->lastInsertId();
                $outbidWho    = $leaderId;
            } else {
                // The challenger's ceiling does NOT beat the leader's — this
                // includes an exact tie, where the earlier bid wins, which is
                // the rule everywhere and the reason placed_at has millisecond
                // precision.
                //
                // Both rows are written: the challenger's real bid, and the
                // leader's automatic answer. Recording only the outcome would
                // make the log lie about who bid what.
                $need = $current + $inc;
                if ($amount < $need) { $pdo->rollBack(); fail('Bid at least ' . money($need) . '.'); }
                $ins->execute([(int)$lot['id'], (int)$b['id'], $amount, $amount, 'bid']);
                $newPrice = reserveFloor($lot, min($leaderMax, $amount + $inc), $leaderMax);
                $ins->execute([(int)$lot['id'], $leaderId, $newPrice, $leaderMax, 'auto']);
                $newLeaderBid = (int)$pdo->lastInsertId();
                $outbidWho    = (int)$b['id'];    // the challenger is outbid on arrival
            }
        }

        /* ---- Soft close ---------------------------------------------------
           A bid inside the window pushes the end out. Checked against the
           clock BEFORE the extension, so a flurry of bids in the last ten
           seconds each add their own extension rather than one bid buying
           immunity for the rest. */
        $extended = false;
        $endsAt   = (string)$lot['ends_at'];
        if ($lot['antisnipe'] && (strtotime($endsAt) - time()) <= (int)$lot['antisnipe_window']) {
            $pdo->prepare('UPDATE auc_lots SET ends_at = DATE_ADD(NOW(), INTERVAL ? SECOND), extensions = extensions + 1
                           WHERE id = ?')
                ->execute([(int)$lot['antisnipe_extend'], (int)$lot['id']]);
            $extended = true;
        }

        // bid_count drives "N bids from M bidders" on the meter and the BIDS
        // column in the ledger, so it has to count exactly what the ticker
        // shows or the two contradict each other on screen. A raise shows
        // nowhere, so it counts nowhere.
        //
        // Safe against the $first check above: a raise is only reachable when
        // you are already the leader, which means bid_count was already > 0.
        $countIt = (!$iLead || $lot['engine'] === 'plain' || !$iLeadSilent) ? 1 : 0;
        $pdo->prepare('UPDATE auc_lots SET current_cents = ?, leader_bid_id = ?, bid_count = bid_count + ?
                       WHERE id = ?')
            ->execute([$newPrice, $newLeaderBid, $countIt, (int)$lot['id']]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // Outside the transaction: mail is slow and must never hold a row lock.
    if ($outbidWho && $outbidWho !== (int)$b['id']) notifyOutbid((int)$b['lot_id'], $outbidWho, $newPrice);

    /* And the seller. Gated on the same test the ticker uses: a proxy ceiling
       raised in private moves no price and outbids nobody, so it is not news.
       The second half of the test is belt and braces - if a raise ever does
       move the price (it can, when the raise crosses the reserve), that IS
       news and the count alone would miss it. */
    if ($countIt || $newPrice !== $current) {
        notifyBid((int)$b['lot_id'], (int)$b['id'], $current, $newPrice, $extended);
    }
    audit((int)$b['lot_id'], 'bid', ['bidder' => (int)$b['id'], 'max' => $amount, 'price' => $newPrice,
                                     'extended' => $extended]);

    $lot = lotById((int)$b['lot_id']);
    $leadNow = leaderBidderId($lot);
    return [
        'ok'        => true,
        'leading'   => $leadNow === (int)$b['id'],
        'price'     => (int)$lot['current_cents'],
        'extended'  => $extended,
        'lot'       => publicLot($lot),
    ];
}

function leaderBidderId(?array $lot): ?int {
    if (!$lot || !$lot['leader_bid_id']) return null;
    $st = db()->prepare('SELECT bidder_id FROM auc_bids WHERE id = ?');
    $st->execute([(int)$lot['leader_bid_id']]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Is buy-it-now on the table right now? One rule, asked in three places. */
function binOpen(array $lot): bool {
    if ($lot['status'] !== 'live')  return false;
    if ($lot['bin_cents'] === null) return false;
    // Once the room has started bidding, a fixed price is a different market.
    // eBay withdraws it at the first bid; 'always' keeps it as a ceiling for
    // someone who would rather end the argument than win it.
    if ($lot['bin_mode'] === 'until_first_bid' && (int)$lot['bid_count'] > 0) return false;
    // And it must still be above the bidding, or it is not an offer.
    if ((int)$lot['current_cents'] >= (int)$lot['bin_cents']) return false;
    return true;
}

function buyNow(array $in): array {
    $pdo = db();
    sweepClose();

    $b = bidderByToken($in['token'] ?? null);
    if (!$b)              fail('Register first.', 403);
    if ($b['barred'])     fail('This account cannot bid.', 403);
    if (!$b['payment_method']) fail('Add a card first.', 402);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM auc_lots WHERE id = ? FOR UPDATE');
        $st->execute([(int)$b['lot_id']]);
        $lot = $st->fetch();
        if (!$lot || !binOpen($lot)) { $pdo->rollBack(); fail('Buy it now is no longer available.'); }

        $price = (int)$lot['bin_cents'];
        $pdo->prepare('INSERT INTO auc_bids (lot_id, bidder_id, amount_cents, max_cents, kind) VALUES (?,?,?,?,?)')
            ->execute([(int)$lot['id'], (int)$b['id'], $price, $price, 'bin']);
        $bid = (int)$pdo->lastInsertId();

        $pdo->prepare("UPDATE auc_lots SET current_cents = ?, bid_count = bid_count + 1,
                              leader_bid_id = ?, winning_bid_id = ?, sold_via = 'bin',
                              status = 'ended', ended_at = NOW()
                       WHERE id = ?")
            ->execute([$price, $bid, $bid, (int)$lot['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit((int)$b['lot_id'], 'lot.buy_now', ['bidder' => (int)$b['id']]);
    $res = settle((int)$b['lot_id']);
    return ['ok' => true, 'settled' => $res, 'lot' => publicLot(lotById((int)$b['lot_id']))];
}

/* ============================================================== PUBLIC === */

/**
 * The lot as anyone may see it.
 *
 * What is NOT here matters as much as what is: no reserve figure (only whether
 * it is met), no bidder's maximum, no email addresses, no payment provider identifiers.
 * The board is a public thing and this function is the only door onto it, so
 * anything omitted here is omitted everywhere.
 */
/**
 * Is there money still owed on this lot — as opposed to money in flight?
 *
 * Returns false while settle() is mid-call to the payment provider, true once it has written a
 * charge row that did not succeed, and true again if no row appears at all
 * within a minute (settle() never completed and somebody needs to look).
 */
function chargeOutstanding(array $lot): bool {
    if ($lot['status'] !== 'ended' || $lot['winning_bid_id'] === null) return false;

    $st = db()->prepare("SELECT status FROM auc_payments
                          WHERE lot_id = ? AND kind = 'charge'
                          ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$lot['id']]);
    $status = $st->fetchColumn();

    if ($status === false) {
        // No attempt recorded yet. In flight, unless it has been too long.
        $endedAt = strtotime((string)$lot['ended_at']);
        return $endedAt > 0 && (time() - $endedAt) > 60;
    }
    return $status !== 'succeeded';
}

function publicLot(?array $lot): ?array {
    if (!$lot) return null;
    $leaderId = leaderBidderId($lot);
    $reserve  = $lot['reserve_cents'] === null ? null : (int)$lot['reserve_cents'];
    return [
        'code'          => $lot['code'],
        'title'         => $lot['title'],
        'blurb'         => $lot['blurb'],
        'status'        => $lot['status'],
        'engine'        => $lot['engine'],
        'open_cents'    => (int)$lot['open_bid_cents'],
        'current_cents' => (int)$lot['current_cents'],
        'increment_cents' => increment($lot),
        'min_bid_cents' => minBid($lot),
        'bid_count'     => (int)$lot['bid_count'],
        // The FACT of a reserve is public; the FIGURE is not. Telling bidders
        // the number turns it into an opening bid, and hiding its existence
        // makes an unsold lot look like a broken one.
        'has_reserve'   => $reserve !== null,
        'reserve_met'   => $reserve === null ? true : (int)$lot['current_cents'] >= $reserve,
        'bin_open'      => binOpen($lot),
        'bin_cents'     => (binOpen($lot) && $lot['bin_visible']) ? (int)$lot['bin_cents'] : null,
        'bin_visible'   => (bool)$lot['bin_visible'],
        'antisnipe'     => (bool)$lot['antisnipe'],
        'antisnipe_window' => (int)$lot['antisnipe_window'],
        'antisnipe_extend' => (int)$lot['antisnipe_extend'],
        'extensions'    => (int)$lot['extensions'],
        'starts_at'     => sayTime($lot['starts_at']),
        'ends_at'       => sayTime($lot['ends_at']),
        'ended_at'      => sayTime($lot['ended_at']),
        'leader_id'     => $leaderId,
        'sold_via'      => $lot['sold_via'],
        // Whether the MONEY is in, which is not the same question as whether
        // the hammer fell. doClose() writes 'settled' for a lot that never
        // sold (no bids, or under the reserve) and 'ended' for one that sold
        // and is waiting on the card — so status alone cannot be read as
        // "paid" in either direction. The pairing is the answer:
        //   settled + a winner  -> sold and paid
        //   settled + no winner -> passed; nobody owed anything
        //   ended               -> sold, money NOT in yet
        // Derived here rather than in app.js so the page and the ledger
        // cannot drift apart on it. No amounts, no card details: this is
        // public, and it says only that the lot is or is not squared away.
        'paid'          => $lot['status'] === 'settled',
        // NOT simply status==='ended'. doClose() commits 'ended' and only THEN
        // calls settle(), on purpose — a payment provider round trip must never happen
        // while a row lock is held. For the second or two in between, a lot
        // that is about to be paid for looks identical to one that failed, and
        // the board stamped UNPAID across a perfectly good sale.
        //
        // So ask the payments table instead of the clock: a charge is only
        // outstanding once settle() has actually recorded a failure. No charge
        // row yet means it is still in flight.
        //
        // The 60-second fallback covers the case settle() never ran at all
        // (fatal mid-call, process killed): after a minute with no charge row,
        // something IS wrong and hiding it would be worse than a wrong stamp.
        'awaiting_pay'  => chargeOutstanding($lot),
        'photos'        => photoList($lot['code']),
        'video'         => lotVideo($lot['code']),
        // The real ceiling, so the drawer can print what this server will
        // take rather than what the code hopes for. Public, and harmless:
        // it is a server setting, not anybody's business but the operator's.
        'video_limit'   => lotVideoLimit(),
    ];
}

/** Everyone standing on the board, in the order they registered. */
function boardOf(int $lotId): array {
    $st = db()->prepare('SELECT b.id, b.display_name, b.hat_slug, b.build_slug, b.shoe_slug, b.item_slug,
                                (b.payment_method IS NOT NULL) AS ready, b.barred,
                                (SELECT COUNT(*) FROM auc_bids x WHERE x.bidder_id = b.id) AS bids,
                                (SELECT MAX(x.amount_cents) FROM auc_bids x WHERE x.bidder_id = b.id) AS best
                         FROM auc_bidders b WHERE b.lot_id = ? ORDER BY b.id');
    $st->execute([$lotId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'    => (int)$r['id'],
            'name'  => $r['display_name'],
            'spec'  => ['hat' => $r['hat_slug'], 'build' => $r['build_slug'],
                        'shoes' => $r['shoe_slug'], 'item' => $r['item_slug']],
            'ready' => (bool)$r['ready'],
            'barred'=> (bool)$r['barred'],
            'bids'  => (int)$r['bids'],
            'best_cents' => $r['best'] === null ? null : (int)$r['best'],
        ];
    }
    return $out;
}

/**
 * The bid log the page shows.
 *
 * amount only. max_cents is a bidder's private business and is never in this
 * array — the one place it reaches a browser is bidderSelf(), for its owner.
 */
function bidLog(int $lotId, int $limit = 40): array {
    // kind <> 'raise': a bidder lifting their own ceiling is a private act.
    // It moved no price and outbid nobody, and shown in the ticker it reads as
    // the same bid posted twice — which is how it looked before this filter.
    // 'auto' rows DO stay: the house bidding on someone's behalf really did
    // move the price, and hiding it would make the log lie about how the
    // number got there.
    $st = db()->prepare("SELECT b.id, b.bidder_id, b.amount_cents, b.kind, b.placed_at, br.display_name
                         FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id
                         WHERE b.lot_id = ? AND b.kind <> 'raise'
                         ORDER BY b.placed_at DESC, b.id DESC LIMIT " . (int)$limit);
    $st->execute([$lotId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'     => (int)$r['id'],
            'bidder' => (int)$r['bidder_id'],
            'name'   => $r['display_name'],
            'cents'  => (int)$r['amount_cents'],
            'kind'   => $r['kind'],
            'at'     => sayTime($r['placed_at']),
        ];
    }
    return $out;
}

function currentState(): array {
    sweepClose();
    $lot = currentLotRow();
    if (!$lot) return ['lot' => null, 'lots' => lotsList(), 'now' => time(), 'board' => [], 'bids' => [], 'pool' => null];

    $winner = null;
    if ($lot['winning_bid_id']) {
        $st = db()->prepare('SELECT br.id, br.display_name, br.hat_slug, br.build_slug, br.shoe_slug, br.item_slug,
                                    b.amount_cents
                             FROM auc_bids b JOIN auc_bidders br ON br.id = b.bidder_id WHERE b.id = ?');
        $st->execute([(int)$lot['winning_bid_id']]);
        if ($w = $st->fetch()) {
            $winner = [
                'id'    => (int)$w['id'],
                'name'  => $w['display_name'],
                'cents' => (int)$w['amount_cents'],
                'spec'  => ['hat' => $w['hat_slug'], 'build' => $w['build_slug'],
                            'shoes' => $w['shoe_slug'], 'item' => $w['item_slug']],
            ];
        }
    }

    return [
        'lot'    => publicLot($lot),
        'lots'   => lotsList(),
        'now'    => time(),
        'board'  => boardOf((int)$lot['id']),
        'bids'   => bidLog((int)$lot['id']),
        'winner' => $winner,
        'pool'   => lotPool((int)$lot['id'], 'item'),
    ];
}

/**
 * The cheapest thing that changes when anything changes.
 *
 * Every open tab hits this every couple of seconds and it must stay one row
 * and no joins. The signature is the price, the bid count, the head count, the
 * status and the end time — anything that moves the board moves at least one
 * of those, and nothing that moves them leaves the board alone.
 */
function pulse(): array {
    sweepClose();
    $lot = currentLotRow();
    if (!$lot) return ['sig' => 'none', 'now' => time()];
    // Two counts, one query: how many are in the room, and how many of those
    // can actually bid. The second is in the signature because the board draws
    // "NO CARD" over a figure that cannot — without it, someone finishing card
    // setup changes the picture and no other tab ever finds out.
    $heads = db()->prepare('SELECT COUNT(*) AS n, SUM(payment_method IS NOT NULL) AS ready
                            FROM auc_bidders WHERE lot_id = ?');
    $heads->execute([(int)$lot['id']]);
    $h = $heads->fetch() ?: ['n' => 0, 'ready' => 0];
    $ends = sayTime($lot['ends_at']);
    return [
        'sig' => implode(':', [
            $lot['code'], $lot['status'], (int)$lot['current_cents'], (int)$lot['bid_count'],
            (int)$h['n'], (int)$h['ready'], (string)$lot['ends_at'], (int)$lot['extensions'],
        ]),
        'now'      => time(),
        'ends_at'  => $ends['epoch'] ?? null,
        'status'   => $lot['status'],
    ];
}

function history(): array {
    $rows = db()->query('SELECT * FROM v_auction_log LIMIT 40')->fetchAll();
    foreach ($rows as &$r) {
        $r['hammer'] = $r['hammer_cents'] === null ? null : money((int)$r['hammer_cents']);
        $r['when']   = sayTime($r['ended_at']);
        // Same rule as publicLot(): a row that has a hammer price but is
        // still 'ended' sold and has not been paid for. Derived here, not in
        // the view, so no migration is needed to correct the ledger.
        $r['awaiting_pay'] = $r['status'] === 'ended' && $r['hammer_cents'] !== null;
    }
    unset($r);            // or the next write to $r rewrites the last row
    return ['lots' => $rows];
}

/* =============================================================== ADMIN === */

function newLot(array $in): array {
    requireAdmin();
    $pdo = db();
    sweepClose();

    /*
       are live. Each has its own page, ?lot=CODE. */

    $title = trim((string)($in['title'] ?? ''));
    if (mb_strlen($title) < 2 || mb_strlen($title) > 120) fail('Give the lot a title.');
    $blurb = mb_substr(trim((string)($in['blurb'] ?? '')), 0, LOT_BLURB_MAX);

    $openBid   = toCents($in['open_bid'] ?? 0);
    $reserve   = ($in['reserve'] ?? '') === '' || $in['reserve'] === null ? null : toCents($in['reserve']);
    $bin       = ($in['bin'] ?? '') === '' || $in['bin'] === null ? null : toCents($in['bin']);
    $increment = max(1, toCents($in['increment'] ?? 1));
    $engine    = in_array($in['engine'] ?? '', ['proxy', 'plain'], true) ? $in['engine'] : 'proxy';
    $binMode   = in_array($in['bin_mode'] ?? '', ['until_first_bid', 'always'], true) ? $in['bin_mode'] : 'until_first_bid';
    $binVis    = !empty($in['bin_visible']);
    $anti      = !empty($in['antisnipe']);
    $window    = max(10, min(3600, (int)($in['antisnipe_window'] ?? 120)));
    $extend    = max(10, min(3600, (int)($in['antisnipe_extend'] ?? 120)));

    if ($reserve !== null && $reserve < $openBid) fail('A reserve below the opening bid does nothing. Raise it or clear it.');
    if ($bin !== null && $bin <= $openBid)        fail('Buy it now has to be above the opening bid.');
    if ($bin !== null && $reserve !== null && $bin < $reserve) fail('Buy it now cannot be below the reserve.');
    if ($openBid > MAX_BID_CENTS || ($bin ?? 0) > MAX_BID_CENTS) fail('That is over the ' . money(MAX_BID_CENTS) . ' ceiling.');

    $hours = (float)($in['hours'] ?? 24);
    if ($hours <= 0 || $hours > MAX_LOT_HOURS) fail('Run it for between a moment and ' . MAX_LOT_HOURS . ' hours.');
    $seconds = (int)round($hours * 3600);

    $code = lotCode();
    $pdo->prepare('INSERT INTO auc_lots
        (code, title, blurb, open_bid_cents, reserve_cents, bin_cents, bin_visible, bin_mode,
         increment_cents, engine, antisnipe, antisnipe_window, antisnipe_extend,
         status, starts_at, ends_at, current_cents)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,\'live\', NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), 0)')
        ->execute([$code, $title, $blurb, $openBid, $reserve, $bin, $binVis ? 1 : 0, $binMode,
                   $increment, $engine, $anti ? 1 : 0, $window, $extend, $seconds]);
    $id = (int)$pdo->lastInsertId();

    // The item pool, if the drawer sent one.
    if (!empty($in['items']) && is_array($in['items'])) {
        $ins = $pdo->prepare('INSERT IGNORE INTO auc_lot_options (lot_id, catalog_id)
                              SELECT ?, id FROM catalog WHERE kind = \'item\' AND slug = ?');
        foreach ($in['items'] as $slug) if (is_string($slug)) $ins->execute([$id, $slug]);
    }

    photoDir($code, true);
    audit($id, 'lot.new', ['code' => $code, 'open' => $openBid, 'reserve' => $reserve, 'bin' => $bin,
                           'engine' => $engine, 'antisnipe' => $anti, 'hours' => $hours]);
    return ['lot' => publicLot(lotById($id))];
}

/**
 * Change the live lot's settings mid-flight.
 *
 * Deliberately NARROWER than newLot(): the opening bid and the engine cannot
 * change once bidding has started, because both would retroactively rewrite
 * what an existing bid meant. Everything else is fair game — extending the
 * clock, softening the reserve, turning soft close on because the last two
 * minutes turned into a knife fight — and each change is written to the audit
 * log with the old value, so "the seller moved the goalposts" is a question
 * with an answer.
 */
function updateLot(array $in): array {
    requireAdmin();
    $pdo = db();
    $lot = currentLotRow();
    if (!$lot) fail('No lot.');
    if (!in_array($lot['status'], ['live'], true)) fail('That lot is finished.');

    $set = [];
    $arg = [];
    $was = [];

    if (array_key_exists('title', $in) && trim((string)$in['title']) !== '') {
        $set[] = 'title = ?'; $arg[] = mb_substr(trim((string)$in['title']), 0, 120); $was['title'] = $lot['title'];
    }
    if (array_key_exists('blurb', $in)) {
        $set[] = 'blurb = ?'; $arg[] = mb_substr(trim((string)$in['blurb']), 0, LOT_BLURB_MAX);
    }
    if (array_key_exists('reserve', $in)) {
        $r = ($in['reserve'] === '' || $in['reserve'] === null) ? null : toCents($in['reserve']);
        // Raising a reserve after bids have come in is the one move that is
        // straightforwardly unfair — bidders bid against a bar that then moved
        // up. Lowering it is fine and is how a seller says "alright, take it".
        if ($r !== null && $lot['reserve_cents'] !== null && $r > (int)$lot['reserve_cents'] && (int)$lot['bid_count'] > 0) {
            fail('You cannot raise the reserve once bidding has started. Lower it or clear it.');
        }
        $set[] = 'reserve_cents = ?'; $arg[] = $r; $was['reserve'] = $lot['reserve_cents'];
    }
    if (array_key_exists('bin', $in)) {
        $v = ($in['bin'] === '' || $in['bin'] === null) ? null : toCents($in['bin']);
        if ($v !== null && $v <= (int)$lot['current_cents']) fail('Buy it now has to be above the current bid.');
        $set[] = 'bin_cents = ?'; $arg[] = $v; $was['bin'] = $lot['bin_cents'];
    }
    if (array_key_exists('bin_visible', $in)) { $set[] = 'bin_visible = ?'; $arg[] = !empty($in['bin_visible']) ? 1 : 0; }
    if (array_key_exists('bin_mode', $in) && in_array($in['bin_mode'], ['until_first_bid', 'always'], true)) {
        $set[] = 'bin_mode = ?'; $arg[] = $in['bin_mode'];
    }
    if (array_key_exists('increment', $in)) { $set[] = 'increment_cents = ?'; $arg[] = max(1, toCents($in['increment'])); }
    if (array_key_exists('antisnipe', $in)) {
        $set[] = 'antisnipe = ?'; $arg[] = !empty($in['antisnipe']) ? 1 : 0; $was['antisnipe'] = (int)$lot['antisnipe'];
    }
    if (array_key_exists('antisnipe_window', $in)) { $set[] = 'antisnipe_window = ?'; $arg[] = max(10, min(3600, (int)$in['antisnipe_window'])); }
    if (array_key_exists('antisnipe_extend', $in)) { $set[] = 'antisnipe_extend = ?'; $arg[] = max(10, min(3600, (int)$in['antisnipe_extend'])); }

    // The engine can only change while nobody has bid. After that it would
    // reinterpret every max_cents already in the table.
    if (array_key_exists('engine', $in) && in_array($in['engine'], ['proxy', 'plain'], true)) {
        if ((int)$lot['bid_count'] > 0 && $in['engine'] !== $lot['engine']) {
            fail('The bidding style cannot change once bids are in.');
        }
        $set[] = 'engine = ?'; $arg[] = $in['engine'];
    }
    if (array_key_exists('open_bid', $in)) {
        if ((int)$lot['bid_count'] > 0) fail('The opening bid cannot change once bids are in.');
        $set[] = 'open_bid_cents = ?'; $arg[] = toCents($in['open_bid']);
    }

    // A RELATIVE shift of the existing end, not an absolute target — so this
    // IS cumulative and two saves of "+60" really do add two hours. (An
    // earlier comment here claimed the opposite; it was simply wrong.) What
    // actually stops a fumbled double-click is app.js clearing the field as
    // soon as the save returns, so the second press sends 0.
    //
    // Deliberately NOT the same mechanism as the anti-snipe extension in
    // placeBid(), which writes an ABSOLUTE ends_at of NOW() + extend. That
    // asymmetry has one visible consequence: shortening the clock to inside
    // the anti-snipe window lets the next bid overwrite the change.
    if (array_key_exists('extend_minutes', $in) && (int)$in['extend_minutes'] !== 0) {
        $m = max(-10080, min(10080, (int)$in['extend_minutes']));
        $set[] = 'ends_at = DATE_ADD(ends_at, INTERVAL ? MINUTE)'; $arg[] = $m; $was['ends_at'] = $lot['ends_at'];
    }

    if (!$set) return ['lot' => publicLot(lotById((int)$lot['id']))];
    $arg[] = (int)$lot['id'];
    $pdo->prepare('UPDATE auc_lots SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($arg);
    audit((int)$lot['id'], 'lot.update', ['changed' => array_keys($was) ?: 'settings', 'was' => $was]);
    return ['lot' => publicLot(lotById((int)$lot['id']))];
}

function closeLot(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot || $lot['status'] !== 'live') fail('Nothing live to close.');
    doClose((int)$lot['id'], 'admin');
    return ['lot' => publicLot(lotById((int)$lot['id']))];
}

function cancelLot(): array {
    requireAdmin();
    $lot = currentLotRow();
    if (!$lot || !in_array($lot['status'], ['live', 'draft'], true)) fail('Nothing to cancel.');
    db()->prepare("UPDATE auc_lots SET status = 'cancelled', ended_at = NOW(), winning_bid_id = NULL, sold_via = NULL
                   WHERE id = ?")->execute([(int)$lot['id']]);
    audit((int)$lot['id'], 'lot.cancel', ['price' => (int)$lot['current_cents']]);

    $st = db()->prepare('SELECT DISTINCT br.display_name, br.email FROM auc_bids b
                         JOIN auc_bidders br ON br.id = b.bidder_id WHERE b.lot_id = ?');
    $st->execute([(int)$lot['id']]);
    foreach ($st->fetchAll() as $b) {
        sendNotice((int)$lot['id'], $b['email'], 'underbidder',
            sprintf('%s has been withdrawn', $lot['title']),
            sprintf("%s, %s (%s) was pulled before it closed. Nobody was charged and no card\n"
                  . "details were kept here.\n\n%s\n", $b['display_name'], $lot['title'], $lot['code'], lotUrl($lot)));
    }
    return ['lot' => publicLot(lotById((int)$lot['id']))];
}

function barBidder(array $in): array {
    requireAdmin();
    $id = (int)($in['bidder_id'] ?? 0);
    $on = !empty($in['barred']);
    if (!$id) fail('Which bidder?');
    db()->prepare('UPDATE auc_bidders SET barred = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
    audit(null, 'bidder.bar', ['bidder' => $id, 'barred' => $on]);
    // Deliberately does NOT unwind their bids. If a barred bidder is the
    // leader, the operator's next move is to close the lot and settle with the
    // underbidder by hand, or cancel — both of which are decisions a person
    // should make, not a side effect of ticking a box.
    return ['ok' => true];
}

function retryCharge(): array {
    requireAdmin();
    $code = requestedLotCode();
    if ($code !== null) {
        $st = db()->prepare("SELECT * FROM auc_lots WHERE code = ? AND status = 'ended'");
        $st->execute([$code]);
        $lot = $st->fetch();
    } else {
        $lot = db()->query("SELECT * FROM auc_lots WHERE status = 'ended' ORDER BY ended_at DESC LIMIT 1")->fetch();
    }
    if (!$lot) fail('No unsettled lot.');
    return ['result' => settle((int)$lot['id'])];
}

/** The drawer's whole view. Admin only, and it contains what publicLot() hides. */
function adminState(): array {
    requireAdmin();
    sweepClose();
    $lot = currentLotRow();
    if (!$lot) return ['lot' => null, 'raw' => null, 'bidders' => [], 'payments' => []];

    $b = db()->prepare('SELECT id, display_name, email, payment_method IS NOT NULL AS ready,
                               card_brand, card_last4, barred, created_at,
                               (SELECT COUNT(*) FROM auc_bids x WHERE x.bidder_id = auc_bidders.id) AS bids,
                               (SELECT MAX(x.max_cents) FROM auc_bids x WHERE x.bidder_id = auc_bidders.id) AS max_cents
                        FROM auc_bidders WHERE lot_id = ? ORDER BY id');
    $b->execute([(int)$lot['id']]);

    $p = db()->prepare('SELECT kind, pay_object, amount_cents, status, last_error, recovery_url, created_at
                        FROM auc_payments WHERE lot_id = ? ORDER BY id DESC LIMIT 20');
    $p->execute([(int)$lot['id']]);

    return [
        'lot' => publicLot($lot),
        // The figures the public view withholds, for the one person entitled
        // to them.
        'raw' => [
            'reserve_cents' => $lot['reserve_cents'] === null ? null : (int)$lot['reserve_cents'],
            'bin_cents'     => $lot['bin_cents'] === null ? null : (int)$lot['bin_cents'],
            'bin_mode'      => $lot['bin_mode'],
            'engine'        => $lot['engine'],
            'open_cents'    => (int)$lot['open_bid_cents'],
            'increment_cents' => (int)$lot['increment_cents'],
            'antisnipe'     => (bool)$lot['antisnipe'],
            'antisnipe_window' => (int)$lot['antisnipe_window'],
            'antisnipe_extend' => (int)$lot['antisnipe_extend'],
        ],
        'bidders'  => $b->fetchAll(),
        'payments' => $p->fetchAll(),
        'bids'     => bidLog((int)$lot['id'], 100),
        'winner'   => adminWinner($lot),
    ];
}

/** The winner and their shipping address, for the drawer. */
function adminWinner(array $lot): ?array {
    if (!$lot['winning_bid_id']) return null;
    $st = db()->prepare('SELECT br.display_name, br.email, b.amount_cents FROM auc_bids b
                         JOIN auc_bidders br ON br.id = b.bidder_id WHERE b.id = ?');
    $st->execute([(int)$lot['winning_bid_id']]);
    $w = $st->fetch();
    if (!$w) return null;
    return ['name' => $w['display_name'], 'email' => $w['email'], 'cents' => (int)$w['amount_cents'],
            'ship' => shipFor((int)$lot['id'])];
}

/**
 * Everything that has to be true before real money moves, in one place an
 * operator can read. Returns findings rather than throwing: the point is to
 * see all of them at once, not to fix the first and rediscover the rest.
 */
function selfCheck(): array {
    requireAdmin();
    $out = [];
    $add = function (string $label, bool $ok, string $why = '') use (&$out) {
        $out[] = ['label' => $label, 'ok' => $ok, 'why' => $why];
    };

    try { db()->query('SELECT 1'); $add('Database reachable', true); }
    catch (Throwable $e) { $add('Database reachable', false, $e->getMessage()); return ['checks' => $out]; }

    foreach (['catalog', 'auc_lots', 'auc_lot_options', 'auc_bidders', 'auc_bids',
              'auc_payments', 'auc_notices', 'auc_audit'] as $t) {
        $ok = (bool)db()->query("SHOW TABLES LIKE " . db()->quote($t))->fetchColumn();
        $add('Table ' . $t, $ok, $ok ? '' : 'missing — run schema.sql');
    }
    // Asked by reading it rather than by interrogating information_schema:
    // a view that exists but whose underlying columns have drifted answers
    // "yes" to the catalogue and throws here, which is the answer that matters.
    try { db()->query('SELECT * FROM v_auction_log LIMIT 1'); $add('View v_auction_log', true); }
    catch (Throwable $e) { $add('View v_auction_log', false, 'missing or broken — re-run schema.sql'); }

    $mode = 'none';
    $add('Payments', true, 'not part of this release: setup_card answers 501 (README, "Taking money")');
    $add('Admin token changed', ADMIN_TOKEN !== 'change-me-to-something-random');
    $add('Admin password set', defined('ADMIN_PASS_HASH') && ADMIN_PASS_HASH !== '');
    $add('SITE_URL is https and ends in /',
         str_starts_with(SITE_URL, 'https://') && str_ends_with(SITE_URL, '/'), SITE_URL);
    $add('Not still on the sample database', DB_PASS !== 'change-me');  // pragma: allowlist secret


    $lot = currentLotRow();
    if ($lot) {
        $add('A lot exists', true, $lot['code'] . ' — ' . $lot['status']);
        $noCard = db()->prepare('SELECT COUNT(*) FROM auc_bidders WHERE lot_id = ? AND payment_method IS NULL');
        $noCard->execute([(int)$lot['id']]);
        $n = (int)$noCard->fetchColumn();
        $add('Registered bidders have cards', $n === 0, $n ? $n . ' registered without finishing card setup' : '');
        $add('Lot folder writable', is_dir(__DIR__ . '/lot') && is_writable(__DIR__ . '/lot'),
             is_dir(__DIR__ . '/lot') ? '' : 'lot/ does not exist');
    } else {
        $add('A lot exists', false, 'nothing to sell');
    }


    return ['checks' => $out, 'mode' => $mode];
}

/* ------------------------------------------------------- the item pool --- */

/**
 * What the pool editor draws: every item the catalogue has, and which of them
 * this lot currently offers.
 */
function poolEditor(): array {
    requireAdmin();
    $r = currentLotRow();
    if (!$r) fail('Nothing running to edit.');
    return poolEditorState('auc_lot_options', 'lot_id', (int) $r['id']);
}

/**
 * Replace the pool. Removing an item somebody is already holding is allowed
 * and changes nothing for them — the pool governs the picker, not rendering,
 * so their figure keeps whatever it was saved with. See pool.php.
 */
function setPool(array $in): array {
    requireAdmin();
    $r = currentLotRow();
    if (!$r) fail('Nothing running to edit.');
    $pool = poolReplace('auc_lot_options', 'lot_id', (int) $r['id'], (array) ($in['items'] ?? []));
    audit((int) $r['id'], 'pool.set', ['count' => count($pool)]);
    return ['pool' => $pool];
}


/* ------------------------------------------------------------------ route */

if (!$auction_is_endpoint) return;   // included by the webhook, not called

try {
    $action = $_GET['action'] ?? '';
    echo json_encode(match ($action) {
        'current'      => currentState(),
        'catalog'      => catalogAll(),
        'pulse'        => pulse(),
        'history'      => history(),
        'lots'         => ['lots' => lotsList()],
        'photos'       => ['photos' => photoList(currentLotRow()['code'] ?? null)],

        'register'     => register(body()),
        'setup_card'   => setupCard(body()),
        'me'           => me(body()),
        'bid'          => placeBid(body()),
        'buy_now'      => buyNow(body()),

        'new_lot'      => newLot(body()),
        'update_lot'   => updateLot(body()),
        'close_lot'    => closeLot(),
        'cancel_lot'   => cancelLot(),
        'bar_bidder'   => barBidder(body()),
        'retry_charge' => retryCharge(),
        'notify'       => notify(body()),
        'upload_photo' => uploadPhotos(),
        'delete_photo' => deletePhoto(body()),
        'upload_lot_video' => uploadLotVideo(),
        'delete_lot_video' => deleteLotVideo(),
        'admin_state'  => adminState(),
        'pool_editor'  => poolEditor(),
        'set_pool'     => setPool(body()),
        'ship_address' => shipAddress(body()),
        'ask_address'  => askAddress(),

        'selfcheck'    => selfCheck(),

        default        => fail('Unknown action.', 404),
    });
} catch (PayNotInRelease $e) {
    fail($e->getMessage(), 501);
} catch (Throwable $e) {
    error_log('[auction] ' . $e->getMessage());
    fail('Server error.', 500);
}
