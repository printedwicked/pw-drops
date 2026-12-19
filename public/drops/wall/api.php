<?php
/**
 * Push the Wall — API
 * ===================
 *
 * A group buy. One run of one thing. The unit price falls as the wall fills,
 * and EVERYBODY pays the final price — the person who committed first, when it
 * was still expensive, pays exactly what the person who committed last pays.
 *
 * Nobody is charged until the run closes. The obvious alternative — charge each
 * buyer at the tier in force when they commit, refund the difference later — is
 * wrong three ways: card fees on the original charge are not refunded, so every
 * price drop costs real money; a refund takes days and reads to the buyer like
 * something went wrong; and it makes committing early strictly worse than
 * committing late, which is the opposite of the behaviour this whole mechanic
 * exists to reward.
 *
 * Endpoints (all under api.php?action=…):
 *   GET  current   → the run, the ladder, the wall, the pool
 *   GET  catalog   → every available head, build, legs and item
 *   GET  pulse     → tiny change-signature for polling
 *   GET  history   → finished runs from v_wall_log
 *   POST register  → { name, email, hat, build, shoes, item, ref? } → { token }
 *   POST setup_card→ { token } → not part of this release: answers 501 (README, "Taking money")
 *   POST me        → { token } → own state and share link
 *   POST pledge    → { token, qty } → commit, change, or drop to 0 to back out
 *   POST ship_address → { token, name, line1, line2?, city, state, postal } (runs that ship)
 *
 *   POST new_run    → open a run with its tier ladder                (admin)
 *   POST update_run → title/blurb, and the ladder while it is empty  (admin)
 *   POST close_run  → settle early                                   (admin)
 *   POST cancel_run → pull it; nobody is charged                     (admin)
 *   POST bar_buyer  → { buyer_id, barred }                           (admin)
 *   POST retry_charge → { buyer_id }                                 (admin)
 *   POST notify     → re-send the notices                            (admin)
 *   GET  admin_state / selfcheck                                     (admin)
 *
 * ---------------------------------------------------------------------------
 * THE TWO RULES THIS FILE EXISTS TO ENFORCE
 *
 * 1. ONE PRICE FOR EVERYBODY. The unit price is a function of the total
 *    committed quantity and nothing else — not who you are, not when you
 *    joined, not who invited you. unitFor() is the only thing that decides it,
 *    and settle() applies the same number to every pledge in one pass.
 *
 * 2. NOBODY IS CHARGED IF THE FLOOR IS NOT REACHED. A run below its floor
 *    expires, and expiring charges nothing. That is stated up front, which is
 *    what makes "we need eleven more" a thing people act on rather than a
 *    thing they feel tricked by.
 * ---------------------------------------------------------------------------
 */

declare(strict_types=1);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    exit(json_encode(['error' => 'config.php is missing. Copy config.sample.php to config.php and fill it in.']));
}
require_once __DIR__ . '/config.php';

define('DROP_KEY',               'wall');
define('DROP_AUDIT',             'psh_audit');
define('DROP_AUDIT_FK',          'run_id');
define('DROP_AUDIT_IP_PACKED',   false);
define('DROP_SLUGS_WITH_RETIRED', true);
define('DROP_CATALOG_KEY',       'slug');
require_once __DIR__ . '/../../includes/drops/core.php';
require_once __DIR__ . '/../../includes/drops/pool.php';

define('DROP_MEDIA_DIR',   __DIR__ . '/shot');
define('DROP_MEDIA_URL',   'shot/');
define('DROP_PHOTO_MAX',   5);
define('DROP_PHOTO_BYTES', 4 * 1024 * 1024);
define('DROP_VIDEO_BYTES', 64 * 1024 * 1024);
require_once __DIR__ . '/../../includes/drops/media.php';
require_once __DIR__ . '/../../includes/drops/hidden.php';
/* While this app is hidden, reads stay open (your admin.php preview
   fetches state with plain GETs) but nothing may be CHANGED except by
   a request carrying the admin token. */
dropHiddenWrite('/drops/wall/');

$wall_is_endpoint = realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($wall_is_endpoint) header('Content-Type: application/json');

/* ============================================================== the ladder */

function tiersOf(int $runId): array {
    $st = db()->prepare('SELECT min_qty, unit_cents FROM psh_tiers WHERE run_id = ? ORDER BY min_qty');
    $st->execute([$runId]);
    return array_map(fn($t) => ['min_qty' => (int)$t['min_qty'], 'unit_cents' => (int)$t['unit_cents']],
                     $st->fetchAll());
}

/**
 * The unit price at a given total quantity: the rung with the LARGEST min_qty
 * the total has reached.
 *
 * Largest-reached rather than first-matching, so the rows do not have to be
 * contiguous or complete. An operator who writes 1/$12, 25/$9, 50/$7 gets
 * exactly what they meant with no rows in between, and one who writes them out
 * of order still gets it, because they are read sorted.
 */
function unitFor(array $tiers, int $qty): int {
    $price = $tiers ? (int)$tiers[0]['unit_cents'] : 0;
    foreach ($tiers as $t) {
        if ($qty >= (int)$t['min_qty']) $price = (int)$t['unit_cents'];
    }
    return $price;
}

/**
 * The next rung that is actually CHEAPER than the price right now, and how many
 * more units it needs. Null once there is nothing below.
 *
 * "Cheaper than now" and not merely "the next rung up the quantity list": at a
 * total of zero the next rung by quantity is the opening one, and the page
 * would announce "1 more and it drops to $12" next to a price of $12. The
 * number this returns is the one the whole mechanic runs on — it is what a
 * buyer reads before deciding to go and fetch somebody — so it has to be a
 * promise that comes true.
 */
function nextRung(array $tiers, int $qty): ?array {
    $now = unitFor($tiers, $qty);
    foreach ($tiers as $t) {
        if ((int)$t['min_qty'] > $qty && (int)$t['unit_cents'] < $now) {
            return ['at' => (int)$t['min_qty'], 'unit_cents' => (int)$t['unit_cents'],
                    'needs' => (int)$t['min_qty'] - $qty];
        }
    }
    return null;
}

function committedQty(int $runId): int {
    $st = db()->prepare("SELECT COALESCE(SUM(qty),0) FROM psh_pledges
                          WHERE run_id = ? AND status IN ('in','charged')");
    $st->execute([$runId]);
    return (int)$st->fetchColumn();
}

/* ================================================================ shipping
 *
 * A flat fee per buyer, per run — one box no matter how many they take —
 * added on top of units × closing price when the run settles. Zero means the
 * run does not ship (local pickup, or a run from before shipping existed),
 * and then no address is asked for and nothing extra is charged.
 *
 * The fee is NOT part of the ladder. The ladder is the promise that everybody
 * pays the same unit price; shipping is the same flat number for everybody
 * too, so the promise still holds.
 */

function shipCents(?array $r): int {
    return $r ? max(0, (int)($r['ship_cents'] ?? 0)) : 0;
}

/** US state / territory postal codes the address form accepts. */
function usStates(): array {
    return ['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY',
            'LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH',
            'OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY','PR','GU','VI',
            'AS','MP','AA','AE','AP'];
}

/** The buyer's saved address, or null. Tolerates rows from before the columns existed. */
function shipOf(array $b): ?array {
    $line1 = trim((string)($b['ship_line1'] ?? ''));
    if ($line1 === '') return null;
    return [
        'name'   => (string)($b['ship_name'] ?? ''),
        'line1'  => $line1,
        'line2'  => (string)($b['ship_line2'] ?? ''),
        'city'   => (string)($b['ship_city'] ?? ''),
        'state'  => (string)($b['ship_state'] ?? ''),
        'postal' => (string)($b['ship_postal'] ?? ''),
    ];
}

function shipBlock(?array $s): string {
    if (!$s) return '(no address on file)';
    return $s['name'] . "\n" . $s['line1'] . "\n" . ($s['line2'] !== '' ? $s['line2'] . "\n" : '')
         . $s['city'] . ', ' . $s['state'] . ' ' . $s['postal'];
}

/** Save or replace the buyer's shipping address. US only. */
function shipAddress(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this wall.', 403);
    $r = runById((int)$b['run_id']);
    if (!$r || !in_array($r['status'], ['open', 'locked'], true)) fail('That run is not open.');

    $f = [];
    foreach (['name' => 80, 'line1' => 120, 'line2' => 120, 'city' => 60, 'state' => 2, 'postal' => 10] as $k => $max) {
        $f[$k] = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($in[$k] ?? ''))), 0, $max);
    }
    $f['state'] = strtoupper($f['state']);
    if (mb_strlen($f['name']) < 2)   fail('Who should it be addressed to?');
    if (mb_strlen($f['line1']) < 3)  fail('The street address is missing.');
    if (mb_strlen($f['city']) < 2)   fail('The city is missing.');
    if (!in_array($f['state'], usStates(), true)) fail('Pick a US state. This run ships inside the US only.');
    if (!preg_match('/^\d{5}(-\d{4})?$/', $f['postal'])) fail('A US ZIP code — five digits.');

    db()->prepare('UPDATE psh_buyers SET ship_name = ?, ship_line1 = ?, ship_line2 = ?, ship_city = ?,
                                         ship_state = ?, ship_postal = ? WHERE id = ?')
        ->execute([$f['name'], $f['line1'], $f['line2'] !== '' ? $f['line2'] : null, $f['city'],
                   $f['state'], $f['postal'], (int)$b['id']]);
    audit((int)$r['id'], 'buyer.ship_address', ['id' => (int)$b['id'], 'state' => $f['state']]);
    $st = db()->prepare('SELECT * FROM psh_buyers WHERE id = ?');
    $st->execute([(int)$b['id']]);
    return ['buyer' => buyerSelf($st->fetch())];
}

/* ==================================================== media, with a seed
 *
 * Uploaded media lives in shot/<CODE>/, which is server-written and never
 * deployed. A run can also ship its media in the repo, under lots/<CODE>/
 * (same names: stills plus video.mp4) — used when shot/<CODE>/ has nothing,
 * so a run opened by a migration can have its clip on the page from the first
 * second without anybody uploading it through the drawer. An upload through
 * the drawer always wins.
 */

function wallSeedDir(string $code): ?string {
    if (!preg_match('/^[A-Za-z0-9_-]{2,24}$/', $code)) return null;
    $d = __DIR__ . '/lots/' . $code;
    return is_dir($d) ? $d : null;
}

function wallPhotos(string $code): array {
    $up = mediaPhotos($code);
    if ($up) return $up;
    $d = wallSeedDir($code);
    if (!$d) return [];
    $out = [];
    foreach (scandir($d) ?: [] as $f) {
        if (!preg_match('/\.(?i:png|jpe?g|webp)$/', $f)) continue;
        $out[] = ['file' => $f, 'label' => fileLabel($f, 'Untitled shot'),
                  'url' => 'lots/' . rawurlencode($code) . '/' . rawurlencode($f) . '?v=' . (int)@filemtime("$d/$f"),
                  'bytes' => (int)@filesize("$d/$f"), 'seed' => true];
    }
    usort($out, fn($a, $b) => strnatcasecmp($a['file'], $b['file']));
    return $out;
}

function wallVideo(string $code): ?array {
    $up = mediaVideo($code);
    if ($up) return $up;
    $d = wallSeedDir($code);
    if (!$d || !is_file("$d/video.mp4")) return null;
    $shots = wallPhotos($code);
    return ['url' => 'lots/' . rawurlencode($code) . '/video.mp4?v=' . (int)@filemtime("$d/video.mp4"),
            'poster' => $shots ? $shots[0]['url'] : null,
            'bytes' => (int)@filesize("$d/video.mp4"), 'seed' => true];
}

/* ================================================================= reading */

function currentRunRow(): ?array {
    $r = db()->query("SELECT * FROM psh_runs
                      WHERE status IN ('open','locked','settled','expired')
                      ORDER BY FIELD(status,'open','locked','settled','expired'), id DESC LIMIT 1")->fetch();
    return $r ?: null;
}

function runById(int $id): ?array {
    $st = db()->prepare('SELECT * FROM psh_runs WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function buyerByToken(?string $token): ?array {
    $t = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{32}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM psh_buyers WHERE token = ?');
    $st->execute([$t]);
    return $st->fetch() ?: null;
}

function buyerToken(): string { return bin2hex(random_bytes(16)); }

/** Short, typeable, and unambiguous when read aloud — no O/0, no I/1. */
function shareCode(): string {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';  // pragma: allowlist secret (an alphabet, not a key)
    do {
        $c = '';
        for ($i = 0; $i < 8; $i++) $c .= $abc[random_int(0, 31)];
        $st = db()->prepare('SELECT 1 FROM psh_buyers WHERE share_code = ?');
        $st->execute([$c]);
    } while ($st->fetchColumn());
    return $c;
}

function publicRun(?array $r): ?array {
    if (!$r) return null;
    $tiers = tiersOf((int)$r['id']);
    $qty   = committedQty((int)$r['id']);
    $unit  = $r['final_unit_cents'] !== null ? (int)$r['final_unit_cents'] : unitFor($tiers, $qty);
    $next  = nextRung($tiers, $qty);
    $now   = time();

    return [
        'id'            => (int)$r['id'],
        'code'          => $r['code'],
        'title'         => $r['title'],
        'blurb'         => $r['blurb'],
        'status'        => $r['status'],
        'tiers'         => array_map(fn($t) => $t + ['money' => money($t['unit_cents']),
                                                     'reached' => $qty >= $t['min_qty']], $tiers),
        'qty'           => $qty,
        'unit_cents'    => $unit,
        'opening_cents' => $tiers ? (int)$tiers[0]['unit_cents'] : 0,
        'best_cents'    => $tiers ? (int)$tiers[count($tiers) - 1]['unit_cents'] : 0,
        'next_rung'     => $next,
        'floor_qty'     => (int)$r['floor_qty'],
        'cap_qty'       => $r['cap_qty'] !== null ? (int)$r['cap_qty'] : null,
        'max_per_buyer' => (int)$r['max_per_buyer'],
        'floor_met'     => $qty >= (int)$r['floor_qty'],
        'needs'         => max(0, (int)$r['floor_qty'] - $qty),
        'opens_at'      => sayTime($r['opens_at']),
        'closes_at'     => sayTime($r['closes_at']),
        'closes_epoch'  => strtotime($r['closes_at'] . ' UTC'),
        'opens_epoch'   => strtotime($r['opens_at'] . ' UTC'),
        'seconds_left'  => max(0, strtotime($r['closes_at'] . ' UTC') - $now),
        'final_unit_cents' => $r['final_unit_cents'] !== null ? (int)$r['final_unit_cents'] : null,
        'final_qty'     => $r['final_qty'] !== null ? (int)$r['final_qty'] : null,
        'room_size'     => (int)db()->query('SELECT COUNT(*) FROM psh_buyers WHERE run_id = ' . (int)$r['id'])->fetchColumn(),
        'ship_cents'    => shipCents($r),
        'ship'          => shipCents($r) > 0 ? money(shipCents($r)) : null,
        'photos'        => wallPhotos($r['code']),
        'video'         => wallVideo($r['code']),
        'video_limit'   => mediaVideoLimit(),
    ];
}

/** The wall: everyone who is in, what they took, and who they brought. */
function wallOf(int $runId): array {
    $st = db()->prepare('SELECT b.id, b.display_name, b.hat_slug, b.build_slug, b.shoe_slug, b.item_slug,
                                b.payment_method IS NOT NULL AS has_card, b.referred_by,
                                COALESCE(p.qty, 0) AS qty, p.status AS pledge_status,
                                (SELECT COUNT(*) FROM psh_buyers x
                                  JOIN psh_pledges q ON q.buyer_id = x.id AND q.status IN ("in","charged")
                                 WHERE x.referred_by = b.id) AS brought
                           FROM psh_buyers b
                           LEFT JOIN psh_pledges p ON p.buyer_id = b.id
                          WHERE b.run_id = ? AND b.barred = 0
                          ORDER BY b.id');
    $st->execute([$runId]);
    $out = [];
    foreach ($st->fetchAll() as $x) {
        $out[] = [
            'id'       => (int)$x['id'],
            'name'     => $x['display_name'],
            'has_card' => (bool)$x['has_card'],
            'qty'      => (int)$x['qty'],
            'in'       => in_array((string)$x['pledge_status'], ['in', 'charged'], true),
            'brought'  => (int)$x['brought'],
            'spec'     => ['hat' => $x['hat_slug'], 'build' => $x['build_slug'],
                           'shoes' => $x['shoe_slug'], 'item' => $x['item_slug']],
        ];
    }
    return $out;
}

function currentState(): array {
    sweepRun();
    $r = currentRunRow();
    return [
        'run'  => publicRun($r),
        'now'  => time(),
        'wall' => $r ? wallOf((int)$r['id']) : [],
        'pool' => $r ? [
            'hat'   => poolFor('psh_options', 'run_id', (int)$r['id'], 'hat'),
            'build' => poolFor('psh_options', 'run_id', (int)$r['id'], 'build'),
            'shoe'  => poolFor('psh_options', 'run_id', (int)$r['id'], 'shoe'),
            'item'  => poolFor('psh_options', 'run_id', (int)$r['id'], 'item'),
        ] : null,
    ];
}

function pulse(): array {
    sweepRun();
    $r = currentRunRow();
    if (!$r) return ['sig' => 'none', 'now' => time()];
    $qty  = committedQty((int)$r['id']);
    $room = (int)db()->query('SELECT COUNT(*) FROM psh_buyers WHERE run_id = ' . (int)$r['id'])->fetchColumn();
    return [
        'sig'    => implode(':', [$r['code'], $r['status'], (string)$qty, (string)$room]),
        'status' => $r['status'],
        'qty'    => $qty,
        'unit'   => unitFor(tiersOf((int)$r['id']), $qty),
        'left'   => max(0, strtotime($r['closes_at'] . ' UTC') - time()),
        'now'    => time(),
    ];
}

function history(): array {
    return ['runs' => db()->query('SELECT * FROM v_wall_log LIMIT 30')->fetchAll()];
}

/* =============================================================== identity */

function buyerHasPledged(int $buyerId): bool {
    $st = db()->prepare("SELECT 1 FROM psh_pledges WHERE buyer_id = ? AND status IN ('in','charged') LIMIT 1");
    $st->execute([$buyerId]);
    return (bool)$st->fetchColumn();
}

function shareLink(array $b): string {
    return rtrim(SITE_URL, '/') . '/drops/wall/?r=' . rawurlencode((string)$b['share_code']);
}

function sendBuyerLink(array $b, array $r): void {
    $msg = "You are already on the wall for " . $r['title'] . " (" . $r['code'] . ").\n\n"
         . "This link is you. Open it to change your figure or how many you want:\n\n"
         . rtrim(SITE_URL, '/') . '/drops/wall/?t=' . rawurlencode((string)$b['token']) . "\n\n"
         . "Do not forward THAT one — anyone holding it is you, including for the card on file.\n\n"
         . "The link to send people is this one, and every person who joins through it pushes the\n"
         . "price down for you as well as for them:\n\n" . shareLink($b) . "\n";
    sendNotice((int)$r['id'], (string)$b['email'], 'link', 'Your link back to ' . $r['title'], $msg);
}

/**
 * Join the wall, or restyle if already on it.
 *
 * Same identity rule as every other app here: an email address is not proof of
 * identity, so a registration for an address already on the wall is answered by
 * emailing that address its link and telling the caller nothing else.
 */
function register(array $in): array {
    sweepRun();
    $r = currentRunRow();
    if (!$r) fail('No run is open right now.');
    if ($r['status'] === 'settled' || $r['status'] === 'expired') fail('That run is finished.');

    $name  = trim((string)($in['name'] ?? ''));
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if ($name === '' || mb_strlen($name) > 40) fail('A name, up to 40 characters.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');

    $hats   = poolFor('psh_options', 'run_id', (int)$r['id'], 'hat');
    $builds = poolFor('psh_options', 'run_id', (int)$r['id'], 'build');
    $shoes  = poolFor('psh_options', 'run_id', (int)$r['id'], 'shoe');
    $items  = poolFor('psh_options', 'run_id', (int)$r['id'], 'item');
    $spec = [
        'hat'   => oneOf($hats,   $in['hat'] ?? null,   $hats[0]   ?? 'trucker'),
        'build' => oneOf($builds, $in['build'] ?? null, $builds[0] ?? 'stick'),
        'shoe'  => oneOf($shoes,  $in['shoes'] ?? null, $shoes[0]  ?? 'swoopz'),
        'item'  => oneOf($items,  $in['item'] ?? null,  $items[0]  ?? 'hammer'),
    ];

    $st = db()->prepare('SELECT * FROM psh_buyers WHERE run_id = ? AND email = ?');
    $st->execute([(int)$r['id'], $email]);
    $row = $st->fetch();

    if ($row) {
        $sent = (string)($in['token'] ?? '');
        if ($sent === '' || !hash_equals((string)$row['token'], $sent)) {
            sendBuyerLink($row, $r);
            audit((int)$r['id'], 'buyer.recover', ['id' => (int)$row['id']]);
            return ['recovered' => true,
                    'message'   => 'That address is already on the wall for this run. '
                                 . 'I have emailed the link that puts you back in.'];
        }
        $locked  = buyerHasPledged((int)$row['id']);
        $newName = $locked ? (string)$row['display_name'] : $name;
        db()->prepare('UPDATE psh_buyers SET display_name = ?, hat_slug = ?, build_slug = ?,
                                             shoe_slug = ?, item_slug = ? WHERE id = ?')
            ->execute([$newName, $spec['hat'], $spec['build'], $spec['shoe'], $spec['item'], (int)$row['id']]);
        audit((int)$r['id'], 'buyer.restyle', ['id' => (int)$row['id']]);
        $f = db()->prepare('SELECT * FROM psh_buyers WHERE id = ?');
        $f->execute([(int)$row['id']]);
        return ['token' => $row['token'], 'buyer' => buyerSelf($f->fetch())];
    }

    /* Who sent them. Only credited on a FIRST registration — a returning buyer
       cannot be re-attributed by opening somebody else's link, or the counts on
       the board would be a running argument. */
    $refId = null;
    $ref = strtoupper(trim((string)($in['ref'] ?? '')));
    if (preg_match('/^[A-Z0-9]{8}$/', $ref)) {
        $rs = db()->prepare('SELECT id FROM psh_buyers WHERE share_code = ? AND run_id = ?');
        $rs->execute([$ref, (int)$r['id']]);
        $refId = $rs->fetchColumn() ?: null;
    }

    $token = buyerToken();
    $share = shareCode();
    db()->prepare('INSERT INTO psh_buyers (run_id, display_name, email, token, share_code, referred_by,
                                           hat_slug, build_slug, shoe_slug, item_slug)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([(int)$r['id'], $name, $email, $token, $share, $refId ?: null,
                   $spec['hat'], $spec['build'], $spec['shoe'], $spec['item']]);
    $id = (int)db()->lastInsertId();
    audit((int)$r['id'], 'buyer.joined', ['id' => $id, 'referred_by' => $refId]);
    $f = db()->prepare('SELECT * FROM psh_buyers WHERE id = ?');
    $f->execute([$id]);
    return ['token' => $token, 'buyer' => buyerSelf($f->fetch())];
}

function buyerSelf(array $b): array {
    $st = db()->prepare('SELECT * FROM psh_pledges WHERE buyer_id = ?');
    $st->execute([(int)$b['id']]);
    $p = $st->fetch() ?: null;

    $br = db()->prepare("SELECT COUNT(*) FROM psh_buyers x
                           JOIN psh_pledges q ON q.buyer_id = x.id AND q.status IN ('in','charged')
                          WHERE x.referred_by = ?");
    $br->execute([(int)$b['id']]);

    return [
        'id'         => (int)$b['id'],
        'name'       => $b['display_name'],
        'email'      => $b['email'],
        'has_card'   => $b['payment_method'] !== null,
        'card_brand' => $b['card_brand'],
        'card_last4' => $b['card_last4'],
        'barred'     => (bool)$b['barred'],
        'name_locked'=> buyerHasPledged((int)$b['id']),
        'qty'        => $p ? (int)$p['qty'] : 0,
        'pledge_status' => $p ? $p['status'] : null,
        'charged_cents' => $p && $p['charged_cents'] !== null ? (int)$p['charged_cents'] : null,
        'unit_cents'    => $p && $p['unit_cents'] !== null ? (int)$p['unit_cents'] : null,
        'recovery_url'  => $p['recovery_url'] ?? null,
        'ship_to'    => shipOf($b),
        'share_code' => $b['share_code'],
        'share_link' => shareLink($b),
        'brought'    => (int)$br->fetchColumn(),
        'spec'       => ['hat' => $b['hat_slug'], 'build' => $b['build_slug'],
                         'shoes' => $b['shoe_slug'], 'item' => $b['item_slug']],
    ];
}

function me(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this wall.', 403);
    return ['buyer' => buyerSelf($b)];
}

function setupCard(array $in): array {
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('Join the wall first.', 403);
    $r = runById((int)$b['run_id']);
    if (!$r || !in_array($r['status'], ['open', 'locked'], true)) fail('That run is not open.');

    $customer = $b['pay_customer'];
    if (!$customer) {
        $c = payApi('customers', ['email' => $b['email'], 'name' => $b['display_name'],
                                  'metadata' => ['run' => $r['code'], 'buyer' => (string)$b['id'], 'app' => 'wall']]);
        $customer = $c['id'];
        db()->prepare('UPDATE psh_buyers SET pay_customer = ? WHERE id = ?')->execute([$customer, (int)$b['id']]);
    }
    $s = payApi('checkout/sessions', [
        'mode' => 'setup',
        // REQUIRED in setup mode even though no money moves here.
        'currency'    => 'usd',
        'customer'    => $customer,
        'success_url' => rtrim(SITE_URL, '/') . '/drops/wall/?t=' . rawurlencode($b['token']) . '&card=1',
        'cancel_url'  => rtrim(SITE_URL, '/') . '/drops/wall/?t=' . rawurlencode($b['token']) . '&card=0',
        'metadata'    => ['run' => $r['code'], 'buyer' => (string)$b['id'], 'app' => 'wall'],
        'setup_intent_data' => ['metadata' => ['buyer' => (string)$b['id'], 'app' => 'wall']],
    ]);
    recordCharge((int)$r['id'], (int)$b['id'], 'setup_session', $s['id'] ?? null, 0, 'open');
    audit((int)$r['id'], 'card.setup_started', ['buyer' => (int)$b['id']]);
    return ['url' => $s['url']];
}

/* ================================================================ pledges */

/**
 * Commit to a quantity, change it, or drop to zero and walk away.
 *
 * Locked on the run row for the same reason Last Call locks: the decision
 * depends on the current total, so reading the total and writing the pledge
 * have to be one unit or a cap can be overshot by two people arriving together.
 *
 * Backing out is deliberately free and quiet, right up to the close. A group
 * buy where leaving is awkward is a group buy people do not join.
 */
function pledge(array $in): array {
    $pdo = db();
    $b = buyerByToken($in['token'] ?? null);
    if (!$b) fail('That link is not valid for this wall.', 403);
    if ($b['barred']) fail('You cannot take part in this run.', 403);

    $qty = (int)($in['qty'] ?? 0);
    if ($qty < 0) fail('That is not a number of things.');
    if ($qty > 0 && !$b['payment_method']) {
        fail('Put a card down first. Nothing is charged until the run closes, but the card has to '
           . 'be there for the commitment to mean anything.');
    }

    sweepRun();

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM psh_runs WHERE id = ? FOR UPDATE');
        $st->execute([(int)$b['run_id']]);
        $r = $st->fetch();
        if (!$r) { $pdo->rollBack(); fail('That run is gone.', 404); }
        if (!in_array($r['status'], ['open', 'locked'], true)) { $pdo->rollBack(); fail('That run is finished.'); }
        if (strtotime($r['opens_at'] . ' UTC') > time()) { $pdo->rollBack(); fail('It has not opened yet.'); }
        if (strtotime($r['closes_at'] . ' UTC') <= time()) {
            $pdo->rollBack(); sweepRun();
            fail('The clock ran out while that was in flight. Nothing was changed.');
        }
        if ($qty > (int)$r['max_per_buyer']) {
            $pdo->rollBack();
            fail('Up to ' . (int)$r['max_per_buyer'] . ' each on this run.');
        }
        if ($qty > 0 && shipCents($r) > 0 && !shipOf($b)) {
            $pdo->rollBack();
            fail('Add where it ships first. Nothing is charged until the run closes.');
        }

        $ps = $pdo->prepare('SELECT * FROM psh_pledges WHERE run_id = ? AND buyer_id = ?');
        $ps->execute([(int)$r['id'], (int)$b['id']]);
        $mine = $ps->fetch() ?: null;
        $was  = ($mine && in_array($mine['status'], ['in', 'charged'], true)) ? (int)$mine['qty'] : 0;

        $tot = $pdo->prepare("SELECT COALESCE(SUM(qty),0) FROM psh_pledges
                               WHERE run_id = ? AND status IN ('in','charged')");
        $tot->execute([(int)$r['id']]);
        $total = (int)$tot->fetchColumn();
        $after = $total - $was + $qty;
        $qtyBefore = $total;      // kept for the rung comparison after the commit
        $qtyAfter  = $after;

        if ($r['cap_qty'] !== null && $after > (int)$r['cap_qty']) {
            $room = max(0, (int)$r['cap_qty'] - ($total - $was));
            $pdo->rollBack();
            fail($room === 0 ? 'The wall is full.' : 'Only ' . $room . ' left on this run.');
        }

        if ($mine) {
            $pdo->prepare("UPDATE psh_pledges SET qty = ?, status = ? WHERE id = ?")
                ->execute([$qty, $qty > 0 ? 'in' : 'out', (int)$mine['id']]);
        } elseif ($qty > 0) {
            $pdo->prepare("INSERT INTO psh_pledges (run_id, buyer_id, qty, status) VALUES (?,?,?, 'in')")
                ->execute([(int)$r['id'], (int)$b['id'], $qty]);
        }

        // A full wall locks immediately, so the last unit cannot be taken twice
        // and the page can say "full" rather than pretending there is room.
        if ($r['cap_qty'] !== null && $after >= (int)$r['cap_qty']) {
            $pdo->prepare("UPDATE psh_runs SET status = 'locked' WHERE id = ? AND status = 'open'")
                ->execute([(int)$r['id']]);
        } elseif ($r['status'] === 'locked') {
            // Somebody backed out of a full wall: it is open again.
            $pdo->prepare("UPDATE psh_runs SET status = 'open' WHERE id = ? AND status = 'locked'")
                ->execute([(int)$r['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit((int)$b['run_id'], 'pledge', ['buyer' => (int)$b['id'], 'qty' => $qty]);

    $r2    = runById((int)$b['run_id']);
    $tiers = tiersOf((int)$r2['id']);
    $now   = committedQty((int)$r2['id']);
    $unit  = unitFor($tiers, $now);
    $next  = nextRung($tiers, $now);

    /* Crossing a rung is the moment the mechanic pays off, so everybody already
       on the wall is told their price just fell. It is the one notice that
       makes somebody go and fetch another buyer.
       Compared against the total BEFORE this pledge, not against "now minus my
       qty" — those differ whenever somebody is CHANGING a pledge rather than
       making one, and the difference is a mail that either never fires or fires
       for a price that did not move. */
    if (unitFor($tiers, $qtyAfter) < unitFor($tiers, $qtyBefore)) {
        try { notifyPriceFell((int)$r2['id'], unitFor($tiers, $qtyAfter), $qtyAfter); }
        catch (Throwable $e) { error_log('[wall] rung mail: ' . $e->getMessage()); }
    }

    /* the owner hears about every commitment as it happens, not only at the close:
       a new one, a change, or a back-out. Backing out stays quiet for the
       buyer; this mail goes to the owner alone. A re-submit of the same number
       changes nothing and sends nothing. A mail failure never fails the pledge. */
    if ($qty !== $was) {
        try { notifyAdminPledge($r2, $b, $was, $qty, $qtyAfter, $unit); }
        catch (Throwable $e) { error_log('[wall] admin pledge mail: ' . $e->getMessage()); }
    }

    return [
        'ok'         => true,
        'qty'        => $qty,
        'total_qty'  => $now,
        'unit_cents' => $unit,
        'unit'       => money($unit),
        'next_rung'  => $next,
        'your_total' => money($unit * $qty),
    ];
}

/* ================================================================ closing */

/** The clock ran out, or the wall filled and the clock ran out. */
function sweepRun(): void {
    $pdo = db();
    $r = $pdo->query("SELECT * FROM psh_runs
                       WHERE status IN ('open','locked') AND closes_at <= NOW() LIMIT 1")->fetch();
    if (!$r) return;
    settleRun((int)$r['id'], 'clock');
}

/**
 * Charge everybody, at one price.
 *
 * The price is computed ONCE here, from the final total, and applied to every
 * pledge in the same pass. There is deliberately no per-pledge pricing logic —
 * if there were, the promise that everybody pays the same number would depend
 * on a loop being right rather than on there being only one number.
 */
function settleRun(int $runId, string $why): void {
    $pdo = db();

    $qty   = committedQty($runId);
    $r0    = runById($runId);
    if (!$r0) return;

    if ($qty < (int)$r0['floor_qty']) {
        $g = $pdo->prepare("UPDATE psh_runs SET status = 'expired', final_qty = ?
                             WHERE id = ? AND status IN ('open','locked')");
        $g->execute([$qty, $runId]);
        if ($g->rowCount() === 1) {
            audit($runId, 'run.expired', ['qty' => $qty, 'floor' => (int)$r0['floor_qty']]);
            if (storePrepaidCols()) {
                // Off at the floor: a store-paid buyer is owed everything back.
                try {
                    $pdo->prepare("UPDATE psh_pledges SET refund_owed_cents = charged_cents
                                    WHERE run_id = ? AND status = 'charged' AND store_order_id IS NOT NULL
                                      AND refund_owed_cents IS NULL")->execute([$runId]);
                } catch (Throwable $e) {
                    error_log('[wall] expire prepaid: ' . $e->getMessage());
                }
            }
            finishNotices($runId);
        }
        return;
    }

    $tiers = tiersOf($runId);
    $unit  = unitFor($tiers, $qty);

    $g = $pdo->prepare("UPDATE psh_runs SET status = 'settled', final_unit_cents = ?, final_qty = ?,
                                            settled_at = NOW()
                         WHERE id = ? AND status IN ('open','locked')");
    $g->execute([$unit, $qty, $runId]);
    if ($g->rowCount() !== 1) return;          // somebody else settled it first

    audit($runId, 'run.settled', ['why' => $why, 'qty' => $qty, 'unit' => $unit]);

    $r = runById($runId);
    $st = $pdo->prepare("SELECT p.*, b.pay_customer, b.payment_method, b.email, b.display_name
                           FROM psh_pledges p JOIN psh_buyers b ON b.id = p.buyer_id
                          WHERE p.run_id = ? AND p.status = 'in' AND b.barred = 0");
    $st->execute([$runId]);
    foreach ($st->fetchAll() as $p) {
        chargePledge($r, $p, $unit);
    }
    settlePrepaid($r, $unit);
    finishNotices($runId);
}

/* ======================================================= paid via the store
 *
 * A buyer who bought the run's piece in the shop is moved onto the wall as a
 * pledge already 'charged', with no card and store_order_id set. settleRun()
 * only charges 'in', so it is never charged; here it gets the one closing
 * price like everybody else and the difference it overpaid is RECORDED as
 * refund_owed_cents. Code never issues that refund: it is listed for the owner in
 * the close notice. Without psh_pledges.store_order_id and refund_owed_cents
 * (not in schema/schema.sql) this is a no-op.
 */
function storePrepaidCols(): bool {
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool)db()->query("SHOW COLUMNS FROM psh_pledges LIKE 'refund_owed_cents'")->fetch();
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

function settlePrepaid(array $r, int $unit): void {
    if (!storePrepaidCols()) return;
    try {
        $st = db()->prepare("SELECT id, buyer_id, qty, charged_cents, store_order_id FROM psh_pledges
                              WHERE run_id = ? AND status = 'charged' AND store_order_id IS NOT NULL
                                AND refund_owed_cents IS NULL");
        $st->execute([(int)$r['id']]);
        foreach ($st->fetchAll() as $p) {
            $due  = $unit * (int)$p['qty'] + ((int)$p['qty'] > 0 ? shipCents($r) : 0);
            $owed = max(0, (int)$p['charged_cents'] - $due);
            db()->prepare('UPDATE psh_pledges SET unit_cents = ?, refund_owed_cents = ?
                            WHERE id = ? AND refund_owed_cents IS NULL')
                ->execute([$unit, $owed, (int)$p['id']]);
            audit((int)$r['id'], 'refund.owed', ['buyer' => (int)$p['buyer_id'], 'pledge' => (int)$p['id'],
                  'store_order' => (int)$p['store_order_id'], 'paid' => (int)$p['charged_cents'],
                  'due' => $due, 'owed' => $owed]);
        }
    } catch (Throwable $e) {
        error_log('[wall] settle prepaid: ' . $e->getMessage());
    }
}

// One admin-notice line for a store-paid pledge. NULL refund_owed_cents means
// the close step failed to compute it: say so rather than print $0.00.
function owedLine(array $p): string {
    $owed = $p['refund_owed_cents'] === null
        ? 'REFUND OWED: NOT COMPUTED, check the log'
        : 'REFUND OWED ' . money((int)$p['refund_owed_cents']);
    return "\n---- " . $p['display_name'] . ' <' . $p['email'] . '> — store order #'
         . (int)$p['store_order_id'] . ' paid ' . money((int)$p['charged_cents'])
         . ' — ' . $owed . " (not issued: refund it in the payment provider, then tell them)\n";
}

function chargePledge(array $r, array $p, int $unit): void {
    // One flat shipping fee per buyer on top of the units. The unit price is
    // still the one number everybody pays; shipping is the same for everybody.
    $amount = $unit * (int)$p['qty'] + ((int)$p['qty'] > 0 ? shipCents($r) : 0);
    $pdo = db();

    // Idempotent: only a pledge still 'in' is charged, and it stops being 'in'
    // the moment the attempt resolves either way.
    if ($amount <= 0 || !$p['pay_customer'] || !$p['payment_method']) {
        $pdo->prepare("UPDATE psh_pledges SET status = 'failed', unit_cents = ? WHERE id = ? AND status = 'in'")
            ->execute([$unit, (int)$p['id']]);
        recordCharge((int)$r['id'], (int)$p['buyer_id'], 'nocard', null, $amount, 'failed');
        return;
    }

    $pi = payApi('payment_intents', [
        'amount'         => $amount,
        'currency'       => 'usd',
        'customer'       => (string)$p['pay_customer'],
        'payment_method' => (string)$p['payment_method'],
        'off_session'    => 'true',
        'confirm'        => 'true',
        'description'    => 'Push the Wall ' . $r['code'] . ' — ' . $r['title']
                            . ' x' . (int)$p['qty']
                            . (shipCents($r) > 0 ? ' + ' . money(shipCents($r)) . ' shipping' : ''),
        'metadata'       => ['run' => $r['code'], 'buyer' => (string)$p['buyer_id'],
                             'pledge' => (string)$p['id'], 'app' => 'wall'],
    ], 'POST', true, 'psh-' . $r['code'] . '-' . (int)$p['id']);

    if (isset($pi['__error'])) {
        $rec = recoveryLink($r, (int)$p['buyer_id'], $amount, (int)$p['qty']);
        $pdo->prepare("UPDATE psh_pledges SET status = 'failed', unit_cents = ?, charged_cents = ?,
                                              recovery_url = ? WHERE id = ? AND status = 'in'")
            ->execute([$unit, $amount, $rec, (int)$p['id']]);
        recordCharge((int)$r['id'], (int)$p['buyer_id'], 'payment_intent', null, $amount, 'failed',
                     $pi['__error']['message'] ?? 'declined');
        audit((int)$r['id'], 'charge.failed', ['buyer' => (int)$p['buyer_id']]);
        return;
    }

    $status = (string)($pi['status'] ?? 'unknown');
    recordCharge((int)$r['id'], (int)$p['buyer_id'], 'payment_intent', $pi['id'] ?? null, $amount, $status);
    if ($status === 'succeeded') {
        $pdo->prepare("UPDATE psh_pledges SET status = 'charged', unit_cents = ?, charged_cents = ?,
                                              payment_intent = ? WHERE id = ? AND status = 'in'")
            ->execute([$unit, $amount, $pi['id'] ?? null, (int)$p['id']]);
        audit((int)$r['id'], 'charge.paid', ['buyer' => (int)$p['buyer_id'], 'cents' => $amount]);
        return;
    }
    $rec = recoveryLink($r, (int)$p['buyer_id'], $amount, (int)$p['qty']);
    $pdo->prepare("UPDATE psh_pledges SET status = 'failed', unit_cents = ?, charged_cents = ?,
                                          payment_intent = ?, recovery_url = ?
                    WHERE id = ? AND status = 'in'")
        ->execute([$unit, $amount, $pi['id'] ?? null, $rec, (int)$p['id']]);
}

function recoveryLink(array $r, int $buyerId, int $amount, int $qty): ?string {
    try {
        $price = payApi('prices', [
            'currency'           => 'usd',
            'unit_amount'        => $amount,
            'product_data[name]' => 'Push the Wall ' . $r['code'] . ' — ' . $r['title'] . ' x' . $qty
                                    . (shipCents($r) > 0 ? ' + shipping' : ''),
        ]);
        $link = payApi('payment_links', [
            'line_items[0][price]'    => $price['id'],
            'line_items[0][quantity]' => 1,
            'metadata[run]'           => $r['code'],
            'metadata[buyer]'         => (string)$buyerId,
            'metadata[app]'           => 'wall',
        ]);
        recordCharge((int)$r['id'], $buyerId, 'link', $link['id'] ?? null, $amount, 'open');
        return $link['url'] ?? null;
    } catch (Throwable $e) {
        error_log('[wall] recovery link: ' . $e->getMessage());
        return null;
    }
}

function recordCharge(?int $runId, ?int $buyerId, string $object, ?string $ref, int $amount,
                      string $status, ?string $note = null): void {
    try {
        db()->prepare('INSERT INTO psh_payments (run_id, buyer_id, object, ref, amount_cents, status)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$runId, $buyerId, $object, $ref, $amount,
                       $note ? substr($status . ': ' . $note, 0, 32) : $status]);
    } catch (Throwable $e) {
        error_log('[wall] recordCharge: ' . $e->getMessage());
    }
}

/* ================================================================ notices */

function sendNotice(?int $runId, string $to, string $role, string $subject, string $msg,
                    ?string $replyTo = null): void {
    $ok = dropMail($to, $subject, $msg, $replyTo);
    try {
        db()->prepare('INSERT INTO psh_notices (run_id, to_email, role, subject, body, ok)
                       VALUES (?,?,?,?,?,?)')
            ->execute([$runId, $to, $role, $subject, $msg, $ok ? 1 : 0]);
    } catch (Throwable $e) {
        error_log('[wall] notice row: ' . $e->getMessage());
    }
}

/**
 * The price just fell for everybody already on the wall.
 *
 * Their own new total goes in, because "the price fell" is abstract and "you
 * now owe $63 instead of $81" is not. So does their share link, because the
 * moment somebody has just been handed money is the moment they are most
 * willing to go and find the next person.
 */
function notifyPriceFell(int $runId, int $unit, int $qty): void {
    $r = runById($runId);
    if (!$r) return;
    $tiers = tiersOf($runId);
    $next  = nextRung($tiers, $qty);

    $st = db()->prepare("SELECT b.*, p.qty FROM psh_buyers b
                           JOIN psh_pledges p ON p.buyer_id = b.id AND p.status = 'in'
                          WHERE b.run_id = ? AND b.barred = 0");
    $st->execute([$runId]);
    foreach ($st->fetchAll() as $b) {
        $msg = "The wall just moved. " . $r['title'] . " is now " . money($unit) . " each.\n\n"
             . "You are down for " . (int)$b['qty'] . ", so your total is "
             . money($unit * (int)$b['qty']) . ". Nothing has been charged — everybody is charged "
             . "once,\nat the end, at whatever price the wall finishes on.\n\n";
        $msg .= $next
            ? $next['needs'] . " more and it drops again, to " . money($next['unit_cents'])
              . " each.\n\nYour link — every person who joins through it pushes the price down for "
              . "you too:\n\n" . shareLink($b) . "\n"
            : "That is the bottom rung. It does not get cheaper than this.\n";
        sendNotice($runId, (string)$b['email'], 'rung',
                   $r['title'] . ' is down to ' . money($unit) . ' each', $msg);
    }
}

function finishNotices(int $runId): void {
    $pdo = db();
    $g = $pdo->prepare('UPDATE psh_runs SET notices_sent = 1 WHERE id = ? AND notices_sent = 0');
    $g->execute([$runId]);
    if ($g->rowCount() !== 1) return;

    try {
        $r = runById($runId);
        if (!$r) return;
        if ($r['status'] === 'expired') {
            $pre = storePrepaidCols();
            $st = $pdo->prepare("SELECT b.email, b.display_name, COALESCE(p.qty,0) qty, p.charged_cents"
                                . ($pre ? ', p.store_order_id, p.refund_owed_cents' : '') . "
                                   FROM psh_buyers b LEFT JOIN psh_pledges p ON p.buyer_id = b.id
                                  WHERE b.run_id = ?");
            $st->execute([$runId]);
            $owedList = '';
            foreach ($st->fetchAll() as $b) {
                // Paid through the store: "nobody was charged" is not true for
                // them. No mail; listed for the owner with the full refund owed.
                if (!empty($b['store_order_id'])) {
                    $owedList .= owedLine($b);
                    continue;
                }
                $msg = $r['title'] . " needed " . (int)$r['floor_qty'] . " and finished on "
                     . (int)$r['final_qty'] . ", so the run is off.\n\n"
                     . "NOBODY WAS CHARGED. That was the deal from the start, and it is the whole\n"
                     . "reason it is safe to commit to one of these early.\n\n"
                     . "If you want it anyway, tell me — enough people saying so is how the next one\n"
                     . "gets opened.\n";
                sendNotice($runId, (string)$b['email'], 'expired',
                           $r['title'] . ' did not reach its floor', $msg);
            }
            notifyAdmin($runId, 'Expired at ' . (int)$r['final_qty'] . ' of ' . (int)$r['floor_qty'] . '.',
                        $owedList !== '' ? "\n==== PAID THROUGH THE STORE — refund owed IN FULL, nothing issued ====\n" . $owedList : '');
            return;
        }

        $unit = (int)$r['final_unit_cents'];
        $ship = shipCents($r);
        $pre = storePrepaidCols();
        $st = $pdo->prepare("SELECT b.*, p.qty, p.status, p.recovery_url, p.charged_cents"
                            . ($pre ? ', p.store_order_id, p.refund_owed_cents' : '') . "
                               FROM psh_pledges p JOIN psh_buyers b ON b.id = p.buyer_id
                              WHERE p.run_id = ? AND p.status IN ('charged','failed')");
        $st->execute([$runId]);
        $owedList = '';
        foreach ($st->fetchAll() as $p) {
            // Paid through the store: no "Charged" mail (it was not charged
            // here, and a refund is owed). the owner handles that buyer by hand.
            if (!empty($p['store_order_id'])) {
                $owedList .= owedLine($p);
                continue;
            }
            $opening = tiersOf($runId)[0]['unit_cents'] ?? $unit;
            $saved   = max(0, ($opening - $unit) * (int)$p['qty']);
            $msg = $r['title'] . " closed at " . (int)$r['final_qty'] . " units, which put the price at "
                 . money($unit) . " each.\n\n"
                 . "You took " . (int)$p['qty'] . ", so that is " . money($unit * (int)$p['qty'])
                 . ($ship > 0 ? ", plus " . money($ship) . " shipping — " . money($unit * (int)$p['qty'] + $ship)
                              . " in all.\n\nShipping to:\n" . shipBlock(shipOf($p)) . "\n\n" : ".\n\n");
            if ($saved > 0) {
                $msg .= "It opened at " . money($opening) . " each. Everybody pays the closing price, "
                      . "including\nwhoever committed first — so you are " . money($saved)
                      . " better off than the day you joined.\n\n";
            }
            $msg .= $p['status'] === 'charged'
                ? "Charged. Nothing else to do.\n"
                : "The charge did not go through — cards often want their owner present for a payment\n"
                  . "they did not start. Finish it here:\n\n" . ($p['recovery_url'] ?: '(ask me for a link)') . "\n";
            sendNotice($runId, (string)$p['email'], $p['status'] === 'charged' ? 'settled' : 'unpaid',
                       $r['title'] . ' closed at ' . money($unit) . ' each', $msg);
        }
        $paid = (int)$pdo->query("SELECT COUNT(*) FROM psh_pledges WHERE run_id = " . $runId
                                 . " AND status = 'charged'")->fetchColumn();
        $bad  = (int)$pdo->query("SELECT COUNT(*) FROM psh_pledges WHERE run_id = " . $runId
                                 . " AND status = 'failed'")->fetchColumn();
        $extra = '';
        if ($ship > 0) {
            $sl = $pdo->prepare("SELECT b.*, p.qty, p.status FROM psh_pledges p JOIN psh_buyers b ON b.id = p.buyer_id
                                  WHERE p.run_id = ? AND p.status IN ('charged','failed') ORDER BY b.id");
            $sl->execute([$runId]);
            foreach ($sl->fetchAll() as $x) {
                $extra .= "\n---- " . (int)$x['qty'] . ' x — ' . $x['display_name'] . ' <' . $x['email'] . '> — '
                        . strtoupper((string)$x['status']) . "\n" . shipBlock(shipOf($x)) . "\n";
            }
        }
        if ($owedList !== '') {
            $extra .= "\n==== PAID THROUGH THE STORE — refunds owed, nothing issued ====\n" . $owedList;
        }
        notifyAdmin($runId, 'Settled at ' . money($unit) . ' x ' . (int)$r['final_qty']
                          . ' units. ' . $paid . ' charged, ' . $bad . ' failed.', $extra);
    } catch (Throwable $e) {
        error_log('[wall] settle notices: ' . $e->getMessage());
    }
}

/**
 * One buyer's committed qty just changed: tell the owner who, by how much, and
 * where the wall stands now. Plain ASCII; the name is the buyer's own text, so
 * line breaks are flattened before it goes near a subject header.
 */
function notifyAdminPledge(array $r, array $b, int $was, int $qty, int $qtyAfter, int $unit): void {
    $name = trim(preg_replace('/[\r\n\t]+/', ' ', (string)($b['display_name'] ?? ''))) ?: '(no name)';
    $line = $was === 0 ? 'New commitment: ' . $name . ' x ' . $qty
          : ($qty === 0 ? 'Backed out: ' . $name . ' (was ' . $was . ')'
                        : 'Changed: ' . $name . ' ' . $was . ' -> ' . $qty);
    $when = sayTime($r['closes_at'] ?? null);
    $extra = 'Buyer: ' . $name . ' <' . preg_replace('/[\r\n]+/', '', (string)($b['email'] ?? '')) . ">\n"
           . 'Qty: ' . $qty . ($was !== $qty && $was > 0 ? ' (was ' . $was . ')' : '') . "\n"
           . 'Run total now: ' . $qtyAfter
           . ' (floor ' . (int)$r['floor_qty']
           . ', cap ' . ($r['cap_qty'] !== null ? (int)$r['cap_qty'] : 'none') . ")\n"
           . 'Unit price now: ' . money($unit) . "\n"
           . 'Closes: ' . ($when['long'] ?? ((string)($r['closes_at'] ?? '?') . ' UTC')) . "\n";
    notifyAdmin((int)$r['id'], $line, $extra, '');
}

/** $label heads the $extra block; '' leaves it unlabelled. */
function notifyAdmin(int $runId, string $line, string $extra = '', string $label = 'Ship list'): void {
    $r = runById($runId);
    $msg = $line . "\n\n" . ($extra !== '' ? ($label !== '' ? $label . ":\n" : '') . $extra . "\n" : '')
         . 'Run: ' . ($r['code'] ?? '?') . ' — ' . ($r['title'] ?? '?') . "\n"
         . 'Admin: ' . rtrim(SITE_URL, '/') . "/drops/wall/admin.php\n";
    sendNotice($runId, ADMIN_EMAIL, 'admin', '[push the wall] ' . $line, $msg);
}

function notify(array $in): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('No run to notify about.');
    if (in_array($r['status'], ['open', 'locked'], true)) fail('That run has not finished yet.');
    db()->prepare('UPDATE psh_runs SET notices_sent = 0 WHERE id = ?')->execute([(int)$r['id']]);
    finishNotices((int)$r['id']);
    return ['ok' => true];
}

/* ================================================================== admin */

function runCode(): string {
    $n = (int)db()->query('SELECT COUNT(*) FROM psh_runs')->fetchColumn();
    do {
        $n++;
        $code = sprintf('PW%04d', $n);
        $st = db()->prepare('SELECT 1 FROM psh_runs WHERE code = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}

/**
 * Open a run.
 *
 * The ladder arrives as [{qty, price}, …]. It is sorted, de-duplicated and
 * checked for the one thing that would make the page lie: a rung that is not
 * cheaper than the one before it. A ladder that goes back up would show "12
 * more and it drops to $14" next to a current price of $11.
 */
function newRun(array $in): array {
    requireAdmin();
    $rows = is_array($in['tiers'] ?? null) ? $in['tiers'] : [];
    $tiers = [];
    foreach ($rows as $t) {
        $q = (int)($t['qty'] ?? 0);
        $p = toCents($t['price'] ?? 0);
        if ($q < 1 || $p <= 0) continue;
        $tiers[$q] = $p;                      // a repeated quantity keeps the last one
    }
    ksort($tiers);
    if (count($tiers) < 1) fail('At least one price rung: a quantity and a unit price.');
    if (!isset($tiers[array_key_first($tiers)]) || array_key_first($tiers) > 1) {
        // The opening price has to cover the very first unit, or unitFor() has
        // nothing to answer with at qty 1 and the page shows a price nobody can buy at.
        fail('The first rung has to start at 1, so there is an opening price.');
    }
    $last = null;
    foreach ($tiers as $q => $p) {
        if ($last !== null && $p >= $last) {
            fail('Rung ' . $q . ' at ' . money($p) . ' is not cheaper than the one before it. '
               . 'The price has to fall as the wall fills, or the whole thing reads as a lie.');
        }
        $last = $p;
    }

    $floor = max(1, (int)($in['floor_qty'] ?? 1));
    $cap   = ($in['cap_qty'] ?? '') === '' ? null : max(1, (int)$in['cap_qty']);
    if ($cap !== null && $cap < $floor) fail('The cap cannot be below the floor.');
    $maxEach = max(1, min(999, (int)($in['max_per_buyer'] ?? 5)));
    $hours   = max(1, min(2160, (int)($in['hours'] ?? 168)));
    $shipC   = max(0, toCents($in['ship'] ?? 0));
    $opensIn = max(0, min(30 * 86400, (int)($in['opens_in'] ?? 0)));

    $pdo = db();
    $pdo->prepare("UPDATE psh_runs SET status = 'cancelled' WHERE status IN ('open','locked')")->execute();

    $code = runCode();
    $pdo->prepare('INSERT INTO psh_runs (code, title, blurb, floor_qty, cap_qty, max_per_buyer,
                                         ship_cents, opens_at, closes_at)
                   VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$code, trim((string)($in['title'] ?? '')) ?: 'Untitled run',
                   mb_substr(trim((string)($in['blurb'] ?? '')), 0, 400),
                   $floor, $cap, $maxEach, $shipC,
                   gmdate('Y-m-d H:i:s', time() + $opensIn),
                   gmdate('Y-m-d H:i:s', time() + $opensIn + $hours * 3600)]);
    $id = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare('INSERT INTO psh_tiers (run_id, min_qty, unit_cents) VALUES (?,?,?)');
    foreach ($tiers as $q => $p) $ins->execute([$id, $q, $p]);

    $slugs = is_array($in['pool'] ?? null) ? $in['pool'] : [];
    if ($slugs) {
        $po = $pdo->prepare('INSERT IGNORE INTO psh_options (run_id, catalog_id)
                             SELECT ?, id FROM catalog WHERE slug = ?');
        foreach ($slugs as $s) $po->execute([$id, (string)$s]);
    }

    audit($id, 'run.opened', ['code' => $code, 'floor' => $floor, 'cap' => $cap,
                              'rungs' => count($tiers)]);
    return ['run' => publicRun(runById($id))];
}

/**
 * Change the live run.
 *
 * The ladder, the floor and the cap can only change while the wall is EMPTY.
 * Once somebody has committed, those are the terms they committed under, and a
 * group buy whose floor moves after people join is a group buy nobody joins
 * twice. Title, blurb and the clock stay editable — a longer clock only ever
 * helps a run that needs more people.
 */
function updateRun(array $in): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('No run is open.');
    if (!in_array($r['status'], ['open', 'locked'], true)) fail('That run is finished.');
    $qty = committedQty((int)$r['id']);

    $sets = []; $args = [];
    if (array_key_exists('title', $in)) { $sets[] = 'title = ?'; $args[] = trim((string)$in['title']) ?: $r['title']; }
    if (array_key_exists('blurb', $in)) { $sets[] = 'blurb = ?'; $args[] = mb_substr(trim((string)$in['blurb']), 0, 400); }
    if (!empty($in['hours'])) {
        $h = max(1, min(2160, (int)$in['hours']));
        $new = gmdate('Y-m-d H:i:s', strtotime($r['opens_at'] . ' UTC') + $h * 3600);
        if ($qty > 0 && strtotime($new . ' UTC') < strtotime($r['closes_at'] . ' UTC')) {
            fail('With people already committed the clock can be extended but not shortened.');
        }
        $sets[] = 'closes_at = ?'; $args[] = $new;
    }
    if ($qty === 0) {
        if (!empty($in['floor_qty']))     { $sets[] = 'floor_qty = ?';     $args[] = max(1, (int)$in['floor_qty']); }
        if (array_key_exists('cap_qty', $in)) {
            $sets[] = 'cap_qty = ?'; $args[] = ($in['cap_qty'] === '' || $in['cap_qty'] === null)
                                               ? null : max(1, (int)$in['cap_qty']);
        }
        if (!empty($in['max_per_buyer'])) { $sets[] = 'max_per_buyer = ?'; $args[] = max(1, (int)$in['max_per_buyer']); }
        if (array_key_exists('ship', $in)) { $sets[] = 'ship_cents = ?'; $args[] = max(0, toCents($in['ship'] ?: 0)); }
    } elseif (array_intersect(array_keys($in), ['floor_qty','cap_qty','max_per_buyer','tiers','ship'])) {
        fail('People have already committed. The floor, the cap and the price ladder are the terms '
           . 'they committed under and cannot move. The clock can still be extended.');
    }

    if (!$sets) fail('Nothing to change.');
    $args[] = (int)$r['id'];
    db()->prepare('UPDATE psh_runs SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
    audit((int)$r['id'], 'run.updated', ['committed' => $qty]);
    return ['run' => publicRun(runById((int)$r['id']))];
}

function closeNow(): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('No run is open.');
    if (!in_array($r['status'], ['open', 'locked'], true)) fail('Already finished.');
    settleRun((int)$r['id'], 'admin');
    return ['run' => publicRun(runById((int)$r['id']))];
}

function cancelRun(): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('No run is open.');
    if (!in_array($r['status'], ['open', 'locked'], true)) fail('That run is finished. Refund in the payment provider.');
    db()->prepare("UPDATE psh_runs SET status = 'cancelled' WHERE id = ?")->execute([(int)$r['id']]);
    audit((int)$r['id'], 'run.cancelled', []);
    return ['ok' => true];
}

function barBuyer(array $in): array {
    requireAdmin();
    $id = (int)($in['buyer_id'] ?? 0);
    if (!$id) fail('Which buyer?');
    db()->prepare('UPDATE psh_buyers SET barred = ? WHERE id = ?')
        ->execute([!empty($in['barred']) ? 1 : 0, $id]);
    audit(null, 'buyer.barred', ['id' => $id, 'barred' => !empty($in['barred'])]);
    return ['ok' => true];
}

function retryCharge(array $in): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r || $r['final_unit_cents'] === null) fail('Nothing settled to charge.');
    $id = (int)($in['buyer_id'] ?? 0);
    $st = db()->prepare("SELECT p.*, b.pay_customer, b.payment_method, b.email, b.display_name
                           FROM psh_pledges p JOIN psh_buyers b ON b.id = p.buyer_id
                          WHERE p.run_id = ? " . ($id ? 'AND p.buyer_id = ?' : "AND p.status = 'failed'"));
    $st->execute($id ? [(int)$r['id'], $id] : [(int)$r['id']]);
    $n = 0;
    foreach ($st->fetchAll() as $p) {
        // Put it back to 'in' so chargePledge's idempotency guard lets it run.
        db()->prepare("UPDATE psh_pledges SET status = 'in' WHERE id = ? AND status = 'failed'")
            ->execute([(int)$p['id']]);
        $p['status'] = 'in';
        chargePledge($r, $p, (int)$r['final_unit_cents']);
        $n++;
    }
    return ['retried' => $n];
}

function adminState(): array {
    requireAdmin();
    sweepRun();
    $r = currentRunRow();
    $out = ['run' => publicRun($r), 'pay_mode' => payMode(), 'now' => time()];
    if ($r) {
        $b = db()->prepare("SELECT b.id, b.display_name, b.email, b.barred, b.card_brand, b.card_last4,
                                   b.payment_method IS NOT NULL AS ready, b.share_code, b.created_at,
                                   b.ship_name, b.ship_line1, b.ship_line2, b.ship_city, b.ship_state, b.ship_postal,
                                   COALESCE(p.qty,0) qty, p.status pledge_status, p.charged_cents,
                                   (SELECT display_name FROM psh_buyers z WHERE z.id = b.referred_by) AS invited_by,
                                   (SELECT COUNT(*) FROM psh_buyers x
                                     JOIN psh_pledges q ON q.buyer_id = x.id AND q.status IN ('in','charged')
                                    WHERE x.referred_by = b.id) AS brought
                              FROM psh_buyers b LEFT JOIN psh_pledges p ON p.buyer_id = b.id
                             WHERE b.run_id = ? ORDER BY b.id");
        $b->execute([(int)$r['id']]);
        $out['buyers'] = $b->fetchAll();

        foreach (['payments' => 'SELECT object, ref, amount_cents, status, created_at FROM psh_payments WHERE run_id = ? ORDER BY id DESC LIMIT 40',
                  'notices'  => 'SELECT to_email, role, subject, ok, created_at FROM psh_notices WHERE run_id = ? ORDER BY id DESC LIMIT 40',
                  'audit'    => 'SELECT action, detail, created_at FROM psh_audit WHERE run_id = ? ORDER BY id DESC LIMIT 40'] as $k => $q) {
            $s = db()->prepare($q); $s->execute([(int)$r['id']]); $out[$k] = $s->fetchAll();
        }
    }
    $out['catalog'] = catalogAll();
    return $out;
}

function selfCheck(): array {
    requireAdmin();
    $rows = [];
    $add = function (string $what, bool $ok, string $note = '') use (&$rows) {
        $rows[] = ['check' => $what, 'ok' => $ok, 'note' => $note];
    };

    $add('PHP is 8.1 or newer', PHP_VERSION_ID >= 80100, PHP_VERSION);
    try { db()->query('SELECT 1'); $add('The database answers', true); }
    catch (Throwable $e) { $add('The database answers', false, $e->getMessage()); }
    foreach (['psh_runs','psh_tiers','psh_buyers','psh_pledges','psh_options','psh_notices','psh_payments','psh_audit'] as $t) {
        try { db()->query('SELECT 1 FROM ' . $t . ' LIMIT 1'); $add('Table ' . $t . ' exists', true); }
        catch (Throwable $e) { $add('Table ' . $t . ' exists', false, 'run schema.sql'); }
    }
    try {
        $n = (int)db()->query('SELECT COUNT(*) FROM catalog WHERE retired = 0')->fetchColumn();
        $add('The shared catalog has figure pieces', $n > 0, $n . ' pieces');
    } catch (Throwable $e) { $add('The shared catalog has figure pieces', false, $e->getMessage()); }

    $add('Both clocks are on UTC', date_default_timezone_get() === 'UTC'
         && (string)db()->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00');
    $add('Payments', true, 'not part of this release: setup_card answers 501 (README, "Taking money")');
    $add('The admin token is not the sample', defined('ADMIN_TOKEN') && strlen(ADMIN_TOKEN) >= 16
         && ADMIN_TOKEN !== 'change-me');
    $add('SITE_URL is https', str_starts_with(SITE_URL, 'https://'), SITE_URL);
    $add('The shared core is loaded', defined('DROPS_CORE'), DROPS_CORE ?? '');
    $add('The shared media helpers are loaded', defined('DROPS_MEDIA'), DROPS_MEDIA ?? '');
    $add('The media folder is writable',
         (is_dir(DROP_MEDIA_DIR) && is_writable(DROP_MEDIA_DIR)) || is_writable(dirname(DROP_MEDIA_DIR)),
         DROP_MEDIA_DIR);

    /* The ladder is the whole app, so it is exercised rather than trusted.
       1/$12, 25/$9, 50/$7: below 25 is $12, exactly 25 is $9, 49 is still $9,
       50 and anything above is $7. */
    $t = [['min_qty' => 1, 'unit_cents' => 1200], ['min_qty' => 25, 'unit_cents' => 900],
          ['min_qty' => 50, 'unit_cents' => 700]];
    $ok = unitFor($t, 1) === 1200 && unitFor($t, 24) === 1200 && unitFor($t, 25) === 900
       && unitFor($t, 49) === 900 && unitFor($t, 50) === 700 && unitFor($t, 999) === 700;
    $n1 = nextRung($t, 10);
    $add('The tier ladder computes correctly',
         $ok && $n1 && $n1['at'] === 25 && $n1['needs'] === 15 && nextRung($t, 60) === null,
         '1/$12, 25/$9, 50/$7 — 24 pays $12, 25 pays $9, 50 pays $7');

    $r = currentRunRow();
    if ($r) {
        $add('A run is open', in_array($r['status'], ['open','locked'], true), $r['code'] . ' — ' . $r['status']);
        $tiers = tiersOf((int)$r['id']);
        $add('The run has a price ladder', count($tiers) > 0, count($tiers) . ' rungs');
        $falls = true; $last = null;
        foreach ($tiers as $x) { if ($last !== null && $x['unit_cents'] >= $last) $falls = false; $last = $x['unit_cents']; }
        $add('Every rung is cheaper than the one before', $falls);
        $q = committedQty((int)$r['id']);
        $add('The floor is reachable', $r['cap_qty'] === null || (int)$r['cap_qty'] >= (int)$r['floor_qty'],
             $q . ' of ' . (int)$r['floor_qty'] . ' committed');
        $ready = (int)db()->query('SELECT COUNT(*) FROM psh_buyers WHERE run_id = ' . (int)$r['id']
                                  . ' AND payment_method IS NOT NULL')->fetchColumn();
        $add('Somebody on the wall can actually be charged', $ready > 0, $ready . ' with a card');
    } else {
        $add('A run is open', false, 'none');
    }
    return ['ok' => !array_filter($rows, fn($x) => !$x['ok']), 'checks' => $rows];
}

/* ------------------------------------------------------- the item pool --- */

/**
 * What the pool editor draws: every item the catalogue has, and which of them
 * this run currently offers.
 */
function poolEditor(): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('Nothing running to edit.');
    return poolEditorState('psh_options', 'run_id', (int) $r['id']);
}

/**
 * Replace the pool. Removing an item somebody is already holding is allowed
 * and changes nothing for them — the pool governs the picker, not rendering,
 * so their figure keeps whatever it was saved with. See pool.php.
 */
function setPool(array $in): array {
    requireAdmin();
    $r = currentRunRow();
    if (!$r) fail('Nothing running to edit.');
    $pool = poolReplace('psh_options', 'run_id', (int) $r['id'], (array) ($in['items'] ?? []));
    audit((int) $r['id'], 'pool.set', ['count' => count($pool)]);
    return ['pool' => $pool];
}


/* ================================================================= router */

if (!$wall_is_endpoint) return;

$action = (string)($_GET['action'] ?? '');
try {
    echo json_encode(match ($action) {
        'current'      => currentState(),
        'catalog'      => catalogAll(),
        'pulse'        => pulse(),
        'history'      => history(),

        'register'     => register(body()),
        'me'           => me(body()),
        'setup_card'   => setupCard(body()),
        'pledge'       => pledge(body()),
        'ship_address' => shipAddress(body()),

        'new_run'      => newRun(body()),
        'update_run'   => updateRun(body()),
        'close_run'    => closeNow(),
        'cancel_run'   => cancelRun(),
        'bar_buyer'    => barBuyer(body()),
        'retry_charge' => retryCharge(body()),
        'notify'       => notify(body()),
        'admin_state'  => adminState(),
        'pool_editor'  => poolEditor(),
        'set_pool'     => setPool(body()),

        'selfcheck'    => selfCheck(),

        'upload_photo' => (function () { requireAdmin();
                            $r = currentRunRow(); if (!$r) fail('No run.');
                            $x = mediaUploadPhotos($r['code']);
                            audit((int)$r['id'], 'photos.uploaded', ['saved' => count($x['saved'])]);
                            return $x; })(),
        'delete_photo' => (function () { requireAdmin();
                            $r = currentRunRow(); if (!$r) fail('No run.');
                            $x = mediaDeletePhoto($r['code'], (string)(body()['file'] ?? ''));
                            audit((int)$r['id'], 'photo.deleted', []); return $x; })(),
        'upload_video' => (function () { requireAdmin();
                            $r = currentRunRow(); if (!$r) fail('No run.');
                            $x = mediaUploadVideo($r['code']);
                            audit((int)$r['id'], 'video.uploaded', ['bytes' => $x['bytes'] ?? 0]);
                            return $x; })(),
        'delete_video' => (function () { requireAdmin();
                            $r = currentRunRow(); if (!$r) fail('No run.');
                            $x = mediaDeleteVideo($r['code']);
                            audit((int)$r['id'], 'video.deleted', []); return $x; })(),

        default        => fail('Unknown action.', 404),
    });
} catch (PayNotInRelease $e) {
    fail($e->getMessage(), 501);
} catch (Throwable $e) {
    error_log('[wall] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail('Server error.', 500);
}
