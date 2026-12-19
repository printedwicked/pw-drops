/* Auction — front end
 *
 * Two modes:
 *   API_MODE = "demo"  → everything runs in memory in this tab, with three
 *                        bots bidding against you and no card required
 *   API_MODE = "live"  → talks to api.php; the payment provider holds the cards
 *
 * The shape of the thing: ONE lot, a room of stick figures, and a clock. You
 * register (a figure, a name, an email), you attach a card, and then you can
 * bid. The high bidder stands on the podium with the price over their head.
 * When the clock reaches zero the server closes the lot, charges the winner's
 * card off-session, and the page finds out on its next poll like everyone else.
 *
 * ---------------------------------------------------------------------------
 * THE BROWSER IS NEVER THE AUTHORITY
 *
 * Every rule in here — the minimum bid, whether buy-it-now is still on the
 * table, whether the clock has run out — is also enforced in api.php, and the
 * copy here exists only so the page can say "no" without a round trip. Where
 * the two disagree the server wins, always, and the page's job is to accept
 * that gracefully rather than to argue. Do not move a rule OUT of api.php on
 * the grounds that this file already checks it.
 * ---------------------------------------------------------------------------
 */

/* "live" talks to api.php, which needs config.php (README, Quickstart). Set
   it to "demo" to try the page with no config.php and no server state: nothing
   is saved and no money can move. */
const API_MODE = "live";
const API_BASE = "api.php";

/* How often the page asks whether anything changed. Two speeds, because an
   auction is boring for eleven hours and then is not: inside the last two
   minutes the poll tightens so an outbid shows up while there is still time to
   answer it. Any slower there and the page becomes the reason someone lost. */
const POLL_IDLE = 4000;
const POLL_HOT  = 1500;
const HOT_UNDER = 120;          // seconds left at which "hot" starts

/* ------------------------------------------------------------------ utils */

const $ = (id) => document.getElementById(id);

/* index.php emits no admin markup at all; only admin.php does, and only after
   HTTP Basic auth. So on the public page every $("aTitle"), $("adminBidders")
   and friend returns null. Rather than making $() lie by handing back a stub —
   which turns a missing element into a silent no-op everywhere, including
   where it would be a real bug — the admin paths are gated on this one boolean
   and simply do not run. */
const ADMIN_UI = !!document.getElementById("drawer");

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

/** Cents → "$45" / "$45.50". Every price on the page comes through here. */
function money(cents) {
  if (cents === null || cents === undefined) return "—";
  const s = (cents / 100).toFixed(2);
  return "$" + (s.endsWith(".00") ? s.slice(0, -3) : s).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
}

/** A dollars string from an input → integer cents, the same way PHP does it. */
function toCents(v) {
  const n = Number(v);
  if (!isFinite(n) || n < 0) return null;
  return Math.round(n * 100);
}

/* The escaper is pwEsc in ../shared/escape.js (& < > " '). Kept as a hoisted
   function under the old name so call sites did not change. */
function escapeHtml(s) { return pwEsc(s); }

let toastTimer = null;
function toast(msg, tone = "") {
  const el = $("toast");
  if (!el) return;
  el.textContent = msg;
  el.className = "toast" + (tone ? " toast--" + tone : "");
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, 5200);
}

/** mm:ss, or 1d 04:12:09 when there is more than a day of it. */
function clockText(secs) {
  if (secs === null || secs === undefined) return "--:--";
  if (secs <= 0) return "00:00";
  const d = Math.floor(secs / 86400);
  const h = Math.floor((secs % 86400) / 3600);
  const m = Math.floor((secs % 3600) / 60);
  const s = Math.floor(secs % 60);
  const pad = (n) => String(n).padStart(2, "0");
  if (d > 0) return `${d}d ${pad(h)}:${pad(m)}:${pad(s)}`;
  if (h > 0) return `${pad(h)}:${pad(m)}:${pad(s)}`;
  return `${pad(m)}:${pad(s)}`;
}

/* -------------------------------------------------------------------- api */

/*
   ?lot=AU0001 in its own URL. Every API call carries it, so the server never
   has to guess — including the drawer's admin actions and uploads, which act
   on the lot you are looking at. With no ?lot= the server picks the newest live
   lot, and the first answer pins LOT_CODE to it for the rest of the visit. */
let LOT_CODE = ((new URLSearchParams(location.search).get("lot") || "").toUpperCase().match(/^AU\d{4,8}$/) || [null])[0];
function lotQuery() { return LOT_CODE ? `&lot=${encodeURIComponent(LOT_CODE)}` : ""; }
/** The address bar after a payment provider return or a token link is tidied: keep the lot, drop the rest. */
function cleanUrl() { history.replaceState({}, "", location.pathname + (LOT_CODE ? "?lot=" + LOT_CODE : "")); }

const Api = {
  async get(action) {
    const r = await fetch(`${API_BASE}?action=${action}${lotQuery()}`, { headers: this.head() });
    return this.unwrap(r);
  },
  async post(action, payload, isForm = false) {
    const opt = { method: "POST", headers: this.head(isForm) };
    opt.body = isForm ? payload : JSON.stringify(payload || {});
    const r = await fetch(`${API_BASE}?action=${action}${lotQuery()}`, opt);
    return this.unwrap(r);
  },
  head(isForm = false) {
    const h = isForm ? {} : { "Content-Type": "application/json" };
    // Only admin.php ever has a token to send, and it is rendered nowhere —
    // the operator pastes it once and it lives in this tab's sessionStorage.
    const t = ADMIN_UI
      ? (window.AUC_ADMIN_TOKEN || sessionStorage.getItem("auc_admin_token"))
      : null;
    if (t) h["X-Admin-Token"] = t;
    return h;
  },
  async unwrap(r) {
    let j = {};
    try { j = await r.json(); } catch (e) { /* a 500 with an HTML error page */ }
    if (!r.ok || j.error) throw new Error(j.error || `Server said ${r.status}.`);
    return j;
  },
};

/* ------------------------------------------------------------------ state */

let lot = null;          // publicLot() from the server
let board = [];          // everyone registered
let bids = [];           // newest first
let winner = null;
let pool = null;         // which items the figure builder may offer
let myToken = null;
let me = null;           // bidderSelf()
let mySpec = { ...DEFAULT_SPEC };
let serverSkew = 0;      // serverNow - browserNow, in ms
let lastSig = null;
let closedShown = false; // the hammer animation plays once per page
let pollTimer = null;
let seenBidId = 0;       // highest bid id already animated

/* The token identifies a bidder for the life of the lot. localStorage and not
   a cookie: nothing here needs to reach the server on every asset request, and
   a cookie would. Keyed by lot code so a new lot does not inherit the last
   one's identity — the server would refuse it anyway, but the page would spend
   a request finding that out and would show the wrong name in the meantime. */
function tokenKey() { return "auc_token_" + (lot ? lot.code : "none"); }
function loadToken() {
  try { myToken = localStorage.getItem(tokenKey()); } catch (e) { myToken = null; }
}
function saveToken(t) {
  myToken = t;
  try { localStorage.setItem(tokenKey(), t); } catch (e) { /* private window */ }
}

/**
 * Write a drawer status line.
 *
 * At module scope, and null-safe, for two reasons found by testing:
 *   - wireAdmin() had this as a local `say`, so renderAdmin() — which is at
 *     module scope — could not see it. Calling it from there threw
 *     "say is not defined" and took the click handler down with it, which is
 *     how removing a lot video appeared to do nothing at all.
 *   - It wrote el.hidden with no guard. Any status element that a not-yet-
 *     uploaded index.php does not have would throw on the same line.
 */
function setStatus(id, msg, bad) {
  const el = $(id);
  if (!el) return;
  el.hidden = false;
  el.textContent = msg;
  el.className = "stickup__status" + (bad ? " bad" : " ok");
}

/** Matches prettyBytes() in api.php, so the two never disagree on screen. */
function prettyBytes(n) {
  n = Number(n) || 0;
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + " GB";
  if (n >= 1048576)    return (n / 1048576).toFixed(1) + " MB";
  if (n >= 1024)       return Math.round(n / 1024) + " KB";
  return n + " B";
}

/** Server time, in seconds, as best this tab can tell. */
function serverNow() { return Math.floor((Date.now() + serverSkew) / 1000); }
function secondsLeft() {
  if (!lot || !lot.ends_at) return null;
  return lot.ends_at.epoch - serverNow();
}

/* ---------------------------------------------------------------- builder */

function buildControls() {
  /* Heads and builds are silhouettes rather than colours, so they use the same
     canvas-tile control as shoes and items. PICKABLE_HEADS, not HEADS: the
     five retired colour caps still render for figures already saved with them,
     but are not on the menu. */
  /* Ready-mades first. Built from figures.js so the auction and the wall get
     the identical row -- their two buildControls() have already drifted once
     and this is not worth writing twice. */
  buildPresetRow($("presetRow"), pool, (spec) => setSpec(spec));

  const rows = [
    ["headRow", PICKABLE_HEADS, "hat", "item-btn item-btn--head", 30, 30, paintHeadIcon],
    ["buildRow", BUILDS, "build", "item-btn item-btn--build", 26, 30, paintBuildIcon],
    ["shoeRow", SHOES, "shoes", "item-btn item-btn--shoe", 34, 22, paintShoeIcon],
    ["itemRow", itemsInPool(pool), "item", "item-btn", 26, 26, paintItemIcon],
  ];
  rows.forEach(([rowId, list, key, cls, w, h, paint]) => {
    const row = $(rowId);
    if (!row) return;
    row.innerHTML = "";
    list.forEach((o) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = cls;
      b.setAttribute("role", "radio");
      b.setAttribute("aria-label", o.label);
      b.dataset[key] = o.id;
      if (o.tagline) b.title = o.tagline;
      const c = document.createElement("canvas");
      c.width = w; c.height = h;
      b.appendChild(c);
      const span = document.createElement("span");
      span.textContent = o.label;
      b.appendChild(span);
      b.addEventListener("click", () => setSpec({ [key]: o.id }));
      row.appendChild(b);
      paint(c, o.id);
    });
  });
}

function setSpec(patch) {
  mySpec = { ...mySpec, ...patch };
  syncBuilder();
}

function syncBuilder() {
  ["hat", "build", "shoes", "item"].forEach((k) => {
    document.querySelectorAll(`[data-${k}]`).forEach((b) =>
      b.setAttribute("aria-checked", b.dataset[k] === mySpec[k]));
  });
  syncPresetRow($("presetRow"), mySpec, pool);
  const shoe = SHOES.find((s) => s.id === mySpec.shoes) || SHOES[0];
  if ($("shoeTagline")) $("shoeTagline").textContent = `${shoe.label} — "${shoe.tagline}"`;
  if ($("preview")) paintPreview($("preview"), mySpec);
}

/* ------------------------------------------------------------------ steps */

/** Which of the three steps is live, and what each one is allowed to do. */
function syncSteps() {
  const registered = !!me;
  const carded     = !!(me && me.has_card);
  const live       = !!lot && lot.status === "live";

  [["stepOne", !registered], ["stepTwo", registered && !carded], ["stepThree", carded]]
    .forEach(([id, active]) => {
      const el = $(id);
      if (el) el.classList.toggle("is-active", !!active);
    });

  // Step 1
  if ($("joinRoom")) {
    $("joinRoom").disabled = !live;
    /* Once they have bid the name is frozen server-side, so offering to
       update it would be offering something that silently will not happen. */
    $("joinRoom").textContent = !registered ? "Take my place on the floor"
                              : (me && me.name_locked) ? "Update my figure"
                              : "Update my figure and name";
  }
  if ($("closedNote")) {
    $("closedNote").hidden = live;
    $("closedNote").textContent = lot
      ? (lot.status === "live" ? "" : "This lot is finished. Watch for the next one.")
      : "No lot is open right now.";
  }

  renderOwed();
  renderShip();

  // Step 2
  /* A card ALREADY on file does not disable this button.
     setup_card has always accepted a second run from the same bidder — it
     reuses their payment-provider customer and the webhook's UPDATE overwrites
     payment_method — so swapping cards was supported end to end and simply
     unreachable, because this line used to read `|| carded` and greyed the
     button out the moment the first card landed.
     It matters more than a convenience: settle() re-reads payment_method at
     the instant the hammer falls, so the card on file THEN is the one charged,
     for every bid already placed. A bidder who wants to pay from somewhere
     else has exactly one correct move — swap the card on the bidder they
     already are. The wrong move is registering a second time, which leaves
     two live proxy ceilings belonging to one person: they bid each other up,
     and the old card can still win. */
  if ($("addCard")) {
    $("addCard").disabled = !registered || !live;
    $("addCard").textContent = carded ? "Use a different card" : "Add a card with the payment provider";
  }
  if ($("cardState")) {
    if (!registered)      $("cardState").textContent = "Finish step 1 first.";
    else if (carded)      $("cardState").innerHTML =
      `<span class="ok">Card on file${me.card_brand ? ` — ${escapeHtml(me.card_brand)} ••${escapeHtml(me.card_last4 || "")}` : ""}.</span> You can bid. `
      + `Paying from somewhere else? Swap it any time before the hammer — the winner is charged whatever card is on file when the lot closes, including for bids already placed.`;
    else                  $("cardState").textContent = "No card yet — you cannot bid until there is one.";
  }

  renderCardless(registered, carded, live);

  // Step 3
  const canBid = carded && live && !(me && me.barred);
  if ($("placeBid")) $("placeBid").disabled = !canBid;
  if ($("bidAmount")) $("bidAmount").disabled = !canBid;
  if ($("buyNow")) $("buyNow").disabled = !canBid;
  if (me && me.barred && $("bidExplain")) {
    $("bidExplain").innerHTML = `<span class="bad">This account has been barred from bidding on this lot.</span>`;
  }
}

/* ----------------------------------------------------------------- render */

function renderMeter() {
  if (!lot) {
    $("lotCode").textContent = "NO LOT";
    $("lotTitle").textContent = "Nothing under the hammer";
    $("meterStatus").textContent = "There is no lot open right now.";
    $("priceTag").textContent = "—";
    return;
  }
  $("lotCode").textContent = lot.code;
  $("lotTitle").textContent = lot.title;
  $("priceTag").textContent = lot.bid_count ? money(lot.current_cents) : money(lot.open_cents);
  $("bidCount").textContent = lot.bid_count;
  $("headCount").textContent = board.length;

  const leftEl = $("clock");
  const secs = secondsLeft();
  if (lot.status === "live") {
    leftEl.textContent = clockText(secs);
    leftEl.classList.toggle("is-hot", secs !== null && secs <= HOT_UNDER);
    $("clockLabel").textContent = " left";
  } else {
    leftEl.textContent = "CLOSED";
    leftEl.classList.remove("is-hot");
    $("clockLabel").textContent = "";
  }

  // The bar drains over the last ten minutes only. Across three days it would
  // sit at 100% the whole time and mean nothing.
  const span = 600;
  const pct = lot.status !== "live" ? 0
            : secs === null ? 100
            : Math.max(0, Math.min(100, (secs / span) * 100));
  $("clockFill").style.width = pct + "%";
  $("clockBar").setAttribute("aria-valuenow", String(Math.round(pct)));

  let status;
  if (lot.status !== "live") {
    // Three outcomes, not two. A lot that sold and a lot that sold but whose
    // card was refused used to render the SAME sentence, so the board
    // announced a completed sale while the money had not moved — the winner
    // was told they were charged and the house was told it had been paid.
    // lot.awaiting_pay is the server's own reading of that (see publicLot).
    status = winner
      ? (lot.awaiting_pay
          ? `${winner.name} took it at ${money(winner.cents)} — payment pending.`
          : `${winner.name} took it at ${money(winner.cents)}.`)
      : (lot.has_reserve && lot.bid_count
          ? "Closed below the reserve — it did not sell, and nobody was charged."
          : "Closed with no bids.");
  } else if (!lot.bid_count) {
    status = `Open. First bid takes it at ${money(lot.open_cents)}.`;
  } else if (lot.has_reserve && !lot.reserve_met) {
    status = `${money(lot.current_cents)} — reserve not met.`;
  } else {
    status = `${money(lot.current_cents)}${lot.has_reserve ? " — reserve met" : ""}.`;
  }
  $("meterStatus").textContent = status;
}

/* ---- lot lightbox ---- */
/* Same stack as the card: first photograph, the clip, then the rest. */
let lbItems = [];
let lbIdx = 0;

function lotMediaItems() {
  const photos = (lot && lot.photos) || [];
  const clip = lot && lot.video && lot.video.url ? lot.video : null;
  const items = photos.map((p) => ({ kind: "photo", src: p.url, alt: p.name || "" }));
  if (clip) items.splice(items.length ? 1 : 0, 0, { kind: "video", src: clip.url, poster: clip.poster || "" });
  return items;
}

function lightboxShow(i) {
  const img = $("lightboxImg"), vid = $("lightboxVid");
  if (!lbItems.length) return;
  lbIdx = Math.max(0, Math.min(lbItems.length - 1, i));
  const it = lbItems[lbIdx];
  if (it.kind === "video") {
    img.hidden = true;
    if (vid.getAttribute("src") !== it.src) vid.setAttribute("src", it.src);
    if (it.poster) vid.setAttribute("poster", it.poster); else vid.removeAttribute("poster");
    vid.hidden = false;
  } else {
    vid.pause();
    vid.hidden = true;
    img.src = it.src;
    img.alt = it.alt;
    img.hidden = false;
  }
  $("lightboxCount").textContent = `${lbIdx + 1} / ${lbItems.length}`;
  $("lightboxPrev").disabled = lbIdx === 0;
  $("lightboxNext").disabled = lbIdx === lbItems.length - 1;
}

let lbReturn = null;
function lightboxOpen(photoIndex, from) {
  if (!$("lightbox")) return;
  lbItems = lotMediaItems();
  // photo i sits at stack position i, shifted one when the clip is ahead of it
  const hasClip = lbItems.some((it) => it.kind === "video");
  const pos = photoIndex + (hasClip && photoIndex >= 1 ? 1 : 0);
  const cardVid = $("lotVideo");
  if (cardVid) cardVid.pause();
  lbReturn = from || null;
  $("lightbox").hidden = false;
  document.body.classList.add("is-locked");
  lightboxShow(pos);
  $("lightboxClose").focus();
}

function lightboxClose() {
  const lb = $("lightbox");
  if (!lb || lb.hidden) return;
  $("lightboxVid").pause();
  lb.hidden = true;
  document.body.classList.remove("is-locked");
  if (lbReturn && document.contains(lbReturn)) lbReturn.focus();
}

function wireLightbox() {
  const shots = $("lotShots");
  if (!$("lightbox") || !shots) return;
  /* Out to <body>: inside the page wrapper it shares a stacking context with
     the sticky site nav, which then paints over the top of it. */
  document.body.appendChild($("lightbox"));
  shots.addEventListener("click", (e) => {
    const b = e.target.closest("[data-shot]");
    if (b) lightboxOpen(Number(b.dataset.shot), b);
  });
  $("lightboxClose").addEventListener("click", lightboxClose);
  $("lightboxPrev").addEventListener("click", () => lightboxShow(lbIdx - 1));
  $("lightboxNext").addEventListener("click", () => lightboxShow(lbIdx + 1));
  $("lightbox").addEventListener("click", (e) => {
    if (e.target === $("lightbox") || e.target === $("lightboxFig")) lightboxClose();
  });
  document.addEventListener("keydown", (e) => {
    if ($("lightbox").hidden) return;
    if (e.key === "Escape") { e.stopPropagation(); lightboxClose(); }
    else if (e.key === "ArrowLeft") lightboxShow(lbIdx - 1);
    else if (e.key === "ArrowRight") lightboxShow(lbIdx + 1);
  }, true);
  // swipe on phones
  let x0 = null;
  $("lightbox").addEventListener("touchstart", (e) => { x0 = e.touches[0].clientX; }, { passive: true });
  $("lightbox").addEventListener("touchend", (e) => {
    if (x0 === null) return;
    const dx = e.changedTouches[0].clientX - x0;
    x0 = null;
    if (Math.abs(dx) > 50) lightboxShow(lbIdx + (dx < 0 ? 1 : -1));
  }, { passive: true });
}

function renderLotCard() {
  if (!lot) return;
  $("lotBlurb").textContent = lot.blurb || "No description written for this lot.";

  const shots = $("lotShots");
  const has = lot.photos && lot.photos.length;
  const clip = lot.video || null;

  /* The clip figure is part of index.php, not built here, so it must survive
     the clear-out below. An index.php that predates the video has no #lotClip
     at all, which is why every reference to it is guarded — new app.js against
     old index.php has to degrade to photographs, not throw on every poll. */
  $("lotNoShot").hidden = !!(has || clip);
  const clipFig = $("lotClip");
  const vid = $("lotVideo");
  if (clipFig && vid) {
    if (clip && clip.url) {
      /* Only touch src when it actually changed. Re-setting it on every poll
         would reload the clip and yank playback back to zero every couple of
         seconds, which is the sort of bug that looks like a broken video. */
      if (vid.getAttribute("src") !== clip.url) vid.setAttribute("src", clip.url);
      if (clip.poster) vid.setAttribute("poster", clip.poster);
      else vid.removeAttribute("poster");
      clipFig.hidden = false;
    } else {
      /* Clearing src matters: a hidden <video> that still has a source keeps
         the connection and, on some phones, keeps the audio going. */
      vid.pause();
      vid.removeAttribute("src");
      vid.removeAttribute("poster");
      vid.load();
      clipFig.hidden = true;
    }
  }

  /* Stack order: first photograph, then the clip, then the rest. Opening on a
     still reads faster than a video frame, and the clip still sits near the top.
     Only rebuilt when the set of photographs changes, so polling does not
     reload every image (and drop the lightbox's place) every few seconds. */
  const photoSig = (lot.photos || []).map((p) => p.url).join("|") + "#" + (clip && clip.url ? clip.url : "");
  if (shots.dataset.sig !== photoSig) {
    shots.dataset.sig = photoSig;
    [...shots.querySelectorAll("figure:not(#lotClip)")].forEach((n) => n.remove());
    const figs = (lot.photos || []).map((p, i) => {
      const f = document.createElement("figure");
      f.className = "shot";
      f.innerHTML = `<button type="button" class="shot__open" data-shot="${i}"
                       aria-label="View ${escapeHtml(p.name || "photograph")} full size">
                       <img src="${escapeHtml(p.url)}" alt="${escapeHtml(p.name)}" loading="lazy"></button>
                     <figcaption>${escapeHtml(p.name)}</figcaption>`;
      shots.appendChild(f);
      return f;
    });
    const noShot = $("lotNoShot");
    if (clipFig) {
      // after the first photograph, or first in the stack when there are none
      shots.insertBefore(clipFig, figs[0] ? figs[0].nextSibling : shots.firstChild);
    }
    if (noShot) shots.appendChild(noShot);
  }

  $("tOpen").textContent = money(lot.open_cents);
  $("tInc").textContent = money(lot.increment_cents) + " minimum step";
  $("tEngine").textContent = lot.engine === "proxy"
    ? "Proxy — you set a maximum and the house bids for you"
    : "Plain — what you type is what you bid";
  $("tReserve").textContent = !lot.has_reserve
    ? "None — it sells to the highest bid, whatever that is"
    : (lot.reserve_met ? "Met" : "Not met yet — it will not sell below it");
  $("tSnipe").textContent = lot.antisnipe
    ? `On — a bid in the last ${lot.antisnipe_window}s pushes the close back ${lot.antisnipe_extend}s`
    : "Off — hard close, the clock is the clock";
  $("tEnds").textContent = lot.ends_at ? lot.ends_at.human : "—";

  $("modeNote").textContent = lot.engine === "proxy"
    ? "Bidding is proxy: name your maximum and the house bids the minimum for you, up to it."
    : "Bidding is plain: what you type is what you bid, no more.";
  $("snipeFoot").textContent = lot.antisnipe
    ? `Soft close is on for this lot: any bid in the final ${lot.antisnipe_window} seconds moves the `
      + `close to ${lot.antisnipe_extend} seconds from that bid, every time. A last-second bid cannot `
      + `win by leaving nobody time to answer it.`
    : `Soft close is off for this lot. The clock is the clock — a bid at 00:01 that nobody answers `
      + `wins, and there is no extension.`;
  $("extNote").hidden = !lot.extensions;
  $("extNote").textContent = lot.extensions
    ? `Extended ${lot.extensions} time${lot.extensions === 1 ? "" : "s"} by late bidding.`
    : "";
}

function renderBidBox() {
  if (!lot) return;
  const proxy = lot.engine === "proxy";
  $("bidLabel").textContent = proxy ? "Your maximum" : "Your bid";
  $("bidHead").textContent = proxy ? "Set your maximum" : "Bid";

  $("bidExplain").innerHTML = proxy
    ? `Name the most you would pay. The house bids the minimum needed to keep you in front, one step at a
       time, and stops at your number — so if nobody pushes you, you win for less than you said.
       <strong>Nobody sees your maximum, including me on the board.</strong>`
    : `Type what you want to bid. It has to beat the standing bid by at least the increment, and it is
       exactly what you will pay if it holds.`;

  const min = lot.min_bid_cents;
  $("minLine").textContent = lot.status !== "live"
    ? "Bidding is closed."
    : (lot.bid_count
        ? `Least you can ${proxy ? "set" : "bid"} right now: ${money(min)}.`
        : `Opening bid is ${money(lot.open_cents)}.`);

  if ($("bidAmount") && !$("bidAmount").value) $("bidAmount").value = (min / 100).toFixed(2);

  // Quick amounts: the minimum, and a few steps past it. Not a percentage —
  // "+10%" of $12.40 is a number nobody wants to bid.
  const quick = $("quickRow");
  quick.innerHTML = "";
  if (lot.status === "live") {
    [0, 1, 3, 10].forEach((n) => {
      const cents = min + n * lot.increment_cents;
      const b = document.createElement("button");
      b.type = "button";
      b.className = "quick";
      b.textContent = money(cents);
      b.addEventListener("click", () => { $("bidAmount").value = (cents / 100).toFixed(2); });
      quick.appendChild(b);
    });
  }

  const mine = $("myMaxLine");
  if (me && me.my_max_cents && lot.engine === "proxy" && lot.status === "live") {
    mine.hidden = false;
    mine.innerHTML = `Your maximum on this lot is <strong>${money(me.my_max_cents)}</strong>. `
      + `Raise it by bidding again; it cannot be lowered.`;
  } else {
    mine.hidden = true;
  }

  const bin = $("binBox");
  bin.hidden = !(lot.bin_open && lot.status === "live");
  if (!bin.hidden) {
    $("binPrice").textContent = lot.bin_cents !== null ? `Buy it now — ${money(lot.bin_cents)}` : "Buy it now";
    $("binNote").textContent = lot.bin_cents === null
      ? "The price is not shown until you press it. Pressing it does not commit you — you will be asked to confirm."
      : "Ends the lot immediately and charges your card at that price.";
  }
}

/**
 * The unpaid-winner notice.
 *
 * me.settlement is the bidder's OWN charge row, and recovery_url is only ever
 * populated on it when the status is 'failed' or 'requires_action' (api.php,
 * settlementFor). So this box appears for exactly one person and only when
 * there is something for them to do — never for an underbidder, never on a
 * lot that settled, and never for a spectator.
 *
 * The two statuses read almost the same to the winner but mean different
 * things, so they get different words: a decline is a card problem, an
 * authentication is the bank wanting them present. Both land on the same
 * hosted page, which is the one place either can be resolved.
 */
function renderOwed() {
  const box = $("owedBox");
  if (!box) return;
  const st = me && me.settlement;
  const url = st && st.recovery_url;
  if (!url) { box.hidden = true; return; }

  const needsAuth = st.status === "requires_action";
  $("owedHead").textContent = needsAuth
    ? "Your bank wants to check it is you."
    : "Your card did not go through.";
  $("owedWhy").textContent = needsAuth
    ? `You won at ${money(st.amount_cents)}. The charge needs confirming with your bank, which can only happen with you there — this link takes you to it.`
    : `You won at ${money(st.amount_cents)}, but the charge was refused${st.error ? ` — ${st.error}` : ""}. The lot is yours as soon as this is paid.`;
  $("owedLink").href = url;
  $("owedLink").textContent = `Pay ${money(st.amount_cents)}`;
  box.hidden = false;
}

/* "You're in the room, but you can't bid" — see #cardlessBox in index.php.
   with no card on file; the only thing telling them was one line under step 2,
   scrolled out of sight. This stays up, above the meter, for as long as the
   bidder is in the room on a live lot without a card. Its button is the same
   addCard() as step 2 — one payment-provider flow, two places to start it. */
function renderCardless(registered, carded, live) {
  const box = $("cardlessBox");
  if (!box) return;
  box.hidden = !(registered && !carded && live && !(me && me.barred));
  if (box.hidden && $("cardlessState")) $("cardlessState").textContent = "";
}

/* The winner's shipping address form — see #shipBox in index.php. me.won is
   true for exactly one person: the bidder who won the lot on screen. */
function renderShip() {
  const box = $("shipBox");
  if (!box) return;
  const show = !!(me && me.won);
  box.hidden = !show;
  if (!show) return;
  const f = $("shipForm"), s = me.ship;
  if (s && !f.dataset.filled) {
    ["name", "line1", "line2", "city", "region", "postal", "country", "phone", "note"].forEach((k) => {
      if (f.elements[k] && s[k] != null) f.elements[k].value = s[k];
    });
  }
  if (!f.dataset.filled) f.dataset.filled = "1";
  $("shipHead").textContent = s ? "Your shipping address" : "You won. Where should it go?";
  $("shipWhy").textContent = s
    ? "Saved — this is where it goes. Change anything and save again if it is wrong."
    : "Your shipping address, so the lot can be packed and sent. Only you can see this.";
  $("shipSave").textContent = s ? "Update address" : "Save my address";
}

function wireShip() {
  const ask = $("askAddress");
  if (ADMIN_UI && ask) ask.addEventListener("click", async () => {
    ask.disabled = true;
    try {
      const r = await Api.post("ask_address", {});
      setStatus("askAddressStatus", r.sent ? `Sent to ${r.to}.` : `Could not send to ${r.to} — mail() refused it.`, !r.sent);
    } catch (e) { setStatus("askAddressStatus", e.message, true); }
    finally { ask.disabled = false; }
  });
  const f = $("shipForm");
  if (!f) return;
  f.addEventListener("submit", async (e) => {
    e.preventDefault();
    const data = { token: myToken };
    ["name", "line1", "line2", "city", "region", "postal", "country", "phone", "note"].forEach((k) => {
      data[k] = f.elements[k] ? f.elements[k].value : "";
    });
    const btn = $("shipSave"); btn.disabled = true;
    try {
      const r = await Api.post("ship_address", data);
      if (me) me.ship = r.ship;
      renderShip();
      $("shipDone").textContent = "Saved. Thank you.";
      $("shipDone").hidden = false;
      toast("Address saved.", "good");
    } catch (err) {
      toast(err.message, "bad");
    } finally {
      btn.disabled = false;
    }
  });
}

function renderBoard() {
  Board.setState({
    bidders: board,
    leaderId: lot ? lot.leader_id : null,
    priceCents: lot ? lot.current_cents : 0,
    priceText: lot ? money(lot.current_cents) : "",
    status: lot ? lot.status : "live",
    meId: me ? me.id : null,
    engine: lot ? lot.engine : "proxy",
    awaitingPay: !!(lot && lot.awaiting_pay),
  });

  // The text twin of the canvas, for anyone not looking at it.
  const leader = board.find((b) => b.id === (lot && lot.leader_id));
  $("roomText").textContent = !board.length
    ? "Nobody is in the room yet."
    : leader
      ? `${board.length} bidder${board.length === 1 ? "" : "s"} in the room. `
        + `${leader.name} is leading at ${money(lot.current_cents)}.`
      : `${board.length} bidder${board.length === 1 ? "" : "s"} in the room. No bids yet.`;
}

function renderTicker() {
  const list = $("tickerList");
  list.innerHTML = "";
  $("tickerEmpty").hidden = bids.length > 0;
  bids.forEach((b) => {
    const li = document.createElement("li");
    li.className = "ticker__row" + (b.kind === "auto" ? " ticker__row--auto" : "")
                                 + (b.kind === "bin" ? " ticker__row--bin" : "");
    const badge = b.kind === "auto" ? '<span class="ticker__tag">auto</span>'
                : b.kind === "bin"  ? '<span class="ticker__tag ticker__tag--bin">bought</span>' : "";
    li.innerHTML = `<span class="ticker__who">${escapeHtml(b.name)}${badge}</span>
                    <span class="ticker__amt">${money(b.cents)}</span>
                    <span class="ticker__when">${escapeHtml(b.at ? b.at.human : "")}</span>`;
    list.appendChild(li);
  });
}

function renderRoster() {
  const list = $("rosterList");
  list.innerHTML = "";
  $("rosterEmpty").hidden = board.length > 0;
  board.forEach((b) => {
    const li = document.createElement("li");
    li.className = "roster__row"
      + (lot && b.id === lot.leader_id ? " roster__row--lead" : "")
      + (me && b.id === me.id ? " roster__row--me" : "");
    li.innerHTML = `<img class="roster__fig" src="${figureThumb(b.spec, 30, 40)}" alt="" width="30" height="40">
      <span class="roster__name">${escapeHtml(b.name)}</span>
      <span class="roster__meta">${b.bids} bid${b.bids === 1 ? "" : "s"}</span>
      ${b.ready ? "" : "<span class=\"roster__nocard\">can't bid: no card</span>"}
      ${lot && b.id === lot.leader_id ? '<span class="roster__lead">leading</span>' : ""}`;
    list.appendChild(li);
  });
}

async function renderLedger() {
  try {
    const h = API_MODE === "demo" ? { lots: [] } : await Api.get("history");
    const body = $("ledgerBody");
    body.innerHTML = "";
    $("ledgerEmpty").hidden = (h.lots || []).length > 0;
    (h.lots || []).forEach((r) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(r.code)} — ${escapeHtml(r.title)}</td>
        <td>${escapeHtml(r.when ? r.when.human : "")}</td>
        <td>${r.hammer
              ? escapeHtml(r.hammer) + (r.awaiting_pay ? ' <span class="ledger__unpaid">unpaid</span>' : "")
              : '<span class="muted">unsold</span>'}</td>
        <td>${r.winner ? escapeHtml(r.winner) : '<span class="muted">—</span>'}</td>
        <td>${r.bid_count}${Number(r.extensions) ? ` <span class="muted">(+${r.extensions})</span>` : ""}</td>`;
      body.appendChild(tr);
    });
  } catch (e) { /* the ledger is decoration; never let it break the room */ }
}

function renderAll() {
  renderMeter();
  renderLotCard();
  renderBidBox();
  renderBoard();
  renderTicker();
  renderRoster();
  syncSteps();
  if (ADMIN_UI) renderAdmin();
}

/* ------------------------------------------------------------------- data */

/* The other lots: a strip under the title, shown only when there is more than
   one lot to choose between. Each chip is a link to that lot's own page (on
   admin.php it stays on admin.php, so the drawer follows). */
function renderLotSwitch(lots) {
  const el = document.getElementById("lotSwitch");
  if (!el) return;
  const live = lots.filter((l) => l.status === "live");
  const show = live.length > 1 || (live.length >= 1 && (!lot || lot.status !== "live"));
  el.hidden = !show;
  if (!show) { el.innerHTML = ""; return; }
  const esc = pwEsc;
  el.innerHTML = `<span class="lotswitch__label">${live.length} running</span>` + lots.map((l) => {
    const here = lot && l.code === lot.code;
    const state = l.status === "live" ? (l.ends && l.ends.human ? "ends " + l.ends.human : "live") : "closed";
    return `<a class="lotswitch__chip${here ? " is-here" : ""}${l.status !== "live" ? " is-done" : ""}" href="${location.pathname}?lot=${encodeURIComponent(l.code)}"${here ? ' aria-current="page"' : ""}>`
      + `<b>${esc(l.title)}</b><span>${esc(l.code)} · $${(l.price / 100).toFixed(2)} · ${l.bids} bid${l.bids === 1 ? "" : "s"} · ${esc(state)}</span></a>`;
  }).join("");
}

async function loadCurrent() {
  const d = API_MODE === "demo" ? Demo.current() : await Api.get("current");
  serverSkew = d.now * 1000 - Date.now();

  const lotChanged = !lot || !d.lot || lot.code !== d.lot.code;
  lot = d.lot;
  if (lot && !LOT_CODE) LOT_CODE = lot.code;
  renderLotSwitch(d.lots || []);
  const peb = document.getElementById("poolEditBlock");
  if (peb) {
    peb.hidden = !(lot && lot.status === "live");
    if (lot) document.getElementById("poolEditHead").textContent = `Change what bidders can hold on ${lot.code} (already open)`;
  }
  board = d.board || [];
  bids = d.bids || [];
  winner = d.winner || null;
  /* The server sends this lot's item pool as a flat list of slugs. figures.js
     reads a pool as an OBJECT with an `items` array — itemsInPool(), which
     buildPresetRow() and presetSpec() both go through — so handing it the bare
     array meant `pool.items` was undefined, itemsInPool() fell through to "no
     restriction", and the picker offered every item in the catalog including
     the three marked restricted.
     Two things were wrong at once, and they hid each other: the picker showed
     items this lot does not offer, and register() on the server coerced any
     such choice with oneOf(lotPool(...)) — so a bidder could pick the RPG,
     save, and silently be given something else. Which is the exact failure
     figures.js's own comment on presetSpec() warns about. */
  const newPool = d.pool ? { items: d.pool } : null;

  if (lotChanged) {
    Board.reset();
    closedShown = false;
    seenBidId = 0;
    loadToken();
    me = null;
  }
  if (JSON.stringify(newPool) !== JSON.stringify(pool)) {
    pool = newPool;
    if (!itemsInPool(pool).some((i) => i.id === mySpec.item)) {
      mySpec.item = itemsInPool(pool)[0].id;
    }
    buildControls();
    syncBuilder();
  }

  // Refreshed EVERY time, not only when it is missing. Whether this bidder has
  // a card, what their maximum is and whether they have been barred are all
  // server state that changes without this tab doing anything — a stale `me`
  // is how the bid box stays greyed out after the payment provider has already saved a card.
  if (myToken) await loadMe();

  // Animate anything that happened since the last look, oldest first, so a
  // burst of three bids plays as three paddles rather than one.
  const fresh = bids.filter((b) => b.id > seenBidId).sort((a, b) => a.id - b.id);
  if (seenBidId > 0) fresh.forEach((b) => Board.flashBid(b.bidder, money(b.cents)));
  if (bids.length) seenBidId = Math.max(seenBidId, ...bids.map((b) => b.id));

  renderAll();

  if (lot && lot.status !== "live" && !closedShown) {
    closedShown = true;
    Board.hammer(winner ? (lot.awaiting_pay ? "unpaid" : "sold") : "passed");
    if (winner) {
      const mine = !!(me && winner.id === me.id);
      // Never claim the card was charged unless the lot actually settled.
      // This line was the worst of the lot: it told the winner they had
      // been charged at the same moment the payment provider returned a 402 on the
      // off-session PaymentIntent.
      toast(
        mine
          ? (lot.awaiting_pay
              ? `You won it at ${money(winner.cents)} — but your card did not go through.`
              : `You won it at ${money(winner.cents)} — your card has been charged.`)
          : (lot.awaiting_pay
              ? `${winner.name} took it at ${money(winner.cents)} — payment pending.`
              : `${winner.name} took it at ${money(winner.cents)}.`),
        mine && !lot.awaiting_pay ? "good" : (lot.awaiting_pay ? "bad" : ""));
    } else {
      toast(lot.bid_count ? "Closed below the reserve — it did not sell." : "Closed with no bids.");
    }
    renderLedger();
  }
}

async function loadMe() {
  if (!myToken) { me = null; return; }
  try {
    const d = API_MODE === "demo" ? Demo.me(myToken) : await Api.post("me", { token: myToken });
    me = d.bidder;
    if (me && me.spec) { mySpec = { ...mySpec, ...me.spec }; syncBuilder(); }
    if (me) {
      if ($("bidderName")) $("bidderName").value = me.name;
      if ($("bidderEmail")) $("bidderEmail").value = me.email;
    }
  } catch (e) { me = null; }
}

/* ------------------------------------------------------------------- poll */

async function poll() {
  clearTimeout(pollTimer);
  try {
    const p = API_MODE === "demo" ? Demo.pulse() : await Api.get("pulse");
    serverSkew = p.now * 1000 - Date.now();
    if (p.sig !== lastSig) {
      lastSig = p.sig;
      await loadCurrent();
    }
  } catch (e) { /* a dropped poll is not worth telling anyone about */ }
  const secs = secondsLeft();
  const hot = secs !== null && secs <= HOT_UNDER && lot && lot.status === "live";
  pollTimer = setTimeout(poll, hot ? POLL_HOT : POLL_IDLE);
}

/* The clock ticks locally between polls so it counts down smoothly rather than
   jumping four seconds at a time. It never DECIDES anything — when it reaches
   zero it just asks the server, which is the only thing entitled to say the
   lot is over. */
function tick() {
  if (lot && lot.status === "live") {
    const secs = secondsLeft();
    $("clock").textContent = clockText(secs);
    $("clock").classList.toggle("is-hot", secs !== null && secs <= HOT_UNDER);
    const pct = secs === null ? 100 : Math.max(0, Math.min(100, (secs / 600) * 100));
    $("clockFill").style.width = pct + "%";
    if (secs !== null && secs <= 0) poll();
  }
  requestAnimationFrame(() => setTimeout(tick, 250));
}

/* ---------------------------------------------------------------- actions */

async function joinRoom() {
  const name = $("bidderName").value.trim();
  const email = $("bidderEmail").value.trim();
  if (name.length < 2) { $("joinHint").textContent = "Give a name for the board."; return; }
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { $("joinHint").textContent = "That email does not look right."; return; }

  $("joinRoom").disabled = true;
  try {
    /* The token goes with it whenever this browser has one. That is what
       tells register() the person editing this row is the person who owns it:
       an email address is typed into a public form and proves nothing, so
       without the token the server emails the link instead of handing it over
       and this browser is told nothing about that bidder. */
    const payload = { name, email, hat: mySpec.hat, build: mySpec.build, shoes: mySpec.shoes, item: mySpec.item };
    if (myToken) payload.token = myToken;
    const d = API_MODE === "demo" ? Demo.register(payload) : await Api.post("register", payload);
    if (d && d.token && !payload.token && window.pwTrack) window.pwTrack("sign_up", { method: "auction", lot: lot ? lot.code : "" });

    if (d && d.recovered) {
      $("joinHint").textContent = d.message
        || "That address is already on the floor. Check your email for the link back in.";
      toast("Link emailed.", "good");
      return;
    }

    saveToken(d.token);
    me = d.bidder;
    $("joinHint").textContent = "";
    await loadCurrent();
    toast(me.has_card ? "You are on the floor." : "You are on the floor — now put a card down.");
    if (!me.has_card) $("stepTwo").scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block: "center" });
  } catch (e) {
    $("joinHint").textContent = e.message;
  } finally {
    $("joinRoom").disabled = false;
  }
}

async function addCard() {
  $("addCard").disabled = true;
  if ($("cardlessAdd")) $("cardlessAdd").disabled = true;
  $("cardState").textContent = "Opening the payment provider…";
  if ($("cardlessState")) $("cardlessState").textContent = "Opening the payment provider…";
  try {
    if (API_MODE === "demo") {
      Demo.card(myToken);
      await loadCurrent();
      toast("Card attached (demo — no card was involved).");
      return;
    }
    const d = await Api.post("setup_card", { token: myToken });
    location.href = d.url;
  } catch (e) {
    $("cardState").textContent = e.message;
    $("addCard").disabled = false;
    if ($("cardlessState")) $("cardlessState").textContent = e.message;
    if ($("cardlessAdd")) $("cardlessAdd").disabled = false;
  }
}

async function placeBid() {
  const cents = toCents($("bidAmount").value);
  if (cents === null) { toast("That is not an amount.", "bad"); return; }
  if (cents < lot.min_bid_cents) {
    toast(`${lot.engine === "proxy" ? "Set" : "Bid"} at least ${money(lot.min_bid_cents)}.`, "bad");
    return;
  }
  $("placeBid").disabled = true;
  try {
    const d = API_MODE === "demo" ? Demo.bid(myToken, cents)
                                  : await Api.post("bid", { token: myToken, amount: cents / 100 });
    if (window.pwTrack) window.pwTrack("place_bid", { lot: lot ? lot.code : "", value: cents / 100, currency: "USD" });
    lastSig = null;                       // force a full refresh, do not wait for the poll
    await loadCurrent();
    if (d.extended) toast("Bid taken — and the close moved back. Soft close is on.", "good");
    else if (d.leading) toast(`You are leading at ${money(d.price)}.`, "good");
    else toast(`Outbid already — it is at ${money(d.price)}.`, "bad");
    if (lot) $("bidAmount").value = (lot.min_bid_cents / 100).toFixed(2);
  } catch (e) {
    toast(e.message, "bad");
    lastSig = null;
    await loadCurrent();
  } finally {
    syncSteps();
  }
}

async function buyNow() {
  const price = lot.bin_cents !== null ? money(lot.bin_cents) : "the buy-it-now price";
  if (!confirm(`Take this lot now at ${price}? This ends the auction immediately and charges your card.`)) return;
  $("buyNow").disabled = true;
  try {
    if (API_MODE === "demo") Demo.buyNow(myToken);
    else await Api.post("buy_now", { token: myToken });
    lastSig = null;
    await loadCurrent();
  } catch (e) {
    toast(e.message, "bad");
    $("buyNow").disabled = false;
  }
}

/* ================================================================ ADMIN === */

let adminData = null;

function needToken() {
  /* admin.php hands the token to the page now, because getting here already
     meant passing HTTP Basic. The prompt stays underneath for the case where
     index.php is opened directly with a drawer somehow present, and for any
     install where ADMIN_TOKEN is not readable at render time. */
  if (typeof window.AUC_ADMIN_TOKEN === "string" && window.AUC_ADMIN_TOKEN) {
    return window.AUC_ADMIN_TOKEN;
  }
  let t = sessionStorage.getItem("auc_admin_token");
  if (!t) {
    t = prompt("Paste ADMIN_TOKEN from config.php. It stays in this tab only.");
    if (!t) return null;
    sessionStorage.setItem("auc_admin_token", t.trim());
  }
  return sessionStorage.getItem("auc_admin_token");
}

async function loadAdmin() {
  if (!ADMIN_UI || !needToken()) return;
  try {
    adminData = await Api.get("admin_state");
    fillAdminForm();
    renderAdmin();
  } catch (e) {
    toast(e.message, "bad");
    if (/not allowed/i.test(e.message)) sessionStorage.removeItem("auc_admin_token");
  }
}

/** The live lot's settings, into the form, once — not on every poll, or an
    operator typing a reserve would have it snatched back mid-keystroke. */
function fillAdminForm() {
  if (!adminData || !adminData.lot) return;
  const l = adminData.lot, r = adminData.raw;
  const set = (id, v) => { const e = $(id); if (e && document.activeElement !== e) e.value = v; };
  set("aTitle", l.title);
  set("aBlurb", l.blurb || "");
  set("aOpen", (r.open_cents / 100).toFixed(2));
  set("aInc", (r.increment_cents / 100).toFixed(2));
  set("aReserve", r.reserve_cents === null ? "" : (r.reserve_cents / 100).toFixed(2));
  set("aBin", r.bin_cents === null ? "" : (r.bin_cents / 100).toFixed(2));
  set("aSnipeWindow", r.antisnipe_window);
  set("aSnipeExtend", r.antisnipe_extend);
  if ($("aBinMode")) $("aBinMode").value = r.bin_mode;
  if ($("aEngine")) $("aEngine").value = r.engine;
  if ($("aBinVisible")) $("aBinVisible").checked = l.bin_visible;
  if ($("aSnipe")) $("aSnipe").checked = r.antisnipe;
  if ($("aOpen")) $("aOpen").disabled = l.bid_count > 0;
  if ($("aEngine")) $("aEngine").disabled = l.bid_count > 0;
}

function renderAdmin() {
  if (!ADMIN_UI || !adminData) return;
  const l = adminData.lot;
  $("adminLotLine").textContent = l
    ? `${l.code} — ${l.title} · ${l.status} · ${money(l.current_cents)} · ${l.bid_count} bids`
    : "No lot open.";

  const shots = $("adminShots");
  shots.innerHTML = "";
  ((l && l.photos) || []).forEach((p) => {
    const d = document.createElement("div");
    d.className = "shot shot--admin";
    d.innerHTML = `<img src="${escapeHtml(p.url)}" alt=""><button type="button" class="shot__x"
                     data-id="${escapeHtml(p.id)}" title="Remove">×</button>`;
    d.querySelector("button").addEventListener("click", async (ev) => {
      try { await Api.post("delete_photo", { id: ev.target.dataset.id }); await loadAdmin(); lastSig = null; }
      catch (e) { toast(e.message, "bad"); }
    });
    shots.appendChild(d);
  });

  /* The clip, with the same x the photographs have. Guarded: this block is
     new, and an index.php that predates it has no #adminClip — an unguarded
     innerHTML on null here would abort renderAdmin() and take the whole
     */
  const clipBox = $("adminClip");
  if (clipBox) {
    const clip = (l && l.video) || null;
    clipBox.innerHTML = "";
    if (clip && clip.url) {
      const d = document.createElement("div");
      d.className = "shot shot--admin";
      d.innerHTML = `<video src="${escapeHtml(clip.url)}"${clip.poster ? ` poster="${escapeHtml(clip.poster)}"` : ""}
                            muted playsinline preload="metadata"></video>
                     <button type="button" class="shot__x" title="Remove">×</button>
                     <figcaption class="muted">${clip.bytes ? escapeHtml(prettyBytes(clip.bytes)) : "clip"}</figcaption>`;
      d.querySelector("button").addEventListener("click", async () => {
        if (!confirm("Remove the lot video?")) return;
        try {
          await Api.post("delete_lot_video", {});
          setStatus("lotVideoStatus", "Removed.", false);
          lastSig = null;
          await loadAdmin();
          await loadCurrent();
        } catch (e) { setStatus("lotVideoStatus", e.message, true); }
      });
      clipBox.appendChild(d);
    }
    const hint = $("lotVideoHint");
    if (hint) {
      const lim = l && l.video_limit;
      hint.textContent = lim
        ? `This server accepts up to ${prettyBytes(lim)} in one upload.`
        : "api.php on the server does not have the video route yet \u2014 upload it to switch this on.";
    }
  }

  const tb = $("adminBidders");
  tb.innerHTML = "";
  (adminData.bidders || []).forEach((b) => {
    const tr = document.createElement("tr");
    tr.innerHTML = `<td>${escapeHtml(b.display_name)}<br><span class="muted">${escapeHtml(b.email)}</span></td>
      <td>${Number(b.ready) ? escapeHtml((b.card_brand || "card") + " ••" + (b.card_last4 || "")) : '<span class="bad">none</span>'}</td>
      <td>${b.bids}</td>
      <td>${b.max_cents === null ? "—" : money(Number(b.max_cents))}</td>
      <td><button type="button" class="ghost-btn ghost-btn--small" data-bar="${b.id}" data-on="${Number(b.barred) ? 0 : 1}">
        ${Number(b.barred) ? "Unbar" : "Bar"}</button></td>`;
    tr.querySelector("button").addEventListener("click", async (ev) => {
      const el = ev.currentTarget;
      try {
        await Api.post("bar_bidder", { bidder_id: Number(el.dataset.bar), barred: el.dataset.on === "1" });
        await loadAdmin();
      } catch (e) { toast(e.message, "bad"); }
    });
    tb.appendChild(tr);
  });

  const bl = $("adminBids");
  bl.innerHTML = "";
  (adminData.bids || []).forEach((b) => {
    const tr = document.createElement("tr");
    tr.innerHTML = `<td>${escapeHtml(b.at ? b.at.human : "")}</td><td>${escapeHtml(b.name)}</td>
                    <td>${money(b.cents)}</td><td>${escapeHtml(b.kind)}</td>`;
    bl.appendChild(tr);
  });

  /* Winner & shipping — guarded like the clip block: an older index.php has
     no #adminWinner. */
  const wb = $("adminWinBlock");
  if (wb) {
    const w = adminData.winner;
    wb.hidden = !w;
    if (w) {
      const s = w.ship;
      const addr = s
        ? [s.name, s.line1, s.line2, `${s.city}${s.region ? ", " + s.region : ""} ${s.postal}`, s.country,
           s.phone ? "Phone: " + s.phone : "", s.note ? "Note: " + s.note : ""].filter(Boolean).map(escapeHtml).join("<br>")
        : '<span class="bad">No address yet.</span> Send the link below if they have not seen it.';
      $("adminWinner").innerHTML = `<strong>${escapeHtml(w.name)}</strong> · ${escapeHtml(w.email)} · ${money(w.cents)}`
        + `<div class="shipaddr">${addr}</div>`;
      $("askAddress").textContent = s ? "Email the winner the address link again" : "Email the winner the address link";
    }
  }

  const pl = $("adminPayments");
  pl.innerHTML = "";
  (adminData.payments || []).forEach((p) => {
    const tr = document.createElement("tr");
    const note = p.recovery_url
      ? `<a href="${escapeHtml(p.recovery_url)}" target="_blank" rel="noopener">recovery link</a>`
      : escapeHtml(p.last_error || "");
    tr.innerHTML = `<td>${escapeHtml(p.kind)}</td><td>${money(Number(p.amount_cents))}</td>
                    <td class="${p.status === "succeeded" ? "ok" : p.status === "open" ? "" : "bad"}">${escapeHtml(p.status)}</td>
                    <td>${note}</td>`;
    pl.appendChild(tr);
  });
}

/* The item pool picker on the new-lot form. */
let poolDraft = new Set(defaultPoolItems());

function buildPoolPicker() {
  if (!ADMIN_UI || !$("poolGroups")) return;
  const wrap = $("poolGroups");
  wrap.innerHTML = "";
  ITEM_GROUPS.forEach((groupName) => {
    const inGroup = ITEMS.filter((i) => i.group === groupName);
    const group = document.createElement("div");
    group.className = "pool__group";
    const top = document.createElement("div");
    top.className = "pool__grouptop";
    top.innerHTML = `<span class="pool__groupname">${escapeHtml(groupName)}</span>`;
    const all = document.createElement("button");
    all.type = "button";
    all.className = "pool__all";
    all.textContent = "All / none";
    all.addEventListener("click", () => {
      const on = inGroup.every((i) => poolDraft.has(i.id));
      inGroup.forEach((i) => (on ? poolDraft.delete(i.id) : poolDraft.add(i.id)));
      syncPoolPicker();
    });
    top.appendChild(all);
    group.appendChild(top);
    const row = document.createElement("div");
    row.className = "pool__row";
    inGroup.forEach((it) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "pool__btn" + (it.restricted ? " pool__btn--restricted" : "");
      b.dataset.pool = it.id;
      b.textContent = it.label;
      b.addEventListener("click", () => {
        poolDraft.has(it.id) ? poolDraft.delete(it.id) : poolDraft.add(it.id);
        syncPoolPicker();
      });
      row.appendChild(b);
    });
    group.appendChild(row);
    wrap.appendChild(group);
  });
  syncPoolPicker();
}

function syncPoolPicker() {
  if (!$("poolGroups")) return;
  document.querySelectorAll("[data-pool]").forEach((b) =>
    b.setAttribute("aria-pressed", poolDraft.has(b.dataset.pool)));
  if ($("poolCount")) $("poolCount").textContent = `${poolDraft.size} of ${ITEMS.length} on`;
}

function wireAdmin() {
  if (!ADMIN_UI) return;

  $("openAdmin")?.addEventListener("click", async () => {
    $("drawer").hidden = false;
    await loadAdmin();
  });
  $("closeAdmin").addEventListener("click", () => { $("drawer").hidden = true; });

  $("runChecks").addEventListener("click", async () => {
    const ul = $("checkList");
    ul.innerHTML = "<li class='preflight__row preflight__row--muted'>Checking…</li>";
    try {
      const d = await Api.get("selfcheck");
      ul.innerHTML = "";
      d.checks.forEach((c) => {
        const li = document.createElement("li");
        // The tick/cross is drawn by CSS from the state class, not written in
        // here — two sources for one fact is how they end up disagreeing.
        li.className = "preflight__row" + (c.ok ? "" : " preflight__row--bad");
        li.innerHTML = `<span>${escapeHtml(c.label)}</span>`
          + (c.why ? `<span class="preflight__why">${escapeHtml(c.why)}</span>` : "");
        ul.appendChild(li);
      });
    } catch (e) { ul.innerHTML = `<li class="preflight__row preflight__row--bad">${escapeHtml(e.message)}</li>`; }
  });

  /* Kept as a name because a dozen call sites below use it; it is now the
     module-scope, null-safe one. */
  const say = setStatus;

  $("saveLot").addEventListener("click", async () => {
    try {
      await Api.post("update_lot", {
        title: $("aTitle").value,
        blurb: $("aBlurb").value,
        open_bid: $("aOpen").disabled ? undefined : $("aOpen").value,
        increment: $("aInc").value,
        reserve: $("aReserve").value,
        bin: $("aBin").value,
        bin_visible: $("aBinVisible").checked,
        bin_mode: $("aBinMode").value,
        engine: $("aEngine").disabled ? undefined : $("aEngine").value,
        antisnipe: $("aSnipe").checked,
        antisnipe_window: Number($("aSnipeWindow").value),
        antisnipe_extend: Number($("aSnipeExtend").value),
        extend_minutes: Number($("aExtend").value || 0),
      });
      $("aExtend").value = "";
      say("lotStatus", "Saved.", false);
      lastSig = null;
      await loadAdmin();
      await loadCurrent();
    } catch (e) { say("lotStatus", e.message, true); }
  });

  $("photoUpload").addEventListener("click", async () => {
    const files = $("photoInput").files;
    if (!files || !files.length) { say("photoStatus", "Pick some files first.", true); return; }
    const fd = new FormData();
    [...files].forEach((f) => fd.append("photos[]", f));
    try {
      const d = await Api.post("upload_photo", fd, true);
      say("photoStatus", `${d.saved} uploaded.` + (d.skipped.length ? " Skipped: " + d.skipped.join("; ") : ""),
          d.skipped.length > 0);
      $("photoInput").value = "";
      lastSig = null;
      await loadAdmin();
      await loadCurrent();
    } catch (e) { say("photoStatus", e.message, true); }
  });

  if ($("lotVideoUpload")) {
    $("lotVideoUpload").addEventListener("click", async () => {
      const f = $("lotVideoInput").files && $("lotVideoInput").files[0];
      if (!f) { setStatus("lotVideoStatus", "Pick a clip first.", true); return; }

      /* Checked here as well as on the server, because the server-side check
         is the one that CANNOT run: a body over post_max_size is discarded
         before PHP sees it, so a too-big file would otherwise spend two
         minutes uploading and then report "no file arrived". */
      /* No video_limit in the payload means api.php on the server predates the
         video and has no upload_lot_video route — the POST would come back
         "Unknown action.", which tells the operator nothing about what to do.
         Say the actual thing instead. This exact confusion cost an afternoon
         was not. */
      const lim = (lot && lot.video_limit) || 0;
      if (!lim) {
        setStatus("lotVideoStatus",
          "api.php on the server does not have the video route yet \u2014 upload the new api.php "
          + "and this will work. Nothing was sent.", true);
        return;
      }
      if (f.size > lim) {
        setStatus("lotVideoStatus", `That clip is ${prettyBytes(f.size)}; this server takes ${prettyBytes(lim)}.`, true);
        return;
      }
      if (f.type && f.type !== "video/mp4" && f.type !== "video/quicktime") {
        setStatus("lotVideoStatus", "MP4 is the one every phone plays without a fallback.", true);
        return;
      }

      const fd = new FormData();
      fd.append("video", f, f.name);
      setStatus("lotVideoStatus", `Uploading ${prettyBytes(f.size)}…`, false);
      $("lotVideoUpload").disabled = true;
      try {
        await Api.post("upload_lot_video", fd, true);
        setStatus("lotVideoStatus", "Uploaded.", false);
        $("lotVideoInput").value = "";
        lastSig = null;
        await loadAdmin();
        await loadCurrent();
      } catch (e) {
        setStatus("lotVideoStatus", e.message, true);
      } finally {
        $("lotVideoUpload").disabled = false;
      }
    });
  }

  $("closeNow").addEventListener("click", async () => {
    if (!confirm("Drop the hammer now? The standing high bidder wins and is charged.")) return;
    try { await Api.post("close_lot", {}); say("endStatus", "Closed.", false); lastSig = null; await loadCurrent(); await loadAdmin(); }
    catch (e) { say("endStatus", e.message, true); }
  });

  $("cancelLot").addEventListener("click", async () => {
    if (!confirm("Cancel this lot? Nobody wins, nobody is charged, and every bidder is emailed.")) return;
    try { await Api.post("cancel_lot", {}); say("endStatus", "Cancelled.", false); lastSig = null; await loadCurrent(); await loadAdmin(); }
    catch (e) { say("endStatus", e.message, true); }
  });

  $("retryCharge").addEventListener("click", async () => {
    try { const d = await Api.post("retry_charge", {}); toast(d.result.ok ? "Charged." : "Still no: " + d.result.why, d.result.ok ? "good" : "bad"); await loadAdmin(); }
    catch (e) { toast(e.message, "bad"); }
  });

  $("resendNotices").addEventListener("click", async () => {
    try { await Api.post("notify", {}); toast("Notices re-sent.", "good"); }
    catch (e) { toast(e.message, "bad"); }
  });

  $("openLot").addEventListener("click", async () => {
    try {
      const opened = await Api.post("new_lot", {
        title: $("nTitle").value,
        blurb: $("nBlurb").value,
        open_bid: $("nOpen").value,
        increment: $("nInc").value,
        reserve: $("nReserve").value,
        bin: $("nBin").value,
        bin_visible: $("nBinVisible").checked,
        bin_mode: $("nBinMode").value,
        engine: $("nEngine").value,
        antisnipe: $("nSnipe").checked,
        antisnipe_window: Number($("nSnipeWindow").value),
        antisnipe_extend: Number($("nSnipeExtend").value),
        hours: Number($("nHours").value),
        items: [...poolDraft],
      });
      say("newLotStatus", "Open. Upload the photographs next.", false);
      /* Other lots may still be running — go to the one just opened. */
      if (opened && opened.lot && opened.lot.code) {
        LOT_CODE = opened.lot.code;
        history.replaceState({}, "", location.pathname + "?lot=" + LOT_CODE);
      }
      lastSig = null;
      await loadCurrent();
      await loadAdmin();
    } catch (e) { say("newLotStatus", e.message, true); }
  });

  buildPoolPicker();
}

/* ================================================================= DEMO === */
/* Enough of a server to see the room work with nothing configured: one lot,
   three bots who bid back, and a card that is attached by saying so. It shares
   NO code with api.php on purpose — a demo that shares the engine cannot show
   you the engine is wrong. Compare its behaviour against the real one; where
   they differ, api.php is right. */

const Demo = (() => {
  const now = () => Math.floor(Date.now() / 1000);
  let st = null;

  function init() {
    st = {
      code: "AU0001", title: "Demo lot — a boxed thing", blurb:
        "This is demo mode: no database, no payment provider, no money. Three bots will bid against you.",
      status: "live", engine: "proxy",
      open: 1000, inc: 100, reserve: 4000, bin: 12000, binVisible: true, binMode: "until_first_bid",
      antisnipe: true, window: 60, extend: 60, extensions: 0,
      ends: now() + 480, current: 0, count: 0, leader: null, winner: null,
      bidders: [], bids: [], seq: 1, botTimer: null,
    };
    ["Rook", "Marla", "Dent"].forEach((n, i) => {
      st.bidders.push({
        id: 900 + i, name: n, token: "bot" + i, email: n + "@example.com",
        spec: randomSpec(null), ready: true, barred: false, max: [6500, 9000, 4500][i],
      });
    });
    st.botTimer = setInterval(botTurn, 6000);
  }

  function pub() {
    return {
      code: st.code, title: st.title, blurb: st.blurb, status: st.status, engine: st.engine,
      open_cents: st.open, current_cents: st.current, increment_cents: st.inc,
      min_bid_cents: st.count === 0 ? st.open : st.current + st.inc,
      bid_count: st.count, has_reserve: st.reserve !== null,
      reserve_met: st.reserve === null || st.current >= st.reserve,
      bin_open: st.status === "live" && st.bin !== null && (st.binMode === "always" || st.count === 0) && st.current < st.bin,
      bin_cents: st.binVisible ? st.bin : null, bin_visible: st.binVisible,
      antisnipe: st.antisnipe, antisnipe_window: st.window, antisnipe_extend: st.extend,
      extensions: st.extensions,
      starts_at: null,
      ends_at: { epoch: st.ends, human: new Date(st.ends * 1000).toLocaleString() },
      ended_at: null, leader_id: st.leader, sold_via: st.winner ? "bid" : null, photos: [],
      video: null, video_limit: 0,
    };
  }

  function place(bidderId, max, kind = "bid") {
    const B = st.bidders.find((b) => b.id === bidderId);
    if (!B) return { error: "no bidder" };
    const lead = st.leader === null ? null : st.bidders.find((b) => b.id === st.leader);
    const leadMax = lead ? lead.max || 0 : 0;
    const add = (who, amt, mx, k) => {
      st.bids.unshift({ id: st.seq++, bidder: who, name: st.bidders.find((b) => b.id === who).name,
                        cents: amt, kind: k, at: { human: new Date().toLocaleTimeString() } });
      st.count++;
    };
    if (st.count === 0) {
      if (max < st.open) return { error: "The opening bid is " + money(st.open) + "." };
      B.max = max; add(bidderId, st.open, max, kind); st.current = st.open; st.leader = bidderId;
    } else if (st.leader === bidderId) {
      if (max <= leadMax) return { error: "Your maximum is already " + money(leadMax) + "." };
      B.max = max; add(bidderId, st.current, max, kind);
    } else if (max > leadMax) {
      if (max < st.current + st.inc) return { error: "Bid at least " + money(st.current + st.inc) + "." };
      B.max = max;
      st.current = Math.min(max, leadMax + st.inc);
      add(bidderId, st.current, max, kind); st.leader = bidderId;
    } else {
      if (max < st.current + st.inc) return { error: "Bid at least " + money(st.current + st.inc) + "." };
      B.max = max; add(bidderId, max, max, kind);
      st.current = Math.min(leadMax, max + st.inc);
      add(st.leader, st.current, leadMax, "auto");
    }
    let extended = false;
    if (st.antisnipe && st.ends - now() <= st.window) { st.ends = now() + st.extend; st.extensions++; extended = true; }
    return { ok: true, leading: st.leader === bidderId, price: st.current, extended, lot: pub() };
  }

  function botTurn() {
    if (!st || st.status !== "live") return;
    if (st.ends - now() <= 0) return close();
    if (!st.count) return;
    const bot = st.bidders.filter((b) => b.id >= 900 && b.id !== st.leader && (b.max || 0) > st.current + st.inc);
    if (!bot.length || Math.random() > 0.55) return;
    const who = bot[Math.floor(Math.random() * bot.length)];
    place(who.id, Math.min(who.max, st.current + st.inc * (1 + Math.floor(Math.random() * 3))));
  }

  function close() {
    st.status = "ended";
    clearInterval(st.botTimer);
    if (st.leader !== null && (st.reserve === null || st.current >= st.reserve)) {
      const b = st.bidders.find((x) => x.id === st.leader);
      st.winner = { id: b.id, name: b.name, cents: st.current, spec: b.spec };
    }
  }

  return {
    current() {
      if (!st) init();
      if (st.status === "live" && st.ends - now() <= 0) close();
      return {
        lot: pub(), now: now(),
        board: st.bidders.map((b) => ({ id: b.id, name: b.name, spec: b.spec, ready: b.ready,
                                        barred: b.barred, bids: st.bids.filter((x) => x.bidder === b.id).length,
                                        best_cents: null })),
        bids: st.bids.slice(0, 40), winner: st.winner, pool: null,
      };
    },
    pulse() {
      if (!st) init();
      if (st.status === "live" && st.ends - now() <= 0) close();
      return { sig: [st.status, st.current, st.count, st.bidders.length,
                     st.bidders.filter((b) => b.ready).length, st.ends, st.extensions].join(":"), now: now() };
    },
    register(p) {
      /* Demo has no mailbox and one identity, so there is nothing to recover
         and nothing to freeze. Kept in step with the real one only in shape:
         it returns { token, bidder } exactly as the live path does. */
      if (!st) init();
      let b = st.bidders.find((x) => x.email === p.email);
      if (!b) {
        b = { id: st.bidders.length + 1, name: p.name, email: p.email, token: "you" + st.bidders.length,
              spec: {}, ready: false, barred: false, max: 0 };
        st.bidders.push(b);
      }
      b.name = p.name;
      b.spec = { hat: p.hat, build: p.build, shoes: p.shoes, item: p.item };
      return { token: b.token, bidder: this.me(b.token).bidder };
    },
    me(token) {
      if (!st) return { bidder: null };
      const b = st.bidders.find((x) => x.token === token);
      if (!b) return { bidder: null };
      return { bidder: { id: b.id, name: b.name, email: b.email, spec: b.spec, has_card: b.ready,
                         card_brand: b.ready ? "Demo" : null, card_last4: b.ready ? "0000" : null,
                         barred: b.barred, my_max_cents: b.max || null } };
    },
    card(token) { const b = st.bidders.find((x) => x.token === token); if (b) b.ready = true; },
    bid(token, cents) {
      const b = st.bidders.find((x) => x.token === token);
      const r = place(b.id, cents);
      if (r.error) throw new Error(r.error);
      return r;
    },
    buyNow(token) {
      const b = st.bidders.find((x) => x.token === token);
      st.current = st.bin; st.count++; st.leader = b.id;
      st.bids.unshift({ id: st.seq++, bidder: b.id, name: b.name, cents: st.bin, kind: "bin",
                        at: { human: new Date().toLocaleTimeString() } });
      close();
    },
  };
})();

/* ================================================================== BOOT === */

async function boot() {
  Board.mount($("board"));
  wireLightbox();
  mySpec = randomSpec(null);
  buildControls();
  syncBuilder();

  $("randomise").addEventListener("click", () => { mySpec = randomSpec(pool); syncBuilder(); });
  $("joinRoom").addEventListener("click", joinRoom);
  $("addCard").addEventListener("click", addCard);
  if ($("cardlessAdd")) $("cardlessAdd").addEventListener("click", addCard);
  $("placeBid").addEventListener("click", placeBid);
  $("buyNow").addEventListener("click", buyNow);
  $("bidAmount").addEventListener("keydown", (e) => { if (e.key === "Enter" && !$("placeBid").disabled) placeBid(); });

  wireAdmin();
  wireShip();

  try {
    await loadCurrent();
  } catch (e) {
    $("meterStatus").textContent = "The room could not be reached. " + e.message;
  }
  renderLedger();

  /* Coming back from the payment provider. The URL says what happened, but the URL is not
     evidence — the webhook is what actually wrote the card onto the bidder, so
     all this does is refresh and let the server say. */
  const p = new URLSearchParams(location.search);

  /* A bidding link from a recovery email. Handled AFTER loadCurrent() because
     the token is stored per lot code and there is no lot code before then.
     Stripped from the URL straight away by the same replaceState the payment provider
     return uses — a token has no business sitting in the address bar where it
     gets bookmarked, screenshotted or pasted into a group chat. */
  if (p.has("t")) {
    const t = (p.get("t") || "").trim();
    const wantShip = p.has("ship");
    cleanUrl();
    if (t && lot) {
      saveToken(t);
      await loadMe();
      if (me) {
        renderAll();
        if (wantShip && me.won && $("shipBox")) {
          $("shipBox").scrollIntoView({ behavior: "smooth", block: "center" });
          const first = $("shipForm").elements.name;
          if (first && !first.value) setTimeout(() => first.focus(), 400);
        } else {
          toast("Welcome back, " + me.name + ".", "good");
        }
      } else {
        toast("That link is not for this lot.", "bad");
      }
    }
  }

  if (p.has("card")) {
    cleanUrl();
    if (p.get("card") === "1") {
      // The webhook and the redirect race. Give it a moment, then look again;
      // the poll would find it anyway, this just makes the first look land
      // after the payment provider has had time to call.
      toast("Checking your card with the payment provider…");
      await wait(1600);
      lastSig = null;
      await loadCurrent();
      toast(me && me.has_card ? "Card on file. You can bid." : "No card recorded yet — give it a few seconds and reload.",
            me && me.has_card ? "good" : "");
    } else {
      toast("Card setup was cancelled.");
    }
  }
  if (p.has("paid")) {
    cleanUrl();
    toast(p.get("paid") === "1" ? "Payment received. Thank you." : "Payment was not completed.");
  }

  tick();
  poll();
}

document.addEventListener("DOMContentLoaded", boot);

/* ---------------------------------------------------- the item-pool editor */
/* Drawer only: #poolEdit is rendered behind $IS_ADMIN and pooledit.js is not
   served to the public at all, so this is a no-op on the public page. */
(function () {
  function mountPool() {
    var host = document.getElementById("poolEdit");
    if (!host || !window.PoolEdit) return;

    window.PoolEdit.mount({
      host: host,

      /* POST for the read as well as the write. Api.get does not attach the
         admin token in every one of these apps — the raffle's does not — and
         poolEditor() sits behind requireAdmin(). One call shape that works in
         all five beats five shapes that each work in one. */
      get:  function () { return Api.post("pool_editor", {}); },
      save: function (items) { return Api.post("set_pool", { items: items }); },

      /* Every app has a global toast(); their SECOND arguments disagree (a
         kind string here, a duration there), so only the message is passed. */
      say:  function (m) { try { if (typeof toast === "function") toast(m); } catch (e) {} },

      /* Pull the page's own state again so the picker underneath matches what
         was just saved. The apps do not agree on what this is called, and a
         missing one is not a failure — the next poll would catch up anyway. */
      onSaved: function () {
        try { if (typeof refreshItemRow === "function") refreshItemRow(); } catch (e) {}
        try {
          if (typeof loadCurrent === "function") loadCurrent();
          else if (typeof refresh === "function") refresh();
        } catch (e) {}
      },
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", mountPool);
  } else {
    mountPool();
  }
})();
