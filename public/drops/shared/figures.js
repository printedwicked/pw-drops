/* Ticket Wall — fighters
 *
 * One renderer for everything: the builder preview, the stub thumbnails, the
 * roster, the brawl, and the winner's victory pose. A fighter is three fields:
 *   { hat: 'marigold', shoes: 'swoopz', item: 'hammer' }
 * Everything is drawn on small canvases and pixel-doubled by CSS, which is
 * where the cheap-gif look comes from.
 */

const INK = "#2B2B2B";
const SKIN = "#EFE3CB";

/* ---- Heads ---------------------------------------------------------------
   This used to be five colours of the same cap, which meant the only thing a
   buyer could say about their fighter's head was which crayon it was. It is
   now a list of silhouettes: hair, hats, a mask.

   THE FIELD IS STILL CALLED `hat`. The database column is hat_slug and there
   are tickets already sold carrying values in it, so renaming the field to
   `head` would have meant a migration whose only product was a nicer word.
   The label in the UI is "Head"; the wire format is unchanged.

   `legacy: true` marks the five original colour caps. They are NOT deleted —
   an entry sold with hat_slug 'marigold' must keep rendering as the marigold
   cap forever, or a stub someone paid for silently changes into something
   else. They are simply no longer offered to new buyers, here and via
   retired = 1 in the catalog table. */
const PUMPKIN   = "#E8802A";
const PUMPKIN_D = "#C4651C";
const VINE      = "#5E7F32";
const WITCH     = "#2A2340";
const WITCH_L   = "#6B4CA8";
const GOLD      = "#E3B23C";
const GOLD_D    = "#A67C1E";
const HERO_RED  = "#C6272E";
const HERO_BEAM = "#FF3B30";
const STEEL     = "#9AA0AE";
const STEEL_D   = "#5C6270";
/* BONE_W and not BONE: board.js already declares a top-level `const BONE`,
   and on the auction page both scripts share one global scope -- the second
   declaration throws "Identifier 'BONE' has already been declared" before
   either file finishes parsing, which takes the whole page down. Caught by
   loading the real page rather than the drawing on its own. */
const BONE_W    = "#EDE7D8";
const TUTU_PINK = "#F06BA8";
const SEA_HAIR  = "#2F8C86";
const CORAL     = "#E8698B";
const ROYAL     = "#5B2A86";
const ERMINE    = "#F4EEE2";
const BURLAP    = "#C7A76B";
const STRAW     = "#E3C264";
const VAMP_DARK = "#1A1620";
const VAMP_RED  = "#8E1B2B";
const PALE      = "#E8E4DC";
const BANDAGE   = "#D9CEB4";
const BANDAGE_D = "#AD9E7C";
const FUR       = "#6B5637";
const FUR_D     = "#46381F";
const SHEET     = "#EDEAE2";
const ROBE_DARK = "#14111A";
const WIZ_BLUE  = "#2E3A6E";
const BEARD     = "#E4E0D6";
const SNAKE     = "#4E8B3C";
const SNAKE_D   = "#33612A";
const CHITON    = "#E8E0CE";
const COAT_RED  = "#6B2A2A";
const SPACE_W   = "#E9EAEE";
const VISOR     = "#E8B84B";
const BRASS_D   = "#B08D3A";
const CANVAS_T  = "#8A8672";
const NINJA     = "#1F2430";
const LUCHA_RED = "#C4243B";
const CLOWN_B   = "#3E6FD1";
const JEST_A    = "#7A2E8E";
const JEST_B    = "#E3B23C";
const DISCO_P   = "#8E44AD";
const SILVER    = "#C9CCD6";
const SCALE_TEAL= "#2E9E8F";
const SCALE_D   = "#1E6E64";

/*
   Camouflage is four colours per pattern, always in the same order:
   [base, mid, dark, deep]. One painter reads that array, so a new pattern is
   four hex values and a catalog row -- no new drawing code. */
const NVG_BODY   = "#2C3026";      // helmet shell and tube bodies
const NVG_TUBE   = "#191C17";
const NVG_GLOW   = "#7DF29A";      // phosphor, the only bright thing on him

const CAMO_WOOD   = ["#4A5236", "#6E7448", "#3A2E1E", "#20241A"];
const CAMO_DESERT = ["#C3AE80", "#9C8355", "#E0D2AC", "#6F5B3A"];
const CAMO_NIGHT  = ["#2E3238", "#474C54", "#5C626C", "#14171A"];

const FLAG_RED   = "#B22234";
const FLAG_WHITE = "#F4F2EC";
const FLAG_BLUE  = "#2A3560";

const HAIR_BROWN  = "#4A3220";
const HAIR_BLONDE = "#E0BE68";

/*
   Stick Hustle's fall and winter wardrobe. ONE object rather than thirty more
   top-level consts: every script on the auction page shares one global scope
   (see BONE_W above), so a single new name is a single name that can collide.
   Original designs throughout -- a turkey, a reindeer, scarves, a knit hat. */
const SEASON_C = {
  turkey: "#7A4B2A", turkeyD: "#4F2F18", wattle: "#C8302C", beak: "#E9A93A",
  featherA: "#B5562A", featherB: "#E39A3B", featherC: "#8A5A36", featherD: "#E8C46A",
  rust: "#B4532A", rustD: "#82391B", mustard: "#D9A33A", cream: "#F2E6CC",
  pine: "#2F6B45", pineD: "#1F4A30", berry: "#C0392B", coat: "#2E4A6E",
  deer: "#8A5D3B", deerD: "#5E3D24", antler: "#D9C29A",
  noseRed: "#D8322E", noseDark: "#2B1E16",
  knit: "#B8322E", snowW: "#F7F4EC",
  crust: "#C98A3E", filling: "#D9772B", meat: "#B86A2E", meatHi: "#E3A35A",
  gift: "#3F7F3A", ribbon: "#E3B23C", mug: "#E9E2D2", cocoa: "#6B3F24",
  boot: "#8A5A36", bootD: "#4F2F18",
};

const HEADS = [
  { id: "ponytail", label: "Ponytail",    kind: "ponytail", hair: HAIR_BROWN },
  { id: "longhair", label: "Long hair",   kind: "longhair", hair: HAIR_BLONDE },
  { id: "topbun",   label: "Top bun",     kind: "topbun",   hair: "#5A4632" },
  { id: "cowboy",   label: "Cowboy hat",  kind: "cowboy",   hex: "#8A5A2B", band: "#3B2A18" },
  { id: "trucker",  label: "Trucker cap", kind: "trucker",  hex: "#F4EEE2", bill: "#2B2B2B" },
  { id: "beanie",   label: "Beanie",      kind: "beanie",   hex: "#D33A5B" },
  { id: "hardhat",  label: "Hard hat",    kind: "hardhat",  hex: "#F2A93B" },
  { id: "bandana",  label: "Bandana",     kind: "bandana",  hex: "#C4485F" },
  { id: "scream",   label: "Scream mask", kind: "scream" },
  { id: "bare",     label: "Bare head",   kind: "bare" },

  /*
     other three sit on top of an ordinary skull. The head slug is
     `pumpkinhead` and NOT `pumpkin` so it cannot be confused with the item
     of the same name -- they are separate lookups, but a reader should not
     have to know that. */
  { id: "pumpkinhead", label: "Jack o' Lantern", kind: "pumpkin",  hex: PUMPKIN },
  { id: "witchhat",    label: "Witch Hat",       kind: "witchhat", hex: WITCH, band: WITCH_L },
  { id: "kingcrown",   label: "Golden Crown",    kind: "kingcrown", hex: GOLD },
  { id: "laser",       label: "Laz-R Eyes",      kind: "laser",    hex: HERO_BEAM },

  /* Completing the half-built characters, same day. A set needs a head, a
     body and a pair of legs before it reads as anybody. */
  { id: "seahair",     label: "Sea Hair",        kind: "seahair",  hair: SEA_HAIR },
  { id: "skullface",   label: "Skull",           kind: "skull" },
  { id: "robothead",   label: "Servo Head",      kind: "robot",    hex: STEEL },

  { id: "vamphead",   label: "Widow's Peak",  kind: "vampire" },
  { id: "mummyhead",  label: "Wrapped Head",  kind: "mummy" },
  { id: "wolfhead",   label: "Wolf Head",     kind: "wolf",    hex: FUR },
  { id: "sheethead",  label: "Bedsheet",      kind: "sheet",   hex: SHEET },
  { id: "reaperhood", label: "Reaper Hood",   kind: "reaper" },

  { id: "wizardhat",  label: "Wizard Hat",    kind: "wizard",  hex: WIZ_BLUE, hair: BEARD },
  { id: "helm",       label: "Great Helm",    kind: "helm",    hex: STEEL },
  { id: "vikinghelm", label: "Horned Helm",   kind: "viking",  hex: STEEL, hair: "#B8863B" },
  { id: "snakehair",  label: "Snake Hair",    kind: "snakes",  hex: SNAKE },
  { id: "tricorn",    label: "Tricorn",       kind: "tricorn", hex: "#2B2B2B" },
  { id: "bubblehelm", label: "Bubble Helmet", kind: "bubble",  hex: SPACE_W },
  { id: "divehelm",   label: "Brass Helmet",  kind: "dive",    hex: BRASS_D },
  { id: "ninjahood",  label: "Ninja Hood",    kind: "ninja",   hex: NINJA },
  { id: "luchamask",  label: "Lucha Mask",    kind: "lucha",   hex: LUCHA_RED },
  { id: "clownwig",   label: "Clown Wig",     kind: "clown",   hex: "#D33A5B" },
  { id: "jestercap",  label: "Jester Cap",    kind: "jester",  hex: JEST_A, band: JEST_B },
  { id: "afro",       label: "Afro & Shades", kind: "afro",    hex: "#2E241C" },

  /*
     down over the eyes -- at a five-pixel head, a figure with no face reads as
     a drawing bug rather than as a man in goggles. */
  { id: "nvg4",     label: "Quad Tubes",   kind: "nvg4",     hex: NVG_BODY },
  { id: "flagdana", label: "Flag Bandana", kind: "flagdana", hex: FLAG_BLUE },

  /*
     head, the way the pumpkin is; the knit hat and the stocking cap sit on an
     ordinary skull. The cherry nose is a separate head rather than a flag on
     the reindeer so the plain one stays a plain reindeer. */
  { id: "turkeyhead", label: "Turkey Head",   kind: "turkey",     hex: SEASON_C.turkey },
  { id: "antlers",    label: "Antlers",       kind: "reindeer",   hex: SEASON_C.deer, nose: SEASON_C.noseDark },
  { id: "antlersred", label: "Cherry Nose",   kind: "reindeer",   hex: SEASON_C.deer, nose: SEASON_C.noseRed, glow: true },
  { id: "knithat",    label: "Knit Hat",      kind: "knithat",    hex: SEASON_C.knit, band: SEASON_C.snowW },
  { id: "holidayhat", label: "Stocking Cap",  kind: "holidayhat", hex: SEASON_C.berry, band: SEASON_C.snowW },

  { id: "marigold", label: "Marigold cap", kind: "cap", hex: "#F2A93B", legacy: true },
  { id: "rose",     label: "Rose cap",     kind: "cap", hex: "#D33A5B", legacy: true },
  { id: "mint",     label: "Mint cap",     kind: "cap", hex: "#5FCFA8", legacy: true },
  { id: "cobalt",   label: "Cobalt cap",   kind: "cap", hex: "#3350C4", legacy: true },
  { id: "bone",     label: "Bone cap",     kind: "cap", hex: "#F4EEE2", legacy: true }
];

/* ---- Builds --------------------------------------------------------------
   A stick figure has no gender, which sounds neutral and reads as male —
   everyone draws the default one the same way. A triangle is the oldest
   shorthand there is for the alternative, and at 5 pixels a head it is the
   only one that survives.

   Unlike heads, this needed a new column: holders.build_slug and
   entries.build_slug, and a fourth value in catalog.kind (schema.sql has all
   three). Without them hold() will fail — the pre-flight check
   in the drawer reports it. */
const BUILDS = [
  { id: "stick", label: "Classic", shape: "none" },
  { id: "dress", label: "Dress",   shape: "dress", hex: "#C4485F" },
  { id: "skirt", label: "Skirt",   shape: "skirt", hex: "#3350C4" },

  /* Capes hang BACKWARD, along -x. drawFigure has already applied the facing
     flip by the time drawBuild runs, so -x is behind the figure whichever way
     it is looking, and the torso line stays visible in front of the cloth. */
  { id: "tutu",      label: "Cheer Tutu", shape: "tutu",  hex: TUTU_PINK },
  { id: "redcape",   label: "Red Kape",   shape: "cape",  hex: HERO_RED },
  { id: "witchcape", label: "Witch Cloak", shape: "cloak", hex: WITCH },

  { id: "shelltop",  label: "Shell Top",    shape: "shelltop",  hex: CORAL },
  { id: "ribcage",   label: "Ribcage",      shape: "ribs",      hex: BONE_W },
  { id: "chassis",   label: "Chassis",      shape: "chassis",   hex: STEEL },
  { id: "royalrobe", label: "Royal Robe",   shape: "robe",      hex: ROYAL },
  { id: "scarecrow", label: "Sackcloth",    shape: "scarecrow", hex: BURLAP },

  { id: "vampcape",   label: "High Collar",  shape: "highcollar", hex: VAMP_DARK },
  { id: "bandages",   label: "Bandages",     shape: "bandages",   hex: BANDAGE },
  { id: "tornshirt",  label: "Torn Shirt",   shape: "torn",       hex: "#4E6E8E" },
  { id: "sheetbody",  label: "Sheet",        shape: "sheet",      hex: SHEET },
  { id: "reaperrobe", label: "Reaper Robe",  shape: "reaper",     hex: ROBE_DARK },

  { id: "starrobe",   label: "Star Robe",    shape: "starrobe",   hex: WIZ_BLUE },
  { id: "breastplate",label: "Breastplate",  shape: "plate",      hex: STEEL },
  { id: "furs",       label: "Furs",         shape: "furs",       hex: FUR },
  { id: "chiton",     label: "Chiton",       shape: "chiton",     hex: CHITON },
  { id: "piratecoat", label: "Pirate Coat",  shape: "piratecoat", hex: COAT_RED },
  { id: "spacesuit",  label: "Space Suit",   shape: "spacesuit",  hex: SPACE_W },
  { id: "divesuit",   label: "Dive Suit",    shape: "divesuit",   hex: CANVAS_T },
  { id: "gi",         label: "Shinobi Gi",   shape: "gi",         hex: NINJA },
  { id: "singlet",    label: "Singlet",      shape: "singlet",    hex: LUCHA_RED },
  { id: "ruffle",     label: "Clown Ruffle", shape: "ruffle",     hex: CLOWN_B },
  { id: "motley",     label: "Motley",       shape: "motley",     hex: JEST_A, band: JEST_B },
  { id: "discoshirt", label: "Open Shirt",   shape: "disco",      hex: DISCO_P },

  /* One painter, three palettes. The blob positions inside it are FIXED and
     not random: a tile that reshuffled on every repaint would crawl, and two
     figures in the same uniform have to actually match, which is the one job
     a uniform has. */
  { id: "camowood",   label: "Woodland BDU",    shape: "camo", hex: CAMO_WOOD[0],   camo: CAMO_WOOD },
  { id: "camodesert", label: "Desert DCU",      shape: "camo", hex: CAMO_DESERT[0], camo: CAMO_DESERT },
  { id: "camonight",  label: "Night Camo",      shape: "camo", hex: CAMO_NIGHT[0],  camo: CAMO_NIGHT },
  { id: "flagtop",    label: "Stars & Stripes", shape: "flagtop", hex: FLAG_RED },

  /*
     figure; the scarves are one painter with three palettes, the winter one
     longer and over a coat. */
  { id: "turkeyfan",    label: "Feather Fan",   shape: "turkeyfan", hex: SEASON_C.turkey },
  { id: "scarf",        label: "Scarf",         shape: "scarf",     hex: SEASON_C.rust },
  { id: "scarfstripe",  label: "Striped Scarf", shape: "scarf",     hex: SEASON_C.mustard, stripe: SEASON_C.rustD },
  { id: "scarfwinter",  label: "Winter Scarf",  shape: "scarf",     hex: SEASON_C.pine, stripe: SEASON_C.snowW,
    coat: SEASON_C.coat, long: true },
  { id: "reindeercoat", label: "Reindeer Coat", shape: "reindeer",  hex: SEASON_C.deer }
];

/* Knock-off house brands. Parody names and made-up marks — a fourth stripe, a
   backwards check — never a real logo. The joke is the earnestness. */
const SHOES = [
  { id: "swoopz",     label: "Swoopz",       tagline: "Do it later.",
    upper: "#F4EEE2", sole: "#F4EEE2", accent: "#D33A5B", cut: "low",    mark: "check" },
  { id: "fourstripe", label: "Four Stripes", tagline: "One more than theirs.",
    upper: "#23306B", sole: "#F4EEE2", accent: "#F4EEE2", cut: "low",    mark: "stripes" },
  { id: "ballon",     label: "Air Ballon 3", tagline: "Flight not included.",
    upper: "#B9BCC6", sole: "#2B2B2B", accent: "#D33A5B", cut: "high",   mark: "wing" },
  { id: "papa",       label: "Papa 707",     tagline: "Comfort. Eventually.",
    upper: "#D8CDBA", sole: "#F4EEE2", accent: "#9AA0AE", cut: "chunky", mark: "midsole" },
  { id: "clog",       label: "Clög",         tagline: "It breathes.",
    upper: "#7BD14A", sole: "#5FA832", accent: "#2B2B2B", cut: "clog",   mark: "holes" },
  { id: "kanvas",     label: "Kanvas 70",    tagline: "Worn by somebody's uncle.",
    upper: "#2B2B2B", sole: "#F4EEE2", accent: "#F4EEE2", cut: "high",   mark: "toecap" },

  /*
     This slot used to be footwear only. These entries also restyle the LEG,
     via `leg`, and `tail` replaces both legs with one shape and draws no
     footwear at all.

     Deliberately the same slot rather than a fifth one: shoe_slug already
     exists on holders, entries and auc_bidders and catalog.kind already has
     'shoe', so none of this needs a migration on two live apps. The cost is
     that you cannot have skeleton legs in Clogs, which nobody has asked for. */
  { id: "robotleg", label: "Servo Legs",      tagline: "Some assembly required.",
    leg: "robot",  cut: "robot",  upper: STEEL, sole: STEEL_D, accent: HERO_BEAM },
  { id: "skeleton", label: "Bone Legs",       tagline: "Lightweight by design.",
    leg: "bone",   cut: "bone",   upper: BONE_W,  sole: BONE_W,    accent: "#C9C2B0" },
  { id: "witchleg", label: "Witch Stockings", tagline: "Stripes optional. They were not.",
    leg: "stripe", cut: "pointy", upper: WITCH, sole: "#171420", accent: GOLD,
    stripeA: WITCH, stripeB: WITCH_L },
  { id: "buffleg",  label: "Leg Day",         tagline: "Never skipped.",
    leg: "buff",   cut: "boot",   upper: HERO_RED, sole: "#8E1B20", accent: GOLD },
  { id: "mermaid",  label: "Mermaid Tail",    tagline: "No notes on the walking.",
    leg: "none",   tail: true,    upper: SCALE_TEAL, sole: SCALE_D, accent: BONE_W },

  { id: "royalhose", label: "Royal Hose",     tagline: "Pantaloons, technically.",
    leg: "hose",   cut: "buckle", upper: "#2B2B3A", sole: "#15151C", accent: GOLD,
    puff: ROYAL },
  { id: "strawlegs", label: "Straw Stuffed",  tagline: "Mostly field.",
    leg: "straw",  cut: "clodhopper", upper: BURLAP, sole: "#5A4526", accent: STRAW },

  { id: "dressshoe", label: "Evening Dress",  tagline: "Black tie. Black everything.",
    leg: "plain",  cut: "dress",  upper: VAMP_DARK, sole: "#0D0B10", accent: "#3A3444" },
  { id: "mummylegs", label: "Wrapped Legs",   tagline: "One end is still trailing.",
    leg: "wrap",   cut: "wrapfoot", upper: BANDAGE, sole: BANDAGE_D, accent: BANDAGE_D },
  { id: "furlegs",   label: "Hind Legs",      tagline: "Shed everywhere.",
    leg: "fur",    cut: "paw",    upper: FUR, sole: FUR_D, accent: "#E8E4DC" },
  { id: "wisp",      label: "No Legs At All", tagline: "Floats. Does not walk.",
    leg: "none",   tail: true,    wisp: true, upper: SHEET, sole: "#CFC9BE", accent: SHEET },

  { id: "greaves",   label: "Greaves",        tagline: "Rattles going downstairs.",
    leg: "greave", cut: "sabaton", upper: STEEL, sole: STEEL_D, accent: "#E8EAF0" },
  { id: "furboots",  label: "Fur Boots",      tagline: "Warm. Loud.",
    leg: "wrapfur",cut: "furboot", upper: FUR, sole: FUR_D, accent: BURLAP },
  { id: "snaketail", label: "Serpent Coil",   tagline: "No knees to speak of.",
    leg: "none",   tail: true,    coil: true, upper: SNAKE, sole: SNAKE_D, accent: "#C9E86B" },
  { id: "pegleg",    label: "Peg Leg",        tagline: "One originally.",
    leg: "peg",    cut: "seaboot", upper: "#2B2B2B", sole: "#1A1A1A", accent: "#8A5A2B" },
  { id: "moonboots", label: "Moon Boots",     tagline: "One small step, etc.",
    leg: "puffy",  cut: "moonboot", upper: SPACE_W, sole: "#9AA0AE", accent: VISOR },
  { id: "leadboots", label: "Lead Boots",     tagline: "Walking is optional.",
    leg: "canvas", cut: "leadboot", upper: CANVAS_T, sole: BRASS_D, accent: BRASS_D },
  { id: "tabi",      label: "Tabi",           tagline: "You will not hear it.",
    leg: "wrapdark", cut: "tabi", upper: NINJA, sole: "#0E1117", accent: "#39415A" },
  { id: "luchaboots",label: "Lucha Boots",    tagline: "Laced to the knee.",
    leg: "tight",  cut: "highboot", upper: LUCHA_RED, sole: "#8E1B28", accent: GOLD,
    tightHex: LUCHA_RED },
  { id: "bigshoes",  label: "Enormous Shoes", tagline: "Two sizes past sensible.",
    leg: "stripe", cut: "bigshoe", upper: "#D33A5B", sole: "#8E1B28", accent: "#F4EEE2",
    stripeA: "#F4EEE2", stripeB: CLOWN_B },
  { id: "curlshoes", label: "Curled Shoes",   tagline: "Bells included.",
    leg: "harlequin", cut: "curl", upper: JEST_A, sole: JEST_B, accent: JEST_B,
    stripeA: JEST_A, stripeB: JEST_B },
  { id: "flares",    label: "Flares",         tagline: "They sweep the floor.",
    leg: "flare",  cut: "platform", upper: DISCO_P, sole: "#5B2A86", accent: SILVER },

  { id: "bdulegs",  label: "BDU Trousers",    tagline: "Bloused into the boot.",
    leg: "camo",   cut: "boot", upper: "#6B5636", sole: "#3A2E1E", accent: "#8A7247",
    camo: CAMO_WOOD },
  { id: "flaglegs", label: "Flag Trousers", tagline: "Thirteen of them, allegedly.",
    leg: "stripe", cut: "boot", upper: FLAG_BLUE, sole: "#161C38", accent: GOLD,
    stripeA: FLAG_WHITE, stripeB: FLAG_RED },

  /*
     are the existing `boot` and `furboot` cuts in new colours. */
  { id: "talons",    label: "Turkey Feet",  tagline: "Three toes, all of them thankful.",
    leg: "bird",  cut: "talon",   upper: SEASON_C.beak, sole: "#B9772A", accent: SEASON_C.beak },
  { id: "hooves",    label: "Hooves",       tagline: "Rated for rooftops.",
    leg: "fur",   cut: "hoof",    upper: SEASON_C.deer, sole: SEASON_C.deerD, accent: SEASON_C.cream },
  { id: "fallboots", label: "Leaf Kickers", tagline: "Built for the crunchy ones.",
    leg: "plain", cut: "boot",    upper: SEASON_C.boot, sole: SEASON_C.bootD, accent: SEASON_C.mustard },
  { id: "snowboots", label: "Snow Boots",   tagline: "Lined, and smug about it.",
    leg: "plain", cut: "furboot", upper: SEASON_C.rustD, sole: "#3A2418", accent: SEASON_C.snowW }
];

/* `group` drives the admin picker's headings; `restricted` items stay off
   unless an admin turns them on for that game. Every entry needs a matching
   branch in drawItem() — the catalog can grow from the database, but the
   drawing cannot, so unknown slugs fall back to a plain crate. */
/* SLUGS ARE FROZEN, LABELS ARE NOT. Sold entries store the slug, so renaming
   "Gas can" to "Jerry can" changes the label only — retitling `gascan` itself
   would orphan every ticket already bought holding one. Same for `wand`,
   `cigar` and `ak`. The catalog table has to carry the identical slugs and
   labels; see schema/catalog-seed.sql. */
const ITEMS = [
  { id: "hammer",   label: "Hammer",         group: "Tools" },
  { id: "gascan",   label: "Jerry can",      group: "Tools" },
  { id: "wand",     label: "Fairy Wand",     group: "Novelty" },
  { id: "cigar",    label: "OG Skunk Blunt", group: "Novelty" },
  { id: "ball",     label: "Critter ball",   group: "Novelty" },
  { id: "ak",       label: "AKM",            group: "Weapons" },
  { id: "rpg",      label: "RPG",            group: "Weapons", restricted: true },
  { id: "knuckles", label: "Brass knuckles", group: "Weapons", restricted: true },
  { id: "karambit", label: "Karambit",       group: "Weapons", restricted: true },

  { id: "pumpkin",  label: "Pumpkin",        group: "Novelty" },
  { id: "cat",      label: "Black Cat",      group: "Novelty" },
  /* iconDrop: the blade is carried ABOVE the hand, and paintItemIcon's box
     starts just below it -- without this the tile shows a stick and no blade. */
  { id: "scythe",   label: "Scythe",         group: "Weapons", iconDrop: 11 },

  { id: "trident",  label: "Trident",        group: "Weapons", iconDrop: 9 },
  { id: "femur",    label: "Femur",          group: "Weapons" },
  { id: "raygun",   label: "Ray Gun",        group: "Weapons" },
  { id: "broom",    label: "Broomstick",     group: "Tools",   iconDrop: 6 },
  { id: "sceptre",  label: "Sceptre",        group: "Novelty", iconDrop: 6 },
  { id: "pompoms",  label: "Pom-poms",       group: "Novelty" },

  { id: "goblet",   label: "Goblet",         group: "Novelty" },

  { id: "staff",    label: "Wizard Staff",   group: "Tools",   iconDrop: 8 },
  { id: "sword",    label: "Longsword",      group: "Weapons", iconDrop: 10 },
  { id: "axe",      label: "Broadaxe",       group: "Weapons", iconDrop: 8 },
  { id: "mirror",   label: "Hand Mirror",    group: "Novelty" },
  { id: "parrot",   label: "Parrot",         group: "Novelty" },
  { id: "flag",     label: "Planted Flag",   group: "Novelty", iconDrop: 10 },
  { id: "anchor",   label: "Anchor",         group: "Tools" },
  { id: "shuriken", label: "Shuriken",       group: "Weapons" },
  { id: "titlebelt",label: "Title Belt",     group: "Novelty" },
  { id: "balloon",  label: "Balloon",        group: "Novelty", iconDrop: 9 },
  { id: "marotte",  label: "Marotte",        group: "Novelty", iconDrop: 7 },
  { id: "mirrorball", label: "Mirror Ball",  group: "Novelty" },

  { id: "drumstick", label: "Drumstick",    group: "Novelty" },
  { id: "pie",       label: "Pumpkin Pie",  group: "Novelty" },
  { id: "cocoa",     label: "Hot Cocoa",    group: "Novelty", iconDrop: 3 },
  { id: "candycane", label: "Candy Cane",   group: "Novelty", iconDrop: 7 },
  { id: "gift",      label: "Wrapped Gift", group: "Novelty" }
];

const ITEM_GROUPS = [...new Set(ITEMS.map((i) => i.group))];

/* ---- Ready-made characters ------------------------------------------------
   A preset is four slugs and a name; it sets all four rows at once and then
   gets out of the way. Every individual row stays exactly as it was, so you
   can take a preset and change its hat, or never touch this row at all.

   Presets are NOT a fifth thing to store. Nothing is saved but the four slugs
   the rows already hold, which is why picking one and then changing a hat
   needs no special handling -- it just stops matching, and the row unticks. */
const PRESETS = [
  { id: "mermaid",   label: "Mermaid",     spec: { hat: "seahair",     build: "shelltop",  shoes: "mermaid",   item: "trident" } },
  { id: "skeleton",  label: "Skeleton",    spec: { hat: "skullface",   build: "ribcage",   shoes: "skeleton",  item: "femur" } },
  { id: "reaper",    label: "Reaper",      spec: { hat: "reaperhood",  build: "reaperrobe", shoes: "skeleton", item: "scythe" } },
  { id: "vampire",   label: "Vampire",     spec: { hat: "vamphead",    build: "vampcape",  shoes: "dressshoe", item: "goblet" } },
  { id: "mummy",     label: "Mummy",       spec: { hat: "mummyhead",   build: "bandages",  shoes: "mummylegs", item: "femur" } },
  { id: "werewolf",  label: "Werewolf",    spec: { hat: "wolfhead",    build: "tornshirt", shoes: "furlegs",   item: "femur" } },
  { id: "ghost",     label: "Ghost",       spec: { hat: "sheethead",   build: "sheetbody", shoes: "wisp",      item: "wand" } },
  { id: "witch",     label: "Witch",       spec: { hat: "witchhat",    build: "witchcape", shoes: "witchleg",  item: "broom" } },
  { id: "scarecrow", label: "Scarecrow",   spec: { hat: "pumpkinhead", build: "scarecrow", shoes: "strawlegs", item: "scythe" } },
  { id: "king",      label: "King",        spec: { hat: "kingcrown",   build: "royalrobe", shoes: "royalhose", item: "sceptre" } },
  { id: "robot",     label: "Robot",       spec: { hat: "robothead",   build: "chassis",   shoes: "robotleg",  item: "raygun" } },
  { id: "hero",      label: "Hero",        spec: { hat: "laser",       build: "redcape",   shoes: "buffleg",   item: "hammer" } },
  { id: "cheer",     label: "Cheerleader", spec: { hat: "ponytail",    build: "tutu",      shoes: "swoopz",    item: "pompoms" } },

  { id: "wizard",    label: "Wizard",      spec: { hat: "wizardhat",   build: "starrobe",   shoes: "dressshoe",  item: "staff" } },
  { id: "knight",    label: "Knight",      spec: { hat: "helm",        build: "breastplate",shoes: "greaves",    item: "sword" } },
  { id: "viking",    label: "Viking",      spec: { hat: "vikinghelm",  build: "furs",       shoes: "furboots",   item: "axe" } },
  { id: "medusa",    label: "Medusa",      spec: { hat: "snakehair",   build: "chiton",     shoes: "snaketail",  item: "mirror" } },
  { id: "pirate",    label: "Pirate",      spec: { hat: "tricorn",     build: "piratecoat", shoes: "pegleg",     item: "parrot" } },
  { id: "astronaut", label: "Astronaut",   spec: { hat: "bubblehelm",  build: "spacesuit",  shoes: "moonboots",  item: "flag" } },
  { id: "diver",     label: "Diver",       spec: { hat: "divehelm",    build: "divesuit",   shoes: "leadboots",  item: "anchor" } },
  { id: "ninja",     label: "Ninja",       spec: { hat: "ninjahood",   build: "gi",         shoes: "tabi",       item: "shuriken" } },
  { id: "lucha",     label: "Luchador",    spec: { hat: "luchamask",   build: "singlet",    shoes: "luchaboots", item: "titlebelt" } },
  { id: "clown",     label: "Clown",       spec: { hat: "clownwig",    build: "ruffle",     shoes: "bigshoes",   item: "balloon" } },
  { id: "jester",    label: "Jester",      spec: { hat: "jestercap",   build: "motley",     shoes: "curlshoes",  item: "marotte" } },
  { id: "disco",     label: "Disco",       spec: { hat: "afro",        build: "discoshirt", shoes: "flares",     item: "mirrorball" } },

  { id: "operator",  label: "Operator",    spec: { hat: "nvg4",        build: "camonight",  shoes: "bdulegs",    item: "ak" } },
  { id: "oldglory",  label: "Old Glory",   spec: { hat: "flagdana",    build: "flagtop",    shoes: "flaglegs",   item: "flag" } },

  /*
     loiter in which month); everything else ignores it, and every one of
     these stays pickable all year. */
  { id: "turkey",     label: "Turkey",         season: "fall",   spec: { hat: "turkeyhead", build: "turkeyfan",    shoes: "talons",    item: "pie" } },
  { id: "leafpeeper", label: "Leaf Peeper",    season: "fall",   spec: { hat: "longhair",   build: "scarfstripe",  shoes: "fallboots", item: "cocoa" } },
  { id: "seconds",    label: "Second Helping", season: "fall",   spec: { hat: "topbun",     build: "scarf",        shoes: "fallboots", item: "drumstick" } },
  { id: "reindeer",   label: "Reindeer",       season: "winter", spec: { hat: "antlers",    build: "reindeercoat", shoes: "hooves",    item: "gift" } },
  { id: "caroler",    label: "Caroler",        season: "winter", spec: { hat: "knithat",    build: "scarfwinter",  shoes: "snowboots", item: "candycane" } },
];

const DEFAULT_SPEC = { hat: "trucker", build: "stick", shoes: "swoopz", item: "hammer" };

const pick = (arr) => arr[Math.floor(Math.random() * arr.length)];
const randomSpec = (pool) => ({
  hat: pick(PICKABLE_HEADS).id,
  build: pick(BUILDS).id,
  shoes: pick(SHOES).id,
  item: pick(pool && pool.items && pool.items.length ? pool.items : ITEMS.filter((i) => !i.restricted).map((i) => i.id))
});

/* A game's pool is a list of slugs; an empty list means the whole catalogue. */
const itemsInPool = (pool) => {
  const allowed = pool && pool.items && pool.items.length ? pool.items : null;
  return allowed ? ITEMS.filter((i) => allowed.includes(i.id)) : ITEMS;
};
const defaultPoolItems = () => ITEMS.filter((i) => !i.restricted).map((i) => i.id);

/**
 * A preset, adjusted to what this lot or game actually offers.
 *
 * A game can restrict its item pool, and a preset that names an item outside
 * it would otherwise be un-pickable or, worse, silently coerced by the server
 * into something the buyer never saw. So the item -- and ONLY the item -- is
 * swapped for one that is on offer; the head, body and legs are never pooled
 * and always apply.
 */
function presetSpec(preset, pool) {
  const allowed = itemsInPool(pool).map((i) => i.id);
  const item = allowed.includes(preset.spec.item) ? preset.spec.item
             : (allowed[0] || preset.spec.item);
  return { ...preset.spec, item };
}

const presetById = (id) => PRESETS.find((p) => p.id === id) || null;
const specKey = (s) => `${s.hat}|${s.build}|${s.shoes}|${s.item}`;

/* What a new buyer may choose. Retired styles still render, they just are not
   on the menu — see the note on `legacy` above. */
const PICKABLE_HEADS = HEADS.filter((h) => !h.legacy);
const headOf  = (id) => HEADS.find((h) => h.id === id) || HEADS.find((h) => h.id === "bare");

/* The colour of whatever is on a fighter's head, for the bits of the scuffle
   that fling it into the air. This replaced hatHex() when the five colour caps
   became ten silhouettes — and one call site inside renderBrawl was missed,
   which threw on roughly a quarter of frames and broke the animation. Hats
   carry `hex`, hair carries `hair`, a bare head and the mask carry neither. */
const headHex = (id) => { const h = headOf(id); return h.hex || h.hair || SKIN; };
const buildOf = (id) => BUILDS.find((b) => b.id === id) || BUILDS[0];
const shoeOf  = (id) => SHOES.find((s) => s.id === id) || SHOES[0];

/* ------------------------------------------------------------ the figure */
/* Local units: feet at y=0, head top near y=-38, centred on x=0. */

const HIP = -15, SHOULDER = -25, LEG = 15, ARM = 11, HEAD_Y = -32, HEAD_R = 5;

function drawFigure(ctx, spec, pose = {}) {
  const p = {
    armL: 0.5, armR: -0.5, legL: 0.14, legR: -0.14,
    lean: 0, facing: 1, item: true, ...pose
  };
  if (!p.facing) p.facing = 1;
  spec = { ...DEFAULT_SPEC, ...spec };

  ctx.save();
  ctx.scale(p.facing, 1);
  ctx.rotate(p.lean);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.8;

  const hand = (a) => [Math.sin(a) * ARM, SHOULDER + Math.cos(a) * ARM];
  const foot = (a) => [Math.sin(a) * LEG, HIP + Math.cos(a) * LEG];

  /* legs, each one landing in a shoe -- unless the entry is a tail, which is
     one shape in place of both legs and wears nothing. */
  const legwear = shoeOf(spec.shoes);
  if (legwear.tail) {
    drawTail(ctx, legwear);
  } else {
    [p.legL, p.legR].forEach((a, i) => {
      const [fx, fy] = foot(a);
      drawLeg(ctx, legwear, a);
      ctx.save();
      ctx.translate(fx, fy);
      drawShoe(ctx, spec.shoes, i === 0 ? 1 : -1);
      ctx.restore();
    });
  }

  // torso
  ctx.beginPath();
  ctx.moveTo(0, HIP);
  ctx.lineTo(0, HEAD_Y + HEAD_R);
  ctx.stroke();

  // the silhouette, drawn over the torso line and under the arms so a sleeve
  // still reads as an arm rather than as part of the garment
  drawBuild(ctx, spec.build);

  // back arm
  const [blx, bly] = hand(p.armL);
  ctx.beginPath();
  ctx.moveTo(0, SHOULDER);
  ctx.lineTo(blx, bly);
  ctx.stroke();

  drawHead(ctx, spec.hat);
  if (p.redEyes) drawRedEyes(ctx);         // opt-in (Stick Hustle's Hash Lounge); off everywhere else

  // front arm + whatever it is holding
  const [frx, fry] = hand(p.armR);
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.8;
  ctx.beginPath();
  ctx.moveTo(0, SHOULDER);
  ctx.lineTo(frx, fry);
  ctx.stroke();

  if (p.item) {
    ctx.save();
    ctx.translate(frx, fry);
    ctx.rotate(-p.armR);
    drawItem(ctx, spec.item);
    ctx.restore();
  }

  ctx.restore();
}

/* ---- Legs ----------------------------------------------------------------
   One leg, from the hip, at angle `a` off straight down -- the same angle
   drawFigure's foot() uses, so the ankle lands exactly where the shoe goes.

   Drawn in a ROTATED frame: translate to the hip, rotate by -a, and the leg
   is then a straight run from (0,0) to (0,LEG) pointing down the local y
   axis. Stripes, knee joints and a tapered thigh are all trivial that way and
   would each be their own trigonometry otherwise. rotate(-a) and not (a):
   canvas rotation takes (0,L) to (-L sin0, L cos0), and foot() wants
   (+L sin a, ...), so the sign flips. */
function drawLeg(ctx, sh, a) {
  const style = sh.leg || "plain";
  ctx.save();
  ctx.translate(0, HIP);
  ctx.rotate(-a);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";

  if (style === "buff") {
    /* A tapered thigh rather than a line -- and it bulges OUTWARD only.
       Both legs leave the same hip point, so a symmetrical wedge put the two
       thighs on top of each other and the pair read as one beige column in a
       pair of boots. Swelling away from the centre line, and staying narrow
       on the inside, is what makes them read as two legs. `out` is +1 for the
       leg that swings forward and -1 for the other, which after the rotate
       above is the same as away-from-centre. */
    const out = a >= 0 ? 1 : -1;
    ctx.fillStyle = SKIN;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-0.8 * out, 0);
    ctx.lineTo(-0.8 * out, LEG);
    ctx.lineTo(1.0 * out, LEG);
    ctx.lineTo(1.0 * out, LEG * 0.64);
    ctx.quadraticCurveTo(3.0 * out, LEG * 0.40, 1.9 * out, 0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    // the line down the quad, so the mass has a direction
    ctx.strokeStyle = "#D8C7A6";
    ctx.lineWidth = 0.6;
    ctx.beginPath();
    ctx.moveTo(1.1 * out, LEG * 0.16);
    ctx.lineTo(0.7 * out, LEG * 0.56);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "robot") {
    ctx.strokeStyle = STEEL_D;
    ctx.lineWidth = 2.0;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = STEEL;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.moveTo(0, 0.6); ctx.lineTo(0, LEG - 0.6); ctx.stroke();
    // knee servo, and a piston alongside the shin
    ctx.fillStyle = STEEL;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(0, LEG * 0.5, 1.3, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.accent;
    ctx.beginPath(); ctx.arc(0, LEG * 0.5, 0.5, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = STEEL_D;
    ctx.lineWidth = 0.7;
    ctx.beginPath(); ctx.moveTo(1.3, LEG * 0.66); ctx.lineTo(1.3, LEG * 0.92); ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "bone") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.9;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = BONE_W;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.moveTo(0, 0.5); ctx.lineTo(0, LEG - 0.5); ctx.stroke();
    /* One knob pair, at the knee. Three pairs turned the leg into a ladder --
       the joint is what makes a line read as a bone, and one is enough. */
    ctx.fillStyle = BONE_W;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.7;
    [-0.7, 0.7].forEach((kx) => {
      ctx.beginPath(); ctx.arc(kx, LEG * 0.5, 0.7, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  /* A plain shaft with an outline, which five of these want. */
  function shaft(ctx, outer, inner, wOuter, wInner) {
    ctx.strokeStyle = outer;
    ctx.lineWidth = wOuter;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = inner;
    ctx.lineWidth = wInner;
    ctx.beginPath(); ctx.moveTo(0, 0.5); ctx.lineTo(0, LEG - 0.5); ctx.stroke();
  }

  if (style === "greave") {
    shaft(ctx, INK, sh.upper, 2.4, 1.3);
    ctx.fillStyle = sh.upper;                 // a knee cop, which is what
    ctx.strokeStyle = INK;                    // says armour rather than trousers
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.ellipse(0, LEG * 0.48, 1.8, 1.5, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = sh.accent;
    ctx.lineWidth = 0.5;
    ctx.beginPath();
    ctx.moveTo(-0.5, LEG * 0.66); ctx.lineTo(-0.5, LEG * 0.92);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "wrapfur" || style === "wrapdark") {
    shaft(ctx, INK, sh.upper, style === "wrapfur" ? 2.4 : 2.0,
                              style === "wrapfur" ? 1.3 : 1.0);
    ctx.strokeStyle = sh.accent;              // criss-cross binding
    ctx.lineWidth = 0.6;
    for (let y = 1.6; y < LEG - 1.0; y += 2.4) {
      ctx.beginPath();
      ctx.moveTo(-1.3, y); ctx.lineTo(1.3, y + 1.0);
      ctx.moveTo(1.3, y);  ctx.lineTo(-1.3, y + 1.0);
      ctx.stroke();
    }
    ctx.restore();
    return;
  }

  if (style === "peg") {
    /* One leg in three, the other whole -- `a` is negative for one of them,
       which is the only way to tell them apart in here. A pair of peg legs
       is a different character and not a funny one. */
    if (a < 0) {
      ctx.fillStyle = sh.accent;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      ctx.beginPath();
      ctx.moveTo(-1.8, LEG * 0.42);
      ctx.lineTo(1.8, LEG * 0.42);
      ctx.lineTo(1.0, LEG);
      ctx.lineTo(-1.0, LEG);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.strokeStyle = INK;                  // the thigh above it
      ctx.lineWidth = 1.8;
      ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG * 0.42); ctx.stroke();
      ctx.strokeStyle = "#6B4A28";            // grain
      ctx.lineWidth = 0.4;
      ctx.beginPath();
      ctx.moveTo(-0.5, LEG * 0.5); ctx.lineTo(-0.4, LEG * 0.92);
      ctx.stroke();
      ctx.restore();
      return;
    }
    shaft(ctx, INK, INK, 1.8, 1.8);
    ctx.restore();
    return;
  }

  if (style === "puffy") {
    ctx.fillStyle = sh.upper;                 // an inflated trouser leg
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();
    ctx.moveTo(-1.4, 0);
    ctx.quadraticCurveTo(-3.0, LEG * 0.35, -2.0, LEG * 0.72);
    ctx.lineTo(-2.0, LEG);
    ctx.lineTo(2.0, LEG);
    ctx.lineTo(2.0, LEG * 0.72);
    ctx.quadraticCurveTo(3.0, LEG * 0.35, 1.4, 0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#9AA0AE";              // ribs
    ctx.lineWidth = 0.5;
    [0.26, 0.46, 0.66].forEach((t) => {
      ctx.beginPath(); ctx.moveTo(-2.2, LEG * t); ctx.lineTo(2.2, LEG * t); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (style === "canvas") {
    shaft(ctx, INK, sh.upper, 2.8, 1.7);
    ctx.strokeStyle = "#6B6858";
    ctx.lineWidth = 0.5;
    [0.3, 0.55, 0.78].forEach((t) => {
      ctx.beginPath(); ctx.moveTo(-1.5, LEG * t); ctx.lineTo(1.5, LEG * t); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (style === "tight") {
    shaft(ctx, INK, sh.tightHex || sh.upper, 2.2, 1.3);
    ctx.strokeStyle = sh.accent;              // lacing to the knee
    ctx.lineWidth = 0.5;
    for (let y = LEG * 0.52; y < LEG - 0.8; y += 1.5) {
      ctx.beginPath();
      ctx.moveTo(-1.1, y); ctx.lineTo(1.1, y + 0.7);
      ctx.stroke();
    }
    ctx.restore();
    return;
  }

  if (style === "harlequin") {
    // Diamonds, alternating, clipped to the leg. Same trick as the stockings.
    ctx.save();
    ctx.beginPath(); ctx.rect(-1.2, 0, 2.4, LEG); ctx.clip();
    ctx.fillStyle = sh.stripeA;
    ctx.fillRect(-1.2, 0, 2.4, LEG);
    ctx.fillStyle = sh.stripeB;
    for (let y = 0; y < LEG; y += 3.0) {
      ctx.beginPath();
      ctx.moveTo(0, y); ctx.lineTo(1.4, y + 1.5);
      ctx.lineTo(0, y + 3.0); ctx.lineTo(-1.4, y + 1.5);
      ctx.closePath(); ctx.fill();
    }
    ctx.restore();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath(); ctx.rect(-1.2, 0, 2.4, LEG); ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "flare") {
    ctx.fillStyle = sh.upper;                 // narrow at the knee, wide below
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();
    ctx.moveTo(-1.5, 0);
    ctx.lineTo(-1.1, LEG * 0.45);
    ctx.lineTo(-3.4, LEG + 0.6);
    ctx.lineTo(3.4, LEG + 0.6);
    ctx.lineTo(1.1, LEG * 0.45);
    ctx.lineTo(1.5, 0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = SILVER;                 // a seam
    ctx.lineWidth = 0.5;
    ctx.beginPath();
    ctx.moveTo(0.2, LEG * 0.1); ctx.lineTo(0.6, LEG * 0.9);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "wrap") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2.2;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = sh.upper;
    ctx.lineWidth = 1.3;
    ctx.beginPath(); ctx.moveTo(0, 0.4); ctx.lineTo(0, LEG - 0.4); ctx.stroke();
    ctx.strokeStyle = sh.sole;                // the wraps
    ctx.lineWidth = 0.55;
    for (let y = 1.4; y < LEG - 0.6; y += 2.0) {
      ctx.beginPath();
      ctx.moveTo(-1.3, y + 0.4); ctx.lineTo(1.3, y - 0.4);
      ctx.stroke();
    }
    ctx.restore();
    return;
  }

  if (style === "fur") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2.6;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = sh.upper;
    ctx.lineWidth = 1.6;
    ctx.beginPath(); ctx.moveTo(0, 0.5); ctx.lineTo(0, LEG - 0.5); ctx.stroke();
    ctx.strokeStyle = sh.sole;                // tufts, alternating sides
    ctx.lineWidth = 0.7;
    ctx.lineCap = "round";
    [[1.0, 0.25, 2.6], [-1.0, 0.45, -2.6], [1.0, 0.65, 2.4]].forEach(([x1, t, x2]) => {
      ctx.beginPath();
      ctx.moveTo(x1, LEG * t);
      ctx.lineTo(x2, LEG * t + 1.6);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (style === "hose") {
    // Pantaloons over the top third, hose below.
    ctx.fillStyle = sh.puff || ROYAL;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(-1.2, 0);
    ctx.quadraticCurveTo(-3.4, LEG * 0.16, -2.2, LEG * 0.40);
    ctx.lineTo(2.2, LEG * 0.40);
    ctx.quadraticCurveTo(3.4, LEG * 0.16, 1.2, 0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.6;
    ctx.beginPath();
    ctx.moveTo(0, LEG * 0.38); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = sh.upper;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(0, LEG * 0.40); ctx.lineTo(0, LEG - 0.4); ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "straw") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2.1;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = sh.upper;
    ctx.lineWidth = 1.1;
    ctx.beginPath(); ctx.moveTo(0, 0.5); ctx.lineTo(0, LEG - 0.5); ctx.stroke();
    ctx.strokeStyle = "#7A5C2E";              // the binding
    ctx.lineWidth = 0.6;
    [LEG * 0.3, LEG * 0.62].forEach((y) => {
      ctx.beginPath(); ctx.moveTo(-1.3, y); ctx.lineTo(1.3, y - 0.4); ctx.stroke();
    });
    ctx.strokeStyle = sh.accent;              // straw poking out
    ctx.lineWidth = 0.6;
    [[1.1, LEG * 0.34, 2.8, LEG * 0.24], [-1.1, LEG * 0.66, -2.6, LEG * 0.58]]
      .forEach(([x1, y1, x2, y2]) => {
        ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
      });
    ctx.restore();
    return;
  }

  if (style === "bird") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.7;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
    ctx.strokeStyle = sh.upper;
    ctx.lineWidth = 0.8;
    ctx.beginPath(); ctx.moveTo(0, 0.5); ctx.lineTo(0, LEG - 0.4); ctx.stroke();
    ctx.fillStyle = SEASON_C.turkeyD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.ellipse(0, LEG * 0.2, 1.9, 3.0, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "camo") {
    // Same clip-then-outline order as the blouse, for the same reason.
    const [base, mid, dark, deep] = sh.camo || CAMO_WOOD;
    ctx.save();
    ctx.beginPath();
    ctx.rect(-1.3, 0, 2.6, LEG);
    ctx.clip();
    ctx.fillStyle = base;
    ctx.fillRect(-1.3, 0, 2.6, LEG);
    [[mid,  -0.4, LEG * 0.17, 1.1, 0.8], [dark,  0.6, LEG * 0.39, 0.95, 0.7],
     [mid,   0.2, LEG * 0.64, 1.2, 0.8], [deep, -0.7, LEG * 0.85, 0.85, 0.6]
    ].forEach(([c, x, y, rx, ry]) => {
      ctx.fillStyle = c;
      ctx.beginPath(); ctx.ellipse(x, y, rx, ry, 0.4, 0, Math.PI * 2); ctx.fill();
    });
    ctx.restore();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.rect(-1.3, 0, 2.6, LEG);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (style === "stripe") {
    // Clipped to the leg's own rectangle so the bands cannot bleed past it.
    ctx.save();
    ctx.beginPath();
    ctx.rect(-1.0, 0, 2.0, LEG);
    ctx.clip();
    ctx.fillStyle = sh.stripeA || WITCH;
    ctx.fillRect(-1.0, 0, 2.0, LEG);
    ctx.fillStyle = sh.stripeB || WITCH_L;
    for (let y = 1.4; y < LEG; y += 2.8) ctx.fillRect(-1.0, y, 2.0, 1.3);
    ctx.restore();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.rect(-1.0, 0, 2.0, LEG);
    ctx.stroke();
    ctx.restore();
    return;
  }

  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.8;
  ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, LEG); ctx.stroke();
  ctx.restore();
}

/* Both legs at once. Ends just above the floor with the flukes spread, so the
   figure still has a footprint the board can stand it on. */
function drawTail(ctx, sh) {
  ctx.save();
  ctx.lineJoin = "round";
  ctx.lineCap = "round";

  /* A ghost has no legs at all -- it trails off. Same slot and the same
     "one shape instead of two legs" idea as the mermaid, which is why it
     lives in here rather than in a branch of its own. */
  /* Medusa. Coiled rather than tapering -- a straight cone would be the
     mermaid tail in green, and the two would be indistinguishable at the
     size these are actually seen. */
  if (sh.coil) {
    ctx.fillStyle = sh.upper;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-2.8, HIP - 1);
    ctx.quadraticCurveTo(-5.4, HIP + 5, -3.2, HIP + 9);
    ctx.quadraticCurveTo(0.6, HIP + 12.2, 5.6, HIP + 11.8);
    ctx.quadraticCurveTo(8.2, HIP + 11.4, 7.6, HIP + 13.6);
    ctx.quadraticCurveTo(3.0, HIP + 15.2, -3.4, HIP + 14.2);
    ctx.quadraticCurveTo(-7.4, HIP + 12.0, -6.0, HIP + 6.0);
    ctx.quadraticCurveTo(-4.6, HIP + 1.0, 2.8, HIP - 1);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.sole;                  // belly scales along the coil
    ctx.strokeStyle = sh.sole;
    ctx.lineWidth = 0.6;
    [[-3.0, HIP + 3.0], [-1.0, HIP + 7.5], [2.6, HIP + 11.0]].forEach(([sx, sy]) => {
      ctx.beginPath();
      ctx.moveTo(sx - 1.6, sy); ctx.quadraticCurveTo(sx, sy + 1.4, sx + 1.6, sy);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (sh.wisp) {
    ctx.fillStyle = sh.upper;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    const tip = HIP + LEG - 1.0;
    ctx.beginPath();
    ctx.moveTo(-4.4, HIP - 1);
    ctx.quadraticCurveTo(-6.4, HIP + 7, -4.8, tip);
    ctx.lineTo(-2.6, tip - 2.2);              // a torn, drifting edge
    ctx.lineTo(-0.6, tip + 0.4);
    ctx.lineTo(1.6, tip - 2.4);
    ctx.lineTo(3.6, tip - 0.2);
    ctx.quadraticCurveTo(6.4, HIP + 7, 4.4, HIP - 1);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = sh.sole;
    ctx.lineWidth = 0.6;
    [-1.8, 1.8].forEach((fx) => {
      ctx.beginPath();
      ctx.moveTo(fx, HIP + 2);
      ctx.quadraticCurveTo(fx * 1.4, HIP + 7, fx * 1.2, tip - 2.6);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }
  ctx.fillStyle = sh.upper;
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.2;

  const tip = HIP + LEG - 2.5;
  ctx.beginPath();
  ctx.moveTo(-2.8, HIP - 1);
  ctx.quadraticCurveTo(-4.2, HIP + 6, -1.5, tip);
  ctx.lineTo(1.5, tip);
  ctx.quadraticCurveTo(4.2, HIP + 6, 2.8, HIP - 1);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();

  // flukes
  ctx.fillStyle = sh.sole;
  ctx.beginPath();
  ctx.moveTo(0, tip - 1.5);
  ctx.quadraticCurveTo(-7.5, tip - 3.5, -6.5, tip + 2.5);
  ctx.quadraticCurveTo(-3, tip + 1.2, 0, tip + 0.6);
  ctx.quadraticCurveTo(3, tip + 1.2, 6.5, tip + 2.5);
  ctx.quadraticCurveTo(7.5, tip - 3.5, 0, tip - 1.5);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();

  // two scale rows, enough to read as scales and no more
  ctx.strokeStyle = sh.sole;
  ctx.lineWidth = 0.7;
  [HIP + 3, HIP + 7.5].forEach((y) => {
    ctx.beginPath();
    ctx.moveTo(-2.6, y);
    ctx.quadraticCurveTo(0, y + 1.6, 2.6, y);
    ctx.stroke();
  });
  ctx.restore();
}

/* Drawn at the ankle, sole resting on y=0, toe pointing along `dir`. */
function drawShoe(ctx, id, dir = 1) {
  const sh = shoeOf(id);
  ctx.save();
  ctx.scale(dir, 1);
  ctx.lineWidth = 1.1;
  ctx.strokeStyle = INK;
  ctx.lineJoin = "round";
  ctx.lineCap = "round";

  /* The leg styles that bring their own footwear. Each one returns; the
     sneaker body below is only for the six shoe brands. */
  if (sh.cut === "robot") {
    ctx.fillStyle = sh.sole;                       // a flat servo foot
    ctx.beginPath();
    ctx.moveTo(-2.4, -1.6);
    ctx.lineTo(3.0, -1.6);
    ctx.lineTo(4.6, 0.4);
    ctx.lineTo(-2.4, 0.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.upper;
    ctx.fillRect(-1.8, -1.2, 3.6, 0.9);
    ctx.fillStyle = sh.accent;                     // toe light
    ctx.beginPath(); ctx.arc(3.4, -0.5, 0.5, 0, Math.PI * 2); ctx.fill();
    ctx.restore();
    return;
  }

  if (sh.cut === "bone") {
    ctx.fillStyle = sh.upper;                      // a bare bony foot
    ctx.beginPath();
    ctx.moveTo(-1.9, -1.4);
    ctx.quadraticCurveTo(-2.3, 0.4, -0.6, 0.4);
    ctx.lineTo(4.4, 0.4);
    ctx.quadraticCurveTo(4.6, -0.8, 2.6, -1.2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = sh.accent;                   // three toe bones
    ctx.lineWidth = 0.6;
    [1.6, 2.6, 3.6].forEach((tx) => {
      ctx.beginPath(); ctx.moveTo(tx, -0.6); ctx.lineTo(tx, 0.2); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (sh.cut === "pointy") {
    ctx.fillStyle = sh.upper;                      // a witch's curled boot
    ctx.beginPath();
    ctx.moveTo(-2.4, -4.8);
    ctx.lineTo(1.6, -4.8);
    ctx.lineTo(1.9, -1.6);
    ctx.quadraticCurveTo(6.4, -1.2, 5.6, 0.4);
    ctx.lineTo(-2.4, 0.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.sole;                       // a heel worth the name
    ctx.fillRect(-2.6, -0.3, 2.2, 0.9);
    ctx.fillStyle = sh.accent;                     // the buckle
    ctx.fillRect(-1.4, -3.9, 2.6, 1.1);
    ctx.fillStyle = sh.upper;
    ctx.fillRect(-0.7, -3.6, 1.1, 0.6);
    ctx.restore();
    return;
  }

  if (sh.cut === "boot") {
    ctx.fillStyle = sh.upper;                      // a plain hero boot
    ctx.beginPath();
    ctx.moveTo(-2.6, -5.2);
    ctx.lineTo(2.0, -5.2);
    ctx.lineTo(2.2, -1.4);
    ctx.lineTo(5.4, -1.0);
    ctx.lineTo(5.4, 0.4);
    ctx.lineTo(-2.6, 0.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-2.8, -0.5, 8.4, 0.9);
    ctx.fillStyle = sh.accent;                     // a band at the cuff
    ctx.fillRect(-2.6, -5.2, 4.6, 0.9);
    ctx.restore();
    return;
  }

  /*
     twice -- ink, then the colour inside it -- the same as the bone leg. */
  if (sh.cut === "talon") {
    const toes = () => {
      ctx.beginPath();
      ctx.moveTo(0, -0.2); ctx.lineTo(4.8, 0.2);
      ctx.moveTo(0, -0.2); ctx.lineTo(3.6, -1.9);
      ctx.moveTo(0, -0.2); ctx.lineTo(3.8, 1.0);
      ctx.moveTo(0, -0.2); ctx.lineTo(-2.2, 0.3);
      ctx.stroke();
    };
    ctx.strokeStyle = INK; ctx.lineWidth = 1.6; toes();
    ctx.strokeStyle = sh.upper; ctx.lineWidth = 0.7; toes();
    ctx.restore();
    return;
  }

  if (sh.cut === "hoof") {
    ctx.fillStyle = sh.sole;                       // a dark cloven hoof
    ctx.beginPath();
    ctx.moveTo(-1.8, -2.4); ctx.lineTo(2.2, -2.4);
    ctx.lineTo(3.2, 0.4);   ctx.lineTo(-2.0, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#2B1E16";
    ctx.lineWidth = 0.6;
    ctx.beginPath(); ctx.moveTo(0.9, -1.2); ctx.lineTo(1.1, 0.4); ctx.stroke();
    ctx.fillStyle = sh.accent;                     // a pale fetlock over it
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath(); ctx.ellipse(0.1, -2.6, 2.4, 0.9, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore();
    return;
  }

  if (sh.cut === "sabaton") {
    ctx.fillStyle = sh.upper;                 // an armoured foot, in plates
    ctx.beginPath();
    ctx.moveTo(-2.4, -2.0); ctx.lineTo(2.0, -2.0);
    ctx.lineTo(5.6, -0.6);  ctx.lineTo(5.6, 0.4);
    ctx.lineTo(-2.4, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = sh.sole;
    ctx.lineWidth = 0.5;
    [1.4, 2.8, 4.2].forEach((px) => {
      ctx.beginPath(); ctx.moveTo(px, -1.5); ctx.lineTo(px, 0.2); ctx.stroke();
    });
    ctx.restore(); return;
  }

  if (sh.cut === "furboot") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.6, -4.4); ctx.lineTo(2.2, -4.4);
    ctx.lineTo(2.4, -1.4);  ctx.lineTo(5.2, -1.0);
    ctx.lineTo(5.2, 0.4);   ctx.lineTo(-2.6, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    /* One band with a soft lower edge. Five stacked scallops turned the pair
       of boots into a stack of pancakes at figure size. */
    ctx.fillStyle = sh.accent;
    ctx.beginPath();
    ctx.moveTo(-2.9, -5.2);
    ctx.lineTo(2.5, -5.2);
    ctx.quadraticCurveTo(1.6, -3.6, 0.0, -3.9);
    ctx.quadraticCurveTo(-1.6, -4.2, -2.9, -3.5);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-2.8, -0.4, 8.2, 0.9);
    ctx.restore(); return;
  }

  if (sh.cut === "seaboot") {
    ctx.fillStyle = sh.upper;                 // a turned-down sea boot
    ctx.beginPath();
    ctx.moveTo(-2.6, -5.6); ctx.lineTo(2.4, -5.6);
    ctx.lineTo(2.4, -1.4);  ctx.lineTo(5.8, -1.0);
    ctx.lineTo(5.8, 0.4);   ctx.lineTo(-2.6, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.accent;
    ctx.beginPath();
    ctx.moveTo(-3.0, -5.6); ctx.lineTo(3.0, -5.6);
    ctx.lineTo(2.6, -3.6);  ctx.lineTo(-2.8, -3.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.restore(); return;
  }

  if (sh.cut === "moonboot") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.8, -3.6); ctx.lineTo(2.6, -3.6);
    ctx.lineTo(3.0, -1.4);  ctx.lineTo(5.8, -1.0);
    ctx.lineTo(6.0, 0.4);   ctx.lineTo(-2.8, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.sole;                  // a deep tread, for the regolith
    ctx.fillRect(-3.0, -1.0, 9.2, 1.4);
    ctx.strokeStyle = "#5C6270";
    ctx.lineWidth = 0.5;
    [-1.4, 0.6, 2.6, 4.6].forEach((tx) => {
      ctx.beginPath(); ctx.moveTo(tx, -0.9); ctx.lineTo(tx, 0.3); ctx.stroke();
    });
    ctx.fillStyle = sh.accent;
    ctx.fillRect(-2.8, -3.4, 5.4, 0.8);
    ctx.restore(); return;
  }

  if (sh.cut === "leadboot") {
    ctx.fillStyle = sh.sole;                  // brass and weight, no elegance
    ctx.beginPath();
    ctx.moveTo(-2.8, -3.0); ctx.lineTo(3.0, -3.0);
    ctx.lineTo(5.4, -0.8);  ctx.lineTo(5.4, 0.4);
    ctx.lineTo(-2.8, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.upper;
    ctx.fillRect(-2.4, -3.0, 5.0, 1.3);
    ctx.fillStyle = "#8A6B22";
    [-1.6, 0.4, 2.4].forEach((bx) => {
      ctx.beginPath(); ctx.arc(bx, -0.6, 0.45, 0, Math.PI * 2); ctx.fill();
    });
    ctx.restore(); return;
  }

  if (sh.cut === "tabi") {
    ctx.fillStyle = sh.upper;                 // split toe, which is the tell
    ctx.beginPath();
    ctx.moveTo(-2.2, -2.6); ctx.lineTo(1.8, -2.6);
    ctx.lineTo(4.8, -0.8);  ctx.lineTo(4.8, 0.4);
    ctx.lineTo(-2.2, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = sh.accent;
    ctx.lineWidth = 0.6;
    ctx.beginPath(); ctx.moveTo(3.4, -0.6); ctx.lineTo(3.2, 0.3); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(-2.2, -1.6); ctx.lineTo(1.6, -1.6); ctx.stroke();
    ctx.restore(); return;
  }

  if (sh.cut === "highboot") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.6, -6.4); ctx.lineTo(2.2, -6.4);
    ctx.lineTo(2.4, -1.2);  ctx.lineTo(5.4, -0.8);
    ctx.lineTo(5.4, 0.4);   ctx.lineTo(-2.6, 0.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = sh.accent;              // lacing up the front
    ctx.lineWidth = 0.5;
    [-5.4, -4.0, -2.6].forEach((ly) => {
      ctx.beginPath(); ctx.moveTo(-1.8, ly); ctx.lineTo(1.6, ly + 0.7); ctx.stroke();
    });
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-2.8, -0.4, 8.4, 0.9);
    ctx.restore(); return;
  }

  if (sh.cut === "bigshoe") {
    ctx.fillStyle = sh.upper;                 // the joke is the length
    ctx.beginPath();
    ctx.moveTo(-3.0, -2.4);
    ctx.quadraticCurveTo(-3.6, 0.4, -1.6, 0.4);
    ctx.lineTo(9.8, 0.4);
    ctx.quadraticCurveTo(11.0, -1.2, 8.0, -2.0);
    ctx.lineTo(1.6, -2.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-3.2, -0.5, 13.4, 1.0);
    ctx.fillStyle = sh.accent;                // and a pompom on the toe
    ctx.beginPath(); ctx.arc(8.6, -2.6, 1.3, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore(); return;
  }

  if (sh.cut === "curl") {
    ctx.fillStyle = sh.upper;                 // a toe that curls back on itself
    ctx.beginPath();
    ctx.moveTo(-2.4, -2.2);
    ctx.quadraticCurveTo(-2.8, 0.4, -1.0, 0.4);
    ctx.lineTo(5.0, 0.4);
    ctx.quadraticCurveTo(8.0, -0.4, 6.2, -2.8);
    ctx.quadraticCurveTo(5.0, -4.0, 4.0, -2.8);
    ctx.quadraticCurveTo(5.0, -2.6, 5.0, -1.4);
    ctx.quadraticCurveTo(4.2, -1.0, 1.8, -1.6);
    ctx.lineTo(1.6, -2.2);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.accent;                // a bell on the tip
    ctx.beginPath(); ctx.arc(5.1, -3.5, 0.85, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore(); return;
  }

  if (sh.cut === "platform") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.8, -2.6); ctx.lineTo(2.4, -2.6);
    ctx.lineTo(5.6, -1.6);  ctx.lineTo(5.6, -0.6);
    ctx.lineTo(-2.8, -0.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.sole;                  // the platform, which is the point
    ctx.beginPath(); ctx.rect(-3.0, -0.8, 8.8, 1.6);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = sh.accent;
    ctx.fillRect(-3.0, -0.2, 8.8, 0.4);
    ctx.restore(); return;
  }

  if (sh.cut === "dress") {
    ctx.fillStyle = sh.upper;                 // a plain polished shoe
    ctx.beginPath();
    ctx.moveTo(-2.4, -1.9);
    ctx.quadraticCurveTo(-2.8, 0.4, -1.2, 0.4);
    ctx.lineTo(5.2, 0.4);
    ctx.quadraticCurveTo(5.6, -1.2, 2.2, -1.8);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.accent;                // one highlight, for the shine
    ctx.beginPath();
    ctx.ellipse(2.6, -0.9, 1.3, 0.35, -0.12, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
    return;
  }

  if (sh.cut === "wrapfoot") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.2, -1.6);
    ctx.quadraticCurveTo(-2.6, 0.4, -1.0, 0.4);
    ctx.lineTo(4.6, 0.4);
    ctx.quadraticCurveTo(5.0, -1.0, 2.2, -1.5);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = sh.sole;
    ctx.lineWidth = 0.5;
    [0.4, 2.0, 3.4].forEach((wx) => {
      ctx.beginPath(); ctx.moveTo(wx, -1.5); ctx.lineTo(wx - 0.5, 0.3); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (sh.cut === "paw") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.2, -1.8);
    ctx.quadraticCurveTo(-2.8, 0.4, -1.0, 0.4);
    ctx.lineTo(4.8, 0.4);
    ctx.quadraticCurveTo(5.4, -1.4, 2.0, -1.8);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = sh.accent;              // claws
    ctx.lineWidth = 0.7;
    ctx.lineCap = "round";
    [3.0, 4.0, 5.0].forEach((cx) => {
      ctx.beginPath();
      ctx.moveTo(cx, 0.2); ctx.lineTo(cx + 0.9, -0.9);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (sh.cut === "buckle") {
    ctx.fillStyle = sh.upper;                 // a courtly buckled shoe
    ctx.beginPath();
    ctx.moveTo(-2.4, -2.2);
    ctx.quadraticCurveTo(-2.8, 0.4, -1.2, 0.4);
    ctx.lineTo(4.8, 0.4);
    ctx.quadraticCurveTo(5.4, -1.4, 2.4, -2.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-2.6, -0.2, 2.0, 1.0);       // a small block heel
    ctx.fillStyle = sh.accent;                // the buckle
    ctx.fillRect(0.4, -2.0, 1.8, 1.2);
    ctx.restore();
    return;
  }

  if (sh.cut === "clodhopper") {
    ctx.fillStyle = sh.upper;                 // a heavy field boot
    ctx.beginPath();
    ctx.moveTo(-2.6, -4.2);
    ctx.lineTo(2.2, -4.2);
    ctx.lineTo(2.4, -1.2);
    ctx.lineTo(5.2, -0.8);
    ctx.lineTo(5.2, 0.4);
    ctx.lineTo(-2.6, 0.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.sole;
    ctx.fillRect(-2.8, -0.6, 8.2, 1.0);
    ctx.strokeStyle = sh.accent;              // straw out of the top
    ctx.lineWidth = 0.6;
    [[-1.4, -4.2, -2.4, -6.0], [0.6, -4.2, 1.0, -6.2]].forEach(([x1, y1, x2, y2]) => {
      ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
    });
    ctx.strokeStyle = INK;
    ctx.restore();
    return;
  }

  if (sh.cut === "clog") {
    ctx.fillStyle = sh.upper;
    ctx.beginPath();
    ctx.moveTo(-2.6, 0.4);
    ctx.lineTo(-2.6, -3.4);
    ctx.lineTo(1.4, -4.2);
    ctx.lineTo(4.6, -2.2);
    ctx.lineTo(5.2, 0.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = sh.sole;                 // moulded footbed edge
    ctx.fillRect(-2.6, -0.5, 7.8, 0.9);
    ctx.fillStyle = sh.accent;               // the holes
    [[0.2, -3.1], [2, -2.7], [3.4, -2.1]].forEach(([hx, hy]) => {
      ctx.beginPath();
      ctx.arc(hx, hy, 0.5, 0, Math.PI * 2);
      ctx.fill();
    });
    ctx.restore();
    return;
  }

  const high = sh.cut === "high";
  const chunky = sh.cut === "chunky";
  const collar = high ? -6 : chunky ? -5.4 : -4.4;
  const soleTop = chunky ? -2.3 : -1.2;
  const toe = chunky ? 6.4 : 5.6;

  // upper: heel collar, dip at the instep, then a low toe box
  ctx.fillStyle = sh.upper;
  ctx.beginPath();
  ctx.moveTo(-2.6, soleTop);
  ctx.lineTo(-2.6, collar);
  ctx.lineTo(-0.4, collar + 0.3);
  ctx.lineTo(1.4, collar + 1.9);
  ctx.lineTo(toe - 1.4, soleTop - 1.5);
  ctx.lineTo(toe - 0.7, soleTop - 0.9);
  ctx.lineTo(toe - 0.7, soleTop);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();

  // sole, kicking up slightly at the toe
  ctx.fillStyle = sh.sole;
  ctx.beginPath();
  ctx.moveTo(-2.9, soleTop);
  ctx.lineTo(toe, soleTop - 0.5);
  ctx.lineTo(toe - 0.5, 0.5);
  ctx.lineTo(-2.9, 0.5);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();

  drawShoeMark(ctx, sh, { collar, soleTop, toe });
  ctx.restore();
}

/* The house mark on the flank — always a shape of our own. */
function drawShoeMark(ctx, sh, g) {
  ctx.strokeStyle = sh.accent;
  ctx.fillStyle = sh.accent;
  ctx.lineWidth = 1.1;

  if (sh.mark === "check") {
    // a check, on backwards, kicking up at the wrong end
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(4.2, g.collar + 2.4);
    ctx.lineTo(0.9, g.soleTop - 0.5);
    ctx.lineTo(-1.2, g.soleTop - 1.6);
    ctx.stroke();
  } else if (sh.mark === "stripes") {
    // four of them. one better than the competition
    ctx.lineWidth = 0.6;
    for (let i = 0; i < 4; i++) {
      ctx.beginPath();
      ctx.moveTo(0.2 + i * 1.25, g.soleTop - 0.5);
      ctx.lineTo(1.1 + i * 1.25, g.collar + 2.6);
      ctx.stroke();
    }
  } else if (sh.mark === "wing") {
    ctx.lineWidth = 1;                        // ankle flash
    ctx.beginPath();
    ctx.moveTo(-1.8, g.collar + 1.5);
    ctx.lineTo(1.4, g.collar + 1);
    ctx.stroke();
    ctx.beginPath();                          // heel tab
    ctx.arc(3, g.soleTop - 1.4, 0.7, 0, Math.PI * 2);
    ctx.fill();
  } else if (sh.mark === "midsole") {
    ctx.lineWidth = 0.8;                      // stacked foam, visible seam
    ctx.beginPath();
    ctx.moveTo(-2.7, g.soleTop + 1.3);
    ctx.lineTo(g.toe - 0.5, g.soleTop + 0.9);
    ctx.stroke();
    ctx.beginPath();                          // second stack line
    ctx.moveTo(-2.7, g.soleTop + 2.5);
    ctx.lineTo(g.toe - 0.5, g.soleTop + 2.1);
    ctx.stroke();
    ctx.beginPath();                          // suede overlay at the heel
    ctx.moveTo(-2.5, g.collar + 1.1);
    ctx.lineTo(0.6, g.collar + 1.6);
    ctx.lineTo(0.2, g.soleTop - 0.4);
    ctx.stroke();
  } else if (sh.mark === "toecap") {
    ctx.beginPath();                          // rubber toe cap
    ctx.moveTo(2.6, g.soleTop - 2.4);
    ctx.lineTo(g.toe - 0.7, g.soleTop - 0.9);
    ctx.lineTo(g.toe - 0.7, g.soleTop);
    ctx.lineTo(2.4, g.soleTop);
    ctx.closePath();
    ctx.fill();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.stroke();
    ctx.strokeStyle = sh.accent;              // foxing stripe
    ctx.lineWidth = 0.7;
    ctx.beginPath();
    ctx.moveTo(-2.5, g.soleTop - 0.4);
    ctx.lineTo(2.4, g.soleTop - 0.6);
    ctx.stroke();
    ctx.fillStyle = sh.accent;                // ankle patch
    ctx.beginPath();
    ctx.arc(-0.8, g.collar + 2.1, 0.9, 0, Math.PI * 2);
    ctx.fill();
  }
}

/* ---- Build ---------------------------------------------------------------
   Drawn between HIP and SHOULDER, over the torso stroke. Both shapes are the
   same trapezoid at different heights; there is no third geometry hiding in
   here, and there does not need to be — at this size the only readable
   difference between a dress and a skirt is where it starts. */
function drawBuild(ctx, build) {
  const b = buildOf(build);
  if (b.shape === "none") return;

  /*
     The fan sits behind everything: drawn first, round a point behind the
     hip, and the plump body goes over it, so the torso line is replaced
     rather than crossed. Seven feathers; more turned into a striped disc. */
  if (b.shape === "turkeyfan") {
    const C = SEASON_C;
    ctx.save();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.lineJoin = "round";
    const cx = -2.2, cy = HIP - 2.0, R = 12.5;
    const cols = [C.featherA, C.featherB, C.featherC, C.featherD];
    for (let i = 0; i < 7; i++) {
      const a0 = Math.PI * (1.02 + i * 0.13), a1 = a0 + Math.PI * 0.13, am = (a0 + a1) / 2;
      ctx.fillStyle = cols[i % cols.length];
      ctx.beginPath();
      ctx.moveTo(cx, cy);
      ctx.lineTo(cx + Math.cos(a0) * R * 0.92, cy + Math.sin(a0) * R * 0.92);
      ctx.quadraticCurveTo(cx + Math.cos(am) * R * 1.14, cy + Math.sin(am) * R * 1.14,
                           cx + Math.cos(a1) * R * 0.92, cy + Math.sin(a1) * R * 0.92);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
    }
    ctx.strokeStyle = C.cream;                // one pale band across the fan
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(cx, cy, R * 0.74, Math.PI * 1.05, Math.PI * 1.92); ctx.stroke();
    ctx.fillStyle = b.hex;                    // the body, round and pleased
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.ellipse(0.4, SHOULDER + 5.6, 4.6, 6.4, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = C.turkeyD;                // a folded wing
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.ellipse(-0.8, SHOULDER + 6.6, 2.3, 3.8, 0.3, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore();
    return;
  }

  /* A wrap at the neck, one end down the front and one blowing out behind.
     The loose end behind is what makes it a scarf and not a collar. */
  if (b.shape === "scarf") {
    ctx.save();
    ctx.lineJoin = "round";
    if (b.coat) torsoBox(ctx, b.coat, 3.6, 4.2, SHOULDER + 1.0, HIP + 1.6);
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    const len = b.long ? 11.5 : 8.6;
    ctx.beginPath();                          // the end behind
    ctx.moveTo(-3.0, SHOULDER - 1.0);
    ctx.quadraticCurveTo(-6.4, SHOULDER - 0.4, -8.6, SHOULDER + 2.0);
    ctx.lineTo(-7.4, SHOULDER + 3.6);
    ctx.quadraticCurveTo(-5.4, SHOULDER + 1.4, -2.8, SHOULDER + 1.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.beginPath();                          // the end down the front
    ctx.moveTo(0.8, SHOULDER + 0.4);
    ctx.lineTo(3.4, SHOULDER + 0.2);
    ctx.lineTo(3.1, SHOULDER + len);
    ctx.lineTo(0.7, SHOULDER + len + 0.3);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    if (b.stripe) {
      ctx.fillStyle = b.stripe;
      for (let y = SHOULDER + 2.6; y < SHOULDER + len - 1; y += 2.8) ctx.fillRect(0.9, y, 2.3, 1.1);
      ctx.fillRect(-7.0, SHOULDER + 1.0, 1.2, 1.4);
    }
    ctx.strokeStyle = b.stripe || b.hex;      // fringe
    ctx.lineWidth = 0.5;
    ctx.beginPath();
    [1.1, 1.9, 2.7].forEach((fx) => { ctx.moveTo(fx, SHOULDER + len + 0.3); ctx.lineTo(fx, SHOULDER + len + 1.6); });
    ctx.stroke();
    ctx.fillStyle = b.hex;                    // the wrap, over both ends
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(-3.8, SHOULDER - 1.8);
    ctx.quadraticCurveTo(0, SHOULDER - 0.2, 3.8, SHOULDER - 1.8);
    ctx.lineTo(4.0, SHOULDER + 0.8);
    ctx.quadraticCurveTo(0, SHOULDER + 2.6, -4.0, SHOULDER + 0.8);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    if (b.stripe) {
      ctx.strokeStyle = b.stripe;
      ctx.lineWidth = 0.8;
      ctx.beginPath(); ctx.moveTo(-1.2, SHOULDER - 0.6); ctx.lineTo(-1.0, SHOULDER + 1.6);
      ctx.moveTo(1.6, SHOULDER - 0.7); ctx.lineTo(1.8, SHOULDER + 1.5); ctx.stroke();
    }
    ctx.restore();
    return;
  }

  if (b.shape === "reindeer") {
    const C = SEASON_C;
    ctx.save();
    ctx.fillStyle = C.antler;                 // a white tail, behind
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.ellipse(-4.4, HIP - 0.6, 1.6, 1.1, -0.4, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    torsoBox(ctx, b.hex, 3.8, 3.6, SHOULDER + 1.0, HIP + 1.2);
    ctx.fillStyle = C.antler;                 // a pale chest
    ctx.lineWidth = 0.8;
    ctx.beginPath(); ctx.ellipse(1.0, SHOULDER + 4.6, 1.9, 3.0, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = C.berry;                // a harness strap, with bells on
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.moveTo(-3.7, SHOULDER + 2.0); ctx.lineTo(3.6, SHOULDER + 6.2); ctx.stroke();
    ctx.fillStyle = GOLD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.6;
    [[-1.6, SHOULDER + 3.3], [0.6, SHOULDER + 4.5], [2.6, SHOULDER + 5.7]].forEach(([bx, by]) => {
      ctx.beginPath(); ctx.arc(bx, by + 0.7, 0.8, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  /* ---- Capes and the tutu ------------------------------------------------
     -x is BEHIND the figure: drawFigure applies the facing flip before this
     runs, so cloth drawn to the left always trails whichever way it is
     looking. Drawn behind rather than over the torso on purpose -- a cape
     laid across the chest reads as a figure facing away from you. */
  if (b.shape === "cape" || b.shape === "cloak") {
    const long = b.shape === "cloak";
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.lineJoin = "round";
    const hem = long ? HIP + 12 : HIP + 6;
    ctx.beginPath();
    ctx.moveTo(-0.6, SHOULDER - 1);
    ctx.quadraticCurveTo(-6.2, HIP - 6, -7.4, hem);
    if (long) {
      // a ragged hem, three notches, for the witch
      ctx.lineTo(-5.2, hem - 2.2);
      ctx.lineTo(-3.6, hem + 0.6);
      ctx.lineTo(-2.0, hem - 2.4);
      ctx.lineTo(-0.4, hem + 0.2);
    } else {
      ctx.lineTo(-1.0, hem - 0.6);
    }
    ctx.quadraticCurveTo(-1.6, HIP - 4, -0.6, SHOULDER - 1);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // the collar, the bit that says it is fastened rather than draped
    ctx.beginPath();
    ctx.moveTo(-3.4, SHOULDER - 1.4);
    ctx.quadraticCurveTo(0, SHOULDER - 3.2, 2.2, SHOULDER - 1.0);
    ctx.quadraticCurveTo(0, SHOULDER + 0.4, -3.4, SHOULDER - 1.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.restore();
    return;
  }

  /* A plain torso block, which six of these are variations on. Returns the
     path so a caller can add to it rather than redrawing the outline. */
  function torsoBox(ctx, hex, topHalf, botHalf, yTop, yBot) {
    ctx.fillStyle = hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();
    ctx.moveTo(-topHalf, yTop);
    ctx.lineTo(topHalf, yTop);
    ctx.lineTo(botHalf, yBot);
    ctx.lineTo(-botHalf, yBot);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
  }

  if (b.shape === "starrobe") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();                          // a robe to the floor
    ctx.moveTo(-3.4, SHOULDER + 1.2);
    ctx.lineTo(3.4, SHOULDER + 1.2);
    ctx.lineTo(7.0, HIP + 13);
    ctx.lineTo(-7.0, HIP + 13);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // three stars and a moon
    star(ctx, -3.2, HIP - 3.0, 1.4, 0.6, 5); ctx.fill();
    star(ctx,  2.8, HIP + 2.0, 1.2, 0.5, 5); ctx.fill();
    star(ctx, -1.0, HIP + 7.0, 1.1, 0.45, 5); ctx.fill();
    ctx.restore();
    return;
  }

  if (b.shape === "plate") {
    ctx.save();
    torsoBox(ctx, b.hex, 4.0, 3.6, SHOULDER + 1.2, HIP + 1.0);
    ctx.strokeStyle = "#E8EAF0";              // a centre ridge and two bands
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(0, SHOULDER + 2.0); ctx.lineTo(0, HIP);
    ctx.stroke();
    ctx.strokeStyle = STEEL_D;
    ctx.lineWidth = 0.7;
    [SHOULDER + 5.4, SHOULDER + 8.0].forEach((y) => {
      ctx.beginPath();
      ctx.moveTo(-3.8, y); ctx.quadraticCurveTo(0, y + 1.2, 3.8, y);
      ctx.stroke();
    });
    ctx.fillStyle = b.hex;                    // pauldrons
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    [-4.6, 4.6].forEach((px) => {
      ctx.beginPath();
      ctx.ellipse(px, SHOULDER + 1.6, 2.2, 1.6, 0, Math.PI, Math.PI * 2);
      ctx.closePath(); ctx.fill(); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (b.shape === "furs") {
    ctx.save();
    torsoBox(ctx, b.hex, 3.8, 3.4, SHOULDER + 2.2, HIP + 1.4);
    ctx.fillStyle = "#D8CBB0";                // a pelt over one shoulder
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-4.8, SHOULDER + 0.6);
    ctx.quadraticCurveTo(-1.0, SHOULDER + 4.0, 2.8, SHOULDER + 8.0);
    ctx.quadraticCurveTo(0.4, SHOULDER + 9.2, -1.6, SHOULDER + 7.0);
    ctx.quadraticCurveTo(-4.6, SHOULDER + 3.6, -6.0, SHOULDER + 2.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = FUR_D;                  // a belt
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.moveTo(-3.6, HIP - 2.0); ctx.lineTo(3.6, HIP - 2.0); ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "chiton") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // one shoulder, draped
    ctx.moveTo(-4.2, SHOULDER + 0.6);
    ctx.lineTo(1.6, SHOULDER + 3.2);
    ctx.lineTo(4.6, HIP + 3.0);
    ctx.lineTo(-5.0, HIP + 3.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#C9BFA6";              // folds
    ctx.lineWidth = 0.6;
    [-2.4, 0.4, 2.6].forEach((fx) => {
      ctx.beginPath();
      ctx.moveTo(fx * 0.5, SHOULDER + 4.0);
      ctx.lineTo(fx, HIP + 2.4);
      ctx.stroke();
    });
    ctx.fillStyle = GOLD;                     // a clasp at the shoulder
    ctx.beginPath(); ctx.arc(-4.0, SHOULDER + 1.2, 1.0, 0, Math.PI * 2); ctx.fill();
    ctx.restore();
    return;
  }

  if (b.shape === "piratecoat") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // a long coat, open at the front
    ctx.moveTo(-4.0, SHOULDER + 1.0);
    ctx.lineTo(4.0, SHOULDER + 1.0);
    ctx.lineTo(5.6, HIP + 7.0);
    ctx.lineTo(1.2, HIP + 7.0);
    ctx.lineTo(1.2, HIP - 1.0);
    ctx.lineTo(-1.2, HIP - 1.0);
    ctx.lineTo(-1.2, HIP + 7.0);
    ctx.lineTo(-5.6, HIP + 7.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#E8DFC6";                // cuffs and a sash
    ctx.fillRect(-4.6, SHOULDER + 1.0, 1.6, 2.2);
    ctx.fillRect(3.0, SHOULDER + 1.0, 1.6, 2.2);
    ctx.fillStyle = GOLD;
    ctx.beginPath();
    ctx.moveTo(-4.4, HIP - 3.4); ctx.lineTo(4.4, HIP - 4.6);
    ctx.lineTo(4.6, HIP - 2.6); ctx.lineTo(-4.2, HIP - 1.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "spacesuit" || b.shape === "divesuit") {
    const space = b.shape === "spacesuit";
    ctx.save();
    torsoBox(ctx, b.hex, 4.2, 3.8, SHOULDER + 1.2, HIP + 1.6);
    if (space) {
      ctx.fillStyle = "#9AA0AE";              // a chest pack
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.8;
      ctx.beginPath(); ctx.rect(-2.4, SHOULDER + 3.4, 4.8, 3.4);
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = VISOR;
      ctx.beginPath(); ctx.arc(-1.1, SHOULDER + 5.1, 0.6, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = "#5FCFA8";
      ctx.beginPath(); ctx.arc(1.0, SHOULDER + 5.1, 0.6, 0, Math.PI * 2); ctx.fill();
      ctx.strokeStyle = "#9AA0AE";            // ribbed joints
      ctx.lineWidth = 0.6;
      [HIP - 2.6, HIP - 1.2].forEach((y) => {
        ctx.beginPath(); ctx.moveTo(-3.9, y); ctx.lineTo(3.9, y); ctx.stroke();
      });
    } else {
      ctx.fillStyle = BRASS_D;                // the helmet's collar plate
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.9;
      ctx.beginPath();
      ctx.ellipse(0, SHOULDER + 1.4, 5.2, 1.5, 0, 0, Math.PI * 2);
      ctx.fill(); ctx.stroke();
      ctx.strokeStyle = "#6B6858";            // weighted seams
      ctx.lineWidth = 0.6;
      [SHOULDER + 5.0, SHOULDER + 8.0].forEach((y) => {
        ctx.beginPath(); ctx.moveTo(-3.8, y); ctx.lineTo(3.8, y); ctx.stroke();
      });
    }
    ctx.restore();
    return;
  }

  if (b.shape === "gi") {
    ctx.save();
    torsoBox(ctx, b.hex, 3.8, 3.4, SHOULDER + 1.2, HIP + 1.2);
    ctx.strokeStyle = "#39415A";              // a crossed front
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-3.4, SHOULDER + 1.6); ctx.lineTo(1.4, HIP - 1.0);
    ctx.moveTo(3.4, SHOULDER + 1.6);  ctx.lineTo(-1.4, HIP - 1.0);
    ctx.stroke();
    ctx.fillStyle = "#39415A";                // a belt, tied off to one side
    ctx.fillRect(-3.6, HIP - 1.6, 7.2, 1.5);
    ctx.strokeStyle = "#39415A";
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(1.6, HIP - 0.2); ctx.lineTo(2.4, HIP + 3.0);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "singlet") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // a singlet, straps and all
    ctx.moveTo(-3.6, SHOULDER + 1.0);
    ctx.lineTo(-1.6, SHOULDER + 1.0);
    ctx.lineTo(0, SHOULDER + 3.2);
    ctx.lineTo(1.6, SHOULDER + 1.0);
    ctx.lineTo(3.6, SHOULDER + 1.0);
    ctx.lineTo(3.4, HIP + 2.0);
    ctx.lineTo(-3.4, HIP + 2.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // a belt worth defending
    ctx.beginPath(); ctx.rect(-3.5, HIP - 2.2, 7.0, 2.0);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#8E1B28";
    ctx.beginPath(); ctx.arc(0, HIP - 1.2, 0.9, 0, Math.PI * 2); ctx.fill();
    ctx.restore();
    return;
  }

  if (b.shape === "ruffle" || b.shape === "motley") {
    const jest = b.shape === "motley";
    ctx.save();
    torsoBox(ctx, b.hex, 3.6, 3.4, SHOULDER + 2.6, HIP + 1.4);
    if (jest) {
      ctx.save();                             // half the tunic in the second
      ctx.beginPath();                        // colour -- that IS motley
      ctx.rect(0, SHOULDER + 2.6, 4.0, (HIP + 1.4) - (SHOULDER + 2.6));
      ctx.clip();
      ctx.fillStyle = b.band;
      ctx.fillRect(0, SHOULDER + 2.6, 4.0, 14);
      ctx.restore();
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.9;
      ctx.beginPath();
      ctx.moveTo(0, SHOULDER + 2.6); ctx.lineTo(0, HIP + 1.4);
      ctx.stroke();
    }
    ctx.fillStyle = jest ? b.band : "#F4EEE2"; // the ruff at the neck
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    for (let i = 0; i <= 6; i++) {
      const x = -5.4 + i * 1.8;
      ctx.moveTo(x, SHOULDER + 2.6);
      ctx.arc(x - 0.9, SHOULDER + 2.6, 0.95, 0, Math.PI);
    }
    ctx.fill(); ctx.stroke();
    if (!jest) {
      ctx.fillStyle = "#F2C94C";              // three buttons
      [SHOULDER + 5.4, SHOULDER + 7.4, SHOULDER + 9.4].forEach((y) => {
        ctx.beginPath(); ctx.arc(0, y, 0.75, 0, Math.PI * 2); ctx.fill();
      });
    }
    ctx.restore();
    return;
  }

  if (b.shape === "disco") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // an open shirt with a big collar
    ctx.moveTo(-3.8, SHOULDER + 1.2);
    ctx.lineTo(-1.0, SHOULDER + 1.2);
    ctx.lineTo(0, HIP - 4.0);
    ctx.lineTo(1.0, SHOULDER + 1.2);
    ctx.lineTo(3.8, SHOULDER + 1.2);
    ctx.lineTo(3.4, HIP + 1.0);
    ctx.lineTo(-3.4, HIP + 1.0);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    ctx.beginPath();                          // the collar, which is the point
    ctx.moveTo(-1.2, SHOULDER + 1.0);
    ctx.lineTo(-5.2, SHOULDER + 1.4);
    ctx.lineTo(-1.6, SHOULDER + 5.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.beginPath();
    ctx.moveTo(1.2, SHOULDER + 1.0);
    ctx.lineTo(5.2, SHOULDER + 1.4);
    ctx.lineTo(1.6, SHOULDER + 5.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // a medallion in the gap
    ctx.beginPath(); ctx.arc(0, SHOULDER + 6.4, 1.2, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "highcollar" || b.shape === "reaper") {
    const reaper = b.shape === "reaper";
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.lineJoin = "round";
    const hem = reaper ? HIP + 14 : HIP + 8;
    ctx.beginPath();                          // cloth, hanging backward
    ctx.moveTo(-0.6, SHOULDER - 2);
    ctx.quadraticCurveTo(reaper ? -8.4 : -6.6, HIP - 5, reaper ? -9.4 : -7.2, hem);
    if (reaper) {                             // a robe that pools on the floor
      ctx.lineTo(-6.4, hem - 2.0);
      ctx.lineTo(-4.0, hem + 0.4);
      ctx.lineTo(-1.6, hem - 2.2);
    }
    ctx.lineTo(-0.8, hem - 0.6);
    ctx.quadraticCurveTo(-1.8, HIP - 4, -0.6, SHOULDER - 2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    if (reaper) {
      ctx.beginPath();                        // and a front, because a reaper
      ctx.moveTo(-3.2, SHOULDER + 1.0);       // is a shape rather than a body
      ctx.lineTo(3.2, SHOULDER + 1.0);
      ctx.lineTo(4.6, hem - 1.0);
      ctx.lineTo(2.0, hem - 2.6);
      ctx.lineTo(-0.4, hem - 0.4);
      ctx.lineTo(-3.0, hem - 2.4);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
    } else {
      // The collar: two wings standing up behind the head, which is the
      // entire reason this reads as a vampire and not as a black cape.
      ctx.beginPath();
      ctx.moveTo(-1.0, SHOULDER - 1.0);
      ctx.lineTo(-5.6, SHOULDER - 9.0);
      ctx.lineTo(-2.4, SHOULDER - 2.6);
      ctx.closePath(); ctx.fill(); ctx.stroke();
      ctx.beginPath();
      ctx.moveTo(1.0, SHOULDER - 1.0);
      ctx.lineTo(5.6, SHOULDER - 9.0);
      ctx.lineTo(2.4, SHOULDER - 2.6);
      ctx.closePath(); ctx.fill(); ctx.stroke();
      ctx.fillStyle = VAMP_RED;               // the lining shows at the hem
      ctx.beginPath();
      ctx.moveTo(-7.2, hem);
      ctx.lineTo(-0.8, hem - 0.6);
      ctx.lineTo(-1.0, hem - 2.4);
      ctx.lineTo(-6.6, hem - 1.8);
      ctx.closePath(); ctx.fill(); ctx.stroke();
    }
    ctx.restore();
    return;
  }

  if (b.shape === "bandages") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();
    ctx.moveTo(-3.2, SHOULDER + 1.2);
    ctx.lineTo(3.2, SHOULDER + 1.2);
    ctx.lineTo(3.0, HIP + 1.0);
    ctx.lineTo(-3.0, HIP + 1.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.save();                               // wraps, clipped to the torso
    ctx.beginPath();
    ctx.rect(-3.2, SHOULDER + 1.2, 6.4, (HIP + 1.0) - (SHOULDER + 1.2));
    ctx.clip();
    ctx.strokeStyle = BANDAGE_D;
    ctx.lineWidth = 0.7;
    for (let i = 0; i < 6; i++) {
      const y = SHOULDER + 2.4 + i * 1.6;
      ctx.beginPath();
      ctx.moveTo(-4, y + (i % 2 ? 0.6 : -0.6));
      ctx.lineTo(4, y);
      ctx.stroke();
    }
    ctx.restore();
    ctx.strokeStyle = b.hex;                  // a loose end off the hip
    ctx.lineWidth = 1.4;
    ctx.lineCap = "round";
    ctx.beginPath();
    ctx.moveTo(2.8, HIP - 1.0);
    ctx.quadraticCurveTo(6.6, HIP + 1.0, 5.4, HIP + 5.4);
    ctx.stroke();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.5;
    ctx.stroke();
    ctx.restore();
    return;
  }

  /* A BDU blouse. The pattern is painted inside a clip of the blouse's own
     outline, then the outline is stroked again on top -- fill, clip, stroke,
     in that order, or the blobs eat the edge. */
  if (b.shape === "camo") {
    const [base, mid, dark, deep] = b.camo || CAMO_WOOD;
    const blouse = () => {
      ctx.beginPath();
      ctx.moveTo(-4.0, SHOULDER + 0.8);
      ctx.lineTo(4.0, SHOULDER + 0.8);
      ctx.lineTo(4.2, HIP + 1.0);
      ctx.lineTo(-4.2, HIP + 1.0);
      ctx.closePath();
    };
    ctx.save();
    blouse();
    ctx.fillStyle = base;
    ctx.fill();
    ctx.save();
    blouse();
    ctx.clip();
    [[mid,  -2.6, SHOULDER + 2.2, 2.2, 1.5], [mid,   2.2, HIP - 3.0, 2.6, 1.7],
     [mid,   0.5, SHOULDER + 5.8, 1.8, 1.2], [dark,  1.9, SHOULDER + 1.9, 1.7, 1.3],
     [dark, -3.0, HIP - 2.0,      2.0, 1.2], [deep, -0.7, SHOULDER + 3.6, 1.3, 0.9],
     [deep,  3.0, SHOULDER + 6.4, 1.5, 1.0]].forEach(([c, x, y, rx, ry]) => {
      ctx.fillStyle = c;
      ctx.beginPath(); ctx.ellipse(x, y, rx, ry, 0.5, 0, Math.PI * 2); ctx.fill();
    });
    ctx.restore();
    blouse();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.stroke();
    ctx.strokeStyle = deep;                   // placket and two chest pockets
    ctx.lineWidth = 0.55;
    ctx.beginPath();
    ctx.moveTo(0, SHOULDER + 1.4); ctx.lineTo(0, HIP + 0.4);
    ctx.stroke();
    [-2.3, 2.3].forEach((px) => ctx.strokeRect(px - 1.05, SHOULDER + 2.7, 2.1, 1.7));
    ctx.restore();
    return;
  }

  if (b.shape === "flagtop") {
    const shirt = () => {
      ctx.beginPath();
      ctx.moveTo(-3.9, SHOULDER + 1.0);
      ctx.lineTo(3.9, SHOULDER + 1.0);
      ctx.lineTo(4.1, HIP + 1.0);
      ctx.lineTo(-4.1, HIP + 1.0);
      ctx.closePath();
    };
    ctx.save();
    shirt();
    ctx.fillStyle = FLAG_WHITE;
    ctx.fill();
    ctx.save();
    shirt();
    ctx.clip();
    ctx.fillStyle = FLAG_RED;                 // stripes -- thirteen if you squint
    for (let y = SHOULDER + 1.0; y < HIP + 1.2; y += 1.6) ctx.fillRect(-4.3, y, 8.6, 0.8);
    ctx.fillStyle = FLAG_BLUE;                // the canton, upper left as worn
    ctx.fillRect(-4.3, SHOULDER + 0.8, 4.1, 4.4);
    ctx.fillStyle = FLAG_WHITE;
    [[-3.3, 1.9], [-1.7, 1.9], [-2.5, 3.1], [-3.3, 4.3], [-1.7, 4.3]].forEach(([sx, sy]) => {
      ctx.beginPath(); ctx.arc(sx, SHOULDER + sy, 0.4, 0, Math.PI * 2); ctx.fill();
    });
    ctx.restore();
    shirt();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "torn") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // a shirt that has been through it
    ctx.moveTo(-3.6, SHOULDER + 1.2);
    ctx.lineTo(3.6, SHOULDER + 1.2);
    ctx.lineTo(3.2, HIP - 2.0);
    ctx.lineTo(4.2, HIP + 1.6);
    ctx.lineTo(1.6, HIP - 0.6);
    ctx.lineTo(0.2, HIP + 2.0);
    ctx.lineTo(-1.6, HIP - 0.8);
    ctx.lineTo(-3.8, HIP + 1.2);
    ctx.lineTo(-3.2, HIP - 2.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = FUR;                    // fur through the rips
    ctx.lineWidth = 0.7;
    [[-1.8, SHOULDER + 4.0, -2.6, SHOULDER + 6.2],
     [1.4, SHOULDER + 5.0, 2.4, SHOULDER + 7.0]].forEach(([x1, y1, x2, y2]) => {
      ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (b.shape === "sheet") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.lineJoin = "round";
    ctx.beginPath();                          // the sheet, flaring to the hip
    ctx.moveTo(-4.0, SHOULDER + 0.5);
    ctx.quadraticCurveTo(-6.8, HIP - 6, -7.2, HIP + 3.0);
    ctx.lineTo(-4.4, HIP + 1.2);
    ctx.lineTo(-1.6, HIP + 3.4);
    ctx.lineTo(1.6, HIP + 1.2);
    ctx.lineTo(4.4, HIP + 3.4);
    ctx.lineTo(7.2, HIP + 3.0);
    ctx.quadraticCurveTo(6.8, HIP - 6, 4.0, SHOULDER + 0.5);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = "#CFC9BE";              // two folds
    ctx.lineWidth = 0.6;
    [-2.0, 2.0].forEach((fx) => {
      ctx.beginPath();
      ctx.moveTo(fx, SHOULDER + 3.0);
      ctx.quadraticCurveTo(fx * 1.5, HIP - 4, fx * 1.7, HIP + 0.8);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (b.shape === "robe") {
    /* The king's robe. Same backward hang as the capes, wider, with an ermine
       trim -- which is the whole reason it reads as royal rather than as a
       purple cloak. */
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.lineJoin = "round";
    const hem = HIP + 11;
    ctx.beginPath();
    ctx.moveTo(-0.6, SHOULDER - 1);
    ctx.quadraticCurveTo(-7.8, HIP - 5, -9.0, hem);
    ctx.lineTo(-1.0, hem - 0.4);
    ctx.quadraticCurveTo(-1.8, HIP - 4, -0.6, SHOULDER - 1);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = ERMINE;                  // trim along the hem
    ctx.beginPath();
    ctx.moveTo(-9.0, hem);
    ctx.lineTo(-1.0, hem - 0.4);
    ctx.lineTo(-1.0, hem - 2.4);
    ctx.lineTo(-8.6, hem - 2.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = INK;                     // the spots, which are the joke
    [[-7.4, hem - 1.2], [-5.2, hem - 1.3], [-3.0, hem - 1.4]].forEach(([sx, sy]) => {
      ctx.beginPath(); ctx.arc(sx, sy, 0.42, 0, Math.PI * 2); ctx.fill();
    });
    ctx.fillStyle = ERMINE;                  // collar
    ctx.beginPath();
    ctx.moveTo(-4.4, SHOULDER - 1.6);
    ctx.quadraticCurveTo(0, SHOULDER - 3.4, 2.6, SHOULDER - 1.0);
    ctx.quadraticCurveTo(0, SHOULDER + 0.8, -4.4, SHOULDER - 1.6);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "shelltop") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    [-2.1, 2.1].forEach((cx) => {
      ctx.beginPath();                       // a scallop, flat edge up
      ctx.arc(cx, SHOULDER + 5.2, 2.5, 0, Math.PI);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.strokeStyle = "#B8365A";           // ribs
      ctx.lineWidth = 0.5;
      [-1.1, 0, 1.1].forEach((rx) => {
        ctx.beginPath();
        ctx.moveTo(cx + rx * 0.35, SHOULDER + 5.2);
        ctx.lineTo(cx + rx, SHOULDER + 7.4);
        ctx.stroke();
      });
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
    });
    ctx.strokeStyle = INK;                   // the strap
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(-4.4, SHOULDER + 4.4);
    ctx.quadraticCurveTo(0, SHOULDER + 3.6, 4.4, SHOULDER + 4.4);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "ribs") {
    /* Strokes, not a filled shape: a ribcage is the gaps as much as the
       bones, and filling it just produces a white barrel. */
    /* Each rib is laid down TWICE: a wider ink stroke, then the bone colour
       inside it. Bone on its own is #EDE7D8 and the builder's preview panel is
       nearly the same cream -- the first pass drew a perfectly good ribcage
       that was invisible everywhere except on the dark board. */
    ctx.save();
    ctx.lineCap = "round";
    const ribs = [0, 2.4, 4.8, 7.2].map((dy, i) =>
      ({ halfW: 4.3 - i * 0.45, y: SHOULDER + 2.6 + dy }));
    [[INK, 2.3], [b.hex, 1.2]].forEach(([colour, width]) => {
      ctx.strokeStyle = colour;
      ctx.lineWidth = width;
      ribs.forEach(({ halfW, y }) => {
        ctx.beginPath();
        ctx.moveTo(-halfW, y);
        ctx.quadraticCurveTo(0, y + 2.0, halfW, y);
        ctx.stroke();
      });
      ctx.beginPath();                        // sternum
      ctx.lineWidth = width + 0.3;
      ctx.moveTo(0, SHOULDER + 2.2);
      ctx.lineTo(0, SHOULDER + 10.4);
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (b.shape === "chassis") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-4.0, SHOULDER + 1.5);
    ctx.lineTo(4.0, SHOULDER + 1.5);
    ctx.lineTo(3.4, HIP - 0.5);
    ctx.lineTo(-3.4, HIP - 0.5);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = STEEL_D;                 // a panel
    ctx.fillRect(-2.6, SHOULDER + 3.4, 5.2, 3.2);
    ctx.fillStyle = HERO_BEAM;               // and one light on it
    ctx.beginPath(); ctx.arc(-1.2, SHOULDER + 5.0, 0.7, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = GOLD;
    ctx.beginPath(); ctx.arc(1.0, SHOULDER + 5.0, 0.7, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = STEEL_D;               // rivets down the flank
    ctx.lineWidth = 0.5;
    [SHOULDER + 8.0, SHOULDER + 9.4].forEach((y) => {
      ctx.beginPath(); ctx.moveTo(-3.0, y); ctx.lineTo(3.0, y); ctx.stroke();
    });
    ctx.restore();
    return;
  }

  if (b.shape === "scarecrow") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath();                          // a sack tunic with a torn hem
    ctx.moveTo(-3.4, SHOULDER + 1.5);
    ctx.lineTo(3.4, SHOULDER + 1.5);
    ctx.lineTo(4.6, HIP + 3);
    ctx.lineTo(2.4, HIP + 1.6);
    ctx.lineTo(0.6, HIP + 3.4);
    ctx.lineTo(-1.6, HIP + 1.6);
    ctx.lineTo(-4.6, HIP + 3);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = STRAW;                  // straw out of the neck and cuffs
    ctx.lineWidth = 0.8;
    [[-2.6, SHOULDER + 1.2, -4.2, SHOULDER - 1.4],
     [0.2, SHOULDER + 1.0, 0.8, SHOULDER - 1.8],
     [2.4, SHOULDER + 1.2, 3.8, SHOULDER - 1.2]].forEach(([x1, y1, x2, y2]) => {
      ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
    });
    ctx.strokeStyle = "#7A5C2E";              // a patch, cross-stitched
    ctx.lineWidth = 0.6;
    ctx.strokeRect(-2.6, HIP - 5.2, 2.6, 2.6);
    ctx.beginPath();
    ctx.moveTo(-2.6, HIP - 5.2); ctx.lineTo(0, HIP - 2.6);
    ctx.moveTo(0, HIP - 5.2);    ctx.lineTo(-2.6, HIP - 2.6);
    ctx.stroke();
    ctx.restore();
    return;
  }

  if (b.shape === "tutu") {
    ctx.save();
    ctx.fillStyle = b.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.lineJoin = "round";
    // Three scalloped layers. A net skirt sticks OUT, so it is wider than it
    // is tall -- a long triangle would just be the dress again.
    [[HIP - 1.5, 8.4], [HIP + 0.6, 7.0], [HIP + 2.4, 5.4]].forEach(([y, half]) => {
      ctx.beginPath();
      ctx.moveTo(-2.0, y - 1.6);
      ctx.quadraticCurveTo(-half, y - 1.0, -half, y + 1.8);
      ctx.quadraticCurveTo(-half * 0.5, y + 0.6, 0, y + 2.0);
      ctx.quadraticCurveTo(half * 0.5, y + 0.6, half, y + 1.8);
      ctx.quadraticCurveTo(half, y - 1.0, 2.0, y - 1.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
    });
    ctx.restore();
    return;
  }

  const top    = b.shape === "dress" ? SHOULDER + 2 : HIP - 4;
  const bottom = HIP + 5;
  const halfTop    = b.shape === "dress" ? 2.6 : 2.2;
  const halfBottom = b.shape === "dress" ? 7.4 : 6.2;

  ctx.save();
  ctx.fillStyle = b.hex;
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.2;
  ctx.beginPath();
  ctx.moveTo(-halfTop, top);
  ctx.lineTo(halfTop, top);
  ctx.lineTo(halfBottom, bottom);
  ctx.lineTo(-halfBottom, bottom);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();
  ctx.restore();
}

/* ---- Head ----------------------------------------------------------------
   Everything from the neck up, base face included, because a mask has to be
   able to replace the face rather than sit on top of it.

   Head is a circle of radius HEAD_R at (0, HEAD_Y) — five pixels. Every style
   here is three or four paths at most. Anything finer disappears at the size
   these are actually seen: a 36px stub thumbnail. Silhouette first; detail
   only where the silhouette alone would be ambiguous.

   +x is forward: drawFigure has already applied the facing flip, so a cap bill
   drawn to the right points where the fighter is looking. */
function skull(ctx) {
  ctx.beginPath();
  ctx.fillStyle = SKIN;
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.8;
  ctx.arc(0, HEAD_Y, HEAD_R, 0, Math.PI * 2);
  ctx.fill();
  ctx.stroke();
}

/* The upper half of the head, filled — the base every hair style and every
   soft hat is built on. */
function crown(ctx, hex, lift = 0.4) {
  ctx.beginPath();
  ctx.fillStyle = hex;
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.2;
  ctx.arc(0, HEAD_Y - lift, HEAD_R + 0.5, Math.PI, Math.PI * 2);
  ctx.closePath();
  ctx.fill();
  ctx.stroke();
}

/* Two bloodshot eyes over whatever face the head drew, for a pose that asks
   for them ({ redEyes: true }). Nothing calls this unless the flag is set, so
   every page that does not pass it draws exactly what it always did. Just
   under the crown line, where a bare face has room and a mask still shows
   them through. */
function drawRedEyes(ctx) {
  ctx.save();
  ctx.lineWidth = 0.45;
  ctx.strokeStyle = INK;
  [-1.9, 1.9].forEach((x) => {
    ctx.fillStyle = "#F4DCD6";              // the white, gone pink
    ctx.beginPath(); ctx.ellipse(x, HEAD_Y + 1.0, 1.35, 1.0, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#D7262E";              // and the red in it
    ctx.beginPath(); ctx.arc(x + 0.2, HEAD_Y + 1.1, 0.62, 0, Math.PI * 2); ctx.fill();
  });
  ctx.restore();
}

function drawHead(ctx, head) {
  const h = headOf(head);
  const top = HEAD_Y - HEAD_R;          // -37
  ctx.lineJoin = "round";
  ctx.lineCap  = "round";

  /* The mask covers the face, so it draws its own head and returns before the
     skin circle is ever laid down. */
  if (h.kind === "scream") {
    // hood: a shroud that reads as black cloth, wider than the head
    ctx.beginPath();
    ctx.fillStyle = "#151515";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.moveTo(-6.6, HEAD_Y + 5.5);
    ctx.quadraticCurveTo(-7.6, top - 2.4, 0, top - 2.6);
    ctx.quadraticCurveTo(7.6, top - 2.4, 6.6, HEAD_Y + 5.5);
    ctx.quadraticCurveTo(0, HEAD_Y + 3.2, -6.6, HEAD_Y + 5.5);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // the face: a pale teardrop, longer than it is wide
    ctx.beginPath();
    ctx.fillStyle = "#F2EDE4";
    ctx.moveTo(0, top - 0.6);
    ctx.quadraticCurveTo(4.6, HEAD_Y - 3.2, 3.5, HEAD_Y + 1.4);
    ctx.quadraticCurveTo(2.2, HEAD_Y + 5.0, 0, HEAD_Y + 5.4);
    ctx.quadraticCurveTo(-2.2, HEAD_Y + 5.0, -3.5, HEAD_Y + 1.4);
    ctx.quadraticCurveTo(-4.6, HEAD_Y - 3.2, 0, top - 0.6);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // two voids and a long one. No pupils: the emptiness is the whole face.
    ctx.fillStyle = "#151515";
    ctx.beginPath(); ctx.ellipse(-1.5, HEAD_Y - 1.2, 0.95, 1.35, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.ellipse( 1.5, HEAD_Y - 1.2, 0.95, 1.35, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.ellipse( 0,   HEAD_Y + 2.6, 0.75, 1.9,  0, 0, Math.PI * 2); ctx.fill();
    return;
  }

  /* A carved pumpkin is not worn on a head, it IS the head -- same as the
     mask above, so it draws its own and returns before the skin circle. */
  if (h.kind === "pumpkin") {
    ctx.fillStyle = PUMPKIN;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.ellipse(0, HEAD_Y, HEAD_R + 1.6, HEAD_R + 0.6, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    ctx.strokeStyle = PUMPKIN_D;            // two ribs, enough to read round
    ctx.lineWidth = 0.7;
    [-2.4, 2.4].forEach((rx) => {
      ctx.beginPath();
      ctx.moveTo(rx, HEAD_Y - 5.0);
      ctx.quadraticCurveTo(rx * 1.35, HEAD_Y, rx, HEAD_Y + 5.0);
      ctx.stroke();
    });

    ctx.fillStyle = VINE;                   // stalk
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-0.9, HEAD_Y - 5.4);
    ctx.lineTo(-0.5, HEAD_Y - 8.0);
    ctx.lineTo(1.0, HEAD_Y - 8.0);
    ctx.lineTo(0.9, HEAD_Y - 5.4);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    ctx.fillStyle = "#3A1D06";              // the carving
    ctx.beginPath();                        // left eye
    ctx.moveTo(-3.4, HEAD_Y - 1.6); ctx.lineTo(-1.0, HEAD_Y - 1.6);
    ctx.lineTo(-2.2, HEAD_Y + 0.7); ctx.closePath(); ctx.fill();
    ctx.beginPath();                        // right eye
    ctx.moveTo(3.4, HEAD_Y - 1.6); ctx.lineTo(1.0, HEAD_Y - 1.6);
    ctx.lineTo(2.2, HEAD_Y + 0.7); ctx.closePath(); ctx.fill();
    ctx.beginPath();                        // a grin with two teeth left in it
    ctx.moveTo(-3.2, HEAD_Y + 2.2);
    ctx.lineTo(-1.6, HEAD_Y + 2.2); ctx.lineTo(-1.2, HEAD_Y + 3.0);
    ctx.lineTo(-0.2, HEAD_Y + 2.2); ctx.lineTo(0.8, HEAD_Y + 3.0);
    ctx.lineTo(1.6, HEAD_Y + 2.2); ctx.lineTo(3.2, HEAD_Y + 2.2);
    ctx.quadraticCurveTo(1.8, HEAD_Y + 4.4, 0, HEAD_Y + 4.5);
    ctx.quadraticCurveTo(-1.8, HEAD_Y + 4.4, -3.2, HEAD_Y + 2.2);
    ctx.closePath();
    ctx.fill();
    return;
  }

  /*
     wattle hanging off it -- the wattle is the recognition cue; without it
     this is any bird. Draws its own head and returns, like the pumpkin. */
  if (h.kind === "turkey") {
    const C = SEASON_C;
    ctx.fillStyle = h.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.arc(0, HEAD_Y, HEAD_R + 0.2, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = C.turkeyD;              // a tuft
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(-0.6, top + 0.4); ctx.lineTo(-1.8, top - 2.0);
    ctx.moveTo(0.6, top + 0.3);  ctx.lineTo(0.9, top - 2.3);
    ctx.stroke();
    ctx.fillStyle = C.beak;                   // beak, forward
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(3.8, HEAD_Y - 1.6); ctx.lineTo(8.0, HEAD_Y - 0.2); ctx.lineTo(3.9, HEAD_Y + 1.0);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = C.wattle;                 // the wattle
    ctx.beginPath();
    ctx.moveTo(4.6, HEAD_Y + 0.6);
    ctx.quadraticCurveTo(6.8, HEAD_Y + 3.4, 5.0, HEAD_Y + 6.4);
    ctx.quadraticCurveTo(3.2, HEAD_Y + 4.0, 3.6, HEAD_Y + 0.8);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#FFFFFF";                // one bright eye
    ctx.beginPath(); ctx.arc(1.6, HEAD_Y - 1.6, 1.3, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(2.0, HEAD_Y - 1.5, 0.65, 0, Math.PI * 2); ctx.fill();
    return;
  }

  /* Antlers behind, ears, a head, and a muzzle forward with the nose on the
     end. Both antlers show even in profile: one antler reads as a branch
     somebody is carrying. `glow` puts a soft halo round a red nose. */
  if (h.kind === "reindeer") {
    const C = SEASON_C;
    const antlers = () => {
      ctx.beginPath();
      [-1, 1].forEach((d) => {
        ctx.moveTo(d * 1.8, top + 1.4); ctx.quadraticCurveTo(d * 3.0, top - 2.8, d * 5.6, top - 5.6);
        ctx.moveTo(d * 3.0, top - 2.2); ctx.lineTo(d * 1.6, top - 5.2);
        ctx.moveTo(d * 4.4, top - 4.4); ctx.lineTo(d * 4.0, top - 7.6);
        ctx.moveTo(d * 4.8, top - 4.8); ctx.lineTo(d * 7.6, top - 5.0);
      });
      ctx.stroke();
    };
    ctx.strokeStyle = INK; ctx.lineWidth = 2.0; antlers();
    ctx.strokeStyle = C.antler; ctx.lineWidth = 0.9; antlers();
    ctx.fillStyle = h.hex;                    // ears
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    [-1, 1].forEach((d) => {
      ctx.beginPath(); ctx.ellipse(d * 5.4, HEAD_Y - 2.6, 2.1, 1.0, d * -0.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    });
    ctx.lineWidth = 1.2;                      // head
    ctx.beginPath(); ctx.arc(0, HEAD_Y, HEAD_R + 0.2, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = C.antler;                 // muzzle
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.ellipse(4.0, HEAD_Y + 1.6, 3.0, 2.2, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    if (h.glow) {
      ctx.save();
      ctx.globalAlpha = 0.32;
      ctx.fillStyle = h.nose;
      ctx.beginPath(); ctx.arc(6.8, HEAD_Y + 0.9, 3.0, 0, Math.PI * 2); ctx.fill();
      ctx.restore();
    }
    ctx.fillStyle = h.nose;
    ctx.beginPath(); ctx.arc(6.8, HEAD_Y + 0.9, 1.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = INK;                      // eye
    ctx.beginPath(); ctx.arc(1.0, HEAD_Y - 1.4, 0.75, 0, Math.PI * 2); ctx.fill();
    return;
  }

  /* Night vision, quad tube. Drawn over an ordinary skull: the face stays
     visible because these sit up on the brow. The outer pair of tubes splays
     outward -- that splay is the entire reason a quad reads as a quad and not
     as one pair of binoculars. */
  if (h.kind === "nvg4") {
    skull(ctx);
    crown(ctx, h.hex, 0.9);                   // bump helmet over the skull
    ctx.strokeStyle = "#171A15";               // the side rail
    ctx.lineWidth = 0.7;
    ctx.beginPath();
    ctx.moveTo(-5.2, HEAD_Y - 1.6); ctx.lineTo(5.2, HEAD_Y - 1.6);
    ctx.stroke();

    ctx.fillStyle = NVG_TUBE;                  // the mount arm off the brow
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.rect(-1.0, HEAD_Y - 6.6, 2.0, 2.2);
    ctx.fill(); ctx.stroke();

    [[-3.9, -0.30], [-1.35, -0.10], [1.35, 0.10], [3.9, 0.30]].forEach(([tx, rot]) => {
      ctx.save();
      ctx.translate(tx, HEAD_Y - 7.6);
      ctx.rotate(rot);
      ctx.fillStyle = NVG_BODY;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.75;
      ctx.beginPath();
      ctx.rect(-0.85, -2.9, 1.7, 5.8);
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = NVG_TUBE;                // the objective, pointed at you
      ctx.beginPath(); ctx.ellipse(0, 2.6, 0.85, 0.6, 0, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = NVG_GLOW;                // one dot of phosphor
      ctx.beginPath(); ctx.ellipse(0, 2.6, 0.38, 0.28, 0, 0, Math.PI * 2); ctx.fill();
      ctx.restore();
    });
    return;
  }

  /* The canton worn as a do-rag. The stars are dots: a five-pointed star at
     half a pixel is a blob whichever way it is drawn, and a dot at least is
     an honest one. */
  if (h.kind === "flagdana") {
    skull(ctx);
    crown(ctx, FLAG_BLUE, 0.6);
    ctx.fillStyle = FLAG_WHITE;
    [[-2.3, -2.2], [0, -3.5], [2.3, -2.2]].forEach(([sx, sy]) => {
      ctx.beginPath(); ctx.arc(sx, HEAD_Y + sy, 0.55, 0, Math.PI * 2); ctx.fill();
    });
    ctx.fillStyle = FLAG_BLUE;                 // knot and tail, off the back
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(-4.8, HEAD_Y - 0.8);
    ctx.lineTo(-7.6, HEAD_Y + 1.0);
    ctx.lineTo(-7.0, HEAD_Y + 2.6);
    ctx.lineTo(-4.4, HEAD_Y + 0.6);
    ctx.closePath();
    ctx.fill(); ctx.stroke();
    return;
  }

  if (h.kind === "helm") {
    ctx.fillStyle = h.hex;                    // a great helm: a bucket with a slot
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath();
    ctx.moveTo(-4.6, HEAD_Y - 5.2);
    ctx.lineTo(4.6, HEAD_Y - 5.2);
    ctx.lineTo(4.2, HEAD_Y + 4.6);
    ctx.lineTo(-4.2, HEAD_Y + 4.6);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = "#12141A";                // the slot, and a breathing hole
    ctx.fillRect(-3.6, HEAD_Y - 1.6, 7.2, 1.5);
    [[-1.4, 2.0], [0, 2.4], [1.4, 2.0]].forEach(([bx, by]) => {
      ctx.beginPath(); ctx.arc(bx, HEAD_Y + by, 0.45, 0, Math.PI * 2); ctx.fill();
    });
    ctx.strokeStyle = h.hex === STEEL ? "#E8EAF0" : INK;
    ctx.lineWidth = 0.7;
    ctx.beginPath();                          // a ridge, so it is not a box
    ctx.moveTo(0, HEAD_Y - 5.0); ctx.lineTo(0, HEAD_Y - 2.0);
    ctx.stroke();
    return;
  }

  if (h.kind === "bubble") {
    ctx.fillStyle = SKIN;                     // the face, inside
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.arc(0, HEAD_Y + 0.4, HEAD_R - 0.6, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "rgba(180,210,235,.32)";  // the dome over it
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath(); ctx.arc(0, HEAD_Y, HEAD_R + 2.4, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = h.hex;                    // the collar ring
    ctx.beginPath();
    ctx.ellipse(0, HEAD_Y + 6.8, 5.6, 1.5, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "rgba(255,255,255,.85)"; // one highlight, which is what
    ctx.lineWidth = 1.2;                       // makes glass read as glass
    ctx.beginPath();
    ctx.arc(0, HEAD_Y, HEAD_R + 0.9, Math.PI * 1.12, Math.PI * 1.42);
    ctx.stroke();
    return;
  }

  if (h.kind === "dive") {
    ctx.fillStyle = h.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath();                          // a brass pot
    ctx.moveTo(-5.0, HEAD_Y + 5.0);
    ctx.lineTo(-5.0, HEAD_Y - 2.0);
    ctx.quadraticCurveTo(-5.0, HEAD_Y - 6.4, 0, HEAD_Y - 6.4);
    ctx.quadraticCurveTo(5.0, HEAD_Y - 6.4, 5.0, HEAD_Y - 2.0);
    ctx.lineTo(5.0, HEAD_Y + 5.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = "#1A2B33";                // the port
    ctx.beginPath(); ctx.arc(0.6, HEAD_Y - 0.4, 2.7, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "rgba(255,255,255,.7)";
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(0.6, HEAD_Y - 0.4, 1.8, Math.PI * 1.1, Math.PI * 1.5); ctx.stroke();
    ctx.fillStyle = "#8A6B22";                // bolts round the rim
    [-3.6, 0, 3.6].forEach((bx) => {
      ctx.beginPath(); ctx.arc(bx, HEAD_Y + 4.0, 0.55, 0, Math.PI * 2); ctx.fill();
    });
    ctx.strokeStyle = "#7A5C18";              // the air hose, trailing back
    ctx.lineWidth = 1.3;
    ctx.beginPath();
    ctx.moveTo(-4.8, HEAD_Y - 2.6);
    ctx.quadraticCurveTo(-9.0, HEAD_Y - 1.0, -8.2, HEAD_Y + 4.6);
    ctx.stroke();
    return;
  }

  if (h.kind === "ninja") {
    ctx.fillStyle = h.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();                          // hood, wrapped down over the neck
    ctx.moveTo(-5.2, HEAD_Y + 5.6);
    ctx.quadraticCurveTo(-6.0, top - 1.8, 0, top - 2.2);
    ctx.quadraticCurveTo(6.0, top - 1.8, 5.2, HEAD_Y + 5.6);
    ctx.quadraticCurveTo(0, HEAD_Y + 4.0, -5.2, HEAD_Y + 5.6);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = SKIN;                     // the one strip of face
    ctx.fillRect(-4.4, HEAD_Y - 1.9, 8.8, 2.4);
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.7;
    ctx.strokeRect(-4.4, HEAD_Y - 1.9, 8.8, 2.4);
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(-1.7, HEAD_Y - 0.7, 0.55, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.arc( 1.7, HEAD_Y - 0.7, 0.55, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = h.hex;                  // the tie, trailing behind
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-5.0, HEAD_Y + 0.6);
    ctx.quadraticCurveTo(-8.6, HEAD_Y + 2.0, -7.6, HEAD_Y + 6.0);
    ctx.stroke();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.4;
    ctx.stroke();
    return;
  }

  if (h.kind === "lucha") {
    ctx.fillStyle = h.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath(); ctx.arc(0, HEAD_Y, HEAD_R + 0.6, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // the eye and mouth openings,
    ctx.strokeStyle = INK;                    // edged in gold, which is the
    ctx.lineWidth = 0.7;                      // whole visual language of it
    [[-1.9, -0.9], [1.9, -0.9]].forEach(([ex, ey]) => {
      ctx.beginPath(); ctx.ellipse(ex, HEAD_Y + ey, 1.5, 1.2, 0, 0, Math.PI * 2);
      ctx.fill(); ctx.stroke();
    });
    ctx.fillStyle = INK;
    [[-1.9, -0.9], [1.9, -0.9]].forEach(([ex, ey]) => {
      ctx.beginPath(); ctx.ellipse(ex, HEAD_Y + ey, 0.7, 0.8, 0, 0, Math.PI * 2); ctx.fill();
    });
    ctx.fillStyle = GOLD;
    ctx.beginPath();
    ctx.ellipse(0, HEAD_Y + 2.9, 2.0, 1.0, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // a flame up the forehead
    ctx.beginPath();
    ctx.moveTo(0, HEAD_Y - 5.4);
    ctx.lineTo(1.5, HEAD_Y - 2.9);
    ctx.lineTo(0, HEAD_Y - 3.6);
    ctx.lineTo(-1.5, HEAD_Y - 2.9);
    ctx.closePath(); ctx.fill();
    return;
  }

  if (h.kind === "vampire") {
    ctx.fillStyle = PALE;                     // a paler face than the others
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.6;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y, HEAD_R, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = VAMP_DARK;                // slicked hair with a peak
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(-5.4, HEAD_Y - 0.6);
    ctx.quadraticCurveTo(-5.6, HEAD_Y - 6.2, 0, HEAD_Y - 6.0);
    ctx.quadraticCurveTo(5.6, HEAD_Y - 6.2, 5.4, HEAD_Y - 0.6);
    ctx.lineTo(3.2, HEAD_Y - 1.8);
    ctx.lineTo(0, HEAD_Y + 0.4);              // the peak itself
    ctx.lineTo(-3.2, HEAD_Y - 1.8);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = INK;                      // eyes
    ctx.beginPath(); ctx.arc(-1.7, HEAD_Y + 1.0, 0.55, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.arc( 1.7, HEAD_Y + 1.0, 0.55, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = "#FFFFFF";                // two fangs, which is the joke
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.4;
    [-1.1, 1.1].forEach((fx) => {
      ctx.beginPath();
      ctx.moveTo(fx - 0.55, HEAD_Y + 2.7);
      ctx.lineTo(fx + 0.55, HEAD_Y + 2.7);
      ctx.lineTo(fx, HEAD_Y + 4.3);
      ctx.closePath(); ctx.fill(); ctx.stroke();
    });
    return;
  }

  if (h.kind === "mummy") {
    ctx.fillStyle = BANDAGE;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y, HEAD_R + 0.5, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.save();                               // wraps, clipped to the head
    ctx.beginPath();
    ctx.arc(0, HEAD_Y, HEAD_R + 0.5, 0, Math.PI * 2);
    ctx.clip();
    ctx.strokeStyle = BANDAGE_D;
    ctx.lineWidth = 0.7;
    [-3.6, -1.2, 1.2, 3.6].forEach((dy, i) => {
      ctx.beginPath();
      ctx.moveTo(-6, HEAD_Y + dy + (i % 2 ? 0.7 : -0.7));
      ctx.lineTo(6, HEAD_Y + dy);
      ctx.stroke();
    });
    ctx.restore();
    ctx.fillStyle = "#12100D";                // one eye, in the gap
    ctx.beginPath();
    ctx.ellipse(1.3, HEAD_Y - 0.1, 1.5, 0.85, -0.12, 0, Math.PI * 2);
    ctx.fill();
    ctx.strokeStyle = BANDAGE;                // the loose end
    ctx.lineWidth = 1.5;
    ctx.lineCap = "round";
    ctx.beginPath();
    ctx.moveTo(-4.4, HEAD_Y + 2.6);
    ctx.quadraticCurveTo(-7.6, HEAD_Y + 4.6, -6.4, HEAD_Y + 8.0);
    ctx.stroke();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.5;
    ctx.stroke();
    return;
  }

  if (h.kind === "wolf") {
    ctx.fillStyle = h.hex;                    // ears first, behind the skull
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    [[-3.4, -5.2], [3.4, 5.2]].forEach(([bx, tx]) => {
      ctx.beginPath();
      ctx.moveTo(bx, HEAD_Y - 3.0);
      ctx.lineTo(tx, HEAD_Y - 8.2);
      ctx.lineTo(tx * 0.55, HEAD_Y - 4.6);
      ctx.closePath(); ctx.fill(); ctx.stroke();
    });
    ctx.beginPath();                          // head
    ctx.arc(0, HEAD_Y, HEAD_R + 0.3, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = FUR_D;                    // snout, forward
    ctx.beginPath();
    ctx.moveTo(1.0, HEAD_Y - 1.4);
    ctx.quadraticCurveTo(7.4, HEAD_Y - 0.6, 7.2, HEAD_Y + 1.6);
    ctx.quadraticCurveTo(5.0, HEAD_Y + 3.4, 1.0, HEAD_Y + 2.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(7.0, HEAD_Y + 0.5, 0.75, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = "#F2C94C";                // one yellow eye
    ctx.beginPath(); ctx.ellipse(-0.4, HEAD_Y - 0.9, 1.05, 0.8, 0, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(-0.4, HEAD_Y - 0.9, 0.35, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = "#FFFFFF";                // a tooth
    ctx.beginPath();
    ctx.moveTo(4.4, HEAD_Y + 2.7); ctx.lineTo(5.3, HEAD_Y + 2.7);
    ctx.lineTo(4.85, HEAD_Y + 4.2); ctx.closePath(); ctx.fill();
    return;
  }

  if (h.kind === "sheet") {
    ctx.fillStyle = h.hex;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath();                          // a sheet over a head
    ctx.moveTo(-6.4, HEAD_Y + 6.5);
    ctx.quadraticCurveTo(-7.0, top - 2.6, 0, top - 3.0);
    ctx.quadraticCurveTo(7.0, top - 2.6, 6.4, HEAD_Y + 6.5);
    ctx.lineTo(4.2, HEAD_Y + 4.8);            // a scalloped lower edge
    ctx.lineTo(2.1, HEAD_Y + 6.6);
    ctx.lineTo(0, HEAD_Y + 4.8);
    ctx.lineTo(-2.1, HEAD_Y + 6.6);
    ctx.lineTo(-4.2, HEAD_Y + 4.8);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = "#15151A";                // two holes and nothing else
    ctx.beginPath(); ctx.ellipse(-2.0, HEAD_Y - 0.4, 1.25, 1.55, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.ellipse( 2.0, HEAD_Y - 0.4, 1.25, 1.55, 0, 0, Math.PI * 2); ctx.fill();
    return;
  }

  if (h.kind === "reaper") {
    ctx.fillStyle = ROBE_DARK;                // the hood, deeper than the mask's
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-7.0, HEAD_Y + 7.0);
    ctx.quadraticCurveTo(-8.4, top - 4.0, 0, top - 4.4);
    ctx.quadraticCurveTo(8.4, top - 4.0, 7.0, HEAD_Y + 7.0);
    ctx.quadraticCurveTo(0, HEAD_Y + 4.4, -7.0, HEAD_Y + 7.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = "#050507";                // the dark inside the hood
    ctx.beginPath();
    ctx.ellipse(0, HEAD_Y + 0.4, 4.3, 5.0, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = BONE_W;                   // a skull, half lost in it
    ctx.beginPath();
    ctx.arc(0, HEAD_Y - 0.4, 3.3, Math.PI, Math.PI * 2);
    ctx.lineTo(2.1, HEAD_Y + 2.0);
    ctx.lineTo(1.5, HEAD_Y + 3.6);
    ctx.lineTo(-1.5, HEAD_Y + 3.6);
    ctx.lineTo(-2.1, HEAD_Y + 2.0);
    ctx.closePath();
    ctx.fill();
    ctx.fillStyle = "#050507";
    ctx.beginPath(); ctx.ellipse(-1.25, HEAD_Y - 0.5, 0.95, 1.1, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.ellipse( 1.25, HEAD_Y - 0.5, 0.95, 1.1, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath();
    ctx.moveTo(0, HEAD_Y + 0.9);
    ctx.lineTo(-0.6, HEAD_Y + 2.0); ctx.lineTo(0.6, HEAD_Y + 2.0);
    ctx.closePath(); ctx.fill();
    return;
  }

  if (h.kind === "skull") {
    ctx.fillStyle = BONE_W;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.4;
    ctx.beginPath();                        // cranium, a touch wider than tall
    ctx.arc(0, HEAD_Y - 0.6, HEAD_R + 0.4, Math.PI, Math.PI * 2);
    ctx.lineTo(3.2, HEAD_Y + 1.6);
    ctx.lineTo(2.4, HEAD_Y + 4.3);
    ctx.lineTo(-2.4, HEAD_Y + 4.3);
    ctx.lineTo(-3.2, HEAD_Y + 1.6);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = "#1A1A1A";
    ctx.beginPath();                        // sockets
    ctx.ellipse(-2.0, HEAD_Y - 0.8, 1.35, 1.5, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath();
    ctx.ellipse( 2.0, HEAD_Y - 0.8, 1.35, 1.5, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath();                        // nose
    ctx.moveTo(0, HEAD_Y + 0.6);
    ctx.lineTo(-0.85, HEAD_Y + 2.2);
    ctx.lineTo(0.85, HEAD_Y + 2.2);
    ctx.closePath(); ctx.fill();
    ctx.strokeStyle = INK;                  // the jaw line and two teeth
    ctx.lineWidth = 0.6;
    ctx.beginPath();
    ctx.moveTo(-2.3, HEAD_Y + 3.0); ctx.lineTo(2.3, HEAD_Y + 3.0);
    ctx.moveTo(-0.8, HEAD_Y + 3.0); ctx.lineTo(-0.8, HEAD_Y + 4.3);
    ctx.moveTo(0.8, HEAD_Y + 3.0);  ctx.lineTo(0.8, HEAD_Y + 4.3);
    ctx.stroke();
    return;
  }

  if (h.kind === "robot") {
    ctx.fillStyle = STEEL_D;                // antenna, behind the head
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(0, top + 0.5); ctx.lineTo(0, top - 4.2);
    ctx.stroke();
    ctx.fillStyle = HERO_BEAM;
    ctx.beginPath(); ctx.arc(0, top - 4.8, 1.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();

    ctx.fillStyle = h.hex;                  // a boxy head with soft corners
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.3;
    ctx.beginPath();
    ctx.moveTo(-4.6, HEAD_Y - 4.2);
    ctx.lineTo(4.6, HEAD_Y - 4.2);
    ctx.quadraticCurveTo(5.4, HEAD_Y - 4.2, 5.4, HEAD_Y - 3.0);
    ctx.lineTo(5.4, HEAD_Y + 3.0);
    ctx.quadraticCurveTo(5.4, HEAD_Y + 4.2, 4.6, HEAD_Y + 4.2);
    ctx.lineTo(-4.6, HEAD_Y + 4.2);
    ctx.quadraticCurveTo(-5.4, HEAD_Y + 4.2, -5.4, HEAD_Y + 3.0);
    ctx.lineTo(-5.4, HEAD_Y - 3.0);
    ctx.quadraticCurveTo(-5.4, HEAD_Y - 4.2, -4.6, HEAD_Y - 4.2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    ctx.fillStyle = "#1D2433";               // visor
    ctx.beginPath();
    ctx.rect(-4.0, HEAD_Y - 2.4, 8.0, 2.8);
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = HERO_BEAM;               // one eye, tracking forward
    ctx.beginPath(); ctx.ellipse(1.6, HEAD_Y - 1.0, 1.1, 0.8, 0, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = STEEL_D;               // grille
    ctx.lineWidth = 0.6;
    [1.6, 2.8].forEach((gy) => {
      ctx.beginPath();
      ctx.moveTo(-2.6, HEAD_Y + gy); ctx.lineTo(2.6, HEAD_Y + gy);
      ctx.stroke();
    });
    return;
  }

  /* Hair sits behind the face, so the long styles lay their mass down first
     and the skin circle covers the inner edge. */
  if (h.kind === "snakes") {
    ctx.strokeStyle = h.hex;                  // the snakes, laid down first
    ctx.lineWidth = 1.5;
    ctx.lineCap = "round";
    [[-5.4, -9.2, -6.4], [-3.0, -6.0, -10.4], [0, 0, -11.2],
     [3.0, 6.0, -10.4], [5.4, 9.2, -6.4]].forEach(([x0, x1, y1]) => {
      ctx.beginPath();
      ctx.moveTo(x0 * 0.55, HEAD_Y - 2.4);
      ctx.quadraticCurveTo(x1 * 1.1, HEAD_Y + y1 * 0.45, x1, HEAD_Y + y1 * 0.72);
      ctx.stroke();
    });
    ctx.fillStyle = SNAKE_D;                  // heads on the ends
    [[-6.4, -6.4], [-6.0, -10.4], [0, -11.2], [6.0, -10.4], [6.4, -6.4]]
      .forEach(([hx, hy]) => {
        ctx.beginPath();
        ctx.ellipse(hx, HEAD_Y + hy * 0.72, 1.15, 0.85, 0, 0, Math.PI * 2);
        ctx.fill();
      });
    skull(ctx);
    ctx.fillStyle = h.hex;                    // a low fringe, so the snakes
    ctx.strokeStyle = INK;                    // grow from something
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y - 1.4, HEAD_R + 0.3, Math.PI, Math.PI * 2);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#F2C94C";                // and the eyes you must not meet
    ctx.beginPath(); ctx.arc(-1.7, HEAD_Y + 0.9, 0.6, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.arc( 1.7, HEAD_Y + 0.9, 0.6, 0, Math.PI * 2); ctx.fill();
    return;
  }

  if (h.kind === "afro") {
    ctx.fillStyle = h.hex;                    // volume first, face over it
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y - 1.6, HEAD_R + 3.6, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    skull(ctx);
    ctx.fillStyle = h.hex;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y - 1.2, HEAD_R + 0.4, Math.PI, Math.PI * 2);
    ctx.closePath(); ctx.fill();
    ctx.fillStyle = "#15151A";                // shades, one bar, two lenses
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.7;
    ctx.beginPath();
    ctx.ellipse(-2.0, HEAD_Y - 0.2, 1.7, 1.3, -0.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.beginPath();
    ctx.ellipse( 2.0, HEAD_Y - 0.2, 1.7, 1.3,  0.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#15151A";
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(-0.4, HEAD_Y - 0.5); ctx.lineTo(0.4, HEAD_Y - 0.5); ctx.stroke();
    return;
  }

  if (h.kind === "clown") {
    ctx.fillStyle = h.hex;                    // two puffs, one either side
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    [-4.6, 4.6].forEach((px) => {
      ctx.beginPath(); ctx.arc(px, HEAD_Y - 1.4, 3.1, 0, Math.PI * 2);
      ctx.fill(); ctx.stroke();
    });
    skull(ctx);
    ctx.fillStyle = "#F4EEE2";                // a pale face, because a clown is
    ctx.beginPath();                          // painted and a stick figure is not
    ctx.arc(0, HEAD_Y, HEAD_R - 0.4, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = "#C62828";
    ctx.beginPath(); ctx.arc(0, HEAD_Y + 1.1, 1.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#C62828";              // the grin
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.arc(0, HEAD_Y + 1.4, 2.9, 0.35, Math.PI - 0.35);
    ctx.stroke();
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(-1.9, HEAD_Y - 1.6, 0.5, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.arc( 1.9, HEAD_Y - 1.6, 0.5, 0, Math.PI * 2); ctx.fill();
    return;
  }

  if (h.kind === "seahair") {
    // Longer than `longhair` and wavier, with a shell pinned at the side.
    ctx.beginPath();
    ctx.fillStyle = h.hair;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    /* Kept inside +/-6.4 at face level. The first pass went out to 8.6 and the
       mass closed around the head -- it read as a hood, not as hair, and the
       face never showed at all. Long is fine; wide is what hides a face. */
    ctx.moveTo(-5.4, HEAD_Y - 2);
    ctx.quadraticCurveTo(-6.4, HEAD_Y + 5, -5.2, HEAD_Y + 11.5);
    ctx.quadraticCurveTo(-2.6, HEAD_Y + 9.0, 0, HEAD_Y + 10.6);
    ctx.quadraticCurveTo(2.6, HEAD_Y + 9.0, 5.2, HEAD_Y + 11.5);
    ctx.quadraticCurveTo(6.4, HEAD_Y + 5, 5.4, HEAD_Y - 2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    skull(ctx);
    crown(ctx, h.hair, 0.6);
    /* Three strands down the mass. Without them the silhouette is a rounded
       block either side of the face and reads as a hood rather than as hair --
       the texture is what tells you which one you are looking at. */
    ctx.strokeStyle = "#1E6460";
    ctx.lineWidth = 0.6;
    ctx.lineCap = "round";
    [[-4.4, -3.4], [4.4, 3.4], [-3.0, -2.0], [3.0, 2.0]].forEach(([x1, x2]) => {
      ctx.beginPath();
      ctx.moveTo(x1, HEAD_Y + 2.8);          // below the widest part of the
      ctx.quadraticCurveTo(x2 * 1.3, HEAD_Y + 6.2, x2, HEAD_Y + 9.8);
      ctx.stroke();                          // face, so none of them cross it
    });
    ctx.fillStyle = CORAL;                   // the shell
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.arc(-4.6, HEAD_Y - 2.6, 1.7, Math.PI, Math.PI * 2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = "#B8365A";
    ctx.lineWidth = 0.5;
    [-0.8, 0, 0.8].forEach((rx) => {
      ctx.beginPath();
      ctx.moveTo(-4.6 + rx, HEAD_Y - 2.6);
      ctx.lineTo(-4.6 + rx * 1.5, HEAD_Y - 4.1);
      ctx.stroke();
    });
    return;
  }

  if (h.kind === "longhair") {
    ctx.beginPath();
    ctx.fillStyle = h.hair;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.moveTo(-5.6, HEAD_Y - 2);
    ctx.quadraticCurveTo(-7.4, HEAD_Y + 6, -4.4, HEAD_Y + 8.5);
    ctx.lineTo(4.4, HEAD_Y + 8.5);
    ctx.quadraticCurveTo(7.4, HEAD_Y + 6, 5.6, HEAD_Y - 2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
  }

  if (h.kind === "ponytail") {
    // the tail trails behind — always -x, so it swings opposite the item hand
    ctx.beginPath();
    ctx.strokeStyle = h.hair;
    ctx.lineWidth = 2.6;
    ctx.moveTo(-3.4, HEAD_Y - 2.4);
    ctx.quadraticCurveTo(-8.4, HEAD_Y - 1.4, -7.6, HEAD_Y + 4.6);
    ctx.stroke();
  }

  skull(ctx);

  switch (h.kind) {
    case "bare":
      break;

    case "ponytail":
    case "longhair":
      crown(ctx, h.hair, 0.6);
      break;

    case "topbun":
      crown(ctx, h.hair, 0.6);
      // small, and set back off centre — a bun the size of the skull reads as
      // a second head
      ctx.beginPath();
      ctx.fillStyle = h.hair;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.1;
      ctx.arc(-1.2, top - 1.0, 1.9, 0, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
      break;

    case "cap":                                  // the five originals
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.arc(0, -35.2, 4.6, Math.PI, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();
      ctx.rect(-7, -35.8, 14, 1.7);
      ctx.fill();
      ctx.stroke();
      break;

    case "trucker":
      // white front, black bill: the two-tone is the whole recognition cue
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.arc(0, top + 1.6, 5.2, Math.PI, Math.PI * 2);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // bill, forward only
      ctx.fillStyle = h.bill;
      ctx.moveTo(0.4, top + 1.2);
      ctx.lineTo(9, top + 1.0);
      ctx.lineTo(9, top + 2.6);
      ctx.lineTo(0.4, top + 2.9);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // the mesh seam
      ctx.strokeStyle = h.bill;
      ctx.lineWidth = 0.9;
      ctx.moveTo(-4.4, top + 0.2);
      ctx.lineTo(-4.4, top + 1.8);
      ctx.stroke();
      break;

    case "cowboy":
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();                            // crown, taller than a cap
      ctx.moveTo(-3.6, top + 0.6);
      ctx.quadraticCurveTo(-3.9, top - 4.2, 0, top - 4.4);
      ctx.quadraticCurveTo(3.9, top - 4.2, 3.6, top + 0.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // brim, turned up at the ends
      ctx.moveTo(-9.2, top + 1.6);
      ctx.quadraticCurveTo(0, top - 1.4, 9.2, top + 1.6);
      ctx.quadraticCurveTo(0, top + 2.4, -9.2, top + 1.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // band
      ctx.strokeStyle = h.band;
      ctx.lineWidth = 1.3;
      ctx.moveTo(-3.5, top - 0.1);
      ctx.lineTo(3.5, top - 0.1);
      ctx.stroke();
      break;

    case "beanie":
      // A beanie is mostly volume. The first version was crown() plus a band,
      // which at this size is a headband — the hat has to sit ABOVE the skull
      // rather than on it, and it needs the bobble to be unmistakable.
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.moveTo(-5.8, top + 2.4);
      ctx.quadraticCurveTo(-6.2, top - 4.4, 0, top - 4.6);
      ctx.quadraticCurveTo(6.2, top - 4.4, 5.8, top + 2.4);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // the turned-up brim
      ctx.rect(-6.2, top + 1.2, 12.4, 2.4);
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // bobble
      ctx.arc(0, top - 5.4, 1.7, 0, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
      break;

    case "hardhat":
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.arc(0, top + 1.4, 5.0, Math.PI, Math.PI * 2);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // short brim, both sides
      ctx.rect(-7.4, top + 1.0, 14.8, 1.7);
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();                            // the ridge
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.9;
      ctx.moveTo(0, top - 3.4);
      ctx.lineTo(0, top + 1.0);
      ctx.stroke();
      break;

    case "bandana":
      // Tied at the back. The first version's tails were long straight strokes
      // which, with the knot, drew an arrow pointing away from the head —
      // short and drooping reads as cloth.
      crown(ctx, h.hex, 1.0);
      ctx.beginPath();
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.1;
      ctx.arc(-5.2, HEAD_Y - 1.0, 1.4, 0, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
      ctx.beginPath();
      ctx.fillStyle = h.hex;
      ctx.moveTo(-5.6, HEAD_Y - 1.8);
      ctx.quadraticCurveTo(-8.2, HEAD_Y + 0.4, -7.4, HEAD_Y + 2.6);
      ctx.quadraticCurveTo(-6.0, HEAD_Y + 1.2, -4.6, HEAD_Y - 0.2);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      break;

    case "witchhat": {
      // Brim first, then the cone over it, so the join needs no tidying.
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.1;
      ctx.beginPath();
      ctx.ellipse(0, top + 0.6, 8.2, 1.9, 0, 0, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
      // A cone that leans back. Dead straight reads as a traffic cone.
      ctx.beginPath();
      ctx.moveTo(-4.6, top + 0.8);
      ctx.quadraticCurveTo(-3.4, top - 6.0, -4.2, top - 12.6);
      ctx.quadraticCurveTo(-1.0, top - 10.0, 4.4, top + 0.8);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.fillStyle = h.band;                 // band
      ctx.beginPath();
      ctx.moveTo(-4.3, top - 0.6);
      ctx.quadraticCurveTo(0, top + 0.6, 4.0, top - 0.3);
      ctx.lineTo(3.6, top - 1.8);
      ctx.quadraticCurveTo(0, top - 1.0, -4.0, top - 2.1);
      ctx.closePath();
      ctx.fill();
      break;
    }

    case "kingcrown": {
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.1;
      // Band and points in one path, so there is no seam between them.
      ctx.beginPath();
      ctx.moveTo(-5.4, top + 1.6);
      ctx.lineTo(-5.4, top - 1.2);
      ctx.lineTo(-3.4, top + 0.2);
      ctx.lineTo(-1.6, top - 3.4);
      ctx.lineTo(0, top + 0.2);
      ctx.lineTo(1.6, top - 3.4);
      ctx.lineTo(3.4, top + 0.2);
      ctx.lineTo(5.4, top - 1.2);
      ctx.lineTo(5.4, top + 1.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.fillStyle = GOLD_D;                 // a shadow under the band
      ctx.fillRect(-5.4, top + 0.9, 10.8, 0.7);
      ctx.fillStyle = "#C0392B";              // one jewel, centre front
      ctx.beginPath();
      ctx.arc(1.4, top + 0.2, 0.9, 0, Math.PI * 2);
      ctx.fill();
      break;
    }

    case "laser": {
      /* A visor and two beams. Generic superhero shorthand and nothing more
         -- no crest, no monogram, no insignia of any kind. */
      ctx.fillStyle = "#1D2433";
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      ctx.beginPath();                        // a mask over the upper face
      ctx.moveTo(-5.2, HEAD_Y - 2.6);
      ctx.quadraticCurveTo(0, HEAD_Y - 5.6, 5.2, HEAD_Y - 2.6);
      ctx.quadraticCurveTo(4.4, HEAD_Y + 0.6, 0, HEAD_Y + 0.2);
      ctx.quadraticCurveTo(-4.4, HEAD_Y + 0.6, -5.2, HEAD_Y - 2.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();

      // The beams fire forward, along +x, which drawFigure has already
      // flipped to match the facing.
      const beam = ctx.createLinearGradient(2, 0, 16, 0);
      beam.addColorStop(0, h.hex);
      beam.addColorStop(1, "rgba(255,59,48,0)");
      ctx.fillStyle = beam;
      [-2.4, -0.4].forEach((ey) => {
        ctx.beginPath();
        ctx.moveTo(1.6, HEAD_Y + ey - 0.5);
        ctx.lineTo(16, HEAD_Y + ey - 1.8);
        ctx.lineTo(16, HEAD_Y + ey + 1.8);
        ctx.lineTo(1.6, HEAD_Y + ey + 0.5);
        ctx.closePath();
        ctx.fill();
      });
      ctx.fillStyle = "#FFE9E7";              // the hot core at the eye
      [-2.4, -0.4].forEach((ey) => {
        ctx.beginPath();
        ctx.ellipse(2.1, HEAD_Y + ey, 1.0, 0.55, 0, 0, Math.PI * 2);
        ctx.fill();
      });
      break;
    }

    case "wizard": {
      // Beard first, so the hat brim lands on top of it rather than under.
      ctx.fillStyle = h.hair;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      ctx.beginPath();
      ctx.moveTo(-3.4, HEAD_Y + 1.6);
      ctx.quadraticCurveTo(-3.8, HEAD_Y + 8.0, 0, HEAD_Y + 10.4);
      ctx.quadraticCurveTo(3.8, HEAD_Y + 8.0, 3.4, HEAD_Y + 1.6);
      ctx.quadraticCurveTo(0, HEAD_Y + 4.2, -3.4, HEAD_Y + 1.6);
      ctx.closePath();
      ctx.fill();
      ctx.stroke();
      ctx.fillStyle = h.hex;
      ctx.beginPath();                        // brim
      ctx.ellipse(0, top + 0.8, 7.4, 1.8, 0, 0, Math.PI * 2);
      ctx.fill(); ctx.stroke();
      ctx.beginPath();                        // a cone with a droop in it
      ctx.moveTo(-4.2, top + 1.0);
      ctx.quadraticCurveTo(-3.0, top - 6.4, -5.4, top - 11.8);
      ctx.quadraticCurveTo(-0.6, top - 9.0, 4.0, top + 1.0);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = GOLD;                   // one star, no more
      star(ctx, -3.4, top - 6.0, 1.5, 0.65, 5);
      ctx.fill();
      break;
    }

    case "viking": {
      crown(ctx, h.hex, 0.8);
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      ctx.beginPath();                        // brow band
      ctx.rect(-5.4, HEAD_Y - 2.2, 10.8, 1.6);
      ctx.fill(); ctx.stroke();
      /* Horns sweep OUT first and only then up, and they are thick at the
         base. The first pass went straight up thin, which at this size read
         as a pair of antennae on a helmet rather than as horns. */
      ctx.fillStyle = "#E8DFC6";
      [[-1, -4.4], [1, 4.4]].forEach(([d, bx]) => {
        ctx.beginPath();
        ctx.moveTo(bx, HEAD_Y - 1.4);
        ctx.quadraticCurveTo(bx + d * 6.2, HEAD_Y - 3.2, bx + d * 6.0, HEAD_Y - 8.6);
        ctx.quadraticCurveTo(bx + d * 3.4, HEAD_Y - 5.0, bx + d * 0.4, HEAD_Y - 4.2);
        ctx.closePath();
        ctx.fill(); ctx.stroke();
      });
      ctx.strokeStyle = h.hair;               // a beard under it
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.moveTo(-3.0, HEAD_Y + 2.4);
      ctx.quadraticCurveTo(0, HEAD_Y + 6.8, 3.0, HEAD_Y + 2.4);
      ctx.stroke();
      break;
    }

    case "tricorn": {
      crown(ctx, h.hex, 0.8);
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.1;
      ctx.beginPath();                        // three corners, turned up
      ctx.moveTo(-7.6, top + 2.4);
      ctx.quadraticCurveTo(-4.0, top - 3.2, 0, top - 3.4);
      ctx.quadraticCurveTo(4.0, top - 3.2, 7.6, top + 2.4);
      ctx.quadraticCurveTo(0, top + 0.2, -7.6, top + 2.4);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = GOLD;                   // trim, and a skull badge
      ctx.fillRect(-1.0, top - 2.8, 2.0, 0.8);
      ctx.fillStyle = BONE_W;
      ctx.beginPath(); ctx.arc(2.9, top - 0.9, 1.1, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = INK;
      ctx.beginPath(); ctx.arc(2.5, top - 1.1, 0.33, 0, Math.PI * 2); ctx.fill();
      ctx.beginPath(); ctx.arc(3.3, top - 1.1, 0.33, 0, Math.PI * 2); ctx.fill();
      // a patch over one eye, which does more work than the hat
      ctx.fillStyle = INK;
      ctx.beginPath();
      ctx.moveTo(0.4, HEAD_Y - 1.6); ctx.lineTo(4.0, HEAD_Y - 1.6);
      ctx.lineTo(3.6, HEAD_Y + 0.9); ctx.lineTo(0.8, HEAD_Y + 0.9);
      ctx.closePath(); ctx.fill();
      ctx.strokeStyle = INK;
      ctx.lineWidth = 0.6;
      ctx.beginPath();
      ctx.moveTo(-4.9, HEAD_Y - 2.0); ctx.lineTo(4.2, HEAD_Y - 1.7);
      ctx.stroke();
      break;
    }

    case "jester": {
      crown(ctx, h.hex, 0.8);
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      // Three points: one back, one up, one forward. Alternating colours,
      // because a motley that is all one colour is just a hat.
      /* Broad at the base and drooping outward. Thin straight points read as
         antennae, which is exactly what the first pass looked like -- a
         jester's cap is floppy cloth and has to have some weight to it. */
      /* The middle point leans FORWARD and is the shortest of the three. Dead
         upright and tallest, it was the one thing still reading as an antenna
         after the other two were fixed. */
      [[-1, -7.4, -3.6, h.band], [0.6, 3.6, -5.4, h.hex], [1, 7.4, -3.6, h.band]]
        .forEach(([d, tx, ty, colour]) => {
          ctx.fillStyle = colour;
          ctx.beginPath();
          ctx.moveTo(d * 3.6, top + 0.4);
          ctx.quadraticCurveTo(d * 6.8, top + ty * 0.30, tx, top + ty);
          ctx.quadraticCurveTo(d * 2.6, top + ty * 0.55, d * 0.2, top + 0.8);
          ctx.closePath();
          ctx.fill(); ctx.stroke();
          ctx.fillStyle = GOLD;               // a bell on each
          ctx.beginPath();
          ctx.arc(tx, top + ty, 1.15, 0, Math.PI * 2);
          ctx.fill(); ctx.stroke();
        });
      break;
    }

    /*
       beanie in another colour; the zigzag band is the knit. */
    case "knithat": {
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.moveTo(-5.9, HEAD_Y + 0.4);
      ctx.quadraticCurveTo(-6.4, top - 4.0, 0, top - 4.2);
      ctx.quadraticCurveTo(6.4, top - 4.0, 5.9, HEAD_Y + 0.4);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      [-1, 1].forEach((d) => {                    // ear flaps
        ctx.beginPath();
        ctx.moveTo(d * 5.9, HEAD_Y - 0.6); ctx.lineTo(d * 6.2, HEAD_Y + 3.6);
        ctx.lineTo(d * 4.0, HEAD_Y + 2.6); ctx.lineTo(d * 3.8, HEAD_Y - 0.6);
        ctx.closePath(); ctx.fill(); ctx.stroke();
      });
      ctx.strokeStyle = h.band;
      ctx.lineWidth = 0.8;
      ctx.beginPath();                            // the ties
      ctx.moveTo(-5.4, HEAD_Y + 3.4); ctx.lineTo(-5.8, HEAD_Y + 6.4);
      ctx.moveTo(5.4, HEAD_Y + 3.4);  ctx.lineTo(5.6, HEAD_Y + 6.4);
      ctx.stroke();
      ctx.lineWidth = 1.0;
      ctx.beginPath();                            // the zigzag
      ctx.moveTo(-5.4, top + 0.6);
      for (let i = 1; i <= 8; i++) ctx.lineTo(-5.4 + i * 1.35, top + (i % 2 ? -0.8 : 0.6));
      ctx.stroke();
      ctx.fillStyle = h.band;                     // pom-pom
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.0;
      ctx.beginPath(); ctx.arc(0, top - 5.0, 1.8, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
      break;
    }

    /* A stocking cap that flops backward (-x) with a pom on the end, over a
       thick white cuff. A hat, nobody in particular's. */
    case "holidayhat": {
      ctx.fillStyle = h.hex;
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1.2;
      ctx.beginPath();                            // the flop, behind
      ctx.moveTo(-1.6, top - 4.4);
      ctx.quadraticCurveTo(-6.2, top - 5.6, -8.2, top + 0.8);
      ctx.lineTo(-6.6, top + 1.4);
      ctx.quadraticCurveTo(-5.2, top - 2.6, -3.2, top - 2.0);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.beginPath();                            // the crown
      ctx.moveTo(-5.4, top + 1.6);
      ctx.quadraticCurveTo(0, top - 7.4, 5.4, top + 1.6);
      ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = h.band;
      ctx.beginPath(); ctx.arc(-8.0, top + 1.6, 1.7, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
      ctx.beginPath(); ctx.rect(-6.2, top + 0.6, 12.4, 2.6); ctx.fill(); ctx.stroke();
      break;
    }

    default:
      crown(ctx, h.hex || "#2B2B2B", 0.6);
  }
}

/* Items are drawn from the hand outward along local +y. */
function drawItem(ctx, item) {
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.6;

  if (item === "hammer") {
    ctx.beginPath();
    ctx.moveTo(0, -1);
    ctx.lineTo(0, 7);
    ctx.stroke();
    ctx.fillStyle = "#8C8F9E";
    ctx.beginPath();
    ctx.rect(-3.4, 6.4, 6.8, 3.6);
    ctx.fill();
    ctx.stroke();
  } else if (item === "wand") {
    ctx.lineWidth = 1.3;
    ctx.beginPath();
    ctx.moveTo(0, -1);
    ctx.lineTo(0, 8.5);
    ctx.stroke();
    ctx.fillStyle = "#F2A93B";
    star(ctx, 0, 10.4, 3.1, 1.3, 5);
    ctx.fill();
    ctx.stroke();
  } else if (item === "gascan") {
    ctx.fillStyle = "#D33A5B";
    ctx.beginPath();
    ctx.rect(-3, 1.5, 6.4, 7);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath(); // spout
    ctx.moveTo(3.4, 2.6);
    ctx.lineTo(5.8, 0.6);
    ctx.stroke();
    ctx.beginPath(); // handle
    ctx.moveTo(-2, 1.5);
    ctx.lineTo(-2, -0.4);
    ctx.lineTo(1.4, -0.4);
    ctx.lineTo(1.4, 1.5);
    ctx.stroke();
  } else if (item === "ak") {
    // rifle silhouette: stock, receiver, banana mag, front sight
    ctx.strokeStyle = "#6B4A2B";
    ctx.lineWidth = 2.2;
    ctx.beginPath();                 // stock, behind the hand
    ctx.moveTo(-1.3, -4.6);
    ctx.lineTo(0, -0.6);
    ctx.stroke();

    ctx.strokeStyle = INK;           // receiver and barrel
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.moveTo(0, -1.2);
    ctx.lineTo(0, 12.6);
    ctx.stroke();

    ctx.strokeStyle = "#6B4A2B";     // wooden handguard
    ctx.lineWidth = 2.6;
    ctx.beginPath();
    ctx.moveTo(0, 3.6);
    ctx.lineTo(0, 6.8);
    ctx.stroke();

    ctx.fillStyle = INK;             // curved magazine
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    ctx.beginPath();
    ctx.moveTo(-0.7, 1.4);
    ctx.lineTo(-3.1, 3.1);
    ctx.lineTo(-2.3, 4.9);
    ctx.lineTo(0.3, 3.1);
    ctx.closePath();
    ctx.fill();

    ctx.lineWidth = 1.1;             // front sight post
    ctx.beginPath();
    ctx.moveTo(0, 11.4);
    ctx.lineTo(1, 12.6);
    ctx.stroke();
  } else if (item === "ball") {
    // two-tone capsule with a centre catch
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.fillStyle = "#D33A5B";
    ctx.arc(0, 4.1, 3.5, Math.PI, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();
    ctx.fillStyle = "#F4EEE2";
    ctx.arc(0, 4.1, 3.5, 0, Math.PI);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();                 // seam
    ctx.moveTo(-3.5, 4.1);
    ctx.lineTo(3.5, 4.1);
    ctx.stroke();
    ctx.beginPath();                 // catch
    ctx.fillStyle = "#F4EEE2";
    ctx.arc(0, 4.1, 1.2, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
  } else if (item === "cigar") {
    // rolled cigar
    ctx.strokeStyle = "#6B4A2B";
    ctx.lineWidth = 2.4;
    ctx.beginPath();
    ctx.moveTo(0, 0);
    ctx.lineTo(0, 6);
    ctx.stroke();
    ctx.fillStyle = "#F2A93B";
    ctx.beginPath();
    ctx.arc(0, 6.6, 1.3, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = "rgba(43,43,43,.35)";
    ctx.beginPath();
    ctx.arc(1.6, 9.2, 1.1, 0, Math.PI * 2);
    ctx.arc(-0.6, 11.4, 1.5, 0, Math.PI * 2);
    ctx.fill();
  } else if (item === "rpg") {
    // launch tube past the hand at both ends, conical warhead at the front
    ctx.strokeStyle = "#5B6250";
    ctx.lineWidth = 2.8;
    ctx.beginPath();
    ctx.moveTo(0, -4.4);
    ctx.lineTo(0, 7.0);
    ctx.stroke();

    ctx.strokeStyle = "#5B6250";     // rear fins
    ctx.lineWidth = 1.1;
    ctx.beginPath();
    ctx.moveTo(-1.9, -3.6);
    ctx.lineTo(1.9, -3.6);
    ctx.stroke();

    ctx.strokeStyle = "#5B6250";     // pistol grip
    ctx.lineWidth = 1.6;
    ctx.beginPath();
    ctx.moveTo(0, 1.4);
    ctx.lineTo(-2.5, 3.2);
    ctx.stroke();

    ctx.fillStyle = "#8C8F9E";       // bulbous warhead, tapering to a tip
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.moveTo(-1.5, 6.9);
    ctx.quadraticCurveTo(-3.1, 9.2, 0, 13.0);
    ctx.quadraticCurveTo(3.1, 9.2, 1.5, 6.9);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
  } else if (item === "knuckles") {
    // a gold bar with four punched holes reads at 22px; four separate rings
    // turn to mush once the canvas is pixel-doubled
    ctx.fillStyle = "#E0A83C";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-4, 0.9);
    ctx.lineTo(4, 0.9);
    ctx.lineTo(4, 3.9);
    // four half-round humps ARE the silhouette — a flat outer edge reads as a
    // purse. r and spacing are equal so the arcs meet exactly, no seams.
    for (let k = 3; k >= 0; k--) {
      ctx.arc(-2.55 + k * 1.7, 3.9, 0.85, 0, Math.PI, false);
    }
    ctx.lineTo(-4, 3.9);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    ctx.fillStyle = INK;             // finger holes
    for (let k = 0; k < 4; k++) {
      ctx.beginPath();
      ctx.arc(-2.55 + k * 1.7, 2.2, 0.82, 0, Math.PI * 2);
      ctx.fill();
    }
  } else if (item === "karambit") {
    ctx.fillStyle = "#3A3F4B";       // handle
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1;
    ctx.beginPath();
    ctx.rect(-1.05, -0.4, 2.1, 5.0);
    ctx.fill();
    ctx.stroke();

    ctx.lineWidth = 1.1;             // finger ring at the butt
    ctx.beginPath();
    ctx.arc(0, -2.2, 1.6, 0, Math.PI * 2);
    ctx.stroke();

    ctx.fillStyle = "#C9CEDA";       // the claw
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(0.9, 4.4);
    ctx.quadraticCurveTo(4.8, 6.4, 3.3, 10.6);
    ctx.quadraticCurveTo(2.9, 7.2, -0.3, 5.3);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
  } else if (item === "pumpkin") {
    // Held by the stalk, so it hangs rather than floats.
    ctx.strokeStyle = VINE;
    ctx.lineWidth = 1.4;
    ctx.beginPath();
    ctx.moveTo(0, -0.5);
    ctx.lineTo(0, 2.2);
    ctx.stroke();
    ctx.fillStyle = PUMPKIN;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.ellipse(0, 6.0, 4.6, 3.9, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = PUMPKIN_D;
    ctx.lineWidth = 0.7;
    [-1.9, 1.9].forEach((rx) => {
      ctx.beginPath();
      ctx.moveTo(rx, 2.6);
      ctx.quadraticCurveTo(rx * 1.4, 6.0, rx, 9.4);
      ctx.stroke();
    });

  } else if (item === "scythe") {
    // Snath, then the blade off the top -- a long shallow curve, because a
    // deep one at this size reads as a hook.
    ctx.strokeStyle = "#6B4A28";
    ctx.lineWidth = 1.6;
    ctx.beginPath();
    ctx.moveTo(0, -4.5);
    ctx.lineTo(0, 12.5);
    ctx.stroke();
    ctx.strokeStyle = "#5A3E20";              // the grip nub
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.moveTo(-1.8, 4.2);
    ctx.lineTo(1.8, 3.4);
    ctx.stroke();
    ctx.fillStyle = "#C8CCD6";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(0.3, -4.2);
    ctx.quadraticCurveTo(-8.0, -6.4, -10.4, -1.2);
    ctx.quadraticCurveTo(-6.6, -3.6, 0.3, -2.2);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

  } else if (item === "cat") {
    // Carried under the arm, looking out at you. Two ears and a tail is the
    // whole job at this size.
    ctx.fillStyle = "#1F1F24";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();                          // body
    ctx.ellipse(0, 6.2, 4.4, 3.0, 0, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();                          // tail, curling up behind
    ctx.moveTo(-4.0, 6.6);
    ctx.quadraticCurveTo(-8.0, 6.0, -7.2, 1.8);
    ctx.stroke();
    ctx.beginPath();                          // head
    ctx.arc(3.4, 3.4, 2.6, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();                          // ears
    ctx.moveTo(1.8, 1.6); ctx.lineTo(1.4, -0.9); ctx.lineTo(3.4, 0.9);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.beginPath();
    ctx.moveTo(4.4, 0.9); ctx.lineTo(5.6, -0.8); ctx.lineTo(5.8, 1.9);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#E3B23C";                // eyes
    ctx.beginPath(); ctx.ellipse(2.8, 3.2, 0.55, 0.75, 0, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.ellipse(4.6, 3.1, 0.55, 0.75, 0, 0, Math.PI * 2); ctx.fill();

  } else if (item === "staff") {
    ctx.strokeStyle = "#6B4A28";
    ctx.lineWidth = 1.6;
    ctx.beginPath(); ctx.moveTo(0, -6.5); ctx.lineTo(0, 12.0); ctx.stroke();
    ctx.fillStyle = "#5FCFA8";                // a stone in a claw setting
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(0, -8.0, 2.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#6B4A28";
    ctx.lineWidth = 1.0;
    [-1.7, 0, 1.7].forEach((cx) => {
      ctx.beginPath(); ctx.moveTo(cx * 0.5, -6.2); ctx.lineTo(cx, -8.4); ctx.stroke();
    });

  } else if (item === "sword") {
    ctx.fillStyle = "#C8CCD6";                // blade
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-1.2, -1.5); ctx.lineTo(1.2, -1.5);
    ctx.lineTo(1.0, -12.5); ctx.lineTo(0, -14.5); ctx.lineTo(-1.0, -12.5);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#9AA0AE";              // fuller
    ctx.lineWidth = 0.4;
    ctx.beginPath(); ctx.moveTo(0, -2.5); ctx.lineTo(0, -12.0); ctx.stroke();
    ctx.fillStyle = GOLD;                     // crossguard, grip, pommel
    ctx.beginPath(); ctx.rect(-3.6, -1.5, 7.2, 1.4); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#5A3E20";
    ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, 4.0); ctx.stroke();
    ctx.fillStyle = GOLD;
    ctx.beginPath(); ctx.arc(0, 4.8, 1.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();

  } else if (item === "axe") {
    ctx.strokeStyle = "#6B4A28";
    ctx.lineWidth = 1.6;
    ctx.beginPath(); ctx.moveTo(0, -5.0); ctx.lineTo(0, 10.0); ctx.stroke();
    ctx.fillStyle = "#C8CCD6";                // a single broad bit
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(0.6, -6.0);
    ctx.quadraticCurveTo(7.2, -7.0, 7.4, -1.6);
    ctx.quadraticCurveTo(4.0, -2.8, 0.6, -2.2);
    ctx.closePath(); ctx.fill(); ctx.stroke();

  } else if (item === "mirror") {
    ctx.fillStyle = GOLD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.ellipse(0, 3.4, 3.2, 3.9, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#BFD8E8";                // the glass
    ctx.beginPath(); ctx.ellipse(0, 3.4, 2.2, 2.9, 0, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = "#FFFFFF";
    ctx.lineWidth = 0.7;
    ctx.beginPath(); ctx.moveTo(-1.0, 4.6); ctx.lineTo(0.8, 2.0); ctx.stroke();
    ctx.strokeStyle = GOLD_D;                 // handle
    ctx.lineWidth = 1.4;
    ctx.beginPath(); ctx.moveTo(0, 7.2); ctx.lineTo(0, 10.5); ctx.stroke();

  } else if (item === "parrot") {
    ctx.fillStyle = "#C0392B";                // body
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.ellipse(0, 4.4, 2.6, 3.6, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#2E86C1";                // a wing and a long tail
    ctx.beginPath();
    ctx.moveTo(-1.8, 2.6);
    ctx.quadraticCurveTo(-3.6, 5.0, -1.4, 6.8);
    ctx.quadraticCurveTo(-0.6, 4.8, -1.8, 2.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#F2C94C";
    ctx.beginPath();
    ctx.moveTo(-0.8, 7.6); ctx.lineTo(0.8, 7.6);
    ctx.lineTo(1.6, 12.0); ctx.lineTo(-1.2, 12.0);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#C0392B";                // head
    ctx.beginPath(); ctx.arc(0.6, 0.8, 1.9, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#F2C94C";                // beak
    ctx.beginPath();
    ctx.moveTo(2.2, 0.2); ctx.lineTo(4.2, 1.2); ctx.lineTo(2.2, 2.0);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(0.9, 0.2, 0.42, 0, Math.PI * 2); ctx.fill();

  } else if (item === "flag") {
    ctx.strokeStyle = "#C8CCD6";
    ctx.lineWidth = 1.4;
    ctx.beginPath(); ctx.moveTo(0, -9.5); ctx.lineTo(0, 11.0); ctx.stroke();
    ctx.fillStyle = "#C0392B";                // held out stiff, because there
    ctx.strokeStyle = INK;                    // is no air to hang in
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(0.4, -9.2); ctx.lineTo(7.4, -8.4);
    ctx.lineTo(7.4, -4.0); ctx.lineTo(0.4, -4.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#F4EEE2";
    ctx.fillRect(0.6, -7.2, 6.6, 0.9);

  } else if (item === "anchor") {
    ctx.strokeStyle = "#6E7380";
    ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(0, -1.0); ctx.lineTo(0, 9.5); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(-3.2, 1.6); ctx.lineTo(3.2, 1.6); ctx.stroke();
    ctx.lineWidth = 1.4;
    ctx.beginPath();                          // the arms
    ctx.moveTo(-4.4, 6.0);
    ctx.quadraticCurveTo(-4.0, 10.2, 0, 10.6);
    ctx.quadraticCurveTo(4.0, 10.2, 4.4, 6.0);
    ctx.stroke();
    ctx.fillStyle = "#6E7380";                // flukes and the ring
    [[-4.4, 6.0, -1], [4.4, 6.0, 1]].forEach(([fx, fy, d]) => {
      ctx.beginPath();
      ctx.moveTo(fx, fy + 1.2); ctx.lineTo(fx + d * 1.8, fy - 1.0);
      ctx.lineTo(fx - d * 0.6, fy - 1.4);
      ctx.closePath(); ctx.fill();
    });
    ctx.strokeStyle = "#6E7380";
    ctx.lineWidth = 1.1;
    ctx.beginPath(); ctx.arc(0, -2.2, 1.5, 0, Math.PI * 2); ctx.stroke();

  } else if (item === "shuriken") {
    ctx.fillStyle = "#B9BCC6";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    star(ctx, 0, 4.5, 4.6, 1.5, 4);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#15151A";
    ctx.beginPath(); ctx.arc(0, 4.5, 0.9, 0, Math.PI * 2); ctx.fill();

  } else if (item === "titlebelt") {
    ctx.fillStyle = "#4A2E16";                // the strap
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.rect(-5.6, 3.2, 11.2, 2.6); ctx.fill(); ctx.stroke();
    ctx.fillStyle = GOLD;                     // and the plate
    ctx.beginPath();
    ctx.moveTo(-3.2, 1.6); ctx.lineTo(3.2, 1.6);
    ctx.lineTo(3.8, 4.5);  ctx.lineTo(3.2, 7.4);
    ctx.lineTo(-3.2, 7.4); ctx.lineTo(-3.8, 4.5);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#8E1B28";
    ctx.beginPath(); ctx.arc(0, 4.5, 1.2, 0, Math.PI * 2); ctx.fill();

  } else if (item === "balloon") {
    ctx.strokeStyle = "#6E7380";              // the string first, behind
    ctx.lineWidth = 0.6;
    ctx.beginPath();
    ctx.moveTo(0, 0.5);
    ctx.quadraticCurveTo(1.6, -3.0, 0.4, -6.0);
    ctx.stroke();
    ctx.fillStyle = "#D33A5B";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.ellipse(0.4, -9.4, 3.6, 4.2, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#D33A5B";                // the knot
    ctx.beginPath();
    ctx.moveTo(-0.5, -5.4); ctx.lineTo(1.3, -5.4); ctx.lineTo(0.4, -6.4);
    ctx.closePath(); ctx.fill();
    ctx.fillStyle = "rgba(255,255,255,.55)";
    ctx.beginPath(); ctx.ellipse(-0.9, -10.8, 0.9, 1.3, -0.4, 0, Math.PI * 2); ctx.fill();

  } else if (item === "marotte") {
    ctx.strokeStyle = "#6B4A28";              // a jester's stick, with a small
    ctx.lineWidth = 1.4;                      // jester on the end of it
    ctx.beginPath(); ctx.moveTo(0, -2.0); ctx.lineTo(0, 9.0); ctx.stroke();
    ctx.fillStyle = SKIN;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(0, -4.6, 2.4, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = JEST_A;
    [[-1, -3.6], [1, 3.6]].forEach(([d, tx]) => {
      ctx.beginPath();
      ctx.moveTo(d * 1.0, -6.4); ctx.lineTo(tx, -9.0); ctx.lineTo(d * 2.2, -5.4);
      ctx.closePath(); ctx.fill(); ctx.stroke();
      ctx.fillStyle = JEST_B;
      ctx.beginPath(); ctx.arc(tx, -9.0, 0.75, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = JEST_A;
    });
    ctx.fillStyle = INK;
    ctx.beginPath(); ctx.arc(-0.8, -4.8, 0.35, 0, Math.PI * 2); ctx.fill();
    ctx.beginPath(); ctx.arc(0.8, -4.8, 0.35, 0, Math.PI * 2); ctx.fill();

  } else if (item === "mirrorball") {
    ctx.strokeStyle = "#6E7380";
    ctx.lineWidth = 0.7;
    ctx.beginPath(); ctx.moveTo(0, 0.2); ctx.lineTo(0, 2.0); ctx.stroke();
    ctx.fillStyle = SILVER;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.arc(0, 6.2, 4.0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.save();                               // facets, clipped to the ball
    ctx.beginPath(); ctx.arc(0, 6.2, 4.0, 0, Math.PI * 2); ctx.clip();
    ctx.strokeStyle = "#8E94A3";
    ctx.lineWidth = 0.45;
    for (let g = -4; g <= 4; g += 1.6) {
      ctx.beginPath(); ctx.moveTo(g, 1.8); ctx.lineTo(g, 10.6); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(-4.4, 6.2 + g); ctx.lineTo(4.4, 6.2 + g); ctx.stroke();
    }
    ctx.restore();
    ctx.fillStyle = "rgba(255,255,255,.7)";
    ctx.beginPath(); ctx.arc(-1.4, 4.6, 0.9, 0, Math.PI * 2); ctx.fill();

  } else if (item === "goblet") {
    ctx.fillStyle = GOLD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();                          // bowl
    ctx.moveTo(-2.8, 1.0);
    ctx.lineTo(2.8, 1.0);
    ctx.quadraticCurveTo(2.4, 5.2, 0, 5.6);
    ctx.quadraticCurveTo(-2.4, 5.2, -2.8, 1.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = VAMP_RED;                 // whatever is in it
    ctx.beginPath();
    ctx.moveTo(-2.6, 1.6); ctx.lineTo(2.6, 1.6);
    ctx.quadraticCurveTo(2.2, 3.0, 0, 3.2);
    ctx.quadraticCurveTo(-2.2, 3.0, -2.6, 1.6);
    ctx.closePath(); ctx.fill();
    ctx.strokeStyle = GOLD_D;                 // stem and foot
    ctx.lineWidth = 1.3;
    ctx.beginPath(); ctx.moveTo(0, 5.4); ctx.lineTo(0, 8.2); ctx.stroke();
    ctx.fillStyle = GOLD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.ellipse(0, 8.6, 2.2, 0.8, 0, 0, Math.PI * 2);
    ctx.fill(); ctx.stroke();

  } else if (item === "trident") {
    ctx.strokeStyle = "#B8862B";
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.moveTo(0, -2.5); ctx.lineTo(0, 12.5); ctx.stroke();
    ctx.strokeStyle = "#D9D9E2";
    ctx.lineWidth = 1.3;
    ctx.lineCap = "round";
    ctx.beginPath();                          // three prongs off a crossbar
    ctx.moveTo(-3.0, -3.0); ctx.lineTo(3.0, -3.0);
    ctx.moveTo(-3.0, -3.0); ctx.lineTo(-3.0, -7.4);
    ctx.moveTo(0, -3.0);    ctx.lineTo(0, -8.4);
    ctx.moveTo(3.0, -3.0);  ctx.lineTo(3.0, -7.4);
    ctx.stroke();

  } else if (item === "femur") {
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2.2;
    ctx.beginPath(); ctx.moveTo(0, 1.5); ctx.lineTo(0, 8.5); ctx.stroke();
    ctx.strokeStyle = BONE_W;
    ctx.lineWidth = 1.2;
    ctx.beginPath(); ctx.moveTo(0, 1.8); ctx.lineTo(0, 8.2); ctx.stroke();
    ctx.fillStyle = BONE_W;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    [[-1.0, 1.4], [1.0, 1.4], [-1.0, 8.6], [1.0, 8.6]].forEach(([kx, ky]) => {
      ctx.beginPath(); ctx.arc(kx, ky, 1.0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    });

  } else if (item === "raygun") {
    ctx.fillStyle = STEEL;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();                          // body
    ctx.moveTo(-1.6, 1.2); ctx.lineTo(4.6, 1.2);
    ctx.lineTo(4.6, 3.4);  ctx.lineTo(-1.6, 3.4);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.beginPath();                          // grip
    ctx.moveTo(-1.6, 3.4); ctx.lineTo(0.4, 3.4);
    ctx.lineTo(0.0, 7.0);  ctx.lineTo(-2.0, 7.0);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.fillStyle = HERO_BEAM;                // coil and muzzle
    ctx.beginPath(); ctx.arc(1.4, 0.4, 1.3, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#FFE9A8";
    ctx.beginPath(); ctx.arc(5.4, 2.3, 1.0, 0, Math.PI * 2); ctx.fill();

  } else if (item === "broom") {
    ctx.strokeStyle = "#7A5C2E";
    ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(0, -5.5); ctx.lineTo(0, 7.5); ctx.stroke();
    ctx.fillStyle = STRAW;                    // the bristles, bound at the top
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath();
    ctx.moveTo(-1.8, 7.0);
    ctx.lineTo(1.8, 7.0);
    ctx.lineTo(3.4, 13.0);
    ctx.lineTo(-3.4, 13.0);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();
    ctx.strokeStyle = "#B8922F";
    ctx.lineWidth = 0.5;
    [-1.6, 0, 1.6].forEach((bx) => {
      ctx.beginPath(); ctx.moveTo(bx * 0.5, 7.6); ctx.lineTo(bx, 12.4); ctx.stroke();
    });
    ctx.strokeStyle = "#5A4526";              // the binding
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.moveTo(-1.9, 7.4); ctx.lineTo(1.9, 7.4); ctx.stroke();

  } else if (item === "sceptre") {
    ctx.strokeStyle = GOLD_D;
    ctx.lineWidth = 1.6;
    ctx.beginPath(); ctx.moveTo(0, -3.0); ctx.lineTo(0, 10.0); ctx.stroke();
    ctx.fillStyle = GOLD;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.9;
    ctx.beginPath(); ctx.arc(0, -4.4, 2.2, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = "#C0392B";
    ctx.beginPath(); ctx.arc(0, -4.4, 1.0, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = GOLD;                     // a collar down the shaft
    ctx.fillRect(-1.2, -1.6, 2.4, 1.2);

  } else if (item === "pompoms") {
    // Two, because one pom-pom is a duster.
    /* Two colours that both survive a cream background. The second was
       #F4EEE2 and simply did not exist on the builder's preview panel, so
       "Pom-poms" rendered as one pom-pom. */
    [[-1.2, 4.6, 3.0], [2.2, 6.4, 2.6]].forEach(([cx, cy, r], i) => {
      ctx.strokeStyle = i ? CORAL : TUTU_PINK;
      ctx.lineWidth = 1.1;
      ctx.lineCap = "round";
      for (let k = 0; k < 9; k++) {
        const ang = (k / 9) * Math.PI * 2;
        ctx.beginPath();
        ctx.moveTo(cx + Math.cos(ang) * 0.5, cy + Math.sin(ang) * 0.5);
        ctx.lineTo(cx + Math.cos(ang) * r, cy + Math.sin(ang) * r);
        ctx.stroke();
      }
      ctx.fillStyle = i ? CORAL : TUTU_PINK;
      ctx.beginPath(); ctx.arc(cx, cy, 1.1, 0, Math.PI * 2); ctx.fill();
    });

  } else if (item === "drumstick") {
    ctx.strokeStyle = INK;                    // the bone, in the hand
    ctx.lineWidth = 2.1;
    ctx.beginPath(); ctx.moveTo(0, 0.6); ctx.lineTo(0, 4.4); ctx.stroke();
    ctx.strokeStyle = BONE_W;
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.moveTo(0, 0.8); ctx.lineTo(0, 4.2); ctx.stroke();
    ctx.fillStyle = BONE_W;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.8;
    [-0.9, 0.9].forEach((kx) => { ctx.beginPath(); ctx.arc(kx, 0.2, 0.9, 0, Math.PI * 2); ctx.fill(); ctx.stroke(); });
    ctx.fillStyle = SEASON_C.meat;            // the good part
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(-1.0, 3.6);
    ctx.quadraticCurveTo(-4.8, 6.0, -3.2, 9.6);
    ctx.quadraticCurveTo(0, 11.8, 3.2, 9.6);
    ctx.quadraticCurveTo(4.8, 6.0, 1.0, 3.6);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = SEASON_C.meatHi;
    ctx.lineWidth = 0.7;
    ctx.beginPath(); ctx.arc(-0.4, 7.6, 2.0, Math.PI * 0.9, Math.PI * 1.4); ctx.stroke();

  } else if (item === "pie") {
    // Held by the rim of the dish; seen from a little above so it is a pie
    // and not a coin. A dollop on top, because of course.
    ctx.fillStyle = SEASON_C.crust;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.1;
    ctx.beginPath(); ctx.ellipse(0, 5.4, 5.0, 3.8, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.fillStyle = SEASON_C.filling;
    ctx.lineWidth = 0.7;
    ctx.beginPath(); ctx.ellipse(0, 5.4, 3.6, 2.6, 0, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    ctx.strokeStyle = "#9C6527";              // the crimped edge
    ctx.lineWidth = 0.5;
    for (let k = 0; k < 10; k++) {
      const a = (k / 10) * Math.PI * 2;
      ctx.beginPath();
      ctx.moveTo(Math.cos(a) * 4.0, 5.4 + Math.sin(a) * 3.0);
      ctx.lineTo(Math.cos(a) * 4.8, 5.4 + Math.sin(a) * 3.6);
      ctx.stroke();
    }
    ctx.fillStyle = SEASON_C.snowW;
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.6;
    ctx.beginPath(); ctx.arc(0.4, 4.9, 1.1, 0, Math.PI * 2); ctx.fill(); ctx.stroke();

  } else if (item === "cocoa") {
    ctx.fillStyle = SEASON_C.mug;             // a mug, by the handle
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath();
    ctx.moveTo(-1.4, 1.6); ctx.lineTo(4.6, 1.6);
    ctx.lineTo(4.2, 7.2);  ctx.lineTo(-1.0, 7.2);
    ctx.closePath(); ctx.fill(); ctx.stroke();
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.arc(-1.6, 4.2, 1.6, Math.PI * 0.5, Math.PI * 1.5); ctx.stroke();
    ctx.fillStyle = SEASON_C.cocoa;
    ctx.fillRect(-1.0, 2.1, 5.2, 1.0);
    ctx.fillStyle = SEASON_C.berry;           // a band round it
    ctx.fillRect(-0.8, 4.4, 4.9, 0.9);
    ctx.strokeStyle = "#B9B2A4";              // steam
    ctx.lineWidth = 0.6;
    ctx.beginPath();
    ctx.moveTo(0.8, 1.0); ctx.quadraticCurveTo(-0.2, -0.6, 0.8, -2.0);
    ctx.moveTo(2.6, 1.0); ctx.quadraticCurveTo(3.6, -0.6, 2.6, -2.4);
    ctx.stroke();

  } else if (item === "candycane") {
    // A white cane with the stripes laid on as a dash pattern along the
    // same path, so they follow the hook without any geometry of their own.
    const cane = () => {
      ctx.beginPath();
      ctx.moveTo(0, 10.0);
      ctx.lineTo(0, -3.0);
      ctx.quadraticCurveTo(0, -6.6, 2.6, -6.6);
      ctx.quadraticCurveTo(5.0, -6.6, 5.0, -4.0);
    };
    ctx.strokeStyle = INK; ctx.lineWidth = 2.6; cane(); ctx.stroke();
    ctx.strokeStyle = SEASON_C.snowW; ctx.lineWidth = 1.5; cane(); ctx.stroke();
    ctx.save();
    ctx.setLineDash([1.2, 1.4]);
    ctx.strokeStyle = SEASON_C.wattle; ctx.lineWidth = 1.5; cane(); ctx.stroke();
    ctx.restore();

  } else if (item === "gift") {
    ctx.fillStyle = SEASON_C.gift;            // a box on a ribbon loop
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.0;
    ctx.beginPath(); ctx.rect(-3.6, 2.4, 7.2, 6.4); ctx.fill(); ctx.stroke();
    ctx.fillStyle = SEASON_C.ribbon;
    ctx.fillRect(-0.6, 2.4, 1.2, 6.4);
    ctx.fillRect(-3.6, 5.0, 7.2, 1.2);
    ctx.strokeStyle = INK;
    ctx.lineWidth = 0.6;
    ctx.beginPath(); ctx.rect(-3.6, 2.4, 7.2, 6.4); ctx.stroke();
    ctx.fillStyle = SEASON_C.ribbon;          // the bow
    ctx.lineWidth = 0.7;
    [-1, 1].forEach((d) => {
      ctx.beginPath(); ctx.ellipse(d * 1.6, 1.4, 1.6, 0.9, d * 0.4, 0, Math.PI * 2); ctx.fill(); ctx.stroke();
    });
    ctx.strokeStyle = SEASON_C.ribbon;
    ctx.lineWidth = 0.8;
    ctx.beginPath(); ctx.moveTo(0, 1.4); ctx.lineTo(0, -0.6); ctx.stroke();

  } else {
    // catalog entry with no renderer yet — a crate, so the stub still draws
    if (!drawItem.warned) {
      drawItem.warned = new Set();
    }
    if (!drawItem.warned.has(item)) {
      drawItem.warned.add(item);
      console.warn(`[Ticket Wall] no drawing for item "${item}" — showing a crate`);
    }
    ctx.fillStyle = "#C79A5B";
    ctx.beginPath();
    ctx.rect(-2.8, 1.2, 5.6, 5.6);
    ctx.fill();
    ctx.stroke();
    ctx.beginPath();
    ctx.moveTo(-2.8, 1.2);
    ctx.lineTo(2.8, 6.8);
    ctx.moveTo(2.8, 1.2);
    ctx.lineTo(-2.8, 6.8);
    ctx.stroke();
  }
}

function star(ctx, cx, cy, outer, inner, points) {
  ctx.beginPath();
  for (let i = 0; i < points * 2; i++) {
    const r = i % 2 ? inner : outer;
    const a = (i * Math.PI) / points - Math.PI / 2;
    ctx[i ? "lineTo" : "moveTo"](cx + Math.cos(a) * r, cy + Math.sin(a) * r);
  }
  ctx.closePath();
}

/* -------------------------------------------------------- thumbnail cache */

const thumbCache = new Map();

function figureThumb(spec, w = 36, h = 48) {
  const key = specKey(spec) + `@${w}x${h}`;
  if (thumbCache.has(key)) return thumbCache.get(key);

  const c = document.createElement("canvas");
  c.width = w;
  c.height = h;
  const ctx = c.getContext("2d");
  const scale = h / 48;
  ctx.translate(w / 2, h - 2);
  ctx.scale(scale, scale);
  drawFigure(ctx, spec, { armL: 0.5, armR: -0.8, legL: 0.16, legR: -0.16 });

  const url = c.toDataURL();
  thumbCache.set(key, url);
  return url;
}

function paintPreview(canvas, spec) {
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  const scale = canvas.height / 50;
  ctx.translate(canvas.width / 2, canvas.height - 3);
  ctx.scale(scale, scale);
  drawFigure(ctx, spec, { armL: 0.55, armR: -0.85, legL: 0.18, legR: -0.18 });
  ctx.restore();
}

/* The tile used to show the shoe alone, which was right while this slot only
   held shoes. Now an entry can restyle the leg or replace it with a tail, and
   a tile showing a bare ankle would say nothing about what you are choosing --
   so draw a stub of the leg in its own style, with whatever it stands in. */
function paintShoeIcon(canvas, id) {
  const sh = shoeOf(id);
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  ctx.lineCap = "round";
  ctx.lineJoin = "round";

  if (sh.tail) {
    const scale = canvas.height / 22;
    ctx.translate(canvas.width / 2, canvas.height - 3);
    ctx.scale(scale, scale);
    ctx.translate(0, -(HIP + LEG));
    drawTail(ctx, sh);
    ctx.restore();
    return;
  }

  const scale = canvas.height / 20;
  ctx.translate(canvas.width / 2 - 3, canvas.height - 3);
  ctx.scale(scale, scale);
  ctx.translate(0, -(HIP + LEG));
  drawLeg(ctx, sh, 0);
  ctx.save();
  ctx.translate(0, HIP + LEG);
  drawShoe(ctx, id, 1);
  ctx.restore();
  ctx.restore();
}

/* The head styles are silhouettes, so the picker has to show the silhouette —
   a colour swatch could tell you the hat was brown but not that it was a hat.
   Drawn at the head's own coordinates, translated so (0, HEAD_Y) lands in the
   middle of the tile. */
function paintHeadIcon(canvas, id) {
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  const scale = canvas.height / 22;
  ctx.translate(canvas.width / 2, canvas.height / 2 + 1);
  ctx.scale(scale, scale);
  ctx.translate(0, -HEAD_Y);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  drawHead(ctx, id);
  ctx.restore();
}

/* Build tiles show the torso only: hip to shoulder, no head, so the eye is not
   drawn to the part of the figure this control does not change. */
function paintBuildIcon(canvas, id) {
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  const scale = canvas.height / 26;
  ctx.translate(canvas.width / 2, canvas.height - 3);
  ctx.scale(scale, scale);
  ctx.translate(0, -HIP - 6);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  ctx.strokeStyle = INK;
  ctx.lineWidth = 1.8;

  // a stub of each leg, so the hem has something to be above
  ctx.beginPath();
  ctx.moveTo(0, HIP); ctx.lineTo(-3.4, HIP + 8);
  ctx.moveTo(0, HIP); ctx.lineTo(3.4, HIP + 8);
  ctx.stroke();

  ctx.beginPath();
  ctx.moveTo(0, HIP);
  ctx.lineTo(0, SHOULDER - 1);
  ctx.stroke();

  ctx.beginPath();                      // shoulders, to place the neckline
  ctx.moveTo(-4.5, SHOULDER + 1.5);
  ctx.lineTo(4.5, SHOULDER + 1.5);
  ctx.stroke();

  drawBuild(ctx, id);
  ctx.restore();
}

/* The whole figure, small. A preset is a character rather than a part, so the
   tile has to show the character -- a head on its own would not distinguish
   the Reaper from the Skeleton. */
function paintPresetIcon(canvas, spec) {
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  const scale = canvas.height / 46;
  ctx.translate(canvas.width / 2, canvas.height - 1);
  ctx.scale(scale, scale);
  ctx.lineCap = "round";
  ctx.lineJoin = "round";
  drawFigure(ctx, spec, { armL: 0.5, armR: -0.85, legL: 0.16, legR: -0.16 });
  ctx.restore();
}

/**
 * Fill the ready-made row. `onPick` is handed the whole four-slug spec.
 *
 * Lives in figures.js and not in either app.js because both apps want the
 * identical row and their builders have already drifted apart once.
 */
function buildPresetRow(row, pool, onPick) {
  if (!row) return;
  row.innerHTML = "";
  PRESETS.forEach((p) => {
    const spec = presetSpec(p, pool);
    const b = document.createElement("button");
    b.type = "button";
    b.className = "item-btn item-btn--preset";
    b.setAttribute("role", "radio");
    b.setAttribute("aria-label", p.label);
    b.dataset.preset = p.id;
    const c = document.createElement("canvas");
    c.width = 30; c.height = 44;
    b.appendChild(c);
    const span = document.createElement("span");
    span.textContent = p.label;
    b.appendChild(span);
    b.addEventListener("click", () => onPick({ ...spec }));
    row.appendChild(b);
    paintPresetIcon(c, spec);
  });
}

/** Tick the preset the current figure happens to match, if any. */
function syncPresetRow(row, spec, pool) {
  if (!row) return;
  PRESETS.forEach((p) => {
    const el = row.querySelector(`[data-preset="${p.id}"]`);
    if (!el) return;
    const ps = presetSpec(p, pool);
    const same = ps.hat === spec.hat && ps.build === spec.build
              && ps.shoes === spec.shoes && ps.item === spec.item;
    el.setAttribute("aria-checked", same ? "true" : "false");
  });
}

function paintItemIcon(canvas, item) {
  const meta = ITEMS.find((i) => i.id === item);
  const ctx = canvas.getContext("2d");
  ctx.clearRect(0, 0, canvas.width, canvas.height);
  ctx.save();
  ctx.translate(canvas.width / 2, 3 + (meta && meta.iconDrop ? meta.iconDrop : 0));
  ctx.scale(1.6, 1.6);
  drawItem(ctx, item);
  ctx.restore();
}

/* ----------------------------------------------------------- the scuffle */
/* Ten frames a second, everything jittering one pixel — the wobble is the
   point. Phases: walk in, dust cloud, picker locks, cloud bursts, winner up. */

const WORDS = ["BONK!", "WHAP!", "OOF!", "THWK!", "POW!", "YOWCH!", "SPLAT!"];
const GROUND = 168;
const CX = 180;

/* ---- Determinism ---------------------------------------------------------
   The scuffle used to run on Math.random, which meant every viewing produced a
   different fight — the same winner, but a different brawl. That is fine for a
   thing you watch once and impossible for a thing you replay, so the whole
   animation now runs off a seeded generator.

   The seed is the game's own server seed: the value already published as a
   hash before sales opened and revealed afterwards. So the choreography is not
   merely repeatable, it is part of the same sealed record as the result — the
   fight you rewatch is provably the fight that ran, not a re-roll that happens
   to end the same way.

   mulberry32, because it is nine lines, has no state to serialise beyond one
   integer, and this is confetti physics rather than cryptography. */
function seededRandom(seed) {
  let a = 0;
  const str = String(seed || "ticketwall");
  for (let i = 0; i < str.length; i++) a = (a + str.charCodeAt(i) * (i + 1)) >>> 0;
  a = (a ^ 0x9e3779b9) >>> 0;
  return function () {
    a = (a + 0x6d2b79f5) >>> 0;
    let t = a;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

function runScuffle(canvas, fighters, winnerIdx, hooks = {}, seed = null) {
  /* TWO GENERATORS, and the split is the whole trick.

     `rnd` is a stream, used only where the number of draws is fixed: laying
     the cast out, choosing KO spots, and the picker readout, which advances on
     a deterministic schedule. Same seed, same sequence, always.

     `rndAt` is addressed rather than streamed — a value derived from the seed
     and a coordinate. Everything drawn per frame uses it, because the number
     of frames is a property of the machine, not of the fight. A phone that
     renders 30 fps and a desktop that renders 120 would pull different counts
     from a stream and desynchronise every subsequent draw, so the same seed
     would produce visibly different brawls. Keyed to a time bucket instead,
     both see the same hats fly at the same moments. */
  const rnd = seededRandom(seed);
  const rpick = (arr) => arr[Math.floor(rnd() * arr.length)];

  let seedInt = 0;
  { const str = String(seed || "ticketwall");
    for (let i = 0; i < str.length; i++) seedInt = (seedInt + str.charCodeAt(i) * (i + 1)) >>> 0; }
  function rndAt(bucket, k = 0) {
    let t = (seedInt + Math.imul(bucket | 0, 0x9e3779b1) + Math.imul(k | 0, 0x85ebca6b)) >>> 0;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  }
  // the frame's coordinate: ~12 buckets a second, so effects land on the same
  // beat whatever the frame rate
  let bkt = 0, jitN = 0;
  const ctx = canvas.getContext("2d");
  const W = canvas.width, H = canvas.height;
  const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  const T = { enter: 1500, brawl: 6600, freeze: 7000, burst: 7600, win: 9800 };
  const pickStart = 2200, pickLock = 6300;

  // keep the cast readable, but the winner is always on screen
  let cast = fighters.map((f, i) => ({ ...f, i }));
  let hidden = 0;
  if (cast.length > 18) {
    const winner = cast[winnerIdx];
    const rest = cast.filter((f) => f.i !== winnerIdx).sort(() => rnd() - 0.5).slice(0, 17);
    hidden = cast.length - 18;
    cast = [winner, ...rest].sort((a, b) => a.i - b.i);
  }
  const winner = fighters[winnerIdx];

  cast.forEach((f, n) => {
    const fromLeft = n % 2 === 0;
    f.startX = fromLeft ? -24 - n * 13 : W + 24 + n * 13;
    f.facing = fromLeft ? 1 : -1;
    f.targetX = CX + (n - cast.length / 2) * 4.5 + (rnd() - 0.5) * 8;
    const side = n % 2 ? 1 : -1;
    f.ko = {
      x: CX + side * (46 + (Math.floor(n / 2) % 6) * 24) + (rnd() - 0.5) * 12,
      y: GROUND - rnd() * 14,
      rot: (rnd() - 0.5) * 1.2
    };
    f.seed = rnd() * 100;
  });

  let raf = null, start = -1, last = 0, frame = 0, done = false, locked = false;
  let words = [], resolveDone;
  let pickNext = pickStart, pickDelay = 55;

  const finished = new Promise((res) => (resolveDone = res));

  function lockPicker() {
    if (locked) return;
    locked = true;
    hooks.onLock && hooks.onLock();
  }

  function finish() {
    if (done) return;
    done = true;
    cancelAnimationFrame(raf);
    lockPicker();
    hooks.onDone && hooks.onDone();
    resolveDone();
  }

  function tick(now) {
    if (start < 0) start = now;
    const t = now - start;
    raf = requestAnimationFrame(tick);
    if (now - last < 100) return; // ~10fps, on purpose
    last = now;
    frame++;

    // picker readout
    if (!locked && t > pickStart) {
      if (t > pickLock) {
        hooks.onPicker && hooks.onPicker(label(winner));
        lockPicker();
      } else if (t > pickNext) {
        const f = fighters[Math.floor(rnd() * fighters.length)];
        hooks.onPicker && hooks.onPicker(label(f));
        pickDelay *= 1.13;
        pickNext = t + pickDelay;
      }
    }

    bkt = Math.floor(t / 80);
    jitN = 0;
    render(t);
    if (t > T.win) finish();
  }

  function label(f) {
    return `No. ${String(f.stub).padStart(2, "0")} · ${f.name}`;
  }

  function render(t) {
    // stage
    ctx.fillStyle = "#DCC9A6";
    ctx.fillRect(0, 0, W, H);
    ctx.strokeStyle = "rgba(43,43,43,.5)";
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(0, GROUND + 2);
    ctx.lineTo(W, GROUND + 2);
    ctx.stroke();

    if (t < T.enter) renderEnter(t);
    else if (t < T.freeze) renderBrawl(t);
    else if (t < T.burst) renderBurst(t);
    else renderWin(t);

    if (hidden) {
      ctx.fillStyle = "rgba(43,43,43,.55)";
      ctx.font = "9px monospace";
      ctx.textAlign = "left";
      ctx.fillText(`+${hidden} more in the pile`, 6, H - 7);
    }
    grain();
  }

  function grain() {
    ctx.fillStyle = "rgba(43,43,43,.14)";
    for (let i = 0; i < 26; i++) ctx.fillRect((rndAt(bkt, 900 + i * 2) * W) | 0, (rndAt(bkt, 901 + i * 2) * H) | 0, 1, 1);
  }

  // one address per call per frame, reset at the top of each frame
  function jit(n = 1) { return (rndAt(bkt, 100 + jitN++) - 0.5) * n; }

  function placeFighter(f, x, y, pose, scale = 1) {
    ctx.save();
    ctx.translate(x + jit(1.2), y + jit(1.2));
    if (!f.facing) f.facing = 1;
    ctx.scale(scale, scale);
    drawFigure(ctx, f.spec, { facing: f.facing, ...pose });
    ctx.restore();
  }

  function renderEnter(t) {
    const k = Math.min(1, t / T.enter);
    const ease = 1 - Math.pow(1 - k, 2);
    cast.forEach((f) => {
      const x = f.startX + (f.targetX - f.startX) * ease;
      const swing = Math.sin(t / 90 + f.seed) * 0.55;
      placeFighter(f, x, GROUND + Math.abs(Math.sin(t / 90 + f.seed)) * -2, {
        legL: swing, legR: -swing, armL: -swing * 0.7, armR: swing * 0.7
      });
    });
  }

  function renderBrawl(t) {
    const grow = Math.min(1, (t - T.enter) / 500);
    const settle = t > T.brawl ? 1 - Math.min(1, (t - T.brawl) / (T.freeze - T.brawl)) * 0.25 : 1;
    const r = (33 + grow * 18) * settle + Math.sin(t / 140) * 3;

    cloud(CX, 118, r, t);
    rimFighters(CX, 118, r);
    pokes(CX, 118, r, t);

    // hats and stars pinging out of the pile
    if (rndAt(bkt, 1) < 0.25) {
      const a = -rndAt(bkt, 2) * Math.PI;
      const d = r + 8 + rndAt(bkt, 3) * 20;
      ctx.fillStyle = headHex(cast[Math.floor(rndAt(bkt, 4) * cast.length)].spec.hat);
      ctx.strokeStyle = INK;
      ctx.lineWidth = 1;
      ctx.save();
      ctx.translate(CX + Math.cos(a) * d, 128 + Math.sin(a) * d);
      ctx.rotate(rndAt(bkt, 5) * 3);
      ctx.fillRect(-4, -1, 8, 2);
      ctx.strokeRect(-4, -1, 8, 2);
      ctx.restore();
    }

    if (t > pickStart && rndAt(bkt, 6) < 0.14) {
      words.push({ text: WORDS[Math.floor(rndAt(bkt, 7) * WORDS.length)],
                   x: CX + jit(150), y: 90 + jit(60), rot: jit(0.7), until: t + 420 });
    }
    words = words.filter((w) => w.until > t);
    words.forEach((w) => {
      ctx.save();
      ctx.translate(w.x, w.y);
      ctx.rotate(w.rot);
      ctx.font = "bold 15px 'Big Shoulders Display', Impact, sans-serif";
      ctx.textAlign = "center";
      ctx.lineWidth = 3;
      ctx.strokeStyle = "#EFE3CB";
      ctx.strokeText(w.text, 0, 0);
      ctx.fillStyle = "#D33A5B";
      ctx.fillText(w.text, 0, 0);
      ctx.restore();
    });
  }

  /* wobbly dust ball: fill the circles, outline them, then paint the inner
     seams back out so only the silhouette survives. Re-jittered every frame,
     which is what makes the outline boil. */
  function cloud(x, y, r, t) {
    const parts = [];
    const N = 9;
    for (let i = 0; i < N; i++) {
      const a = (i / N) * Math.PI * 2 + t / 1400;
      const rr = r * (0.42 + 0.15 * Math.sin(i * 2.7 + t / 260));
      parts.push({ x: x + Math.cos(a) * r * 0.66 + jit(2), y: y + Math.sin(a) * r * 0.44 + jit(2), r: rr });
    }
    parts.push({ x: x + jit(2), y: y + jit(2), r: r * 0.6 });

    ctx.save();
    ctx.fillStyle = "#EFE3CB";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2;
    const ring = (p, rad) => { ctx.beginPath(); ctx.arc(p.x, p.y, rad, 0, Math.PI * 2); };
    parts.forEach((p) => { ring(p, p.r); ctx.fill(); });
    parts.forEach((p) => { ring(p, p.r); ctx.stroke(); });
    parts.forEach((p) => { ring(p, Math.max(1, p.r - 1.7)); ctx.fill(); });
    ctx.restore();
  }

  /* whoever is currently losing, half out of the cloud */
  function rimFighters(x, y, r) {
    for (let i = 0; i < 3; i++) {
      const f = cast[(Math.floor(frame / 2) * 3 + i * 4) % cast.length];
      const a = (frame * 0.9 + i * 2.1) % 6.28;
      ctx.save();
      ctx.translate(x + Math.cos(a) * r * 0.98, y + Math.sin(a) * r * 0.55 + 20);
      ctx.rotate(Math.sin(a) * 1.15);
      ctx.scale(0.9, 0.9);
      drawFigure(ctx, f.spec, {
        armL: 2.2, armR: -2.0, legL: 0.95, legR: -0.6, facing: Math.cos(a) > 0 ? 1 : -1
      });
      ctx.restore();
    }
  }

  /* limbs and gear jabbing out of the cloud */
  function pokes(x, y, r, t) {
    const n = 5 + (frame % 2);
    ctx.save();
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1.8;
    ctx.lineCap = "round";
    for (let i = 0; i < n; i++) {
      const f = cast[(frame * 3 + i * 5) % cast.length];
      const a = ((frame * 1.7 + i * 2.3) % 6.28);
      const px = x + Math.cos(a) * r * 0.7;
      const py = y + Math.sin(a) * r * 0.55;
      if (i % 3 === 2) {
        ctx.save();
        ctx.translate(px, py);
        ctx.rotate(a + Math.PI / 2);
        drawItem(ctx, f.spec.item);
        ctx.restore();
      } else {
        ctx.beginPath();
        ctx.moveTo(px, py);
        ctx.lineTo(px + Math.cos(a) * 18, py + Math.sin(a) * 15);
        ctx.stroke();
        ctx.beginPath(); // hand or foot
        ctx.arc(px + Math.cos(a) * 19, py + Math.sin(a) * 16, 2.2, 0, Math.PI * 2);
        ctx.fillStyle = SKIN;
        ctx.fill();
        ctx.stroke();
      }
    }
    ctx.restore();
  }

  function renderBurst(t) {
    const k = (t - T.freeze) / (T.burst - T.freeze);
    // shockwave
    ctx.strokeStyle = INK;
    ctx.lineWidth = 3 * (1 - k);
    ctx.beginPath();
    ctx.arc(CX, 128, 20 + k * 150, 0, Math.PI * 2);
    ctx.stroke();

    cast.forEach((f) => {
      if (f.i === winnerIdx) return;
      const x = CX + (f.ko.x - CX) * k;
      const y = 128 + (f.ko.y - 128) * k + Math.sin(k * Math.PI) * -26;
      ctx.save();
      ctx.translate(x, y);
      ctx.rotate(f.ko.rot + k * 4);
      drawFigure(ctx, f.spec, { armL: 1.9, armR: -2.1, legL: 0.9, legR: -0.7, facing: f.facing });
      ctx.restore();
    });

    const wk = Math.max(0, (k - 0.5) * 2);
    placeFighter(winner, CX, GROUND - wk * 6, { armL: 2.4, armR: -2.4, legL: 0.2, legR: -0.2, facing: 1 }, 1.4 + wk * 1.0);
  }

  function renderWin(t) {
    // sunburst
    ctx.save();
    ctx.translate(CX, GROUND - 46);
    ctx.rotate(t / 2200);
    ctx.fillStyle = "rgba(242,169,59,.22)";
    for (let i = 0; i < 14; i++) {
      ctx.beginPath();
      ctx.moveTo(0, 0);
      const a = (i / 14) * Math.PI * 2;
      ctx.lineTo(Math.cos(a - 0.07) * 130, Math.sin(a - 0.07) * 130);
      ctx.lineTo(Math.cos(a + 0.07) * 130, Math.sin(a + 0.07) * 130);
      ctx.fill();
    }
    ctx.restore();

    // knocked-out field, still lying where they landed
    cast.forEach((f) => {
      if (f.i === winnerIdx) return;
      ctx.save();
      ctx.translate(f.ko.x, f.ko.y);
      ctx.rotate(f.ko.rot > 0 ? 1.5 : -1.5);
      ctx.scale(0.85, 0.85);
      drawFigure(ctx, f.spec, { armL: 1.6, armR: -1.4, legL: 0.5, legR: -0.3, facing: f.facing, item: false });
      ctx.restore();
    });

    const hop = Math.abs(Math.sin(t / 170)) * 9;
    const arm = -2.5 + Math.sin(t / 150) * 0.12;
    placeFighter(winner, CX, GROUND - hop, {
      armL: 2.5, armR: arm, legL: 0.3, legR: -0.3, facing: 1
    }, 2.4);

    // little stars over the winner
    ctx.fillStyle = "#F2A93B";
    ctx.strokeStyle = INK;
    ctx.lineWidth = 1;
    for (let i = 0; i < 3; i++) {
      const a = t / 300 + i * 2.1;
      star(ctx, CX + Math.cos(a) * 52, GROUND - 104 + Math.sin(a) * 11 - hop, 4.5, 1.9, 5);
      ctx.fill();
      ctx.stroke();
    }
  }

  function jumpToEnd() {
    if (done) return;
    start = performance.now() - T.win + 250;
    hooks.onPicker && hooks.onPicker(label(winner));
    lockPicker();
  }

  if (reduced) {
    hooks.onPicker && hooks.onPicker(label(winner));
    render(T.win + 1);
    lockPicker();
    setTimeout(finish, 200);
  } else {
    raf = requestAnimationFrame(tick);
  }

  return { finished, skip: jumpToEnd, stop: finish };
}

/* ---- Option rows: where the sideways scroll starts -------------------------
   The five picker rows scroll sideways rather than wrapping (see .opt__row in
   styles.css). Left-aligned, every one of them opens on the same first few
   tiles, and a lot of people never discover there is anything past the fade --
   the variety is all there and none of it is seen.

   So a row opens in the MIDDLE, with tiles visibly cut off on BOTH sides. That
   is the affordance doing its job: one glance says this goes two ways, without
   a hint, an arrow or a tooltip.

   This lives here rather than in each app because all five pages load this
   file and only three of them use picker.js -- the auction and Ticket Wall
   still build their rows in their own app.js.

   After that first centring the row belongs to the visitor and is never
   re-centred. It only moves again to bring a NEWLY CHECKED tile into view,
   because a preset that silently selects something off screen looks like a
   preset that did nothing. */
function initOptRowScroll(root) {
  const scope = root || document;

  const centre = (row) => {
    const slack = row.scrollWidth - row.clientWidth;
    if (slack <= 0) return false;            // fits already; nothing to promote
    row.scrollLeft = Math.round(slack / 2);
    return true;
  };

  const showChecked = (row) => {
    const on = row.querySelector('[aria-checked="true"]');
    if (!on) return;
    const tile = on.getBoundingClientRect();
    const box  = row.getBoundingClientRect();
    if (tile.left >= box.left && tile.right <= box.right) return;  // already in view
    row.scrollLeft += (tile.left - box.left) - (box.width - tile.width) / 2;
  };

  /* Selection changes are watched ONLY after the row has been centred, and
     that is not a nicety -- it is the whole reason this is a second observer.
     Picker.set() does not rebuild a row, it flips aria-checked on tiles that
     are already there, and mount() flips them in the same tick as the build.
     A single observer watching both would therefore catch the mount's own
     aria pass and scroll the default selection back into view, undoing the
     centring a frame after it happened. Attaching this one later cannot race:
     by then the centring has already been applied. */
  const watchSelection = (row) => {
    let queued = false;
    new MutationObserver(() => {
      if (queued) return;                    // sync() writes aria on every
      queued = true;                          // tile; coalesce the burst
      requestAnimationFrame(() => { queued = false; showChecked(row); });
    }).observe(row, { attributes: true, subtree: true, attributeFilter: ["aria-checked"] });
  };

  scope.querySelectorAll(".opt__row").forEach((row) => {
    if (row.__optScrollWatched) return;       // mount() can run more than once
    row.__optScrollWatched = true;

    const fill = () => {
      if (!row.children.length) return;       // emptied, mid-rebuild
      if (row.__optCentred) { showChecked(row); return; }
      /* One frame of slack before measuring. The tiles are canvases sized in
         CSS, so on the turn they are appended scrollWidth is still the
         pre-layout width and the midpoint comes out wrong. */
      requestAnimationFrame(() => {
        if (!centre(row)) return;
        row.__optCentred = true;
        watchSelection(row);
      });
    };

    new MutationObserver(fill).observe(row, { childList: true });
    fill();                                   // in case it was filled already
  });
}

if (typeof document !== "undefined") {
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", function () { initOptRowScroll(); });
  } else {
    initOptRowScroll();
  }
}
