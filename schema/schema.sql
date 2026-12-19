-- PW Drops: the database. One schema for all five machines; each app keeps to
-- its own table prefix and they share one table, catalog (the figure pieces).
-- MySQL 8 / MariaDB 10.5+. Load this once, then schema/catalog-seed.sql.
--
--   mysql -u drops -p drops < schema/schema.sql
--   mysql -u drops -p drops < schema/catalog-seed.sql
--
-- Re-runnable: every statement is CREATE ... IF NOT EXISTS or CREATE OR REPLACE.
--
-- Every instant is stored in UTC: each api.php pins both PHP and the connection
-- to UTC and converts to LOCAL_TZ only when it prints a time for a human.
--
-- Prefix map
--   (none)  raffle/    Ticket Wall: a numbered wall of tickets, a provably fair draw
--   auc_    auction/   timed lots, proxy bidding, anti-snipe, buy-it-now
--   drp_    chicken/   a falling price; first to claim takes it
--   lc_     lastcall/  one sealed-bid round, second-price by default
--   psh_    wall/      a group buy; the price drops as pledges pass each tier
--
-- Raffle table map
--   games         one row per wall: code, size, price, the sealed seed and the result
--   holders       a person on one wall: display name, email, restyle token, their figure
--   entries       the tickets: held / paid / free, one row per slot, frozen copy of the figure
--   results       won / lost per entry, written by the draw
--   notices       every email the wall tried to send and whether it went
--   audit_log     what happened, when, from where
--   catalog       the figure pieces the builder offers (catalog-seed.sql fills it)
--   game_options  which catalog items a wall offers (no rows = every unrestricted item)
--   free_entries  one free entry per address per wall, when a free route is on
--   payments      a basket's checkout record: the hook for your own payment provider
--   v_game_log    the "Past draws" table on the page

SET NAMES utf8mb4;

-- ======================================================================
-- Raffle (raffle/) and the shared catalog
-- ======================================================================

CREATE TABLE IF NOT EXISTS games (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code              VARCHAR(8)      NOT NULL,                 -- TW#### on the page and in ticket codes
  title             VARCHAR(48)     NOT NULL,
  prize             VARCHAR(64)     NOT NULL DEFAULT 'the artwork',
  slot_count        SMALLINT UNSIGNED NOT NULL,               -- tickets on the wall (2..120)
  slot_price_cents  INT UNSIGNED    NOT NULL DEFAULT 0,
  status            ENUM('open','drawing','complete','cancelled') NOT NULL DEFAULT 'open',
  archived          TINYINT(1)      NOT NULL DEFAULT 0,       -- hidden from the public ledger, never deleted
  server_seed       CHAR(32)        NOT NULL,                 -- 128 bits; decides the winner
  seal_hash         CHAR(64)        NOT NULL,                 -- sha256(server_seed), published before sales open
  seed_revealed     TINYINT(1)      NOT NULL DEFAULT 0,       -- 1 after the draw: the seed is public from then on
  puzzle_secret     VARCHAR(16)     NULL,                     -- the retired hash puzzle (PUZZLE_GAME); never published
  puzzle_hash       CHAR(64)        NULL,
  puzzle_solved_by  VARCHAR(48)     NULL,
  puzzle_solved_at  DATETIME        NULL,
  sold_out_at       DATETIME        NULL,                     -- when the last ticket sold
  battle_at         DATETIME        NULL,                     -- when the draw runs (set on sell-out or early close)
  draw_early_at     DATETIME        NULL,                     -- optional: draw at this time even if not sold out
  drawn_at          DATETIME        NULL,
  winning_entry_id  INT UNSIGNED    NULL,
  created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_game_code (code),
  KEY ix_games_status (status, archived, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS holders (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id       INT UNSIGNED NOT NULL,
  display_name  VARCHAR(48)  NOT NULL,                        -- what the wall shows
  email         VARCHAR(190) NULL,
  token         CHAR(32)     NULL,                            -- the holder's own restyle link
  hat_slug      VARCHAR(32)  NOT NULL,                        -- the figure, as last saved
  build_slug    VARCHAR(32)  NOT NULL DEFAULT 'stick',
  shoe_slug     VARCHAR(32)  NOT NULL,
  item_slug     VARCHAR(32)  NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_holder_token (token),
  KEY ix_holders_game (game_id, display_name),
  KEY ix_holders_email (email),
  CONSTRAINT fk_holders_game FOREIGN KEY (game_id) REFERENCES games (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS entries (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id       INT UNSIGNED NOT NULL,
  holder_id     INT UNSIGNED NOT NULL,
  slot_index    SMALLINT UNSIGNED NOT NULL,                   -- 0-based; >= slot_count means a free seat above the wall
  ticket_code   VARCHAR(20)  NOT NULL,                        -- TW####-001-XXXX
  price_cents   INT UNSIGNED NOT NULL DEFAULT 0,
  status        ENUM('held','paid','free') NOT NULL DEFAULT 'held',
  source        VARCHAR(16)  NOT NULL DEFAULT 'wall',         -- wall | form | puzzle
  cart_token    CHAR(32)     NULL,                            -- the buyer's basket; only its hash is ever published
  hold_expires  DATETIME     NULL,                            -- a held ticket goes back on the wall after this
  purchased_at  DATETIME     NULL,
  payment_ref   VARCHAR(64)  NULL,                            -- your payment provider's id for the charge, if any
  hat_slug      VARCHAR(32)  NOT NULL,                        -- frozen copy of the figure at purchase
  build_slug    VARCHAR(32)  NOT NULL DEFAULT 'stick',
  shoe_slug     VARCHAR(32)  NOT NULL,
  item_slug     VARCHAR(32)  NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_slot (game_id, slot_index),                   -- two people cannot hold one ticket, even in a stampede
  KEY ix_entries_cart (cart_token, status),
  KEY ix_entries_holder (holder_id),
  KEY ix_entries_status (game_id, status),
  CONSTRAINT fk_entries_game   FOREIGN KEY (game_id)   REFERENCES games (id),
  CONSTRAINT fk_entries_holder FOREIGN KEY (holder_id) REFERENCES holders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS results (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id     INT UNSIGNED NOT NULL,
  entry_id    INT UNSIGNED NOT NULL,
  holder_id   INT UNSIGNED NOT NULL,
  outcome     ENUM('won','lost') NOT NULL,                    -- draw() writes exactly these two values
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_result_entry (entry_id),
  KEY ix_results_game (game_id, outcome),
  CONSTRAINT fk_results_game   FOREIGN KEY (game_id)   REFERENCES games (id),
  CONSTRAINT fk_results_entry  FOREIGN KEY (entry_id)  REFERENCES entries (id),
  CONSTRAINT fk_results_holder FOREIGN KEY (holder_id) REFERENCES holders (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notices (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id     INT UNSIGNED NULL,
  recipient   VARCHAR(190) NOT NULL,
  role        VARCHAR(16)  NOT NULL,                          -- battle | winner | holder | draw_admin | restyle
  channel     VARCHAR(16)  NOT NULL DEFAULT 'email',
  status      VARCHAR(16)  NOT NULL DEFAULT 'queued',         -- queued | sent | failed
  error       VARCHAR(255) NULL,
  sent_at     DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_notices_game (game_id, role, recipient)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id     INT UNSIGNED NULL,
  action      VARCHAR(40)  NOT NULL,
  detail      JSON         NULL,
  ip          VARBINARY(16) NULL,                             -- inet_pton() bytes
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_audit_game (game_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catalog (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        ENUM('hat','build','shoe','item') NOT NULL,     -- "hat" is the head slot; the column name is historical
  slug        VARCHAR(32)  NOT NULL,                          -- must match an id in figures.js
  label       VARCHAR(48)  NOT NULL,
  grouping    VARCHAR(32)  NULL,                              -- picker heading (items only)
  tagline     VARCHAR(80)  NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  retired     TINYINT(1)   NOT NULL DEFAULT 0,                -- still renders, no longer offered
  restricted  TINYINT(1)   NOT NULL DEFAULT 0,                -- off unless a wall's pool turns it on
  PRIMARY KEY (id),
  UNIQUE KEY uq_catalog (kind, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS game_options (
  game_id     INT UNSIGNED NOT NULL,
  catalog_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (game_id, catalog_id),
  CONSTRAINT fk_opt_game    FOREIGN KEY (game_id)    REFERENCES games (id),
  CONSTRAINT fk_opt_catalog FOREIGN KEY (catalog_id) REFERENCES catalog (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS free_entries (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id     INT UNSIGNED NOT NULL,
  email       VARCHAR(190) NOT NULL,
  source      VARCHAR(16)  NOT NULL,                          -- form | puzzle
  ip          VARBINARY(16) NULL,
  entry_id    INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_free_once (game_id, email),                   -- one per person per wall, as a fact not a promise
  CONSTRAINT fk_free_game FOREIGN KEY (game_id) REFERENCES games (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A basket's checkout record. This release ships no payment provider, so
-- nothing writes rows here; api.php only reads it (a basket with an 'open' row
-- under 30 minutes old is "at checkout" and is not released early). When you
-- wire a provider in, insert a row when a checkout starts and mark it 'paid'
-- from your webhook. See README, "Taking money".
CREATE TABLE IF NOT EXISTS payments (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id       INT UNSIGNED NOT NULL,
  cart_token    CHAR(32)     NOT NULL,
  status        VARCHAR(16)  NOT NULL DEFAULT 'open',         -- open | paid | expired | refunded
  amount_cents  INT UNSIGNED NOT NULL DEFAULT 0,
  stub_count    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  payment_ref   VARCHAR(64)  NULL,                            -- your provider's id for the charge
  paid_at       DATETIME     NULL,
  shipped_at    DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_cart (cart_token),
  KEY ix_payments_status (status, created_at),
  CONSTRAINT fk_payments_game FOREIGN KEY (game_id) REFERENCES games (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The public ledger of drawn walls: winner, field, who else was in it, and both
-- halves of the proof (the sealed hash and, once revealed, the seed).
CREATE OR REPLACE VIEW v_game_log AS
SELECT g.code,
       g.title,
       g.drawn_at,
       wh.display_name                 AS winner,
       we.slot_index + 1               AS winning_stub,
       (SELECT COUNT(*) FROM results r WHERE r.game_id = g.id) AS field,
       (SELECT GROUP_CONCAT(DISTINCT lh.display_name ORDER BY lh.display_name SEPARATOR ', ')
          FROM results r
          JOIN holders lh ON lh.id = r.holder_id
         WHERE r.game_id = g.id AND r.outcome = 'lost' AND lh.id <> wh.id) AS losers,
       we.hat_slug                     AS winner_hat,
       we.build_slug                   AS winner_build,
       we.shoe_slug                    AS winner_shoes,
       we.item_slug                    AS winner_item,
       g.seal_hash,
       CASE WHEN g.seed_revealed = 1 THEN g.server_seed ELSE NULL END AS proof_seed
  FROM games g
  JOIN entries we ON we.id = g.winning_entry_id
  JOIN holders wh ON wh.id = we.holder_id
 WHERE g.status = 'complete' AND g.archived = 0
 ORDER BY g.drawn_at DESC;

-- ======================================================================
-- Auction (auction/): timed lots, proxy bidding, anti-snipe, buy-it-now
-- auc_lots one row per lot; auc_bidders a person registered on one lot (card on file,
-- reminded_at = the one "you have no card" mail); auc_bids every bid, auto-bids included;
-- auc_ship the winner's address; v_auction_log the "Past lots" table.
-- ======================================================================
CREATE TABLE IF NOT EXISTS auc_lots (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code              VARCHAR(16)  NOT NULL,
  title             VARCHAR(120) NOT NULL,
  blurb             TEXT             NULL,
  open_bid_cents    INT UNSIGNED NOT NULL DEFAULT 0,
  reserve_cents     INT UNSIGNED     NULL,
  bin_cents         INT UNSIGNED     NULL,
  bin_visible       TINYINT(1)   NOT NULL DEFAULT 1,
  bin_mode          ENUM('until_first_bid','always') NOT NULL DEFAULT 'until_first_bid',
  increment_cents   INT UNSIGNED NOT NULL DEFAULT 100,
  engine            ENUM('proxy','plain') NOT NULL DEFAULT 'proxy',
  antisnipe         TINYINT(1)   NOT NULL DEFAULT 1,
  antisnipe_window  INT UNSIGNED NOT NULL DEFAULT 120,
  antisnipe_extend  INT UNSIGNED NOT NULL DEFAULT 120,
  extensions        INT UNSIGNED NOT NULL DEFAULT 0,
  status            ENUM('draft','live','ended','settled','cancelled') NOT NULL DEFAULT 'draft',
  starts_at         DATETIME         NULL,
  ends_at           DATETIME         NULL,
  ended_at          DATETIME         NULL,
  current_cents     INT UNSIGNED NOT NULL DEFAULT 0,
  bid_count         INT UNSIGNED NOT NULL DEFAULT 0,
  leader_bid_id     INT UNSIGNED     NULL,
  winning_bid_id    INT UNSIGNED     NULL,
  sold_via          ENUM('bid','bin') NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lots_code (code),
  KEY ix_lots_status (status, created_at),
  KEY ix_lots_close (status, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_lot_options (
  lot_id     INT UNSIGNED NOT NULL,
  catalog_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (lot_id, catalog_id),
  KEY ix_alo_catalog (catalog_id),
  CONSTRAINT fk_alo_lot     FOREIGN KEY (lot_id)     REFERENCES auc_lots(id) ON DELETE CASCADE,
  CONSTRAINT fk_alo_catalog FOREIGN KEY (catalog_id) REFERENCES catalog(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_bidders (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lot_id         INT UNSIGNED NOT NULL,
  display_name   VARCHAR(48)  NOT NULL,
  email          VARCHAR(190) NOT NULL,
  token          CHAR(32)     NOT NULL,
  hat_slug       VARCHAR(32)      NULL,
  build_slug     VARCHAR(32)      NULL,
  shoe_slug      VARCHAR(32)      NULL,
  item_slug      VARCHAR(32)      NULL,
  pay_customer VARCHAR(64)     NULL,
  payment_method  VARCHAR(64)     NULL,
  card_brand      VARCHAR(16)     NULL,
  card_last4      CHAR(4)         NULL,
  setup_session   VARCHAR(255)    NULL,
  reminded_at     DATETIME(6)     NULL,
  barred         TINYINT(1)   NOT NULL DEFAULT 0,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bidders_token (token),
  UNIQUE KEY uq_bidders_lot_email (lot_id, email),
  KEY ix_bidders_lot (lot_id, created_at),
  CONSTRAINT fk_bidders_lot FOREIGN KEY (lot_id) REFERENCES auc_lots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_bids (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lot_id       INT UNSIGNED NOT NULL,
  bidder_id    INT UNSIGNED NOT NULL,
  amount_cents INT UNSIGNED NOT NULL,
  max_cents    INT UNSIGNED NOT NULL,
  kind         ENUM('bid','auto','bin') NOT NULL DEFAULT 'bid',
  placed_at    DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY ix_bids_lot (lot_id, placed_at, id),
  KEY ix_bids_bidder (bidder_id),
  CONSTRAINT fk_bids_lot    FOREIGN KEY (lot_id)    REFERENCES auc_lots(id)     ON DELETE CASCADE,
  CONSTRAINT fk_bids_bidder FOREIGN KEY (bidder_id) REFERENCES auc_bidders(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_payments (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lot_id         INT UNSIGNED NOT NULL,
  bidder_id      INT UNSIGNED     NULL,
  kind           ENUM('setup','charge') NOT NULL,
  pay_object   VARCHAR(255) NOT NULL,
  payment_intent VARCHAR(255)     NULL,
  amount_cents   INT UNSIGNED NOT NULL DEFAULT 0,
  status         ENUM('open','succeeded','requires_action','failed','refunded')
                 NOT NULL DEFAULT 'open',
  recovery_url   TEXT             NULL,
  last_error     TEXT             NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at        DATETIME         NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_apayments_object (pay_object),
  KEY ix_apayments_intent (payment_intent),
  KEY ix_apayments_lot (lot_id, kind, status),
  KEY ix_apayments_bidder (bidder_id),
  CONSTRAINT fk_apayments_lot FOREIGN KEY (lot_id) REFERENCES auc_lots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_notices (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lot_id     INT UNSIGNED NOT NULL,
  recipient  VARCHAR(190) NOT NULL,
  role       VARCHAR(16)  NOT NULL,
  channel    VARCHAR(16)  NOT NULL DEFAULT 'email',
  status     VARCHAR(16)  NOT NULL DEFAULT 'queued',
  error      TEXT             NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at    DATETIME         NULL,
  PRIMARY KEY (id),
  KEY ix_anotices_lot (lot_id, status),
  CONSTRAINT fk_anotices_lot FOREIGN KEY (lot_id) REFERENCES auc_lots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_audit (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  lot_id     INT UNSIGNED     NULL,
  action     VARCHAR(48)  NOT NULL,
  detail     TEXT             NULL,
  ip         VARCHAR(45)      NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_aaudit_lot (lot_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auc_ship (
  lot_id       INT UNSIGNED NOT NULL,
  bidder_id    INT UNSIGNED NOT NULL,
  name         VARCHAR(120) NOT NULL,
  line1        VARCHAR(160) NOT NULL,
  line2        VARCHAR(160) NULL,
  city         VARCHAR(100) NOT NULL,
  region       VARCHAR(100) NULL,
  postal       VARCHAR(20)  NOT NULL,
  country      CHAR(2)      NOT NULL DEFAULT 'US',
  phone        VARCHAR(40)  NULL,
  note         VARCHAR(500) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (lot_id),
  KEY ix_ship_bidder (bidder_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE OR REPLACE VIEW v_auction_log AS
SELECT
  l.code,
  l.title,
  l.ended_at,
  l.status,
  l.sold_via,
  CASE WHEN l.winning_bid_id IS NULL THEN NULL ELSE wb.amount_cents END AS hammer_cents,
  wbr.display_name                                                     AS winner,
  wbr.hat_slug                                                         AS winner_hat,
  wbr.build_slug                                                       AS winner_build,
  wbr.shoe_slug                                                        AS winner_shoes,
  wbr.item_slug                                                        AS winner_item,
  l.bid_count,
  l.extensions,
  (SELECT COUNT(*) FROM auc_bidders b WHERE b.lot_id = l.id)           AS registered,
  (SELECT GROUP_CONCAT(DISTINCT b2.display_name ORDER BY b2.display_name SEPARATOR ', ')
     FROM auc_bids bd2
     JOIN auc_bidders b2 ON b2.id = bd2.bidder_id
     WHERE bd2.lot_id = l.id
       AND (wb.bidder_id IS NULL OR b2.id <> wb.bidder_id))            AS underbidders
FROM auc_lots l
LEFT JOIN auc_bids    wb  ON wb.id  = l.winning_bid_id
LEFT JOIN auc_bidders wbr ON wbr.id = wb.bidder_id
WHERE l.status IN ('settled','ended')
ORDER BY l.ended_at DESC;

-- ======================================================================
-- Chicken (chicken/): a falling price, first to claim takes it
-- drp_drops one row per drop (start, floor, step); drp_buyers the room; drp_reminders
-- "mail me before it opens"; v_drop_log the "Past drops" table.
-- ======================================================================
CREATE TABLE IF NOT EXISTS drp_drops (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code              VARCHAR(12)  NOT NULL,
  title             VARCHAR(160) NOT NULL,
  blurb             VARCHAR(400) NOT NULL DEFAULT '',
  status            ENUM('live','sold','expired','cancelled') NOT NULL DEFAULT 'live',
  start_cents       INT UNSIGNED NOT NULL,
  floor_cents       INT UNSIGNED NOT NULL DEFAULT 0,
  step_cents        INT UNSIGNED NOT NULL,
  step_seconds      INT UNSIGNED NOT NULL DEFAULT 60,
  opens_at          DATETIME     NOT NULL,
  ends_at           DATETIME     NOT NULL,
  taken_by          INT UNSIGNED NULL,
  taken_at          DATETIME(6)  NULL,
  taken_cents       INT UNSIGNED NULL,
  sold_via          ENUM('claim','admin') NULL,
  charge_status     ENUM('none','paid','failed','requires_action','refunded')
                    NOT NULL DEFAULT 'none',
  payment_intent    VARCHAR(64)  NULL,
  recovery_url      VARCHAR(512) NULL,
  notices_sent      TINYINT(1)   NOT NULL DEFAULT 0,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_drp_code (code),
  KEY ix_drp_status (status, ends_at),
  KEY ix_drp_taken (taken_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_buyers (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  drop_id           INT UNSIGNED NOT NULL,
  display_name      VARCHAR(40)  NOT NULL,
  email             VARCHAR(190) NOT NULL,
  token             CHAR(32)     NOT NULL,
  hat_slug          VARCHAR(40)  NOT NULL,
  build_slug        VARCHAR(40)  NOT NULL,
  shoe_slug         VARCHAR(40)  NOT NULL,
  item_slug         VARCHAR(40)  NOT NULL,
  alert_cents       INT UNSIGNED NULL,
  alerted_at        DATETIME     NULL,
  pay_customer   VARCHAR(64)  NULL,
  payment_method    VARCHAR(64)  NULL,
  card_brand        VARCHAR(24)  NULL,
  card_last4        CHAR(4)      NULL,
  barred            TINYINT(1)   NOT NULL DEFAULT 0,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_drp_buyer_token (token),
  UNIQUE KEY uq_drp_buyer_email (drop_id, email),
  KEY ix_drp_buyer_alert (drop_id, alert_cents, alerted_at),
  CONSTRAINT fk_drp_buyer_drop FOREIGN KEY (drop_id) REFERENCES drp_drops (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_options (
  drop_id     INT UNSIGNED NOT NULL,
  catalog_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (drop_id, catalog_id),
  KEY ix_drp_opt_catalog (catalog_id),
  CONSTRAINT fk_drp_opt_drop    FOREIGN KEY (drop_id)    REFERENCES drp_drops (id) ON DELETE CASCADE,
  CONSTRAINT fk_drp_opt_catalog FOREIGN KEY (catalog_id) REFERENCES catalog (id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_notices (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  drop_id     INT UNSIGNED NULL,
  to_email    VARCHAR(190) NOT NULL,
  role        VARCHAR(24)  NOT NULL,
  subject     VARCHAR(190) NOT NULL,
  body        TEXT         NOT NULL,
  ok          TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_drp_notice_drop (drop_id, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_payments (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  drop_id       INT UNSIGNED NULL,
  buyer_id      INT UNSIGNED NULL,
  object        VARCHAR(24)  NOT NULL,
  ref           VARCHAR(64)  NULL,
  amount_cents  INT UNSIGNED NOT NULL DEFAULT 0,
  status        VARCHAR(32)  NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_drp_pay_drop (drop_id),
  KEY ix_drp_pay_ref (ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_audit (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  drop_id     INT UNSIGNED NULL,
  action      VARCHAR(40)  NOT NULL,
  detail      TEXT         NULL,
  ip          VARCHAR(45)  NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_drp_audit_drop (drop_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS drp_reminders (
  id            INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  drop_id       INT UNSIGNED     NOT NULL,
  email         VARCHAR(190)     NOT NULL,
  lead_minutes  SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  off_token     CHAR(32)         NOT NULL,
  created_at    DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  sent_at       DATETIME(6)      NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_drp_rem (drop_id, email),
  UNIQUE KEY uq_drp_rem_token (off_token),
  KEY ix_drp_rem_due (sent_at, drop_id),
  CONSTRAINT fk_drp_rem_drop FOREIGN KEY (drop_id)
      REFERENCES drp_drops (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE OR REPLACE VIEW v_drop_log AS
SELECT d.code, d.title, d.status, d.start_cents, d.floor_cents, d.taken_cents,
       d.opens_at, d.ends_at, d.taken_at, d.charge_status,
       b.display_name AS taken_by_name,
       (SELECT COUNT(*) FROM drp_buyers x WHERE x.drop_id = d.id) AS room_size
  FROM drp_drops d
  LEFT JOIN drp_buyers b ON b.id = d.taken_by
 WHERE d.status IN ('sold','expired','cancelled')
 ORDER BY d.ends_at DESC;

-- ======================================================================
-- Last Call (lastcall/): a sealed-bid round, hash-chained bids
-- lc_rounds one row per round (seal_hash published at open, salt revealed at close);
-- lc_bids the commitments (prev_hash -> commit_hash); v_lastcall_log the "Past rounds" table.
-- ======================================================================
CREATE TABLE IF NOT EXISTS lc_rounds (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code             VARCHAR(12)  NOT NULL,
  title            VARCHAR(160) NOT NULL,
  blurb            VARCHAR(400) NOT NULL DEFAULT '',
  status           ENUM('open','closed','settled','cancelled') NOT NULL DEFAULT 'open',
  pricing          ENUM('second','first') NOT NULL DEFAULT 'second',
  min_cents        INT UNSIGNED NOT NULL DEFAULT 100,
  increment_cents  INT UNSIGNED NOT NULL DEFAULT 100,
  reserve_cents    INT UNSIGNED NOT NULL DEFAULT 0,
  opens_at         DATETIME     NOT NULL,
  closes_at        DATETIME     NOT NULL,
  seal_hash        CHAR(64)     NOT NULL,
  seal_salt        CHAR(64)     NOT NULL,
  seal_revealed    TINYINT(1)   NOT NULL DEFAULT 0,
  winner_bidder_id INT UNSIGNED NULL,
  winner_bid_cents INT UNSIGNED NULL,
  winner_pay_cents INT UNSIGNED NULL,
  runner_up_cents  INT UNSIGNED NULL,
  closed_at        DATETIME(6)  NULL,
  charge_status    ENUM('none','paid','failed','requires_action','refunded')
                   NOT NULL DEFAULT 'none',
  payment_intent   VARCHAR(64)  NULL,
  recovery_url     VARCHAR(512) NULL,
  notices_sent     TINYINT(1)   NOT NULL DEFAULT 0,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lc_code (code),
  KEY ix_lc_status (status, closes_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_bidders (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id        INT UNSIGNED NOT NULL,
  display_name    VARCHAR(40)  NOT NULL,
  email           VARCHAR(190) NOT NULL,
  token           CHAR(32)     NOT NULL,
  hat_slug        VARCHAR(40)  NOT NULL,
  build_slug      VARCHAR(40)  NOT NULL,
  shoe_slug       VARCHAR(40)  NOT NULL,
  item_slug       VARCHAR(40)  NOT NULL,
  pay_customer VARCHAR(64)  NULL,
  payment_method  VARCHAR(64)  NULL,
  card_brand      VARCHAR(24)  NULL,
  card_last4      CHAR(4)      NULL,
  barred          TINYINT(1)   NOT NULL DEFAULT 0,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lc_bidder_token (token),
  UNIQUE KEY uq_lc_bidder_email (round_id, email),
  CONSTRAINT fk_lc_bidder_round FOREIGN KEY (round_id) REFERENCES lc_rounds (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_bids (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id     INT UNSIGNED NOT NULL,
  bidder_id    INT UNSIGNED NOT NULL,
  amount_cents INT UNSIGNED NOT NULL,
  nonce        CHAR(32)     NOT NULL,
  prev_hash    CHAR(64)     NOT NULL,
  commit_hash  CHAR(64)     NOT NULL,
  superseded   TINYINT(1)   NOT NULL DEFAULT 0,
  created_at   DATETIME(6)  NOT NULL,
  PRIMARY KEY (id),
  KEY ix_lc_bid_round (round_id, id),
  KEY ix_lc_bid_live (round_id, superseded, amount_cents),
  CONSTRAINT fk_lc_bid_round  FOREIGN KEY (round_id)  REFERENCES lc_rounds (id)  ON DELETE CASCADE,
  CONSTRAINT fk_lc_bid_bidder FOREIGN KEY (bidder_id) REFERENCES lc_bidders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_options (
  round_id    INT UNSIGNED NOT NULL,
  catalog_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (round_id, catalog_id),
  KEY ix_lc_opt_catalog (catalog_id),
  CONSTRAINT fk_lc_opt_round   FOREIGN KEY (round_id)   REFERENCES lc_rounds (id) ON DELETE CASCADE,
  CONSTRAINT fk_lc_opt_catalog FOREIGN KEY (catalog_id) REFERENCES catalog (id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_notices (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id   INT UNSIGNED NULL,
  to_email   VARCHAR(190) NOT NULL,
  role       VARCHAR(24)  NOT NULL,
  subject    VARCHAR(190) NOT NULL,
  body       TEXT         NOT NULL,
  ok         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_lc_notice_round (round_id, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_payments (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id     INT UNSIGNED NULL,
  bidder_id    INT UNSIGNED NULL,
  object       VARCHAR(24)  NOT NULL,
  ref          VARCHAR(64)  NULL,
  amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
  status       VARCHAR(32)  NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_lc_pay_round (round_id),
  KEY ix_lc_pay_ref (ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS lc_audit (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  round_id   INT UNSIGNED NULL,
  action     VARCHAR(40)  NOT NULL,
  detail     TEXT         NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_lc_audit_round (round_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE OR REPLACE VIEW v_lastcall_log AS
SELECT r.code, r.title, r.status, r.pricing, r.min_cents, r.reserve_cents,
       r.winner_bid_cents, r.winner_pay_cents, r.runner_up_cents,
       r.opens_at, r.closes_at, r.closed_at, r.charge_status,
       b.display_name AS winner_name,
       (SELECT COUNT(*) FROM lc_bidders x WHERE x.round_id = r.id) AS room_size,
       (SELECT COUNT(*) FROM lc_bids y WHERE y.round_id = r.id AND y.superseded = 0) AS bid_count
  FROM lc_rounds r
  LEFT JOIN lc_bidders b ON b.id = r.winner_bidder_id
 WHERE r.status IN ('closed','settled','cancelled')
 ORDER BY r.closes_at DESC;

-- ======================================================================
-- Wall (wall/): a group buy, the price drops as pledges pass each tier
-- psh_runs one row per run (floor, cap, closing time); psh_tiers the price ladder;
-- psh_pledges one per buyer, charged once at the close at the one final price;
-- v_wall_log the "Past runs" table.
-- ======================================================================
CREATE TABLE IF NOT EXISTS psh_runs (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code              VARCHAR(12)  NOT NULL,
  title             VARCHAR(160) NOT NULL,
  blurb             VARCHAR(400) NOT NULL DEFAULT '',
  status            ENUM('open','locked','settled','expired','cancelled')
                    NOT NULL DEFAULT 'open',
  floor_qty         INT UNSIGNED NOT NULL DEFAULT 1,
  cap_qty           INT UNSIGNED NULL,
  max_per_buyer     INT UNSIGNED NOT NULL DEFAULT 5,
  ship_cents        INT UNSIGNED NOT NULL DEFAULT 0,   -- flat per-buyer shipping; >0 asks for an address
  opens_at          DATETIME     NOT NULL,
  closes_at         DATETIME     NOT NULL,
  final_unit_cents  INT UNSIGNED NULL,
  final_qty         INT UNSIGNED NULL,
  settled_at        DATETIME     NULL,
  notices_sent      TINYINT(1)   NOT NULL DEFAULT 0,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_psh_code (code),
  KEY ix_psh_status (status, closes_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_tiers (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id      INT UNSIGNED NOT NULL,
  min_qty     INT UNSIGNED NOT NULL,
  unit_cents  INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_psh_tier (run_id, min_qty),
  CONSTRAINT fk_psh_tier_run FOREIGN KEY (run_id) REFERENCES psh_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_buyers (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id          INT UNSIGNED NOT NULL,
  display_name    VARCHAR(40)  NOT NULL,
  email           VARCHAR(190) NOT NULL,
  token           CHAR(32)     NOT NULL,
  share_code      CHAR(8)      NOT NULL,
  referred_by     INT UNSIGNED NULL,
  hat_slug        VARCHAR(40)  NOT NULL,
  build_slug      VARCHAR(40)  NOT NULL,
  shoe_slug       VARCHAR(40)  NOT NULL,
  item_slug       VARCHAR(40)  NOT NULL,
  pay_customer VARCHAR(64)  NULL,
  payment_method  VARCHAR(64)  NULL,
  card_brand      VARCHAR(24)  NULL,
  card_last4      CHAR(4)      NULL,
  ship_name       VARCHAR(80)  NULL,
  ship_line1      VARCHAR(120) NULL,
  ship_line2      VARCHAR(120) NULL,
  ship_city       VARCHAR(60)  NULL,
  ship_state      CHAR(2)      NULL,
  ship_postal     VARCHAR(10)  NULL,
  barred          TINYINT(1)   NOT NULL DEFAULT 0,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_psh_buyer_token (token),
  UNIQUE KEY uq_psh_buyer_share (share_code),
  UNIQUE KEY uq_psh_buyer_email (run_id, email),
  KEY ix_psh_buyer_ref (referred_by),
  CONSTRAINT fk_psh_buyer_run FOREIGN KEY (run_id) REFERENCES psh_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_pledges (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id         INT UNSIGNED NOT NULL,
  buyer_id       INT UNSIGNED NOT NULL,
  qty            INT UNSIGNED NOT NULL DEFAULT 1,
  status         ENUM('in','out','charged','failed','refunded') NOT NULL DEFAULT 'in',
  charged_cents  INT UNSIGNED NULL,
  unit_cents     INT UNSIGNED NULL,
  payment_intent VARCHAR(64)  NULL,
  recovery_url   VARCHAR(512) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_psh_pledge (run_id, buyer_id),
  KEY ix_psh_pledge_live (run_id, status),
  CONSTRAINT fk_psh_pledge_run   FOREIGN KEY (run_id)   REFERENCES psh_runs (id)   ON DELETE CASCADE,
  CONSTRAINT fk_psh_pledge_buyer FOREIGN KEY (buyer_id) REFERENCES psh_buyers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_options (
  run_id      INT UNSIGNED NOT NULL,
  catalog_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (run_id, catalog_id),
  KEY ix_psh_opt_catalog (catalog_id),
  CONSTRAINT fk_psh_opt_run     FOREIGN KEY (run_id)     REFERENCES psh_runs (id) ON DELETE CASCADE,
  CONSTRAINT fk_psh_opt_catalog FOREIGN KEY (catalog_id) REFERENCES catalog (id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_notices (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id     INT UNSIGNED NULL,
  to_email   VARCHAR(190) NOT NULL,
  role       VARCHAR(24)  NOT NULL,
  subject    VARCHAR(190) NOT NULL,
  body       TEXT         NOT NULL,
  ok         TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_psh_notice_run (run_id, role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_payments (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id       INT UNSIGNED NULL,
  buyer_id     INT UNSIGNED NULL,
  object       VARCHAR(24)  NOT NULL,
  ref          VARCHAR(64)  NULL,
  amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
  status       VARCHAR(32)  NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_psh_pay_run (run_id),
  KEY ix_psh_pay_ref (ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS psh_audit (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id     INT UNSIGNED NULL,
  action     VARCHAR(40)  NOT NULL,
  detail     TEXT         NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_psh_audit_run (run_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE OR REPLACE VIEW v_wall_log AS
SELECT r.code, r.title, r.status, r.floor_qty, r.cap_qty,
       r.final_unit_cents, r.final_qty, r.opens_at, r.closes_at, r.settled_at,
       (SELECT COUNT(*) FROM psh_buyers b WHERE b.run_id = r.id) AS room_size,
       (SELECT COALESCE(SUM(p.qty),0) FROM psh_pledges p
         WHERE p.run_id = r.id AND p.status IN ('in','charged')) AS units,
       (SELECT MIN(t.unit_cents) FROM psh_tiers t WHERE t.run_id = r.id) AS best_price,
       (SELECT MAX(t.unit_cents) FROM psh_tiers t WHERE t.run_id = r.id) AS opening_price
  FROM psh_runs r
 WHERE r.status IN ('settled','expired','cancelled')
 ORDER BY r.closes_at DESC;
