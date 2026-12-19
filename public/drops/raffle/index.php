<?php
/* Same cache-busting as head.php: these filenames never change and
   /assets/ is cached for 7 days, so without the mtime stamp an edited
   file would not reach anyone who had already visited. __DIR__ is this
   page's own folder, so the paths stay correct wherever the page moves. */
/* ---- Who is allowed to see the drawer ------------------------------------
   index.php is the buyer's page and never emits the admin markup. admin.php
   defines SB_ADMIN and requires this file, and admin.php is the only thing
   behind HTTP Basic auth — so the drawer exists in exactly one document, on
   exactly one URL, and that URL asks for a password before PHP runs a line of
   it.

   This is the outer layer only. Every privileged call in api.php still checks
   X-Admin-Token against ADMIN_TOKEN independently, so hiding the UI is not
   what stops a stranger from starting a game — it is what stops them from
   seeing that the control exists. */
require_once __DIR__ . '/../../includes/escape.php';
$IS_ADMIN = defined('SB_ADMIN') && SB_ADMIN === true;

/* ---- Where a bounty claim goes -------------------------------------------
   Deliberately NOT pulled from config.php: this is the buyer's page and there
   is no reason to load config.php to print one address.
   Edit it here.

   Use a burnable alias, not the address on your business cards. Every trick
   below is friction against bulk harvesters, not protection — if it does get
   scraped, the fix is to delete the alias and change this line, which you
   cannot do with info@. */
$BOUNTY_EMAIL   = 'bounty@example.com';
$BOUNTY_SUBJECT = 'Ticket Wall bounty claim';

/* Split at the @ and base64 each half, so the raw HTML never contains a
   string matching an email address. The page reassembles it in JS on hover,
   focus or click — see wireBountyMail() in app.js. */
[$b_user, $b_host] = array_pad(explode('@', $BOUNTY_EMAIL, 2), 2, '');

$v_css = @filemtime(__DIR__ . '/styles.css')  ?: 0;
$v_drops = @filemtime(__DIR__ . '/../shared/drops.css') ?: 0;   // the rules every drops app shares
/* figures.js lives in /drops/shared/ — one copy for every app under /drops/,
   so a new head or a new preset appears on every board at once. */
$v_esc = @filemtime(__DIR__ . '/../shared/escape.js')   ?: 0;
$v_fig = @filemtime(__DIR__ . '/../shared/figures.js') ?: 0;
$v_app = @filemtime(__DIR__ . '/app.js')      ?: 0;
$v_ped = @filemtime(__DIR__ . '/../shared/pooledit.js') ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ticket Wall — limited edition stickers, one raffle ticket each</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Big+Shoulders+Display:wght@500;700;800&family=Space+Grotesk:wght@400;500;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
<!-- Shared favicon, fonts and the chrome stylesheet. Before styles.css so
     this page's own rules win any tie. /assets/pw/stage.css only declares
     :root custom properties and .pw-* classes, so it cannot disturb the
     board's indigo palette. -->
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
  /* ---- Restyling an existing figure ------------------------------------
     Inline rather than in styles.css for the same reason the ready-made row
     is: files go up one at a time and an unstyled block here would sit in
     the middle of the builder looking broken. */
  .restyle { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--line); }
  .restyle__who {
    margin: 0 0 8px; font-family: var(--mono); font-size: .66rem;
    letter-spacing: .07em; text-transform: uppercase; color: var(--brass-bright);
  }
  .restyle__ask summary {
    cursor: pointer; font-family: var(--mono); font-size: .66rem;
    letter-spacing: .07em; text-transform: uppercase; color: rgba(242,237,225,.55);
  }
  .restyle__ask summary:hover { color: var(--brass-bright); }
  .restyle__note { margin: 8px 0; font-size: .78rem; color: rgba(242,237,225,.6); max-width: 46ch; }
  .restyle input[type="email"] { max-width: 22rem; }
</style>
</head>
<body>

<!-- The stage: skull loop, drifting dust, tilt parallax. First element in
     <body> so everything after it renders above. Shared with the index and
     every other page that takes it — the video is the site-wide copy at
     /assets/, not one of this page's own, and the dust count is whatever
     the shared fragment says. Most of this stage is covered by the board,
     so if the particle count ever needs to differ here it wants a per-page
     override rather than an edit to the shared file. -->
<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/stage.html'; ?>

<?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/nav.php'; ?>

<a class="skip" href="#wall">Skip to the wall</a>

<header class="masthead">
  <div class="masthead__inner">
    <p class="eyebrow">Ticket Wall <span class="dot"></span> <span id="gameCode">GAME 0000</span></p>
    <h1 class="wordmark" id="gameTitle"><?= cms_block('raffle-wordmark-loading-the-wall', 'Loading the wall…') ?></h1>
    <nav class="gameswitch" id="gameSwitch" aria-label="Other walls" hidden></nav>

    <!-- The lede and the paragraph are one block so that on a wide screen they
         can sit as two columns under a full-width wordmark, instead of stacking
         into a single narrow strip with the rest of the band left empty. -->
    <div class="masthead__copy">
      <h2 class="standfirst"><?= cms_block('raffle-standfirst-build-a-stick-figure', '
			Build a stick figure.
		<br>Buy a limited edition sticker.
		<br>Battle for the free prize.
		') ?></h2>
      <p class="masthead__note"><?= cms_block('raffle-masthead-note-new-prizes-and-stickers', 'New prizes and stickers will be available for each stick figure battle game board. The winner is chosen at random (see hash proof in <a style=\'color:#fff;\' href=\'#footer\' title=\'see hash proof in footer\'>footer</a>) from the game board sixty minutes after the last sticker is sold. Each player builds a stick figure and the scheduled fight animation plays live. The winner is presented as the victor, and all the losers are shown as defeated. ') ?></p>
    </div>
  </div>
<?php if ($IS_ADMIN): ?>
  <button class="ghost-btn masthead__admin" id="openAdmin" aria-haspopup="dialog">Admin Configurations</button>
<?php endif; ?>
</header>

<section class="meter" aria-label="Stickers sold">
  <div class="meter__figures">
    <p><strong id="soldCount">0</strong><span> of <span id="totalCount">0</span> stickers gone</span></p>
    <p><strong id="priceTag">—</strong><span> per sticker</span></p>
    <p><strong id="designTag">—</strong><span> designs in the run</span></p>
  </div>
  <div class="meter__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="meterBar">
    <div class="meter__fill" id="meterFill"></div>
  </div>
  <p class="meter__status" id="meterStatus">Open for claims.</p>
</section>

<!-- ---- The prize, up front ------------------------------------------
     "What am I actually playing for" used to be answered 3,700px down the page
     in a 180px column. This band answers it under the meter, before step 1,
     with the same media step 4 shows: the clip (muted, looping) or the lead
     photo on a big stage, every photo in a filmstrip, and a tap-to-enlarge
     lightbox. It is rendered from the same game object by renderShowcase() in
     app.js and stays hidden until the run has at least one picture or clip,
     so a prize with no media leaves the page exactly as it was. Step 4 keeps
     its own block as the reminder inside the buy flow. -->
<section class="showcase" id="showcase" aria-labelledby="showcaseName" hidden>
  <div class="showcase__inner">
    <div class="showcase__media">
      <div class="showcase__stage" id="showcaseStage">
        <!-- muted + playsinline so autoplay is allowed on phones; the Sound
             button unmutes on a tap, which is the only way a browser lets
             audio start anyway. preload="metadata" keeps a 10 MB clip off the
             wire until the element is actually shown. -->
        <video class="showcase__vid" id="showcaseVid" muted loop playsinline preload="metadata" hidden></video>
        <img class="showcase__img" id="showcaseImg" alt="" hidden>
        <button type="button" class="showcase__expand" id="showcaseExpand" aria-label="View full size">
          <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        </button>
        <button type="button" class="showcase__sound" id="showcaseSound" aria-pressed="false" hidden>Sound off</button>
      </div>
      <ul class="showcase__strip" id="showcaseStrip" aria-label="Prize photos and clip" hidden></ul>
    </div>
    <div class="showcase__text">
      <p class="eyebrow"><span class="dot"></span> <?= cms_block('raffle-showcase-eyebrow', 'The winner receives') ?></p>
      <h2 class="showcase__name" id="showcaseName">&mdash;</h2>
      <p class="showcase__blurb" id="showcaseBlurb" hidden></p>
      <p class="showcase__odds" id="showcaseOdds"></p>
      <p class="showcase__note"><?= cms_block('raffle-showcase-note', 'One ticket out of the whole game board takes it. Every buyer keeps their limited edition sticker either way.') ?></p>
      <a class="solid-btn showcase__cta" id="showcaseCta" href="#claimHead"><?= cms_block('raffle-showcase-cta', 'Get your stickers') ?></a>
    </div>
  </div>
</section>

<!-- Full-size viewer for the showcase. One element, reused for photos and the
     clip; renderShowcase() fills it. hidden until opened, so it costs nothing
     on a page without media. -->
<div class="lightbox" id="lightbox" role="dialog" aria-modal="true" aria-label="Prize, full size" hidden>
  <button type="button" class="lightbox__close" id="lightboxClose" aria-label="Close">&times;</button>
  <button type="button" class="lightbox__nav lightbox__nav--prev" id="lightboxPrev" aria-label="Previous">&lsaquo;</button>
  <figure class="lightbox__fig" id="lightboxFig">
    <img class="lightbox__img" id="lightboxImg" alt="" hidden>
    <video class="lightbox__vid" id="lightboxVid" controls playsinline preload="metadata" hidden></video>
  </figure>
  <button type="button" class="lightbox__nav lightbox__nav--next" id="lightboxNext" aria-label="Next">&rsaquo;</button>
  <p class="lightbox__count" id="lightboxCount"></p>
</div>

<!-- Only ever visible between the last sale and the scuffle. The time comes
     from the server already formatted, so it can never disagree with the time
     in the email that went out. -->
<section class="battle" id="battle" aria-live="polite" hidden>
  <p class="battle__eyebrow" id="battleEyebrow"><?= cms_block('raffle-battle-eyebrow-sold-out-the-battle', 'Sold out — the battle is scheduled') ?></p>
  <p class="battle__eyebrow" id="battleEyebrowEarly" hidden>Sales closed — the battle is scheduled</p>
  <p class="battle__clock" id="battleClock">--:--</p>
  <p class="battle__when" id="battleWhen"></p>
</section>

<main class="layout">

  <section class="claim" aria-labelledby="claimHead">
    <h2 class="section-head" id="claimHead"><?= cms_block('raffle-section-head-get-your-stickers', 'Get your stickers') ?></h2>

    <ol class="steps">
      <!-- Step 1 leads with the goods and the numbers, because that is what the
           buyer came for. The sticker gallery is the first selection, the wall
           of numbered tickets is the second, and they sit together so the
           choice reads as one motion. -->
      <li class="step is-active" id="stepOne">
        <span class="step__n">1</span>
        <div class="step__body">
          <h3>Build your stick figure fighter</h3>
          <p class="step__note">This little figure isn't the sticker: it's the stick fighter that
            stands in for you and battles the other players in a live animation and represents your place on the game board.</p>

          <div class="builder">
            <div class="builder__stage">
              <canvas id="preview" width="72" height="96" aria-label="Your fighter for the draw"></canvas>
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

              <!-- Restyling what is already on the wall. Only useful to
                   somebody who has bought, so it stays quiet until a link
                   says who they are. The link arrives in the purchase email;
                   the box below re-sends it. -->
              <div class="restyle" id="restyle">
                <p class="restyle__who" id="restyleWho" hidden></p>
                <button class="solid-btn solid-btn--small" id="restyleSave" hidden>
                  Save this figure to my stickers
                </button>
                <details class="restyle__ask" id="restyleAsk">
                  <summary>Already bought? Change your figure</summary>
                  <p class="restyle__note">
                    Your figure lives on every sticker you own. The link to change it is in your
                    purchase email — or put the address you bought with here and it will be sent again.
                  </p>
                  <input type="email" id="restyleEmail" placeholder="the email you bought with"
                         autocomplete="email">
                  <button class="ghost-btn ghost-btn--small" id="restyleLink">Email me the link</button>
                </details>
                <p class="stickup__status" id="restyleStatus" hidden></p>
              </div>
            </div>
          </div>

          <div class="claim__row">
            <label class="field">
              <span>Your name on the wall</span>
              <input type="text" id="holderName" maxlength="24" placeholder="e.g. Dana R." autocomplete="name">
            </label>
            <label class="field">
              <span>Email for the receipt and the result</span>
              <input type="email" id="holderEmail" placeholder="dana@example.com" autocomplete="email">
            </label>
          </div>
          <button class="solid-btn" id="startPicking">Lock in my fighter and grab stickers</button>
          <p class="claim__hint" id="claimHint"></p>
          <p class="claim__shut" id="closedNote" hidden></p>
        </div>
      </li>

      <li class="step" id="stepTwo">
        <span class="step__n">2</span>
        <div class="step__body">
          <h3><?= cms_block('raffle-h3-pick-your-sticker-numbers', 'Pick your sticker numbers') ?></h3>
          <p class="step__note"><?= cms_block('raffle-step-note-these-are-the-limited', 'These are the limited sticker designs printed for this game. Every sticker sold is one of them, pulled blind out of the bag — you don\'t pick the design. ') ?></p>

          <div class="stickers stickers--inline">
            <div class="section-head-row">
              <h4 class="section-head section-head--sub" id="stickersHead"><?= cms_block('raffle-section-head-stickers-in-this-game', 'Stickers in this game') ?></h4>
              <p class="stickers__rule" id="stickerRule">One at random in every purchase</p>
            </div>
            <div class="stickers__grid" id="stickerGrid"></div>
            <p class="stickers__empty" id="stickersEmpty" hidden>No sticker designs posted for this game yet.</p>
          </div>

          <div class="wall-wrap wall-wrap--inline">
            <div class="section-head-row">
              <h4 class="section-head section-head--sub" id="wallHead"><?= cms_block('raffle-section-head-the-game-board-make', 'The game board — Make your random sticker selections') ?></h4>
<?php if ($IS_ADMIN): ?>
              <button class="ghost-btn ghost-btn--small" id="fillDemo" title="Sells every remaining sticker to sample buyers so you can watch the draw">Sell the rest (demo)</button>
<?php endif; ?>
            </div>
            <p class="wall__rule"><?= cms_block('raffle-wall-rule-one-sticker-guaranteed-for', 'One sticker guaranteed for each ticket purchase. Buy as many stickers as you\'d like. Tap any open number to hold it, tap it again to let it go. Once purchased, your ticket codes are entered into the game\'s draw.') ?></p>
            <div class="wall" id="wall"></div>
            <p class="wall__empty" id="wallEmpty" hidden>No game board created yet. Open <em>Admin Configurations</em> and start one.</p>
          </div>

          <p class="step__picked" id="pickedLine">Nothing held yet.</p>
          <p class="step__note"><?= cms_block('raffle-step-note-a-held-ticket-is', 'A held ticket is off the wall for everyone else, so holds don\'t last
            forever — <strong>10 minutes</strong>, then the number goes back up. Each one counts down
            on its own face, and the bar at the bottom tracks whichever expires first.') ?></p>
          <p class="step__hold" id="holdNote"></p>
        </div>
      </li>

      <li class="step" id="stepThree">
        <span class="step__n">3</span>
        <div class="step__body">
          <h3>Pay for them</h3>
          <p class="step__sum" id="paySum">&mdash;</p>
          <button class="solid-btn" id="payNow" disabled>Pay</button>
          <p class="step__note">Checkout is not part of this release: the Pay button answers with that message
            until you wire a payment provider into api.php. Once you have, a name goes on the wall the moment the payment clears.</p>
        </div>
      </li>

      <!-- Not a step the buyer takes, which is why it carries step--prize and
           never dims: it is the answer to "what am I actually playing for",
           and it should be legible from the moment the page loads. -->
      <li class="step step--prize" id="stepFour">
        <span class="step__n">4</span>
        <div class="step__body">
          <h3>The winner receives</h3>
          <div class="prizeboard">
            <!-- The media column. __shot keeps the fixed square it always
                 had, so a portrait and a landscape photo still start the text
                 beside them in the same place; the clip and the thumbnails
                 stack UNDER it rather than inside, because that square is
                 overflow:hidden and would clip them. -->
            <div class="prizeboard__media" id="prizeShotWrap" hidden>
              <div class="prizeboard__shot">
                <img class="prizeboard__img" id="prizeShot" alt="" loading="lazy">
              </div>

              <!-- controls + preload="metadata": a prize video is something you
                   choose to watch, not ambience, and a phone should fetch the
                   header and the poster rather than the whole file on load. -->
              <video class="prizeboard__vid" id="prizeVid" hidden
                     controls playsinline preload="metadata"></video>

              <!-- Thumbnails only from the second photo on, so a prize with one
                   picture looks exactly as it did before. -->
              <ul class="prizeboard__thumbs" id="prizeThumbs" hidden></ul>
            </div>
            <div class="prizeboard__text">
              <p class="prizeboard__name" id="prizeHeadline">&mdash;</p>
              <p class="prizeboard__blurb" id="prizeBlurb" hidden></p>
              <p class="step__note prizeboard__note">One entry out of the whole game board takes the prize. The stick figure is represented in the animation as a victor, and all others are defeated. All buyers get their limited edition stickers.</p>
          <!-- A free entry has no stub, so when one wins there is nothing on the
               wall to click. This is the replay affordance for that case. -->
          <p class="prizeboard__offwall" id="offWallWin" hidden>This one went to a free entry — no
            stub on the wall to show it.
            <button type="button" class="ghost-btn ghost-btn--small" id="offWallReplay">Replay the battle</button></p>
            </div>
          </div>
        </div>
      </li>
    </ol>
  </section>

  <aside class="roster" aria-labelledby="rosterHead">
    <h2 class="section-head" id="rosterHead"><?= cms_block('raffle-section-head-who-s-holding', 'Who\'s holding') ?></h2>
    <ul class="roster__list" id="rosterList"></ul>
    <p class="roster__empty" id="rosterEmpty">Nobody yet. First to build a stick figure and buy a sticker will receive a free ticket and the game board will begin.</p>
  </aside>

  <section class="ledger" aria-labelledby="ledgerHead">
    <h2 class="section-head" id="ledgerHead"><?= cms_block('raffle-section-head-past-draws', 'Past draws') ?></h2>
    <table class="ledger__table">
      <thead>
        <tr><th>Game</th><th>Drawn</th><th>Winner</th><th>Proof</th><th>Watch</th></tr>
      </thead>
      <tbody id="ledgerBody"></tbody>
    </table>
    <p class="ledger__empty" id="ledgerEmpty">No completed games on record.</p>
  </section>

</main>

<footer class="footer">
  <p><span class="footer__label" id='footer'>What's going on here:</span> The purchase - limited edition stickers; include free ticket entry on game board. The stick figure scuffle is for fun and show. The result underneath is sealed before sticker sales ever opened: the game board publishes a hash of the server seed, then reveals the seed afterward so anyone can recompute the same winner. </p>
  <p class="footer__call"><?= cms_block('raffle-footer-call-copy-these-and-check', 'Copy these and check the draw yourself.') ?></p>
  <p class="footer__bounty"><strong>Break the wall, keep the prize.</strong> The winner is
    <code>HMAC-SHA256(seed, "slot:name|slot:name|…")</code> over the final board in slot order, first
    eight hex digits, modulo the number of entries. Show that the revealed seed does not hash to the
    sealed hash, or that the stated winner does not follow from that formula, and the prize is yours.
    No purchase, no entry, no draw — either the arithmetic holds or it doesn't.
    <br>Think you have one?
    <a class="footer__claim" id="bountyMail" href="#"
       data-u="<?= base64_encode($b_user) ?>"
       data-d="<?= base64_encode($b_host) ?>"
       data-s="<?= h($BOUNTY_SUBJECT) ?>"
       rel="nofollow noreferrer">Email the bounty desk</a>
    with the game code, the two values you are disputing, and your working.
    <noscript><br>Without JavaScript: <?= h($b_user) ?> [at]
      <?= h(str_replace('.', ' [dot] ', $b_host)) ?>.</noscript></p>

  <!-- Both halves, each on its own line at full width. A 64-character hash set
       inline in a 70ch paragraph wrapped mid-string and read as truncated,
       which is worse than useless for something whose whole purpose is being
       compared character by character. One click selects a whole value. -->
  <dl class="seal">
    <dt><?= cms_block('raffle-dt-sealed-hash-published-befo', 'Sealed hash <span>published before sales opened</span>') ?></dt>
    <dd><code id="sealHash">—</code></dd>
    <div class="seal__pair" id="seedPair" hidden>
      <dt><?= cms_block('raffle-dt-revealed-seed-sha256-of', 'Revealed seed <span>sha256 of this equals the hash above</span>') ?></dt>
      <dd><code id="seedCode"></code></dd>
    </div>
  </dl>
</footer>

<!-- Draw overlay -->
<div class="draw" id="draw" hidden>
  <canvas class="draw__confetti" id="confetti" aria-hidden="true"></canvas>

  <div class="draw__stage">
    <div class="gif" id="gifFrame">
      <div class="gif__bar">
        <span>raffle_scuffle.gif</span>
        <span id="gifMeta">10 fps · 256 colours</span>
      </div>
      <canvas id="scuffle" width="360" height="200" aria-hidden="true"></canvas>
      <div class="gif__picker" id="picker" role="status" aria-live="assertive">STANDBY</div>
    </div>

    <div class="prize" id="prizeCard" hidden>
      <img class="prize__fig" id="prizeFig" alt="" width="96" height="128">
      <div class="prize__text">
        <p class="prize__eyebrow" id="prizeStub">No. 00</p>
        <h2 class="prize__name" id="prizeName">—</h2>
        <p class="prize__line" id="prizeLine"></p>
        <p class="prize__note" id="prizeNote"></p>
      </div>
    </div>

    <div class="draw__controls">
      <button class="ghost-btn ghost-btn--small" id="skipDraw">Skip to the result</button>
      <button class="solid-btn" id="drawClose" hidden>Back to the wall</button>
    </div>
  </div>
</div>

<?php if ($IS_ADMIN): ?>
<!-- Admin drawer -->
<div class="drawer" id="drawer" hidden>
  <div class="drawer__panel" role="dialog" aria-modal="true" aria-labelledby="drawerHead">
    <div class="drawer__top">
      <h2 id="drawerHead">Run the wall</h2>
      <button class="ghost-btn ghost-btn--small" id="closeAdmin">Close</button>
    </div>

    <div class="drawer__blocks">


    <div class="drawer__block">
      <h3>This game</h3>
      <p class="drawer__note drawer__note--tight">The wall that is running right now. Editing here
        never cancels it and never touches a stub.</p>
      <label class="field"><span>Title</span><input type="text" id="adminGameTitle" maxlength="48"
        placeholder="Saturday Pot"></label>
      <button class="solid-btn" id="saveTitle">Save the title</button>
      <p class="stickup__status" id="titleStatus" hidden></p>

      <div class="kv" id="adminStats"></div>

      <!-- Fixed when the wall opened and deliberately not inputs. No endpoint
           changes slot_count, slot_price_cents or the item pool, and none
           should: buyers paid a stated price for one of a stated number of
           stubs. Shown so the settings are visible without being half-editable. -->
      <p class="drawer__note drawer__note--tight">Set when this wall opened. Changing any of these
        means starting a new game.</p>
      <div class="kv kv--muted" id="gameFrozen"></div>

      <!-- DRAW EARLY. Optional: the battle runs at this time even
           if the wall has not sold out. Sales close 30 min before it, so anyone
           already at checkout finishes before the draw. Selling out
           first still wins - that books its own, sooner battle. -->
      <label class="field"><span>Draw early at <small>(optional)</small></span>
        <input type="datetime-local" id="drawEarlyAt"></label>
      <p class="drawer__note drawer__note--tight" id="drawEarlyNote">The battle runs at this time even
        if the wall has not sold out. Sales close 30 minutes before it. Leave it empty to wait for the
        sell-out.</p>
      <div class="ship__acts">
        <button class="solid-btn" id="saveDrawEarly">Save the draw time</button>
        <button class="ghost-btn" id="clearDrawEarly">Clear it</button>
      </div>
      <p class="stickup__status" id="drawEarlyStatus" hidden></p>

      <button class="ghost-btn" id="forceDraw">Draw now anyway</button>
      <button class="ghost-btn" id="resetDemo" hidden>Reset demo data</button>
    </div>

    <div class="drawer__block">
      <h3>Held tickets</h3>
      <p class="drawer__note drawer__note--tight">Every basket holding numbers on this wall, unpaid.
        Release puts them back up now instead of waiting out the hold. A basket already at
        checkout can't be released here — it frees itself when that session expires.</p>
      <button class="ghost-btn" id="loadHolds">Show held tickets</button>
      <div class="ship" id="holdList"></div>
    </div>

    <div class="drawer__block">
      <h3>Before you go live</h3>
      <p class="drawer__note drawer__note--tight">Reads config.php and the database and reports what
        would break. Never prints a secret — key prefixes and lengths only. Run it after any config
        change, and again before you go live.</p>
      <button class="ghost-btn" id="runCheck">Run pre-flight checks</button>
      <div class="kv kv--check" id="checkOut"></div>
    </div>

    <div class="drawer__block">
      <h3>The prize</h3>
      <p class="drawer__note drawer__note--tight">What step 4 shows the buyer. Editable on a running
        game — this does not need a new wall.</p>

      <label class="field"><span>Prize</span><input type="text" id="prizeTitle" maxlength="64" placeholder="Framed 11×14 original"></label>
      <!-- #prizeCopy is read by renderPrizeAdmin() on every poll and on the
           Admin Configurations click. This line was once corrupted to a bare
           "0" with control bytes around it, which made that read throw and the
           drawer never open. Keep the id. -->
      <label class="field"><span>Description</span>
        <textarea id="prizeCopy" maxlength="400" rows="3" placeholder="A line or two under the prize name in step 4 — materials, size, what makes it the one."></textarea></label>

      <div class="stickup">
        <div class="stickup__top">
          <span class="stickup__label">Photographs</span>
          <span class="stickup__count" id="prizePhotoCount">none</span>
        </div>
        <div class="stickup__grid" id="prizePhotoGrid"></div>

        <label class="stickup__drop" id="prizeDrop">
          <input type="file" id="prizeFile" accept="image/png,image/jpeg,image/webp,image/gif" multiple hidden>
          <span class="stickup__dropline">Choose photos or drop them here</span>
          <span class="stickup__hint" id="prizePhotoHint">Up to 10 images · 4 MB each</span>
        </label>
      </div>

      <div class="stickup stickup--single">
        <div class="stickup__top">
          <span class="stickup__label">Video</span>
          <span class="stickup__count" id="prizeVideoCount">none</span>
        </div>
        <div class="stickup__grid" id="prizeVideoGrid"></div>

        <label class="stickup__drop" id="prizeVideoDrop">
          <input type="file" id="prizeVideoFile" accept="video/mp4" hidden>
          <span class="stickup__dropline">Choose a clip or drop it here</span>
          <!-- Filled in from the server's real limit, which on shared hosting
               is usually smaller than ours and is the number that actually
               bites. -->
          <span class="stickup__hint" id="prizeVideoHint">One MP4</span>
        </label>
      </div>

      <button class="solid-btn" id="savePrize">Save the prize</button>
      <p class="stickup__status" id="prizeStatus" hidden></p>
    </div>

    <div class="drawer__block">
      <h3>To post <small>(not in this release)</small></h3>
      <p class="drawer__note drawer__note--tight">One envelope per person: every sticker they're owed
        from every wall that has sold out, with the address they typed into Checkout. Tickets are
        written with their wall (TW0001 #3), because numbers restart on every wall. Tick an envelope
        off once it is in the post — reversible.</p>
      <div class="ship__acts">
        <button class="ghost-btn" id="loadShip">Load the packing list</button>
        <button class="ghost-btn" id="shipPrint" hidden>Print packing sheet</button>
        <button class="ghost-btn" id="shipCsv" hidden>Download a labels CSV</button>
      </div>
      <div class="ship" id="shipList"></div>
    </div>

    <div class="drawer__block">
      <h3>Stickers in this run</h3>
      <p class="drawer__note drawer__note--tight">Up to five designs. Buyers see them in the gallery
        on the page; which one anyone actually gets is whatever you pull out of the bag, so nothing
        here is tied to a ticket number.</p>

      <div class="stickup">
        <div class="stickup__top">
          <span class="stickup__label">Designs uploaded</span>
          <span class="stickup__count" id="stickerCount">0 of 5</span>
        </div>
        <div class="stickup__grid" id="stickerAdminGrid"></div>
        <p class="stickup__empty" id="stickerAdminEmpty">Nothing uploaded yet.</p>

        <label class="stickup__drop" id="stickerDrop">
          <input type="file" id="stickerFile" accept="image/png,image/jpeg,image/webp,image/gif" multiple hidden>
          <span class="stickup__dropline">Choose images or drop them here</span>
          <span class="stickup__hint">PNG, JPG, WebP or GIF · 4 MB each</span>
        </label>
        <p class="stickup__status" id="stickerStatus" hidden></p>
      </div>
    </div>

    <div class="drawer__block">
      <h3>Notices</h3>
      <label class="field"><span>Admin email</span><input type="email" id="adminEmail" placeholder="you@example.com"></label>
      <label class="field"><span>Admin token</span><input type="password" id="adminToken" placeholder="matches ADMIN_TOKEN in config.php" autocomplete="off"></label>
      <label class="check"><input type="checkbox" id="notifyAll" checked><span>Email every holder when a draw lands</span></label>
      <p class="drawer__note">In demo mode notices are printed to the console. Point <code>API_MODE</code> at your server in <code>app.js</code> to send them for real.</p>
    </div>

    <!-- LAST, AND COLLAPSED, ON PURPOSE.
         newGame() opens with UPDATE games SET status='cancelled', so this form
         does not edit the running wall — it destroys it and builds another. It
         used to sit at the top of the drawer with its own Title field directly
         above the editable one, which is a fine way to cancel a live game by
         typing in the wrong box. Everything above this line changes the wall
         you already have; only this replaces it. -->
    <details class="drawer__block drawer__block--danger" id="newGameBlock">
      <summary><h3 id="newGameHead">Start a new game</h3><span class="drawer__cancels" id="newGameCancels"></span></summary>
      <label class="field"><span>Title</span><input type="text" id="newTitle" placeholder="Saturday Pot" maxlength="48"></label>
      <div class="claim__row">
        <label class="field"><span>Stickers in the run</span><input type="number" id="newSlots" min="2" max="120" value="24"></label>
        <label class="field"><span>Price per sticker</span><input type="number" id="newPrice" min="0" step="0.5" value="5"></label>
      </div>
      <label class="field"><span>Prize</span><input type="text" id="newPrize" placeholder="Framed 11×14 original" maxlength="64"></label>
      <label class="field"><span>Draw early at <small>(optional)</small></span>
        <input type="datetime-local" id="newDrawEarly"></label>
      <p class="drawer__note drawer__note--tight">Empty: the battle waits for the last sticker to sell.
        Set: it runs then regardless, and sales close 30 minutes before.</p>

      <div class="pool">
        <div class="pool__top">
          <span class="pool__label">What players can hold on the new wall</span>
          <span class="pool__count" id="poolCount">0 of 0</span>
        </div>
        <div id="poolGroups"></div>
        <p class="pool__note">Players can only pick from what you tick here. Leave everything on
          for an open game, or trim it down for a crowd that needs trimming down for.</p>
      </div>

      <button class="solid-btn solid-btn--danger" id="createGame">Open a new wall</button>
      <!-- One of these is a warning and one is an instruction. They were a
           single paragraph, so the warning was printed on games that had
           already been drawn and had nothing left to lose. -->
      <p class="drawer__warn" id="newGameWarn" hidden>This closes the current wall without a draw.
        Anyone who has paid keeps their sticker, but no winner is picked and nothing is refunded
        automatically — refund them with your payment provider first.</p>
      <p class="drawer__note">Upload this run's sticker designs above once the new wall is open.</p>
    </details>

    <!-- Only for the wall on screen, while it is still selling. The picker in
         "Start a new game" above sets the next wall's; with both headed
         "wieldable options" they read as one control twice. -->
    <div class="drawer__block" id="poolEditBlock" hidden>
      <h3 id="poolEditHead">Change what players can hold on this wall</h3>
      <p class="drawer__note drawer__note--tight">For the wall already open. Changing it never alters a figure somebody already saved &mdash; it only stops an item being offered to anyone new. (New walls take theirs from the picker in &ldquo;Start a new game&rdquo; above.)</p>
      <div id="poolEdit"></div>
    </div>

    </div>

  </div>
</div>
<?php endif; ?>

<div class="basket" id="basket" hidden>
  <div class="basket__sum">
    <strong id="basketCount">0 stickers</strong>
    <span id="basketMath">—</span>
    <span class="basket__timer" id="basketTimer"></span>
  </div>
  <div class="basket__acts">
    <button class="ghost-btn ghost-btn--small" id="basketClear">Release all</button>
    <button class="solid-btn" id="basketPay">Pay</button>
  </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>

<!-- Stamped like styles.css above, and for the same reason: .htaccess caches
     application/javascript for 7 days, so an unstamped edit reaches nobody who
     has already visited until their cache happens to expire. That is worse
     here than for CSS — a buyer running a week-old app.js against a changed
     api.php is a live checkout bug, not a cosmetic one. -->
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
<script>window.SB_ADMIN_TOKEN = <?= json_encode(ADMIN_TOKEN, JSON_UNESCAPED_SLASHES) ?>;</script>
<?php endif; ?>
<script src="../shared/escape.js?v=<?= $v_esc ?>"></script>
<script src="../shared/figures.js?v=<?= $v_fig ?>"></script>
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
