/* Stick Auction — the room
 *
 * One canvas showing everyone registered to bid, standing on a floor, with the
 * high bidder up on the podium and the price over their head. Everything the
 * board knows arrives through setState(); it owns no truth of its own, only
 * where each figure currently IS versus where it should be.
 *
 * Depends on figures.js for drawFigure / INK and nothing else.
 *
 * ---------------------------------------------------------------------------
 * WHY A CANVAS AND NOT DOM
 *
 * The figures are already canvas drawings — figures.js is a pile of ctx calls.
 * Rendering each one to its own <canvas> in a flex row would work for the
 * standing-still case, but the whole point of the board is what happens
 * BETWEEN states: someone walks to the podium, someone else steps down. That
 * is one coordinate system with things moving through it, and splitting it
 * across N elements means reimplementing layout as animation. One canvas, one
 * set of coordinates.
 *
 * The cost is that the board is invisible to a screen reader, so index.php
 * carries a live-region list of the same information in text. The canvas is
 * aria-hidden. Do not let the two drift.
 * ---------------------------------------------------------------------------
 */

const BOARD_W = 1000;
const BOARD_H = 340;

const FLOOR      = 272;   // where feet land
const PODIUM_TOP = 226;   // top face of the podium — the leader's feet
const PODIUM_W   = 132;
const CENTRE     = BOARD_W / 2;

/* The scuffle in Ticket Wall runs at ten frames a second because the wobble is
   the point. The board keeps the same low frame rate for the same reason: it
   is the one thing that makes a stick figure read as drawn rather than
   rendered. Transitions are computed continuously and only SAMPLED at 12fps,
   so a figure crossing the floor still arrives on time — it just gets there in
   visible steps. */
const FPS   = 12;
const FRAME = 1000 / FPS;

const BRASS  = "#C9A24B";
const BRASSY = "#E8C874";
const BONE   = "#F2EDE1";
const MUTED  = "#A39C8C";
const MINT   = "#4FB894";
const ROSE   = "#C4485F";   /* --rose: the unpaid stamp, and nothing else here */

/* ---- the chicken ----------------------------------------------------------
   Only the Dutch auction has one. It is gated on engine === "drop" rather
   than on which page is loaded, because this file is shared with the auction
   and Ticket Wall and a chicken wandering through a live auction is not a
   surprise anybody wants.

   It roams the floor, stops in front of people's feet, and when the drop
   sells it hops onto the winner's head and stays there. Roaming squawks are
   drawn, not played: the sound belongs to the moment somebody wins, and a
   chicken that noises at you every four seconds is a chicken you mute. */
const HEN_BODY  = "#F2EDE1";
const HEN_SHADE = "#D9D2C2";
const HEN_COMB  = "#C4485F";
const HEN_BEAK  = "#E8A33C";
const HEN_LEG   = "#C98A2E";

const HEN_SPEED  = 2.2;      // board units per frame at 12fps
const HEN_PAUSE  = [700, 2400];
const HEN_HOP_MS = 900;

function easeOut(t) { return 1 - Math.pow(1 - t, 3); }
function lerp(a, b, t) { return a + (b - a) * t; }

/* A stable pseudo-random per figure, so the idle sway of a given bidder is the
   same from frame to frame and from one page load to the next. Math.random()
   here would make the whole room shimmer. */
function hashOf(n) {
  let h = 2166136261 ^ n;
  h = Math.imul(h ^ (h >>> 13), 16777619);
  return ((h >>> 0) % 1000) / 1000;
}

class Actor {
  constructor(data, x) {
    this.id = data.id;
    this.data = data;
    this.x = x;          // current
    this.y = FLOOR;
    this.tx = x;         // target
    this.ty = FLOOR;
    this.from = { x, y: FLOOR };
    this.t0 = 0;         // when the current move started
    this.dur = 0;
    this.seed = hashOf(data.id);
    this.bubble = null;  // { text, until }
    this.paddle = 0;     // ms remaining of a raised arm
    this.slump = 0;      // 0..1, how beaten they look
  }
  moveTo(x, y, now, dur = 700) {
    if (Math.abs(x - this.tx) < 0.5 && Math.abs(y - this.ty) < 0.5) return;
    this.from = { x: this.x, y: this.y };
    this.tx = x; this.ty = y; this.t0 = now; this.dur = dur;
  }
  step(now) {
    if (this.dur > 0) {
      const t = Math.min(1, (now - this.t0) / this.dur);
      const e = easeOut(t);
      this.x = lerp(this.from.x, this.tx, e);
      this.y = lerp(this.from.y, this.ty, e);
      // A small hop over the last third of a climb onto the podium.
      if (this.ty < FLOOR && t > 0.4 && t < 1) this.y -= Math.sin((t - 0.4) / 0.6 * Math.PI) * 14;
      if (t >= 1) this.dur = 0;
    }
    return this;
  }
  get moving() { return this.dur > 0; }
}

const Board = (() => {
  let canvas = null, ctx = null, dpr = 1;
  /* The factor resize() worked out, kept so the render loop can re-apply the
     SAME one. It used to re-apply `dpr`, which is not the same number and is
     what put a stale copy of the room on the right of the board. */
  let viewScale = 1;
  let actors = new Map();
  let state = { bidders: [], leaderId: null, priceCents: 0, status: "live", meId: null,
                engine: "proxy", awaitingPay: false,
                noCardText: null };   // [line1, line2] over a cardless figure; null = "CAN'T BID" / "NO CARD"
  let raf = null, lastFrame = 0;
  let shake = 0;                  // px, decays — the hammer
  let stamp = null;               // { text, tone, t0 }
  let confetti = [];
  let reduced = false;
  let hen = null;                 // see stepHen(); null on every engine but "drop"

  /* -------------------------------------------------------------- layout */

  /**
   * Where everyone stands.
   *
   * The leader is on the podium. Everyone else is spread along the floor,
   * alternating outward from the centre so the room stays balanced as it
   * fills and so a new arrival does not shove the whole line sideways.
   *
   * Past about a dozen the row would run off the canvas, so the scale and the
   * spacing both shrink together — shrinking spacing alone makes them overlap,
   * shrinking scale alone leaves a gap in the middle.
   */
  function layout() {
    const others = state.bidders.filter((b) => b.id !== state.leaderId);
    const n = others.length;
    const scale = n <= 8 ? 1 : Math.max(0.62, 8 / n);
    const gap   = Math.min(110, (BOARD_W - PODIUM_W - 90) / Math.max(1, n)) * (n <= 8 ? 1 : 1);
    const out   = new Map();

    others.forEach((b, i) => {
      // 0 → just left of the podium, 1 → just right, 2 → further left, …
      const side = i % 2 === 0 ? -1 : 1;
      const rank = Math.floor(i / 2) + 1;
      let x = CENTRE + side * (PODIUM_W / 2 + 34 + (rank - 1) * gap);
      x = Math.max(46, Math.min(BOARD_W - 46, x));
      out.set(b.id, { x, y: FLOOR, scale: 1.85 * scale });
    });

    if (state.leaderId != null) {
      out.set(state.leaderId, { x: CENTRE, y: PODIUM_TOP, scale: 2.05 });
    }
    return out;
  }

  function sync(now) {
    const want = layout();
    const seen = new Set();

    state.bidders.forEach((b) => {
      seen.add(b.id);
      const pos = want.get(b.id) || { x: CENTRE, y: FLOOR, scale: 1.85 };
      let a = actors.get(b.id);
      if (!a) {
        // New arrivals walk in from the near edge rather than appearing.
        a = new Actor(b, pos.x < CENTRE ? -40 : BOARD_W + 40);
        actors.set(b.id, a);
      }
      a.data = b;
      a.scale = pos.scale;
      a.moveTo(pos.x, pos.y, now, a.x < -20 || a.x > BOARD_W + 20 ? 900 : 650);
    });

    // Somebody who is no longer in the list has left the building.
    [...actors.keys()].forEach((id) => { if (!seen.has(id)) actors.delete(id); });
  }

  /* --------------------------------------------------------------- paint */

  function paintFloor() {
    /* Cleared in DEVICE space over the whole backing store, not in board units
       over BOARD_W x BOARD_H. Those are the same region only while the
       transform is exactly right, and the bug above is proof that is not a
       safe thing to assume: one wrong factor and the uncleared remainder keeps
       a copy of the previous frame forever. This costs nothing and cannot be
       got wrong. */
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.restore();

    // A pool of light over the podium, so the eye goes there first.
    const g = ctx.createRadialGradient(CENTRE, PODIUM_TOP - 40, 10, CENTRE, PODIUM_TOP + 40, 420);
    g.addColorStop(0, "rgba(201,162,75,.15)");
    g.addColorStop(1, "rgba(201,162,75,0)");
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, BOARD_W, BOARD_H);

    // The floor line, and a fade to either side so the room has no walls.
    const line = ctx.createLinearGradient(0, 0, BOARD_W, 0);
    line.addColorStop(0, "rgba(242,237,225,0)");
    line.addColorStop(0.12, "rgba(242,237,225,.22)");
    line.addColorStop(0.88, "rgba(242,237,225,.22)");
    line.addColorStop(1, "rgba(242,237,225,0)");
    ctx.fillStyle = line;
    ctx.fillRect(0, FLOOR + 1, BOARD_W, 1);
  }

  function paintPodium() {
    const x = CENTRE - PODIUM_W / 2;
    const h = FLOOR - PODIUM_TOP;
    ctx.fillStyle = "#0c0c0d";
    ctx.fillRect(x, PODIUM_TOP, PODIUM_W, h);
    ctx.strokeStyle = "rgba(201,162,75,.55)";
    ctx.lineWidth = 1;
    ctx.strokeRect(x + 0.5, PODIUM_TOP + 0.5, PODIUM_W - 1, h - 1);
    // A brass lip, which is most of what makes it read as a plinth rather
    // than as a box someone left there.
    ctx.fillStyle = "rgba(201,162,75,.5)";
    ctx.fillRect(x - 6, PODIUM_TOP - 4, PODIUM_W + 12, 4);
  }

  function nameplate(a, text, tone) {
    const y = a.y + 15;
    ctx.font = "700 11px 'Space Mono', ui-monospace, monospace";
    ctx.textAlign = "center";
    const w = Math.max(46, ctx.measureText(text).width + 16);
    ctx.fillStyle = "rgba(5,5,5,.86)";
    ctx.fillRect(a.x - w / 2, y, w, 17);
    ctx.strokeStyle = tone === "lead" ? BRASS : "rgba(242,237,225,.18)";
    ctx.lineWidth = 1;
    ctx.strokeRect(a.x - w / 2 + 0.5, y + 0.5, w - 1, 16);
    ctx.fillStyle = tone === "lead" ? BRASSY : tone === "me" ? BONE : MUTED;
    ctx.fillText(text, a.x, y + 12);
  }

  function paintActor(a, now, isLeader) {
    const t = now / 1000;
    const sway = Math.sin(t * 1.2 + a.seed * 9) * 0.07;
    const bob  = Math.sin(t * 1.9 + a.seed * 5) * 1.1;

    let armR = -0.55 + sway;
    let armL = 0.5 - sway;
    if (a.paddle > 0) armR = -2.35;                 // paddle up
    if (a.moving)     { armR = -0.2; armL = 0.9; }  // walking

    ctx.save();
    ctx.translate(a.x, a.y + (a.moving ? 0 : bob));
    ctx.scale(a.scale, a.scale);
    ctx.lineCap = "round";
    ctx.lineJoin = "round";
    drawFigure(ctx, a.data.spec, {
      armL, armR,
      legL: a.moving ? 0.42 : 0.15 + sway * 0.3,
      legR: a.moving ? -0.42 : -0.15 - sway * 0.3,
      lean: a.slump * 0.22,
      facing: a.tx < CENTRE - 4 ? 1 : a.tx > CENTRE + 4 ? -1 : 1,
    });
    ctx.restore();

    // A bidder who has not finished putting a card on file is standing there
    // but cannot bid, and the board should not pretend otherwise.
    //
    // cardless figures stood in the room, and a bare "NO CARD" read as a
    // status, not as "this person cannot bid". Two short lines rather than
    // one long one, so neighbouring figures' markers never run together.
    //
    // Only an explicit `ready: false` draws it. An app that does not pass
    // `ready` at all says nothing about cards, and used to get "NO CARD"
    // over every figure in the room.
    if (a.data.ready === false) {
      const top = a.y - 96 * (a.scale / 1.85);
      const [l1, l2] = state.noCardText || ["CAN'T BID", "NO CARD"];
      ctx.globalAlpha = 0.8;
      ctx.font = "700 9px 'Space Mono', ui-monospace, monospace";
      ctx.textAlign = "center";
      ctx.fillStyle = MUTED;
      ctx.fillText(l1, a.x, top - 10);
      ctx.fillText(l2, a.x, top);
      ctx.globalAlpha = 1;
    }

    const tone = isLeader ? "lead" : a.id === state.meId ? "me" : "";
    nameplate(a, a.data.name.toUpperCase().slice(0, 14), tone);

    if (a.bubble && now < a.bubble.until) bubble(a, a.bubble.text);
  }

  function bubble(a, text) {
    const y = a.y - 104 * (a.scale / 1.9);
    ctx.font = "700 15px 'Space Mono', ui-monospace, monospace";
    ctx.textAlign = "center";
    const w = ctx.measureText(text).width + 20;
    ctx.fillStyle = BRASSY;
    ctx.fillRect(a.x - w / 2, y - 20, w, 22);
    ctx.beginPath();
    ctx.moveTo(a.x - 5, y + 2);
    ctx.lineTo(a.x + 5, y + 2);
    ctx.lineTo(a.x, y + 10);
    ctx.closePath();
    ctx.fill();
    ctx.fillStyle = "#12100B";
    ctx.fillText(text, a.x, y - 4);
  }

  function paintPrice() {
    if (state.leaderId == null) return;
    const a = actors.get(state.leaderId);
    if (!a) return;
    // The closing stamp is drawn large and centred, and the leader stands
    // centre-stage on the podium — so "$8 / TOOK IT" ends up underneath
    // "SOLD", and both become unreadable. The stamp already says how it
    // finished, and the exact price is in the meter immediately above this
    // canvas, so the label yields to it rather than fighting for the pixels.
    if (stamp) return;
    ctx.textAlign = "center";
    ctx.fillStyle = BRASSY;
    ctx.font = "800 38px 'Big Shoulders Display', 'Arial Narrow', sans-serif";
    ctx.fillText(state.priceText || "", a.x, a.y - 118);
    ctx.fillStyle = BRASS;
    ctx.font = "700 10px 'Space Mono', ui-monospace, monospace";
    ctx.fillText(state.status === "live" ? "LEADING"
               : state.awaitingPay ? "OWES IT" : "TOOK IT", a.x, a.y - 104);
  }

  function paintEmpty() {
    if (state.bidders.length) return;
    ctx.textAlign = "center";
    ctx.fillStyle = MUTED;
    ctx.font = "700 13px 'Space Mono', ui-monospace, monospace";
    ctx.fillText("NOBODY IN THE ROOM YET", CENTRE, FLOOR - 26);
    ctx.font = "400 12px 'Space Grotesk', sans-serif";
    ctx.fillText("Build a bidder below and the floor fills up.", CENTRE, FLOOR - 8);
  }

  function paintStamp(now) {
    if (!stamp) return;
    const t = Math.min(1, (now - stamp.t0) / 420);
    const e = easeOut(t);
    ctx.save();
    ctx.translate(CENTRE, 96);
    ctx.rotate((-0.22 + (1 - e) * 0.5));
    ctx.scale(lerp(2.4, 1, e), lerp(2.4, 1, e));
    ctx.globalAlpha = e;
    ctx.textAlign = "center";
    ctx.lineWidth = 3;
    const ink = stamp.tone === "sold" ? MINT : stamp.tone === "unpaid" ? ROSE : MUTED;
    ctx.strokeStyle = ink;
    ctx.font = "800 58px 'Big Shoulders Display', 'Arial Narrow', sans-serif";
    ctx.strokeText(stamp.text, 0, 20);
    ctx.fillStyle = stamp.tone === "sold"   ? "rgba(79,184,148,.16)"
                  : stamp.tone === "unpaid" ? "rgba(196,72,95,.16)"
                  : "rgba(163,156,140,.12)";
    ctx.fillText(stamp.text, 0, 20);
    ctx.restore();
  }

  /* The gavel. Not a separate drawing — it is the hammer out of figures.js,
     scaled up, which keeps one hammer in the codebase. */
  function paintGavel(now) {
    if (!stamp || stamp.tone !== "sold") return;
    const t = (now - stamp.t0) / 380;
    if (t > 1.4) return;
    const swing = t < 1 ? -1.5 + easeOut(t) * 1.6 : 0.1;
    ctx.save();
    ctx.translate(CENTRE + 150, 66);
    ctx.rotate(swing);
    ctx.scale(3.4, 3.4);
    drawItem(ctx, "hammer");
    ctx.restore();
  }

  function paintConfetti(now) {
    if (!confetti.length) return;
    confetti = confetti.filter((c) => c.y < BOARD_H + 20);
    confetti.forEach((c) => {
      c.y += c.vy; c.x += c.vx; c.r += c.vr;
      ctx.save();
      ctx.translate(c.x, c.y);
      ctx.rotate(c.r);
      ctx.fillStyle = c.hex;
      ctx.fillRect(-3, -1.5, 6, 3);
      ctx.restore();
    });
  }

  /* ---------------------------------------------------------------- loop */


  /* --------------------------------------------------------------- the hen */

  /* Drawn in her own units: feet at y=0, about 18 tall, facing +x. The caller
     flips her with a negative x scale, which is why nothing in here knows
     about direction. */
  function paintHen(ctx, h, now) {
    const walking = h.mode === "walk";
    const swing   = walking ? Math.sin(now / 95) : 0;
    const bob     = walking ? Math.abs(Math.sin(now / 95)) * 0.8
                            : Math.sin(now / 520) * 0.45;
    const squawk  = h.squawkUntil > now;
    /* A squawking hen throws her head back. A pausing one pecks at the floor
       on a slow cycle -- it is the pecking that makes her read as alive rather
       than as a sprite someone forgot to move. */
    const peck  = (!walking && !squawk) ? Math.max(0, Math.sin(now / 700)) * 3.2 : 0;
    const lift  = squawk ? -2.2 : 0;
    const body  = -8 - bob;

    ctx.lineJoin = "round";
    ctx.lineCap  = "round";

    // legs first, so the body sits over them
    ctx.strokeStyle = HEN_LEG;
    ctx.lineWidth = 1.1;
    [[-1.5, swing], [1.5, -swing]].forEach(([lx, sw]) => {
      const fx = lx + sw * 1.7;
      ctx.beginPath(); ctx.moveTo(lx, body + 4.2); ctx.lineTo(fx, 0); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(fx - 1.3, 0); ctx.lineTo(fx + 1.7, 0); ctx.stroke();
    });

    /* Tail: three overlapping feathers, not one shape. A single arrowhead
       polygon read as a fin -- the give-away that it is plumage is that the
       edges cross each other. */
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    [[-9.8, -6.2], [-10.4, -3.0], [-9.4, -0.2]].forEach(([tx, ty], i) => {
      ctx.fillStyle = i === 1 ? HEN_BODY : HEN_SHADE;
      ctx.beginPath();
      ctx.moveTo(-4.6, body - 0.6);
      ctx.quadraticCurveTo(-7.8, body + ty * 0.55, tx, body + ty);
      ctx.quadraticCurveTo(-7.4, body + ty * 0.2 + 1.5, -4.4, body + 1.4);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
    });

    const hx = 4.6 + peck * 0.5;
    const hy = body - 6.4 + peck + lift;

    /* NECK FIRST, then the body over it. Drawn after the body, its outline
       crossed the chest and read as a collar or a sling -- the ink line has
       to die under the body, not on top of it. */
    ctx.strokeStyle = INK;
    ctx.lineWidth = 3.4;
    ctx.beginPath(); ctx.moveTo(1.4, body - 1.0); ctx.lineTo(hx - 0.6, hy + 1.4); ctx.stroke();
    ctx.strokeStyle = HEN_BODY;
    ctx.lineWidth = 2.0;
    ctx.beginPath(); ctx.moveTo(1.4, body - 1.0); ctx.lineTo(hx - 0.6, hy + 1.4); ctx.stroke();

    // body
    ctx.fillStyle = HEN_BODY;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1;
    ctx.beginPath(); ctx.ellipse(0, body, 6.2, 4.9, -0.1, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();

    // wing
    ctx.fillStyle = HEN_SHADE;
    ctx.beginPath(); ctx.ellipse(-0.8, body + 0.2, 3.1, 2.1, -0.22, 0, Math.PI * 2);
    ctx.fill();

    // head
    ctx.fillStyle = HEN_BODY;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(hx, hy, 2.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke();

    // comb: three bumps, which is the whole difference between a hen and a duck
    ctx.fillStyle = HEN_COMB;
    [[-1.1, -2.6], [0.2, -3.2], [1.4, -2.5]].forEach(([cx, cy]) => {
      ctx.beginPath(); ctx.arc(hx + cx, hy + cy, 1.0, 0, Math.PI * 2); ctx.fill();
    });
    // wattle
    ctx.beginPath(); ctx.ellipse(hx + 1.5, hy + 2.3, 0.8, 1.2, 0, 0, Math.PI * 2); ctx.fill();

    // beak -- open while squawking
    ctx.fillStyle = HEN_BEAK;
    if (squawk) {
      ctx.beginPath(); ctx.moveTo(hx + 1.9, hy - 0.5); ctx.lineTo(hx + 6.0, hy - 2.2);
      ctx.lineTo(hx + 2.2, hy + 0.2); ctx.closePath(); ctx.fill();
      ctx.beginPath(); ctx.moveTo(hx + 2.0, hy + 0.6); ctx.lineTo(hx + 5.6, hy + 2.0);
      ctx.lineTo(hx + 2.2, hy + 1.1); ctx.closePath(); ctx.fill();
    } else {
      ctx.beginPath(); ctx.moveTo(hx + 2.0, hy - 0.6); ctx.lineTo(hx + 5.2, hy + 0.2);
      ctx.lineTo(hx + 2.0, hy + 1.2); ctx.closePath(); ctx.fill();
    }

    // eye
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(hx + 0.6, hy - 0.5, 0.52, 0, Math.PI * 2); ctx.fill();

    // the noise itself: three arcs off the beak
    if (squawk) {
      ctx.strokeStyle = BRASSY;
      ctx.lineWidth = 0.8;
      [3.2, 5.0, 6.8].forEach((r, i) => {
        ctx.globalAlpha = 0.85 - i * 0.22;
        ctx.beginPath();
        ctx.arc(hx + 6.2, hy - 0.6, r, -0.75, 0.75);
        ctx.stroke();
      });
      ctx.globalAlpha = 1;
    }
  }

  /* Where she goes next. Four modes and nothing else: walk to a spot, stand
     there a moment, hop onto the winner, stay put. */
  function stepHen(now) {
    if (state.engine !== "drop") { hen = null; return; }
    /* An empty room is not a reason to take the chicken away. She is the one
       thing on the page before a drop opens and before anybody joins, and a
       floor with a chicken on it reads as a place that is about to be used
       -- an empty floor reads as broken. So she roams whoever is there,
       including nobody. */
    const crowd = [...actors.values()];

    const sold   = state.status !== "live" && state.leaderId != null;
    const winner = sold ? actors.get(state.leaderId) : null;

    if (!hen) {
      hen = { x: -30, y: FLOOR, dir: 1, scale: 1.25, mode: "walk",
              target: CENTRE, until: 0, squawkUntil: 0, hop: null };
      /* Reduced motion gets a hen that is simply already there. She is part of
         the joke, not part of the movement, so she should not be the thing
         that makes somebody leave the page. */
      if (reduced) { hen.mode = "pause"; hen.until = Infinity; hen.x = CENTRE - 120; }
    }

    // Once the drop is sold she has somewhere to be.
    if (winner && hen.mode !== "hop" && hen.mode !== "perch") {
      const headY = winner.y - 37 * winner.scale;
      if (reduced) {
        hen.mode = "perch"; hen.x = winner.x; hen.y = headY;
      } else {
        /* Only the START point is captured. The winner is at that moment still
           standing wherever they were on the floor and is only just beginning
           their 650ms walk to the podium -- so a captured DESTINATION sends her
           to where they used to be, and perch then snaps her to the podium the
           instant the hop ends. That is the "soars right, then jumps to the
           middle" bug. The target is read live, every frame, below. */
        hen.mode = "hop";
        hen.hop = { t0: now, x0: hen.x, y0: hen.y, x1: winner.x, y1: headY };
        hen.dir = winner.x >= hen.x ? 1 : -1;
        hen.squawkUntil = now + 1400;
      }
    }

    if (hen.mode === "hop") {
      const k = Math.min(1, (now - hen.hop.t0) / HEN_HOP_MS);
      /* The destination is wherever the winner is RIGHT NOW, not where they
         were when she jumped. They are walking to the podium underneath her,
         so she follows them there and lands on a head that has already
         arrived -- no correction at the end, because there is nothing left to
         correct. If they vanish mid-hop, the captured point is the fallback. */
      const tx = winner ? winner.x : hen.hop.x1;
      const ty = winner ? winner.y - 37 * winner.scale : hen.hop.y1;
      hen.hop.x1 = tx; hen.hop.y1 = ty;
      // smoothstep, not linear: a jump that starts and lands gently
      const e = k * k * (3 - 2 * k);
      hen.x = lerp(hen.hop.x0, tx, e);
      // a real arc over the top, not a slide along the diagonal
      hen.y = lerp(hen.hop.y0, ty, e) - Math.sin(k * Math.PI) * 54;
      hen.dir = tx >= hen.hop.x0 ? 1 : -1;
      if (k >= 1) { hen.mode = "perch"; hen.x = tx; hen.y = ty; }
      return;
    }

    if (hen.mode === "perch") {
      /* Follow the head. The winner is on the podium and does not move, but
         a resize or a late-arriving room can shift them, and a chicken
         hovering beside somebody's ear is worse than no chicken. */
      if (winner) { hen.x = winner.x; hen.y = winner.y - 37 * winner.scale; }
      return;
    }

    if (hen.mode === "pause") {
      if (now < hen.until) return;
      // Somebody's feet, or -- one time in five, and always in an empty room
      // -- just a spot on the floor.
      const pick = crowd.length ? crowd[Math.floor(Math.random() * crowd.length)] : null;
      const toFeet = pick && Math.random() > 0.2;
      hen.target = toFeet ? pick.x + (Math.random() < 0.5 ? -17 : 17)
                          : 60 + Math.random() * (BOARD_W - 120);
      hen.target = Math.max(28, Math.min(BOARD_W - 28, hen.target));
      hen.mode = "walk";
      return;
    }

    // walking
    const d = hen.target - hen.x;
    if (Math.abs(d) <= HEN_SPEED) {
      hen.x = hen.target;
      hen.mode = "pause";
      hen.until = now + HEN_PAUSE[0] + Math.random() * (HEN_PAUSE[1] - HEN_PAUSE[0]);
      if (Math.random() < 0.45) hen.squawkUntil = now + 900;
      return;
    }
    hen.dir = d > 0 ? 1 : -1;
    hen.x += hen.dir * HEN_SPEED;
  }

  function frame(now) {
    raf = requestAnimationFrame(frame);
    if (now - lastFrame < FRAME) return;      // quantise to 12fps
    lastFrame = now;

    const dt = FRAME;
    /* viewScale, NOT dpr.
       resize() derives one factor from BOTH the CSS stretch and the device
       ratio -- its own comment says "setTransform absorbs the whole factor" --
       and then this line threw that away every frame and re-applied the device
       ratio on its own. Two things followed, and both were visible:
         - the 1000-unit room was drawn into the left dpr/scale of the buffer
           and then stretched by CSS, so the whole board was soft;
         - paintFloor() clears 0..BOARD_W in the CURRENT transform, so it
           cleared only that same left portion. Anything ever painted to the
           right of it was never cleared again and sat there, a ghost copy of
           the room, until the canvas was resized or the page reloaded.
       Measured on a 1790px column: backing store 1790 wide, ink stopping dead
       at column 972. */
    ctx.setTransform(viewScale, 0, 0, viewScale, 0, 0);
    if (shake > 0.3) {
      ctx.translate((Math.random() - 0.5) * shake, (Math.random() - 0.5) * shake);
      shake *= 0.82;
    }

    paintFloor();
    paintPodium();

    // Back to front: whoever is furthest from the centre is drawn first, so a
    // figure nearer the podium overlaps them rather than the other way round.
    const list = [...actors.values()].sort((p, q) => Math.abs(q.x - CENTRE) - Math.abs(p.x - CENTRE));
    list.forEach((a) => {
      a.step(now);
      if (a.paddle > 0) a.paddle -= dt;
      const isLeader = a.id === state.leaderId;
      a.slump = isLeader ? Math.max(0, a.slump - 0.12) : Math.min(1, a.slump + (a.wasLeader ? 0.12 : 0));
      paintActor(a, now, isLeader);
    });

    /* After the figures so she is never behind a leg, before the price and
       the stamp so she never covers the number or the result. */
    stepHen(now);
    if (hen) {
      ctx.save();
      ctx.translate(hen.x, hen.y);
      ctx.scale(hen.dir * hen.scale, hen.scale);
      paintHen(ctx, hen, now);
      ctx.restore();
    }

    paintPrice();
    paintEmpty();
    paintGavel(now);
    paintConfetti(now);
    paintStamp(now);
  }

  /* ------------------------------------------------------------- public */

  return {
    mount(el) {
      canvas = el;
      ctx = canvas.getContext("2d");
      reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
      this.resize();
      window.addEventListener("resize", () => this.resize());
      // The first resize() can run before the stylesheet has laid the stage
      // out, when getBoundingClientRect() is still 0 and the fallback to
      // BOARD_W kicks in — which is the blurry case all over again. A
      // ResizeObserver catches that first real layout, and any later change
      // to the column that never fires a window resize.
      if (typeof ResizeObserver !== "undefined") {
        new ResizeObserver(() => this.resize()).observe(canvas);
      }
      if (!raf) raf = requestAnimationFrame(frame);
    },

    /* Every draw call in this file works in a fixed 1000×340 coordinate space.
       This is the one place that space is mapped onto real pixels.
       
       It used to set the backing store to BOARD_W * dpr, which silently
       assumed the canvas was DISPLAYED at 1000 CSS px. It is not: the
       stylesheet gives it `width:100%`, so on a wide column — 87.5rem against
       a 24px root is about 2100px — a 1000px image was being stretched across
       twice its width and everything looked soft. The dpr correction was right
       and was being applied to the wrong number.
       
       So measure what the element actually is, and derive one scale from
       BOTH the CSS stretch and the device ratio. Drawing code is untouched:
       setTransform absorbs the whole factor. Capped at 3 so a 4K panel at
       dpr 2 does not allocate a buffer nobody can see the benefit of. */
    resize() {
      if (!canvas) return;
      const cssW = canvas.getBoundingClientRect().width || BOARD_W;
      dpr = Math.min(2, window.devicePixelRatio || 1);
      const scale = Math.min(3, (cssW / BOARD_W) * dpr);
      const w = Math.round(BOARD_W * scale);
      const h = Math.round(BOARD_H * scale);
      // Assigning width/height clears the canvas and resets its transform, so
      // skip the write when nothing changed — otherwise every resize event
      // blanks a frame mid-animation.
      if (canvas.width !== w || canvas.height !== h) {
        canvas.width = w;
        canvas.height = h;
      }
      viewScale = scale;
      ctx.setTransform(scale, 0, 0, scale, 0, 0);
    },

    setState(next) {
      const wasLeader = state.leaderId;
      state = { ...state, ...next };
      const now = performance.now();
      if (wasLeader != null && wasLeader !== state.leaderId) {
        const a = actors.get(wasLeader);
        if (a) { a.wasLeader = true; a.slump = 0.15; }
      }
      const nowLead = actors.get(state.leaderId);
      if (nowLead) nowLead.wasLeader = false;
      sync(now);
    },

    /** Somebody bid: raise their paddle and float the number over their head. */
    flashBid(bidderId, text) {
      const a = actors.get(bidderId);
      if (!a) return;
      a.paddle = reduced ? 0 : 900;
      a.bubble = { text, until: performance.now() + 1900 };
    },

    /**
     * The hammer. Three outcomes:
     *   "sold"   — hammer fell AND the card went through. Gavel, confetti.
     *   "unpaid" — hammer fell, the charge did not. No celebration: the lot
     *              is not done, and a green SOLD stamp over a lot nobody has
     *              paid for is the single most misleading thing this canvas
     *              could draw.
     *   "passed" — no bids, or under the reserve. Nobody owes anything.
     * Called with a boolean by older code; true still means "sold".
     */
    hammer(outcome) {
      const o = outcome === true ? "sold" : outcome === false ? "passed" : outcome;
      const text = o === "sold" ? "SOLD" : o === "unpaid" ? "UNPAID" : "PASSED";
      stamp = { text, tone: o, t0: performance.now() };
      if (o !== "sold" || reduced) return;
      shake = 14;
      const a = actors.get(state.leaderId);
      const x = a ? a.x : CENTRE;
      for (let i = 0; i < 90; i++) {
        confetti.push({
          x: x + (Math.random() - 0.5) * 220,
          y: -20 - Math.random() * 160,
          vx: (Math.random() - 0.5) * 2.4,
          vy: 2 + Math.random() * 4,
          vr: (Math.random() - 0.5) * 0.4,
          r: Math.random() * 6,
          hex: [BRASS, BRASSY, BONE, MINT][Math.floor(Math.random() * 4)],
        });
      }
    },

    /** Wipe the stamp and confetti when a new lot opens under the same page. */
    reset() {
      stamp = null;
      confetti = [];
      shake = 0;
      hen = null;
      actors.clear();
    },
  };
})();
