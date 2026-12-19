/* Ticket Wall — front end
 *
 * Two modes:
 *   API_MODE = "demo"  → everything runs in memory in this tab, payment is faked
 *   API_MODE = "live"  → talks to api.php; checkout is not part of this release (501)
 *
 * The buying flow is three steps and one rule: a ticket is *held* the moment
 * it is tapped, and only becomes *paid* when your payment webhook says so. Holds
 * expire on their own, so an abandoned basket can't lock the wall.
 *
 * What is actually being sold is a sticker. Each one carries a numbered raffle
 * ticket, and the ticket is what the wall shows — the designs themselves are
 * handed out at random from a bag, so nothing in here maps a design to a
 * ticket number, and nothing should start to.
 */

const API_MODE = "live";
const API_BASE = "api.php";
const HOLD_MINUTES = 10;

/* Sticker designs per run. Five is the admin drawer's limit and the server's;
   change it in both places or the drawer will offer a sixth that api.php
   refuses. */
const STICKER_MAX   = 5;
const STICKER_BYTES = 4 * 1024 * 1024;
const STICKER_TYPES = ["image/png", "image/jpeg", "image/webp", "image/gif"];

/* Demo mode keeps the art in localStorage as data URLs, so the originals are
   shrunk first — a 4 MB PNG would blow the storage quota on its own and take
   the rest of the demo state down with it. */
const STICKER_EDGE = 512;

/* Matches PRIZE_BLURB_MAX in api.php and the textarea's maxlength. */
const PRIZE_BLURB_MAX = 400;

/* ------------------------------------------------------------------ utils */

const $ = (id) => document.getElementById(id);

/* ---- Is the drawer on this page at all? ---------------------------------
   index.php is the buyer's wall and no longer emits any admin markup; only
   admin.php does, and only after HTTP Basic auth. So on the public page every
   $("prizeTitle"), $("adminStats"), $("stickerDrop") and friend returns null.

   Rather than making $() lie by handing back a stub object — which turns a
   missing element into a silent no-op everywhere, including where it would be
   a real bug — the admin code paths are gated on this one boolean and simply
   do not run. A null dereference on the buyer's page is a blank wall; there is
   no version of that worth risking to save a few guards. */
const ADMIN_UI = !!document.getElementById("drawer");
const money = (n) => "$" + Number(n).toFixed(2).replace(/\.00$/, "");
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

function randomInt(max) {
  if (window.crypto && crypto.getRandomValues) {
    const buf = new Uint32Array(1);
    const limit = Math.floor(0xffffffff / max) * max;
    let v;
    do { crypto.getRandomValues(buf); v = buf[0]; } while (v >= limit);
    return v % max;
  }
  return Math.floor(Math.random() * max);
}

function randomHex(bytes) {
  const a = new Uint8Array(bytes);
  if (window.crypto && crypto.getRandomValues) crypto.getRandomValues(a);
  else for (let i = 0; i < bytes; i++) a[i] = Math.floor(Math.random() * 256);
  return [...a].map((b) => b.toString(16).padStart(2, "0")).join("");
}

/* crypto.subtle needs a secure context; falls back to a short non-crypto digest
   when the page is opened straight off the filesystem. */
async function sha256(text) {
  if (window.crypto && crypto.subtle) {
    const buf = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(text));
    return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, "0")).join("");
  }
  let h1 = 0x811c9dc5, h2 = 0x1000193;
  for (let i = 0; i < text.length; i++) {
    h1 = Math.imul(h1 ^ text.charCodeAt(i), 16777619) >>> 0;
    h2 = Math.imul(h2 + text.charCodeAt(i), 2654435761) >>> 0;
  }
  return (h1.toString(16) + h2.toString(16)).padEnd(16, "0") + " (unsealed: no crypto.subtle)";
}

function ticketCode(gameCode, index) {
  const letters = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
  let tail = "";
  for (let i = 0; i < 4; i++) tail += letters[randomInt(letters.length)];
  return `${gameCode}-${String(index + 1).padStart(3, "0")}-${tail}`;
}

/* ------------------------------------------------------------ admin token */
/* Admin actions are authenticated by a header, not a session — api.php checks
   X-Admin-Token against config.php. Keeping it in a field the operator fills
   in once (and localStorage after that) means the token never has to be
   printed into the page for everyone to read. */

const ADMIN_KEY = "ticketwall.admin";

/* The field stays — it is how you override or clear the token — but the page
   arrives with it already filled from config.php, so the first thing an
   operator does is no longer "go and find a 48-character string". */
const adminToken = () =>
  (($("adminToken") && $("adminToken").value.trim()) || window.SB_ADMIN_TOKEN || "");
const adminHeader = () => (adminToken() ? { "X-Admin-Token": adminToken() } : {});

function loadAdminToken() {
  const field = $("adminToken");
  if (!field) return;
  try {
    const saved = localStorage.getItem(ADMIN_KEY);
    if (saved) { field.value = saved; return; }
  } catch (err) { /* storage blocked — fall through to the injected one */ }
  /* Nothing saved: show the token the page was handed, so the field reads as
     configured rather than as an empty box waiting for homework. */
  if (window.SB_ADMIN_TOKEN) field.value = window.SB_ADMIN_TOKEN;
}

function saveAdminToken() {
  try {
    const t = adminToken();
    if (t) localStorage.setItem(ADMIN_KEY, t);
    else localStorage.removeItem(ADMIN_KEY);
  } catch (err) { /* nothing to save into */ }
}

/* The escaper is pwEsc in ../shared/escape.js (& < > " '). Kept as a hoisted
   function under the old name so call sites did not change. */
function escapeHtml(str) { return pwEsc(str); }

/* --------------------------------------------------------- demo data store */

const DEMO_KEY = "ticketwall.demo.v1";

const DemoStore = {
  game: null,
  history: [],

  /* Demo state survives a refresh so multi-step testing doesn't restart from
     scratch. Wrapped in try/catch because private browsing and some embedded
     previews block storage outright — losing persistence is fine, throwing is not. */
  save() {
    try {
      localStorage.setItem(DEMO_KEY, JSON.stringify({
        game: this.game, history: this.history, cart: cartToken, v: 1
      }));
    } catch (err) {
      if (!DemoStore._warned) {
        DemoStore._warned = true;
        console.info("[Ticket Wall] storage unavailable — demo state won't survive a refresh.");
      }
    }
  },

  /* A game saved by an older build of this page is missing whatever fields
     were added since — the sticker run and the prize were both bolted on
     after the first version shipped. Rather than making every reader defend
     itself, or bumping DEMO_KEY and throwing away a wall someone is halfway
     through selling, saved state is brought up to the current shape once,
     here, on the way in. Anything added later belongs in this function. */
  normalise(g) {
    if (!g) return g;
    if (!Array.isArray(g.stickers)) g.stickers = [];
    if (typeof g.prizeBlurb !== "string") g.prizeBlurb = "";
    if (typeof g.prizePhoto !== "string") g.prizePhoto = null;
    /*
       from before that has neither key; built here from whatever it does have
       so the renderers never test for their existence. */
    if (!Array.isArray(g.prizePhotos)) {
      g.prizePhotos = g.prizePhoto ? [{ src: g.prizePhoto, file: "photo" }] : [];
    }
    if (typeof g.prizeVideo === "undefined") g.prizeVideo = null;
    if (typeof g.prizePhotoMax !== "number") g.prizePhotoMax = 10;
    if (typeof g.prize !== "string" || !g.prize) g.prize = "the artwork";
    if (!g.pool || !Array.isArray(g.pool.items)) g.pool = { items: defaultPoolItems() };
    if (!Array.isArray(g.stubs)) g.stubs = [];
    return g;
  },

  load() {
    try {
      const raw = localStorage.getItem(DEMO_KEY);
      if (!raw) return null;
      const saved = JSON.parse(raw);
      if (!saved || !saved.game) return null;
      this.game = this.normalise(saved.game);
      this.history = saved.history || [];
      this.save();          // write the upgraded shape back, so this runs once
      return saved;
    } catch (err) {
      return null;
    }
  },

  clear() {
    try { localStorage.removeItem(DEMO_KEY); } catch (err) { /* nothing to clear */ }
    this.game = null;
    this.history = [];
  },

  async newGame({ title, slots, price, prize, items }) {
    const seed = randomHex(16);
    const code = "TW" + String(1000 + randomInt(9000));
    this.game = {
      id: Date.now(),
      code,
      title: title || "Untitled game",
      prize: prize || "the artwork",
      slotCount: slots,
      price,
      status: "open",
      pool: { items: items && items.length ? items : defaultPoolItems() },
      // a fresh run starts with no art; the admin uploads this game's designs
      stickers: [],
      prizeBlurb: "",
      prizePhoto: null,
      prizePhotos: [],
      prizeVideo: null,
      serverSeed: seed,
      sealHash: await sha256(seed),
      stubs: Array.from({ length: slots }, (_, i) => ({
        index: i, status: "open", cart: null, holder: null, email: null, code: null, spec: null, at: null
      })),
      winner: null
    };
    this.save();
    return this.game;
  },

  /* Demo stand-in for the uploads folder. Same shape the server returns, so
     everything downstream of here cannot tell the two apart. */
  async addStickers(files) {
    if (!this.game) throw new Error("Start a game before uploading its stickers.");
    this.normalise(this.game);
    const problems = [];
    let stored = 0;
    for (const f of files) {
      if (this.game.stickers.length >= STICKER_MAX) { problems.push("no room left for " + f.name); continue; }
      try {
        this.game.stickers.push({
          id: `demo-${Date.now()}-${stored}`,
          name: stickerLabel(f.name),
          url: await shrinkImage(f)
        });
        stored++;
      } catch (err) {
        problems.push(err.message);
      }
    }
    this.save();
    return { stickers: this.game.stickers, stored, problems };
  },

  async setPrize({ title, name, blurb }) {
    if (!this.game) throw new Error("Start a game before setting its prize.");
    this.normalise(this.game);
    if (title) this.game.title = title.slice(0, 48);
    if (name) this.game.prize = name.slice(0, 64);
    // key-aware, matching api.php: undefined leaves the blurb alone
    if (blurb !== undefined) this.game.prizeBlurb = (blurb || "").slice(0, PRIZE_BLURB_MAX);
    this.save();
    return this.game;
  },

  async setPrizePhoto(files) {
    if (!this.game) throw new Error("Start a game before adding a prize photo.");
    this.normalise(this.game);
    const max = this.game.prizePhotoMax || 10;
    let skipped = 0;
    for (const file of [...files]) {
      if (this.game.prizePhotos.length >= max) { skipped++; continue; }
      const src = await shrinkImage(file);
      this.game.prizePhotos.push({ src, file: "photo-" + (this.game.prizePhotos.length + 1) });
    }
    this.game.prizePhoto = this.game.prizePhotos.length ? this.game.prizePhotos[0].src : null;
    this.save();
    const g = { ...this.game };
    if (skipped) g.notice = skipped + " left out — " + max + " is the limit.";
    return g;
  },

  async clearPrizePhoto(which) {
    if (!this.game) return this.game;
    this.normalise(this.game);
    this.game.prizePhotos = which
      ? this.game.prizePhotos.filter((x) => x.file !== which)
      : [];
    this.game.prizePhoto = this.game.prizePhotos.length ? this.game.prizePhotos[0].src : null;
    this.save();
    return this.game;
  },

  async setPrizeVideo(file) {
    if (!this.game) throw new Error("Start a game before adding a clip.");
    this.normalise(this.game);
    /* The demo keeps the clip in memory only. A 30 MB data URL in
       localStorage blows the quota and takes the whole saved wall with it. */
    this.game.prizeVideo = { src: URL.createObjectURL(file), poster: this.game.prizePhoto, bytes: file.size };
    this.save();
    return this.game;
  },

  async clearPrizeVideo() {
    if (this.game) this.game.prizeVideo = null;
    this.save();
    return this.game;
  },

  async removeSticker(id) {
    if (this.game) this.game.stickers = this.normalise(this.game).stickers.filter((s) => s.id !== id);
    this.save();
    return { stickers: (this.game && this.game.stickers) || [] };
  },

  async hold(index, name, email, spec, cart) {
    const s = this.game.stubs[index];
    if (!s || s.status !== "open") throw new Error("Someone just took that ticket.");
    if (!this.game.pool.items.includes(spec.item)) throw new Error("That item isn't on offer in this game.");
    s.status = "held";
    s.cart = cart;
    s.expires = Math.floor(Date.now() / 1000) + HOLD_MINUTES * 60;
    s.expires = Math.floor(Date.now() / 1000) + HOLD_MINUTES * 60;
    s.holder = name;
    s.email = email || null;
    s.spec = { ...spec };
    s.code = ticketCode(this.game.code, index);
    s.at = new Date().toISOString();
    this.save();
    return this.game;
  },

  /* The live server sweeps expired holds; demo mode has to do it itself,
     otherwise the countdown would lie. Returns how many lapsed. */
  sweep() {
    if (!this.game) return 0;
    const now = Math.floor(Date.now() / 1000);
    let gone = 0;
    this.game.stubs.forEach((s) => {
      if (s.status === "held" && s.expires && s.expires <= now) {
        Object.assign(s, { status: "open", cart: null, holder: null, email: null, code: null, spec: null, at: null, expires: null });
        gone++;
      }
    });
    if (gone) this.save();
    return gone;
  },

  async release(index, cart) {
    const s = this.game.stubs[index];
    if (s && s.status === "held" && s.cart === cart) {
      Object.assign(s, { status: "open", cart: null, holder: null, email: null, code: null, spec: null, at: null, expires: null });
    }
    this.save();
    return this.game;
  },

  /* Stands in for a checkout: in live mode this is where the browser leaves. */
  async checkout(cart) {
    const held = this.game.stubs.filter((s) => s.status === "held" && s.cart === cart);
    if (!held.length) throw new Error("Those holds have expired. Grab your stickers again.");
    return { simulated: true, stubs: held.length, amount_cents: held.length * this.game.price * 100 };
  },

  async confirmPayment(cart) {
    this.game.stubs.forEach((s) => {
      if (s.status === "held" && s.cart === cart) {
        s.status = "paid";
        s.expires = null;
      }
    });
    this.save();
    return this.game;
  },

  /* Commit–reveal: the winning index falls out of the sealed seed plus the
     final board, so the published hash proves nothing was steered afterwards. */
  async draw() {
    const g = this.game;
    const paid = g.stubs.filter((s) => s.status === "paid");
    const fingerprint = paid.map((s) => `${s.index}:${s.holder}`).join("|");
    const digest = await sha256(g.serverSeed + "::" + fingerprint);
    const num = parseInt(digest.replace(/[^0-9a-f]/g, "").slice(0, 8), 16) || randomInt(1e6);
    const winnerIndex = paid[num % paid.length].index;
    g.winner = winnerIndex;
    g.status = "complete";
    g.drawnAt = new Date().toISOString();
    this.history.unshift({
      code: g.code,
      title: g.title,
      drawnAt: g.drawnAt,
      winner: g.stubs[winnerIndex].holder,
      winnerSpec: g.stubs[winnerIndex].spec,
      winningStub: winnerIndex + 1,
      field: paid.length,
      losers: [...new Set(paid.filter((s) => s.index !== winnerIndex).map((s) => s.holder))],
      proof: g.serverSeed
    });
    this.save();
    return g;
  },

  async notify(g, adminEmail, notifyAll) {
    const holders = [...new Set(g.stubs.filter((s) => s.status === "paid").map((s) => s.email).filter(Boolean))];
    const targets = (notifyAll ? holders : []).concat(adminEmail ? [adminEmail] : []);
    console.info("[Ticket Wall] DEMO MODE — no email is sent. In live mode these would go out:",
                 targets.length ? targets : "(nobody — no addresses on file)");
    console.info(`[Ticket Wall] ${g.title}: ticket ${g.winner + 1} (${g.stubs[g.winner].holder}) wins ${g.prize}.`);
    return { sent: targets.length, simulated: true };
  }
};

/* -------------------------------------------------------------- api layer */

/*
   ?g=TW0001 in its own URL, and every API call carries it — buying, the draw,
   the notices, and the drawer's uploads all act on the wall you are looking
   at. With no ?g= the server hands back the newest wall and the first answer
   pins GAME_CODE to it. */
let GAME_CODE = ((new URLSearchParams(location.search).get("g") || "").toUpperCase().match(/^TW\d{4,6}$/) || [null])[0];
function gameQuery() { return GAME_CODE ? `&g=${encodeURIComponent(GAME_CODE)}` : ""; }
function gameHref(code) { return location.pathname + "?g=" + encodeURIComponent(code); }
function cleanUrl() { history.replaceState({}, "", GAME_CODE ? gameHref(GAME_CODE) : location.pathname); }
function pinGame(g) {
  if (g && g.code && !GAME_CODE) GAME_CODE = g.code;
  return g;
}

const Api = {
  async post(action, body) {
    const res = await fetch(`${API_BASE}?action=${action}${gameQuery()}`, {
      method: "POST",
      headers: { "Content-Type": "application/json", ...adminHeader() },
      body: JSON.stringify(body || {})
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `${action} failed (${res.status})`);
    return data;
  },
  async get(action) {
    const res = await fetch(`${API_BASE}?action=${action}${gameQuery()}`);
    if (!res.ok) throw new Error(`${action} failed (${res.status})`);
    return res.json();
  },

  /* Files go up as multipart, so this one cannot reuse post(): setting a
     Content-Type by hand would strip the boundary the browser generates. */
  async upload(action, form) {
    const res = await fetch(`${API_BASE}?action=${action}${gameQuery()}`, {
      method: "POST",
      headers: adminHeader(),
      body: form
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `${action} failed (${res.status})`);
    return data;
  },

  newGame: (p) => (API_MODE === "demo" ? DemoStore.newGame(p) : Api.post("new_game", p)),
  hold: (i, n, e, spec, cart) =>
    API_MODE === "demo"
      ? DemoStore.hold(i, n, e, spec, cart)
      : Api.post("hold", { slot_index: i, name: n, email: e, cart,
                           hat: spec.hat, build: spec.build, shoes: spec.shoes, item: spec.item }),
  release: (i, cart) => (API_MODE === "demo" ? DemoStore.release(i, cart) : Api.post("release", { slot_index: i, cart })),
  checkout: (cart) => (API_MODE === "demo" ? DemoStore.checkout(cart) : Api.post("checkout", { cart })),
  draw: () => (API_MODE === "demo" ? DemoStore.draw() : Api.post("draw", {})),
  current: () => {
    if (API_MODE !== "demo") return Api.get("current").then(pinGame);
    DemoStore.sweep();
    return Promise.resolve(DemoStore.game);
  },
  pulse: () => (API_MODE === "demo" ? Promise.resolve(null) : Api.get("pulse")),
  history: () => (API_MODE === "demo" ? Promise.resolve(DemoStore.history) : Api.get("history")),
  selfCheck: () => Api.post("selfcheck", {}),
  toShip: () => Api.post("to_ship", {}),
  replay: (code) => Api.post("replay", { code }),
  archiveGame: (code, hide) => Api.post("archive_game", { code, hide }),
  archived: () => Api.post("archived", {}),
  markShipped: (ids, done) => Api.post("mark_shipped", { ids, done }),
  adminHolds: () => Api.post("admin_holds", {}),
  adminRelease: (tag) => Api.post("admin_release", { tag }),

  notify: (g, admin, all) =>
    API_MODE === "demo" ? DemoStore.notify(g, admin, all) : Api.post("notify", { admin_email: admin, notify_all: all }),

  addStickers: (files) => {
    if (API_MODE === "demo") return DemoStore.addStickers(files);
    const form = new FormData();
    files.forEach((f) => form.append("stickers[]", f, f.name));
    return Api.upload("upload_sticker", form);
  },
  delSticker: (id) =>
    API_MODE === "demo" ? DemoStore.removeSticker(id) : Api.post("delete_sticker", { id }),

  setPrize: (p) => (API_MODE === "demo" ? DemoStore.setPrize(p) : Api.post("set_prize", p)),
  // at: unix seconds, or null to clear
  setDrawEarly: (at) => Api.post("set_draw_early", { at }),
  setPrizePhoto: (files) => {
    if (API_MODE === "demo") return DemoStore.setPrizePhoto(files);
    const form = new FormData();
    [...files].forEach((f) => form.append("photo[]", f, f.name));
    return Api.upload("upload_prize", form);
  },
  delPrizePhoto: (file) =>
    API_MODE === "demo" ? DemoStore.clearPrizePhoto(file) : Api.post("delete_prize_photo", { file }),

  setPrizeVideo: (file) => {
    if (API_MODE === "demo") return DemoStore.setPrizeVideo(file);
    const form = new FormData();
    form.append("video", file, file.name);
    return Api.upload("upload_prize_video", form);
  },
  delPrizeVideo: () =>
    API_MODE === "demo" ? DemoStore.clearPrizeVideo() : Api.post("delete_prize_video", {})
};

/* ------------------------------------------------------------------ state */

let game = null;
let drawing = false;
let serverSkew = 0;              // serverNow - browserNow, in ms
let holdWarn = { deadline: 0, two: false, thirty: false };
let mySpec = { ...DEFAULT_SPEC };
let step = 1;

/* The basket token survives the round trip to a checkout in the return URL. It
   ALSO has to survive a refresh: a token that only lives in page memory means
   reloading strands your own holds as "someone else's" for HOLD_MINUTES.
   So an unpaid basket is kept in localStorage until its holds run out, and
   forgotten the moment it is handed to Checkout — the webhook pays every held
   row under a cart, so a token must never carry holds across two sessions. */
const params = new URLSearchParams(location.search);
const CART_KEY = "ticketwall.cart";
function savedCart() {
  try {
    const v = JSON.parse(localStorage.getItem(CART_KEY) || "null");
    if (v && /^[a-f0-9]{32}$/.test(v.cart) && v.until > Date.now()) return v.cart;
  } catch (e) { /* private window or junk */ }
  return null;
}
function keepCart(untilMs) {
  try {
    if (untilMs) localStorage.setItem(CART_KEY, JSON.stringify({ cart: cartToken, until: untilMs }));
    else localStorage.removeItem(CART_KEY);
  } catch (e) { /* nothing to save into */ }
}
let cartToken = (params.get("cart") || "").match(/^[a-f0-9]{32}$/) ? params.get("cart") : (savedCart() || randomHex(16));
/* The server publishes a hash of each basket, never the basket (api.php cartTag). */
let cartTag = null;
async function tagCart() {
  try {
    const d = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(cartToken));
    cartTag = [...new Uint8Array(d)].map((b) => b.toString(16).padStart(2, "0")).join("").slice(0, 16);
  } catch (e) { cartTag = null; }   // no subtle crypto (plain http): demo still matches raw
}
const isMine = (s) => s.status === "held" && !!s.cart && (s.cart === cartTag || s.cart === cartToken);
/* The restyle link. A holder's own token, kept per game code the way the
   auction keeps a bidder's -- a token belongs to one run, and carrying last
   run's into this one would show the wrong name and then fail server-side. */
let myToken = null;
let myHolder = null;
let battleAsked = false;   // one in-flight request for the result, not one per tick
let drawnLocally = false;  // the animation plays once per page, not once per poll

/* ---------------------------------------------------------------- builder */

function buildControls() {
  /* Heads and builds are silhouettes rather than colours, so they use the
     same canvas-tile control as shoes and items instead of the old swatch.
     PICKABLE_HEADS, not HEADS: the five retired colour caps still render for
     tickets already sold, but are not on the menu. */
  /* Ready-mades first. Built from figures.js so the wall and the auction get
     the identical row -- their two buildControls() have already drifted once
     and this is not worth writing twice. */
  buildPresetRow($("presetRow"), game && game.pool, (spec) => setSpec(spec));

  const headRow = $("headRow");
  headRow.innerHTML = "";
  PICKABLE_HEADS.forEach((h) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "item-btn item-btn--head";
    b.setAttribute("role", "radio");
    b.setAttribute("aria-label", h.label);
    b.dataset.hat = h.id;
    const c = document.createElement("canvas");
    c.width = 30; c.height = 30;
    b.appendChild(c);
    const span = document.createElement("span");
    span.textContent = h.label;
    b.appendChild(span);
    b.addEventListener("click", () => setSpec({ hat: h.id }));
    headRow.appendChild(b);
    paintHeadIcon(c, h.id);
  });

  const buildRow = $("buildRow");
  buildRow.innerHTML = "";
  BUILDS.forEach((bu) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "item-btn item-btn--build";
    b.setAttribute("role", "radio");
    b.setAttribute("aria-label", bu.label);
    b.dataset.build = bu.id;
    const c = document.createElement("canvas");
    c.width = 26; c.height = 30;
    b.appendChild(c);
    const span = document.createElement("span");
    span.textContent = bu.label;
    b.appendChild(span);
    b.addEventListener("click", () => setSpec({ build: bu.id }));
    buildRow.appendChild(b);
    paintBuildIcon(c, bu.id);
  });

  const shoeRow = $("shoeRow");
  shoeRow.innerHTML = "";
  SHOES.forEach((sh) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "item-btn item-btn--shoe";
    b.setAttribute("role", "radio");
    b.dataset.shoes = sh.id;
    b.title = sh.tagline;
    const c = document.createElement("canvas");
    c.width = 34; c.height = 22;
    b.appendChild(c);
    const span = document.createElement("span");
    span.textContent = sh.label;
    b.appendChild(span);
    b.addEventListener("click", () => setSpec({ shoes: sh.id }));
    shoeRow.appendChild(b);
    paintShoeIcon(c, sh.id);
  });

  const itemRow = $("itemRow");
  itemRow.innerHTML = "";
  itemsInPool(game && game.pool).forEach((it) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "item-btn";
    b.setAttribute("role", "radio");
    b.dataset.item = it.id;
    const c = document.createElement("canvas");
    c.width = 26; c.height = 26;
    b.appendChild(c);
    const span = document.createElement("span");
    span.textContent = it.label;
    b.appendChild(span);
    b.addEventListener("click", () => setSpec({ item: it.id }));
    itemRow.appendChild(b);
    paintItemIcon(c, it.id);
  });
}

function refreshItemRow() {
  const allowed = itemsInPool(game && game.pool);
  if (!allowed.some((i) => i.id === mySpec.item)) mySpec.item = allowed[0].id;
  buildControls();
  syncBuilder();
}

function holderKey() { return "tw_holder_" + (game && game.code ? game.code : "none"); }
function saveHolderToken(t) {
  myToken = t;
  try { localStorage.setItem(holderKey(), t); } catch (e) { /* private window */ }
}
function loadHolderToken() {
  try { myToken = localStorage.getItem(holderKey()); } catch (e) { myToken = null; }
}

/** Who the link belongs to, and what their figure looks like right now. */
async function loadHolder() {
  if (!myToken || API_MODE === "demo") { myHolder = null; return; }
  try {
    const d = await Api.post("whoami", { token: myToken });
    myHolder = d.holder || null;
    if (myHolder && myHolder.spec) { mySpec = { ...mySpec, ...myHolder.spec }; syncBuilder(); }
  } catch (e) {
    myHolder = null;                 // a link for another run, or a stale one
  }
  renderRestyle();
}

/** Push the current figure onto every stub this holder has on the wall. */
async function saveRestyle() {
  if (!myToken) return;
  const btn = $("restyleSave");
  if (btn) btn.disabled = true;
  try {
    const d = await Api.post("restyle", { token: myToken, ...mySpec });
    say("restyleStatus",
        d.stubs === 1 ? "Your sticker has been restyled."
                      : `All ${d.stubs} of your stickers have been restyled.`, false);
    game = await Api.current();
    render();
  } catch (e) {
    say("restyleStatus", e.message, true);
  } finally {
    if (btn) btn.disabled = false;
  }
}

/** Ask for the link by email. Says the same thing either way on purpose. */
async function askForLink() {
  const email = ($("restyleEmail") && $("restyleEmail").value || "").trim();
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
    say("restyleStatus", "That email does not look right.", true); return;
  }
  try {
    const d = await Api.post("recover", { email });
    say("restyleStatus", d.message || "If that address is on the wall, the link is on its way.", false);
    if ($("restyleEmail")) $("restyleEmail").value = "";
  } catch (e) {
    say("restyleStatus", e.message, true);
  }
}

/* Two faces: holding a valid link, or not holding one. */
function renderRestyle() {
  const box = $("restyle");
  if (!box) return;
  const on = !!(myHolder && myHolder.editable);
  if ($("restyleWho")) {
    $("restyleWho").textContent = myHolder
      ? (myHolder.editable
          ? `Editing ${myHolder.name} — ${myHolder.tickets} sticker${myHolder.tickets === 1 ? "" : "s"} on this wall.`
          : `${myHolder.name}'s run has been drawn, so the wall no longer changes.`)
      : "";
    $("restyleWho").hidden = !myHolder;
  }
  if ($("restyleSave")) $("restyleSave").hidden = !on;
  if ($("restyleAsk"))  $("restyleAsk").hidden  = !!myHolder;
}

function setSpec(patch) {
  mySpec = { ...mySpec, ...patch };
  syncBuilder();
  if (game) renderWall();
}

function syncBuilder() {
  document.querySelectorAll("[data-hat]").forEach((b) => b.setAttribute("aria-checked", b.dataset.hat === mySpec.hat));
  document.querySelectorAll("[data-build]").forEach((b) => b.setAttribute("aria-checked", b.dataset.build === mySpec.build));
  document.querySelectorAll("[data-shoes]").forEach((b) => b.setAttribute("aria-checked", b.dataset.shoes === mySpec.shoes));
  document.querySelectorAll("[data-item]").forEach((b) => b.setAttribute("aria-checked", b.dataset.item === mySpec.item));
  syncPresetRow($("presetRow"), mySpec, game && game.pool);
  const shoe = SHOES.find((s) => s.id === mySpec.shoes) || SHOES[0];
  $("shoeTagline").textContent = `${shoe.label} — "${shoe.tagline}"`;
  paintPreview($("preview"), mySpec);
}

/* ----------------------------------------------------- admin pool picker */

let poolDraft = new Set(defaultPoolItems());

function buildPoolPicker() {
  if (!ADMIN_UI) return;
  const wrap = $("poolGroups");
  wrap.innerHTML = "";

  ITEM_GROUPS.forEach((groupName) => {
    const inGroup = ITEMS.filter((i) => i.group === groupName);
    const group = document.createElement("div");
    group.className = "pool__group";

    const top = document.createElement("div");
    top.className = "pool__grouptop";
    top.innerHTML = `<span class="pool__groupname">${escapeHtml(groupName)}</span>`;
    const toggle = document.createElement("button");
    toggle.type = "button";
    toggle.className = "pool__all";
    toggle.textContent = "All / none";
    toggle.addEventListener("click", () => {
      const allOn = inGroup.every((i) => poolDraft.has(i.id));
      inGroup.forEach((i) => (allOn ? poolDraft.delete(i.id) : poolDraft.add(i.id)));
      syncPoolPicker();
    });
    top.appendChild(toggle);
    group.appendChild(top);

    const row = document.createElement("div");
    row.className = "pool__row";
    inGroup.forEach((it) => {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "pool__btn" + (it.restricted ? " pool__btn--restricted" : "");
      b.setAttribute("role", "checkbox");
      b.dataset.pool = it.id;
      if (it.restricted) b.title = "Off by default — turn on deliberately";
      const c = document.createElement("canvas");
      c.width = 22; c.height = 22;
      b.appendChild(c);
      const span = document.createElement("span");
      span.textContent = it.label;
      b.appendChild(span);
      b.addEventListener("click", () => {
        if (poolDraft.has(it.id)) {
          if (poolDraft.size === 1) return toast("A game needs at least one item on offer.");
          poolDraft.delete(it.id);
        } else {
          poolDraft.add(it.id);
        }
        syncPoolPicker();
      });
      row.appendChild(b);
      paintItemIcon(c, it.id);
    });
    group.appendChild(row);
    wrap.appendChild(group);
  });

  syncPoolPicker();
}

function syncPoolPicker() {
  if (!ADMIN_UI) return;
  document.querySelectorAll("[data-pool]").forEach((b) =>
    b.setAttribute("aria-checked", poolDraft.has(b.dataset.pool))
  );
  $("poolCount").textContent = `${poolDraft.size} of ${ITEMS.length}`;
}

/* ---------------------------------------------------------------- stickers */
/* The product half of the page. Deliberately thin: a list of {id, name, url}
   that comes from a folder on the server (or, in demo mode, from localStorage),
   with no link of any kind between a design and a ticket number. Which sticker
   a buyer gets is decided by hand, out of a bag, after the sale — so there is
   nothing here to keep in step with the draw. */

const stickerRun = () => (game && Array.isArray(game.stickers) ? game.stickers : []);

/* "crooked-halo.png" → "Crooked Halo". Same rule the server applies, so a
   design keeps its name whichever side of the wire it was uploaded through. */
function stickerLabel(filename) {
  const stem = String(filename).replace(/\.[^.]+$/, "").replace(/^\d+[-_]/, "");
  const words = stem.replace(/[-_]+/g, " ").trim();
  if (!words) return "Untitled design";
  return words.replace(/\S+/g, (w) => w[0].toUpperCase() + w.slice(1).toLowerCase());
}

/* Demo only. Shrinks to a sane edge and re-encodes, because the original file
   is going into localStorage as base64 and a phone photo would not fit. */
function shrinkImage(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onerror = () => reject(new Error(`could not read ${file.name}`));
    reader.onload = () => {
      const img = new Image();
      img.onerror = () => reject(new Error(`${file.name} is not an image this browser can open`));
      img.onload = () => {
        const scale = Math.min(1, STICKER_EDGE / Math.max(img.width, img.height));
        const c = document.createElement("canvas");
        c.width = Math.max(1, Math.round(img.width * scale));
        c.height = Math.max(1, Math.round(img.height * scale));
        c.getContext("2d").drawImage(img, 0, 0, c.width, c.height);
        // webp keeps the cut-out edge at a third the size; toDataURL quietly
        // hands back a PNG where webp isn't supported, so check what came out
        let url = c.toDataURL("image/webp", 0.82);
        if (url.indexOf("data:image/webp") !== 0) url = c.toDataURL("image/png");
        resolve(url);
      };
      img.src = reader.result;
    };
    reader.readAsDataURL(file);
  });
}

/* Placeholder art for the demo, drawn from the same figure code as the wall.
   Real runs upload real designs; this only exists so the gallery reads as a
   live page instead of an empty box on first load. */
const DEMO_STICKERS = [
  { name: "Hammer Time",  spec: { hat: "marigold", shoes: "swoopz",     item: "hammer" } },
  { name: "Four Stripes", spec: { hat: "cobalt",   shoes: "fourstripe", item: "wand"   } },
  { name: "Last Cigar",   spec: { hat: "rose",     shoes: "kanvas",     item: "cigar"  } },
  { name: "Full Tank",    spec: { hat: "mint",     shoes: "papa",       item: "gascan" } }
];

function demoStickerArt(spec) {
  const S = 320;
  const c = document.createElement("canvas");
  c.width = S;
  c.height = S;
  const ctx = c.getContext("2d");

  ctx.fillStyle = "#F2EDE1";
  ctx.beginPath();
  ctx.arc(S / 2, S / 2, S / 2 - 6, 0, Math.PI * 2);
  ctx.fill();

  ctx.strokeStyle = "#C9A24B";
  ctx.lineWidth = 6;
  ctx.setLineDash([15, 11]);
  ctx.beginPath();
  ctx.arc(S / 2, S / 2, S / 2 - 26, 0, Math.PI * 2);
  ctx.stroke();
  ctx.setLineDash([]);

  ctx.save();
  ctx.translate(S / 2, S / 2 + 80);
  ctx.scale(3, 3);
  drawFigure(ctx, spec, { armL: 0.5, armR: -0.9, legL: 0.2, legR: -0.2 });
  ctx.restore();

  return c.toDataURL();
}

/* Demo only, same job as demoStickerArt: something in the frame so step 4
   reads as a filled-in page rather than a placeholder on a first visit. */
function demoPrizeArt() {
  const W = 360, H = 440;
  const c = document.createElement("canvas");
  c.width = W;
  c.height = H;
  const ctx = c.getContext("2d");

  ctx.fillStyle = "#0C0C0D";
  ctx.fillRect(0, 0, W, H);

  // frame, mount, then the picture inside it
  ctx.fillStyle = "#C9A24B";
  ctx.fillRect(24, 24, W - 48, H - 48);
  ctx.fillStyle = "#F2EDE1";
  ctx.fillRect(38, 38, W - 76, H - 76);
  ctx.fillStyle = "#17171A";
  ctx.fillRect(74, 74, W - 148, H - 148);

  ctx.save();
  ctx.translate(W / 2, H / 2 + 92);
  ctx.scale(2.6, 2.6);
  drawFigure(ctx, { hat: "bone", shoes: "clog", item: "wand" }, { armL: 0.7, armR: -1.1, legL: 0.22, legR: -0.22 });
  ctx.restore();

  return c.toDataURL();
}

function renderStickers() {
  const grid = $("stickerGrid");
  const list = stickerRun();

  $("stickersEmpty").hidden = list.length > 0;
  $("stickerRule").textContent = list.length
    ? `One of these ${list.length} at random in every pack`
    : "One at random in every pack";

  grid.innerHTML = "";
  list.forEach((st, i) => {
    const card = document.createElement("figure");
    card.className = "sticker";
    card.innerHTML = `
      <div class="sticker__well">
        <img class="sticker__img" src="${escapeHtml(st.url)}" alt="Sticker design: ${escapeHtml(st.name)}" loading="lazy">
      </div>
      <figcaption>
        <p class="sticker__name">${escapeHtml(st.name)}</p>
        <p class="sticker__meta">Design ${i + 1} of ${list.length} · pulled at random</p>
      </figcaption>
    `;
    grid.appendChild(card);
  });
}

function renderStickerAdmin() {
  if (!ADMIN_UI) return;
  const list = stickerRun();
  const full = list.length >= STICKER_MAX;

  $("stickerCount").textContent = `${list.length} of ${STICKER_MAX}`;
  $("stickerCount").classList.toggle("is-full", full);
  $("stickerAdminEmpty").hidden = list.length > 0;

  const grid = $("stickerAdminGrid");
  grid.innerHTML = "";
  list.forEach((st) => {
    const cell = document.createElement("div");
    cell.className = "stickup__cell";
    cell.innerHTML = `
      <img src="${escapeHtml(st.url)}" alt="${escapeHtml(st.name)}">
      <button type="button" class="stickup__kill" title="Remove ${escapeHtml(st.name)}"
              aria-label="Remove ${escapeHtml(st.name)}">×</button>
    `;
    cell.querySelector(".stickup__kill").addEventListener("click", () => dropSticker(st));
    grid.appendChild(cell);
  });

  $("stickerDrop").classList.toggle("is-disabled", full);
  $("stickerFile").disabled = full;
}

function stickerSay(msg, bad = false) {
  const el = $("stickerStatus");
  if (!el) return;
  el.textContent = msg || "";
  el.hidden = !msg;
  el.classList.toggle("is-bad", !!bad);
}

/* Files are checked here as well as on the server. Not as security — the
   server's check is the one that counts — but so a 9 MB screenshot is refused
   instantly instead of after a slow upload. */
async function takeStickers(fileList) {
  if (!ADMIN_UI) return;
  const files = [...fileList];
  if (!files.length) return;
  if (!game) return stickerSay("Start a game before uploading its stickers.", true);

  let room = STICKER_MAX - stickerRun().length;
  if (room <= 0) return stickerSay(`${STICKER_MAX} designs is the limit — remove one first.`, true);

  const good = [];
  const bad = [];
  files.forEach((f) => {
    if (good.length >= room) bad.push(`${f.name} — no room left`);
    else if (!STICKER_TYPES.includes(f.type)) bad.push(`${f.name} — not a PNG, JPG, WebP or GIF`);
    else if (f.size > STICKER_BYTES) bad.push(`${f.name} — over 4 MB`);
    else good.push(f);
  });

  if (!good.length) return stickerSay(bad.join(" · "), true);

  stickerSay(`Uploading ${good.length} design${good.length === 1 ? "" : "s"}…`);
  $("stickerDrop").classList.add("stickup__drop--busy");

  try {
    const res = (await Api.addStickers(good)) || {};
    if (game) game.stickers = res.stickers || [];
    renderStickers();
    renderStickerAdmin();

    const stored = Number(res.stored) || 0;
    const problems = bad.concat(res.problems || []);
    if (problems.length) stickerSay(`${stored} added · ${problems.join(" · ")}`, true);
    else stickerSay(`${stored} design${stored === 1 ? "" : "s"} added.`);
  } catch (err) {
    stickerSay(err.message, true);
  } finally {
    $("stickerDrop").classList.remove("stickup__drop--busy");
    $("stickerFile").value = "";
  }
}

async function dropSticker(st) {
  try {
    const res = (await Api.delSticker(st.id)) || {};
    if (game) game.stickers = res.stickers || [];
    renderStickers();
    renderStickerAdmin();
    stickerSay(`Removed ${st.name}.`);
  } catch (err) {
    stickerSay(err.message, true);
  }
}

/* ------------------------------------------------------------------- prize */
/* Step 4 is not a step the buyer takes — it is the answer to "what am I
   playing for". It reads from the game rather than from a hard-coded string
   so an admin can change the artwork on offer without a deploy, and it says
   nothing about money: the whole reason the pot figure came off the meter is
   that a dollar total next to the word "prize" reads as a cash payout. */

/**
 * The prize media, whichever shape the server sent.
 *
 * at a time, so there is a window where this app.js is live against the OLD
 * api.php, which sends only `prizePhoto` — and reading prizePhotos there gives
 * undefined, an empty gallery, and a prize with no picture on a live wall.
 * That happened. Never depend on the back end having shipped first.
 */
function prizeMedia(g) {
  if (!g) return { photos: [], video: null, max: 5 };
  if (Array.isArray(g.prizePhotos)) {
    return { photos: g.prizePhotos, video: g.prizeVideo || null, max: g.prizePhotoMax || 10 };
  }
  /* Old server: one photo, no video, and the cap is 1 because that is all it
     can store however many the admin picks. */
  return {
    photos: g.prizePhoto ? [{ src: g.prizePhoto, file: "photo" }] : [],
    video: null,
    max: 1,
  };
}

function renderPrize() {
  const name = (game && game.prize) || "";
  const blurb = (game && game.prizeBlurb) || "";
  const media = prizeMedia(game);
  const photos = media.photos;
  const video = media.video;

  $("prizeHeadline").textContent = name || "Prize to be announced";

  $("prizeBlurb").textContent = blurb;
  $("prizeBlurb").hidden = !blurb;

  /* The big slot shows the first photo. The clip, when there is one, sits
     under it as its own element rather than replacing the still: a prize you
     cannot see until you press play is worse than one you can. */
  const lead = photos.length ? photos[0].src : "";
  $("prizeShot").src = lead || "";
  $("prizeShot").alt = lead ? `Photograph of the prize: ${name}` : "";
  $("prizeShot").hidden = !lead;

  /* The clip and the thumbnail strip arrived with the video feature. An
     index.php that predates it has neither, and renderPrize() runs on every
     poll — so this bails rather than throwing thirty times a minute and
     taking the rest of render() down with it. */
  const vid = $("prizeVid");
  if (!vid || !$("prizeThumbs")) {
    $("prizeShotWrap").hidden = !lead;
    return;
  }
  if (video && video.src) {
    if (vid.getAttribute("src") !== video.src) vid.setAttribute("src", video.src);
    if (video.poster) vid.setAttribute("poster", video.poster);
    else vid.removeAttribute("poster");
    vid.hidden = false;
  } else {
    /* Clearing src matters: a hidden <video> with a source keeps the
       connection and can carry on buffering a clip nobody is watching. */
    vid.pause && vid.pause();
    vid.removeAttribute("src");
    vid.load && vid.load();
    vid.hidden = true;
  }

  /* Thumbnails only from the second photo on — one picture should look
     exactly as it did before any of this. */
  const thumbs = $("prizeThumbs");
  thumbs.innerHTML = "";
  const many = photos.length > 1;
  thumbs.hidden = !many;
  if (many) {
    photos.forEach((ph, i) => {
      const li = document.createElement("li");
      const b = document.createElement("button");
      b.type = "button";
      b.className = "prizeboard__thumb" + (i === 0 ? " is-on" : "");
      b.setAttribute("aria-label", `Show photograph ${i + 1} of ${photos.length}`);
      const im = document.createElement("img");
      im.src = ph.src;
      im.alt = "";
      im.loading = "lazy";
      b.appendChild(im);
      b.addEventListener("click", () => {
        $("prizeShot").src = ph.src;
        $("prizeShot").hidden = false;
        [...thumbs.querySelectorAll(".prizeboard__thumb")]
          .forEach((x, k) => x.classList.toggle("is-on", k === i));
      });
      li.appendChild(b);
      thumbs.appendChild(li);
    });
  }

  $("prizeShotWrap").hidden = !lead && !video;
}

/*
   The band under the meter. Same media as step 4 (prizeMedia()), shown big:
   the clip, muted and looping, or the lead photo on the stage; every item in
   a filmstrip; a lightbox on tap. Every element is looked up and bailed on
   when absent, so this is a no-op on an index.php that predates it and can
   never take render() down.

   render() runs on every poll, so this must NOT rebuild the DOM each time:
   a <video> whose src is re-set restarts, and a filmstrip re-created under
   the pointer loses its hover. The media set is reduced to a signature and
   the DOM is only touched when that signature changes. */
let showcaseItems = [];      // [{kind:"video"|"photo", src, poster?}]
let showcaseIdx = 0;
let showcaseSig = "";
let showcaseUnmuted = false;

function showcaseList(g) {
  const media = prizeMedia(g);
  const items = [];
  if (media.video && media.video.src) {
    items.push({ kind: "video", src: media.video.src, poster: media.video.poster || (media.photos[0] && media.photos[0].src) || "" });
  }
  media.photos.forEach((ph) => items.push({ kind: "photo", src: ph.src }));
  return items;
}

function showcaseShow(i, opts) {
  const vid = $("showcaseVid"), img = $("showcaseImg"), sound = $("showcaseSound");
  if (!vid || !img || !showcaseItems.length) return;
  showcaseIdx = Math.max(0, Math.min(showcaseItems.length - 1, i));
  const it = showcaseItems[showcaseIdx];
  const reduced = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  if (it.kind === "video") {
    img.hidden = true;
    if (vid.getAttribute("src") !== it.src) {
      vid.setAttribute("src", it.src);
      if (it.poster) vid.setAttribute("poster", it.poster); else vid.removeAttribute("poster");
    }
    vid.hidden = false;
    vid.muted = !showcaseUnmuted;
    if (sound) {
      sound.hidden = false;
      sound.textContent = showcaseUnmuted ? "Sound on" : "Sound off";
      sound.setAttribute("aria-pressed", showcaseUnmuted ? "true" : "false");
    }
    // autoplay only muted and only when the viewer has not asked for less motion;
    // the promise rejects when a browser refuses, which is fine — the poster stays
    if (!reduced || (opts && opts.user)) {
      const pr = vid.play();
      if (pr && pr.catch) pr.catch(() => {});
    }
  } else {
    if (!vid.hidden) { vid.pause && vid.pause(); }
    vid.hidden = true;
    if (sound) sound.hidden = true;
    if (img.getAttribute("src") !== it.src) img.setAttribute("src", it.src);
    img.alt = `Photograph of the prize: ${(game && game.prize) || ""}`;
    // a 4:3 photograph fills the 4:3 stage; anything else sits on the blur
    img.classList.toggle("is-cover", true);
    img.hidden = false;
  }
  const strip = $("showcaseStrip");
  if (strip) [...strip.querySelectorAll(".showcase__thumb")]
    .forEach((b, k) => { b.classList.toggle("is-on", k === showcaseIdx); b.setAttribute("aria-current", k === showcaseIdx ? "true" : "false"); });
}

function renderShowcase() {
  const sec = $("showcase");
  if (!sec || !$("showcaseStage")) return;
  const name = (game && game.prize) || "";
  const blurb = (game && game.prizeBlurb) || "";
  const items = showcaseList(game);

  // no media: the band stays out of the page entirely, step 4 still names the prize
  if (!items.length) { sec.hidden = true; return; }
  sec.hidden = false;

  $("showcaseName").textContent = name || "Prize to be announced";
  $("showcaseBlurb").textContent = blurb;
  $("showcaseBlurb").hidden = !blurb;

  const odds = $("showcaseOdds");
  if (odds && game) {
    if (game.status === "complete") {
      odds.textContent = game.winner === null || game.winner === undefined
        ? "This run is drawn."
        : `Drawn — ticket ${game.winner + 1} of ${game.slotCount} took it.`;
    } else {
      odds.textContent = `One ticket in ${game.slotCount} takes it · ${money(game.price)} a sticker, one ticket each`;
    }
  }
  const cta = $("showcaseCta");
  if (cta) cta.hidden = !game || game.status === "complete";

  const sig = items.map((it) => it.kind + ":" + it.src).join("|");
  if (sig === showcaseSig) return;          // same media as last poll: leave the DOM alone
  showcaseSig = sig;
  showcaseItems = items;

  // blurred backdrop = the lead photo (or the clip's poster)
  const lead = (items.find((it) => it.kind === "photo") || items[0]);
  const bg = lead.kind === "photo" ? lead.src : (lead.poster || "");
  $("showcaseStage").style.setProperty("--showcase-bg", bg ? `url("${bg}")` : "none");

  const strip = $("showcaseStrip");
  if (strip) {
    strip.innerHTML = "";
    strip.hidden = items.length < 2;
    items.forEach((it, i) => {
      const li = document.createElement("li");
      const b = document.createElement("button");
      b.type = "button";
      b.className = "showcase__thumb" + (it.kind === "video" ? " showcase__thumb--clip" : "");
      b.setAttribute("aria-label", it.kind === "video" ? "Play the clip" : `Show photograph ${i + 1}`);
      const im = document.createElement("img");
      im.src = it.kind === "video" ? (it.poster || "") : it.src;
      im.alt = "";
      im.loading = "lazy";
      if (im.src) b.appendChild(im);
      b.addEventListener("click", () => showcaseShow(i, { user: true }));
      li.appendChild(b);
      strip.appendChild(li);
    });
  }
  showcaseShow(0);
}

/* ---- lightbox ---- */
function lightboxShow(i) {
  const lb = $("lightbox"), img = $("lightboxImg"), vid = $("lightboxVid");
  if (!lb || !showcaseItems.length) return;
  showcaseIdx = Math.max(0, Math.min(showcaseItems.length - 1, i));
  const it = showcaseItems[showcaseIdx];
  if (it.kind === "video") {
    img.hidden = true;
    if (vid.getAttribute("src") !== it.src) vid.setAttribute("src", it.src);
    if (it.poster) vid.setAttribute("poster", it.poster);
    vid.hidden = false;
    vid.muted = false;
    const pr = vid.play(); if (pr && pr.catch) pr.catch(() => {});
  } else {
    vid.pause && vid.pause();
    vid.hidden = true;
    img.src = it.src;
    img.alt = `Photograph of the prize: ${(game && game.prize) || ""}`;
    img.hidden = false;
  }
  $("lightboxCount").textContent = `${showcaseIdx + 1} / ${showcaseItems.length}`;
  $("lightboxPrev").disabled = showcaseIdx === 0;
  $("lightboxNext").disabled = showcaseIdx === showcaseItems.length - 1;
}

function lightboxOpen(i) {
  const lb = $("lightbox");
  if (!lb) return;
  const stageVid = $("showcaseVid");
  if (stageVid && !stageVid.hidden) stageVid.pause();
  lb.hidden = false;
  document.body.classList.add("is-locked");
  lightboxShow(i);
  $("lightboxClose").focus();
}

function lightboxClose() {
  const lb = $("lightbox");
  if (!lb || lb.hidden) return;
  const vid = $("lightboxVid");
  vid.pause && vid.pause();
  lb.hidden = true;
  // keep the lock if the drawer or the draw is still up
  const drawerEl = $("drawer");
  const anyOpen = (drawerEl && !drawerEl.hidden) || ($("draw") && !$("draw").hidden);
  document.body.classList.toggle("is-locked", !!anyOpen);
  showcaseShow(showcaseIdx);               // resume the stage where the viewer left off
  const exp = $("showcaseExpand");
  if (exp) exp.focus();
}

function wireShowcase() {
  if (!$("showcase")) return;
  $("showcaseExpand").addEventListener("click", () => lightboxOpen(showcaseIdx));
  // tapping the picture itself also opens it; the clip keeps its tap for play/pause
  $("showcaseImg").addEventListener("click", () => lightboxOpen(showcaseIdx));
  $("showcaseSound").addEventListener("click", () => {
    showcaseUnmuted = !showcaseUnmuted;
    const vid = $("showcaseVid");
    vid.muted = !showcaseUnmuted;
    if (showcaseUnmuted && vid.paused) { const pr = vid.play(); if (pr && pr.catch) pr.catch(() => {}); }
    showcaseShow(showcaseIdx, { user: true });
  });
  if ($("lightbox")) {
    $("lightboxClose").addEventListener("click", lightboxClose);
    $("lightboxPrev").addEventListener("click", () => lightboxShow(showcaseIdx - 1));
    $("lightboxNext").addEventListener("click", () => lightboxShow(showcaseIdx + 1));
    $("lightbox").addEventListener("click", (e) => { if (e.target === $("lightbox") || e.target === $("lightboxFig")) lightboxClose(); });
    document.addEventListener("keydown", (e) => {
      if ($("lightbox").hidden) return;
      if (e.key === "Escape") { e.stopPropagation(); lightboxClose(); }
      else if (e.key === "ArrowLeft") lightboxShow(showcaseIdx - 1);
      else if (e.key === "ArrowRight") lightboxShow(showcaseIdx + 1);
    }, true);
  }
}

function renderPrizeAdmin() {
  if (!ADMIN_UI) return;
  const media = prizeMedia(game);
  const photos = media.photos;
  const video = media.video;
  const max = media.max;

  // only refill the fields when the operator is not mid-edit, so a background
  // refresh cannot wipe something half-typed
  if (document.activeElement !== $("adminGameTitle")) $("adminGameTitle").value = (game && game.title) || "";
  if (document.activeElement !== $("prizeTitle")) $("prizeTitle").value = (game && game.prize) || "";
  // guarded: this field once went missing from index.php, and the unguarded
  // read threw inside the Admin Configurations click before setOverlay() ran,
  // so the drawer never opened and nothing on screen said why
  const copy = $("prizeCopy");
  if (copy && document.activeElement !== copy) copy.value = (game && game.prizeBlurb) || "";

  const n = photos.length;
  $("prizePhotoCount").textContent = n ? `${n} of ${max}` : "none";
  $("prizePhotoCount").classList.toggle("is-full", n >= max);

  const grid = $("prizePhotoGrid");
  grid.innerHTML = "";
  photos.forEach((ph, i) => {
    const cell = document.createElement("div");
    cell.className = "stickup__cell";
    cell.innerHTML = `
      <img src="${escapeHtml(ph.src)}" alt="Prize photograph ${i + 1}">
      <button type="button" class="stickup__kill" title="Remove this photo" aria-label="Remove photograph ${i + 1}">×</button>
    `;
    cell.querySelector(".stickup__kill").addEventListener("click", () => dropPrizePhoto(ph.file));
    grid.appendChild(cell);
  });

  const full = n >= max;
  $("prizeDrop").classList.toggle("is-full", full);
  $("prizeDrop").querySelector(".stickup__dropline").textContent =
    full ? `${max} is the limit — remove one to add another`
         : n ? "Choose more photos or drop them here"
             : "Choose photos or drop them here";
  /* prizePhotoHint is new too — the old markup had a static hint. */
  if ($("prizePhotoHint")) $("prizePhotoHint").textContent = `Up to ${max} images · 4 MB each`;

  /* ---- the clip ---- */
  /* Same reason as the listeners: these nodes may not exist on an older
     index.php, and renderPrizeAdmin() runs on every poll. */
  if (!$("prizeVideoCount")) return;
  $("prizeVideoCount").textContent = video ? (video.bytes ? prettyBytes(video.bytes) : "1 clip") : "none";
  $("prizeVideoCount").classList.toggle("is-full", !!video);

  const vgrid = $("prizeVideoGrid");
  vgrid.innerHTML = "";
  if (video && video.src) {
    const cell = document.createElement("div");
    cell.className = "stickup__cell stickup__cell--vid";
    cell.innerHTML = `
      <video src="${escapeHtml(video.src)}"${video.poster ? ` poster="${escapeHtml(video.poster)}"` : ""}
             muted playsinline preload="metadata"></video>
      <button type="button" class="stickup__kill" title="Remove the clip" aria-label="Remove the clip">×</button>
    `;
    cell.querySelector(".stickup__kill").addEventListener("click", dropPrizeVideo);
    vgrid.appendChild(cell);
  }

  $("prizeVideoDrop").querySelector(".stickup__dropline").textContent =
    video ? "Choose a clip or drop it here to replace" : "Choose a clip or drop it here";
  const lim = game && game.prizeVideoLimit;
  $("prizeVideoHint").textContent = lim ? `One MP4 · up to ${prettyBytes(lim)}` : "One MP4";
}

/** Bytes a person can read. Mirrors prettyBytes() in api.php. */
function prettyBytes(n) {
  if (!n && n !== 0) return "";
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + " GB";
  if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
  if (n >= 1024) return Math.round(n / 1024) + " KB";
  return n + " B";
}

function prizeSay(msg, bad = false) {
  const el = $("prizeStatus");
  if (!el) return;
  el.textContent = msg || "";
  el.hidden = !msg;
  el.classList.toggle("is-bad", !!bad);
}

function titleSay(msg, bad) {
  const el = $("titleStatus");
  if (!el) return;
  el.textContent = msg || "";
  el.hidden = !msg;
  el.classList.toggle("is-bad", !!bad);
}

/* Renames the running wall. Deliberately sends ONLY the title: setPrize is
   key-aware server-side, so an absent blurb means "leave it alone" rather than
   "clear it". */
async function saveTitle() {
  if (!ADMIN_UI) return;
  if (!game) return titleSay("Start a game before renaming it.", true);
  const t = $("adminGameTitle").value.trim();
  if (!t) return titleSay("Give the game a title.", true);
  $("saveTitle").disabled = true;
  try {
    game = await Api.setPrize({ title: t });
    render();
    titleSay("Title saved.");
  } catch (err) {
    titleSay(err.message, true);
  } finally {
    $("saveTitle").disabled = false;
  }
}

/* ---- draw early ---------------------------------------------------------
   A <input type="datetime-local"> speaks the admin's own wall-clock time with
   no zone. The browser's Date does the conversion both ways, so what goes to
   the server is plain unix seconds and the server never guesses a timezone.
   The field is repainted from the server on every poll ONLY while nobody is
   editing it, or a 4-second poll would wipe what is being typed. */
let drawEarlyDirty = false;

function toLocalInput(ts) {
  if (!ts) return "";
  const d = new Date(ts * 1000);
  const p = (n) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
}

function fromLocalInput(v) {
  if (!v) return null;
  const t = new Date(v).getTime();
  return Number.isFinite(t) ? Math.round(t / 1000) : NaN;
}

function paintDrawEarlyAdmin() {
  const input = $("drawEarlyAt");
  if (!input || !game) return;
  const editable = game.status === "open" && API_MODE !== "demo";
  input.disabled = !editable;
  $("saveDrawEarly").disabled = !editable;
  $("clearDrawEarly").disabled = !editable || !game.drawEarlyAt;
  if (!drawEarlyDirty && document.activeElement !== input) input.value = toLocalInput(game.drawEarlyAt);
  // the soonest it may be: the cut-off has to still be ahead, plus a little slack
  const lead = (game.earlyLeadMins || 30) + 5;
  input.min = toLocalInput(Math.floor((Date.now() + serverSkew) / 1000) + lead * 60);
  $("drawEarlyNote").textContent =
    game.status !== "open"
      ? (game.closedEarly ? `Sales closed early. The battle is ${game.battleLong || "booked"}.`
                          : "Only a wall that is still selling can be given a draw time.")
      : game.drawEarlyAt
      ? `Sales close ${game.salesCloseLong}; the battle runs ${game.drawEarlyLong}, sold out or not.`
      : `The battle runs at this time even if the wall has not sold out. Sales close ${game.earlyLeadMins || 30} minutes before it. Leave it empty to wait for the sell-out.`;
}

async function saveDrawEarly(clear) {
  if (!ADMIN_UI || !game) return;
  const at = clear ? null : fromLocalInput($("drawEarlyAt").value);
  if (!clear && at === null) return say("drawEarlyStatus", "Pick a date and time first, or use Clear.", true);
  if (Number.isNaN(at)) return say("drawEarlyStatus", "That date is not readable.", true);
  $("saveDrawEarly").disabled = $("clearDrawEarly").disabled = true;
  try {
    game = await Api.setDrawEarly(at);
    drawEarlyDirty = false;
    render();
    say("drawEarlyStatus", at ? `Saved. Sales close ${game.salesCloseLong}; battle ${game.drawEarlyLong}.`
                              : "Cleared. The battle waits for the sell-out again.");
  } catch (err) {
    say("drawEarlyStatus", err.message, true);
  } finally {
    paintDrawEarlyAdmin();
  }
}

async function takePrizeVideo(fileList) {
  const file = [...fileList][0];
  if (!file) return;
  if (!game) return prizeSay("Start a game before adding a clip.", true);
  if (file.type && file.type !== "video/mp4" && file.type !== "video/quicktime") {
    return prizeSay(`${file.name} — MP4 is the one every phone plays.`, true);
  }
  const lim = (game && game.prizeVideoLimit) || 0;
  if (lim && file.size > lim) {
    return prizeSay(`${file.name} is ${prettyBytes(file.size)} — the limit is ${prettyBytes(lim)}.`, true);
  }

  prizeSay("Uploading the clip… this one can take a moment.");
  try {
    game = await Api.setPrizeVideo(file);
    render();
    prizeSay("Clip added.");
  } catch (err) {
    prizeSay(err.message, true);
  } finally {
    $("prizeVideoFile").value = "";
  }
}

async function dropPrizeVideo() {
  try {
    game = await Api.delPrizeVideo();
    render();
    prizeSay("Clip removed.");
  } catch (err) {
    prizeSay(err.message, true);
  }
}

async function savePrize() {
  if (!ADMIN_UI) return;
  if (!game) return prizeSay("Start a game before setting its prize.", true);
  $("savePrize").disabled = true;
  try {
    // key-aware on the server: no field on the page -> blurb left alone
    const copy = $("prizeCopy");
    game = await Api.setPrize({ name: $("prizeTitle").value.trim(), blurb: copy ? copy.value.trim() : undefined });
    render();
    prizeSay("Prize saved.");
  } catch (err) {
    prizeSay(err.message, true);
  } finally {
    $("savePrize").disabled = false;
  }
}

async function takePrizePhoto(fileList) {
  if (!ADMIN_UI) return;
  const all = [...fileList];
  if (!all.length) return;
  if (!game) return prizeSay("Start a game before adding a prize photo.", true);

  const max = (game && game.prizePhotoMax) || 5;
  const room = max - ((game.prizePhotos && game.prizePhotos.length) || 0);
  if (room <= 0) return prizeSay(`That is already ${max} photographs. Remove one first.`, true);

  /* Checked here as well as on the server, so a wrong file is refused before
     it is uploaded rather than after. The server still checks: this is a
     courtesy, not the guard. */
  const good = [];
  for (const file of all) {
    if (!STICKER_TYPES.includes(file.type)) { prizeSay(`${file.name} — not a PNG, JPG, WebP or GIF`, true); continue; }
    if (file.size > STICKER_BYTES) { prizeSay(`${file.name} — over 4 MB`, true); continue; }
    good.push(file);
  }
  if (!good.length) return;

  const send = good.slice(0, room);
  prizeSay(send.length > 1 ? `Uploading ${send.length}…` : "Uploading…");
  try {
    game = await Api.setPrizePhoto(send);
    render();
    prizeSay(game.notice || (send.length > 1 ? `${send.length} photos added.` : "Photo added."),
             !!game.notice);
  } catch (err) {
    prizeSay(err.message, true);
  } finally {
    $("prizeFile").value = "";
  }
}

async function dropPrizePhoto(file) {
  try {
    game = await Api.delPrizePhoto(file);
    render();
    prizeSay("Photo removed.");
  } catch (err) {
    prizeSay(err.message, true);
  }
}

/* ------------------------------------------------------------------- view */

const myHolds = () => (game ? game.stubs.filter(isMine) : []);

/* Countdowns run against the server's clock, not the visitor's. A machine with a
   wrong system time would otherwise show a hold expiring in the past. */
const serverNow = () => Date.now() + serverSkew;

/* Every response that carries the game also carries the server's clock. */
function syncClock(g) {
  if (g && g.now) serverSkew = g.now * 1000 - Date.now();
}

/* Holds made at different moments expire at different moments — the countdown
   tracks whichever goes first, since that is the one about to cost someone a stub. */
function nextDeadline() {
  const times = myHolds().map((s) => s.expires).filter(Boolean);
  return times.length ? Math.min(...times) * 1000 : 0;
}

function clock(ms) {
  const total = Math.max(0, Math.round(ms / 1000));
  return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, "0")}`;
}

async function tickHolds() {
  const holds = myHolds();
  const timer = $("basketTimer");
  const note = $("holdNote");

  if (!holds.length || !game || game.status !== "open") {
    timer.hidden = true;
    note.textContent = "";
    holdWarn = { deadline: 0, two: false, thirty: false };
    return;
  }

  // each held stub counts down on its own face, so it is obvious which one goes first
  document.querySelectorAll(".stub__timer").forEach((el) => {
    const exp = Number(el.dataset.expires) || 0;
    const ms = exp ? exp * 1000 - serverNow() : 0;
    el.textContent = ms > 0 ? clock(ms) : "expired";
    el.classList.toggle("is-warn", ms <= 120000 && ms > 30000);
    el.classList.toggle("is-urgent", ms <= 30000);
  });

  const deadline = nextDeadline();
  if (!deadline) { timer.hidden = true; return; }

  if (deadline !== holdWarn.deadline) holdWarn = { deadline, two: false, thirty: false };
  const left = deadline - serverNow();

  if (left <= 0) {
    // let the authority decide it is really gone: the server, or the demo sweep
    const before = holds.length;
    await refresh();
    const lost = before - myHolds().length;
    if (lost > 0) toast(`${lost} ticket${lost === 1 ? "" : "s"} expired and went back on the wall.`, 5000);
    return;
  }

  timer.hidden = false;
  timer.textContent = clock(left);
  timer.classList.toggle("is-warn", left <= 120000 && left > 30000);
  timer.classList.toggle("is-urgent", left <= 30000);

  const many = holds.length > 1 ? ` (first of ${holds.length})` : "";
  note.textContent = `Held for another ${clock(left)}${many}. Unpaid tickets go back on the wall.`;

  if (left <= 30000 && !holdWarn.thirty) {
    holdWarn.thirty = true;
    toast("30 seconds left on your stickers. Pay now or the tickets go back on the wall.", 6000);
  } else if (left <= 120000 && !holdWarn.two) {
    holdWarn.two = true;
    toast("2 minutes left to pay for the stickers you're holding.", 6000);
  }
}
const paidStubs = () => (game ? game.stubs.filter((s) => s.status === "paid") : []);

/* The other walls: a strip under the title, only when there is more than one
   to choose between. Each chip links to that wall's own page (on admin.php it
   stays on admin.php, so the drawer follows). */
function renderGameSwitch(games) {
  const el = $("gameSwitch");
  if (!el) return;
  const running = games.filter((g) => g.status === "open" || g.status === "drawing");
  const show = running.length > 1 || (running.length >= 1 && game && game.status !== "open" && game.status !== "drawing");
  el.hidden = !show;
  if (!show) { el.innerHTML = ""; return; }
  el.innerHTML = `<span class="gameswitch__label">${running.length} running</span>` + games.map((g) => {
    const here = game && g.code === game.code;
    const state = g.status === "open" ? `${g.sold}/${g.slots} sold · ${money(g.price)}`
                : g.status === "drawing" ? (g.closedEarly ? "sales closed · battle soon" : "sold out · battle soon") : "drawn";
    return `<a class="gameswitch__chip${here ? " is-here" : ""}${g.status === "complete" ? " is-done" : ""}" href="${gameHref(g.code)}"${here ? ' aria-current="page"' : ""}>`
      + `<b>${escapeHtml(g.title)}</b><span>${escapeHtml(g.code)} · ${escapeHtml(state)}</span></a>`;
  }).join("");
}

function render() {
  if (!game) return;
  syncClock(game);
  /* Remember an unpaid basket for as long as its holds last. A token that came
     back in a return URL is not re-saved: it has already been to
     Checkout once and should not collect new holds after a refresh. */
  if (!params.get("cart")) {
    const until = nextDeadline();
    keepCart(until ? until - serverSkew + 5000 : 0);
  }
  const paid = paidStubs().length;
  const held = game.stubs.filter((s) => s.status === "held").length;
  const pct = Math.round((paid / game.slotCount) * 100);

  $("gameCode").textContent = "GAME " + game.code;
  renderGameSwitch(game.games || []);
  if ($("poolEditBlock")) {
    $("poolEditBlock").hidden = !(game.status === "open" || game.status === "drawing");
    $("poolEditHead").textContent = `Change what players can hold on ${game.code} (already open)`;
  }
  $("gameTitle").textContent = game.title;
  $("soldCount").textContent = paid;
  $("totalCount").textContent = game.slotCount;
  $("priceTag").textContent = money(game.price);
  $("designTag").textContent = stickerRun().length || "—";
  $("meterFill").style.width = pct + "%";
  $("meterBar").setAttribute("aria-valuenow", pct);
  $("sealHash").textContent = game.sealHash;
  paintOffWallWin();
  // the seed only exists after the draw; until then there is nothing to reveal
  $("seedPair").hidden = !game.seed;
  if (game.seed) $("seedCode").textContent = game.seed;

  const left = game.slotCount - paid;
  $("meterStatus").textContent =
    game.status === "complete"
      ? `Drawn — ticket ${game.winner + 1} took it.`
      : game.closedEarly
      ? `Sales closed early with ${paid} of ${game.slotCount} sold. Everyone on the wall goes into the pile.`
      : left === 0
      ? "Every sticker sold. Everyone into the pile."
      : `${left} sticker${left === 1 ? "" : "s"} still to sell` + (held ? ` · ${held} on hold` : "") + "."
        + (game.status === "open" && game.salesCloseLong
            ? ` Sales close ${game.salesCloseLong} — the battle runs ${game.drawEarlyLabel}, sold out or not.` : "");

  renderWall();
  renderRoster();
  renderStickers();
  renderStickerAdmin();
  renderPrize();
  renderShowcase();
  renderPrizeAdmin();
  renderBasket();
  renderAdminStats();
  lockWhenSold();
  tickBattle();
}

/* Once every sticker is gone there is nothing left to build a fighter for.
   Leaving the form live let people fill it in, press the button and get
   nothing — the wall had no open stub to give them. */
function lockWhenSold() {
  const openLeft = game.stubs.some((s) => s.status === "open");
  const closed = game.status !== "open" || !openLeft;
  const note = $("closedNote");

  ["holderName", "holderEmail", "startPicking", "randomise"].forEach((id) => {
    const el = $(id);
    if (el) el.disabled = closed;
  });
  document.querySelectorAll("#headRow button, #buildRow button, #shoeRow button, #itemRow button")
    .forEach((b) => (b.disabled = closed));
  $("stepOne").classList.toggle("is-shut", closed);

  if (!note) return;
  note.hidden = !closed;
  note.textContent =
    game.status === "complete" ? "This run is drawn and closed. The next wall will open here."
    : game.status === "drawing" && game.closedEarly ? "Sales on this run are closed. The battle is scheduled — the countdown is at the top of the page."
    : game.status === "drawing" ? "Every sticker in this run is sold. The battle is scheduled — the countdown is at the top of the page."
    : "Every sticker in this run is sold. Nothing left to claim.";
}

function renderWall() {
  const wall = $("wall");
  wall.innerHTML = "";
  $("wallEmpty").hidden = true;

  game.stubs.forEach((s) => {
    const mine = isMine(s);
    const b = document.createElement("button");
    b.type = "button";
    b.className = "stub";
    if (s.status === "open") b.className += " stub--open";
    else if (mine) b.className += " stub--mine";
    else if (s.status === "held") b.className += " stub--held";

    if (game.status === "complete") {
      const won = s.index === game.winner;
      b.classList.add(won ? "stub--won" : "stub--dim");
      // the winner stays live: it is how you rewatch the scuffle
      b.disabled = !won;
      if (won) b.classList.add("stub--replay");
    } else if (s.status === "paid" || (s.status === "held" && !mine)) {
      b.disabled = true;
    }

    const label =
      s.status === "paid" ? escapeHtml(s.holder)
      : mine ? escapeHtml(s.holder || ($("holderName") && $("holderName").value.trim()) || "Held for you")
      : s.status === "held" ? "On hold"
      : "Open";

    const sub =
      s.status === "paid" ? escapeHtml(s.code)
      : mine ? `<span class="stub__timer" data-expires="${s.expires || 0}">--:--</span> · tap to release`
      : s.status === "held" ? "someone's paying"
      : "tap to claim";

    const meta =
      game.status === "complete" && s.index === game.winner ? "Winner · tap to replay the battle"
      : s.status === "paid" ? "Sticker sold"
      : mine ? "Yours — unpaid"
      : "";

    /* The number is split across an <i> and a text node, which some screen
       readers announce as "No." and then the digits separately, or drop. The
       number IS the product here, so it gets said properly. */
    b.setAttribute("aria-label",
      `Ticket number ${s.index + 1} — ${
        game.status === "complete" && s.index === game.winner
          ? `winner, ${s.holder || "a bonus seat"}. Activate to replay the battle`
        : s.status === "paid" ? `sold to ${s.holder}`
        : mine ? "yours, held and unpaid"
        : s.status === "held" ? "on hold by someone else"
        : "open, tap to claim"}`);

    b.innerHTML = `
      <img class="stub__fig" src="${figureThumb(s.spec || mySpec)}" alt="" aria-hidden="true">
      <span class="stub__num"><i>No.</i>${String(s.index + 1).padStart(2, "0")}</span>
      <span class="stub__name">${label}</span>
      <span class="stub__code">${sub}</span>
      ${meta ? `<span class="stub__meta">${meta}</span>` : ""}
    `;

    if (game.status === "open" && (s.status === "open" || mine)) {
      b.addEventListener("click", () => toggleStub(s.index, mine));
    } else if (game.status === "complete" && s.index === game.winner) {
      b.addEventListener("click", replayDraw);
    }
    wall.appendChild(b);
  });

  /* Bonus seats: free entries sit ABOVE the paid
     wall. Same tile, marked, never clickable to claim — they are extra tiles,
     not stubs, and the wall still sells out on the paid ones. */
  (game.bonus || []).forEach((s) => {
    const b = document.createElement("button");
    b.type = "button";
    b.className = "stub stub--bonus";
    const won = game.status === "complete" && s.index === game.winner;
    if (game.status === "complete") b.classList.add(won ? "stub--won" : "stub--dim");
    b.disabled = !won;
    b.setAttribute("aria-label", `Bonus seat — ${s.holder}${won ? ", winner. Activate to replay the battle" : ""}`);
    b.innerHTML = `
      <img class="stub__fig" src="${figureThumb(s.spec || DEFAULT_SPEC)}" alt="" aria-hidden="true">
      <span class="stub__num"><i>Free</i>★</span>
      <span class="stub__name">${escapeHtml(s.holder)}</span>
      <span class="stub__code">${escapeHtml(s.code)}</span>
      <span class="stub__meta">${won ? "Winner · tap to replay the battle" : "Bonus seat"}</span>
    `;
    if (won) b.addEventListener("click", replayDraw);
    wall.appendChild(b);
  });
}

function renderRoster() {
  const list = $("rosterList");
  const tally = {};
  paidStubs().forEach((s) => {
    if (!tally[s.holder]) tally[s.holder] = { count: 0, free: 0, spec: s.spec };
    tally[s.holder].count++;
  });
  (game.bonus || []).forEach((s) => {
    if (!tally[s.holder]) tally[s.holder] = { count: 0, free: 0, spec: s.spec };
    tally[s.holder].free++;
  });
  // odds are over everyone in the draw: the full wall plus the bonus seats
  const field = game.slotCount + (game.bonus || []).length;
  const rows = Object.entries(tally).sort((a, b) => b[1].count - a[1].count);

  $("rosterEmpty").hidden = rows.length > 0;
  list.innerHTML = "";
  rows.forEach(([name, info]) => {
    const odds = (((info.count + info.free) / field) * 100).toFixed(1);
    const li = document.createElement("li");
    li.className = "roster__item";
    li.innerHTML = `
      <img class="roster__fig" src="${figureThumb(info.spec || DEFAULT_SPEC, 26, 35)}" alt="" aria-hidden="true">
      <div class="roster__body">
        <div class="roster__top">
          <span class="roster__name">${escapeHtml(name)}</span>
          <span class="roster__odds">${odds}%</span>
        </div>
        <div class="roster__bar"><i style="width:${odds}%"></i></div>
        <span class="roster__stakes">${info.count ? `${info.count} sticker${info.count === 1 ? "" : "s"} · ${money(info.count * game.price)} paid` : ""}${info.count && info.free ? " · " : ""}${info.free ? `${info.free} bonus seat${info.free === 1 ? "" : "s"}` : ""}</span>
      </div>
    `;
    list.appendChild(li);
  });
}

async function renderLedger() {
  const rows = await Api.history();
  const body = $("ledgerBody");
  $("ledgerEmpty").hidden = rows.length > 0;
  body.innerHTML = "";
  rows.forEach((r) => {
    const tr = document.createElement("tr");
    /* "Field: 3" was a number with no unit and no sentence around it. The
       count only means anything next to the winning ticket, so it says so
       there — "ticket 2 of 3" — and the column is gone. */
    tr.innerHTML = `
      <td>${escapeHtml(r.title)}<br><span class="ledger__proof">${escapeHtml(r.code)}</span></td>
      <td>${new Date(r.drawnAt).toLocaleString([], { dateStyle: "medium", timeStyle: "short" })}</td>
      <td><span class="ledger__win">${escapeHtml(r.winner)}</span>
          <span class="ledger__proof">ticket ${r.winningStub} of ${r.field}</span>
          <span class="ledger__losers">Flattened: ${r.losers.length ? escapeHtml(r.losers.join(", ")) : "—"}</span></td>
      <td>
        ${r.proof ? `<span class="ledger__hash"><b>Seed</b>${escapeHtml(r.proof)}</span>` : ""}
        <span class="ledger__hash"><b>Sealed hash</b>${escapeHtml(r.seal || "—")}</span>
      </td>
      <td><button type="button" class="ghost-btn ghost-btn--small ledger__replay"
                  data-replay="${escapeHtml(r.code)}">Replay battle</button>${
        ADMIN_UI ? `<button type="button" class="ghost-btn ghost-btn--small ledger__hide"
                  data-hide="${escapeHtml(r.code)}" title="Take this run off the public ledger">Hide</button>` : ""
      }</td>
    `;
    body.appendChild(tr);
  });

  body.querySelectorAll("[data-replay]").forEach((b) =>
    b.addEventListener("click", () => replayPast(b.dataset.replay))
  );

  /* Test runs should not sit on a public record forever, and neither should
     the operator have to open phpMyAdmin to take one down. */
  body.querySelectorAll("[data-hide]").forEach((b) =>
    b.addEventListener("click", async () => {
      b.disabled = true;
      try {
        await Api.archiveGame(b.dataset.hide, true);
        await renderLedger();
        toast(`${b.dataset.hide} is off the ledger. It is hidden, not deleted.`, 4500);
      } catch (err) {
        toast(err.message);
        b.disabled = false;
      }
    })
  );
}

function renderAdminStats() {
  if (!ADMIN_UI) return;
  // what the wall is DOING
  $("adminStats").innerHTML = `
    <div><span>Code</span><span>${game.code}</span></div>
    <div><span>Status</span><span>${game.status}</span></div>
    <div><span>Sold</span><span>${paidStubs().length} / ${game.slotCount}</span></div>
    <div><span>On hold</span><span>${game.stubs.filter((s) => s.status === "held").length}</span></div>
    <div><span>Taken</span><span>${money(paidStubs().length * game.price)}</span></div>
    <div><span>Prize</span><span>${escapeHtml(game.prize)}</span></div>
    <div><span>Prize photos</span><span>${(game.prizePhotos && game.prizePhotos.length) || 0} of ${game.prizePhotoMax || 10}</span></div>
    <div><span>Prize clip</span><span>${game.prizeVideo ? "yes" : "none"}</span></div>
    <div><span>Sticker designs</span><span>${stickerRun().length} of ${STICKER_MAX}</span></div>
    <div><span>Items on offer</span><span>${((game.pool || {}).items || []).length}</span></div>
    ${game.battleLong ? `<div><span>Battle</span><span>${escapeHtml(game.battleLong)}</span></div>` : ""}
    ${game.drawEarlyLong && game.status === "open" ? `<div><span>Sales close</span><span>${escapeHtml(game.salesCloseLong || "")}</span></div>
    <div><span>Draws early</span><span>${escapeHtml(game.drawEarlyLong)}</span></div>` : ""}
    ${game.closedEarly && game.status === "drawing" ? `<div><span>Closed early</span><span>battle booked, not sold out</span></div>` : ""}
  `;
  paintDrawEarlyAdmin();

  // "anyway" only makes sense while there is a reason to wait
  $("forceDraw").textContent =
    game.status === "drawing" ? "Start the battle now, don't wait"
    : game.status === "complete" ? "Already drawn"
    : "Draw now anyway";
  $("forceDraw").disabled = game.status === "complete";

  // what the wall WAS SET TO, and cannot be changed without replacing it
  const poolIds = (game.pool || {}).items || [];
  const poolNames = poolIds
    .map((id) => (ITEMS.find((i) => i.id === id) || {}).label || id)
    .join(", ");
  $("gameFrozen").innerHTML = `
    <div><span>Stickers in the run</span><span>${game.slotCount}</span></div>
    <div><span>Price per sticker</span><span>${money(game.price)}</span></div>
    <div><span>Wielding pool</span><span>${escapeHtml(poolNames || "—")}</span></div>
  `;

  paintNewGameBlock();
}

/* Starting the next wall is only destructive SOMETIMES, and the panel used to
   say "Cancel TW0001 and open a new wall" regardless — including on a game
   that had sold out, drawn a winner and closed. There is nothing left to
   cancel there; newGame() only cancels walls still in 'open' or 'drawing', so
   the warning was not merely alarming, it was false.

   Three states, and the styling follows the words: red only when something
   real is about to be thrown away. */
/* A free entry can win — the form route is one config constant away — and a
   free entry has no stub, so there is nothing on the wall to click. This is
   the replay affordance for that case, and all that is left of the free-ways
   block that used to sit above the footer. */
function paintOffWallWin() {
  const offWall = $("offWallWin");
  if (offWall) offWall.hidden = !(game.status === "complete" && game.winnerOffWall);
}

function say(id, msg, bad) {
  const el = $(id);
  if (!el) return;
  el.textContent = msg || "";
  el.hidden = !msg;
  el.classList.toggle("is-bad", !!bad);
}

function paintNewGameBlock() {
  const block = $("newGameBlock");
  const sold  = paidStubs().length;
  const done  = game.status === "complete" || game.status === "cancelled";
  const risky = !done && sold > 0;

  $("newGameHead").textContent = done ? "Start the next game" : "Start a new game";

  /*
     or replaced, so the red "cancels TW…" state is gone. */
  $("newGameCancels").textContent =
    done ? `${game.code} is finished` : `${game.code} keeps running — ${sold} sold`;
  $("createGame").textContent = done ? "Open the next wall" : "Open another wall alongside it";
  block.classList.remove("drawer__block--danger");
  $("createGame").classList.remove("solid-btn--danger");
  $("newGameWarn").hidden = true;
  void risky;

  /* Opened once when the wall closes, because it is then the only thing left
     to do in this panel. Latched so a poll cannot reopen it after it has been
     deliberately shut. */
  if (done && !paintNewGameBlock.opened) {
    paintNewGameBlock.opened = true;
    block.open = true;
  }
  if (!done) paintNewGameBlock.opened = false;
}

function toast(msg, ms = 3600) {
  const t = $("toast");
  t.textContent = msg;
  t.hidden = false;
  clearTimeout(toast._t);
  toast._t = setTimeout(() => (t.hidden = true), ms);
}

/* Every overlay opens and closes through here, so the scroll lock and the
   focus hand-back can't drift apart. */
function setOverlay(el, open, focusBack) {
  if (!el) return;
  el.hidden = !open;
  // the drawer is absent entirely on the buyer's page
  const drawerEl = $("drawer");
  const anyOpen = (drawerEl && !drawerEl.hidden) || !$("draw").hidden;
  document.body.classList.toggle("is-locked", anyOpen);
  if (!open && focusBack) focusBack.focus();
}

/* ------------------------------------------------------- steps and basket */

function setStep(n) {
  step = n;
  [["stepOne", 1], ["stepTwo", 2], ["stepThree", 3]].forEach(([id, i]) => {
    const el = $(id);
    el.classList.toggle("is-active", i === n);
    el.classList.toggle("is-done", i < n);
  });
}

function renderBasket() {
  const holds = myHolds();
  const count = holds.length;
  const total = count * game.price;

  $("pickedLine").textContent = count
    ? `Holding ${count} sticker${count === 1 ? "" : "s"} · ticket${count === 1 ? "" : "s"} No. ${holds.map((s) => s.index + 1).join(", No. ")}`
    : "Nothing held yet.";

  $("paySum").textContent = count ? `${count} × ${money(game.price)} = ${money(total)}` : "—";
  $("payNow").disabled = count === 0;
  $("payNow").textContent = count ? `Pay ${money(total)}` : "Pay";

  $("basketCount").textContent = `${count} sticker${count === 1 ? "" : "s"}`;
  $("basketMath").textContent = `${count} × ${money(game.price)} = ${money(total)}`;
  tickHolds();
  $("basketPay").textContent = `Pay ${money(total)}`;
  $("basket").hidden = count === 0;
  document.body.classList.toggle("has-basket", count > 0);

  if (count > 0 && step < 3) setStep(3);
  else if (count === 0 && step === 3) setStep(2);
}

/* ------------------------------------------------------- holding + paying */

function identityReady() {
  const name = $("holderName").value.trim();
  const email = $("holderEmail").value.trim();
  if (!name) return "Add the name you want on the wall.";
  if (!email || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return "Add an email — the receipt and the result go there.";
  return null;
}

async function toggleStub(index, mine) {
  if (mine) {
    game = await Api.release(index, cartToken);
    render();
    return;
  }

  const problem = identityReady();
  if (problem) {
    setStep(1);
    $("claimHint").textContent = problem;
    $("claimHint").classList.add("is-warn");
    $("holderName").focus();
    $("holderName").scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block: "center" });
    return;
  }

  try {
    game = await Api.hold(index, $("holderName").value.trim(), $("holderEmail").value.trim(), mySpec, cartToken);
    render();
  } catch (err) {
    toast(err.message);
    await refresh();
  }
}

async function payNow() {
  const holds = myHolds();
  if (!holds.length) return;
  $("payNow").disabled = true;
  $("basketPay").disabled = true;

  try {
    const session = await Api.checkout(cartToken);
    if (session && session.url && window.pwTrack) {
      const mine = game ? game.stubs.filter(isMine).length : 0;
      window.pwTrack("begin_checkout", { currency: "USD", value: mine * (game ? game.price : 0), game: game ? game.code : "" });
    }

    if (session.url) {
      // live: hand off to the payment provider. The webhook, not this redirect, confirms it.
      keepCart(0);   // the return URL carries it; a later visit starts a fresh basket
      window.location.assign(session.url);
      return;
    }

    // demo: stand in for the round trip
    toast("A checkout would open here. Confirming the payment…", 2400);
    await wait(1400);
    game = await DemoStore.confirmPayment(cartToken);
    render();
    toast(`Paid ${money(session.amount_cents / 100)} for ${session.stubs} sticker${session.stubs === 1 ? "" : "s"}.`);
    setStep(2);
    checkFull();
  } catch (err) {
    toast(err.message);
    await refresh();
  } finally {
    $("payNow").disabled = false;
    $("basketPay").disabled = false;
  }
}

async function releaseAll() {
  for (const s of myHolds()) game = await Api.release(s.index, cartToken);
  render();
}

async function refresh() {
  game = await Api.current();
  render();
  checkFull();
}

/* The wall filling no longer starts the battle. The server schedules it an
   hour out and emails everyone the time; this just makes sure the board picks
   the new state up straight away rather than on the next poll. */
/* Written from the buyer's side: what they now own, where their fighter is,
   and when they will hear from us. "Your stickers are in the bag" described
   the seller's bag, which meant nothing to the person who had just paid. */
function paidLine() {
  const n = myPaidCount();
  const s = n === 1 ? "" : "s";
  return `Your ${n || ""} sticker${s} will be mailed to you, and your stick figure is representing you `
       + `on the raffle wall. You'll be notified 60 minutes before the battle once it's scheduled.`;
}

function myPaidCount() {
  const name = ($("holderName") && $("holderName").value.trim()) || "";
  if (!game || !name) return 0;
  return game.stubs.filter((s) => s.status === "paid" && s.holder === name).length;
}

function checkFull() {
  if (drawing || !game || game.status !== "open") return;
  if (paidStubs().length >= game.slotCount) refresh();
}

/* Counts down to the announced battle, then plays it.

   The draw itself is the server's job — it runs on the first request after the
   clock expires, whether or not anyone is watching — so at zero this asks for
   the result rather than producing one. Every watcher therefore plays the same
   battle and sees the same winner. */
function tickBattle() {
  const bar = $("battle");
  if (!bar) return;

  const at = game && game.battleAt;
  if (!at || !game || (game.status !== "drawing" && game.status !== "open")) {
    bar.hidden = true;
    return;
  }
  if (game.status !== "drawing") { bar.hidden = true; return; }

  bar.hidden = false;
  if ($("battleEyebrowEarly")) {
    $("battleEyebrowEarly").hidden = !game.closedEarly;
    $("battleEyebrow").hidden = !!game.closedEarly;
  }
  const left = at * 1000 - (Date.now() + serverSkew);

  if (left > 0) {
    $("battleClock").textContent = longClock(left);
    $("battleWhen").textContent = game.battleLong || game.battleLabel || "";
    bar.classList.toggle("is-soon", left < 5 * 60 * 1000);
    return;
  }

  $("battleClock").textContent = "0:00";
  $("battleWhen").textContent = "Starting…";
  // the server draws on the request this triggers; then we play what it says
  if (!drawing && !battleAsked) {
    battleAsked = true;
    refresh().then(() => {
      battleAsked = false;
      if (game && game.status === "complete" && !drawnLocally) playDraw();
    });
  }
}

function longClock(ms) {
  const t = Math.max(0, Math.round(ms / 1000));
  const h = Math.floor(t / 3600);
  const m = Math.floor((t % 3600) / 60);
  const sec = t % 60;
  return (h ? h + ":" + String(m).padStart(2, "0") : String(m)) + ":" + String(sec).padStart(2, "0");
}

/* ---------------------------------------------------------------- the draw */

async function runDraw() {
  if (drawing) return;
  game = await Api.draw();
  playDraw();
}

/* Plays the battle from a game that has already been drawn. Separated from
   runDraw() because the scheduled path never calls Api.draw(): by the time the
   countdown hits zero the server has settled the result, and asking a second
   time would fail with "nothing to draw" while the animation sat waiting. */
/* replay: the same animation, from the stored result, with the side effects
   left out. Notices are the important one — a replay that re-ran Api.notify()
   would email every holder again each time somebody rewatched the scuffle. */
/* Built from the server's roster rather than from the wall.

   The wall only holds stubs, and a free entry is not a stub — it is a name in
   the hat with no sticker attached. Reading the cast off the wall therefore
   missed every free entrant, and when one of them won, findIndex returned -1
   and Math.max(0, -1) cheerfully animated the wrong person as the winner.
   One roster, from the one place that has all of it. */
async function playDraw(replay = false) {
  if (drawing || !game) return;
  try {
    const r = await Api.replay(game.code);
    return showScuffle({
      fighters: r.fighters, winnerIdx: r.winnerIdx, prize: r.prize,
      seed: r.seed || r.code, replay
    });
  } catch (err) {
    toast(err.message);
  }
}

/* One animation, driven entirely by its argument. The live draw and a replay
   of a wall that closed weeks ago both come through here — the only difference
   is where the roster was read from and whether anyone gets emailed. */
async function showScuffle({ fighters, winnerIdx, prize, seed, replay }) {
  if (drawing) return;
  if (!fighters || !fighters.length) return toast("Nothing to replay.");
  drawing = true;
  drawnLocally = true;
  if (!replay) $("meterStatus").textContent = "Every sticker sold. Everyone into the pile.";

  const winner = fighters[winnerIdx] || fighters[0];

  setOverlay($("draw"), true);
  $("prizeCard").hidden = true;
  $("drawClose").hidden = true;
  $("skipDraw").hidden = false;
  $("picker").classList.remove("is-locked");
  $("picker").textContent = "EVERYONE IN";
  $("gifMeta").textContent = `${fighters.length} fighters · 10 fps`;

  // the seed makes this the same fight every time it is watched
  const scuffle = runScuffle($("scuffle"), fighters, winnerIdx, {
    onPicker: (text) => ($("picker").textContent = text),
    onLock: () => $("picker").classList.add("is-locked")
  }, seed);
  $("skipDraw").onclick = () => scuffle.skip();

  await scuffle.finished;

  $("skipDraw").hidden = true;
  burstConfetti();

  const stakes = fighters.filter((f) => f.name === winner.name).length;
  $("prizeFig").src = figureThumb(winner.spec || DEFAULT_SPEC, 96, 128);
  $("prizeStub").textContent = `Ticket ${String(winner.stub).padStart(2, "0")}${winner.code ? " · " + winner.code : ""}`;
  $("prizeName").textContent = winner.name;
  // a colon, because the prize is now the name of a piece of artwork rather
  // than a phrase like "the whole pot" that read as a sentence
  $("prizeLine").textContent = `Last one standing out of ${fighters.length}, holding ${stakes} ticket${stakes === 1 ? "" : "s"}. Wins: ${prize}.`;
  $("prizeNote").textContent = API_MODE === "demo" ? "Working out who would be notified…" : "Sending notices…";
  $("prizeCard").hidden = false;

  // a buyer watching the draw has no admin fields to read; the server falls
  // back to ADMIN_EMAIL and notifies everyone, which is the intended default
  if (replay) {
    $("prizeNote").textContent = "A replay of the draw that already happened. Nobody was emailed again.";
  } else {
    const noticeTo  = $("adminEmail") ? $("adminEmail").value.trim() : "";
    const noticeAll = $("notifyAll") ? $("notifyAll").checked : true;
    const note = await Api.notify(game, noticeTo, noticeAll);
    const plural = note.sent === 1 ? "" : "es";
    $("prizeNote").textContent = note.simulated
      ? `Demo mode — no email sent. Live, this would go to ${note.sent} address${plural}. Result logged.`
      : note.sent === 0
        ? "Notices for this draw had already gone out. Result logged."
        : `Notice sent to ${note.sent} address${plural}, admin included. Result logged.`;
  }
  $("drawClose").hidden = false;

  if (!replay) await renderLedger();
  render();
  drawing = false;
}

/* The scuffle is the thing people bought a ticket to watch, and it is easy to
   miss — it can run while the page is closed. The winning stub stays live
   after the draw and plays it back on demand. */
/* A finished wall from the ledger. Same overlay, same code path — the roster
   and the seed come from the server instead of from the game on screen. */
async function replayPast(code) {
  if (drawing) return;
  try {
    const r = await Api.replay(code);
    await showScuffle({
      fighters: r.fighters, winnerIdx: r.winnerIdx, prize: r.prize,
      seed: r.seed || r.code, replay: true
    });
  } catch (err) {
    toast(err.message);
  }
}

function replayDraw() {
  if (!game || game.status !== "complete" || game.winner === null) return;
  playDraw(true);
}

/* ------------------------------------------------------------- confetti */
/* Paper punch-outs — same chads a ticket punch leaves behind. */

function burstConfetti() {
  const canvas = $("confetti");
  if (reducedMotion) return;
  const ctx = canvas.getContext("2d");
  const dpr = window.devicePixelRatio || 1;
  canvas.width = canvas.clientWidth * dpr;
  canvas.height = canvas.clientHeight * dpr;
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  const W = canvas.clientWidth, H = canvas.clientHeight;
  const colors = ["#F2A93B", "#D33A5B", "#5FCFA8", "#EFE3CB", "#3350C4"];
  const chads = [];

  for (let i = 0; i < 150; i++) {
    chads.push({
      x: W / 2 + (Math.random() - 0.5) * 160,
      y: H / 2 + (Math.random() - 0.5) * 70,
      vx: (Math.random() - 0.5) * 11,
      vy: -6 - Math.random() * 11,
      r: 3 + Math.random() * 4,
      spin: Math.random() * Math.PI,
      dspin: (Math.random() - 0.5) * 0.3,
      color: colors[Math.floor(Math.random() * colors.length)]
    });
  }

  let frames = 0;
  (function tick() {
    ctx.clearRect(0, 0, W, H);
    chads.forEach((c) => {
      c.vy += 0.24;
      c.vx *= 0.995;
      c.x += c.vx;
      c.y += c.vy;
      c.spin += c.dspin;
      ctx.save();
      ctx.translate(c.x, c.y);
      ctx.rotate(c.spin);
      ctx.fillStyle = c.color;
      ctx.beginPath();
      ctx.ellipse(0, 0, c.r, Math.max(0.6, Math.abs(Math.cos(c.spin)) * c.r), 0, 0, Math.PI * 2);
      ctx.fill();
      ctx.restore();
    });
    frames++;
    if (frames < 260) requestAnimationFrame(tick);
    else ctx.clearRect(0, 0, W, H);
  })();
}

/* ----------------------------------------------------------------- wiring */

const SAMPLE = ["Dana R.", "Marcus", "Priya", "The Ortegas", "J. Whitlock", "Nadia", "Sam K.", "Toshi", "Bea", "Frankie"];

async function seedDemoGame() {
  game = await Api.newGame({ title: "Saturday Drop", slots: 24, price: 5, prize: "Framed 11×14 original" });
  // stand-in art so the gallery and step 4 are not empty boxes on a first visit
  DemoStore.game.stickers = DEMO_STICKERS.map((d, i) => ({
    id: `demo-seed-${i}`, name: d.name, url: demoStickerArt(d.spec)
  }));
  DemoStore.game.prizeBlurb =
    "Hand-inked on cotton rag, one of one, signed on the back. Framed behind glass and shipped "
    + "insured. Replace this with the real piece from Run the wall.";
  DemoStore.game.prizePhoto = demoPrizeArt();
  DemoStore.save();
  // a few stubs already sold, so the wall reads as live
  for (const i of [0, 1, 4, 5, 9, 12, 13, 18]) {
    const other = randomHex(16);
    await Api.hold(i, SAMPLE[randomInt(SAMPLE.length)], null, randomSpec(game.pool), other);
    await DemoStore.confirmPayment(other);
  }
  return Api.current();
}

async function boot() {
  await tagCart();
  buildPoolPicker();
  loadAdminToken();
  if ($("resetDemo")) $("resetDemo").hidden = API_MODE !== "demo";

  if (API_MODE === "demo") {
    const saved = DemoStore.load();
    if (saved) {
      game = DemoStore.game;
      if (!params.get("cart") && saved.cart) cartToken = saved.cart;   // keep my own holds mine
    } else {
      game = await seedDemoGame();
    }
  } else {
    game = await Api.current();
  }
  refreshItemRow();

  /* A restyle link. Read AFTER the game is loaded, because the token is stored
     per game code and there is no code before then. Stripped out of the URL
     straight away -- a token has no business sitting in the address bar where
     it gets bookmarked or pasted into a group chat. */
  loadHolderToken();
  if (params.has("t")) {
    const t = (params.get("t") || "").trim();
    cleanUrl();
    if (/^[a-f0-9]{32}$/.test(t)) saveHolderToken(t);
  }
  await loadHolder();

  if ($("restyleSave")) $("restyleSave").addEventListener("click", saveRestyle);
  if ($("restyleLink")) $("restyleLink").addEventListener("click", askForLink);

  setStep(1);
  render();
  await renderLedger();

  if (params.get("paid")) {
    toast(paidLine(), 8000);
    setStep(2);
  } else if (params.get("cancelled")) {
    toast("Payment cancelled. Your tickets are still held for a few more minutes.", 5000);
  }

  if (API_MODE === "demo" && DemoStore.game && myHolds().length) {
    setStep(3);
    toast("Picked up where you left off.", 3000);
  }

  startWatching();
  setInterval(() => { tickHolds(); tickBattle(); }, 1000);
}

/* --------------------------------------------------- watching for changes */
/* Other people are buying at the same time. A cheap pulse request every few
   seconds tells us whether anything moved; only then do we pull the full wall.
   Polling beats websockets here — shared hosting will not hold open sockets. */

let lastPulse = "";

async function pulse() {
  if (API_MODE !== "live" || drawing || document.hidden) return;
  try {
    const s = await Api.pulse();
    if (!s) return;
    const sig = `${s.status}:${s.paid}:${s.held}:${s.last}`;
    if (sig !== lastPulse) {
      lastPulse = sig;
      await refresh();
    }
  } catch (err) {
    /* a dropped poll is not worth interrupting anyone over */
  }
}

function startWatching() {
  if (API_MODE !== "live") return;
  setInterval(pulse, 8000);
  // a backstop full refresh, in case a pulse signature ever misses something
  setInterval(() => { if (!drawing && !document.hidden) refresh(); }, 120000);
  document.addEventListener("visibilitychange", () => { if (!document.hidden) pulse(); });
  window.addEventListener("focus", pulse);
}

$("startPicking").addEventListener("click", () => {
  const problem = identityReady();
  if (problem) {
    $("claimHint").textContent = problem;
    $("claimHint").classList.add("is-warn");
    $("holderName").focus();
    return;
  }
  $("claimHint").textContent = "";
  $("claimHint").classList.remove("is-warn");
  setStep(2);
  $("wall").scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block: "start" });
});

if ($("offWallReplay")) $("offWallReplay").addEventListener("click", () => playDraw(true));

$("payNow").addEventListener("click", payNow);
$("basketPay").addEventListener("click", payNow);
$("basketClear").addEventListener("click", releaseAll);
$("randomise").addEventListener("click", () => setSpec(randomSpec(game && game.pool)));

/* Also an operator control, and a destructive one: in live mode it buys every
   remaining sticker. It used to sit in the wall header where every buyer could
   see it, and is now emitted only for admin.php. */
if ($("fillDemo")) $("fillDemo").addEventListener("click", async () => {
  if (game.status !== "open") return toast("This game is already drawn. Start a new one from Run the wall.");
  for (const s of game.stubs) {
    if (s.status === "open") {
      const other = randomHex(16);
      await Api.hold(s.index, SAMPLE[randomInt(SAMPLE.length)], null, randomSpec(game.pool), other);
      await DemoStore.confirmPayment(other);
    }
  }
  game = await Api.current();
  render();
  checkFull();
});

/* ---- Operator controls -------------------------------------------------
   Everything from here to the end of this block binds to markup that exists
   only inside the admin drawer. On index.php none of it is in the document,
   so registering these listeners would throw on the first null and take the
   rest of the file — including boot() — down with it. The whole block is
   skipped rather than each line guarded. */
if (ADMIN_UI) {
  /* ---- the packing list ---- */

  /* Not loaded with the rest of the drawer, and not on a timer: it is the one
     view on this site that holds other people's postal addresses, so it only
     exists on screen when the operator has asked for it. */
  let lastShip = { packages: [], waiting: [], prizes: [] };

  /*
     on walls that have sold out, grouped by email + address, tickets written
     with their wall — "TW0001 #3, #8 · TW0002 #3, #9". Mark posted ticks every
     Checkout in the package at once. Walls still selling are listed below as
     "Waiting", and prizes have their own section: a prize is a separate box. */
  function shipCard(o, opts = {}) {
    const wins = (o.wins || []).map((w) =>
      `<p class="ship__win">🏆 Also won ${escapeHtml(w.code)} — ${escapeHtml(w.prize || w.title)}. The prize ships on its own; see Prizes below.</p>`).join("");
    const btn = opts.waiting ? "" : `
          <button type="button" class="ghost-btn ghost-btn--small" data-ship="${o.ids.join(",")}" data-done="${o.shipped ? 1 : 0}">
            ${o.shipped ? "Posted ✓ — undo" : "Mark posted"}
          </button>`;
    return `
      <div class="ship__row${o.shipped ? " is-done" : ""}">
        <div class="ship__head">
          <strong>${escapeHtml(o.name || "—")}</strong>
          <span>${o.count} sticker${o.count === 1 ? "" : "s"}</span>
        </div>
        <p class="ship__tix">${escapeHtml(o.tickets || "?")}</p>
        ${o.noAddress
          ? `<p class="ship__none">No address on file — this order was taken before Checkout asked for one.</p>`
          : `<pre class="ship__addr">${escapeHtml(o.address)}</pre>`}
        ${wins}
        ${o.partShipped ? `<p class="ship__none">Some of these were already ticked posted — check before sending again.</p>` : ""}
        <div class="ship__foot">
          <span>${escapeHtml(o.email || "")}${o.ids.length > 1 ? ` · ${o.ids.length} checkouts` : ""}</span>${btn}
        </div>
      </div>`;
  }

  function renderShip(r) {
    lastShip = { packages: r.packages || [], waiting: r.waiting || [], prizes: r.prizes || [] };
    const out = $("shipList");
    const todo = lastShip.packages.filter((o) => !o.shipped);
    $("shipCsv").hidden = !todo.some((o) => !o.noAddress);
    $("shipPrint").hidden = !todo.length;

    let html = "";
    if (!lastShip.packages.length && !lastShip.waiting.length) {
      html += `<p class="drawer__note">Nothing paid for yet.</p>`;
    } else {
      html += `<p class="drawer__note drawer__note--tight"><b>${todo.length}</b> envelope${todo.length === 1 ? "" : "s"} to post` +
              ` · ${todo.reduce((n, o) => n + o.count, 0)} stickers</p>`;
      html += lastShip.packages.map((o) => shipCard(o)).join("");
    }
    if (lastShip.waiting.length) {
      html += `<h4 class="ship__h">Waiting — wall still selling</h4>
        <p class="drawer__note drawer__note--tight">Stickers go out once a wall sells out. These join the list above when it does.</p>`;
      html += lastShip.waiting.map((o) => shipCard(o, { waiting: true })).join("");
    }
    if (lastShip.prizes.length) {
      html += `<h4 class="ship__h">Prizes</h4>`;
      html += lastShip.prizes.map((z) => `
        <div class="ship__row">
          <div class="ship__head"><strong>${escapeHtml(z.name || z.handle || "—")}</strong><span>${escapeHtml(z.code)} #${z.no}</span></div>
          <p class="ship__tix">${escapeHtml(z.prize || z.title)}</p>
          ${z.noAddress ? `<p class="ship__none">No address on file for the winning ticket — ask the winner.</p>`
                        : `<pre class="ship__addr">${escapeHtml(z.address)}</pre>`}
          <div class="ship__foot"><span>${escapeHtml(z.email || "")}</span></div>
        </div>`).join("");
    }
    out.innerHTML = html;

    out.querySelectorAll("[data-ship]").forEach((b) =>
      b.addEventListener("click", async () => {
        b.disabled = true;
        try {
          const ids = b.dataset.ship.split(",").map(Number);
          renderShip(await Api.markShipped(ids, b.dataset.done !== "1"));
        } catch (err) {
          toast(err.message);
          b.disabled = false;
        }
      })
    );
  }

  /* Label services take a spreadsheet upload, so the integration point is a
     CSV with a header row; columns are mapped at upload time.

     One row per ENVELOPE, unposted only: the export IS the job list, and an
     address you have already mailed reappearing in a bulk label run is how you
     pay twice for the same envelope. "Reference" says which tickets go in it,
     wall by wall, so a label matches its envelope. */
  const SHIP_WEIGHT_OZ = 1;   // a few stickers and a card in a flat envelope

  function shipCsv(packages) {
    const todo = packages.filter((o) => !o.shipped && !o.noAddress);
    if (!todo.length) return null;

    const cell = (v) => {
      const t = v == null ? "" : String(v);
      return /[",\n]/.test(t) ? '"' + t.replace(/"/g, '""') + '"' : t;
    };
    const head = ["Name", "Address Line 1", "Address Line 2", "City", "State", "Zip",
                  "Country", "Email", "Weight (oz)", "Stickers", "Reference"];
    const rows = todo.map((o) => [
      o.name, o.line1, o.line2, o.city, o.state, o.postal, o.country || "US", o.email,
      SHIP_WEIGHT_OZ, o.count, (o.tickets || "").replace(/ · /g, " | ")   // ASCII: spreadsheets mangle the dot
    ]);
    return [head, ...rows].map((r) => r.map(cell).join(",")).join("\r\n");
  }

  $("shipCsv").addEventListener("click", () => {
    const csv = shipCsv(lastShip.packages);
    if (!csv) return toast("Nothing left to post.");
    const stamp = new Date().toISOString().slice(0, 10);
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([csv], { type: "text/csv;charset=utf-8" }));
    a.download = `sticker-labels-${stamp}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 4000);
  });

  /* A packing sheet to print: one line per envelope, a box to tick. Opens in
     its own window so the drawer's styles and other people's data on the page
     stay out of it. */
  $("shipPrint").addEventListener("click", () => {
    const todo = lastShip.packages.filter((o) => !o.shipped);
    if (!todo.length) return toast("Nothing left to post.");
    const esc = escapeHtml;
    const rows = todo.map((o, i) => `
      <tr><td class="n">${i + 1}</td><td class="box">☐</td>
          <td><b>${esc(o.name || "—")}</b>${o.noAddress ? '<br><i>no address on file</i>' : '<br>' + esc(o.address).replace(/\n/g, "<br>").replace(/^[^<]*<br>/, "")}</td>
          <td class="c">${o.count}</td>
          <td>${esc(o.tickets)}${(o.wins || []).length ? '<br><b>+ won ' + o.wins.map((w) => esc(w.code)).join(", ") + ' (prize ships separately)</b>' : ''}</td></tr>`).join("");
    const w = window.open("", "_blank");
    if (!w) return toast("Allow pop-ups for this page to print.");
    w.document.write(`<!doctype html><meta charset="utf-8"><title>Sticker packing sheet</title>
      <style>body{font:12px/1.4 system-ui,sans-serif;margin:16px}h1{font-size:16px;margin:0 0 4px}p{margin:0 0 10px;color:#555}
      table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:5px 6px;vertical-align:top;text-align:left}
      th{background:#eee}.n,.c{text-align:center;width:2.5em}.box{font-size:16px;text-align:center;width:2em}
      @media print{@page{margin:12mm}}</style>
      <h1>Ticket Wall — sticker envelopes to post</h1>
      <p>${new Date().toLocaleString()} · ${todo.length} envelopes · ${todo.reduce((n, o) => n + o.count, 0)} stickers.
         One line per person: everything they're owed, from every wall that has sold out.</p>
      <table><thead><tr><th>#</th><th>✓</th><th>Name / address</th><th>Qty</th><th>Tickets (wall #number)</th></tr></thead>
      <tbody>${rows}</tbody></table>`);
    w.document.close();
    w.focus();
    w.print();
  });

  $("loadShip").addEventListener("click", async () => {
    const out = $("shipList");
    out.innerHTML = `<p class="drawer__note">Loading…</p>`;
    try {
      renderShip(await Api.toShip());
    } catch (err) {
      out.innerHTML = `<p class="drawer__note is-bad">${escapeHtml(err.message)}</p>`;
    }
  });

  /* ---- stranded holds ---- */

  function renderHolds(r) {
    const out = $("holdList");
    if (!r.holds.length) {
      out.innerHTML = `<p class="drawer__note">Nothing on hold right now.</p>`;
      return;
    }
    const left = (t) => {
      const sec = Math.max(0, t - r.now);
      return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, "0")} left`;
    };
    out.innerHTML = r.holds.map((h) => `
      <div class="ship__row">
        <div class="ship__head">
          <strong>${escapeHtml(h.name || "—")}</strong>
          <span>No. ${h.slots.join(", ")} · ${left(h.expires)}</span>
        </div>
        <div class="ship__foot">
          <span>${escapeHtml(h.email || "no email")}${h.tag === cartTag ? " · this browser" : ""}</span>
          ${h.checkout
            ? `<span>at checkout — wait it out</span>`
            : `<button type="button" class="ghost-btn ghost-btn--small" data-release="${h.tag}">Release ${h.slots.length}</button>`}
        </div>
      </div>`).join("");

    out.querySelectorAll("[data-release]").forEach((b) =>
      b.addEventListener("click", async () => {
        b.disabled = true;
        try {
          renderHolds(await Api.adminRelease(b.dataset.release));
          await refresh();
        } catch (err) {
          toast(err.message);
          b.disabled = false;
        }
      })
    );
  }

  $("loadHolds").addEventListener("click", async () => {
    const out = $("holdList");
    if (API_MODE === "demo") {
      out.innerHTML = `<p class="drawer__note">Live mode only.</p>`;
      return;
    }
    out.innerHTML = `<p class="drawer__note">Loading…</p>`;
    try {
      renderHolds(await Api.adminHolds());
    } catch (err) {
      out.innerHTML = `<p class="drawer__note is-bad">${escapeHtml(err.message)}</p>`;
    }
  });

  /* ---- pre-flight ---- */

  $("runCheck").addEventListener("click", async () => {
    const out = $("checkOut");
    out.innerHTML = `<div><span>Checking…</span><span></span></div>`;
    try {
      const r = await Api.selfCheck();
      out.innerHTML = r.checks.map((c) => `
        <div class="${c.ok ? "is-ok" : "is-bad"}">
          <span>${escapeHtml(c.name)}</span>
          <span>${c.ok ? "✓" : "✗"} ${escapeHtml(String(c.state))}</span>
        </div>
        ${c.ok ? "" : `<div class="kv__why"><span></span><span>${escapeHtml(c.note)}</span></div>`}
      `).join("");
      toast(r.allGood
        ? `All checks pass.`
        : "Something needs attention before this takes money.", 5000);
    } catch (err) {
      out.innerHTML = `<div class="is-bad"><span>Could not run</span><span>${escapeHtml(err.message)}</span></div>`;
    }
  });

  /* ---- the prize ---- */

  $("saveTitle").addEventListener("click", saveTitle);
  $("drawEarlyAt").addEventListener("input", () => { drawEarlyDirty = true; });
  $("saveDrawEarly").addEventListener("click", () => saveDrawEarly(false));
  $("clearDrawEarly").addEventListener("click", () => saveDrawEarly(true));
  $("savePrize").addEventListener("click", savePrize);
  $("prizeFile").addEventListener("change", (e) => takePrizePhoto(e.target.files));

  ["dragenter", "dragover"].forEach((ev) =>
    $("prizeDrop").addEventListener(ev, (e) => {
      e.preventDefault();
      $("prizeDrop").classList.add("is-over");
    })
  );
  ["dragleave", "drop"].forEach((ev) =>
    $("prizeDrop").addEventListener(ev, () => $("prizeDrop").classList.remove("is-over"))
  );
  $("prizeDrop").addEventListener("drop", (e) => {
    e.preventDefault();
    if (e.dataTransfer && e.dataTransfer.files) takePrizePhoto(e.dataTransfer.files);
  });

  /* ---- the prize clip ----
     Guarded, unlike its neighbours. These two elements arrived with the
     video feature, so a server running the new app.js against the old
     index.php has neither — and an unguarded addEventListener on null throws,
     which aborts the REST of this function. Everything wired after it,
     including the admin token prefill, then silently stops working and the
     drawer looks broken for reasons nothing on screen explains. Files get
     uploaded one at a time; the page should survive being half of a
     deployment. */
  const vFile = $("prizeVideoFile");
  const vDrop = $("prizeVideoDrop");
  if (vFile && vDrop) {
    vFile.addEventListener("change", (e) => takePrizeVideo(e.target.files));

    ["dragenter", "dragover"].forEach((ev) =>
      vDrop.addEventListener(ev, (e) => {
        e.preventDefault();
        vDrop.classList.add("is-over");
      })
    );
    ["dragleave", "drop"].forEach((ev) =>
      vDrop.addEventListener(ev, () => vDrop.classList.remove("is-over"))
    );
    vDrop.addEventListener("drop", (e) => {
      e.preventDefault();
      if (e.dataTransfer && e.dataTransfer.files) takePrizeVideo(e.dataTransfer.files);
    });
  }

  /* ---- sticker uploads ---- */

  $("stickerFile").addEventListener("change", (e) => takeStickers(e.target.files));

  /* The label is the file input's trigger already; these only add the drag-and-
     drop path onto the same element. dragover must be cancelled or the browser
     opens the image in a tab instead. */
  ["dragenter", "dragover"].forEach((ev) =>
    $("stickerDrop").addEventListener(ev, (e) => {
      e.preventDefault();
      if (!$("stickerFile").disabled) $("stickerDrop").classList.add("is-over");
    })
  );
  ["dragleave", "drop"].forEach((ev) =>
    $("stickerDrop").addEventListener(ev, () => $("stickerDrop").classList.remove("is-over"))
  );
  $("stickerDrop").addEventListener("drop", (e) => {
    e.preventDefault();
    if ($("stickerFile").disabled) return;
    if (e.dataTransfer && e.dataTransfer.files) takeStickers(e.dataTransfer.files);
  });

  $("adminToken").addEventListener("change", saveAdminToken);

  $("openAdmin").addEventListener("click", () => {
    if (game && game.pool && game.pool.items.length) poolDraft = new Set(game.pool.items);
    syncPoolPicker();
    renderStickerAdmin();
    renderPrizeAdmin();
    stickerSay("");
    prizeSay("");
    setOverlay($("drawer"), true);
    $("newTitle").focus();
  });
  $("closeAdmin").addEventListener("click", () => setOverlay($("drawer"), false, $("openAdmin")));
  $("drawer").addEventListener("click", (e) => {
    if (e.target === $("drawer")) setOverlay($("drawer"), false, $("openAdmin"));
  });

  $("createGame").addEventListener("click", async () => {
    const slots = Math.max(2, Math.min(120, parseInt($("newSlots").value, 10) || 24));
    const drawEarly = fromLocalInput($("newDrawEarly").value);
    if (Number.isNaN(drawEarly)) return toast("That draw-early date is not readable.");
    try {
      game = await Api.newGame({
        title: $("newTitle").value.trim() || "Untitled game",
        slots,
        price: parseFloat($("newPrice").value) || 0,
        prize: $("newPrize").value.trim() || "the artwork",
        items: [...poolDraft],
        draw_early: drawEarly
      });
    } catch (err) {
      return toast(err.message, 5000);     // e.g. a draw time too close; nothing was opened
    }
    $("newDrawEarly").value = "";
    drawing = false;
    if (game && game.code && API_MODE !== "demo") {      // go to the wall just opened
      GAME_CODE = game.code;
      history.replaceState({}, "", gameHref(GAME_CODE));
    }
    refreshItemRow();
    setOverlay($("drawer"), false, $("openAdmin"));
    setStep(1);
    render();
    toast(`${game.title} is open — ${slots} stickers at ${money(game.price)} each. Upload this run's designs next.`);
  });

  $("forceDraw").addEventListener("click", () => {
    // 'drawing' is a legitimate state to draw from — it is the hour of notice
    // between the last sale and the scheduled battle, and skipping that wait
    // is exactly what this button is for
    if (game.status !== "open" && game.status !== "drawing") return toast("This game is already drawn.");
    if (!paidStubs().length) return toast("Nobody has paid yet.");
    // unpaid tickets sit out of the draw
    game.stubs = paidStubs().map((s, i) => ({ ...s, index: i }));
    game.slotCount = game.stubs.length;
    setOverlay($("drawer"), false);
    render();
    runDraw();
  });

  $("resetDemo").addEventListener("click", async () => {
    DemoStore.clear();
    cartToken = randomHex(16);
    await tagCart();
    drawing = false;
    game = await seedDemoGame();
    refreshItemRow();
    setOverlay($("drawer"), false, $("openAdmin"));
    setStep(1);
    render();
    await renderLedger();
    toast("Demo data wiped. Fresh game on the wall.");
  });
}


/* The bounty claim address, assembled at the last possible moment.

   The raw HTML carries two base64 halves and no "@", so a harvester that
   fetches the page and runs a regex over the source finds nothing. The href
   is written on hover, focus or click — never on load — so a scraper that
   renders the DOM and reads anchors still finds "#" unless it also drives
   the pointer or the keyboard.

   Be clear-eyed about what this is: friction against bulk collection, not
   protection. A determined scraper executing JS and dispatching events gets
   the address. That is why $BOUNTY_EMAIL in index.php should be a disposable
   alias — the real defence is being able to delete it.

   Hover AND focus AND click, because click alone would break keyboard users,
   middle-click and "copy link address". Idempotent, so it can fire twice. */
function wireBountyMail() {
  const a = $("bountyMail");
  if (!a) return;
  const build = () => {
    if (a.dataset.built) return;
    const u = atob(a.dataset.u || ""), d = atob(a.dataset.d || "");
    if (!u || !d) return;
    a.href = "mailto:" + u + "@" + d +
             (a.dataset.s ? "?subject=" + encodeURIComponent(a.dataset.s) : "");
    a.dataset.built = "1";
  };
  ["pointerenter", "focus", "click", "touchstart"].forEach(
    (ev) => a.addEventListener(ev, build, { passive: true })
  );
}
wireBountyMail();
wireShowcase();

$("drawClose").addEventListener("click", () => setOverlay($("draw"), false, $("openAdmin")));

document.addEventListener("keydown", (e) => {
  if (e.key !== "Escape") return;
  if ($("drawer") && !$("drawer").hidden) setOverlay($("drawer"), false, $("openAdmin"));
  else if (!$("draw").hidden && !$("drawClose").hidden) setOverlay($("draw"), false);
});

boot();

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
