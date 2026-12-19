<?php
/**
 * Wall configuration (a group buy: the price drops as pledges pass each tier).
 * Copy this file to config.php (next to api.php) and fill it in. config.php is
 * gitignored and never served: the .htaccess in this folder denies every
 * config*.php to the web, and api.php refuses to run without it.
 *
 * Nothing here is a payment setting. This release ships no payment provider:
 * adding a card answers 501 "not part of this release" until you wire one into
 * payApi() in includes/drops/core.php (see README, "Taking money").
 */

declare(strict_types=1);

/* ---- database ---------------------------------------------------------------
   MySQL or MariaDB: the one database every machine shares (its tables are the
   psh_ ones). Load schema/schema.sql and schema/catalog-seed.sql first. */
const DB_DSN  = 'mysql:host=127.0.0.1;dbname=drops;charset=utf8mb4';
const DB_USER = 'drops';
const DB_PASS = '';

/* ---- the operator -----------------------------------------------------------
   ADMIN_TOKEN: every privileged API call sends it as X-Admin-Token. 32
   characters minimum; with less the admin API answers 503. Make one:
       php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'
   Give each machine its own.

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
   the result of every run. */
const FROM_EMAIL  = 'wall@example.com';
const ADMIN_EMAIL = 'you@example.com';

/* ---- the site ---------------------------------------------------------------
   SITE_URL is the site's root URL, https, no path: links in notice emails
   (and every buyer's share link) are built as SITE_URL + /drops/wall/.
   LOCAL_TZ is the zone times are PRINTED in; the database stores UTC regardless. */
const SITE_URL = 'https://www.example.com';
const LOCAL_TZ = 'UTC';
