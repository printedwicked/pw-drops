/**
 * Last Call — the page.
 * =====================
 *
 * The distinctive thing this file does is VERIFY. After the close, the server
 * publishes the salt and every amount, and this page recomputes the entire
 * commitment chain in the visitor's own browser before it will show them a
 * result. If a link does not recompute, the page says so in red instead of
 * showing a winner.
 *
 * That matters because it is the only claim on the page a visitor can check
 * rather than take. A server that says "verified" has said nothing — it is the
 * party you would be checking. SubtleCrypto in the reader's browser, over data
 * the reader can also fetch themselves, is a different kind of statement.
 */

let round = null, room = [], chain = [], pool = null;
let pickerMounted = false;   // see the note where Picker.mount is called
let me = null, myToken = null;
let serverSkew = 0, lastSig = null;
let pollTimer = null, tickTimer = null;
let revealed = false, reducedMotion = false;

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
  h() { return window.LC_ADMIN_TOKEN ? { "X-Admin-Token": window.LC_ADMIN_TOKEN } : {}; },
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

/** Matches money() in core.php. */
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
  const m = Math.floor((sec % 3600) / 60), s = sec % 60;
  if (d) return `${d}d ${String(h).padStart(2,"0")}h`;
  if (h) return `${h}:${String(m).padStart(2,"0")}:${String(s).padStart(2,"0")}`;
  return `${m}:${String(s).padStart(2,"0")}`;
}

const serverNow = () => Math.floor((Date.now() + serverSkew) / 1000);

/* ============================================================== the verifier */

async function sha256Hex(str) {
  const buf = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(str));
  return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, "0")).join("");
}

/**
 * Recompute the whole chain from what the server has published.
 *
 * The input string must match commitFor() in api.php exactly — same fields,
 * same order, same separator. If that ever drifts, this reports a broken chain
 * on a chain that is fine, which is a worse failure than not checking at all,
 * so the format lives in one comment in each file and nowhere else:
 *
 *     salt | round_id | bidder_id | amount_cents | nonce | prev_hash
 */
async function verifyChain(r, links) {
  if (!window.crypto || !crypto.subtle) {
    return { state: "unavailable",
             why: "This browser will not do SHA-256 for a page without a secure connection." };
  }
  if (!r || !r.seal_salt) return { state: "sealed" };

  const saltOk = (await sha256Hex(r.seal_salt)) === r.seal_hash;
  if (!saltOk) {
    return { state: "bad", why: "The published salt does not hash to the seal that was posted "
                                + "before bidding opened." };
  }

  let prev = r.seal_hash;
  for (const l of links) {
    if (l.prev_hash !== prev) {
      return { state: "bad", why: `Bid #${l.id} does not point at the bid before it.` };
    }
    const want = await sha256Hex(
      `${r.seal_salt}|${r.id}|${l.bidder_id}|${l.amount_cents}|${l.nonce}|${prev}`);
    if (want !== l.commit_hash) {
      return { state: "bad", why: `Bid #${l.id} does not match the commitment published for it.` };
    }
    prev = l.commit_hash;
  }
  return { state: "ok", n: links.length };
}

async function paintVerdict() {
  const el = $("verdict");
  if (!el) return;
  if (!round || !round.over) { el.hidden = true; return; }
  el.hidden = false;
  el.className = "verdict verdict--busy";
  el.textContent = "Checking the chain in your browser…";

  let v;
  try { v = await verifyChain(round, chain); }
  catch (e) { v = { state: "bad", why: e.message }; }

  if (v.state === "ok") {
    el.className = "verdict verdict--ok";
    el.innerHTML = `<b>Chain verified in your browser.</b> All ${v.n} commitment`
      + `${v.n === 1 ? "" : "s"} recompute from the published salt, and each one points at the one `
      + `before it. Nothing was added, removed, altered or reordered after it was placed.`;
  } else if (v.state === "bad") {
    el.className = "verdict verdict--bad";
    el.innerHTML = `<b>The chain does not verify.</b> ${escapeHtml(v.why)} `
      + `Do not trust the result above — tell me, because either something is broken or something `
      + `is wrong.`;
  } else if (v.state === "unavailable") {
    el.className = "verdict verdict--busy";
    el.textContent = v.why;
  } else {
    el.className = "verdict verdict--busy";
    el.textContent = "Still sealed — nothing to check until the clock stops.";
  }
}

/* ------------------------------------------------------------------ render */

function renderClock() {
  const c = $("clock"), lab = $("clockLabel"), cnt = $("counts");
  if (!c) return;
  if (!round) {
    c.textContent = "—";
    if (lab) lab.textContent = "No round is open right now.";
    if (cnt) cnt.textContent = "";
    return;
  }
  const now = serverNow();
  const left = round.closes_epoch - now;

  if (round.over) {
    c.textContent = "closed";
    if (lab) lab.innerHTML = `Every envelope is open.`;
  } else if (now < round.opens_epoch) {
    c.textContent = sayLeft(round.opens_epoch - now);
    if (lab) lab.innerHTML = `until bidding opens.`;
  } else {
    c.textContent = sayLeft(left);
    if (lab) lab.innerHTML = `until every bid opens at once. `
      + `Nothing is visible before then — not to the room, not to me.`;
  }
  if (cnt) {
    cnt.textContent = round.bid_count === 0
      ? `${round.room_size} in the room · no bids yet`
      : `${round.room_size} in the room · ${round.bid_count} sealed bid${round.bid_count === 1 ? "" : "s"}`;
  }

  const sl = $("sealLine");
  if (sl) {
    sl.innerHTML = round.over
      ? `Seal <b>${escapeHtml(round.seal_hash)}</b><br>Salt <b>${escapeHtml(round.seal_salt || "")}</b>`
      : `Published before the first bid — seal <b>${escapeHtml(round.seal_hash)}</b>. `
        + `The salt behind it stays secret until the close.`;
  }
  syncSeal();
}

function renderRoom() {
  const n = room.length;
  if ($("headCount")) $("headCount").textContent = n ? `(${n})` : "";
  if ($("roomText")) {
    const bid = room.filter((m) => m.has_bid).length;
    $("roomText").textContent = !n ? "Nobody here yet — be the first to stand in it."
      : `${n} here, ${bid} of them holding a sealed envelope.`;
  }
  Board.setState({
    // ready: false draws "CAN'T BID / NO CARD" over a figure with no card on
    // file (board.js); without it the board cannot tell who can bid.
    bidders: room.map((b) => ({ id: b.id, name: b.name, spec: b.spec, ready: !!b.has_card })),
    // Nobody leads a sealed auction. The podium stays empty until the winner is
    // known, which is exactly the shape of the thing.
    leaderId: (round && round.over && round.winner_name)
      ? (room.find((m) => m.name === round.winner_name) || {}).id ?? null : null,
    priceCents: (round && round.over && round.winner_pay_cents) ? round.winner_pay_cents : 0,
    status: round && round.over ? "ended" : "live",
    meId: me ? me.id : null,
    engine: "sealed",
    awaitingPay: !!(round && round.over && round.charge_status && round.charge_status !== "paid"),
  });
}

function renderReveal() {
  const box = $("revealBox");
  if (!box) return;
  if (!round || !round.over) { box.hidden = true; revealed = false; return; }
  box.hidden = false;

  const won = round.winner_pay_cents !== null && round.winner_pay_cents !== undefined;
  $("revealHead").textContent = won
    ? `${round.winner_name || "Somebody"} takes it`
    : "Nobody takes it";
  $("revealPrice").textContent = won
    ? `bid ${money(round.winner_bid_cents)} · pays ${money(round.winner_pay_cents)}`
    : (round.has_reserve ? "Nothing reached the reserve." : "No bids.");

  const note = $("revealNote");
  if (note) {
    if (!won) { note.textContent = "Nobody was charged."; }
    else if (round.pricing === "second" && round.saved > 0) {
      note.innerHTML = `Second price: the winner pays one increment over the next best bid of `
        + `<em>${money(round.runner_up_cents)}</em>, not their own — so they keep `
        + `<em>${money(round.saved)}</em>. Which is also why bidding their real number was the `
        + `right move: it could only ever have cost them what somebody else genuinely offered.`;
    } else if (round.pricing === "second") {
      note.textContent = "The next best bid was close enough that the winner pays their own number.";
    } else {
      note.textContent = "First price: the winner pays exactly what they bid.";
    }
  }

  const body = $("chainBody");
  if (body) {
    body.innerHTML = "";
    const topLive = chain.filter((l) => !l.superseded)
      .reduce((a, l) => (a && a.amount_cents >= l.amount_cents ? a : l), null);
    chain.forEach((l, i) => {
      const tr = document.createElement("tr");
      if (l.superseded) tr.className = "is-dead";
      else if (topLive && l.id === topLive.id) tr.className = "is-win";
      tr.innerHTML = `<td>${i + 1}</td><td>${escapeHtml(l.name)}</td>`
        + `<td>${l.amount_cents !== undefined ? escapeHtml(money(l.amount_cents)) : "sealed"}</td>`
        + `<td>${escapeHtml((l.at && l.at.label) || "")}</td>`
        + `<td class="hash">${escapeHtml(l.commit_hash)}</td>`;
      body.appendChild(tr);
    });
  }

  if (!revealed) { revealed = true; paintVerdict(); }
}

function renderItem() {
  const sec = $("shotSection");
  if (!round) { if (sec) sec.hidden = true; return; }
  if ($("roundBlurb")) $("roundBlurb").textContent = round.blurb || "";
  const grid = $("roundShots");
  if (grid) {
    grid.innerHTML = "";
    (round.photos || []).forEach((p) => {
      const fig = document.createElement("figure");
      fig.className = "shot";
      const img = document.createElement("img");
      img.src = p.url; img.alt = p.label; img.loading = "lazy";
      fig.appendChild(img);
      grid.appendChild(fig);
    });
  }
  const clip = $("roundClip");
  if (clip) {
    clip.innerHTML = "";
    clip.hidden = !round.video;
    if (round.video) {
      const v = document.createElement("video");
      v.src = round.video.url;
      if (round.video.poster) v.poster = round.video.poster;
      v.controls = true; v.playsInline = true; v.preload = "metadata";
      clip.appendChild(v);
    }
  }
  if (sec) sec.hidden = !(round.blurb || (round.photos || []).length || round.video);
}

async function renderHistory() {
  try {
    const h = await Api.get("history");
    const body = $("ledgerBody"), empty = $("ledgerEmpty");
    if (!body) return;
    body.innerHTML = "";
    (h.rounds || []).forEach((r) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(r.title)}</td><td>${escapeHtml(String(r.bid_count))}</td>`
        + `<td>${r.winner_bid_cents !== null ? escapeHtml(money(r.winner_bid_cents)) : "—"}</td>`
        + `<td>${r.winner_pay_cents !== null ? escapeHtml(money(r.winner_pay_cents)) : "<span class='bad'>unsold</span>"}</td>`
        + `<td>${escapeHtml(r.winner_name || "—")}</td>`;
      body.appendChild(tr);
    });
    if (empty) empty.hidden = (h.rounds || []).length > 0;
  } catch (e) {}
}

/* ------------------------------------------------------------------- steps */

function tokenKey() { return "lc_token_" + (round ? round.code : "none"); }
function loadToken() { try { myToken = localStorage.getItem(tokenKey()); } catch (e) { myToken = null; } }
function saveToken(t) { myToken = t; try { localStorage.setItem(tokenKey(), t); } catch (e) {} }

function syncSeal() {
  const live = !!round && !round.over && serverNow() >= round.opens_epoch;
  const can = live && !!me && !!(me && me.has_card) && !(me && me.barred);
  if ($("sealBid")) {
    $("sealBid").disabled = !can;
    $("sealBid").textContent = (me && me.my_bid !== null && me.my_bid !== undefined) ? "Change it" : "Seal it";
  }
  if ($("bidAmount")) $("bidAmount").disabled = !can;

  const line = $("myBidLine");
  if (!line) return;
  if (!round)            line.textContent = "";
  else if (round.over && me && me.my_bid != null)
                         line.innerHTML = `You bid <strong>${money(me.my_bid)}</strong>.`;
  else if (round.over)   line.textContent = "You did not bid in this one.";
  else if (!me)          line.textContent = "Stand in the room first — step 1.";
  else if (!me.has_card) line.textContent = "Put a card down first — step 2.";
  else if (me.my_bid == null)
                         line.textContent = `Minimum ${money(round.min_cents)}. Nobody sees it, including me.`;
  else line.innerHTML = `<strong>Sealed at ${money(me.my_bid)}.</strong> Only you can see that. `
       + `Change it as often as you like until the clock stops.<br>`
       + `<code>${escapeHtml(me.my_commit || "")}</code>`;
}

function syncSteps() {
  const registered = !!me, carded = !!(me && me.has_card);
  const live = !!round && !round.over;

  [["stepOne", !registered], ["stepTwo", registered && !carded], ["stepThree", carded]]
    .forEach(([id, on]) => { const el = $(id); if (el) el.classList.toggle("is-active", !!on); });

  if ($("joinRoom")) {
    $("joinRoom").disabled = !live;
    $("joinRoom").textContent = !registered ? "Stand in the room"
                              : (me && me.name_locked) ? "Update my figure"
                              : "Update my figure and name";
  }
  /* A card on file does not disable this. setup_card accepts a second run and
     the charge reads payment_method at the close, so swapping is supported and
     retroactive. The auction shipped with this greyed out and a bidder had no
     way to pay from another account. */
  if ($("addCard")) {
    $("addCard").disabled = !registered || !live;
    $("addCard").textContent = carded ? "Use a different card" : "Add a card with the payment provider";
  }
  if ($("cardState")) {
    if (!registered) $("cardState").textContent = "Finish step 1 first.";
    else if (carded) $("cardState").innerHTML =
      `<span class="ok">Card on file${me.card_brand ? ` — ${escapeHtml(me.card_brand)} ••${escapeHtml(me.card_last4 || "")}` : ""}.</span> `
      + `You can bid. Only charged if you win.`;
    else $("cardState").textContent = "No card yet — you cannot bid until there is one.";
  }
  syncSeal();
}

function renderRules() {
  const n = $("ruleNote"), p = $("pricingNote");
  if (!round) return;
  const second = round.pricing === "second";
  if (n) {
    n.innerHTML = second
      ? `<b>Second price.</b> If you win, you pay one increment over the NEXT highest bid — not your `
        + `own. Bid ${money(round.min_cents * 20)} against a field whose best is ${money(round.min_cents * 12)} `
        + `and you pay ${money(round.min_cents * 12 + round.increment_cents)}.<br><br>`
        + `That is not generosity, it is what makes the game boring to play badly. There is no `
        + `advantage in guessing what anyone else will do, so the only sensible bid is the honest `
        + `one: what is this actually worth to you? Bid that.`
      : `<b>First price.</b> If you win, you pay exactly what you bid. Bid too high and you overpay; `
        + `bid too low and somebody else takes it. The increment is ${money(round.increment_cents)} `
        + `and the minimum is ${money(round.min_cents)}.`;
  }
  if (p) {
    p.innerHTML = (second
      ? `Second price — the winner pays one increment over the next highest bid, not their own. `
      : `First price — the winner pays what they bid. `)
      + `Your card is held by the payment provider, never here, and only the winner is charged. `
      + `<span id="modeNote">${(p.querySelector("#modeNote") || {}).textContent || ""}</span>`;
  }
}

async function refreshMe() {
  if (!myToken) { me = null; syncSteps(); return; }
  try { me = (await Api.post("me", { token: myToken })).bidder; }
  catch (e) {
    me = null; myToken = null;
    try { localStorage.removeItem(tokenKey()); } catch (_) {}
  }
  syncSteps();
}

/* ----------------------------------------------------------------- polling */

async function loadCurrent() {
  const s = await Api.get("current");
  serverSkew = s.now * 1000 - Date.now();

  const changed = !round || !s.round || round.code !== s.round.code;
  const wasOver = !!(round && round.over);
  round = s.round; room = s.room || []; chain = s.chain || [];

  if (changed) { Board.reset(); revealed = false; loadToken(); me = null; }
  if (round && round.over && !wasOver) revealed = false;   // re-verify on a fresh close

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
    Picker.mount({ pool, spec: (me && me.spec) || Picker.spec });
  }

  if ($("roundCode")) $("roundCode").textContent = round ? round.code : "—";
  if ($("roundTitle")) $("roundTitle").textContent = round ? round.title : "Nothing open right now";

  renderRules();
  renderClock();
  renderRoom();
  renderItem();
  renderReveal();

  if (round && round.over && !revealed) { revealed = true; paintVerdict(); }

  await refreshMe();
  if (window.LC_ADMIN_TOKEN) renderAdmin().catch(() => {});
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
  tickTimer = setInterval(renderClock, 1000);
  pollTimer = setInterval(poll, 5000);
  /* A backgrounded tab has its timers throttled, so a reader coming back could
     see a clock a minute stale — on this page that could mean a countdown still
     running on a round that has already opened everything. */
  document.addEventListener("visibilitychange", () => { if (!document.hidden) poll(); });
}

/* ------------------------------------------------------------------ wiring */

function wirePublic() {
  if ($("randomise")) $("randomise").addEventListener("click", () => Picker.randomise());

  if ($("joinRoom")) $("joinRoom").addEventListener("click", async () => {
    const name = ($("bidderName").value || "").trim();
    const email = ($("bidderEmail").value || "").trim();
    if (!name)  { toast("A name for the board.", "bad"); return; }
    if (!email) { toast("An email — it is how you are told what happened.", "bad"); return; }
    const s = Picker.spec;
    try {
      const r = await Api.post("register", { name, email, token: myToken || undefined,
                                             hat: s.hat, build: s.build, shoes: s.shoes, item: s.item });
      if (r.recovered) { toast(r.message, "warn"); return; }
      saveToken(r.token); me = r.bidder; lastSig = null;
      await loadCurrent();
      toast(me.has_card ? "You are in the room." : "You are in the room — now put a card down.");
      if (!me.has_card && $("stepTwo")) {
        $("stepTwo").scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block: "center" });
      }
    } catch (e) { toast(e.message, "bad"); }
  });

  if ($("addCard")) $("addCard").addEventListener("click", async () => {
    try { window.location.href = (await Api.post("setup_card", { token: myToken })).url; }
    catch (e) { toast(e.message, "bad"); }
  });

  if ($("sealBid")) $("sealBid").addEventListener("click", async () => {
    const v = $("bidAmount").value;
    if (v === "" || Number(v) <= 0) { toast("A number.", "bad"); return; }
    $("sealBid").disabled = true;
    try {
      const r = await Api.post("bid", { token: myToken, amount: v });
      toast(r.message, "good");
      $("bidAmount").value = "";
      lastSig = null;
      await loadCurrent();
    } catch (e) { toast(e.message, "bad"); }
    finally { syncSeal(); }
  });
}

/* ------------------------------------------------------------------- admin */

async function renderAdmin() {
  if (!window.LC_ADMIN_TOKEN) return;
  const s = await Api.get("admin_state");

  if ($("adminRoundLine")) {
    $("adminRoundLine").textContent = s.round
      ? `${s.round.code} — ${s.round.title} — ${s.round.status} — ${s.round.bid_count} sealed bid(s) `
        + `from ${s.round.room_size} in the room`
      : "No round open.";
  }
  if ($("sealedNote")) {
    $("sealedNote").textContent = s.sealed
      ? "Bids are sealed. Amounts are withheld from this drawer too, until the close."
      : "Open. Every amount is published below.";
  }
  if ($("modeNote")) $("modeNote").textContent = s.pay_mode === "test" ? "Payments are in TEST mode." : "";

  if (s.round) {
    if ($("aTitle") && !$("aTitle").value) $("aTitle").value = s.round.title;
    if ($("aBlurb") && !$("aBlurb").value) $("aBlurb").value = s.round.blurb;
  }

  const bb = $("adminBidders");
  if (bb) {
    bb.innerHTML = "";
    (s.bidders || []).forEach((b) => {
      const tr = document.createElement("tr");
      tr.innerHTML = `<td>${escapeHtml(b.display_name)}${Number(b.barred) ? " <span class='bad'>barred</span>" : ""}</td>`
        + `<td>${escapeHtml(b.email)}</td>`
        + `<td>${Number(b.ready) ? escapeHtml((b.card_brand || "card") + " ••" + (b.card_last4 || "")) : "<span class='bad'>none</span>"}</td>`
        + `<td>${Number(b.has_bid) ? "sealed" : "—"}${Number(b.revisions) > 1 ? ` (${b.revisions} versions)` : ""}</td>`
        + `<td>${b.bid_cents !== undefined && b.bid_cents !== null ? escapeHtml(money(b.bid_cents)) : (s.sealed ? "<em>sealed</em>" : "—")}</td>`;
      const td = document.createElement("td");
      const btn = document.createElement("button");
      btn.type = "button"; btn.className = "ghost-btn";
      btn.textContent = Number(b.barred) ? "Unbar" : "Bar";
      btn.addEventListener("click", async () => {
        try { await Api.post("bar_bidder", { bidder_id: b.id, barred: !Number(b.barred) }); await renderAdmin(); }
        catch (e) { toast(e.message, "bad"); }
      });
      td.appendChild(btn); tr.appendChild(td);
      bb.appendChild(tr);
    });
    if ($("biddersEmpty")) $("biddersEmpty").hidden = (s.bidders || []).length > 0;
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
  if (shots && s.round) {
    shots.innerHTML = "";
    (s.round.photos || []).forEach((p) => {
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
  if ($("videoHint") && s.round) {
    $("videoHint").textContent = `One MP4, up to ${prettyBytes(s.round.video_limit)}. `
      + `Anything larger is discarded by the server before this page sees it.`;
  }
  const clip = $("adminClip");
  if (clip && s.round) {
    clip.innerHTML = "";
    if (s.round.video) {
      const v = document.createElement("video");
      v.src = s.round.video.url; v.controls = true; v.preload = "metadata";
      if (s.round.video.poster) v.poster = s.round.video.poster;
      clip.appendChild(v);
    }
  }
}

function wireAdmin() {
  if (!window.LC_ADMIN_TOKEN) return;

  if ($("openAdmin")) $("openAdmin").addEventListener("click", () => {
    $("drawer").hidden = false;
    renderAdmin().catch((e) => toast(e.message, "bad"));
  });
  if ($("closeAdmin")) $("closeAdmin").addEventListener("click", () => { $("drawer").hidden = true; });

  const pickedPool = () =>
    [...document.querySelectorAll("[data-pool]")].filter((c) => c.checked).map((c) => c.value);

  if ($("openRound")) $("openRound").addEventListener("click", async () => {
    try {
      await Api.post("new_round", {
        title: $("nTitle").value, blurb: $("nBlurb").value,
        min: $("nMin").value, increment: $("nInc").value, reserve: $("nReserve").value,
        hours: $("nHours").value, opens_in: $("nOpen").value,
        pricing: $("nPricing").value, pool: pickedPool(),
      });
      setStatus("openStatus", "Open. The seal is published; the salt is not.", false);
      lastSig = null; await loadCurrent();
    } catch (e) { setStatus("openStatus", e.message, true); }
  });

  if ($("saveRound")) $("saveRound").addEventListener("click", async () => {
    try {
      await Api.post("update_round", { title: $("aTitle").value, blurb: $("aBlurb").value,
                                       pool: pickedPool().length ? pickedPool() : undefined });
      setStatus("saveStatus", "Saved.", false); lastSig = null; await loadCurrent();
    } catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("closeNow")) $("closeNow").addEventListener("click", async () => {
    try { await Api.post("close_round", {}); setStatus("saveStatus", "Closed. Everything is open now.", false);
          lastSig = null; await loadCurrent(); }
    catch (e) { setStatus("saveStatus", e.message, true); }
  });

  if ($("cancelRound")) $("cancelRound").addEventListener("click", async () => {
    try { await Api.post("cancel_round", {}); setStatus("saveStatus", "Cancelled. Nobody was charged.", false);
          lastSig = null; await loadCurrent(); }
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
    const fd = new FormData();
    fd.append("video", f.files[0]);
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
  const board = $("board");
  if (board) Board.mount(board);

  const q = new URLSearchParams(location.search);
  const t = q.get("t");
  if (t && /^[0-9a-f]{32}$/.test(t)) {
    try { localStorage.setItem("lc_token_pending", t); } catch (e) {}
    myToken = t;
  }
  if (q.get("card") === "1") toast("Card saved. Give it a couple of seconds to register.", "good");
  if (q.get("card") === "0") toast("Card not saved — you cannot bid without one.", "warn");
  // A ?t= link is somebody's identity arriving from an email. Strip it from the
  // address bar so it does not end up in a screenshot, a bookmark or a referer.
  if (t || q.has("card")) history.replaceState(null, "", location.pathname);

  wirePublic();
  wireAdmin();

  try {
    await loadCurrent();
    const pending = (() => { try { return localStorage.getItem("lc_token_pending"); } catch (e) { return null; } })();
    if (pending) {
      try { localStorage.removeItem("lc_token_pending"); } catch (e) {}
      saveToken(pending);
      await refreshMe();
      if (me) toast(`Welcome back, ${me.name}.`);
    }
  } catch (e) { toast(e.message, "bad"); }

  await renderHistory();
  startClocks();
})();
