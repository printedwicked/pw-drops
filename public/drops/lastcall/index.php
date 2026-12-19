<?php
/* Last Call — the bidder's page.
 *
 * index.php is the bidder's page and never emits the admin markup. admin.php
 * defines LC_ADMIN and requires this file, and admin.php is the only thing
 * behind HTTP Basic auth — so the drawer exists in exactly one document, on one
 * URL, and that URL asks for a password before PHP runs a line of it.
 *
 * Every privileged call in api.php still checks X-Admin-Token independently.
 * Hiding the UI is not what stops a stranger opening a round; it is what stops
 * them seeing the control exists.
 */
$IS_ADMIN = defined('LC_ADMIN') && LC_ADMIN === true;

/* Not announced yet? Then the public gets a 404 and you get the page.
   The switch is an empty file named .hidden in this folder; delete it to
   open the page (includes/drops/hidden.php). */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/drops/hidden.php';
dropHiddenPage('/drops/lastcall/', $IS_ADMIN);


$v_css = @filemtime(__DIR__ . '/styles.css')            ?: 0;
$v_drops = @filemtime(__DIR__ . '/../shared/drops.css')   ?: 0;   // the rules every drops app shares
/* One copy of each, in /drops/shared/, for every app under /drops/. */
$v_esc = @filemtime(__DIR__ . '/../shared/escape.js')   ?: 0;
$v_fig = @filemtime(__DIR__ . '/../shared/figures.js')  ?: 0;
$v_brd = @filemtime(__DIR__ . '/../shared/board.js')    ?: 0;
$v_pik = @filemtime(__DIR__ . '/../shared/picker.js')   ?: 0;
$v_app = @filemtime(__DIR__ . '/app.js')                ?: 0;
$v_ped = @filemtime(__DIR__ . '/../shared/pooledit.js') ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Last Call — one hidden bid each, opened all at once</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Big+Shoulders+Display:wght@500;700;800&family=Space+Grotesk:wght@400;500;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/head.php'; ?>

<!-- The rules every drops app shares, then this page's own; then the two
     light companions in the same order, so every dark rule still comes
     before every light one. -->
<link rel="stylesheet" href="/drops/shared/drops.css?v=<?= $v_drops ?>">
<link rel="stylesheet" href="styles.css?v=<?= $v_css ?>">
<?php pw_light_css('/drops/shared/drops.light.css'); ?>
<?php pw_light_css('/drops/' . basename(__DIR__) . '/styles.light.css'); ?>

<style>
  body { padding-top: var(--pw-chrome-h); }

  /* ---- The clock --------------------------------------------------------
     Nothing on this page moves except the time remaining, so that is what
     gets the room. No price, because there isn't one yet — which is the
     whole point, and the layout should feel like it. */
  .seal { text-align: center; padding: clamp(1.5rem, 4vw, 3rem) 1rem 1rem; }
  .seal__clock {
    font-family: var(--mono); font-variant-numeric: tabular-nums; font-weight: 700;
    font-size: clamp(2.6rem, 11vw, 6.5rem); line-height: .9; letter-spacing: -.03em;
    color: var(--brass); display: block;
  }
  .seal__label { font-family: var(--body); font-size: .95rem; color: var(--bone-2); margin: .8rem 0 0; }
  .seal__label strong { color: var(--bone); font-weight: 500; }
  .seal__counts { font-family: var(--mono); font-size: 1rem; color: var(--bone); margin: .6rem 0 0; }

  /* The published commitment. Monospace and allowed to wrap mid-hash — it is
     64 characters and a phone is 40 wide; the alternative is an ellipsis, and
     a truncated commitment is not a commitment. */
  .seal__hash {
    font-family: var(--mono); font-size: .72rem; color: var(--bone-2);
    word-break: break-all; max-width: 44rem; margin: 1rem auto 0; line-height: 1.5;
  }
  .seal__hash b { color: var(--brass); font-weight: 400; }

  .bidbox2 { max-width: 34rem; margin: 1.4rem auto 0; }
  .bidbox2__row { display: flex; gap: .6rem; align-items: flex-end; justify-content: center; flex-wrap: wrap; }
  .sealbtn {
    font-family: var(--display); font-size: clamp(1.15rem, 4vw, 1.6rem); letter-spacing: .02em;
    padding: .55em 1.4em; cursor: pointer; border: 2px solid var(--brass);
    background: var(--brass); color: var(--on-bone); border-radius: 3px;
  }
  .sealbtn:disabled { opacity: .35; cursor: not-allowed; }
  .sealbtn:not(:disabled):hover { background: var(--brass-bright); }
  .mybid { font-family: var(--body); font-size: .9rem; color: var(--bone-2); margin: .8rem 0 0; text-align: center; }
  .mybid strong { color: var(--mint); font-weight: 500; }
  .mybid code { font-family: var(--mono); font-size: .72rem; word-break: break-all; color: var(--bone-2); }

  /* ---- The reveal -------------------------------------------------------- */
  .reveal { max-width: 52rem; margin: 0 auto; padding: 0 var(--gap); }
  .reveal__head { font-family: var(--display); font-size: clamp(1.6rem, 6vw, 3rem);
                  color: var(--bone); margin: 0 0 .2em; text-align: center; }
  .reveal__price { font-family: var(--mono); font-size: clamp(1.4rem, 5vw, 2.2rem);
                   color: var(--brass); text-align: center; margin: 0; }
  .reveal__note { color: var(--bone-2); text-align: center; font-size: .95rem; margin: .8rem 0 0; }
  .reveal__note em { color: var(--mint); font-style: normal; }

  /* The verifier's verdict. Loud on purpose: it is the only claim on this page
     that a visitor can check rather than take. */
  .verdict { margin: 1.2rem 0; padding: .9rem 1rem; border-radius: 3px;
             border: 1px solid var(--line); font-family: var(--body); font-size: .92rem; }
  .verdict--ok   { border-color: var(--mint); color: var(--mint); }
  .verdict--bad  { border-color: var(--rose); color: var(--rose); }
  .verdict--busy { color: var(--bone-2); }
  .verdict b { font-weight: 500; }

  .chain { width: 100%; border-collapse: collapse; font-family: var(--mono); font-size: .76rem; }
  .chain th, .chain td { text-align: left; padding: 5px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
  .chain th { color: var(--bone-2); font-weight: 400; }
  .chain td.hash { word-break: break-all; color: var(--bone-2); max-width: 16rem; }
  .chain tr.is-dead td { opacity: .45; text-decoration: line-through; }
  .chain tr.is-win td { color: var(--brass); }
  .chain__wrap { overflow-x: auto; }

  .stickup__status { font-size: .85rem; margin: .4rem 0 0; }
  .stickup__status.ok  { color: var(--mint); }
  .stickup__status.bad { color: var(--rose); }
  #adminClip video { max-width: 100%; border-radius: 3px; }
</style>
</head>
<body>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/stage.html'; ?>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/nav.php'; ?>

<a class="skip" href="#floor">Skip to the room</a>

<header class="masthead">
  <div class="masthead__inner">
    <p class="eyebrow">Last Call <span class="dot"></span> <span id="roundCode">LC0000</span></p>
    <h1 class="wordmark" id="roundTitle"><?= cms_block('lastcall-wordmark-sealing-the-envelopes', 'Sealing the envelopes…') ?></h1>

    <div class="masthead__copy">
      <h2 class="standfirst"><?= cms_block('lastcall-standfirst-one-bid-each-and', '
        One bid each, and nobody sees a thing.
        <br>Not the room, not the other bidders, not me.
        <br>When the clock stops, every envelope opens at once.
      ') ?></h2>
      <p class="masthead__note" id="pricingNote">Your card is held by the payment provider, never here, and only the
        winner is charged. <span id="modeNote"></span></p>
    </div>
  </div>
<?php if ($IS_ADMIN): ?>
  <button class="ghost-btn masthead__admin" id="openAdmin" aria-haspopup="dialog">Admin Configurations</button>
<?php endif; ?>
</header>

<!-- ================================================================= clock -->
<section class="seal" aria-live="polite">
  <span class="seal__clock" id="clock">—</span>
  <p class="seal__label" id="clockLabel">Waiting for a round to open.</p>
  <p class="seal__counts" id="counts"></p>

  <div class="bidbox2">
    <div class="bidbox2__row">
      <label class="field field--money"><span>Your bid</span>
        <input id="bidAmount" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00"></label>
      <button class="sealbtn" id="sealBid" disabled>Seal it</button>
    </div>
    <p class="mybid" id="myBidLine"></p>
  </div>

  <p class="seal__hash" id="sealLine"></p>
</section>

<!-- ================================================================ reveal -->
<section class="reveal" id="revealBox" hidden>
  <h2 class="reveal__head" id="revealHead"></h2>
  <p class="reveal__price" id="revealPrice"></p>
  <p class="reveal__note" id="revealNote"></p>

  <div class="verdict verdict--busy" id="verdict">Checking the chain in your browser…</div>

  <div class="chain__wrap">
    <table class="chain">
      <thead><tr><th>#</th><th>Who</th><th>Bid</th><th>Sealed at</th><th>Commitment</th></tr></thead>
      <tbody id="chainBody"></tbody>
    </table>
  </div>
  <p class="reveal__note"><?= cms_block('lastcall-reveal-note-struck-through-rows-are', 'Struck-through rows are bids that were replaced before the close. They stay
    in the chain because removing one would break every link after it — which is exactly what makes
    the chain worth checking.') ?></p>
</section>

<!-- ================================================================== room -->
<section class="floor" id="floor">
  <h2 class="section-head">The room <span class="count" id="headCount"></span></h2>
  <canvas id="board" class="board" width="1000" height="340"
          aria-label="Everyone in this round, drawn as stick figures"></canvas>
  <p class="floor__text" id="roomText">Nobody here yet.</p>
</section>

<!-- ================================================================= steps -->
<section class="steps">
  <ol class="steps__list">

    <li class="step" id="stepOne">
      <h3 class="step__head"><span class="step__n">1</span> Build somebody and stand in the room</h3>
      <div class="step__body">
        <p class="step__note">Standing in the room is free. It shows you are here; it says nothing
          about what you are willing to pay.</p>

        <div class="builder">
          <div class="builder__stage">
            <canvas id="preview" width="150" height="190" aria-label="Your figure"></canvas>
            <button class="ghost-btn" id="randomise" type="button">Surprise me</button>
          </div>
          <div class="builder__controls">
            <fieldset class="opt"><legend class="opt__legend">Ready-made characters</legend>
              <div class="opt__row opt__row--items" id="presetRow" role="radiogroup" aria-label="Ready-made characters"></div></fieldset>
            <fieldset class="opt"><legend class="opt__legend">Head</legend>
              <div class="opt__row opt__row--items" id="headRow" role="radiogroup" aria-label="Head"></div></fieldset>
            <fieldset class="opt"><legend class="opt__legend">Body</legend>
              <div class="opt__row opt__row--items" id="buildRow" role="radiogroup" aria-label="Body"></div></fieldset>
            <fieldset class="opt"><legend class="opt__legend">Legs &amp; feet</legend>
              <div class="opt__row opt__row--items" id="shoeRow" role="radiogroup" aria-label="Legs and feet"></div>
              <p class="opt__tagline" id="shoeTagline"></p></fieldset>
            <fieldset class="opt"><legend class="opt__legend">Holding</legend>
              <div class="opt__row opt__row--items" id="itemRow" role="radiogroup" aria-label="Item"></div></fieldset>
          </div>
        </div>

        <div class="field-row">
          <label class="field"><span>Name on the board</span>
            <input id="bidderName" maxlength="40" autocomplete="nickname" placeholder="Up to 40 characters"></label>
          <label class="field"><span>Email</span>
            <input id="bidderEmail" type="email" autocomplete="email" placeholder="you@example.com"></label>
        </div>
        <button class="solid-btn" id="joinRoom">Stand in the room</button>
        <p class="step__hint" id="joinHint"></p>
      </div>
    </li>

    <li class="step" id="stepTwo">
      <h3 class="step__head"><span class="step__n">2</span> Put a card down</h3>
      <div class="step__body">
        <p class="step__note">The winner is charged the moment the clock stops, so the card has to be
          there before a bid can be sealed. The payment provider holds it; this site never sees the number. Nothing
          is charged unless you win.</p>
        <button class="solid-btn" id="addCard" disabled>Add a card</button>
        <p class="card__state" id="cardState">Finish step 1 first.</p>
      </div>
    </li>

    <li class="step" id="stepThree">
      <h3 class="step__head"><span class="step__n">3</span> Name your number</h3>
      <div class="step__body" id="howItWorks">
        <p class="step__note" id="ruleNote"></p>
        <p class="step__note">You can change it as often as you like until the clock stops. Every
          version is committed to the public chain the instant it lands, so the history is provable —
          but only the last one counts.</p>
      </div>
    </li>
  </ol>
</section>

<!-- =============================================================== the item -->
<section class="lotcard" id="shotSection" hidden>
  <h2 class="section-head"><?= cms_block('lastcall-section-head-what-it-is', 'What it is') ?></h2>
  <p class="lotcard__blurb" id="roundBlurb"></p>
  <div class="shots" id="roundShots"></div>
  <div class="shot shot--clip" id="roundClip" hidden></div>
</section>

<!-- ============================================================== history -->
<section class="ledger">
  <h2 class="section-head"><?= cms_block('lastcall-section-head-every-round-so-far', 'Every round so far') ?></h2>
  <table class="ledger__table">
    <thead><tr><th>Round</th><th>Bids</th><th>Top bid</th><th>Paid</th><th>Who</th></tr></thead>
    <tbody id="ledgerBody"></tbody>
  </table>
  <p class="ledger__empty" id="ledgerEmpty">Nothing has finished yet.</p>
</section>

<footer class="footer">
  <p><span class="footer__label" id="footer">What's going on here:</span> One item, one hidden bid
    each. Before bidding opened, this page published a hash of a secret salt. Every bid, the instant
    it arrives, gets a commitment built from that salt, the amount and the bid before it — published
    immediately, while the amount stays hidden. At the close, the salt and every amount are published
    too, and your own browser recomputes the whole chain before it will show you a result. That
    proves no bid was added, removed, altered or reordered after it was placed.
    <br><br>What it does not prove: that I never looked. I own the database and the amounts are in
    it. A scheme that fixed that would need every bidder to come back after the close to reveal their
    own bid, and most never would — their bids would be void and the auction would be decided by who
    checked their email. Saying this plainly is worth more than a claim you could not check.</p>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>

<?php if ($IS_ADMIN): ?>
<?php include __DIR__ . '/drawer.php'; ?>
<?php endif; ?>

<?php if ($IS_ADMIN && defined('ADMIN_TOKEN') && ADMIN_TOKEN !== ''): ?>
<!-- Reaching this markup means admin.php already checked HTTP Basic and the
     page is sent no-store and noindex. Anyone who can read this script tag
     could have read config.php by the same access. json_encode, not bare
     interpolation, so quotes and slashes cannot break out of the literal. -->
<script>window.LC_ADMIN_TOKEN = <?= json_encode(ADMIN_TOKEN, JSON_UNESCAPED_SLASHES) ?>;</script>
<?php endif; ?>

<script src="../shared/escape.js?v=<?= $v_esc ?>"></script>
<script src="../shared/figures.js?v=<?= $v_fig ?>"></script>
<script src="../shared/board.js?v=<?= $v_brd ?>"></script>
<script src="../shared/picker.js?v=<?= $v_pik ?>"></script>
<?php if ($IS_ADMIN): /* the pool editor is drawer-only, so it is not
     served to the public at all */ ?>
<script src="../shared/pooledit.js?v=<?= $v_ped ?>"></script>
<?php endif; ?>
<script src="app.js?v=<?= $v_app ?>"></script>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/scripts.php'; ?>
</body>
</html>
