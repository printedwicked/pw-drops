/**
 * /drops/shared/picker.js — the figure builder, once.
 * ==================================================
 *
 * Every app under /drops/ puts the same question to a visitor: pick a head, a
 * build, some legs, something to hold, or take one of the 25 ready-made
 * characters. figures.js already draws all of it and exports the tile painters;
 * this is the thirty lines of DOM that turn those into a working picker.
 *
 * The auction and Ticket Wall each grew their own copy of this before the
 * shared folder existed, and the two had already drifted — which is the reason
 * buildPresetRow() was moved into figures.js in the first place. The three
 * newer apps use this instead. Folding the older two in is a later, separate
 * job; they work, and a visual regression on a live page is not worth bundling
 * into an unrelated change.
 *
 * MARKUP IT EXPECTS — any of these may be absent and it will skip that row:
 *   #presetRow  #headRow  #buildRow  #shoeRow  #itemRow      (containers)
 *   #preview                                                  (canvas)
 *   #shoeTagline                                               (text)
 *
 * USE
 *   Picker.mount({ pool, spec, onChange });   // once, after the pool arrives
 *   Picker.set({ hat: "crown" });             // programmatic change
 *   Picker.spec                               // the current selection
 */
const Picker = (() => {
  let spec = { hat: "trucker", build: "stick", shoes: "swoopz", item: "hammer" };
  let pool = null;
  let onChange = null;
  let ids = {};

  const $ = (id) => document.getElementById(id);

  const ROWS = () => [
    // PICKABLE_HEADS and not HEADS: the retired colour caps still RENDER, so a
    // figure already saved wearing one is drawn correctly, but they are not
    // offered to anybody new.
    [ids.head   || "headRow",   PICKABLE_HEADS,      "hat",   "item-btn item-btn--head",  30, 30, paintHeadIcon],
    [ids.build  || "buildRow",  BUILDS,              "build", "item-btn item-btn--build", 26, 30, paintBuildIcon],
    [ids.shoe   || "shoeRow",   SHOES,               "shoes", "item-btn item-btn--shoe",  34, 22, paintShoeIcon],
    [ids.item   || "itemRow",   itemsInPool(pool),   "item",  "item-btn",                 26, 26, paintItemIcon],
  ];

  function build() {
    const presets = $(ids.preset || "presetRow");
    if (presets) buildPresetRow(presets, pool, (s) => set(s));

    ROWS().forEach(([rowId, list, key, cls, w, h, paint]) => {
      const row = $(rowId);
      if (!row) return;
      row.innerHTML = "";
      (list || []).forEach((o) => {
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
        b.addEventListener("click", () => set({ [key]: o.id }));
        row.appendChild(b);
        // Painted AFTER the canvas is in the document: a detached canvas has no
        // layout, and on a couple of mobile browsers getContext work done before
        // insertion is thrown away when it lands.
        paint(c, o.id);
      });
    });
  }

  function sync() {
    ["hat", "build", "shoes", "item"].forEach((k) => {
      document.querySelectorAll(`[data-${k}]`).forEach((b) =>
        b.setAttribute("aria-checked", String(b.dataset[k] === spec[k])));
    });
    const presets = $(ids.preset || "presetRow");
    if (presets) syncPresetRow(presets, spec, pool);

    const tag = $(ids.tagline || "shoeTagline");
    if (tag) {
      const shoe = SHOES.find((s) => s.id === spec.shoes) || SHOES[0];
      if (shoe) tag.textContent = `${shoe.label} — "${shoe.tagline}"`;
    }
    const prev = $(ids.preview || "preview");
    if (prev) paintPreview(prev, spec);
  }

  function set(patch) {
    spec = { ...spec, ...patch };
    sync();
    if (onChange) onChange(spec);
  }

  /**
   * Coerce a selection onto what this round actually offers.
   *
   * A spec can arrive from three places that do not agree: the server (already
   * valid), localStorage from a previous round (may name a piece this round
   * restricts), or a preset. Anything the pool does not have falls back to the
   * pool's first entry rather than to a hard-coded default, so a round with an
   * unusual pool still starts on something it offers.
   */
  function clamp(s) {
    const p = pool || {};
    const pick = (list, want, kind) => {
      const have = Array.isArray(p[kind]) ? p[kind] : null;
      if (have && have.length) return have.includes(want) ? want : have[0];
      return (list || []).some((o) => o.id === want) ? want : ((list || [])[0] || {}).id;
    };
    return {
      hat:   pick(PICKABLE_HEADS,    s.hat,   "hat"),
      build: pick(BUILDS,            s.build, "build"),
      shoes: pick(SHOES,             s.shoes, "shoe"),
      item:  pick(itemsInPool(pool), s.item,  "item"),
    };
  }

  return {
    get spec() { return { ...spec }; },
    mount(opts = {}) {
      pool     = opts.pool || null;
      ids      = opts.ids || {};
      onChange = opts.onChange || null;
      spec     = clamp({ ...spec, ...(opts.spec || {}) });
      build();
      sync();
      return this;
    },
    set,
    sync,
    clamp,
    /** A random figure from what this round offers. The 'surprise me' button. */
    randomise() {
      const one = (list, kind) => {
        const have = pool && Array.isArray(pool[kind]) && pool[kind].length ? pool[kind] : null;
        if (have) return have[Math.floor(Math.random() * have.length)];
        const l = list || [];
        return l.length ? l[Math.floor(Math.random() * l.length)].id : undefined;
      };
      set({
        hat:   one(PICKABLE_HEADS,    "hat"),
        build: one(BUILDS,            "build"),
        shoes: one(SHOES,             "shoe"),
        item:  one(itemsInPool(pool), "item"),
      });
    },
  };
})();
