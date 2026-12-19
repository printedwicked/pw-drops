/* =============================================================================
 * squawk.js — the noise, and the bird.
 * =============================================================================
 *
 * Whoever clicks first is the chicken. They blinked, and they paid more than
 * they might have if they had held their nerve one tick longer. That is the
 * whole game, so the page says so out loud.
 *
 * Two different moments, and the second one is the better of the two:
 *
 *   mine: true    you claimed it. "YOU BLINKED FIRST."
 *   mine: false   you were watching and somebody ELSE claimed it. Everyone
 *                 still on the page finds out at the same instant, which is
 *                 the moment the whole mechanic exists for.
 *
 * AUTOPLAY. The claimer's sound always plays: it follows their own click, so
 * the browser's gesture requirement is satisfied. A watcher who has never
 * interacted with the tab may have the sound blocked, which is correct
 * behaviour and not worth fighting -- the visual still fires, and play()
 * rejecting is caught and dropped. Any click anywhere on the page arms it for
 * the rest of the session.
 *
 * Self-contained on purpose: markup, styles and behaviour all live here, so
 * wiring it into another app is one <script> tag and one call.
 */
(function (global) {
  "use strict";

  var SRC       = "squawk.mp3";
  var MUTE_KEY  = "pw.chicken.mute";
  var armed     = false;
  var el        = null;
  var audio     = null;

  /* localStorage throws in a few contexts and can come back empty in others,
     so it is a convenience here and never load-bearing. */
  function muted() {
    try { return localStorage.getItem(MUTE_KEY) === "1"; } catch (e) { return false; }
  }
  function setMuted(v) {
    try { localStorage.setItem(MUTE_KEY, v ? "1" : "0"); } catch (e) {}
    paintToggle();
  }

  /* An original hen, drawn for this page: comb, wattle, beak, three tail
     feathers, a wing shaded into the body, and legs that are STROKES inside a
     fill="none" group — the first version inherited the body fill and the feet
     came out as a blob in the middle of the bird. Reads at 150px and at 40px,
     which is the only test that matters for a thing that flashes for a second. */
  var CHICKEN = '<svg viewBox="0 0 120 110" aria-hidden="true">' +
    /* tail — three swept feathers, up and back */
    '<path d="M26 52C14 44 8 32 6 18c8 8 14 12 22 14z"/>' +
    '<path d="M24 60C12 54 4 44 0 32c10 6 18 8 26 8z"/>' +
    '<path d="M28 44c-6-10-8-20-6-30 6 8 12 13 16 16z"/>' +
    /* body */
    '<ellipse cx="54" cy="60" rx="33" ry="26"/>' +
    /* neck into head */
    '<path d="M70 44c2-12 8-20 18-22 8 0 13 6 13 14 0 8-6 14-14 14-7 0-13-2-17-6z"/>' +
    /* comb */
    '<path d="M80 22c0-6 5-8 7-4 1-5 7-6 8-1 2-4 7-3 7 2 0 4-3 6-7 6z"/>' +
    /* beak */
    '<path d="M100 33l17 4-17 5z"/>' +
    /* wattle */
    '<path d="M97 43c4 0 6 3 6 7 0 4-2 6-6 6-3 0-5-2-5-6 0-4 2-7 5-7z"/>' +
    /* wing, shaded into the body rather than outlined */
    '<path d="M44 54c10-6 22-4 28 4-6 10-18 14-28 10-4-5-4-10 0-14z" ' +
      'fill="#0b0b0e" opacity=".22"/>' +
    '<circle cx="91" cy="33" r="3" fill="#0b0b0e"/>' +
    /* legs and feet — strokes only, never filled */
    '<g fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round">' +
      '<path d="M46 85v13"/><path d="M46 98l-7 5"/><path d="M46 98l7 5"/><path d="M46 98v6"/>' +
      '<path d="M66 85v13"/><path d="M66 98l-7 5"/><path d="M66 98l7 5"/><path d="M66 98v6"/>' +
    '</g></svg>';

  var FEATHER = '<svg viewBox="0 0 24 40" aria-hidden="true">' +
    '<path d="M12 0C5 8 2 18 4 28c1 6 5 10 8 12 3-2 7-6 8-12 2-10-1-20-8-28z"/>' +
    '<path d="M12 3v36" stroke="rgba(0,0,0,.35)" stroke-width="1.2" fill="none"/>' +
    '</svg>';

  var CSS = [
    '.sq-wrap{position:fixed;inset:0;z-index:9999;pointer-events:none;display:none;',
      'align-items:center;justify-content:center;overflow:hidden}',
    '.sq-wrap.is-on{display:flex}',
    '.sq-flash{position:absolute;inset:0;background:radial-gradient(circle at 50% 45%,',
      'rgba(232,201,138,.22),transparent 60%);opacity:0;animation:sqFlash .5s ease-out}',
    '.sq-card{position:relative;text-align:center;transform:scale(.7);opacity:0;',
      'animation:sqPop .55s cubic-bezier(.2,1.5,.4,1) forwards}',
    '.sq-bird{width:150px;height:auto;color:#e8c98a;fill:currentColor;display:block;',
      'margin:0 auto 6px;filter:drop-shadow(0 6px 18px rgba(0,0,0,.6));',
      'animation:sqShake .42s ease-in-out 2}',
    
    '.sq-word{font-family:"Archivo Black","Cinzel",system-ui,sans-serif;',
      'font-size:clamp(28px,7vw,64px);line-height:1;letter-spacing:.02em;color:#f3ead7;',
      'text-shadow:0 4px 24px rgba(0,0,0,.8);margin:0}',
    '.sq-sub{font-family:"Space Grotesk",system-ui,sans-serif;font-size:clamp(13px,2.4vw,19px);',
      'color:#e8c98a;margin:10px 0 0;letter-spacing:.06em;text-transform:uppercase}',
    '.sq-feather{position:absolute;width:15px;height:25px;color:#d8cdb4;fill:currentColor;',
      'opacity:0;will-change:transform,opacity}',
    '.sq-mute{position:fixed;right:12px;bottom:12px;z-index:10000;pointer-events:auto;',
      'background:rgba(12,12,16,.82);color:#9d9689;border:1px solid #2a2a31;border-radius:999px;',
      'font:12px/1 "Space Grotesk",system-ui,sans-serif;letter-spacing:.06em;padding:8px 13px;',
      'cursor:pointer;text-transform:uppercase}',
    '.sq-mute:hover{color:#e8c98a;border-color:#4a4335}',
    '@keyframes sqFlash{0%{opacity:1}100%{opacity:0}}',
    '@keyframes sqPop{0%{transform:scale(.7);opacity:0}',
      '60%{transform:scale(1.04);opacity:1}100%{transform:scale(1);opacity:1}}',
    '@keyframes sqShake{0%,100%{transform:rotate(0)}25%{transform:rotate(-7deg)}',
      '75%{transform:rotate(7deg)}}',
    '@keyframes sqOut{to{opacity:0;transform:translateY(-18px) scale(.96)}}',
    /* Reduced motion keeps the message and drops the theatrics -- the words are
       the information, the feathers are the joke. */
    '@media (prefers-reduced-motion:reduce){',
      '.sq-card,.sq-bird,.sq-flash{animation:none!important;opacity:1;transform:none}',
      '.sq-feather{display:none}}'
  ].join("");

  function styles() {
    if (document.getElementById("sq-css")) return;
    var s = document.createElement("style");
    s.id = "sq-css"; s.textContent = CSS;
    document.head.appendChild(s);
  }

  function paintToggle() {
    var b = document.getElementById("sq-mute");
    if (b) b.textContent = muted() ? "Squawk: off" : "Squawk: on";
  }

  function toggle() {
    if (document.getElementById("sq-mute")) return;
    var b = document.createElement("button");
    b.id = "sq-mute"; b.className = "sq-mute"; b.type = "button";
    b.addEventListener("click", function () { setMuted(!muted()); });
    document.body.appendChild(b);
    paintToggle();
  }

  function play() {
    if (muted()) return;
    try {
      var a = audio ? audio.cloneNode() : new Audio(SRC);
      a.volume = 0.85;
      var p = a.play();
      /* A watcher with no gesture in this tab gets a rejected promise. That is
         the browser working as intended; swallow it rather than logging noise. */
      if (p && p.catch) p.catch(function () {});
    } catch (e) {}
  }

  function feathers(host, n) {
    if (matchMedia("(prefers-reduced-motion: reduce)").matches) return;
    for (var i = 0; i < n; i++) {
      var f = document.createElement("div");
      f.className = "sq-feather";
      f.innerHTML = FEATHER;
      var ang  = (Math.PI * 2 * i) / n + (Math.random() - 0.5) * 0.7;
      var dist = 140 + Math.random() * 220;
      var dx   = Math.cos(ang) * dist;
      var dy   = Math.sin(ang) * dist * 0.62 + 170;          // gravity wins
      f.style.left = "50%"; f.style.top = "45%";
      /* BEHIND the card, not on top of it. Appended after the card, all 16 of
         these sit stacked exactly where the bird is drawn, and any frame where
         they are not yet fully transparent puts a pale scribble across its
         chest — which is what the first render did. Inserting them first puts
         the card over the origin and the problem cannot occur at all. */
      host.insertBefore(f, host.firstChild);
      f.animate([
        { transform: "translate(-50%,-50%) rotate(0deg) scale(.5)",  opacity: 0 },
        { transform: "translate(" + (dx * 0.4 - 50) + "%," + (dy * 0.18 - 50) +
                     "%) rotate(" + (Math.random() * 220 - 110) + "deg) scale(1)",
          opacity: 1, offset: 0.25 },
        { transform: "translate(calc(-50% + " + dx + "px),calc(-50% + " + dy + "px)) rotate(" +
                     (Math.random() * 640 - 320) + "deg) scale(.95)", opacity: 0 }
      ], { duration: 1500 + Math.random() * 700, delay: Math.random() * 90,
           easing: "cubic-bezier(.2,.6,.5,1)", fill: "forwards" });
    }
  }

  function show(word, sub) {
    styles();
    if (el) el.remove();
    el = document.createElement("div");
    el.className = "sq-wrap is-on";
    el.setAttribute("role", "status");
    el.setAttribute("aria-live", "polite");
    el.innerHTML = '<div class="sq-flash"></div><div class="sq-card">' +
      '<div class="sq-bird">' + CHICKEN + '</div>' +
      '<p class="sq-word">' + word + '</p>' +
      '<p class="sq-sub">' + sub + '</p></div>';
    document.body.appendChild(el);
    feathers(el, 16);
    var card = el.querySelector(".sq-card");
    setTimeout(function () {
      if (!card) return;
      card.style.animation = "sqOut .5s ease-in forwards";
    }, 2100);
    setTimeout(function () { if (el) { el.remove(); el = null; } }, 2700);
  }

  var Squawk = {
    /* Called once at boot. Pre-fetches the audio and puts the mute pill up. */
    arm: function () {
      if (armed) return Squawk;
      armed = true;
      styles();
      try { audio = new Audio(SRC); audio.preload = "auto"; } catch (e) {}
      if (document.body) toggle();
      else document.addEventListener("DOMContentLoaded", toggle);
      return Squawk;
    },

    /* The moment. price is a formatted string; who is a display name. */
    blink: function (o) {
      o = o || {};
      play();
      if (o.mine) {
        show("YOU BLINKED", o.price ? "First click. It is yours at " + o.price : "First click. It is yours.");
      } else {
        show("SOMEBODY BLINKED",
             (o.who ? o.who : "Somebody") + " took it" + (o.price ? " at " + o.price : "") +
             " — you held on too long");
      }
    },

    /* Exposed so the drawer can check the sound without claiming anything. */
    test: function () { Squawk.blink({ mine: true, price: "$47.00" }); }
  };

  global.Squawk = Squawk;
})(window);
