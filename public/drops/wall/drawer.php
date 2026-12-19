<?php
/* Push the Wall — admin drawer markup. Included by index.php ONLY when PW_ADMIN
   is defined, which only admin.php does, and only admin.php sits behind HTTP
   Basic. Denied over HTTP in .htaccess too. */
?>
<div class="drawer" id="drawer" role="dialog" aria-modal="true" aria-label="Admin" hidden>
  <div class="drawer__panel">
    <div class="drawer__top">
      <h2 class="section-head">Push the Wall — controls</h2>
      <button class="ghost-btn" id="closeAdmin" type="button">Close</button>
    </div>

    <p class="drawer__note" id="adminRunLine">No run open.</p>


    <fieldset class="drawer__block">
      <legend>Open a run</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="nTitle" maxlength="160"></label>
        <label class="field"><span>Opens in (seconds)</span><input id="nOpen" type="number" min="0" value="0"></label>
        <label class="field"><span>Runs for (hours)</span><input id="nHours" type="number" min="1" value="168"></label>
        <label class="field"><span>Shipping per order ($, 0 = none)</span><input id="nShip" type="number" min="0" step="0.01" value="0"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="nBlurb" maxlength="400" rows="3"></textarea></label>
      <div class="field-row">
        <label class="field"><span>Floor (units needed)</span><input id="nFloor" type="number" min="1" value="10"></label>
        <label class="field"><span>Cap (blank = none)</span><input id="nCap" type="number" min="1"></label>
        <label class="field"><span>Max each</span><input id="nMax" type="number" min="1" value="5"></label>
      </div>

      <p class="drawer__note">The price ladder. The first rung must start at 1 — that is the opening
        price — and every rung after it must be CHEAPER than the one before. api.php refuses anything
        else, because a ladder that goes back up makes the page announce a price drop that would be a
        price rise.</p>
      <div id="tierRows"></div>
      <button class="ghost-btn" id="addTier" type="button">Add a rung</button>
      <!-- Worked out in the browser before anything is created. A ladder is easy
           to get wrong by an order of magnitude and the mistake is only obvious
           once it is running in public. -->
      <p class="drawer__note" id="tierPreview"></p>

      <details class="drawer__more">
        <summary>Restrict the figure pieces (optional)</summary>
        <p class="drawer__note">Tick nothing and every unrestricted piece is offered.
          <span id="poolCount"></span></p>
        <div id="poolGroups"></div>
      </details>

      <button class="solid-btn" id="openRun" type="button">Open it</button>
      <p class="stickup__status" id="openStatus" hidden></p>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>The live run</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="aTitle" maxlength="160"></label>
        <label class="field"><span>Extend to (hours from open)</span><input id="aHours" type="number" min="1"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="aBlurb" maxlength="400" rows="3"></textarea></label>
      <!-- Once anybody has committed, the floor, the cap and the ladder are the
           terms they committed under and api.php refuses to move them. The clock
           can still be extended — a longer clock only ever helps a run that
           needs more people — but never shortened. -->
      <p class="drawer__note">Once somebody has committed, only the words and the closing time can
        change, and the clock can only be extended. The floor, the cap and the ladder are the terms
        people joined under.</p>
      <button class="solid-btn" id="saveRun" type="button">Save</button>
      <button class="ghost-btn" id="closeNow" type="button">Close and settle now</button>
      <button class="ghost-btn" id="cancelRun" type="button">Cancel the run</button>
      <button class="ghost-btn" id="retryCharge" type="button">Retry the failed charges</button>
      <button class="ghost-btn" id="resendNotices" type="button">Re-send notices</button>
      <p class="stickup__status" id="saveStatus" hidden></p>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>The wall</legend>
      <table class="ledger__table">
        <thead><tr><th>Who</th><th>Email</th><th>Card</th><th>Qty</th><th>Charged</th><th>Invited by / brought</th><th></th></tr></thead>
        <tbody id="adminBuyers"></tbody>
      </table>
      <p class="drawer__note" id="buyersEmpty">Nobody yet.</p>
    </fieldset>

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
      <p class="drawer__note" id="videoHint"></p>
      <p class="stickup__status" id="videoStatus" hidden></p>
      <div id="adminClip"></div>
    </fieldset>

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
