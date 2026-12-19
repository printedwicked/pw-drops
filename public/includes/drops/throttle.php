<?php
/**
 * Small per-key throttles for the /drops/ apps, kept in files rather than a
 * that cannot be written must never take down the request it guards, so
 * every function here FAILS OPEN — no writable directory, no usable client
 * address, an unreadable file: the request goes through as it did before.
 *
 * Storage: one small JSON file per (bucket, key), named by a sha256 of both so
 * neither an address nor an IP is ever written into a file name, under
 * <system temp dir>/pw-drops-throttle. DROPS_THROTTLE_DIR (a constant, e.g.
 * from a test or config.php) overrides it.
 *
 * Library only: requiring this file defines functions and does nothing else.
 */

declare(strict_types=1);

/** Where the throttle files live, or '' when nowhere is writable (callers then fail open). */
function drops_throttle_dir(): string {
    static $dir = null;
    if (defined('DROPS_THROTTLE_DIR')) {
        $d = (string) DROPS_THROTTLE_DIR;
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return is_dir($d) && is_writable($d) ? $d : '';
    }
    if ($dir !== null) return $dir;
    $dir = '';
    if ($dir === '') {
        $d = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pw-drops-throttle';
        if (!is_dir($d)) @mkdir($d, 0700, true);
        $dir = is_dir($d) && is_writable($d) ? $d : '';
    }
    if ($dir === '') error_log('[drops] throttle: no writable directory; throttles are off');
    return $dir;
}

/**
 * The visitor's address for throttling, or '' when there is no trustworthy one.
 *
 * REMOTE_ADDR is the only address believed. Behind a reverse proxy or a CDN,
 * have the web server put the visitor's address back into REMOTE_ADDR (Apache
 * mod_remoteip with the proxy listed as trusted). A forwarding header the
 * visitor could forge is never read, so it can neither dodge the limit nor
 * spend someone else's.
 *
 * Whatever is left must be a public address: a private or reserved one is
 * a proxy shared by every visitor, and a per-IP cap on it would be a
 * site-wide cap, so the answer is then '' (no per-IP throttle; fail open).
 *
 * IPv6 is bucketed by /64 (a home connection rotates the low 64 bits), the
 * same rule as the admin login lockout; ULAs (fc00::/7) stay per address.
 */
function drops_client_ip(?array $srv = null): string {
    $srv ??= $_SERVER;
    $valid  = static fn(string $a): bool => filter_var($a, FILTER_VALIDATE_IP) !== false;
    $public = static fn(string $a): bool =>
        filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

    $peer = trim((string) ($srv['REMOTE_ADDR'] ?? ''));
    if (!$valid($peer)) $peer = '';
    $ip = $peer;
    if (!$public($ip)) return '';
    if ($ip === '') return '';
    $bin = @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && (ord($bin[0]) & 0xFE) !== 0xFC) {
        return bin2hex(substr($bin, 0, 8)) . '::/64';
    }
    return $ip;
}

/** The (bucket, key) file, opened and exclusively locked; null when there is nowhere to write. */
function drops_throttle_open(string $bucket, string $key, ?string $dir = null) {
    $dir ??= drops_throttle_dir();
    if ($dir === '' || $key === '') return null;
    $fh = @fopen($dir . DIRECTORY_SEPARATOR . hash('sha256', $bucket . '|' . $key) . '.json', 'c+');
    if (!$fh) return null;
    if (!flock($fh, LOCK_EX)) { fclose($fh); return null; }
    return $fh;
}

/** The JSON list stored in an open throttle file ([] when new, empty or unreadable). */
function drops_throttle_read($fh): array {
    if (!$fh) return [];
    rewind($fh);
    $j = json_decode((string) stream_get_contents($fh), true);
    return is_array($j) ? $j : [];
}

function drops_throttle_write($fh, array $state): void {
    if (!$fh) return;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode(array_values($state)));
    fflush($fh);
}

function drops_throttle_close($fh): void {
    if (!$fh) return;
    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * A sliding window: true (and the hit is counted) when this key has had fewer
 * than $max hits in the last $window seconds; false, and nothing recorded,
 * when it has not. Fails open (true) when there is nowhere to keep the count.
 */
function drops_throttle_take(string $bucket, string $key, int $max, int $window,
                             ?string $dir = null, ?int $now = null): bool {
    $now ??= time();
    $fh = drops_throttle_open($bucket, $key, $dir);
    if (!$fh) return true;
    try {
        $hits = array_values(array_filter(array_map('intval', drops_throttle_read($fh)),
                                          static fn(int $t): bool => $t > $now - $window));
        if (count($hits) >= $max) {
            drops_throttle_write($fh, $hits);         // pruned, but this one not counted
            return false;
        }
        $hits[] = $now;
        drops_throttle_write($fh, $hits);
        return true;
    } finally {
        drops_throttle_close($fh);
    }
}
