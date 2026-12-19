<?php
/* Auction — the bidder's page.
 *
 * Cache-busting: these filenames never change and /assets/ is cached for 7
 * days, so without the mtime stamp an edited file would not reach anyone who
 * had already visited. __DIR__ is this page's own folder, so the paths stay
 * correct wherever the page moves.
 */

/* ---- Who is allowed to see the drawer ------------------------------------
   index.php is the bidder's page and never emits the admin markup. admin.php
   defines AU_ADMIN and requires this file, and admin.php is the only thing
   behind HTTP Basic auth — so the drawer exists in exactly one document, on
   exactly one URL, and that URL asks for a password before PHP runs a line of
   it.

   This is the outer layer only. Every privileged call in api.php still checks
   X-Admin-Token against ADMIN_TOKEN independently, so hiding the UI is not
   what stops a stranger from opening a lot — it is what stops them from
   seeing that the control exists. */
$IS_ADMIN = defined('AU_ADMIN') && AU_ADMIN === true;

$v_css = @filemtime(__DIR__ . '/styles.css')  ?: 0;
$v_drops = @filemtime(__DIR__ . '/../shared/drops.css') ?: 0;   // the rules every drops app shares
/* figures.js and board.js live in /drops/shared/ — one copy for every app
   under /drops/, so a new piece appears everywhere at once. The cache-buster
   still comes from the file's own mtime, just at its shared path. */
$v_esc = @filemtime(__DIR__ . '/../shared/escape.js')   ?: 0;
$v_fig = @filemtime(__DIR__ . '/../shared/figures.js') ?: 0;
$v_brd = @filemtime(__DIR__ . '/../shared/board.js')   ?: 0;
$v_app = @filemtime(__DIR__ . '/app.js')      ?: 0;
$v_ped = @filemtime(__DIR__ . '/../shared/pooledit.js') ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Auction — one lot, one room, hammer falls when it falls</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Big+Shoulders+Display:wght@500;700;800&family=Space+Grotesk:wght@400;500;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
<!-- Shared favicon, fonts and the chrome stylesheet. Before styles.css so
     this page's own rules win any tie. /assets/pw/stage.css only declares
     :root custom properties and .pw-* classes, so it cannot disturb the
     auction room's palette. -->
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/head.php'; ?>

<!-- The rules every drops app shares, then this page's own; then the two
     light companions in the same order, so every dark rule still comes
     before every light one. -->
<link rel="stylesheet" href="/drops/shared/drops.css?v=<?= $v_drops ?>">
<link rel="stylesheet" href="styles.css?v=<?= $v_css ?>">
<?php pw_light_css('/drops/shared/drops.light.css'); ?>
<?php pw_light_css('/drops/' . basename(__DIR__) . '/styles.light.css'); ?>

<style>
  /* ---- Site chrome on an app page --------------------------------------
     Both chrome bands are position:fixed, so they are out of flow and
     would sit on top of the masthead. Pad the body by exactly their
     combined height. --pw-chrome-h comes from stage.css, so if either
     band's height ever changes this follows it. */
  body { padding-top: var(--pw-chrome-h); }

  /* ---- The stage, in the margins ---------------------------------------
     This page used to take the utility strip and nothing else, on the
     reasoning that the board is its own background and layering the site's
     skull-and-dust behind it would read as two designs fighting. That was
     right when the board filled the window. It stops being right on a wide
     monitor, where the board is 1400 px and everything either side of it is
     an expanse of flat black doing nothing.

     So: the stage goes behind the whole page, and the page paints its own
     black back over the parts that need to be legible. Full-bleed bands
     (masthead, meter, footer) stay solid edge to edge — they are bands, and
     a band with holes in it is not a band. The middle column paints a panel
     that fades out sideways, so the board dissolves into the stage instead
     of ending at a line.

     Note that .pw-on-stage is deliberately NOT on <body>: it carries
     `background: var(--pw-void) !important`, which would paint the black
     straight back over everything below. Only the markup is borrowed. */

  /* The stage is position:fixed at z-index:-1. A background on <body> is
     propagated to the root canvas and painted BEHIND that, so the stage
     would cover it — which is why this is `transparent` and not a colour,
     and why every black below belongs to an element. */
  body { background: transparent; }

  /* With <body> transparent and nothing on <html> either, the root canvas
     falls back to the UA's white — and it shows anywhere the stage does not
     reach: a page shorter than the window, and the overscroll gutter at the
     top and bottom of a rubber-banding scroll. Painting the board's black
     on <html> costs nothing (the stage covers it everywhere that matters)
     and removes the whole class of it. */
  html { background: var(--void); }

  /* The two brass glows the board used to wash over its black. They were
     one page-scale pair on <body>; split across three bands they would
     restart in each one and the seams would show, so they are anchored to
     the viewport instead and read as one wash across all of them. Safari on
     iOS ignores fixed attachment — there it falls back to per-band, which
     is what splitting them would have given anyway. */
  .masthead,
  .meter,
  .footer {
    background:
      radial-gradient(1200px 600px at 78% -10%, rgba(201, 162, 75, .13), transparent 62%),
      radial-gradient(900px 500px at 5% 105%, rgba(201, 162, 75, .06), transparent 60%),
      var(--void);
    background-attachment: fixed, fixed, fixed;
  }

  /* The middle. --sb-fade is a quarter of whatever margin the window
     actually has, capped at 150 px: nothing at 1400 px where there is no
     margin to reveal, growing as the window widens, and never more than a
     quarter so at least half the margin is left fully clear. The panel is
     then widened by exactly that much on each side and the extra becomes
     padding — so the fade happens over padding and never under a word.

     100vw rather than 100%: this same value is used as a gradient stop
     below, where a percentage would resolve against the gradient line
     instead of the containing block and the two would silently disagree. */
  .layout {
    --sb-fade: clamp(0px, calc((100vw - var(--col-max)) / 4), 150px);
    max-width: calc(var(--col-max) + 2 * var(--sb-fade));
    padding-left: calc(var(--gap) + var(--sb-fade));
    padding-right: calc(var(--gap) + var(--sb-fade));
    position: relative;
    z-index: 0;
  }

  /* The panel itself, behind the content and in front of the stage. A mask
     rather than a gradient background, because the board's black is a flat
     colour and masking it is one declaration where fading a colour into
     transparency means restating that colour in every stop. Browsers
     without mask support get a hard edge at the panel's boundary, which is
     the old behaviour plus margins — not a broken page. */
  .layout::before {
    content: "";
    position: absolute;
    inset: 0;
    z-index: -1;
    background: var(--void);
    -webkit-mask-image: linear-gradient(to right,
      transparent 0, #000 var(--sb-fade),
      #000 calc(100% - var(--sb-fade)), transparent 100%);
            mask-image: linear-gradient(to right,
      transparent 0, #000 var(--sb-fade),
      #000 calc(100% - var(--sb-fade)), transparent 100%);
  }

  /* The skip link lands at top:8px when focused, which is underneath the
     strip. Drop it clear so keyboard users can actually see it. */
  .skip:focus { top: calc(var(--pw-chrome-h) + 8px); }

  /* ---- The lot clip ----------------------------------------------------
     Deliberately HERE and not in styles.css. The clip and styles.css ship
     together, but files go up one at a time, and a new index.php against a
     stale styles.css would otherwise render an unstyled video at whatever
     intrinsic size the file happens to have — which on a phone-shot clip is
     wider than the page. Self-contained, so the order cannot matter.

     .lotcard__shots is a grid of minmax(9rem,1fr) columns; 1/-1 puts the
     clip across the whole row, above the photographs.

     object-fit is CONTAIN, not the cover the photographs use. Cropping a
     still to fill a tile is a design choice; cropping a video is cutting
     off what somebody pointed a camera at. Black behind it rather than the
     card colour, because that is what letterboxing is supposed to look
     like. */
  .shot--clip { grid-column: 1 / -1; }
  .shot--clip video {
    display: block; width: 100%; height: auto;
    aspect-ratio: 16 / 9; object-fit: contain; background: #000;
  }
  #adminClip video {
    display: block; width: 100%; height: auto;
    aspect-ratio: 16 / 9; object-fit: contain; background: #000;
  }
  #adminClip { position: relative; }
  /* ---- Ready-made character tiles --------------------------------------
     Here rather than in styles.css so the row cannot arrive before its
     styling does -- files go up one at a time, and an unstyled row of
     thirteen full-height figures is a mess. The tile is taller than the
     part tiles because it shows a whole figure. */
  .opt--preset { margin-bottom: 2px; }
  .opt--preset .opt__row { gap: 7px; }
  .opt__note {
    margin: 0 0 8px; font-family: var(--mono); font-size: .62rem;
    letter-spacing: .08em; text-transform: uppercase;
    color: rgba(242,237,225,.45);
  }
  .item-btn--preset canvas { width: 30px; height: 44px; }
  .item-btn--preset { padding: 6px 8px; }
</style>
</head>
<body>

<!-- The stage: skull loop, drifting dust, tilt parallax. First element in
     <body> so everything after it renders above. Shared with the index and
     every other page that takes it. -->
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/stage.html'; ?>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/nav.php'; ?>

<a class="skip" href="#floor">Skip to the room</a>

<header class="masthead">
  <div class="masthead__inner">
    <p class="eyebrow">Auction <span class="dot"></span> <span id="lotCode">LOT 0000</span></p>
    <h1 class="wordmark" id="lotTitle"><?= cms_block('auction-wordmark-opening-the-room', 'Opening the room…') ?></h1>
    <nav class="lotswitch" id="lotSwitch" aria-label="Other lots" hidden></nav>

    <div class="masthead__copy">
      <h2 class="standfirst"><?= cms_block('auction-standfirst-one-lot-one-room', '
        One lot, one room.
        <br>Build a bidder.
        <br>Put a card down and fight for it.
      ') ?></h2>
      <p class="masthead__note">Everyone bidding stands on the floor with their name under them, and
        whoever is winning stands on the podium with the price over their head. Your card is held by
        the payment provider, never here, and it is only charged if you win — which is the whole reason a bid on
        this board is worth something. <span id="modeNote"></span></p>
    </div>
  </div>
<?php if ($IS_ADMIN): ?>
  <button class="ghost-btn masthead__admin" id="openAdmin" aria-haspopup="dialog">Admin Configurations</button>
<?php endif; ?>
</header>

<!-- ---------------------------------------------------------------- meter --
     The four numbers that decide whether you bid: what it is at, how long is
     left, how many are in, and whether the reserve has been cleared. -->
<!-- ------------------------------------------------------- unpaid notice --
     Shown to ONE person: the winner of a lot whose card did not go through.
     It sits above the meter because it is the only thing on the page that
     asks them to do something, and role="alert" so a screen reader announces
     it rather than leaving it to be discovered. The href is a payment
     link handed out only through the token-gated me endpoint, which
     is why this element is filled in by JS and never rendered server-side
     into the public HTML. -->
<section class="owed" id="owedBox" role="alert" hidden>
  <p class="owed__head" id="owedHead">Your card did not go through.</p>
  <p class="owed__why" id="owedWhy"></p>
  <a class="solid-btn owed__btn" id="owedLink" href="#" rel="noopener">Pay now</a>
</section>

<!-- "You're in the room, but you can't bid". Shown to ONE person:
     a bidder who has joined this live lot and has no card on file (app.js
     renderCardless, from the token-gated me endpoint). Without it a bidder with
     no card is told only by one line under step 2. It stays until a card lands. The button runs the same
     addCard() as step 2's; there is one card flow. Brass, not rose: rose is
     the unpaid winner's alarm and nothing else. -->
<section class="cardless" id="cardlessBox" role="status" aria-labelledby="cardlessHead" hidden>
  <p class="cardless__head" id="cardlessHead">You're in the room, but you can't bid until a card is on file.</p>
  <p class="cardless__why">The payment provider holds the card and nothing is charged unless you win. It takes about a minute.</p>
  <button class="solid-btn cardless__btn" type="button" id="cardlessAdd">Add a card</button>
  <p class="cardless__state" id="cardlessState" aria-live="polite"></p>
</section>

<!-- The winner's shipping address. Drawn only for the bidder who
     WON the lot on screen — me.won comes from the token-gated me endpoint — so
     nobody else ever sees this, and it is never part of the public state. -->
<section class="shipbox" id="shipBox" hidden aria-labelledby="shipHead">
  <p class="shipbox__head" id="shipHead">You won. Where should it go?</p>
  <p class="shipbox__why" id="shipWhy">Your shipping address, so the lot can be packed and sent. Only you can see this.</p>
  <form class="shipbox__form" id="shipForm" autocomplete="on">
    <label class="field shipbox__wide"><span>Name</span><input name="name" autocomplete="shipping name" required maxlength="120"></label>
    <label class="field shipbox__wide"><span>Street address</span><input name="line1" autocomplete="shipping address-line1" required maxlength="160"></label>
    <label class="field shipbox__wide"><span>Apt, suite <small>optional</small></span><input name="line2" autocomplete="shipping address-line2" maxlength="160"></label>
    <label class="field"><span>City</span><input name="city" autocomplete="shipping address-level2" required maxlength="100"></label>
    <label class="field"><span>State</span><input name="region" autocomplete="shipping address-level1" maxlength="100"></label>
    <label class="field"><span>ZIP</span><input name="postal" autocomplete="shipping postal-code" required maxlength="12"></label>
    <label class="field"><span>Country</span>
      <select name="country" autocomplete="shipping country">
        <option value="US" selected>United States</option><option value="CA">Canada</option>
        <option value="GB">United Kingdom</option><option value="AU">Australia</option><option value="DE">Germany</option>
      </select></label>
    <label class="field"><span>Phone <small>optional, for the courier</small></span><input name="phone" type="tel" autocomplete="shipping tel" maxlength="40"></label>
    <label class="field shipbox__wide"><span>Note <small>optional</small></span><input name="note" maxlength="500" placeholder="Gate code, leave with neighbour…"></label>
    <div class="shipbox__go"><button class="solid-btn" type="submit" id="shipSave">Save my address</button>
      <span class="shipbox__done" id="shipDone" hidden></span></div>
  </form>
</section>

<section class="meter" aria-label="Where the bidding stands">
  <div class="meter__figures">
    <p><strong id="priceTag">—</strong><span> standing bid</span></p>
    <p><strong id="clock">--:--</strong><span id="clockLabel"> left</span></p>
    <p><strong id="bidCount">0</strong><span> bids from <span id="headCount">0</span> bidders</span></p>
  </div>
  <div class="meter__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="100" id="clockBar">
    <div class="meter__fill" id="clockFill"></div>
  </div>
  <p class="meter__status" id="meterStatus">Loading…</p>
</section>

<main class="layout">

  <!-- ------------------------------------------------------------- the lot -->
  <div class="lightbox" id="lightbox" role="dialog" aria-modal="true" aria-label="Lot, full size" hidden>
    <button type="button" class="lightbox__close" id="lightboxClose" aria-label="Close">&times;</button>
    <button type="button" class="lightbox__nav lightbox__nav--prev" id="lightboxPrev" aria-label="Previous">&lsaquo;</button>
    <figure class="lightbox__fig" id="lightboxFig">
      <img class="lightbox__img" id="lightboxImg" alt="" hidden>
      <video class="lightbox__vid" id="lightboxVid" controls playsinline preload="metadata" hidden></video>
    </figure>
    <button type="button" class="lightbox__nav lightbox__nav--next" id="lightboxNext" aria-label="Next">&rsaquo;</button>
    <p class="lightbox__count" id="lightboxCount"></p>
  </div>

  <section class="lotcard" aria-labelledby="lotHead">
    <h2 class="section-head" id="lotHead"><?= cms_block('auction-section-head-the-lot', 'The lot') ?></h2>
    <div class="lotcard__body">
      <div class="lotcard__shots" id="lotShots">
        <!-- preload="metadata": the header only, so a phone learns the
             duration and can draw the scrub bar without pulling the whole
             clip down for every visitor who never presses play. The poster
             is the first photograph, set by app.js. playsinline stops iOS
             taking the video fullscreen the moment it starts. -->
        <figure class="shot shot--clip" id="lotClip" hidden>
          <video id="lotVideo" controls playsinline preload="metadata"></video>
          <figcaption id="lotClipCap">Lot video</figcaption>
        </figure>
        <p class="lotcard__noshot" id="lotNoShot">No photographs posted for this lot yet.</p>
      </div>
      <div class="lotcard__text">
        <p class="lotcard__blurb" id="lotBlurb">—</p>
        <dl class="terms" id="terms">
          <div><dt><?= cms_block('auction-dt-opening-bid', 'Opening bid') ?></dt><dd id="tOpen">—</dd></div>
          <div><dt><?= cms_block('auction-dt-increment', 'Increment') ?></dt><dd id="tInc">—</dd></div>
          <div><dt><?= cms_block('auction-dt-bidding', 'Bidding') ?></dt><dd id="tEngine">—</dd></div>
          <div><dt><?= cms_block('auction-dt-reserve', 'Reserve') ?></dt><dd id="tReserve">—</dd></div>
          <div><dt><?= cms_block('auction-dt-soft-close', 'Soft close') ?></dt><dd id="tSnipe">—</dd></div>
          <div><dt><?= cms_block('auction-dt-closes', 'Closes') ?></dt><dd id="tEnds">—</dd></div>
        </dl>
      </div>
    </div>
  </section>

  <!-- ----------------------------------------------------------- the room --
       The canvas is decorative in the accessibility sense — everything it
       shows is also in #roomText below it, which is the live region a screen
       reader actually follows. Keep the two saying the same thing. -->
  <section class="floor" id="floor" aria-labelledby="floorHead">
    <div class="floor__top">
      <h2 class="section-head" id="floorHead"><?= cms_block('auction-section-head-the-room', 'The room') ?></h2>
      <p class="floor__ext" id="extNote" hidden></p>
    </div>
    <div class="floor__stage">
      <canvas id="board" width="1000" height="340" aria-hidden="true"></canvas>
    </div>
    <p class="floor__text" id="roomText" role="status" aria-live="polite">Nobody is bidding yet.</p>
  </section>

  <!-- ---------------------------------------------------------- the steps --
       Three, and they are strictly ordered: you cannot bid without a card and
       you cannot have a card without a name to attach it to. -->
  <section class="claim" aria-labelledby="joinHead">
    <h2 class="section-head" id="joinHead"><?= cms_block('auction-section-head-get-into-the-room', 'Get into the room') ?></h2>
    <ol class="steps">

      <li class="step is-active" id="stepOne">
        <span class="step__n">1</span>
        <div class="step__body">
          <h3>Build your bidder</h3>
          <div class="builder">
            <div class="builder__stage">
              <canvas id="preview" width="72" height="96" aria-label="Your figure on the floor"></canvas>
              <button class="ghost-btn ghost-btn--small" id="randomise">Surprise me</button>
            </div>
            <div class="builder__controls">
              <!-- Ready-made characters. Sets all four rows below at once; every
                   row stays free afterwards, so picking one and then changing
                   the hat is a normal thing to do. Nothing extra is stored --
                   a preset is just the four slugs the rows already hold. -->
              <fieldset class="opt opt--preset">
                <legend>Ready-made</legend>
                <p class="opt__note">Pick a character to fill everything in, then change anything you like.</p>
                <div class="opt__row opt__row--items" id="presetRow" role="radiogroup" aria-label="Ready-made characters"></div>
              </fieldset>
              <fieldset class="opt">
                <legend>Head</legend>
                <div class="opt__row opt__row--items" id="headRow" role="radiogroup" aria-label="Head"></div>
              </fieldset>
              <fieldset class="opt">
                <legend>Build</legend>
                <div class="opt__row opt__row--items" id="buildRow" role="radiogroup" aria-label="Build"></div>
              </fieldset>
              <fieldset class="opt">
                <!-- "Shoes" at first. The slot still stores shoe_slug and
                     still holds the six shoe brands, but it now also carries
                     entries that restyle the leg itself or replace both legs
                     with a tail, so the heading has to say so. -->
                <legend>Legs &amp; feet</legend>
                <div class="opt__row opt__row--items" id="shoeRow" role="radiogroup" aria-label="Legs and feet"></div>
                <p class="opt__tagline" id="shoeTagline"></p>
              </fieldset>
              <fieldset class="opt">
                <legend>Wielding</legend>
                <div class="opt__row opt__row--items" id="itemRow" role="radiogroup" aria-label="Item"></div>
              </fieldset>
            </div>
          </div>
          <div class="claim__row">
            <label class="field"><span>Name on the board</span>
              <input type="text" id="bidderName" maxlength="24" placeholder="e.g. Dana R." autocomplete="name">
            </label>
            <label class="field"><span>Email</span>
              <input type="email" id="bidderEmail" placeholder="dana@example.com" autocomplete="email">
            </label>
          </div>
          <button class="solid-btn" id="joinRoom">Take my place on the floor</button>
          <p class="claim__hint" id="joinHint"></p>
          <p class="claim__shut" id="closedNote" hidden></p>
        </div>
      </li>

      <li class="step" id="stepTwo">
        <span class="step__n">2</span>
        <div class="step__body">
          <h3>Put a card down</h3>
          <p class="step__note">
            Bidding here is binding, so the card comes first. The payment provider holds it — this site never sees
            the number and stores nothing but the brand and the last four digits. <strong>Nothing is
            charged unless you win.</strong> Lose, and there is nothing to refund because nothing
            moved.
          </p>
          <button class="solid-btn" id="addCard" disabled>Add a card</button>
          <p class="card__state" id="cardState">Finish step 1 first.</p>
        </div>
      </li>

      <li class="step" id="stepThree">
        <span class="step__n">3</span>
        <div class="step__body">
          <h3 id="bidHead">Bid</h3>
          <p class="step__note" id="bidExplain"></p>

          <div class="bidbox">
            <label class="field field--money"><span id="bidLabel">Your bid</span>
              <span class="field__money">
                <span class="field__dollar">$</span>
                <input type="number" id="bidAmount" min="0" step="0.01" inputmode="decimal" placeholder="0.00">
              </span>
            </label>
            <div class="bidbox__quick" id="quickRow" role="group" aria-label="Quick amounts"></div>
            <button class="solid-btn solid-btn--big" id="placeBid" disabled>Place bid</button>
          </div>

          <p class="bidbox__min" id="minLine">—</p>
          <p class="bidbox__mine" id="myMaxLine" hidden></p>

          <div class="bin" id="binBox" hidden>
            <div class="bin__text">
              <p class="bin__eyebrow">Skip the argument</p>
              <p class="bin__price" id="binPrice">Buy it now</p>
              <p class="bin__note" id="binNote"></p>
            </div>
            <button class="ghost-btn" id="buyNow">Take it now</button>
          </div>
        </div>
      </li>
    </ol>
  </section>

  <!-- ---------------------------------------------------------- the ticker -->
  <section class="ticker" aria-labelledby="tickerHead">
    <h2 class="section-head" id="tickerHead"><?= cms_block('auction-section-head-every-bid', 'Every bid') ?></h2>
    <ol class="ticker__list" id="tickerList"></ol>
    <p class="ticker__empty" id="tickerEmpty">No bids yet. Somebody has to go first.</p>
  </section>

  <!-- ------------------------------------------------------------- roster -->
  <section class="roster" aria-labelledby="rosterHead">
    <h2 class="section-head" id="rosterHead"><?= cms_block('auction-section-head-in-the-room', 'In the room') ?></h2>
    <ul class="roster__list" id="rosterList"></ul>
    <p class="roster__empty" id="rosterEmpty">Nobody yet.</p>
  </section>

  <!-- -------------------------------------------------------- past lots --->
  <section class="ledger" aria-labelledby="ledgerHead">
    <h2 class="section-head" id="ledgerHead"><?= cms_block('auction-section-head-past-lots', 'Past lots') ?></h2>
    <table class="ledger__table">
      <thead><tr><th>Lot</th><th>Closed</th><th>Hammer</th><th>Winner</th><th>Bids</th></tr></thead>
      <tbody id="ledgerBody"></tbody>
    </table>
    <p class="ledger__empty" id="ledgerEmpty">Nothing has gone under the hammer yet.</p>
  </section>

</main>

<footer class="footer" id="footer">
  <p class="footer__label"><?= cms_block('auction-footer-label-how-this-is-run', 'How this is run') ?></p>
  <p class="footer__terms"><?= cms_block('auction-footer-terms-every-bid-is-logged', '
    Every bid is logged with the second it landed and shown above under the bidder\'s own name — the
    board is the record, and it is public while it is happening rather than after. A bid cannot be
    retracted. The high bidder at the hammer is charged the standing price on the card they
    registered, automatically. If the lot has a reserve and the bidding does not reach it, the lot
    does not sell and nobody is charged.
  ') ?></p>
  <p class="footer__terms" id="snipeFoot"></p>
  <!-- The one line worth a colour. Everything above is terms; this is the part
       people get wrong and then feel cheated by. -->
  <p class="footer__call"><?= cms_block('auction-footer-call-bidding-here-is-binding', 'Bidding here is binding. Your card is charged automatically if you win.') ?></p>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>
<?php if ($IS_ADMIN): ?>
<!-- ============================================================== DRAWER ===
     Emitted ONLY by admin.php, which sits behind HTTP Basic auth. index.php
     never renders a byte of this, so on the public page every getElementById
     below returns null and app.js's ADMIN_UI flag keeps that code from
     running. Hiding the UI is not the security boundary — api.php checking
     X-Admin-Token on every privileged call is. This is the second lock.
-->
<div class="drawer" id="drawer" hidden>
  <div class="drawer__panel" role="dialog" aria-modal="true" aria-labelledby="drawerHead">
    <div class="drawer__top">
      <h2 id="drawerHead">Run the auction</h2>
      <button class="ghost-btn ghost-btn--small" id="closeAdmin">Close</button>
    </div>

    <div class="drawer__blocks">


      <!-- ---------------------------------------------------- pre-flight -->
      <details class="drawer__block" open>
        <summary>Pre-flight</summary>
        <p class="drawer__note">Everything that has to be true before a card is charged. Run it
          after any change to config.php, and again the first time you switch to a live key.</p>
        <button class="ghost-btn ghost-btn--small" id="runChecks">Run pre-flight checks</button>
        <ul class="preflight" id="checkList"></ul>
      </details>

      <!-- ------------------------------------------------------ the lot ---->
      <details class="drawer__block" open>
        <summary>The live lot</summary>
        <p class="drawer__note" id="adminLotLine">No lot open.</p>

        <label class="field"><span>Title</span>
          <input type="text" id="aTitle" maxlength="120" placeholder="What is going under the hammer">
        </label>
        <label class="field"><span>Description</span>
          <textarea id="aBlurb" maxlength="1200" rows="4" placeholder="What the lot is — materials, size, condition, what makes it worth bidding on."></textarea>
        </label>

        <div class="grid2">
          <label class="field"><span>Opening bid ($)</span>
            <input type="number" id="aOpen" min="0" step="0.01" placeholder="0.00">
          </label>
          <label class="field"><span>Increment ($)</span>
            <input type="number" id="aInc" min="0.01" step="0.01" placeholder="1.00">
          </label>
        </div>
        <p class="drawer__note drawer__note--tight">The opening bid is the least a first bid may be.
          It cannot change once someone has bid — it would rewrite what their bid meant.</p>

        <label class="field"><span>Reserve ($) — blank for none</span>
          <input type="number" id="aReserve" min="0" step="0.01" placeholder="none">
        </label>
        <p class="drawer__note drawer__note--tight">The least it may SELL for. Bidders are told a
          reserve exists and whether it has been met, never the figure — tell them the number and it
          is just a higher opening bid. Below it, the lot does not sell and nobody is charged. You
          can lower it mid-auction; you cannot raise it once bids are in.</p>

        <div class="grid2">
          <label class="field"><span>Buy it now ($) — blank = not offered</span>
            <input type="number" id="aBin" min="0" step="0.01" placeholder="not offered">
          </label>
          <label class="field"><span>Buy it now stays</span>
            <select id="aBinMode">
              <option value="until_first_bid">Until the first bid (usual)</option>
              <option value="always">All the way to the hammer</option>
            </select>
          </label>
        </div>
        <label class="check-row">
          <input type="checkbox" id="aBinVisible" checked>
          <span>Show the buy-it-now price on the page</span>
        </label>
        <p class="drawer__note drawer__note--tight"><strong>To turn buy it now off completely, leave
          the price box empty.</strong> Empty means the whole panel is absent from the page — no
          button, no mention of it, nothing for a bidder to press. That is the switch.</p>
        <p class="drawer__note drawer__note--tight">The tick box above is a different, smaller thing:
          it only decides whether the NUMBER is printed. Unticked, the button is still there and still
          works, the price just stays hidden until someone presses it — a real tactic, and also a fast
          way to annoy people. Either way, taking it ends the lot on the spot and charges that
          bidder.</p>

        <label class="check-row">
          <input type="checkbox" id="aSnipe" checked>
          <span><strong>Anti-snipe (soft close)</strong> — a late bid pushes the end back</span>
        </label>
        <div class="grid2">
          <label class="field"><span>Window (seconds)</span>
            <input type="number" id="aSnipeWindow" min="10" max="3600" step="10" value="120">
          </label>
          <label class="field"><span>Extend by (seconds)</span>
            <input type="number" id="aSnipeExtend" min="10" max="3600" step="10" value="120">
          </label>
        </div>
        <p class="drawer__note drawer__note--tight">On: a bid inside the window moves the close to
          now plus the extension, every time, so nothing can win by arriving too late to answer.
          Off is a hard close — the clock is the clock, and the fastest finger takes it. Both are
          legitimate; off just means the last ten seconds are a reflex test rather than an auction.</p>

        <label class="field"><span>Bidding style</span>
          <select id="aEngine">
            <option value="proxy">Proxy — bidders set a maximum</option>
            <option value="plain">Plain — what you type is what you bid</option>
          </select>
        </label>

        <label class="field"><span>Move the close by (minutes) — one-off, + or −</span>
          <input type="number" id="aExtend" step="5" placeholder="0">
        </label>
        <p class="drawer__note drawer__note--tight">Nothing to do with soft close above, despite
          sitting near it. Soft close is AUTOMATIC and reacts to bids; this is YOU, by hand, once.
          Use it when something outside the auction changes — you said Sunday and meant Monday, the
          post is shut, you want to run it through the weekend. It shifts the existing end time, so
          +60 means an hour later than whenever it currently closes; a negative number brings it in.
          It applies on Save and then the box clears itself.</p>
        <p class="drawer__note drawer__note--tight">One interaction worth knowing. Soft close sets
          the end to <em>now plus the extension</em>, not "a bit later" — so if you use this box to
          pull the close to inside the soft-close window, the next bid will throw your change away
          and push the end back out. Shortening and soft close fight; lengthening does not.</p>

        <button class="solid-btn" id="saveLot">Save these settings</button>
        <p class="stickup__status" id="lotStatus" hidden></p>
      </details>

      <!-- --------------------------------------------------- photographs -->
      <details class="drawer__block">
        <summary>Lot photographs</summary>
        <p class="drawer__note">Up to six. PNG, JPG, WebP or GIF, 5 MB each. The filename becomes the
          caption, so <code>02-back-of-the-frame.jpg</code> shows as “Back Of The Frame”.</p>
        <input type="file" id="photoInput" accept="image/png,image/jpeg,image/webp,image/gif" multiple>
        <button class="ghost-btn ghost-btn--small" id="photoUpload">Upload</button>
        <div class="shots" id="adminShots"></div>
        <p class="stickup__status" id="photoStatus" hidden></p>
      </details>

      <!-- ---------------------------------------------------------- clip -->
      <details class="drawer__block">
        <summary>Lot video</summary>
        <p class="drawer__note">One MP4 per lot. Uploading again replaces it. The poster frame is
          taken from the first photograph, so upload at least one photo as well or the player
          opens on black. <span id="lotVideoHint">Reading the server limit…</span></p>
        <input type="file" id="lotVideoInput" accept="video/mp4,video/quicktime">
        <button class="ghost-btn ghost-btn--small" id="lotVideoUpload">Upload</button>
        <div class="shots" id="adminClip"></div>
        <p class="stickup__status" id="lotVideoStatus" hidden></p>
      </details>

      <!-- ------------------------------------------------------- bidders -->
      <details class="drawer__block">
        <summary>Bidders</summary>
        <p class="drawer__note">Their maximums are here and nowhere else. Barring somebody stops
          them bidding again; it deliberately does NOT unwind bids they have already made — if a
          barred bidder is leading, close the lot and settle with the underbidder by hand, or cancel.
          That is a decision, not a side effect of ticking a box.</p>
        <table class="ledger__table ledger__table--tight">
          <thead><tr><th>Bidder</th><th>Card</th><th>Bids</th><th>Max</th><th></th></tr></thead>
          <tbody id="adminBidders"></tbody>
        </table>
      </details>

      <!-- ---------------------------------------------------------- bids -->
      <details class="drawer__block">
        <summary>Bid log</summary>
        <p class="drawer__note">Every row, including the automatic ones the proxy engine placed on a
          leader's behalf. Append-only — nothing here is ever edited or deleted.</p>
        <table class="ledger__table ledger__table--tight">
          <thead><tr><th>When</th><th>Bidder</th><th>Amount</th><th>Kind</th></tr></thead>
          <tbody id="adminBids"></tbody>
        </table>
      </details>

      <!-- ------------------------------------------------------- payments -->
      <!-- ------------------------------------------ winner & shipping ---->
      <details class="drawer__block" id="adminWinBlock" hidden open>
        <summary>Winner &amp; shipping</summary>
        <div class="drawer__note" id="adminWinner"></div>
        <button type="button" class="ghost-btn" id="askAddress">Email the winner the address link</button>
        <p class="stickup__status" id="askAddressStatus" hidden></p>
      </details>

      <details class="drawer__block">
        <summary>Payments</summary>
        <table class="ledger__table ledger__table--tight">
          <thead><tr><th>Kind</th><th>Amount</th><th>Status</th><th>Note</th></tr></thead>
          <tbody id="adminPayments"></tbody>
        </table>
        <p class="drawer__note">A charge sitting at <em>requires action</em> or <em>failed</em> means
          the winner's card would not go through unattended. They have been emailed a link that can.
          “Charge again” retries the off-session attempt, which is worth one try after a bank's
          overnight block clears and is pointless otherwise.</p>
        <button class="ghost-btn ghost-btn--small" id="retryCharge">Charge again</button>
        <button class="ghost-btn ghost-btn--small" id="resendNotices">Re-send the notices</button>
      </details>

      <!-- ---------------------------------------------------- the hammer -->
      <details class="drawer__block drawer__block--danger">
        <summary>End it</summary>
        <p class="drawer__note"><strong>Close now</strong> drops the hammer early: the standing high
          bidder wins at the standing price and their card is charged, exactly as if the clock had
          run out. Anyone typing a bid at that moment loses it.</p>
        <button class="ghost-btn ghost-btn--small" id="closeNow">Close now — hammer down</button>
        <p class="drawer__note"><strong>Cancel</strong> pulls the lot. Nobody wins, nobody is charged,
          and everyone who bid is emailed to say so. Use it when the thing being sold is no longer
          available; do not use it because you dislike the price — that is what a reserve is for, and
          it has to be set beforehand.</p>
        <button class="ghost-btn ghost-btn--small" id="cancelLot">Cancel this lot</button>
        <p class="stickup__status" id="endStatus" hidden></p>
      </details>

      <!-- ------------------------------------------------------- new lot -->
      <details class="drawer__block">
        <summary>Open a new lot</summary>
        <p class="drawer__note">One at a time. This refuses while a lot is still live — close or
          cancel that one first.</p>

        <label class="field"><span>Title</span>
          <input type="text" id="nTitle" maxlength="120" placeholder="What is going under the hammer">
        </label>
        <label class="field"><span>Description</span>
          <textarea id="nBlurb" maxlength="1200" rows="4" placeholder="What the lot is — materials, size, condition, what makes it worth bidding on."></textarea>
        </label>
        <div class="grid2">
          <label class="field"><span>Opening bid ($)</span>
            <input type="number" id="nOpen" min="0" step="0.01" value="1.00">
          </label>
          <label class="field"><span>Increment ($)</span>
            <input type="number" id="nInc" min="0.01" step="0.01" value="1.00">
          </label>
        </div>
        <div class="grid2">
          <label class="field"><span>Reserve ($) — blank for none</span>
            <input type="number" id="nReserve" min="0" step="0.01" placeholder="none">
          </label>
          <label class="field"><span>Buy it now ($) — blank for none</span>
            <input type="number" id="nBin" min="0" step="0.01" placeholder="none">
          </label>
        </div>
        <div class="grid2">
          <label class="field"><span>Buy it now stays</span>
            <select id="nBinMode">
              <option value="until_first_bid">Until the first bid</option>
              <option value="always">All the way to the hammer</option>
            </select>
          </label>
          <label class="field"><span>Runs for (hours)</span>
            <input type="number" id="nHours" min="0.1" step="0.5" value="72">
          </label>
        </div>
        <label class="check-row"><input type="checkbox" id="nBinVisible" checked>
          <span>Show the buy-it-now price</span></label>
        <label class="check-row"><input type="checkbox" id="nSnipe" checked>
          <span>Anti-snipe (soft close) on</span></label>
        <div class="grid2">
          <label class="field"><span>Window (seconds)</span>
            <input type="number" id="nSnipeWindow" min="10" max="3600" step="10" value="120">
          </label>
          <label class="field"><span>Extend by (seconds)</span>
            <input type="number" id="nSnipeExtend" min="10" max="3600" step="10" value="120">
          </label>
        </div>
        <label class="field"><span>Bidding style</span>
          <select id="nEngine">
            <option value="proxy">Proxy — bidders set a maximum, the house bids for them</option>
            <option value="plain">Plain — what you type is what you bid</option>
          </select>
        </label>

        <div class="pool">
          <div class="pool__top">
            <span class="pool__label">What bidders can hold on the new lot</span>
            <span class="pool__count" id="poolCount">—</span>
          </div>
          <p class="pool__note">Leave everything ticked and the figure builder offers the usual set.
            Anything marked restricted is off unless you tick it here.</p>
          <div id="poolGroups"></div>
        </div>

        <button class="solid-btn" id="openLot">Open the lot</button>
        <p class="stickup__status" id="newLotStatus" hidden></p>
      </details>

      <!-- ----------------------------------------- wieldable options -->
      <!-- Only for a lot that is ALREADY OPEN, and only the one on screen. The
           picker inside "Open a lot" above sets the next lot's; the two used to
           sit one under the other with near-identical headings, which read as
           the same control twice. Hidden unless a live lot
           is showing; the heading names the lot. -->
      <details class="drawer__block" id="poolEditBlock" hidden>
        <summary id="poolEditHead">Change what bidders can hold on this lot</summary>
        <p class="drawer__note">For the lot already open. Changing it never alters a figure somebody has already saved &mdash; it only stops an item being offered to anyone new. (New lots take theirs from the picker in &ldquo;Open a lot&rdquo; above.)</p>
        <div id="poolEdit"></div>
      </details>

    </div>
  </div>
</div>
<?php endif; ?>

<!-- Stamped like styles.css above, and for the same reason: .htaccess caches
     application/javascript for 7 days, so an unstamped edit reaches nobody who
     has already visited until their cache happens to expire. That is worse
     here than for CSS — a bidder running a week-old app.js against a changed
     api.php is a live money bug, not a cosmetic one.

     Order matters: figures.js defines drawFigure and the catalogue constants,
     board.js uses them at load time to build nothing but expects them present,
     and app.js drives both. -->
<?php if ($IS_ADMIN && defined('ADMIN_TOKEN') && ADMIN_TOKEN !== ''): ?>
<!-- The admin token, handed to the page instead of asked for.
     THIS IS NOT A LEAK. Reaching this markup at all means admin.php already
     checked HTTP Basic against ADMIN_USER / ADMIN_PASS_HASH and let you
     through; the page is sent no-store and noindex. Anyone who can read this
     script tag could have read config.php by the same access. What it buys is
     that the operator stops pasting a 48-character string into a prompt every
     time a tab is opened -- and a control people fight is a control people
     eventually weaken.
     json_encode, not bare interpolation: it escapes quotes, slashes and
     anything else that would otherwise break out of the string literal. -->
<script>window.AUC_ADMIN_TOKEN = <?= json_encode(ADMIN_TOKEN, JSON_UNESCAPED_SLASHES) ?>;</script>
<?php endif; ?>
<script src="../shared/escape.js?v=<?= $v_esc ?>"></script>
<script src="../shared/figures.js?v=<?= $v_fig ?>"></script>
<script src="../shared/board.js?v=<?= $v_brd ?>"></script>
<?php if ($IS_ADMIN): /* the pool editor is drawer-only, so it is not
     served to the public at all */ ?>
<script src="../shared/pooledit.js?v=<?= $v_ped ?>"></script>
<?php endif; ?>
<script src="app.js?v=<?= $v_app ?>"></script>

<!-- Drives the stage above: dust, video handling, tilt. Returns immediately
     on a page without the stage markup, so it is safe wherever it lands. -->
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/scripts.php'; ?>
</body>
</html>
