/* global pwEsc */ // from drops/shared/escape.js, loaded first by index.php
/* =============================================================================
 * pooledit.js — change which items a running lot offers.
 * =============================================================================
 *
 * One editor, five apps. It knows nothing about any of them: you hand it a
 * host element and two functions, one that fetches state and one that saves,
 * and it does the rest. That is deliberate — the auction and the raffle build
 * their controls inline while the other three use picker.js, and a shared
 * widget that reached into either would have to know which.
 *
 *   PoolEdit.mount({
 *     host:    document.getElementById('poolEdit'),
 *     get:     () => Api.get('pool_editor'),
 *     save:    (items) => Api.post('set_pool', { items }),
 *     onSaved: (pool) => { ... },      // optional
 *     say:     (msg, kind) => toast(msg, kind),   // optional
 *   });
 *
 * WHY "NONE" IS NOT A BUTTON. An empty pool does not mean "no items", and it
 * does not mean "every item" either — the server falls back to every
 * UNRESTRICTED item while the browser's picker would offer every item
 * including the restricted ones. Offering a button that lands you in that
 * mismatch would be offering a trap, so the only way to zero the pool is to
 * untick 31 boxes by hand, and Save is disabled with the reason on screen if
 * you do.
 *
 * Styles are injected rather than left to each app's stylesheet, because there
 * are five of those and they have drifted from each other before.
 */
(function (global) {
  "use strict";

  var CSS = [
    '.pe{margin:10px 0 4px}',
    '.pe__bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0 0 10px}',
    '.pe__count{font:12px/1 "Space Grotesk",system-ui,sans-serif;letter-spacing:.06em;',
      'text-transform:uppercase;color:#9d9689;margin-right:auto}',
    '.pe__count b{color:#e8c98a;font-weight:700}',
    '.pe__d{margin-left:8px;font-style:normal}',
    '.pe__up{color:#7fd1a6;font-style:normal;margin-right:6px}',
    '.pe__dn{color:#f08a7a;font-style:normal}',
    '.pe__btn{background:#17171d;color:#cfc9bd;border:1px solid #2e2e36;border-radius:6px;',
      'font:12px/1 "Space Grotesk",system-ui,sans-serif;letter-spacing:.05em;text-transform:uppercase;',
      'padding:8px 12px;cursor:pointer}',
    '.pe__btn:hover:not(:disabled){border-color:#4a4335;color:#e8c98a}',
    '.pe__btn:disabled{opacity:.42;cursor:not-allowed}',
    '.pe__btn--go{background:#e8c98a;color:#12120f;border-color:#e8c98a;font-weight:700}',
    '.pe__btn--go:hover:not(:disabled){background:#f0d79f;border-color:#f0d79f;color:#12120f}',
    '.pe__grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(146px,1fr));gap:6px}',
    '.pe__i{display:flex;align-items:center;gap:8px;background:#121218;border:1px solid #26262e;',
      'border-radius:6px;padding:7px 10px;min-height:38px;cursor:pointer;',
      'font:13px/1.2 "Space Grotesk",system-ui,sans-serif;color:#8e887c;text-align:left}',
    '.pe__i:hover{border-color:#3b3b45}',
    '.pe__i.is-on{border-color:#6f6448;color:#efe7d6;background:#191720}',
    '.pe__box{width:14px;height:14px;flex:0 0 14px;border:1px solid #4a4a55;border-radius:3px;position:relative}',
    '.pe__i.is-on .pe__box{background:#e8c98a;border-color:#e8c98a}',
    '.pe__i.is-on .pe__box::after{content:"";position:absolute;left:4px;top:1px;width:4px;height:8px;',
      'border:solid #12120f;border-width:0 2px 2px 0;transform:rotate(45deg)}',
    /* Wrap rather than ellipsis. "Brass Knuckles" truncated to "Brass Knuc…"
       in the first render, and an operator cannot tick what they cannot read. */
    '.pe__nm{flex:1;line-height:1.25;overflow-wrap:anywhere}',
    '.pe__r{font-size:10px;letter-spacing:.08em;color:#c98a7a;flex:0 0 auto}',
    '.pe__note{font:12px/1.5 "Space Grotesk",system-ui,sans-serif;color:#8b857a;margin:10px 0 0}',
    '.pe__note b{color:#f08a7a}',
    '@media (max-width:520px){.pe__grid{grid-template-columns:repeat(auto-fill,minmax(124px,1fr))}}'
  ].join("");

  function styles() {
    if (document.getElementById("pe-css")) return;
    var s = document.createElement("style");
    s.id = "pe-css"; s.textContent = CSS;
    document.head.appendChild(s);
  }

  /* pwEsc is ../shared/escape.js, which every drop page loads before this. */
  function esc(s) { return pwEsc(s); }

  function mount(o) {
    styles();
    var host = o.host;
    if (!host) return null;

    var say   = o.say || function () {};
    var items = [];          // [{slug,label,restricted,on}]
    var dirty = false;
    var busy  = false;

    host.className = (host.className || "") + " pe";
    host.innerHTML =
      '<div class="pe__bar">' +
        '<span class="pe__count" data-pe-count>Loading…</span>' +
        '<button type="button" class="pe__btn" data-pe-all>Select all</button>' +
        '<button type="button" class="pe__btn" data-pe-revert disabled>Revert</button>' +
        '<button type="button" class="pe__btn pe__btn--go" data-pe-save disabled>Save pool</button>' +
      '</div>' +
      '<div class="pe__grid" data-pe-grid></div>' +
      '<p class="pe__note" data-pe-note></p>';

    var $ = function (a) { return host.querySelector("[data-pe-" + a + "]"); };
    var grid = $("grid"), count = $("count"), note = $("note");
    var bAll = $("all"), bRevert = $("revert"), bSave = $("save");
    var original = "";
    var wasOn    = [];        // the pool as it stood when this loaded

    function on()    { return items.filter(function (i) { return i.on; }); }
    function key()   { return on().map(function (i) { return i.slug; }).sort().join(","); }

    /* Adding is the ordinary use; removing is rare and worth noticing. Showing
       both numbers every time means a stray untick stands out on the line you
       are already reading, rather than needing its own warning. */
    function delta() {
      var now   = on().map(function (i) { return i.slug; });
      var added = now.filter(function (s) { return wasOn.indexOf(s) === -1; });
      var gone  = wasOn.filter(function (s) { return now.indexOf(s) === -1; });
      return { added: added.length, gone: gone.length, goneNames: gone };
    }

    function paint() {
      var n = on().length, d = delta();
      count.innerHTML = "<b>" + n + "</b> of " + items.length + " offered"
        + (d.added || d.gone
            ? ' <span class="pe__d">' +
              (d.added ? '<i class="pe__up">+' + d.added + '</i>' : '') +
              (d.gone  ? '<i class="pe__dn">\u2212' + d.gone + '</i>' : '') +
              '</span>'
            : '');
      dirty = key() !== original;
      bSave.disabled   = busy || !dirty || n === 0;
      if (!busy) bSave.textContent = d.gone ? "Save \u2014 removes " + d.gone : "Save pool";
      bRevert.disabled = busy || !dirty;
      bAll.disabled    = busy || n === items.length;
      note.innerHTML = n === 0
        ? '<b>Pick at least one.</b> An empty pool does not mean “everything” — the ' +
          'server would fall back to every <em>unrestricted</em> item while the picker ' +
          'still offered all of them, and the difference gets swapped out behind the buyer.'
        : d.gone
          ? "Removing <b>" + d.gone + "</b>: " + esc(d.goneNames.slice(0, 5).join(", "))
            + (d.gone > 5 ? " and " + (d.gone - 5) + " more" : "")
            + ". Nobody's saved figure changes \u2014 they keep what they are holding. "
            + "It just stops being offered to anyone new."
          : (dirty ? "Adding " + d.added + ". Nothing is removed." : "");
      Array.prototype.forEach.call(grid.children, function (el) {
        var it = items[+el.dataset.i];
        el.classList.toggle("is-on", !!(it && it.on));
        el.setAttribute("aria-pressed", it && it.on ? "true" : "false");
      });
    }

    function draw() {
      grid.innerHTML = items.map(function (i, n) {
        return '<button type="button" class="pe__i" role="switch" data-i="' + n + '" ' +
               'aria-pressed="' + (i.on ? "true" : "false") + '" title="' + esc(i.label || i.slug) + '">' +
                 '<span class="pe__box"></span>' +
                 '<span class="pe__nm">' + esc(i.label || i.slug) + '</span>' +
                 (i.restricted ? '<span class="pe__r" title="Marked restricted in the catalogue. ' +
                    'An explicit pool may still offer it.">R</span>' : '') +
               '</button>';
      }).join("");
      Array.prototype.forEach.call(grid.children, function (el) {
        el.addEventListener("click", function () {
          if (busy) return;
          items[+el.dataset.i].on = !items[+el.dataset.i].on;
          paint();
        });
      });
      paint();
    }

    async function load() {
      try {
        var s = await o.get();
        items = (s.items || []).map(function (i) { return Object.assign({}, i); });
        original = key();
        wasOn = items.filter(function (i) { return i.on; }).map(function (i) { return i.slug; });
        draw();
      } catch (e) {
        count.textContent = "";
        note.innerHTML = "<b>Could not load the item list.</b> " + esc(e && e.message);
      }
    }

    bAll.addEventListener("click", function () {
      items.forEach(function (i) { i.on = true; });
      paint();
    });
    bRevert.addEventListener("click", load);
    bSave.addEventListener("click", async function () {
      if (busy) return;
      busy = true; paint();
      bSave.textContent = "Saving…";
      try {
        var r = await o.save(on().map(function (i) { return i.slug; }));
        var pool = (r && r.pool) || [];
        items.forEach(function (i) { i.on = pool.indexOf(i.slug) !== -1; });
        original = key();
        say(pool.length + " items now offered.", "good");
        if (o.onSaved) o.onSaved(pool);
      } catch (e) {
        say((e && e.message) || "Could not save the pool.", "bad");
      } finally {
        busy = false; paint();
      }
    });

    load();
    return { reload: load };
  }

  global.PoolEdit = { mount: mount };
})(window);
