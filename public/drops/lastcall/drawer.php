<?php
/* Last Call — admin drawer markup. Included by index.php ONLY when LC_ADMIN is
   defined, which only admin.php does, and only admin.php sits behind HTTP
   Basic. Denied over HTTP in .htaccess as well, so it can never answer as its
   own URL. */
?>
<div class="drawer" id="drawer" role="dialog" aria-modal="true" aria-label="Admin" hidden>
  <div class="drawer__panel">
    <div class="drawer__top">
      <h2 class="section-head">Last Call — controls</h2>
      <button class="ghost-btn" id="closeAdmin" type="button">Close</button>
    </div>

    <p class="drawer__note" id="adminRoundLine">No round open.</p>
    <!-- Amounts are withheld from this drawer while a round is running. The
         operator owns the database and could read them out of it; this refuses
         to put them on a screen he has open, which is the difference between a
         thing you could do and a thing you find yourself doing. -->
    <p class="drawer__note" id="sealedNote"></p>


    <fieldset class="drawer__block">
      <legend>Open a round</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="nTitle" maxlength="160"></label>
        <label class="field"><span>Opens in (seconds)</span><input id="nOpen" type="number" min="0" value="0"></label>
        <label class="field"><span>Runs for (hours)</span><input id="nHours" type="number" min="1" value="48"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="nBlurb" maxlength="400" rows="3"></textarea></label>
      <div class="field-row">
        <label class="field"><span>Minimum bid ($)</span><input id="nMin" type="number" min="0" step="0.01" value="5"></label>
        <label class="field"><span>Increment ($)</span><input id="nInc" type="number" min="0" step="0.01" value="1"></label>
        <label class="field"><span>Reserve ($, 0 = none)</span><input id="nReserve" type="number" min="0" step="0.01" value="0"></label>
        <label class="field"><span>Pricing</span>
          <select id="nPricing">
            <option value="second">Second price (recommended)</option>
            <option value="first">First price</option>
          </select></label>
      </div>
      <p class="drawer__note">Second price means the winner pays one increment over the NEXT highest
        bid. It is the recommended setting because it removes any advantage in guessing the field, so
        bidders have nothing to do but name their real number. First price is here because an
        operator may want it, not because it is better.</p>

      <details class="drawer__more">
        <summary>Restrict the figure pieces (optional)</summary>
        <p class="drawer__note">Tick nothing and every unrestricted piece is offered, which is almost
          always what you want. <span id="poolCount"></span></p>
        <div id="poolGroups"></div>
      </details>

      <button class="solid-btn" id="openRound" type="button">Open it</button>
      <p class="stickup__status" id="openStatus" hidden></p>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>The live round</legend>
      <div class="field-row">
        <label class="field"><span>Title</span><input id="aTitle" maxlength="160"></label>
      </div>
      <label class="field field--wide"><span>What it is</span>
        <textarea id="aBlurb" maxlength="400" rows="3"></textarea></label>
      <!-- Once a bid exists, only the words can change. The minimum, the
           increment, the reserve, the clock and the pricing rule are all terms
           somebody has already bid under, and a sealed bid cannot be revisited
           in the light of a changed rule because nobody can see it to revisit.
           api.php refuses them. -->
      <p class="drawer__note">Once the first bid is sealed, only the title and the description can
        change. Everything else is a term somebody already bid under — and they cannot reconsider,
        because nobody can see their bid to reconsider it. Wrong rules mean cancel and reopen.</p>
      <button class="solid-btn" id="saveRound" type="button">Save</button>
      <button class="ghost-btn" id="closeNow" type="button">Close it now</button>
      <button class="ghost-btn" id="cancelRound" type="button">Cancel the round</button>
      <button class="ghost-btn" id="retryCharge" type="button">Charge the winner again</button>
      <button class="ghost-btn" id="resendNotices" type="button">Re-send notices</button>
      <p class="stickup__status" id="saveStatus" hidden></p>
    </fieldset>

    <fieldset class="drawer__block">
      <legend>The room</legend>
      <table class="ledger__table">
        <thead><tr><th>Who</th><th>Email</th><th>Card</th><th>Bid</th><th>Amount</th><th></th></tr></thead>
        <tbody id="adminBidders"></tbody>
      </table>
      <p class="drawer__note" id="biddersEmpty">Nobody yet.</p>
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
      <!-- The salt and the bid amounts are deliberately NOT written here. An
           audit trail readable in this drawer that contained either would make
           the sealed auction a figure of speech. -->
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
      <p class="drawer__note">Which props a bidder may put in their stick figure's hand. This is the figure's accessory, not the prize. Changing it NEVER changes a figure somebody has already saved &mdash; the pool decides what the picker offers, not what gets drawn &mdash; so nobody's figure changes under them. It only stops an item being offered to anyone new.</p>
      <div id="poolEdit"></div>
    </fieldset>
  </div>
</div>
