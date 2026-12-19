/**
 * Chicken — the page.
 * ===================
 *
 * THE ONE THING THIS FILE HAS TO GET RIGHT
 *
 * The price falls on a clock, and the page shows it falling without asking the
 * server every second. So the arithmetic exists twice: priceNow() in api.php
 * and priceAt() below. They MUST agree, and where they cannot, the server wins.
 *
 * Both work from the same three facts (opening instant, step size, step
 * interval) and both use integer division, so they agree by construction rather
 * than by coincidence. The page's clock is corrected against the server's on
 * every poll — a phone whose clock is four minutes fast would otherwise show a
 * price four minutes into the future, which on this page means showing an amount
 * nobody can actually buy at.
 *
 * And the safety net underneath all of it: the price only ever falls. So if the
 * two ever do disagree, the server's number is the lower one, and a buyer is
 * charged less than the page promised rather than more. That asymmetry is why
 * there is no confirmation step between clicking and being charged.
 */

/* ------------------------------------------------------------------ state */

let drop = null;
let room = [];
let pool = null;
let pickerMounted = false;   // see the note where Picker.mount is called
let me = null;
let myToken = null;
let serverSkew = 0;          // ms to add to Date.now() to get the server's clock
let lastSig = null;
let squawked = false;       // one squawk per drop, per tab
let lastShownPrice = null;
let pollTimer = null;
let tickTimer = null;
let closedShown = false;
let reducedMotion = false;

const $ = (id) => document.getElementById(id);

/* --------------------------------------------------------------------- api */

const Api = {
  async get(action) {
    const r = await fetch(`api.php?action=${encodeURIComponent(action)}`, { headers: this.headers() });
    return this.unwrap(r);
  },
  async post(action, body) {
    const r = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
      method: "POST",
      headers: { "Content-Type": "application/json", ...this.headers() },
      body: JSON.stringify(body || {}),
    });
    return this.unwrap(r);
  },
  async form(action, fd) {
    const r = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
      method: "POST", headers: this.headers(), body: fd,
    });
    return this.unwrap(r);
  },
  headers() {
    return window.DRP_ADMIN_TOKEN ? { "X-Admin-Token": window.DRP_ADMIN_TOKEN } : {};
  },
  async unwrap(r) {
    let j = null;
    try { j = await r.json(); } catch (e) { /* a 500 with an HTML body */ }
    if (!r.ok || (j && j.error)) throw new Error((j && j.error) || `Request failed (${r.status})`);
    return j;
  },
};

function toast(msg, tone) {
  const t = $("toast");
  if (!t) return;
  t.hidden = false;
  t.textContent = msg;
  t.className = "toast" + (tone ? " toast--" + tone : "");
  clearTimeout(toast._t);
  toast._t = setTimeout(() => { t.hidden = true; }, 5200);
}

function setStatus(id, msg, bad) {
  const el = $(id);
  if (!el) return;
  el.hidden = false;
  el.textContent = msg;
  el.className = "stickup__status" + (bad ? " bad" : " ok");
}

/* The escaper is pwEsc in ../shared/escape.js (& < > " '), loaded first. */
const escapeHtml = pwEsc;

/** Matches money() in core.php, so the two never disagree on screen. */
function money(cents) {
  const n = Number(cents) || 0;
  const s = (n / 100).toFixed(2);
  return "$" + (s.endsWith(".00") ? s.slice(0, -3) : s).replace(/\B(?=(\d{3})+(?!\d))/, ",");
}

/** Matches prettyBytes() in core.php. */
function prettyBytes(n) {
  n = Number(n) || 0;
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + " GB";
  if (n >= 1048576)    return (n / 1048576).toFixed(1) + " MB";
  if (n >= 1024)       return Math.round(n / 1024) + " KB";
  return n + " B";
}

function sayLeft(sec) {
  sec = Math.max(0, Math.floor(sec));
  const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60), s = sec % 60;
  if (d) return `${d}d ${h}h`;
  if (h) return `${h}h ${m}m`;
  if (m) return `${m}m ${String(s).padStart(2, "0")}s`;
  return `${s}s`;
}

/* ------------------------------------------------------------- the ladder */

/** Server time in whole seconds, as best this tab can tell. */
const serverNow = () => Math.floor((Date.now() + serverSkew) / 1000);

/**
 * The price at a given instant. The twin of priceNow() in api.php.
 *
 * Math.floor on the elapsed seconds, matching PHP's intdiv, so the tick
 * boundary lands in the same place in both. Anything smoother here — easing the
 * number down, interpolating between rungs — would put the page and the server
 * on different numbers for most of every interval, and the number on the page
 * is the one somebody is deciding on.
 */
function priceAt(d, at) {
  if (!d) return null;
  if (at < d.opens_epoch) return d.start_cents;
  const step = Math.max(1, d.step_seconds);
  const ticks = Math.floor((at - d.opens_epoch) / step);
  return Math.max(d.floor_cents, d.start_cents - ticks * d.step_cents);
}

function nextTickIn(d, at) {
  if (!d) return 0;
  if (priceAt(d, at) <= d.floor_cents) return 0;
  if (at < d.opens_epoch) return d.opens_epoch - at;
  const step = Math.max(1, d.step_seconds);
  return step - ((at - d.opens_epoch) % step);
}

/* ------------------------------------------------------------------ render */

function renderPrice() {
  const el = $("priceNow"), meta = $("tickMeta");
  if (!el) return;

  if (!drop) {
    el.textContent = "—";
    if (meta) meta.textContent = "No drop is open right now.";
    renderRungs(null);
    return;
  }

  const now = serverNow();
  const live = drop.status === "live";
  // A finished drop shows what it WENT for, not what the ladder would say now.
  const price = live ? priceAt(drop, now) : drop.price_cents;
  el.textContent = money(price);

  if (live && lastShownPrice !== null && price < lastShownPrice && !reducedMotion) {
    el.classList.add("is-falling");
    setTimeout(() => el.classList.remove("is-falling"), 500);
  }
  lastShownPrice = price;

  if (meta) {
    if (!live) {
      meta.innerHTML = drop.status === "sold"
        ? `Taken by <strong>${escapeHtml(drop.taken_by_name || "somebody")}</strong>.`
        : `Reached its floor of <strong>${money(drop.floor_cents)}</strong> unclaimed.`;
    } else if (now < drop.opens_epoch) {
      meta.innerHTML = `Opens in <strong>${sayLeft(drop.opens_epoch - now)}</strong> at `
                     + `<strong>${money(drop.start_cents)}</strong>.`;
    } else if (price <= drop.floor_cents) {
      meta.innerHTML = `This is the floor. It does not get cheaper — and it closes when the clock `
                     + `runs out, in <strong>${sayLeft(drop.ends_epoch - now)}</strong>.`;
    } else {
      const next = Math.max(drop.floor_cents, price - drop.step_cents);
      meta.innerHTML = `Falls to <strong>${money(next)}</strong> in `
                     + `<strong>${sayLeft(nextTickIn(drop, now))}</strong>. `
                     + `Floor is <strong>${money(drop.floor_cents)}</strong>.`;
    }
  }
  renderSchedule(now);
  renderRungs(live ? price : null);
  syncClaim(price);
}

/**
 * One pip per price step still to come, and a wider red one for the floor.
 *
 * A count ("14 steps left") is precise and tells you nothing you can feel. A row
 * that visibly shortens is the same information in the form the decision
 * actually takes.
 */

/**
 * The scheduled panel — everything somebody needs to decide whether to come
 * back, shown only while the clock has not started.
 *
 * The relative countdown already sat in tickMeta ("Opens in 4h 12m"), which is
 * useless for planning: you cannot put "in 4h 12m" in a calendar. So the wall
 * clock goes here as well. sayTime() has been returning it in the payload all
 * along — opens_at.human is already "Sun 28 Sep, 8:00pm PDT" — it was simply
 * never rendered.
 */
function renderSchedule(now) {
  const box = $("schedBox");
  if (!box) return;

  const pending = !!drop && drop.status === "live" && now < drop.opens_epoch;
  box.hidden = !pending;
  if (!pending) return;

  const when = $("schedWhen");
  if (when) {
    /* Absolute first, relative second. The absolute one is the fact; the
       relative one is the feeling, and it is already ticking in tickMeta. */
    const t = drop.opens_at || {};
    when.textContent = (t.human || t.long || "soon") + " — " + sayLeft(drop.opens_epoch - now);
  }
  const p = $("schedPrice"); if (p) p.textContent = money(drop.start_cents);
  const f = $("schedFloor"); if (f) f.textContent = money(drop.floor_cents);
}

function renderRungs(price) {
  const row = $("rungRow");
  if (!row) return;
  row.innerHTML = "";
  if (!drop || price === null || drop.step_cents <= 0) return;
  const left = Math.floor(Math.max(0, price - drop.floor_cents) / drop.step_cents);
  const show = Math.min(left, 60);          // a very long ladder becomes a bar, not 400 pips
  for (let i = 0; i < show; i++) {
    const d = document.createElement("div");
    d.className = "tick__rung" + (i === 0 ? " tick__rung--next" : "");
    row.appendChild(d);
  }
  const f = document.createElement("div");
  f.className = "tick__rung tick__rung--floor";
  row.appendChild(f);
}

function syncClaim(price) {
  const btn = $("claimBtn"), note = $("claimNote");
  const live = !!drop && drop.status === "live" && serverNow() >= drop.opens_epoch;
  const registered = !!me;
  const carded = !!(me && me.has_card);
  const barred = !!(me && me.barred);
  const can = live && registered && carded && !barred;

  if (btn) {
    btn.disabled = !can;
    btn.textContent = live && price !== null ? `Take it at ${money(price)}` : "Take it";
  }
  if (note) {
    note.textContent =
      !drop                ? "Nothing is open."
    : drop.status === "sold"    ? `Gone at ${money(drop.taken_cents)}.`
    : drop.status === "expired" ? "It ran to the floor and nobody took it."
    : !live                ? "Not open yet."
    : !registered          ? "Stand in the room first — step 1."
    : !carded              ? "Put a card down first — step 2. A claim is charged immediately."
    : barred               ? "You cannot claim on this drop."
    : "Charged straight away, to the card on file. No confirmation step — the price only falls, so you can never be charged more than this.";
  }

  const gone = $("goneBox");
  if (gone) {
    const finished = !!drop && drop.status !== "live";
    gone.hidden = !finished;
    if (finished) {
      $("goneWho").textContent = drop.status === "sold"
        ? `${drop.taken_by_name || "Somebody"} stopped the clock`
        : "Nobody stopped the clock";
      $("goneAt").textContent = drop.status === "sold"
        ? money(drop.taken_cents) : `floor was ${money(drop.floor_cents)}`;
      /* Never soften a failed charge into "settling". A claim that has not been
         paid for is not finished, and the buyer needs to know that rather than
         be reassured — the recovery link is in their email. */
      $("goneNote").textContent =
          drop.status !== "sold"                    ? "Nobody was charged."
        : drop.charge_status === "paid"              ? "Paid."
        : drop.charge_status === "failed"            ? "The card did not go through — check your email for a payment link."
        : drop.charge_status === "requires_action"   ? "The card wants its owner present — check your email for a payment link."
        : drop.charge_status === "refunded"          ? "Refunded."
        : "Payment still settling.";
    }
  }
}

function renderRoom() {
  const n = room.length;
  if ($("headCount")) $("headCount").textContent = n ? `(${n})` : "";
  if ($("roomText")) {
    $("roomText").textContent = !n ? "Nobody here yet — be the first to stand in it."
      : n === 1 ? "One person watching."
      : `${n} people watching the same number.`;
  }
  Board.setState({
    // ready: false marks a figure with no card on file (board.js). Here the
    // act is a claim, not a bid, so the marker says so.
    bidders: room.map((b) => ({ id: b.id, name: b.name, spec: b.spec, ready: !!b.has_card })),
    noCardText: ["CAN'T CLAIM", "NO CARD"],
    leaderId: drop && drop.taken_by ? drop.taken_by : null,
    priceCents: drop ? (drop.status === "live" ? priceAt(drop, serverNow()) : drop.price_cents) : 0,
    status: drop ? (drop.status === "live" ? "live" : "ended") : "live",
    meId: me ? me.id : null,
    engine: "drop",
    awaitingPay: !!(drop && drop.status === "sold" && drop.charge_status !== "paid"),
  });
}

function renderItem() {
  const sec = $("shotSection");
  if (!drop) { if (sec) sec.hidden = true; return; }
  if ($("dropBlurb")) $("dropBlurb").textContent = drop.blurb || "";
  const grid = $("dropShots");
  if (grid) {
    grid.innerHTML = "";
    (drop.photos || []).forEach((p) => {
      const fig = document.createElement("figure");
      fig.className = "shot";
      const img = document.createElement("img");
      img.src = p.url; img.alt = p.label; img.loading = "lazy";
      fig.appendChild(img);
      grid.appendChild(fig);
    });
  }
  const clip = $("dropClip");
  if (clip) {
    clip.innerHTML = "";
    clip.hidden = !drop.video;
    if (drop.video) {
      const v = document.createElement("video");
      v.src = drop.video.url;
      if (drop.video.poster) v.poster = drop.video.poster;
      v.controls = true; v.playsInline = true; v.preload = "metadata";
      clip.appendChild(v);
    }
  }
  if (sec) sec.hidden = !(drop.blurb || (drop.photos || []).length || drop.video);
}

async function renderHistory() {
  try {
    const h = await Api.get("history");
    const body = $("ledgerBody"), empty = $("ledgerEmpty");
    if (!body) return;
    body.innerHTML = "";
    (h.drops || []).forEach((d) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(d.title)}</td>`
        + `<td>${money(d.start_cents)}</td>`
        + `<td>${d.taken_cents !== null ? money(d.taken_cents) : "<span class='bad'>unsold</span>"}</td>`
        + `<td>${escapeHtml(d.taken_by_name || "—")}</td>`
        + `<td>${escapeHtml(String(d.room_size))}</td>`;
      body.appendChild(tr);
    });
    if (empty) empty.hidden = (h.drops || []).length > 0;
  } catch (e) { /* the history strip is never worth an error message */ }
}

/* ------------------------------------------------------------------- steps */

/* The token is per drop, so a stale one from a previous drop can never be
   presented as this drop's identity — the server would refuse it anyway, but
   the page would spend a request finding out and would show the wrong name in
   the meantime. */
function tokenKey() { return "drp_token_" + (drop ? drop.code : "none"); }
function loadToken() { try { myToken = localStorage.getItem(tokenKey()); } catch (e) { myToken = null; } }
function saveToken(t) {
  myToken = t;
  try { localStorage.setItem(tokenKey(), t); } catch (e) { /* private window */ }
}

function syncSteps() {
  const registered = !!me;
  const carded = !!(me && me.has_card);
  const live = !!drop && drop.status === "live";

  [["stepOne", !registered], ["stepTwo", registered && !carded], ["stepThree", carded]]
    .forEach(([id, active]) => { const el = $(id); if (el) el.classList.toggle("is-active", !!active); });

  if ($("joinRoom")) {
    $("joinRoom").disabled = !live;
    /* Once they have claimed something the name is frozen server-side, so
       offering to change it would be offering something that silently will not
       happen. The figure is never frozen. */
    $("joinRoom").textContent = !registered ? "Stand in the room"
                              : (me && me.name_locked) ? "Update my figure"
                              : "Update my figure and name";
  }

  /* A card already on file does NOT disable this. setup_card accepts a second
     run from the same buyer, and the charge reads payment_method at the instant
     of the claim — so swapping the card is both supported and retroactive. The
     auction shipped with this button greyed out once a card landed and a bidder
     had no way to pay from a different account. */
  if ($("addCard")) {
    $("addCard").disabled = !registered || !live;
    $("addCard").textContent = carded ? "Use a different card" : "Add a card with the payment provider";
  }
  if ($("cardState")) {
    if (!registered) $("cardState").textContent = "Finish step 1 first.";
    else if (carded) $("cardState").innerHTML =
      `<span class="ok">Card on file${me.card_brand ? ` — ${escapeHtml(me.card_brand)} ••${escapeHtml(me.card_last4 || "")}` : ""}.</span> `
      + `You can claim. Paying from somewhere else? Swap it any time — the charge uses whatever is on file when you claim.`;
    else $("cardState").textContent = "No card yet — you cannot claim until there is one.";
  }

  ["saveAlert", "clearAlert"].forEach((id) => { if ($(id)) $(id).disabled = !registered || !live; });
  if ($("alertState")) {
    $("alertState").textContent = !registered ? ""
      : me.alert_cents === null ? "No alert set."
      : me.alerted ? `You were emailed when it reached ${money(me.alert_cents)}.`
      : `You will be emailed when it reaches ${money(me.alert_cents)}.`;
  }
  if ($("alertAmount") && me && me.alert_cents !== null && $("alertAmount").value === "") {
    $("alertAmount").value = (me.alert_cents / 100).toFixed(2);
  }
}

async function refreshMe() {
  if (!myToken) { me = null; syncSteps(); return; }
  try {
    const r = await Api.post("me", { token: myToken });
    me = r.buyer;
  } catch (e) {
    // A token the server will not accept is worse than no token: it makes every
    // later call fail in a way the page cannot explain. Drop it.
    me = null; myToken = null;
    try { localStorage.removeItem(tokenKey()); } catch (_) {}
  }
  syncSteps();
}

/* ------------------------------------------------------------------- polling */

async function loadCurrent() {
  const s = await Api.get("current");
  serverSkew = s.now * 1000 - Date.now();

  const changed = !drop || !s.drop || drop.code !== s.drop.code;

  /* Somebody ELSE stopped the clock while you were watching. This is the
     better of the two moments — everyone still on the page finds out in the
     same second — so it gets the same treatment as claiming it yourself.
     Guarded three ways: only on a real live -> sold transition, only once per
     drop, and never for the claimer, who already squawked in claim(). */
  if (!changed && !squawked && drop && s.drop
      && drop.status === "live" && s.drop.status === "sold") {
    squawked = true;
    if (window.Squawk) {
      Squawk.blink({ mine: false, who: s.drop.taken_by_name || null,
                     price: s.drop.taken_cents != null ? money(s.drop.taken_cents) : null });
    }
  }
  if (changed) squawked = false;

  drop = s.drop;
  room = s.room || [];

  if (changed) {
    Board.reset();
    closedShown = false;
    lastShownPrice = null;
    loadToken();
    me = null;
  }

  const newPool = s.pool ? { ...s.pool, items: s.pool.item || [] } : null;
  /* `pool` starts as null and stays null while no round exists, so the
     stringify comparison below is "null" !== "null" -- false -- and the picker
     was never mounted at all. Every row rendered empty and the preview stayed
     blank, which is exactly what an operator opening a brand-new app sees.
     The pool changing is a reason to RE-mount; it was never the reason to
     mount in the first place. */
  if (!pickerMounted || JSON.stringify(newPool) !== JSON.stringify(pool)) {
    pickerMounted = true;
    pool = newPool;
    Picker.mount({ pool, spec: (me && me.spec) || Picker.spec, onChange: () => {} });
  }

  renderPrice();
  renderRoom();
  renderItem();
  if ($("dropCode")) $("dropCode").textContent = drop ? drop.code : "—";
  if ($("dropTitle")) $("dropTitle").textContent = drop ? drop.title : "Nothing open right now";

  if (drop && drop.status !== "live" && !closedShown) {
    closedShown = true;
    Board.hammer(drop.status === "sold"
      ? (drop.charge_status === "paid" ? "sold" : "unpaid")
      : "passed");
  }

  await refreshMe();
  if (window.DRP_ADMIN_TOKEN) renderAdmin().catch(() => {});
}

async function poll() {
  try {
    const p = await Api.get("pulse");
    if (typeof p.now === "number") serverSkew = p.now * 1000 - Date.now();
    if (p.sig !== lastSig) { lastSig = p.sig; await loadCurrent(); }
  } catch (e) { /* a dropped poll is not worth a message; the next one is due */ }
}

/* The local clock redraws the price every second; the network poll only has to
   catch what the clock cannot know — somebody claiming, a new drop opening. So
   the poll can be slow and the page still feels live. */
function startClocks() {
  clearInterval(tickTimer); clearInterval(pollTimer);
  tickTimer = setInterval(() => { renderPrice(); }, 1000);
  pollTimer = setInterval(poll, 5000);
  /* A backgrounded tab has its timers throttled to once a minute or stopped
     altogether, so coming back to it would show a price a minute stale — on
     this page, a price nobody can buy at. Re-poll on becoming visible. */
  document.addEventListener("visibilitychange", () => { if (!document.hidden) poll(); });
}

/* --------------------------------------------------------------- the claim */

async function claim() {
  const btn = $("claimBtn");
  if (btn) btn.disabled = true;
  try {
    const r = await Api.post("take", { token: myToken });
    if (r.taken) {
      /* You clicked first, so you blinked first — and the sound follows your
         own click, which is what satisfies the browser's autoplay gesture
         requirement. A watcher's may be blocked; that is handled in squawk.js. */
      squawked = true;
      if (window.Squawk) Squawk.blink({ mine: true, price: r.price });
      toast(`Yours at ${r.price}.`, "good");
      if (r.charge === "paid") toast(`Yours at ${r.price}. Charged.`, "good");
      else if (r.recovery) {
        toast("Yours — but the card wants you present. Check your email for the payment link.", "warn");
        window.open(r.recovery, "_blank", "noopener");
      } else {
        toast(`Yours at ${r.price}. The payment is still settling.`, "warn");
      }
    } else {
      // Who, and for how much. "Too late" on its own reads like a broken button.
      toast(r.by ? `${r.by} took it at ${r.price}, a moment before you.` : "Somebody was faster.", "warn");
    }
    if (r.drop) { drop = r.drop; }
    lastSig = null;
    await loadCurrent();
  } catch (e) {
    toast(e.message, "bad");
  } finally {
    syncClaim(drop && drop.status === "live" ? priceAt(drop, serverNow()) : null);
  }
}

/* ------------------------------------------------------------------- wiring */

function wirePublic() {
  if ($("randomise")) $("randomise").addEventListener("click", () => Picker.randomise());

  if ($("joinRoom")) $("joinRoom").addEventListener("click", async () => {
    const name = ($("buyerName").value || "").trim();
    const email = ($("buyerEmail").value || "").trim();
    if (!name) { toast("A name for the board.", "bad"); return; }
    if (!email) { toast("An email — it is how you are told what happened.", "bad"); return; }
    const s = Picker.spec;
    try {
      const r = await Api.post("register", {
        name, email, token: myToken || undefined,
        hat: s.hat, build: s.build, shoes: s.shoes, item: s.item,
      });
      if (r.recovered) { toast(r.message, "warn"); return; }
      saveToken(r.token);
      me = r.buyer;
      lastSig = null;
      await loadCurrent();
      toast(me.has_card ? "You are in the room." : "You are in the room — now put a card down.");
      if (!me.has_card && $("stepTwo")) {
        $("stepTwo").scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block: "center" });
      }
    } catch (e) { toast(e.message, "bad"); }
  });

  if ($("addCard")) $("addCard").addEventListener("click", async () => {
    try {
      const d = await Api.post("setup_card", { token: myToken });
      window.location.href = d.url;
    } catch (e) { toast(e.message, "bad"); }
  });

  if ($("claimBtn")) $("claimBtn").addEventListener("click", claim);

  if ($("saveAlert")) $("saveAlert").addEventListener("click", async () => {
    try {
      const r = await Api.post("alert", { token: myToken, amount: $("alertAmount").value });
      me.alert_cents = r.alert_cents; me.alerted = false;
      syncSteps();
      toast(`You will be emailed at ${money(r.alert_cents)}.`, "good");
    } catch (e) { toast(e.message, "bad"); }
  });

  if ($("clearAlert")) $("clearAlert").addEventListener("click", async () => {
    try {
      await Api.post("alert", { token: myToken, amount: null });
      me.alert_cents = null; me.alerted = false;
      $("alertAmount").value = "";
      syncSteps();
      toast("Alert cleared.");
    } catch (e) { toast(e.message, "bad"); }
  });
}

/* ------------------------------------------------------------------- admin */

async function renderAdmin() {
  if (!window.DRP_ADMIN_TOKEN) return;
  const s = await Api.get("admin_state");

  if ($("adminDropLine")) {
    $("adminDropLine").textContent = s.drop
      ? `${s.drop.code} — ${s.drop.title} — ${s.drop.status} — showing ${money(s.drop.live_price)}`
        + ` (${s.drop.rungs_left} steps to the floor)`
      : "No drop open.";
  }
  if ($("modeNote")) {
    $("modeNote").textContent = s.pay_mode === "test" ? "Payments are in TEST mode." : "";
  }

  if (s.drop) {
    if ($("aTitle") && !$("aTitle").value) $("aTitle").value = s.drop.title;
    if ($("aBlurb") && !$("aBlurb").value) $("aBlurb").value = s.drop.blurb;
    if ($("aFloor") && !$("aFloor").value) $("aFloor").value = (s.drop.floor_cents / 100).toFixed(2);
    if ($("aEvery") && !$("aEvery").value) $("aEvery").value = s.drop.step_seconds;
  }

  const lb = $("ladderBody");
  if (lb) {
    lb.innerHTML = "";
    (s.ladder || []).forEach((r) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(r.money)}${r.floor ? " <em>floor</em>" : ""}</td>`
        + `<td>${escapeHtml((r.at && r.at.human) || "")}</td>`;
      lb.appendChild(tr);
    });
  }

  const bb = $("adminBuyers");
  if (bb) {
    bb.innerHTML = "";
    (s.buyers || []).forEach((b) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(b.display_name)}${Number(b.barred) ? " <span class='bad'>barred</span>" : ""}</td>`
        + `<td>${escapeHtml(b.email)}</td>`
        + `<td>${Number(b.ready) ? escapeHtml((b.card_brand || "card") + " ••" + (b.card_last4 || "")) : "<span class='bad'>none</span>"}</td>`
        + `<td>${b.alert_cents !== null ? escapeHtml(money(b.alert_cents)) + (b.alerted_at ? " (sent)" : "") : "—"}</td>`;
      const td = document.createElement("td");
      const btn = document.createElement("button");
      btn.type = "button"; btn.className = "ghost-btn";
      btn.textContent = Number(b.barred) ? "Unbar" : "Bar";
      btn.addEventListener("click", async () => {
        try {
          await Api.post("bar_buyer", { buyer_id: b.id, barred: !Number(b.barred) });
          await renderAdmin();
        } catch (e) { toast(e.message, "bad"); }
      });
      td.appendChild(btn); tr.appendChild(td);
      bb.appendChild(tr);
    });
    if ($("buyersEmpty")) $("buyersEmpty").hidden = (s.buyers || []).length > 0;
  }

  const fill = (id, rows, cells) => {
    const el = $(id);
    if (!el) return;
    el.innerHTML = "";
    (rows || []).forEach((r) => {
      const tr = document.createElement("tr");
      tr.innerHTML = cells(r);
      el.appendChild(tr);
    });
  };
  fill("adminPayments", s.payments, (p) =>
    `<td>${escapeHtml(p.object)}</td><td>${escapeHtml(p.ref || "—")}</td>`
    + `<td>${escapeHtml(money(p.amount_cents))}</td><td>${escapeHtml(p.status)}</td>`
    + `<td>${escapeHtml(p.created_at)}</td>`);
  fill("adminNotices", s.notices, (n) =>
    `<td>${escapeHtml(n.to_email)}</td><td>${escapeHtml(n.role)}</td>`
    + `<td>${escapeHtml(n.subject)}</td>`
    + `<td>${Number(n.ok) ? "yes" : "<span class='bad'>no</span>"}</td>`);
  fill("adminAudit", s.audit, (a) =>
    `<td>${escapeHtml(a.action)}</td><td>${escapeHtml(a.detail || "")}</td>`
    + `<td>${escapeHtml(a.created_at)}</td>`);

  // The figure-piece pool, grouped by kind.
  const pg = $("poolGroups");
  if (pg && !pg.dataset.built && s.catalog) {
    pg.dataset.built = "1";
    let n = 0;
    Object.entries(s.catalog).forEach(([kind, list]) => {
      const box = document.createElement("div");
      box.className = "opt";
      box.innerHTML = `<p class="opt__legend">${escapeHtml(kind)}</p>`;
      const row = document.createElement("div");
      row.className = "opt__row";
      list.forEach((o) => {
        n++;
        const lab = document.createElement("label");
        lab.className = "pool__label";
        const cb = document.createElement("input");
        cb.type = "checkbox"; cb.value = o.slug; cb.dataset.pool = "1";
        lab.appendChild(cb);
        lab.appendChild(document.createTextNode(" " + o.label + (o.restricted ? " ★" : "")));
        row.appendChild(lab);
      });
      box.appendChild(row);
      pg.appendChild(box);
    });
    if ($("poolCount")) $("poolCount").textContent = `${n} pieces available. ★ = restricted.`;
  }

  // Photographs and the clip, with the real upload ceiling quoted.
  const shots = $("adminShots");
  if (shots && s.drop) {
    shots.innerHTML = "";
    (s.drop.photos || []).forEach((p) => {
      const fig = document.createElement("figure");
      fig.className = "shot";
      fig.innerHTML = `<img src="${escapeHtml(p.url)}" alt="${escapeHtml(p.label)}" loading="lazy">`;
      const btn = document.createElement("button");
      btn.type = "button"; btn.className = "ghost-btn";
      btn.textContent = "Remove";
      btn.addEventListener("click", async () => {
        try { await Api.post("delete_photo", { file: p.file }); lastSig = null; await loadCurrent(); }
        catch (e) { setStatus("photoStatus", e.message, true); }
      });
      fig.appendChild(btn);
      shots.appendChild(fig);
    });
  }
  if ($("videoHint") && s.drop) {
    $("videoHint").textContent = `One MP4, up to ${prettyBytes(s.drop.video_limit)}. `
      + `Anything larger is discarded by the server before this page sees it.`;
  }
  const clip = $("adminClip");
  if (clip && s.drop) {
    clip.innerHTML = "";
    if (s.drop.video) {
      const v = document.createElement("video");
      v.src = s.drop.video.url; v.controls = true; v.preload = "metadata";
      if (s.drop.video.poster) v.poster = s.drop.video.poster;
      clip.appendChild(v);
      const p = document.createElement("p");
      p.className = "drawer__note";
      p.textContent = prettyBytes(s.drop.video.bytes);
      clip.appendChild(p);
    }
  }
}

/** The ladder the four numbers in the form would actually produce. */
function previewLadder() {
  const el = $("nPreview");
  if (!el) return;
  const start = Math.round(parseFloat($("nStart").value || "0") * 100);
  const floor = Math.round(parseFloat($("nFloor").value || "0") * 100);
  const step  = Math.round(parseFloat($("nStep").value || "0") * 100);
  const every = parseInt($("nEvery").value || "0", 10);
  if (!(start > 0) || !(step > 0) || floor >= start || !(every > 0)) {
    el.textContent = "Fill in four numbers with the floor below the start.";
    return;
  }
  const rungs = Math.ceil((start - floor) / step);
  const secs = rungs * every;
  el.textContent = `${rungs} steps, ${money(start)} down to ${money(floor)}, `
    + `finishing ${sayLeft(secs)} after it opens.`
    + (rungs > 2000 ? " — too many steps; api.php will refuse this." : "");
}

function wireAdmin() {
  if (!window.DRP_ADMIN_TOKEN) return;

  if ($("openAdmin")) $("openAdmin").addEventListener("click", () => {
    $("drawer").hidden = false;
    renderAdmin().catch((e) => toast(e.message, "bad"));
  });
  if ($("closeAdmin")) $("closeAdmin").addEventListener("click", () => { $("drawer").hidden = true; });

  ["nStart", "nFloor", "nStep", "nEvery"].forEach((id) => {
    if ($(id)) $(id).addEventListener("input", previewLadder);
  });
  previewLadder();

  const pickedPool = () =>
    [...document.querySelectorAll("[data-pool]")].filter((c) => c.checked).map((c) => c.value);

  if ($("openDrop")) $("openDrop").addEventListener("click", async () => {
    try {
      await Api.post("new_drop", {
        title: $("nTitle").value, blurb: $("nBlurb").value,
        start: $("nStart").value, floor: $("nFloor").value,
        step: $("nStep").value, step_seconds: $("nEvery").value,
        opens_in: $("nOpen").value, pool: pickedPool(),
      });
      setStatus("openStatus", "Open.", false);
      lastSig = null;
      await loadCurrent();
    } catch (e) { setStatus("openStatus", e.message, true); }
  });

  if ($("saveDrop")) $("saveDrop").addEventListener("click", async () => {
    try {
      await Api.post("update_drop", {
        title: $("aTitle").value, blurb: $("aBlurb").value,
        floor: $("aFloor").value, step_seconds: $("aEvery").value,
        pool: pickedPool().length ? pickedPool() : undefined,
      });
      setStatus("saveStatus", "Saved.", false);
      lastSig = null;
      await loadCurrent();
    } catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("cancelDrop")) $("cancelDrop").addEventListener("click", async () => {
    try { await Api.post("cancel_drop", {}); lastSig = null; await loadCurrent();
          setStatus("saveStatus", "Cancelled. Nobody was charged.", false); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("retryCharge")) $("retryCharge").addEventListener("click", async () => {
    try { const r = await Api.post("retry_charge", {});
          setStatus("saveStatus", "Charge: " + r.charge, r.charge !== "paid"); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("resendNotices")) $("resendNotices").addEventListener("click", async () => {
    try { await Api.post("notify", {}); setStatus("saveStatus", "Sent.", false); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("photoUpload")) $("photoUpload").addEventListener("click", async () => {
    const f = $("photoInput");
    if (!f || !f.files.length) { setStatus("photoStatus", "Pick some files first.", true); return; }
    const fd = new FormData();
    [...f.files].forEach((file) => fd.append("photos[]", file));
    try {
      const r = await Api.form("upload_photo", fd);
      setStatus("photoStatus",
        `${r.saved.length} saved` + (r.skipped.length ? `, skipped: ${r.skipped.join("; ")}` : ""),
        r.skipped.length > 0);
      f.value = ""; lastSig = null; await loadCurrent();
    } catch (e) { setStatus("photoStatus", e.message, true); }
  });

  if ($("videoUpload")) $("videoUpload").addEventListener("click", async () => {
    const f = $("videoInput");
    if (!f || !f.files.length) { setStatus("videoStatus", "Pick a file first.", true); return; }
    const fd = new FormData();
    fd.append("video", f.files[0]);
    try {
      const r = await Api.form("upload_video", fd);
      setStatus("videoStatus", `Uploaded ${prettyBytes(r.bytes)}.`, false);
      f.value = ""; lastSig = null; await loadCurrent();
    } catch (e) { setStatus("videoStatus", e.message, true); }
  });

  /* At module scope via setStatus(), not a local — the auction had this as a
     local `say` inside its wireAdmin() and the module-scope render function
     could not see it, which is how removing a video appeared to do nothing. */
  if ($("videoRemove")) $("videoRemove").addEventListener("click", async () => {
    try { await Api.post("delete_video", {}); setStatus("videoStatus", "Removed.", false);
          lastSig = null; await loadCurrent(); }
    catch (e) { setStatus("videoStatus", e.message, true); }
  });

  if ($("runChecks")) $("runChecks").addEventListener("click", async () => {
    const ul = $("checkList");
    ul.innerHTML = "<li>Running…</li>";
    try {
      const r = await Api.get("selfcheck");
      ul.innerHTML = "";
      r.checks.forEach((c) => {
        const li = document.createElement("li");
        li.className = c.ok ? "ok" : "bad";
        li.textContent = (c.ok ? "✓ " : "✗ ") + c.check + (c.note ? ` — ${c.note}` : "");
        ul.appendChild(li);
      });
    } catch (e) { ul.innerHTML = `<li class="bad">${escapeHtml(e.message)}</li>`; }
  });
}

/* -------------------------------------------------------------------- boot */

(async function boot() {
  reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  const board = $("board");
  if (board) Board.mount(board);

  /* A ?t= link is somebody's identity arriving from an email. Adopt it, then
     strip it from the address bar so it does not end up in a screenshot, a
     bookmark or a referer header. */
  const q = new URLSearchParams(location.search);
  const t = q.get("t");
  if (t && /^[0-9a-f]{32}$/.test(t)) {
    myToken = t;
    try { localStorage.setItem("drp_token_pending", t); } catch (e) {}
  }
  if (q.get("card") === "1") toast("Card saved. Give it a couple of seconds to register.", "good");
  if (q.get("card") === "0") toast("Card not saved — you cannot claim without one.", "warn");
  if (t || q.has("card")) history.replaceState(null, "", location.pathname);

  wireRemind();
  if (window.Squawk) Squawk.arm();   // preload the noise, put the mute pill up
  wirePublic();
  wireAdmin();

  try {
    await loadCurrent();
    /* The token from the link has to be stored under THIS drop's key, which is
       not known until the drop is loaded — so the adoption finishes here. */
    const pending = (() => { try { return localStorage.getItem("drp_token_pending"); } catch (e) { return null; } })();
    if (pending) {
      try { localStorage.removeItem("drp_token_pending"); } catch (e) {}
      saveToken(pending);
      await refreshMe();
      if (me) toast(`Welcome back, ${me.name}.`);
    }
  } catch (e) {
    toast(e.message, "bad");
  }

  await renderHistory();
  startClocks();
})();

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

/* ------------------------------------------------- the start reminder */

function wireRemind() {
  const form = $("remindForm");
  if (!form) return;

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    const btn   = $("remindGo");
    const state = $("remindState");
    const email = ($("remindEmail").value || "").trim();
    const lead  = parseInt($("remindLead").value, 10) || 10;

    if (!email) { toast("An email to send it to.", "bad"); return; }

    if (btn) btn.disabled = true;
    try {
      const r = await Api.post("remind", { email, lead });
      /* Say the address back. A typo is the single most likely way this
         silently fails, and reading it is the only chance to catch it. */
      if (state) {
        state.textContent = `Right — ${r.email}, ${leadWords(r.lead_minutes)} before it starts. `
                          + `Every one of these has an unsubscribe link.`;
      }
      toast("You will be told.", "good");
    } catch (err) {
      toast(err.message, "bad");
    } finally {
      if (btn) btn.disabled = false;
    }
  });
}

function leadWords(m) {
  if (m >= 1440) return (m / 1440) + (m === 1440 ? " day" : " days");
  if (m >= 60)   return (m / 60)   + (m === 60   ? " hour" : " hours");
  return m + " minutes";
}
