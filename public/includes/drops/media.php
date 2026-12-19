<?php
/**
 * /includes/drops/media.php — photographs and one clip, per round.
 * ================================================================
 *
 * Every app under /drops/ sells one thing at a time and wants to show it: a
 * handful of stills and optionally a short loop. The rules for doing that
 * safely are fiddly, were got wrong twice on this site, and are identical
 * everywhere, so they live here once.
 *
 * The two mistakes worth keeping in view, because both were silent:
 *
 *  1. An uploads folder whose .htaccess used php_flag outside <IfModule>.
 *     php_flag is a mod_php directive and the host runs PHP as FastCGI, so Apache
 *     rejected the file and returned 500 for EVERY request under the folder —
 *     including the images. All sticker and prize display was broken until it
 *     work and needs no particular SAPI; the php_flag lines are belt only, and
 *     must stay wrapped.
 *
 *  2. A POST body larger than post_max_size. PHP discards the entire body and
 *     hands the script an empty $_POST and $_FILES with NO error raised — so
 *     the upload appears to work and nothing happens. On the host the default is
 *     often a couple of megabytes, which a video clears without trying. Hence
 *     uploadCeiling() in core.php, reported in the drawer and checked here.
 *
 * WHAT AN APP MUST DEFINE BEFORE REQUIRING THIS
 *   DROP_MEDIA_DIR    absolute path to the folder holding one subfolder per
 *                     round, e.g. __DIR__ . '/shot'
 *   DROP_MEDIA_URL    the same folder as the PAGE sees it, with a trailing
 *                     slash, e.g. 'shot/'
 *   DROP_PHOTO_MAX    how many stills one round may have
 *   DROP_PHOTO_BYTES  per-photo ceiling
 *   DROP_VIDEO_BYTES  nominal clip ceiling; the real one is the smaller of this
 *                     and uploadCeiling()
 *
 * The auction has its own copy of all this, predating the shared folder. It is
 * working and tested, so it has been left alone rather than migrated in the
 * same change as everything else; folding it in here is a later, separate job.
 */

if (defined('DROPS_MEDIA')) return;
define('DROPS_MEDIA', '1.0');

if (!defined('DROP_PHOTO_MAX'))   define('DROP_PHOTO_MAX', 5);
if (!defined('DROP_PHOTO_BYTES')) define('DROP_PHOTO_BYTES', 4 * 1024 * 1024);
if (!defined('DROP_VIDEO_BYTES')) define('DROP_VIDEO_BYTES', 64 * 1024 * 1024);

/**
 * <DROP_MEDIA_DIR>/<CODE>/ , created on demand, under an .htaccess that stops
 * the whole tree executing anything.
 *
 * $code reaches here from a URL, so it is checked against a pattern rather than
 * trusted, even though the app generates it.
 */
function mediaDir(string $code, bool $create = false): ?string {
    if (!preg_match('/^[A-Za-z0-9_-]{2,24}$/', $code)) return null;
    $root = rtrim(DROP_MEDIA_DIR, '/');
    $dir  = $root . '/' . $code;
    if (!is_dir($dir)) {
        if (!$create) return $dir;
        @mkdir($dir, 0755, true);
    }
    $guard = $root . '/.htaccess';
    if ($create && !file_exists($guard)) {
        @file_put_contents($guard,
              "# Uploads. Nothing in here is ever executed.\n"
            . "Options -Indexes -ExecCGI\n"
            . "AddHandler default-handler .php .phtml .phar .cgi .pl\n"
            . "# php_flag is mod_php only and this host runs FastCGI: unwrapped,\n"
            . "# Apache rejects the file and 500s every request under the folder,\n"
            . "# images included. The FilesMatch below is what does the work.\n"
            . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
            . "<IfModule mod_php7.c>\n    php_flag engine off\n</IfModule>\n"
            . "<FilesMatch \"\\.(?i:php[0-9]?|phtml|phar|cgi|pl)$\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n");
    }
    return $dir;
}

/** The stills for one round, in filename order, newest naming wins ties. */
function mediaPhotos(?string $code): array {
    if (!$code) return [];
    $dir = mediaDir($code);
    if (!$dir || !is_dir($dir)) return [];
    $out = [];
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $f === 'video.mp4') continue;
        if (!preg_match('/\.(?i:png|jpe?g|webp|gif)$/', $f)) continue;
        $out[] = [
            'file'  => $f,
            'label' => fileLabel($f, 'Untitled shot'),
            'url'   => DROP_MEDIA_URL . rawurlencode($code) . '/' . rawurlencode($f)
                       . '?v=' . (int)@filemtime($dir . '/' . $f),
            'bytes' => (int)@filesize($dir . '/' . $f),
        ];
    }
    usort($out, fn($a, $b) => strnatcasecmp($a['file'], $b['file']));
    return $out;
}

/**
 * The round's clip. Always video.mp4, so there is one path and uploading again
 * replaces rather than accumulates.
 *
 * The poster is the first still. Without one a phone either draws black or
 * pulls the opening frames down purely to render a thumbnail — megabytes spent
 * on a still image, on page load, for every visitor.
 */
function mediaVideo(?string $code): ?array {
    if (!$code) return null;
    $dir = mediaDir($code);
    if (!$dir || !is_dir($dir)) return null;
    $f = $dir . '/video.mp4';
    if (!is_file($f)) return null;
    $shots = mediaPhotos($code);
    return [
        'url'    => DROP_MEDIA_URL . rawurlencode($code) . '/video.mp4?v=' . (int)@filemtime($f),
        'poster' => $shots ? $shots[0]['url'] : null,
        'bytes'  => (int)@filesize($f),
    ];
}

/** The clip ceiling actually in force: ours, or the server's, whichever bites. */
function mediaVideoLimit(): int {
    return min(DROP_VIDEO_BYTES, uploadCeiling());
}

/**
 * multipart "photos[]" onto disk. Returns [saved, skipped] — a batch where one
 * file is a screenshot of a PDF should still save the other four and say which
 * one it dropped, rather than failing the lot of them.
 */
function mediaUploadPhotos(string $code): array {
    $dir = mediaDir($code, true);
    if (!$dir || !is_dir($dir)) fail('Could not create the media folder.');

    $f = $_FILES['photos'] ?? null;
    if (!$f || !isset($f['name'])) {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > uploadCeiling()) {
            fail('Those files are bigger than this server accepts in one request ('
                 . prettyBytes(uploadCeiling()) . '). Nothing was saved.');
        }
        fail('No files arrived. Try again.');
    }
    $names = is_array($f['name']) ? $f['name'] : [$f['name']];
    $tmps  = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
    $errs  = is_array($f['error']) ? $f['error'] : [$f['error']];
    $sizes = is_array($f['size']) ? $f['size'] : [$f['size']];

    $have = count(mediaPhotos($code));
    $room = max(0, DROP_PHOTO_MAX - $have);
    if ($room === 0) {
        fail('There are already ' . DROP_PHOTO_MAX . ' photographs. Remove one first.');
    }

    $saved = []; $skipped = [];
    foreach ($names as $i => $name) {
        if (count($saved) >= $room) {
            $skipped[] = $name . ' (over the limit of ' . DROP_PHOTO_MAX . ')';
            continue;
        }
        $stem = sprintf('%02d-%s', $have + count($saved) + 1,
                        preg_replace('/[^a-z0-9]+/i', '-', pathinfo((string)$name, PATHINFO_FILENAME)) ?: 'shot');
        $stem = trim(strtolower($stem), '-');
        $why  = null;
        $out  = storeImage((string)$name, (string)$tmps[$i], (int)($errs[$i] ?? UPLOAD_ERR_NO_FILE),
                           (int)($sizes[$i] ?? 0), $dir, $stem, DROP_PHOTO_BYTES, $why);
        if ($out) $saved[] = $out; else $skipped[] = $why ?: ((string)$name . ' was not saved');
    }
    return ['saved' => $saved, 'skipped' => $skipped, 'photos' => mediaPhotos($code)];
}

function mediaDeletePhoto(string $code, string $file): array {
    $dir = mediaDir($code);
    // basename() and a pattern: the filename arrives from the browser, and
    // "../../config.php" is a filename as far as unlink() is concerned.
    $f = basename(trim($file));
    if ($f === '' || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $f) || $f === 'video.mp4') {
        fail('That is not a photograph on this round.');
    }
    if ($dir && is_file($dir . '/' . $f)) @unlink($dir . '/' . $f);
    return ['photos' => mediaPhotos($code)];
}

function mediaUploadVideo(string $code): array {
    $dir = mediaDir($code, true);
    if (!$dir || !is_dir($dir)) fail('Could not create the media folder.');

    $f = $_FILES['video'] ?? null;
    if (!$f || !isset($f['name'])) {
        // The silent-discard case. CONTENT_LENGTH survives it, so the size that
        // was actually attempted can be reported instead of "no file arrived",
        // which would be a lie.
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
    if ($size > mediaVideoLimit()) {
        fail('That clip is ' . prettyBytes($size) . '. The limit here is ' . prettyBytes(mediaVideoLimit()) . '.');
    }
    if (!is_uploaded_file($tmp)) fail('That upload did not come through the form.');

    // What the bytes ARE, not what the filename claims — the same rule the
    // photographs go through with getimagesize(). A .mp4 that is really a
    // script stops here.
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
    if (!@move_uploaded_file($tmp, $dest)) {
        fail('The clip could not be saved. Check permissions on the media folder.');
    }
    @chmod($dest, 0644);
    return ['video' => mediaVideo($code), 'photos' => mediaPhotos($code), 'bytes' => $size, 'name' => $name];
}

function mediaDeleteVideo(string $code): array {
    $dir = mediaDir($code);
    if ($dir && is_file($dir . '/video.mp4')) @unlink($dir . '/video.mp4');
    return ['video' => null, 'photos' => mediaPhotos($code)];
}
