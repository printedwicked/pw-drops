<?php
/* Push the Wall — the buyer's page.
 *
 * index.php never emits the admin markup. admin.php defines PW_ADMIN and
 * requires this file, and admin.php is the only thing behind HTTP Basic — so
 * the drawer exists in one document on one URL, and that URL asks for a
 * password before PHP runs a line of it. Every privileged call in api.php
 * checks X-Admin-Token independently regardless.
 *
 * canvas "room" and three numbered steps that sent the reader up and down the
 * page. Now it is one column, top to bottom: the price, one join card that
 * shows exactly one state at a time, who is in, the lot, past runs. No figures
 * on the public page at all — api.php register() writes default slugs itself
 * when none are sent, so nothing server-side changed.
 */
$IS_ADMIN = defined('PW_ADMIN') && PW_ADMIN === true;

/* Not announced yet? Then the public gets a 404 and you get the page.
   The switch is an empty file named .hidden in this folder; delete it to
   open the page (includes/drops/hidden.php). */
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/drops/hidden.php';
dropHiddenPage('/drops/wall/', $IS_ADMIN);


$v_css = @filemtime(__DIR__ . '/styles.css')            ?: 0;
$v_drops = @filemtime(__DIR__ . '/../shared/drops.css')   ?: 0;   // the rules every drops app shares
$v_esc = @filemtime(__DIR__ . '/../shared/escape.js')   ?: 0;
$v_app = @filemtime(__DIR__ . '/app.js')                ?: 0;
$v_ped = @filemtime(__DIR__ . '/../shared/pooledit.js') ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Push the Wall — the more of us there are, the less it costs</title>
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

  /* ---- The price block ---------------------------------------------------
     The only thing on the page that has to be read from across the room. */
  .push { text-align: center; padding: clamp(1.5rem, 4vw, 3rem) 0 0; }
  .push__price {
    font-family: var(--mono); font-variant-numeric: tabular-nums; font-weight: 700;
    font-size: clamp(3.2rem, 14vw, 8rem); line-height: .9; letter-spacing: -.04em;
    color: var(--brass); display: block; transition: color 160ms linear;
  }
  .push__price.is-falling { color: var(--mint); }
  @media (prefers-reduced-motion: reduce) {
    .push__price { transition: none; } .push__price.is-falling { color: var(--brass); }
  }
  .push__each { font-family: var(--body); font-size: 1rem; color: var(--bone-2); margin: .3rem 0 0; }
  .push__next { font-family: var(--body); font-size: 1.05rem; color: var(--bone); margin: .9rem auto 0; max-width: 40ch; }
  .push__next b { color: var(--mint); font-weight: 500; }

  /* ---- The wall itself --------------------------------------------------
     A bar, not a number. "37 of 60" is a fact; a bar with the floor marked on
     it is the same fact in the shape of the decision — am I looking at a run
     that is going to happen or one that needs help? */
  .wallbar { margin: 1.4rem auto 0; }
  .wallbar__track {
    position: relative; height: 26px; border: 1px solid var(--line);
    background: var(--void-2); border-radius: 3px; overflow: hidden;
  }
  .wallbar__fill { height: 100%; background: var(--brass); transition: width 400ms ease; }
  .wallbar__fill.is-short { background: var(--rose); }
  /* One tick per rung, so you can see the next price drop coming up the bar. */
  .wallbar__rung {
    position: absolute; top: 0; bottom: 0; width: 2px; background: var(--bone);
    opacity: .5;
  }
  .wallbar__floor { position: absolute; top: 0; bottom: 0; width: 2px; background: var(--rose); }
  .wallbar__legend {
    display: flex; justify-content: space-between; gap: .6rem; flex-wrap: wrap; font-family: var(--mono);
    font-size: .78rem; color: var(--bone-2); margin: .4rem 0 0;
  }
  .wallbar__need { color: var(--rose); }
  .wallbar__need.is-met { color: var(--mint); }

  .ladder { list-style: none; margin: 1.2rem auto 0; padding: 0; max-width: 32rem;
            font-family: var(--mono); font-size: .86rem; }
  .ladder li { display: flex; justify-content: space-between; padding: 4px 8px;
               border-bottom: 1px solid var(--line); color: var(--bone-2); }
  .ladder li.is-reached { color: var(--bone); }
  .ladder li.is-now { color: var(--brass); border-bottom-color: var(--brass); }

  #adminClip video { max-width: 100%; border-radius: 3px; }

  /* ---- Shipping (runs with a flat ship fee) ------------------------------ */
  .push__ship { font-family: var(--mono); font-size: .86rem; color: var(--bone-2); margin: .25rem 0 0; }
  .ship { border: 1px solid var(--line); border-radius: 3px; padding: .9rem 1rem; margin: 0 0 1rem; }
  .ship__head { font-family: var(--mono); font-size: .8rem; text-transform: uppercase; letter-spacing: .08em;
                color: var(--bone-2); margin: 0 0 .6rem; }
  .ship__fee { color: var(--brass); }
  .ship__saved { white-space: pre-line; color: var(--bone); margin: 0 0 .6rem; line-height: 1.45; }
  .ship__form .field { margin-bottom: .6rem; }
</style>
</head>
<body>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/stage.html'; ?>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/nav.php'; ?>

<a class="skip" href="#joinCard">Skip to the join card</a>

<header class="masthead">
  <div class="masthead__inner">
    <p class="eyebrow">Push the Wall <span class="dot"></span> <span id="runCode">PW0000</span></p>
    <h1 class="wordmark" id="runTitle"><?= cms_block('wall-wordmark-building-the-wall', 'Building the wall…') ?></h1>
    <div class="masthead__copy">
      <h2 class="standfirst"><?= cms_block('wall-standfirst-the-more-of-us', '
        The more of us there are, the less it costs.
        <br>Everybody pays the closing price — including whoever went first.
        <br>Nobody is charged until it closes.
      ') ?></h2>
      <p class="masthead__note">Which means the person who commits on day one takes no risk and gets
        the same deal as the person who commits in the last hour — and has every reason to go and
        find the next one. <span id="modeNote"></span></p>
    </div>
  </div>
<?php if ($IS_ADMIN): ?>
  <button class="ghost-btn masthead__admin" id="openAdmin" aria-haspopup="dialog">Admin Configurations</button>
<?php endif; ?>
</header>

<main class="wallpage">

<!-- ================================================================= price -->
<section class="push" aria-live="polite">
  <p class="push__wait" id="openWait" hidden></p>
  <span class="push__price" id="unitPrice">—</span>
  <p class="push__each" id="eachLine">each</p>
  <p class="push__ship" id="shipLine" hidden></p>
  <p class="push__next" id="nextLine"></p>

  <div class="wallbar">
    <div class="wallbar__track" id="barTrack">
      <div class="wallbar__fill" id="barFill" style="width:0%"></div>
    </div>
    <p class="wallbar__legend">
      <span id="barLeft">0 committed</span>
      <span id="barNeed" class="wallbar__need"></span>
      <span id="barRight"></span>
    </p>
  </div>

  <ul class="ladder" id="ladder"></ul>
</section>

<!-- ============================================================= join card
     ONE card, three states, driven only by `me` (app.js syncJoin). Exactly one
     pane is visible at a time, so the reader never has to work out which of
     three numbered steps applies to them. -->
<section class="join" id="joinCard" aria-labelledby="joinHead">
  <h2 class="section-head" id="joinHead"><?= cms_block('wall-join-head', 'Get in') ?></h2>
  <ol class="join__progress" id="joinProgress" aria-label="Progress">
    <li data-step="1"><span class="join__n">1</span> Name</li>
    <li data-step="2"><span class="join__n">2</span> Card</li>
    <li data-step="3"><span class="join__n">3</span> How many</li>
  </ol>

  <!-- state a: not registered -->
  <div class="join__pane" id="paneJoin">
    <p class="join__lede"><?= cms_block('wall-join-lede', 'Free. Nothing is charged until the run closes.') ?></p>
    <div class="field-row">
      <label class="field"><span>Name on the wall</span>
        <input id="buyerName" maxlength="40" autocomplete="nickname" placeholder="Up to 40 characters"></label>
      <label class="field"><span>Email</span>
        <input id="buyerEmail" type="email" autocomplete="email" placeholder="you@example.com"></label>
    </div>
    <button class="solid-btn" id="joinRoom" type="button">Get on the wall</button>
    <p class="step__hint" id="joinHint"></p>
  </div>

  <!-- states b and c: registered. The card line is the ONE place on the page
       that says whether a card is on file, and it reads from `me` only. -->
  <div class="join__pane" id="paneMe" hidden>
    <p class="join__who">On the wall as <strong id="meName"></strong></p>
    <p class="card__state" id="cardState"></p>

    <!-- state b: no card -->
    <div class="join__card" id="cardBox" hidden>
      <button class="solid-btn" id="addCard" type="button">Add a card</button>
      <p class="step__hint">The payment provider holds it; this site never sees the number. Charged once, at the end, at the closing price.</p>
    </div>

    <!-- state c: card on file — where it ships (runs that ship), the number, then the link -->
    <div class="commit" id="commitBox" hidden>
      <div class="ship" id="shipBox" hidden>
        <p class="ship__head">Ships to <span class="ship__fee" id="shipFee"></span></p>
        <p class="ship__saved" id="shipSaved" hidden></p>
        <div class="ship__form" id="shipForm">
          <label class="field"><span>Name</span>
            <input id="shipName" maxlength="80" autocomplete="shipping name"></label>
          <label class="field"><span>Street</span>
            <input id="shipLine1" maxlength="120" autocomplete="shipping address-line1"></label>
          <label class="field"><span>Apt / suite (optional)</span>
            <input id="shipLine2" maxlength="120" autocomplete="shipping address-line2"></label>
          <div class="field-row">
            <label class="field"><span>City</span>
              <input id="shipCity" maxlength="60" autocomplete="shipping address-level2"></label>
            <label class="field field--qty"><span>State</span>
              <input id="shipState" maxlength="2" autocomplete="shipping address-level1" placeholder="TX"></label>
            <label class="field field--qty"><span>ZIP</span>
              <input id="shipPostal" maxlength="10" inputmode="numeric" autocomplete="shipping postal-code"></label>
          </div>
          <button class="solid-btn" id="shipSave" type="button">Save address</button>
          <p class="step__hint">US addresses only. Only you and the shop see this.</p>
        </div>
        <button class="ghost-btn ghost-btn--small" id="shipEdit" type="button" hidden>Change address</button>
      </div>
      <div class="commit__row">
        <label class="field field--qty"><span>How many</span>
          <input id="qty" type="number" min="0" step="1" value="1" inputmode="numeric"></label>
        <button class="commit__btn" id="commitBtn" type="button" disabled>I'm in</button>
      </div>
      <p class="commit__note" id="commitNote"></p>

      <div class="recruit" id="recruitBox" hidden>
        <p class="recruit__head"><?= cms_block('wall-recruit-head-your-link', 'Your link') ?></p>
        <div class="recruit__row">
          <span class="recruit__link" id="shareLink"></span>
          <button class="ghost-btn" id="copyShare" type="button">Copy</button>
        </div>
        <p class="recruit__note" id="recruitNote"></p>
      </div>
      <button class="ghost-btn ghost-btn--small join__swap" id="swapCard" type="button">Use a different card</button>
    </div>
  </div>
</section>

<!-- ============================================================== who's in
     A plain list. Name, how many, who they brought, in or out. Card status
     is private to each buyer and is deliberately NOT here. -->
<section class="whosin" id="floor" aria-labelledby="whosinHead">
  <h2 class="section-head" id="whosinHead"><?= cms_block('wall-section-head-whos-in', "Who's in") ?> <span class="count" id="headCount"></span></h2>
  <table class="ledger__table whosin__table">
    <thead><tr><th>Name</th><th class="num">How many</th><th class="num">Brought in</th><th></th></tr></thead>
    <tbody id="wallBody"></tbody>
  </table>
  <p class="floor__text" id="roomText">Nobody here yet.</p>
</section>

<section class="lotcard" id="shotSection" hidden>
  <h2 class="section-head"><?= cms_block('wall-section-head-what-it-is', 'What it is') ?></h2>
  <p class="lotcard__blurb" id="runBlurb"></p>
  <div class="shots" id="runShots"></div>
  <div class="shot shot--clip" id="runClip" hidden></div>
</section>

<section class="ledger">
  <h2 class="section-head"><?= cms_block('wall-section-head-every-run-so-far', 'Every run so far') ?></h2>
  <table class="ledger__table">
    <thead><tr><th>Run</th><th>Units</th><th>Opened at</th><th>Closed at</th><th>On the wall</th></tr></thead>
    <tbody id="ledgerBody"></tbody>
  </table>
  <p class="ledger__empty" id="ledgerEmpty">Nothing has finished yet.</p>
</section>

</main>

<footer class="footer">
  <p><span class="footer__label" id="footer">What's going on here:</span> One run of one thing. The
    more units are committed, the lower the unit price for everybody — and everybody means everybody,
    including whoever committed first when it was still expensive. Nothing is charged until the run
    closes, and if it finishes below the number it needs, it does not happen and nobody is charged at
    all. You can change your number or back out entirely, right up to the close. There is no referral
    discount and there never will be: a private discount for whoever recruits would break the one
    promise this makes, which is that everybody pays the same.</p>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>

<?php if ($IS_ADMIN): ?>
<?php include __DIR__ . '/drawer.php'; ?>
<?php endif; ?>

<?php if ($IS_ADMIN && defined('ADMIN_TOKEN') && ADMIN_TOKEN !== ''): ?>
<script>window.PSH_ADMIN_TOKEN = <?= json_encode(ADMIN_TOKEN, JSON_UNESCAPED_SLASHES) ?>;</script>
<?php endif; ?>

<script src="../shared/escape.js?v=<?= $v_esc ?>"></script>
<?php if ($IS_ADMIN): /* the pool editor is drawer-only, so it is not
     served to the public at all. The figure scripts (figures.js, board.js,
     picker.js) are gone from this page entirely — see the note at the top. */ ?>
<script src="../shared/pooledit.js?v=<?= $v_ped ?>"></script>
<?php endif; ?>
<script src="app.js?v=<?= $v_app ?>"></script>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/scripts.php'; ?>
</body>
</html>
