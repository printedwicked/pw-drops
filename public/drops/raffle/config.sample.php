<?php
/**
 * Ticket Wall configuration. Copy this file to config.php (next to api.php)
 * and fill it in. config.php is gitignored and never served: the .htaccess in
 * this folder denies every config*.php to the web, and api.php refuses to run
 * without it.
 *
 * Nothing here is a payment setting. This release ships no checkout: the Pay
 * button answers "Checkout is not part of this release" until you wire a
 * provider into api.php's checkout() (see README, "Taking money").
 */

declare(strict_types=1);

/* ---- database ---------------------------------------------------------------
   MySQL or MariaDB: the one database every machine shares. Load schema/schema.sql and schema/catalog-seed.sql first. */
const DB_DSN  = 'mysql:host=127.0.0.1;dbname=drops;charset=utf8mb4';
const DB_USER = 'drops';
const DB_PASS = '';

/* ---- the operator -----------------------------------------------------------
   ADMIN_TOKEN: every privileged API call sends it as X-Admin-Token. 32
   characters minimum; the API refuses to run admin actions with less. Make one:
       php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'

   ADMIN_USER / ADMIN_PASS_HASH: HTTP Basic auth on admin.php, the only page
   that renders the admin drawer. The hash comes from:
       php -r 'echo password_hash("your password", PASSWORD_DEFAULT), PHP_EOL;'
   With either left empty admin.php answers 401 to everyone, including you.
   A plaintext ADMIN_PASS constant is ignored: only ADMIN_PASS_HASH opens the page. */
const ADMIN_TOKEN     = '';
const ADMIN_USER      = '';
const ADMIN_PASS_HASH = '';

/* ---- mail -------------------------------------------------------------------
   Notices go out with PHP's mail(). FROM_EMAIL is the sender; ADMIN_EMAIL gets
   the draw report (who won, what they won) and is the Reply-To on every notice. */
const FROM_EMAIL  = 'tickets@example.com';
const ADMIN_EMAIL = 'you@example.com';

/* ---- the site ---------------------------------------------------------------
   SITE_URL is this page's public URL, https, ending in a slash. Every link in a
   notice email starts with it. LOCAL_TZ is the zone times are PRINTED in; the
   database stores UTC regardless. */
const SITE_URL = 'https://www.example.com/drops/raffle/';
const LOCAL_TZ = 'UTC';

/* ---- the game ---------------------------------------------------------------
   HOLD_MINUTES: how long a tapped ticket stays held before it goes back on the
   wall unpaid. BATTLE_DELAY_MINUTES: the gap between the last sale and the
   draw, so everyone can be told when to watch. */
const HOLD_MINUTES         = 10;
const BATTLE_DELAY_MINUTES = 60;

/* ---- free entry routes (both off) -------------------------------------------
   FREE_ENTRY_FORM opens the name-and-email free entry endpoint; PUZZLE_GAME
   the hash puzzle. Both are left off and the page has no UI for them; see the
   notes above freeEntry() and puzzleGuess() in api.php before turning either
   on. Whether a paid raffle needs a free route is a legal question for your
   jurisdiction, not a setting. */
const FREE_ENTRY_FORM = false;
const PUZZLE_GAME     = false;
