<?php
/* Chicken — admin drawer markup.
 *
 * Included by index.php ONLY when CK_ADMIN is defined, which only admin.php
 * does, and only admin.php sits behind HTTP Basic. Kept in its own file because
 * index.php is long enough already and because a fragment that must never be
 * emitted to the public is easier to keep honest when it lives somewhere the
 * public page has to explicitly ask for. */
?>
<div class="drawer" id="drawer" role="dialog" aria-modal="true" aria-label="Admin" hidden>
  <div class="drawer__panel">
    <div class="drawer__top">
      <h2 class="section-head">Chicken — controls</h2>
      <button class="ghost-btn" id="closeAdmin" type="button">Close</button>
    </div>

    <p class="drawer__note" id="adminDropLine">No drop open.</p>

    <!-- ---------------------------------------------------------- open one -->

    <fieldset class="drawer__block">
      <legend>Open a drop</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="nTitle" maxlength="160"></label>
        <label class="field"><span>Opens in (seconds)</span><input id="nOpen" type="number" min="0" value="0"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="nBlurb" maxlength="400" rows="3"></textarea></label>
      <div class="field-row">
        <label class="field"><span>Starts at ($)</span><input id="nStart" type="number" min="0" step="0.01" value="50"></label>
        <label class="field"><span>Floor ($)</span><input id="nFloor" type="number" min="0" step="0.01" value="20"></label>
        <label class="field"><span>Falls by ($)</span><input id="nStep" type="number" min="0" step="0.01" value="2"></label>
        <label class="field"><span>Every (seconds)</span><input id="nEvery" type="number" min="5" value="3600"></label>
      </div>
      <!-- Worked out in the browser from the four numbers above, before anything
           is created. A ladder is easy to get wrong by an order of magnitude and
           the mistake is only obvious once it is running in public. -->
      <p class="drawer__note" id="nPreview"></p>

      <details class="drawer__more">
        <summary>Restrict the figure pieces (optional)</summary>
        <p class="drawer__note">Tick nothing and every unrestricted piece is offered, which is
          almost always what you want. <span id="poolCount"></span></p>
        <div id="poolGroups"></div>
      </details>

      <button class="solid-btn" id="openDrop" type="button">Open it</button>
      <p class="stickup__status" id="openStatus" hidden></p>
    </fieldset>

    <!-- ------------------------------------------------------- change / stop -->
    <fieldset class="drawer__block">
      <legend>The live drop</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="aTitle" maxlength="160"></label>
        <label class="field"><span>Floor ($)</span><input id="aFloor" type="number" min="0" step="0.01"></label>
        <label class="field"><span>Every (seconds)</span><input id="aEvery" type="number" min="5"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="aBlurb" maxlength="400" rows="3"></textarea></label>
      <!-- Only gentler, never steeper. The floor can come down and the clock can
           be slowed; raising the floor or speeding the clock deletes a price the
           room has already been shown it can wait for. api.php refuses both. -->
      <p class="drawer__note">The floor can only come down and the clock can only slow. Anything
        harsher means cancelling and reopening, in public.</p>
      <button class="solid-btn" id="saveDrop" type="button">Save</button>
      <button class="ghost-btn" id="cancelDrop" type="button">Cancel the drop</button>
      <button class="ghost-btn" id="retryCharge" type="button">Charge the claimer again</button>
      <button class="ghost-btn" id="resendNotices" type="button">Re-send notices</button>
      <p class="stickup__status" id="saveStatus" hidden></p>
    </fieldset>

    <!-- --------------------------------------------------------- the ladder -->
    <fieldset class="drawer__block">
      <legend>The ladder</legend>
      <p class="drawer__note">Every price this drop will ask, and when. Read it once before you
        announce the thing.</p>
      <table class="ledger__table"><tbody id="ladderBody"></tbody></table>
    </fieldset>

    <!-- ------------------------------------------------------------ the room -->
    <fieldset class="drawer__block">
      <legend>The room</legend>
      <table class="ledger__table">
        <thead><tr><th>Who</th><th>Email</th><th>Card</th><th>Alert</th><th></th></tr></thead>
        <tbody id="adminBuyers"></tbody>
      </table>
      <p class="drawer__note" id="buyersEmpty">Nobody yet.</p>
    </fieldset>

    <!-- ------------------------------------------------------------- media -->
    <fieldset class="drawer__block">
      <legend>Photographs and a clip</legend>
      <div class="field-row">
        <label class="field"><span>Photographs (up to 5)</span>
          <input id="photoInput" type="file" accept="image/*" multiple></label>
        <button class="solid-btn" id="photoUpload" type="button">Upload</button>
      </div>
      <p class="stickup__status" id="photoStatus" hidden></p>
      <div class="shots" id="adminShots"></div>

      <div class="field-row">
        <label class="field"><span>One MP4</span><input id="videoInput" type="file" accept="video/mp4"></label>
        <button class="solid-btn" id="videoUpload" type="button">Upload</button>
        <button class="ghost-btn" id="videoRemove" type="button">Remove</button>
      </div>
      <!-- The real ceiling, read from PHP rather than assumed. A body over
           post_max_size is discarded entirely before any of our code runs, so
           without this the error a user sees is "no file arrived". -->
      <p class="drawer__note" id="videoHint"></p>
      <p class="stickup__status" id="videoStatus" hidden></p>
      <div id="adminClip"></div>
    </fieldset>

    <!-- --------------------------------------------------------- the ledger -->
    <fieldset class="drawer__block">
      <legend>Money and mail</legend>
      <table class="ledger__table">
        <thead><tr><th>What</th><th>Ref</th><th>Amount</th><th>Status</th><th>When</th></tr></thead>
        <tbody id="adminPayments"></tbody>
      </table>
      <table class="ledger__table">
        <thead><tr><th>To</th><th>Role</th><th>Subject</th><th>Sent</th></tr></thead>
        <tbody id="adminNotices"></tbody>
      </table>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>Trail</legend>
      <table class="ledger__table"><tbody id="adminAudit"></tbody></table>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>Before money moves</legend>
      <button class="solid-btn" id="runChecks" type="button">Run the checks</button>
      <ul class="preflight" id="checkList"></ul>
    </fieldset>

    <!-- --------------------------------------------- wieldable options -->
    <fieldset class="drawer__block">
      <legend>Stick figure wieldable options</legend>
      <p class="drawer__note">Which props a buyer may put in their stick figure's hand. This is the figure's accessory, not the prize. Changing it NEVER changes a figure somebody has already saved &mdash; the pool decides what the picker offers, not what gets drawn &mdash; so nobody's figure changes under them. It only stops an item being offered to anyone new.</p>
      <div id="poolEdit"></div>
    </fieldset>
  </div>
</div>
