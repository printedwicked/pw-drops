# PW Drops

Five small sale machines for a shop's limited drops, each one a different way to decide who gets
the thing and what they pay. They share one database, one figure builder (every buyer makes a
little stick-figure character that stands for them on the board), one admin pattern and one set
of helpers.

| machine | folder | how it sells |
|---|---|---|
| **Stick Auction** | `public/drops/auction/` | an ascending auction for one lot: proxy bids, an optional buy-it-now price, the winner charged the moment the hammer falls |
| **Chicken** | `public/drops/chicken/` | a Dutch auction: the price falls on a clock and the first person to claim it pays what it says at that instant; price alerts and before-it-starts reminders by email |
| **Last Call** | `public/drops/lastcall/` | a sealed-bid, second-price auction: one hidden bid each, nothing revealed until the close, every bid committed to a public hash chain |
| **Push the Wall** | `public/drops/wall/` | a group buy: the unit price falls as the wall fills, everybody pays the final price, and nobody is charged if the floor is not reached |
| **Ticket Wall** | `public/drops/raffle/` | a raffle board: numbered tickets, a scheduled live draw, and a commit-reveal proof of the winner |

**What this release does not do: take money.** The original runs behind a hosted payment
provider, and that integration (its keys, the card set-up, the checkout session, the webhook,
the off-session charges and the shipping addresses collected at checkout) is not published.
Every call to the provider goes through one function, `payApi()` in
`public/includes/drops/core.php`, which in this release answers *"not part of this release"*
(HTTP 501). So *Add a card* and the raffle's *Pay* button answer 501, and a bid, claim or pledge
from someone without a card on file is refused (402) exactly as it would be live. Everything
else is complete: the boards, the clocks, the figure builder, the admin drawers, uploads, the
notices, the ledgers and the proofs. See *Taking money* for how to wire a provider in.

Licensed under the GNU AGPL-3.0 (see `LICENSE`). Copyright (c) 2026 Printed Wicked.

## Architecture

```
public/drops/<machine>/index.php       the public page (no admin markup is ever sent to it)
public/drops/<machine>/admin.php       HTTP Basic auth, then index.php with the admin drawer switched on
public/drops/<machine>/api.php         JSON API: api.php?action=...  (admin actions need X-Admin-Token)
public/drops/<machine>/app.js          the front end
public/drops/<machine>/config.sample.php   copy to config.php (gitignored, denied by .htaccess)
public/drops/chicken/sweep.php         sends the reminders that are due (point a pinger at it)
public/drops/chicken/unsub.php         one-click unsubscribe from reminders
public/drops/shared/                   figures.js (the figure renderer), board.js, picker.js, escape.js,
                                       pooledit.js, drops.css, drops.light.css
public/includes/drops/                 core.php (db, JSON, admin token, audit, uploads, mail, payApi),
                                       pool.php (figure pools), media.php, remind.php, hidden.php,
                                       throttle.php, cardless.php, raffle-rules.php
public/index.php                       a landing page linking the five machines
public/includes/                       small stand-ins for a site's head / nav / escape includes
schema/                                schema.sql (every machine's tables and ledger views),
                                       catalog-seed.sql (the figure pieces)
tests/smoke.php                        serves the tree with php -S against a throwaway SQLite db and checks it
```

Plain PHP 8.2+ and PDO, no framework, no Composer, no build step. MySQL or MariaDB in production
(the SQL uses `NOW()`, `DATE_ADD`, `GET_LOCK`, `INSERT IGNORE`); the smoke test gets by with
SQLite for the parts it touches. No cron is needed: every machine settles what is due on the
next request (`current` and `pulse` both sweep), so a shared host works. Chicken's reminders are
the one thing that wants a clock; see *Deploying*.

All five use one database. Each machine's tables carry its own prefix:

| machine | tables | ledger view |
|---|---|---|
| Ticket Wall | `games`, `holders`, `entries`, `results`, `notices`, `audit_log`, `catalog`, `game_options`, `free_entries`, `payments` | `v_game_log` |
| Stick Auction | `auc_*` | `v_auction_log` |
| Chicken | `drp_*` (and `drp_reminders`) | `v_drop_log` |
| Last Call | `lc_*` | `v_lastcall_log` |
| Push the Wall | `psh_*` | `v_wall_log` |

`catalog` holds the figure pieces (heads, builds, legs, items) and every machine reads it.

## Quickstart

Requirements: PHP 8.2+ with `pdo_mysql`, `mbstring`, `fileinfo` and GD (image uploads), a MySQL 8
or MariaDB 10.5+ database, and `mail()` configured if you want notices to go out.

```sh
git clone https://github.com/printedwicked/pw-drops.git
cd pw-drops

# 1. the database (one for every machine)
mysql -u root -p -e "CREATE DATABASE drops CHARACTER SET utf8mb4; CREATE USER 'drops'@'localhost' IDENTIFIED BY 'choose-a-password'; GRANT ALL ON drops.* TO 'drops'@'localhost';"
mysql -u drops -p drops < schema/schema.sql
mysql -u drops -p drops < schema/catalog-seed.sql

# 2. the config, once per machine you want (auction, chicken, lastcall, wall, raffle)
cp public/drops/auction/config.sample.php public/drops/auction/config.php
php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'                      # -> ADMIN_TOKEN
php -r 'echo password_hash("your password", PASSWORD_DEFAULT), PHP_EOL;'  # -> ADMIN_PASS_HASH
$EDITOR public/drops/auction/config.php    # DB_*, ADMIN_*, FROM_EMAIL, ADMIN_EMAIL, SITE_URL, LOCAL_TZ

# 3. run it
php -S 127.0.0.1:8080 -t public
```

Then, for each machine:

- open its `admin.php` (for example <http://127.0.0.1:8080/drops/auction/admin.php>), sign in
  with `ADMIN_USER` and the password you hashed, open the admin drawer, and start one: a new
  **lot** (auction), **drop** (chicken), **round** (Last Call), **run** (Push the Wall) or, at
  the bottom of the raffle's drawer, *Start a new game*;
- upload photographs (and one MP4) for it from the drawer, and tick the figure pieces players may
  use;
- the public page is the folder itself (<http://127.0.0.1:8080/drops/auction/>). A visitor builds
  a figure, gives a name and an email, and joins.

To see a sale through without a provider, give a test buyer a card by hand. For the four
card-on-file machines:

```sql
UPDATE auc_bidders SET payment_method = 'pm_test' WHERE email = 'you@example.com';  -- auction
UPDATE drp_buyers  SET payment_method = 'pm_test' WHERE email = 'you@example.com';  -- chicken
UPDATE lc_bidders  SET payment_method = 'pm_test' WHERE email = 'you@example.com';  -- Last Call
UPDATE psh_buyers  SET payment_method = 'pm_test' WHERE email = 'you@example.com';  -- Push the Wall
```

Bids, claims and pledges are then accepted; at the close the charge itself answers 501 and the
drawer shows the sale as needing a charge, with *Retry charge* once you have wired a provider in.
For the raffle, mark a held basket paid:

```sql
UPDATE entries SET status = 'paid', purchased_at = NOW()
 WHERE cart_token = '<the cart token>' AND status = 'held';
```

(the basket token is in the page's `localStorage` under `ticketwall.cart`, or in the drawer's
*Held tickets* list as its hash). When every ticket is paid, the next request schedules the draw
`BATTLE_DELAY_MINUTES` out, emails the holders, and draws when the time comes; **Draw now anyway**
in the drawer skips the wait.

**No server at all:** the auction and the raffle have a demo mode. Set `const API_MODE = "demo";`
at the top of `public/drops/auction/app.js` or `public/drops/raffle/app.js` and open the page:
everything then runs in the browser against `localStorage` with invented data, which is how the
screenshots below were made.

**Not announced yet?** An empty file named `.hidden` in a machine's folder (for example
`public/drops/chicken/.hidden`) makes its public page a 404 and refuses every write that does not
carry the admin token, while you still see the whole page at its `admin.php`. Chicken, Last Call
and Push the Wall honour it (`includes/drops/hidden.php`); delete the file to open.

### Deploying on Apache

Upload `public/` as the document root (or merge it into one). The `.htaccess` files do real work:
each machine's folder denies `config*.php`, `.sql`, `.md`, `.csv`, logs and backups, hands the
`Authorization` header through to PHP under FastCGI (without it the admin password box reappears
forever) and refuses to execute anything uploaded; the upload folders are images- and video-only;
`includes/.htaccess` denies the whole include tree. Every `admin.php` is sent `no-store` and
`noindex`.

Chicken's reminders ("tell me before it starts", price alerts) go out on the next request after
they fall due. To make them punctual on a host with no cron, point any free uptime pinger at
`/drops/chicken/sweep.php` every five minutes. It is deliberately unauthenticated: it takes no
input and only sends mail that is already owed, each exactly once.

## Configuration

Each machine reads its own `public/drops/<machine>/config.php` (a copy of `config.sample.php`,
gitignored). They can all point at the same database.

| constant | what |
|---|---|
| `DB_DSN`, `DB_USER`, `DB_PASS` | PDO connection, `mysql:` |
| `ADMIN_TOKEN` | 32+ characters; every admin API call sends it as `X-Admin-Token`. Shorter or empty: the admin API answers 503 to everyone. Use a different one per machine |
| `ADMIN_USER`, `ADMIN_PASS_HASH` | HTTP Basic auth on admin.php (`password_hash`). Either empty: 401 to everyone. A plaintext `ADMIN_PASS` constant is ignored: only the hash opens the page |
| `FROM_EMAIL`, `ADMIN_EMAIL` | sender of every notice; where operator reports go and the Reply-To |
| `SITE_URL` | https. The auction and the raffle take their own page's URL ending in `/`; Chicken, Last Call and Push the Wall take the site root and add `/drops/<machine>/` themselves. Every link in a notice starts with it |
| `LOCAL_TZ` | the zone times are printed in (storage is UTC) |

Per machine:

| machine | constant | what |
|---|---|---|
| Stick Auction | `BID_NOTIFY` | email `ADMIN_EMAIL` on every accepted bid (true) |
| Ticket Wall | `HOLD_MINUTES` | how long a tapped ticket stays held unpaid (10) |
| Ticket Wall | `BATTLE_DELAY_MINUTES` | last sale to draw (60) |
| Ticket Wall | `FREE_ENTRY_FORM`, `PUZZLE_GAME` | two no-purchase entry routes, both off; read the notes in api.php before turning either on |

Every drawer has a pre-flight check (`selfcheck`, admin only) that reports config and schema
problems and never prints a secret.

### Push the Wall: paid in a separate store

A run can be marked as prepaid through a separate store checkout. That needs two extra columns
that are not in `schema/schema.sql`; without them the option is a no-op:

```sql
ALTER TABLE psh_pledges ADD COLUMN store_order_id VARCHAR(64) NULL,
                        ADD COLUMN refund_owed_cents INT UNSIGNED NULL;
```

## Taking money

`payApi($path, $params, $method, $soft, $idempotencyKey)` in `public/includes/drops/core.php` is
the one function to write: it should call your provider's REST API and return the decoded
response (with `$soft`, an error comes back as `['__error' => [...]]` instead of an exception).
The call sites use five kinds of request: `customers`, `checkout/sessions`, `payment_intents`,
`prices` and `payment_links`. Set `payMode()` to say which mode you are in.

**The card-on-file machines** (auction, Chicken, Last Call, Push the Wall) work the same way:

1. `setup_card` creates a customer (`pay_customer` on the buyer row) and a set-up-mode checkout
   session, and returns its URL.
2. Your provider's webhook (not the success redirect: anyone can visit that), once the card is
   saved, writes the payment method onto the buyer row: `payment_method` on `auc_bidders`,
   `drp_buyers`, `lc_bidders` or `psh_buyers`. A webhook is a POST without the admin token, so
   `includes/drops/hidden.php` lets a file named `pay-webhook.php` through by name; make it check
   the provider's signature before it writes anything.
3. At the close the winner (or, for the wall, every pledge at the final price) is charged
   off-session with a `payment_intents` call, recorded in the machine's `*_payments` table
   (`pay_object` holds the provider's id). A failure leaves the sale *needing a charge*;
   *Retry charge* in the drawer tries again, and a `requires_action` answer is mailed to the
   buyer as a link to finish.

**The raffle** uses a checkout per basket instead:

1. A buyer's held tickets are the rows `WHERE cart_token = ? AND status = 'held'`; sum
   `price_cents` from them, never from the browser. Start a checkout for that amount,
   `INSERT INTO payments (game_id, cart_token, amount_cents, stub_count)` with `status = 'open'`,
   and return `['url' => <where to send the browser>]`; `app.js` redirects to it.
2. From the webhook, when the payment is confirmed: `UPDATE entries SET status = 'paid',
   purchased_at = NOW(), payment_ref = ? WHERE cart_token = ? AND status = 'held'`, mark the
   `payments` row `paid`, and if the wall's paid count now equals `slot_count`, call
   `scheduleBattle($gameId)`. On an expired or cancelled session delete the held rows under that
   cart.
3. A basket with an `open` payments row under 30 minutes old counts as "at checkout": the admin
   cannot release it and an early close waits for it (`cartAtCheckout()`).

The raffle's packing list (`to_ship`, `mark_shipped`) is a stub for the same reason: it was built
from the addresses the checkout collected.

## Fairness you can check

**Last Call.** Every sealed bid returns a commitment, `sha256` over the round salt, round,
bidder, amount, a per-bid nonce and the previous commitment, so the bids form a chain. The chain
is public from the first bid (`chain` in every `api.php?action=current` answer); the amounts and nonces join it only after
the close, and then anyone can recompute every link and see that no bid was added, removed or
changed after the fact. No amount leaves the API before the close, to anybody, including the
operator.

### Verifying a raffle draw

The draw is a commit-reveal: the server generates a 128-bit seed when a wall opens and publishes
only its SHA-256. The footer prints that sealed hash and, after the draw, the seed. Check
`sha256(seed) == sealed hash`, then recompute the winner from the final board exactly as `draw()`
does: the entries in slot order as `slot_index:display_name` joined by `|`, `HMAC-SHA256` keyed
with the seed, the first eight hex digits as an integer, modulo the number of entries.
`api.php?action=replay&code=TW1234` returns the roster, the winner and the seed of any drawn wall,
and the page replays the fight from them.

## Tests

```sh
php tests/smoke.php
```

copies `public/` to a temp folder, writes a `config.php` for every machine there against one
throwaway SQLite file seeded from `schema/catalog-seed.sql`, serves it with `php -S`, and checks
each machine: with no `config.php` the API answers a JSON error and admin.php a 401; the public
page renders without any admin markup; `catalog` and `history` answer JSON; adding a card (or,
for the raffle, checkout) is 501 with the "not part of this release" message; every admin action
is 403 without the token and with a wrong one, and an empty `ADMIN_TOKEN` never opens the admin
API; admin.php is 401 without credentials and with the wrong password, and 200 with the drawer,
`no-store` and `noindex` for the right ones; and a `.hidden` file 404s a public page. The live
clocks (`current`, `pulse`) use MySQL's `NOW()` and `FIELD()`, so they need a real MySQL or
MariaDB database and are not part of the smoke test. CI (`.github/workflows/ci.yml`) lints every
PHP and JS file and runs it.

## Screenshots

The Ticket Wall in demo mode (invented wall, buyers and prize; nothing real).

![The board: masthead, meter, the fighter builder and who is holding](docs/screenshots/board.png)

![The wall: numbered tickets, some sold with their holder's fighter, the rest open](docs/screenshots/wall.png)

## Licence

GNU Affero General Public License v3.0; see `LICENSE`. Copyright (c) 2026 Printed Wicked.
