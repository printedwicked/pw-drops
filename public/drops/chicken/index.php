<?php
/* Chicken — the buyer's page.
 *
 * Cache-busting: these filenames never change, so without the mtime stamp an
 * edited file would not reach anyone who had already visited. __DIR__ is this
 * page's own folder, so the paths stay correct wherever the page moves.
 */

/* ---- Who is allowed to see the drawer ------------------------------------
   index.php is the buyer's page and never emits the admin markup. admin.php
   defines CK_ADMIN and requires this file, and admin.php is the only thing
   behind HTTP Basic auth — so the drawer exists in exactly one document, on
   exactly one URL, and that URL asks for a password before PHP runs a line.

   This is the outer layer only. Every privileged call in api.php still checks
   X-Admin-Token against ADMIN_TOKEN independently, so hiding the UI is not what
   stops a stranger opening a drop — it is what stops them seeing the control
   exists. */
$IS_ADMIN = defined('CK_ADMIN') && CK_ADMIN === true;

/* Not announced yet? Then the public gets a 404 and you get the page.
   The switch is an empty file named .hidden in this folder; delete it to
   open the page (includes/drops/hidden.php). */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/drops/hidden.php';
dropHiddenPage('/drops/chicken/', $IS_ADMIN);

$v_css = @filemtime(__DIR__ . '/styles.css')            ?: 0;
$v_drops = @filemtime(__DIR__ . '/../shared/drops.css')   ?: 0;   // the rules every drops app shares
/* figures.js, board.js and picker.js live in /drops/shared/ — one copy for
   every app under /drops/, so a new head or preset appears everywhere at once.
   The cache-buster still comes from each file's own mtime at its shared path. */
$v_esc = @filemtime(__DIR__ . '/../shared/escape.js')   ?: 0;
$v_fig = @filemtime(__DIR__ . '/../shared/figures.js')  ?: 0;
$v_brd = @filemtime(__DIR__ . '/../shared/board.js')    ?: 0;
$v_pik = @filemtime(__DIR__ . '/../shared/picker.js')   ?: 0;
$v_app = @filemtime(__DIR__ . '/app.js')                ?: 0;
$v_ped = @filemtime(__DIR__ . '/../shared/pooledit.js') ?: 0;
$v_sqk = @filemtime(__DIR__ . '/squawk.js')             ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Chicken — the longer you wait, the cheaper it gets</title>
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
  /* Site chrome is position:fixed and out of flow, so pad the body by exactly
     its height. --pw-chrome-h comes from stage.css, so this follows it. */
  body { padding-top: var(--pw-chrome-h); }

  /* ---- The falling price ------------------------------------------------
     The one thing on this page that moves on its own, so it gets the whole
     top of the screen and nothing competes with it. Space Mono and
     tabular-nums because a proportional font makes the number jitter
     sideways every time a digit changes, and a price that twitches reads as
     broken rather than urgent. */
  .tick {
    text-align: center;
    padding: clamp(1.5rem, 4vw, 3rem) 1rem 1rem;
  }
  .tick__price {
    font-family: var(--mono);
    font-variant-numeric: tabular-nums;
    font-weight: 700;
    font-size: clamp(3.5rem, 15vw, 9rem);
    line-height: 0.9;
    letter-spacing: -0.04em;
    color: var(--brass);
    display: block;
    transition: color 140ms linear;
  }
  /* Half a second of pale gold on each tick. Long enough to notice out of the
     corner of an eye, short enough not to be a flash. prefers-reduced-motion
     turns it off — this is decoration, and the number itself still changes. */
  .tick__price.is-falling { color: var(--brass-bright); }
  @media (prefers-reduced-motion: reduce) {
    .tick__price { transition: none; }
    .tick__price.is-falling { color: var(--brass); }
  }
  .tick__meta {
    font-family: var(--body);
    font-size: 0.95rem;
    color: var(--bone-2);
    margin: 0.75rem 0 0;
  }
  .tick__meta strong { color: var(--bone); font-weight: 500; }
  .tick__rungs {
    display: flex; gap: 3px; justify-content: center; flex-wrap: wrap;
    margin: 1rem auto 0; max-width: 40rem;
  }
  /* One pip per remaining price step. A number ("14 steps left") is precise and
     says nothing; a row of pips shrinking in front of you is the actual
     feeling of the thing. */
  .tick__rung {
    width: 10px; height: 4px; border-radius: 2px;
    background: var(--brass); opacity: 0.32;
  }
  .tick__rung--next { opacity: 0.9; }
  .tick__rung--floor { background: var(--rose); opacity: 0.8; width: 16px; }

  .take {
    display: block; width: min(24rem, 90vw); margin: 1.5rem auto 0;
    font-family: var(--display);
    font-size: clamp(1.4rem, 5vw, 2.1rem); letter-spacing: 0.02em;
    padding: 0.7em 1em; cursor: pointer;
    border: 2px solid var(--brass);
    background: var(--brass); color: #14110C;
    border-radius: 3px;
  }
  .take:disabled { opacity: 0.35; cursor: not-allowed; }
  .take:not(:disabled):hover { background: var(--brass-bright); }
  .take__note { text-align: center; font-size: 0.85rem; color: var(--bone-2); margin: 0.6rem 0 0; }

  /* The alert row. Deliberately quiet — it is the consolation prize for not
     being able to sit on the page, not the main action. */
  .alert-row { display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center; }
  .alert-row input { width: 7rem; }
  .alert-state { font-size: 0.85rem; color: var(--bone-2); margin: 0.5rem 0 0; }

  .gone { text-align: center; padding: 1rem; }
  .gone__who { font-family: var(--display);
               font-size: clamp(1.6rem, 6vw, 3rem); color: var(--bone); margin: 0; }
  .gone__at  { font-family: "Space Mono", monospace; color: var(--brass); font-size: 1.4rem; }

  /* Upload status lines, inline so a file-upload order cannot leave them
     unstyled — the same reason the raffle's restyle panel carries its own. */
  .stickup__status { font-size: 0.85rem; margin: 0.4rem 0 0; }
  .stickup__status.ok  { color: var(--mint); }
  .stickup__status.bad { color: var(--rose); }
  .shot--clip { position: relative; }
  #adminClip video { max-width: 100%; border-radius: 3px; }
</style>
</head>
<body>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/stage.html'; ?>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/nav.php'; ?>

<a class="skip" href="#floor">Skip to the room</a>

<header class="masthead">
  <div class="masthead__inner">
    <p class="eyebrow">Chicken <span class="dot"></span> <span id="dropCode">CK0000</span></p>
    <h1 class="wordmark" id="dropTitle"><?= cms_block('chicken-wordmark-winding-the-clock', 'Winding the clock…') ?></h1>

    <div class="masthead__copy">
      <h2 class="standfirst"><?= cms_block('chicken-standfirst-the-price-only-goes', '
        The price only goes down.
        <br>The first person to stop it pays what it says.
        <br>Everybody else pays nothing and gets nothing.
      ') ?></h2>
      <p class="masthead__note">Waiting makes it cheaper and makes it likelier that somebody else
        takes it first. That is the entire game. Your card is held by the payment provider, never here, and it is
        charged the moment you claim — there is no pay-later. <span id="modeNote"></span></p>
    </div>
  </div>
<?php if ($IS_ADMIN): ?>
  <button class="ghost-btn masthead__admin" id="openAdmin" aria-haspopup="dialog">Admin Configurations</button>
<?php endif; ?>
</header>

<!-- ================================================================ price -->
<section class="tick" aria-live="polite">
  <span class="tick__price" id="priceNow">—</span>
  <p class="tick__meta" id="tickMeta">Waiting for a drop to open.</p>
  <div class="tick__rungs" id="rungRow" aria-hidden="true"></div>

  <button class="take" id="claimBtn" disabled>Take it</button>
  <p class="take__note" id="claimNote">Join the room and put a card down first.</p>

  <!-- Shown only while the clock has not started. Everything a person needs to
       decide whether to come back: when, what it opens at, and a way to be
       told. Hidden the moment it goes live — at that point the price itself is
       the message. -->
  <div class="sched" id="schedBox" hidden>
    <p class="sched__when">Starts <strong id="schedWhen">—</strong></p>
    <p class="sched__price">Opening price <strong id="schedPrice">—</strong>,
      falling to a floor of <strong id="schedFloor">—</strong>.</p>
    <form class="sched__remind" id="remindForm">
      <label class="field"><span>Tell me before it starts</span>
        <input id="remindEmail" type="email" inputmode="email" autocomplete="email"
               placeholder="you@example.com" required></label>
      <label class="field field--narrow"><span>How long before</span>
        <select id="remindLead">
          <option value="5">5 minutes</option>
          <option value="10" selected>10 minutes</option>
          <option value="15">15 minutes</option>
          <option value="30">30 minutes</option>
          <option value="60">1 hour</option>
          <option value="120">2 hours</option>
          <option value="1440">1 day</option>
        </select></label>
      <button class="solid-btn" id="remindGo" type="submit">Remind me</button>
    </form>
    <p class="sched__note" id="remindState">One email about this one drop. No list,
      and an unsubscribe link in it either way.</p>
  </div>

  <div class="gone" id="goneBox" hidden>
    <p class="gone__who" id="goneWho"></p>
    <p class="gone__at"><span id="goneAt"></span></p>
    <p class="take__note" id="goneNote"></p>
  </div>
</section>

<!-- ================================================================= room -->
<section class="floor" id="floor">
  <h2 class="section-head">The room <span class="count" id="headCount"></span></h2>
  <canvas id="board" class="board" width="1000" height="340"
          aria-label="Everyone watching this drop, drawn as stick figures"></canvas>
  <p class="floor__text" id="roomText">Nobody here yet.</p>
</section>

<!-- ================================================================ steps -->
<section class="steps">
  <ol class="steps__list">

    <li class="step" id="stepOne">
      <h3 class="step__head"><span class="step__n">1</span> Build somebody and stand in the room</h3>
      <div class="step__body">
        <p class="step__note">Standing in the room is free and commits you to nothing. It is how you
          get told when the price reaches a number you care about.</p>

        <div class="builder">
          <div class="builder__stage">
            <canvas id="preview" width="150" height="190" aria-label="Your figure"></canvas>
            <button class="ghost-btn" id="randomise" type="button">Surprise me</button>
          </div>

          <div class="builder__controls">
            <fieldset class="opt">
              <legend class="opt__legend">Ready-made characters</legend>
              <div class="opt__row opt__row--items" id="presetRow" role="radiogroup" aria-label="Ready-made characters"></div>
            </fieldset>
            <fieldset class="opt">
              <legend class="opt__legend">Head</legend>
              <div class="opt__row opt__row--items" id="headRow" role="radiogroup" aria-label="Head"></div>
            </fieldset>
            <fieldset class="opt">
              <legend class="opt__legend">Body</legend>
              <div class="opt__row opt__row--items" id="buildRow" role="radiogroup" aria-label="Body"></div>
            </fieldset>
            <fieldset class="opt">
              <legend class="opt__legend">Legs &amp; feet</legend>
              <div class="opt__row opt__row--items" id="shoeRow" role="radiogroup" aria-label="Legs and feet"></div>
              <p class="opt__tagline" id="shoeTagline"></p>
            </fieldset>
            <fieldset class="opt">
              <legend class="opt__legend">Wielding</legend>
              <div class="opt__row opt__row--items" id="itemRow" role="radiogroup" aria-label="Item"></div>
            </fieldset>
          </div>
        </div>

        <div class="field-row">
          <label class="field"><span>Name on the board</span>
            <input id="buyerName" maxlength="40" autocomplete="nickname" placeholder="Up to 40 characters"></label>
          <label class="field"><span>Email</span>
            <input id="buyerEmail" type="email" autocomplete="email" placeholder="you@example.com"></label>
        </div>
        <button class="solid-btn" id="joinRoom">Stand in the room</button>
        <p class="step__hint" id="joinHint"></p>
      </div>
    </li>

    <li class="step" id="stepTwo">
      <h3 class="step__head"><span class="step__n">2</span> Put a card down</h3>
      <div class="step__body">
        <p class="step__note">A claim is charged immediately, so the card has to be there before you
          can make one. The payment provider holds it; this site never sees the number. Nothing is charged unless
          you stop the clock yourself.</p>
        <button class="solid-btn" id="addCard" disabled>Add a card</button>
        <p class="card__state" id="cardState">Finish step 1 first.</p>
      </div>
    </li>

    <li class="step" id="stepThree">
      <h3 class="step__head"><span class="step__n">3</span> Stop the clock, or ask to be told</h3>
      <div class="step__body">
        <p class="step__note">The button at the top takes it at whatever it says right now. If you
          cannot sit here watching, leave a number and you will get an email when it gets there —
          it is never automatic, because somebody has to decide.</p>
        <div class="alert-row">
          <label class="field field--money"><span>Email me at</span>
            <span class="field__money">
              <span class="field__dollar">$</span>
              <input id="alertAmount" type="number" min="0" step="0.01"
                     inputmode="decimal" placeholder="30.00">
            </span></label>
          <button class="solid-btn" id="saveAlert" disabled>Set alert</button>
          <button class="ghost-btn" id="clearAlert" disabled>Clear</button>
        </div>
        <p class="alert-state" id="alertState"></p>
      </div>
    </li>
  </ol>
</section>

<!-- ============================================================== the item -->
<section class="lotcard" id="shotSection" hidden>
  <h2 class="section-head"><?= cms_block('chicken-section-head-what-it-is', 'What it is') ?></h2>
  <p class="lotcard__blurb" id="dropBlurb"></p>
  <div class="shots" id="dropShots"></div>
  <div class="shot shot--clip" id="dropClip" hidden></div>
</section>

<!-- ============================================================== history -->
<section class="ledger">
  <h2 class="section-head"><?= cms_block('chicken-section-head-every-drop-so-far', 'Every drop so far') ?></h2>
  <table class="ledger__table">
    <thead><tr><th>Drop</th><th>Opened at</th><th>Went for</th><th>Who</th><th>Room</th></tr></thead>
    <tbody id="ledgerBody"></tbody>
  </table>
  <p class="ledger__empty" id="ledgerEmpty">Nothing has finished yet.</p>
</section>

<footer class="footer">
  <p><span class="footer__label" id="footer">What's going on here:</span> One item. The price starts
    high and comes down a step at a time until somebody takes it. Whoever claims it pays the price
    showing at that instant and is charged straight away; everybody else is charged nothing. The
    price is worked out from the clock, not stored anywhere, so it is the same number for everyone
    looking — and because it only ever falls, the figure you are charged can never be higher than
    the one you clicked.</p>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>

<?php if ($IS_ADMIN): ?>
<?php include __DIR__ . '/drawer.php'; ?>
<?php endif; ?>

<?php if ($IS_ADMIN && defined('ADMIN_TOKEN') && ADMIN_TOKEN !== ''): ?>
<!-- The admin token, handed to the page instead of asked for.
     THIS IS NOT A LEAK. Reaching this markup at all means admin.php already
     checked HTTP Basic against ADMIN_USER / ADMIN_PASS_HASH and let you
     through; the page is sent no-store and noindex. Anyone who can read this
     script tag could have read config.php by the same access. What it buys is
     that the operator stops pasting a 48-character string into a prompt every
     time a tab is opened — and a control people fight is a control people
     eventually weaken.
     json_encode, not bare interpolation: it escapes quotes, slashes and
     anything else that would break out of the string literal. -->
<script>window.DRP_ADMIN_TOKEN = <?= json_encode(ADMIN_TOKEN, JSON_UNESCAPED_SLASHES) ?>;</script>
<?php endif; ?>

<!-- Order matters: figures.js defines the pieces and the painters, picker.js
     and board.js both use them at load time, and app.js drives all three. -->
<script src="../shared/escape.js?v=<?= $v_esc ?>"></script>
<script src="../shared/figures.js?v=<?= $v_fig ?>"></script>
<script src="../shared/board.js?v=<?= $v_brd ?>"></script>
<script src="../shared/picker.js?v=<?= $v_pik ?>"></script>
<script src="squawk.js?v=<?= $v_sqk ?>"></script>
<?php if ($IS_ADMIN): /* the pool editor is drawer-only, so it is not
     served to the public at all */ ?>
<script src="../shared/pooledit.js?v=<?= $v_ped ?>"></script>
<?php endif; ?>
<script src="app.js?v=<?= $v_app ?>"></script>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/scripts.php'; ?>
</body>
</html>
