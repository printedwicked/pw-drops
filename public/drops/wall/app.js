/* global pwEsc */ // from drops/shared/escape.js, loaded first by index.php
/**
 * Push the Wall — the page.
 * =========================
 *
 * The thing this page has to communicate, and the thing every other group buy
 * gets wrong, is that committing EARLY costs you nothing. Every ordinary sale
 * teaches people that the patient buyer gets the better price, so they wait —
 * and a run everybody waits on never reaches its floor.
 *
 * So the price, the bar, the floor and the next rung are all on screen at once,
 * and the one control that moves any of them is the share link. Nothing here is
 * decoration.
 *
 * column: price, ONE join card (three states, chosen by syncJoin from `me`
 * alone), a plain who's-in table, the lot, past runs. The buyer's own card
 * state is read from exactly one place — `me`, via refreshMe() — and is never
 * derived from the wall list, which is what used to let a name plate say
 * "no card" under a status line that said "Card on file".
 */

let run = null, wall = [], me = null, myToken = null;
let serverSkew = 0, lastSig = null, lastUnit = null, refCode = null;
let pollTimer = null, tickTimer = null, reducedMotion = false;

const $ = (id) => document.getElementById(id);

const Api = {
  async get(a) { return this.unwrap(await fetch(`api.php?action=${encodeURIComponent(a)}`, { headers: this.h() })); },
  async post(a, b) {
    return this.unwrap(await fetch(`api.php?action=${encodeURIComponent(a)}`, {
      method: "POST", headers: { "Content-Type": "application/json", ...this.h() },
      body: JSON.stringify(b || {}) }));
  },
  async form(a, fd) {
    return this.unwrap(await fetch(`api.php?action=${encodeURIComponent(a)}`, {
      method: "POST", headers: this.h(), body: fd }));
  },
  h() { return window.PSH_ADMIN_TOKEN ? { "X-Admin-Token": window.PSH_ADMIN_TOKEN } : {}; },
  async unwrap(r) {
    let j = null;
    try { j = await r.json(); } catch (e) {}
    if (!r.ok || (j && j.error)) throw new Error((j && j.error) || `Request failed (${r.status})`);
    return j;
  },
};

function toast(msg, tone) {
  const t = $("toast");
  if (!t) return;
  t.hidden = false; t.textContent = msg;
  t.className = "toast" + (tone ? " toast--" + tone : "");
  clearTimeout(toast._t);
  toast._t = setTimeout(() => { t.hidden = true; }, 5500);
}

function setStatus(id, msg, bad) {
  const el = $(id);
  if (!el) return;
  el.hidden = false; el.textContent = msg;
  el.className = "stickup__status" + (bad ? " bad" : " ok");
}

/* The escaper is pwEsc in ../shared/escape.js (& < > " '), loaded first. */
const escapeHtml = pwEsc;

function money(cents) {
  const n = Number(cents) || 0;
  const s = (n / 100).toFixed(2);
  return "$" + (s.endsWith(".00") ? s.slice(0, -3) : s).replace(/\B(?=(\d{3})+(?!\d))/, ",");
}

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
  const m = Math.floor((sec % 3600) / 60);
  if (d) return `${d}d ${h}h`;
  if (h) return `${h}h ${m}m`;
  return `${m}m`;
}

const serverNow = () => Math.floor((Date.now() + serverSkew) / 1000);

/* The opening countdown wants every unit, ticking, so a buyer waiting on the
   page can see it move: "0d 00h 52m 17s". sayLeft() stays coarse for the
   closing clock, which nobody needs to the second. */
function sayCountdown(sec) {
  sec = Math.max(0, Math.floor(sec));
  const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60), s = sec % 60;
  const two = (n) => String(n).padStart(2, "0");
  return `${d}d ${two(h)}h ${two(m)}m ${two(s)}s`;
}

/* ------------------------------------------------------------------ render */

function renderPrice() {
  const p = $("unitPrice");
  if (!p) return;
  if (!run) { p.textContent = "—"; if ($("eachLine")) $("eachLine").textContent = ""; return; }

  const unit = run.final_unit_cents !== null && run.final_unit_cents !== undefined
             ? run.final_unit_cents : run.unit_cents;
  p.textContent = money(unit);
  if (lastUnit !== null && unit < lastUnit && !reducedMotion) {
    p.classList.add("is-falling");
    setTimeout(() => p.classList.remove("is-falling"), 900);
  }
  lastUnit = unit;

  /* Not open yet (the drawer's "opens in"): the block is a countdown first and
     a price second. The price itself stays — it is the opening price — but the
     line under it says when the wall begins, ticking, and the section carries
     a class the stylesheet turns into a visible banner. When the clock reaches
     zero the next poll flips the run live; renderPrice just keeps ticking. */
  const notOpen = (run.status === "open" || run.status === "locked") && serverNow() < run.opens_epoch;
  const push = $("unitPrice") && $("unitPrice").closest(".push");
  if (push) push.classList.toggle("is-waiting", notOpen);
  const wait = $("openWait");
  if (wait) {
    wait.hidden = !notOpen;
    if (notOpen) {
      wait.innerHTML = `<span class="push__waitlabel">The wall begins in</span> `
        + `<b class="push__waitclock">${sayCountdown(run.opens_epoch - serverNow())}</b> `
        + `<span class="push__waitwhen">${escapeHtml(run.opens_at && run.opens_at.human ? run.opens_at.human : "")}</span>`;
    }
  }

  const each = $("eachLine");
  if (each) {
    const finished = run.status === "settled" || run.status === "expired" || run.status === "cancelled";
    each.textContent = finished
      ? (run.status === "settled" ? `each — final, ${run.final_qty} units went` : "the run did not happen")
      : notOpen ? "each — the opening price"
      : `each · ${sayLeft(run.closes_epoch - serverNow())} left`;
  }

  const next = $("nextLine");
  if (next) {
    if (run.status === "expired") {
      next.innerHTML = `It needed <b>${run.floor_qty}</b> and finished on <b>${run.final_qty}</b>. `
        + `Nobody was charged.`;
    } else if (run.status === "settled") {
      next.innerHTML = `Closed at <b>${money(run.final_unit_cents)}</b> each. Everybody paid that, `
        + `including whoever went first.`;
    } else if (!run.floor_met) {
      next.innerHTML = `This run needs <b>${run.needs}</b> more unit${run.needs === 1 ? "" : "s"} to `
        + `happen at all. Below that it is called off and nobody is charged.`;
    } else if (run.next_rung) {
      next.innerHTML = `<b>${run.next_rung.needs}</b> more and it drops to `
        + `<b>${money(run.next_rung.unit_cents)}</b> each — for everybody, including you.`;
    } else {
      next.innerHTML = `That is the bottom rung. It does not get cheaper than this.`;
    }
  }
  const sl = $("shipLine");
  if (sl) {
    sl.hidden = !run.ship;
    if (run.ship) sl.textContent = `+ ${run.ship} shipping per order · ships in the US`;
  }
  renderBar();
  renderLadder();
  syncCommit();
}

/**
 * The bar. Scaled to the cap when there is one, and otherwise to the last rung
 * or the floor — a bar with no end is a bar that says nothing.
 */
function renderBar() {
  const fill = $("barFill"), track = $("barTrack");
  if (!fill || !run) return;
  const tiers = run.tiers || [];
  const top = run.cap_qty
    || Math.max(run.floor_qty, tiers.length ? tiers[tiers.length - 1].min_qty : 1, run.qty);
  const pct = Math.min(100, (run.qty / Math.max(1, top)) * 100);
  fill.style.width = pct + "%";
  fill.classList.toggle("is-short", !run.floor_met);

  // Rung and floor ticks, redrawn only when the shape changes — they are
  // absolutely positioned and rebuilding them every second makes the bar flicker.
  const sig = `${top}|${run.floor_qty}|${tiers.map((t) => t.min_qty).join(",")}`;
  if (track.dataset.sig !== sig) {
    track.dataset.sig = sig;
    [...track.querySelectorAll(".wallbar__rung, .wallbar__floor")].forEach((n) => n.remove());
    tiers.forEach((t) => {
      if (t.min_qty <= 1 || t.min_qty > top) return;
      const d = document.createElement("div");
      d.className = "wallbar__rung";
      d.style.left = (t.min_qty / top) * 100 + "%";
      d.title = `${t.min_qty}+ → ${t.money}`;
      track.appendChild(d);
    });
    if (run.floor_qty > 0 && run.floor_qty <= top) {
      const f = document.createElement("div");
      f.className = "wallbar__floor";
      f.style.left = (run.floor_qty / top) * 100 + "%";
      f.title = `${run.floor_qty} needed for the run to happen`;
      track.appendChild(f);
    }
  }

  if ($("barLeft"))  $("barLeft").textContent = `${run.qty} committed`;
  if ($("barRight")) $("barRight").textContent = run.cap_qty ? `cap ${run.cap_qty}` : "";
  const need = $("barNeed");
  if (need) {
    need.textContent = run.floor_met ? `floor of ${run.floor_qty} met` : `${run.needs} short of ${run.floor_qty}`;
    need.className = "wallbar__need" + (run.floor_met ? " is-met" : "");
  }
}

function renderLadder() {
  const ul = $("ladder");
  if (!ul || !run) return;
  const sig = JSON.stringify(run.tiers) + "|" + run.qty;
  if (ul.dataset.sig === sig) return;
  ul.dataset.sig = sig;
  ul.innerHTML = "";
  const unit = run.unit_cents;
  (run.tiers || []).forEach((t) => {
    const li = document.createElement("li");
    const isNow = t.reached && t.unit_cents === unit;
    li.className = (t.reached ? "is-reached" : "") + (isNow ? " is-now" : "");
    li.innerHTML = `<span>${t.min_qty === 1 ? "from 1" : `${t.min_qty}+`}</span>`
      + `<span>${escapeHtml(t.money)} each${isNow ? " ← now" : ""}</span>`;
    ul.appendChild(li);
  });
}

function syncCommit() {
  const btn = $("commitBtn"), note = $("commitNote"), q = $("qty");
  const live = !!run && (run.status === "open" || run.status === "locked")
            && serverNow() >= run.opens_epoch && serverNow() < run.closes_epoch;
  const needsShip = !!run && run.ship_cents > 0;
  const shipped = !needsShip || !!(me && me.ship_to);
  const can = live && !!me && !!(me && me.has_card) && !(me && me.barred) && shipped;
  if (btn) {
    btn.disabled = !can;
    btn.textContent = me && me.qty > 0 ? "Change it" : "I'm in";
  }
  if (q) { q.disabled = !can; if (me && me.qty > 0 && q.dataset.touched !== "1") q.value = me.qty; }

  if (note) {
    if (!run) note.textContent = "";
    else if (run.status === "settled")
      note.innerHTML = me && me.qty > 0
        ? `You took <strong>${me.qty}</strong> at ${money(run.final_unit_cents)} each — `
          + `${money(run.final_unit_cents * me.qty)}.`
        : "This run is closed.";
    else if (run.status === "expired") note.textContent = "The run was called off. Nobody was charged.";
    /* The next two cannot show — the commit box is only visible in the
       card-on-file state — but a note that says nothing is worse than one
       that says the obvious if the markup ever changes under it. */
    else if (!me) note.textContent = "Get on the wall first.";
    else if (!me.has_card) note.textContent = "Add a card first.";
    /* Created with an "opens in" delay: the server refuses pledges until
       opens_at, and the button above is disabled for the same reason. Say so,
       or a buyer with a card on file reads a dead button as a broken page
       */
    else if (serverNow() < run.opens_epoch) {
      const wait = Math.max(1, Math.ceil((run.opens_epoch - serverNow()) / 60));
      note.innerHTML = `<strong>Not open yet.</strong> The wall opens ${escapeHtml(run.opens_at.human)} — `
        + `${wait < 60 ? wait + " min" : Math.floor(wait / 60) + " h " + (wait % 60) + " min"} from now. `
        + `You are set: the moment it opens, pick a number and press I'm in.`;
    }
    else if (!shipped) note.textContent = "Add where it ships, then pick how many.";
    else if (me.qty > 0)
      note.innerHTML = `<strong>You are down for ${me.qty}.</strong> At today's price that is `
        + `${money(run.unit_cents * me.qty)}${needsShip ? ` + ${run.ship} shipping` : ""} — but you pay whatever the wall finishes on, `
        + `which can only be lower. Set it to 0 to back out.`;
    else note.innerHTML = `Nothing is charged until the run closes. Up to ${run.max_per_buyer} each`
        + (needsShip ? `, plus ${run.ship} shipping per order.` : ".");
  }

  const rb = $("recruitBox");
  if (rb) {
    rb.hidden = !me || !live;
    if (me && !rb.hidden) {
      if ($("shareLink")) $("shareLink").textContent = me.share_link;
      const n = $("recruitNote");
      if (n) {
        n.innerHTML = (me.brought > 0
          ? `<span class="recruit__brought">You have brought ${me.brought} ${me.brought === 1 ? "person" : "people"} in.</span> `
          : "")
          + (run.next_rung
              ? `Every one of them pushes the price down for you as well. `
                + `${run.next_rung.needs} more units and everybody drops to ${money(run.next_rung.unit_cents)}.`
              : `The price is already at the bottom rung — but the run still has to reach `
                + `${run.floor_qty} to happen.`);
      }
    }
  }
}

/**
 * Who's in. A plain table: name, how many, who they brought, in or out.
 *
 * Card status is NOT a column. It is private to each buyer, and showing it
 * here is what let the page contradict itself — the wall row said "no card"
 * (stale, a webhook behind) while the status line said "Card on file" (fresh,
 * from `me`). Only `me` speaks for the viewer now; for their own row the
 * quantity comes from `me` too, so the two can never disagree.
 */
function renderWall() {
  const ended = !!run && (run.status === "settled" || run.status === "expired");
  const rows = wall.map((w) => {
    const mine = !!me && w.id === me.id;
    const qty = mine ? me.qty : w.qty;
    const isIn = mine ? me.qty > 0 : !!w.in;
    return { id: w.id, name: w.name, qty, isIn, brought: w.brought || 0, mine };
  });
  // Committed first, most units first, then by name.
  rows.sort((a, b) => (b.isIn - a.isIn) || (b.qty - a.qty) || a.name.localeCompare(b.name));

  const n = rows.length;
  const inCount = rows.filter((r) => r.isIn).length;
  if ($("headCount")) $("headCount").textContent = n ? `(${n})` : "";
  if ($("roomText")) {
    $("roomText").textContent = !n ? "Nobody here yet — be the first."
      : `${n} on the wall, ${inCount} committed, ${run ? run.qty : 0} units between them.`;
  }

  const body = $("wallBody");
  if (!body) return;
  body.innerHTML = "";
  rows.forEach((r) => {
    const tr = document.createElement("tr");
    tr.className = "whosin__row" + (r.isIn ? " is-in" : " is-out") + (r.mine ? " is-me" : "");
    const word = !r.isIn ? "out" : (ended && run.status === "settled" ? "charged" : "in");
    tr.innerHTML = `<td class="whosin__name">${escapeHtml(r.name)}${r.mine ? ' <span class="whosin__you">you</span>' : ""}</td>`
      + `<td class="num">${r.qty > 0 ? escapeHtml(String(r.qty)) : "—"}</td>`
      + `<td class="num">${r.brought > 0 ? escapeHtml(String(r.brought)) : "—"}</td>`
      + `<td class="whosin__state"><span class="whosin__word whosin__word--${word}">${word}</span></td>`;
    body.appendChild(tr);
  });
  const table = body.closest("table");
  if (table) table.hidden = n === 0;
}

function renderItem() {
  const sec = $("shotSection");
  if (!run) { if (sec) sec.hidden = true; return; }
  if ($("runBlurb")) $("runBlurb").textContent = run.blurb || "";
  const grid = $("runShots");
  if (grid) {
    grid.innerHTML = "";
    (run.photos || []).forEach((p) => {
      const fig = document.createElement("figure");
      fig.className = "shot";
      const img = document.createElement("img");
      img.src = p.url; img.alt = p.label; img.loading = "lazy";
      fig.appendChild(img); grid.appendChild(fig);
    });
  }
  const clip = $("runClip");
  if (clip) {
    clip.innerHTML = "";
    clip.hidden = !run.video;
    if (run.video) {
      const v = document.createElement("video");
      v.src = run.video.url;
      if (run.video.poster) v.poster = run.video.poster;
      v.controls = true; v.playsInline = true; v.preload = "metadata";
      clip.appendChild(v);
    }
  }
  if (sec) sec.hidden = !(run.blurb || (run.photos || []).length || run.video);
}

async function renderHistory() {
  try {
    const h = await Api.get("history");
    const body = $("ledgerBody"), empty = $("ledgerEmpty");
    if (!body) return;
    body.innerHTML = "";
    (h.runs || []).forEach((r) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(r.title)}</td><td>${escapeHtml(String(r.units))}</td>`
        + `<td>${escapeHtml(money(r.opening_price))}</td>`
        + `<td>${r.final_unit_cents !== null ? escapeHtml(money(r.final_unit_cents)) : "<span class='bad'>called off</span>"}</td>`
        + `<td>${escapeHtml(String(r.room_size))}</td>`;
      body.appendChild(tr);
    });
    if (empty) empty.hidden = (h.runs || []).length > 0;
  } catch (e) {}
}

/* --------------------------------------------------------------- join card */

function tokenKey() { return "psh_token_" + (run ? run.code : "none"); }
function loadToken() { try { myToken = localStorage.getItem(tokenKey()); } catch (e) { myToken = null; } }
function saveToken(t) { myToken = t; try { localStorage.setItem(tokenKey(), t); } catch (e) {} }

/**
 * The one join card. Three states, one visible at a time, and the state is a
 * function of `me` and nothing else:
 *
 *   a. no `me`            → name + email, "Get on the wall"
 *   b. `me`, no card      → "Add a card with the payment provider"
 *   c. `me` with a card   → the card line, how many, the share link
 *
 * The wall list is never consulted here. If the poll's row for the viewer
 * disagrees with `me` (the webhook is a beat behind right after the payment provider sends
 * them back), `me` wins — renderWall() reads from `me` for that row as well.
 */
function syncJoin() {
  const registered = !!me, carded = !!(me && me.has_card);
  const live = !!run && (run.status === "open" || run.status === "locked");
  const step = !registered ? 1 : !carded ? 2 : 3;

  document.querySelectorAll("#joinProgress [data-step]").forEach((li) => {
    const n = Number(li.dataset.step);
    li.classList.toggle("is-done", n < step);
    li.classList.toggle("is-active", n === step);
    if (n === step) li.setAttribute("aria-current", "step"); else li.removeAttribute("aria-current");
  });

  if ($("paneJoin"))  $("paneJoin").hidden  = registered;
  if ($("paneMe"))    $("paneMe").hidden    = !registered;
  if ($("cardBox"))   $("cardBox").hidden   = !registered || carded;
  if ($("commitBox")) $("commitBox").hidden = !carded;

  if ($("joinRoom")) $("joinRoom").disabled = !live;
  if ($("joinHint")) {
    $("joinHint").textContent = !run ? "Nothing is open right now."
      : !live ? "This run has closed."
      : "";
  }
  if ($("meName")) $("meName").textContent = me ? me.name : "";

  syncShip(live);

  if ($("addCard"))  $("addCard").disabled  = !registered || !live;
  if ($("swapCard")) $("swapCard").hidden   = !carded || !live;

  if ($("cardState")) {
    if (!registered) $("cardState").textContent = "";
    else if (carded) $("cardState").innerHTML =
      `<span class="ok">Card on file${me.card_brand ? ` — ${escapeHtml(me.card_brand)} ••${escapeHtml(me.card_last4 || "")}` : ""}.</span> `
      + `Charged once, at the end, at the closing price.`;
    else $("cardState").textContent = "No card yet. Nothing is charged until the run closes, but the "
      + "card has to be there for a commitment to count.";
  }
  syncCommit();
  renderWall();
}

/* Where it ships. Only on runs with a ship fee. Saved address shows as text
   with a Change button; no address (or Change pressed) shows the form. */
let shipEditing = false;
function syncShip(live) {
  const box = $("shipBox");
  if (!box) return;
  const needs = !!run && run.ship_cents > 0;
  box.hidden = !needs || !me;
  if (box.hidden) return;
  if ($("shipFee")) $("shipFee").textContent = `· ${run.ship} per order, US only`;
  const s = me.ship_to;
  const showForm = !s || shipEditing;
  $("shipForm").hidden = !showForm;
  $("shipSaved").hidden = showForm;
  $("shipEdit").hidden = showForm || !live;
  if (s && !showForm) {
    $("shipSaved").textContent = `${s.name}\n${s.line1}${s.line2 ? "\n" + s.line2 : ""}\n${s.city}, ${s.state} ${s.postal}`;
  }
  if (showForm && s && $("shipLine1").dataset.filled !== "1") {
    $("shipName").value = s.name; $("shipLine1").value = s.line1; $("shipLine2").value = s.line2 || "";
    $("shipCity").value = s.city; $("shipState").value = s.state; $("shipPostal").value = s.postal;
    $("shipLine1").dataset.filled = "1";
  }
  $("shipSave").disabled = !live;
}

async function refreshMe() {
  if (!myToken) { me = null; syncJoin(); return; }
  try { me = (await Api.post("me", { token: myToken })).buyer; }
  catch (e) { me = null; myToken = null; try { localStorage.removeItem(tokenKey()); } catch (_) {} }
  syncJoin();
}

/* Back from the payment provider with ?card=1 and the webhook has not landed yet: `me`
   still says no card for a second or three. Ask again, a few times, rather
   than leave the reader on "No card yet" after they just added one. */
async function awaitCard() {
  for (const ms of [1500, 3000, 5000]) {
    if (me && me.has_card) return;
    await new Promise((r) => setTimeout(r, ms));
    await refreshMe();
  }
  if (me && !me.has_card) toast("Still waiting on the payment provider — reload in a moment if this does not change.", "warn");
}

/* ----------------------------------------------------------------- polling */

async function loadCurrent() {
  const s = await Api.get("current");
  serverSkew = s.now * 1000 - Date.now();

  const changed = !run || !s.run || run.code !== s.run.code;
  run = s.run; wall = s.wall || [];
  if (changed) { lastUnit = null; loadToken(); me = null; }
  // s.pool (the figure piece pool) is ignored: there are no figures on this page.

  if ($("runCode")) $("runCode").textContent = run ? run.code : "—";
  if ($("runTitle")) $("runTitle").textContent = run ? run.title : "Nothing open right now";

  renderPrice();
  renderItem();

  await refreshMe();   // → syncJoin() → renderWall(), with `me` fresh
  if (window.PSH_ADMIN_TOKEN) renderAdmin().catch(() => {});
}

async function poll() {
  try {
    const p = await Api.get("pulse");
    if (typeof p.now === "number") serverSkew = p.now * 1000 - Date.now();
    if (p.sig !== lastSig) { lastSig = p.sig; await loadCurrent(); }
  } catch (e) {}
}

function startClocks() {
  clearInterval(tickTimer); clearInterval(pollTimer);
  // Only the "time left" line moves on its own here — the price moves when
  // somebody commits, which the poll catches.
  tickTimer = setInterval(renderPrice, 1000);
  pollTimer = setInterval(poll, 5000);
  document.addEventListener("visibilitychange", () => { if (!document.hidden) poll(); });
}

/* ------------------------------------------------------------------ wiring */

function wirePublic() {
  if ($("qty")) $("qty").addEventListener("input", () => { $("qty").dataset.touched = "1"; });

  const join = async () => {
    const name = ($("buyerName").value || "").trim();
    const email = ($("buyerEmail").value || "").trim();
    if (!name)  { toast("A name for the wall.", "bad"); $("buyerName").focus(); return; }
    if (!email) { toast("An email — it is how you are told what happened.", "bad"); $("buyerEmail").focus(); return; }
    $("joinRoom").disabled = true;
    try {
      /* No figure fields: api.php register() fills in the default slugs itself
         when hat/build/shoes/item are absent. */
      const r = await Api.post("register", { name, email, token: myToken || undefined, ref: refCode || undefined });
      if (r.recovered) { toast(r.message, "warn"); return; }
      saveToken(r.token); me = r.buyer; lastSig = null;
      await loadCurrent();
      toast(me.has_card ? "You are on the wall." : "You are on the wall — now add a card.");
    } catch (e) { toast(e.message, "bad"); }
    finally { syncJoin(); }
  };
  if ($("joinRoom")) $("joinRoom").addEventListener("click", join);
  ["buyerName", "buyerEmail"].forEach((id) => {
    if ($(id)) $(id).addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); join(); } });
  });

  const toCardSetup = async () => {
    try { window.location.href = (await Api.post("setup_card", { token: myToken })).url; }
    catch (e) { toast(e.message, "bad"); }
  };
  if ($("addCard"))  $("addCard").addEventListener("click", toCardSetup);
  if ($("swapCard")) $("swapCard").addEventListener("click", toCardSetup);

  if ($("commitBtn")) $("commitBtn").addEventListener("click", async () => {
    const q = parseInt($("qty").value || "0", 10);
    if (isNaN(q) || q < 0) { toast("A whole number.", "bad"); return; }
    $("commitBtn").disabled = true;
    try {
      const r = await Api.post("pledge", { token: myToken, qty: q });
      toast(q === 0 ? "You are out. Nothing was charged."
                    : `Down for ${q} at ${r.unit} each — ${r.your_total} if it closed now.`, "good");
      $("qty").dataset.touched = "";
      lastSig = null;
      await loadCurrent();
    } catch (e) { toast(e.message, "bad"); }
    finally { syncCommit(); }
  });

  if ($("shipEdit")) $("shipEdit").addEventListener("click", () => {
    shipEditing = true; $("shipLine1").dataset.filled = ""; syncJoin();
  });
  if ($("shipSave")) $("shipSave").addEventListener("click", async () => {
    const v = (id) => ($(id).value || "").trim();
    $("shipSave").disabled = true;
    try {
      const r = await Api.post("ship_address", {
        token: myToken, name: v("shipName"), line1: v("shipLine1"), line2: v("shipLine2"),
        city: v("shipCity"), state: v("shipState").toUpperCase(), postal: v("shipPostal") });
      me = r.buyer; shipEditing = false;
      toast("Address saved.", "good");
    } catch (e) { toast(e.message, "bad"); }
    finally { syncJoin(); }
  });

  if ($("copyShare")) $("copyShare").addEventListener("click", async () => {
    const link = me && me.share_link;
    if (!link) return;
    try { await navigator.clipboard.writeText(link); toast("Link copied. Go and use it.", "good"); }
    catch (e) {
      /* Clipboard access is refused in plenty of ordinary situations — an
         insecure origin, a browser that wants a user gesture it did not see,
         a permission the reader declined. Select the text instead so the copy
         is still one keystroke away rather than a dead button. */
      const el = $("shareLink");
      if (el) {
        const rg = document.createRange(); rg.selectNodeContents(el);
        const sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(rg);
        toast("Selected — copy it with Ctrl+C.", "warn");
      }
    }
  });
}

/* ------------------------------------------------------------------- admin */

async function renderAdmin() {
  if (!window.PSH_ADMIN_TOKEN) return;
  const s = await Api.get("admin_state");

  if ($("adminRunLine")) {
    /* A settled run reports its FINAL quantity, not the live count. The live
       count only sums pledges still 'in' or 'charged', so a run whose charges
       failed would read "0 units" next to a real settlement — which looks like
       data loss rather than a payment problem. */
    const settled = s.run && (s.run.status === "settled" || s.run.status === "expired");
    const units = settled && s.run.final_qty !== null ? s.run.final_qty : (s.run ? s.run.qty : 0);
    $("adminRunLine").textContent = s.run
      ? `${s.run.code} — ${s.run.title} — ${s.run.status} — ${units} units at ${money(s.run.unit_cents)} `
        + `(floor ${s.run.floor_qty}${s.run.cap_qty ? ", cap " + s.run.cap_qty : ""})`
      : "No run open.";
  }
  if ($("modeNote")) $("modeNote").textContent = s.pay_mode === "test" ? "Payments are in TEST mode." : "";
  if (s.run) {
    if ($("aTitle") && !$("aTitle").value) $("aTitle").value = s.run.title;
    if ($("aBlurb") && !$("aBlurb").value) $("aBlurb").value = s.run.blurb;
  }

  const bb = $("adminBuyers");
  if (bb) {
    bb.innerHTML = "";
    (s.buyers || []).forEach((b) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(b.display_name)}${Number(b.barred) ? " <span class='bad'>barred</span>" : ""}</td>`
        + `<td>${escapeHtml(b.email)}${b.ship_line1
            ? `<br><small>ships to ${escapeHtml([b.ship_name, b.ship_line1, b.ship_line2, `${b.ship_city}, ${b.ship_state} ${b.ship_postal}`].filter(Boolean).join(" · "))}</small>`
            : (s.run && s.run.ship_cents > 0 ? "<br><small class='bad'>no address</small>" : "")}</td>`
        + `<td>${Number(b.ready) ? escapeHtml((b.card_brand || "card") + " ••" + (b.card_last4 || "")) : "<span class='bad'>none</span>"}</td>`
        + `<td>${escapeHtml(String(b.qty))} ${escapeHtml(b.pledge_status || "")}</td>`
        + `<td>${b.charged_cents !== null && b.charged_cents !== undefined ? escapeHtml(money(b.charged_cents)) : "—"}</td>`
        + `<td>${escapeHtml(b.invited_by || "—")} / brought ${escapeHtml(String(b.brought))}</td>`;
      const td = document.createElement("td");
      const btn = document.createElement("button");
      btn.type = "button"; btn.className = "ghost-btn";
      btn.textContent = Number(b.barred) ? "Unbar" : "Bar";
      btn.addEventListener("click", async () => {
        try { await Api.post("bar_buyer", { buyer_id: b.id, barred: !Number(b.barred) }); await renderAdmin(); }
        catch (e) { toast(e.message, "bad"); }
      });
      td.appendChild(btn); tr.appendChild(td);
      bb.appendChild(tr);
    });
    if ($("buyersEmpty")) $("buyersEmpty").hidden = (s.buyers || []).length > 0;
  }

  const fill = (id, rows, cells) => {
    const el = $(id); if (!el) return;
    el.innerHTML = "";
    (rows || []).forEach((r) => { const tr = document.createElement("tr"); tr.innerHTML = cells(r); el.appendChild(tr); });
  };
  fill("adminPayments", s.payments, (p) =>
    `<td>${escapeHtml(p.object)}</td><td>${escapeHtml(p.ref || "—")}</td>`
    + `<td>${escapeHtml(money(p.amount_cents))}</td><td>${escapeHtml(p.status)}</td><td>${escapeHtml(p.created_at)}</td>`);
  fill("adminNotices", s.notices, (n) =>
    `<td>${escapeHtml(n.to_email)}</td><td>${escapeHtml(n.role)}</td><td>${escapeHtml(n.subject)}</td>`
    + `<td>${Number(n.ok) ? "yes" : "<span class='bad'>no</span>"}</td>`);
  fill("adminAudit", s.audit, (a) =>
    `<td>${escapeHtml(a.action)}</td><td>${escapeHtml(a.detail || "")}</td><td>${escapeHtml(a.created_at)}</td>`);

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
      box.appendChild(row); pg.appendChild(box);
    });
    if ($("poolCount")) $("poolCount").textContent = `${n} pieces available. ★ = restricted.`;
  }

  const shots = $("adminShots");
  if (shots && s.run) {
    shots.innerHTML = "";
    (s.run.photos || []).forEach((p) => {
      const fig = document.createElement("figure");
      fig.className = "shot";
      fig.innerHTML = `<img src="${escapeHtml(p.url)}" alt="${escapeHtml(p.label)}" loading="lazy">`;
      const btn = document.createElement("button");
      btn.type = "button"; btn.className = "ghost-btn"; btn.textContent = "Remove";
      btn.addEventListener("click", async () => {
        try { await Api.post("delete_photo", { file: p.file }); lastSig = null; await loadCurrent(); }
        catch (e) { setStatus("photoStatus", e.message, true); }
      });
      fig.appendChild(btn); shots.appendChild(fig);
    });
  }
  if ($("videoHint") && s.run) {
    $("videoHint").textContent = `One MP4, up to ${prettyBytes(s.run.video_limit)}. `
      + `Anything larger is discarded by the server before this page sees it.`;
  }
  const clip = $("adminClip");
  if (clip && s.run) {
    clip.innerHTML = "";
    if (s.run.video) {
      const v = document.createElement("video");
      v.src = s.run.video.url; v.controls = true; v.preload = "metadata";
      if (s.run.video.poster) v.poster = s.run.video.poster;
      clip.appendChild(v);
    }
  }
}

/** The ladder rows in the drawer, as the operator types them. */
function tierRows() {
  return [...document.querySelectorAll("#tierRows .tier-row")].map((r) => ({
    qty: r.querySelector(".t-qty").value,
    price: r.querySelector(".t-price").value,
  })).filter((t) => t.qty !== "" && t.price !== "");
}

function addTierRow(qty, price) {
  const wrap = $("tierRows");
  if (!wrap) return;
  const div = document.createElement("div");
  div.className = "tier-row field-row";
  div.innerHTML = `<label class="field"><span>From qty</span><input class="t-qty" type="number" min="1" value="${qty ?? ""}"></label>`
    + `<label class="field"><span>Unit price ($)</span><input class="t-price" type="number" min="0" step="0.01" value="${price ?? ""}"></label>`;
  const rm = document.createElement("button");
  rm.type = "button"; rm.className = "ghost-btn"; rm.textContent = "Remove";
  rm.addEventListener("click", () => { div.remove(); previewLadder(); });
  div.appendChild(rm);
  wrap.appendChild(div);
  div.querySelectorAll("input").forEach((i) => i.addEventListener("input", previewLadder));
  previewLadder();
}

/** What the typed ladder would actually do, before anything is created. */
function previewLadder() {
  const el = $("tierPreview");
  if (!el) return;
  const rows = tierRows().map((t) => ({ q: parseInt(t.qty, 10), p: Math.round(parseFloat(t.price) * 100) }))
                         .filter((t) => t.q >= 1 && t.p > 0)
                         .sort((a, b) => a.q - b.q);
  if (!rows.length) { el.textContent = "Add at least one rung."; return; }
  if (rows[0].q !== 1) { el.textContent = "The first rung has to start at 1 — api.php will refuse this."; return; }
  let bad = null, last = null;
  rows.forEach((r) => { if (last !== null && r.p >= last) bad = r; last = r.p; });
  if (bad) {
    el.textContent = `Rung ${bad.q} at ${money(bad.p)} is not cheaper than the one before it. `
      + `api.php will refuse this.`;
    return;
  }
  el.textContent = rows.map((r) => (r.q === 1 ? `from 1: ${money(r.p)}` : `${r.q}+: ${money(r.p)}`)).join("  ·  ")
    + `  — a buyer taking 1 pays ${money(rows[0].p)} at worst and ${money(rows[rows.length - 1].p)} at best.`;
}

function wireAdmin() {
  if (!window.PSH_ADMIN_TOKEN) return;

  if ($("openAdmin")) $("openAdmin").addEventListener("click", () => {
    $("drawer").hidden = false;
    renderAdmin().catch((e) => toast(e.message, "bad"));
  });
  if ($("closeAdmin")) $("closeAdmin").addEventListener("click", () => { $("drawer").hidden = true; });
  if ($("addTier")) $("addTier").addEventListener("click", () => addTierRow("", ""));

  // Three rungs to start from, because an empty ladder editor is a puzzle.
  addTierRow(1, 12); addTierRow(25, 9); addTierRow(50, 7);

  const pickedPool = () =>
    [...document.querySelectorAll("[data-pool]")].filter((c) => c.checked).map((c) => c.value);

  if ($("openRun")) $("openRun").addEventListener("click", async () => {
    try {
      await Api.post("new_run", {
        title: $("nTitle").value, blurb: $("nBlurb").value,
        tiers: tierRows(),
        floor_qty: $("nFloor").value, cap_qty: $("nCap").value,
        max_per_buyer: $("nMax").value, hours: $("nHours").value, opens_in: $("nOpen").value,
        ship: $("nShip") ? ($("nShip").value || 0) : 0,
        pool: pickedPool(),
      });
      setStatus("openStatus", "Open.", false); lastSig = null; await loadCurrent();
    } catch (e) { setStatus("openStatus", e.message, true); }
  });

  if ($("saveRun")) $("saveRun").addEventListener("click", async () => {
    try {
      await Api.post("update_run", { title: $("aTitle").value, blurb: $("aBlurb").value,
                                     hours: $("aHours").value || undefined });
      setStatus("saveStatus", "Saved.", false); lastSig = null; await loadCurrent();
    } catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("closeNow")) $("closeNow").addEventListener("click", async () => {
    try { await Api.post("close_run", {}); setStatus("saveStatus", "Settled.", false);
          lastSig = null; await loadCurrent(); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });
  if ($("cancelRun")) $("cancelRun").addEventListener("click", async () => {
    try { await Api.post("cancel_run", {}); setStatus("saveStatus", "Cancelled. Nobody charged.", false);
          lastSig = null; await loadCurrent(); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });
  if ($("retryCharge")) $("retryCharge").addEventListener("click", async () => {
    try { const r = await Api.post("retry_charge", {});
          setStatus("saveStatus", `Retried ${r.retried}.`, false); await renderAdmin(); }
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
    [...f.files].forEach((x) => fd.append("photos[]", x));
    try {
      const r = await Api.form("upload_photo", fd);
      setStatus("photoStatus", `${r.saved.length} saved`
        + (r.skipped.length ? `, skipped: ${r.skipped.join("; ")}` : ""), r.skipped.length > 0);
      f.value = ""; lastSig = null; await loadCurrent();
    } catch (e) { setStatus("photoStatus", e.message, true); }
  });
  if ($("videoUpload")) $("videoUpload").addEventListener("click", async () => {
    const f = $("videoInput");
    if (!f || !f.files.length) { setStatus("videoStatus", "Pick a file first.", true); return; }
    const fd = new FormData(); fd.append("video", f.files[0]);
    try {
      const r = await Api.form("upload_video", fd);
      setStatus("videoStatus", `Uploaded ${prettyBytes(r.bytes)}.`, false);
      f.value = ""; lastSig = null; await loadCurrent();
    } catch (e) { setStatus("videoStatus", e.message, true); }
  });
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

  const q = new URLSearchParams(location.search);
  const t = q.get("t");
  /* ?r= is somebody's share code, and it has to survive until they finish
     registering — which may be several minutes and a scroll away. */
  const r = (q.get("r") || "").toUpperCase();
  if (/^[A-Z0-9]{8}$/.test(r)) {
    refCode = r;
    try { sessionStorage.setItem("psh_ref", r); } catch (e) {}
  } else {
    try { refCode = sessionStorage.getItem("psh_ref"); } catch (e) {}
  }
  if (t && /^[0-9a-f]{32}$/.test(t)) {
    myToken = t;
    try { localStorage.setItem("psh_token_pending", t); } catch (e) {}
  }
  const cardBack = q.get("card") === "1";
  if (cardBack) toast("Card saved. Give it a couple of seconds to register.", "good");
  if (q.get("card") === "0") toast("Card not saved — you cannot commit without one.", "warn");
  if (t || r || q.has("card")) history.replaceState(null, "", location.pathname);

  wirePublic();
  wireAdmin();

  try {
    await loadCurrent();
    if (refCode && !me) toast("Somebody sent you — joining through their link pushes the price down for both of you.", "good");
    const pending = (() => { try { return localStorage.getItem("psh_token_pending"); } catch (e) { return null; } })();
    if (pending) {
      try { localStorage.removeItem("psh_token_pending"); } catch (e) {}
      saveToken(pending);
      await refreshMe();
      if (me && !cardBack) toast(`Welcome back, ${me.name}.`);
    }
    if (cardBack) awaitCard().catch(() => {});
  } catch (e) { toast(e.message, "bad"); }

  await renderHistory();
  startClocks();
})();
