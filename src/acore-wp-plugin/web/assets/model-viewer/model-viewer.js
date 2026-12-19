/*
 * 3D preview on shop product pages, configured by ModelViewer.php.
 *
 * The product is shown on the character picked in the purchase select (#acore_char_sel), wearing
 * the character's visible gear with transmog applied. Mounts are shown with the character riding.
 * "No character" shows the product alone: head, shoulder and weapon models by themselves, other
 * items on a standard character with a race/gender switcher.
 *
 * Character and mount rendering take inspiration from
 * https://github.com/r-o-b-o-t-o/azerothcore-armory (MIT).
 */
const config = JSON.parse(document.getElementById("acore-3d-viewer-config").textContent);

const MODEL_TYPE = { WEAPON: 1, HELMET: 2, SHOULDER: 4, NPC: 8 };
const INVENTORY_TYPE = {
  HEAD: 1,
  SHOULDERS: 3,
  CLOAK: 16,
  TABARD: 19,
  ONE_HAND: 13,
  SHIELD: 14,
  RANGED: 15,
  TWO_HAND: 17,
  MAIN_HAND: 21,
  OFF_HAND: 22,
  HELD_IN_OFF_HAND: 23,
  THROWN: 25,
  RANGED_RIGHT: 26,
};
const WEAPON_TYPES = [13, 14, 15, 17, 21, 22, 23, 25, 26];
// Neck, finger, trinket and non-equippable items have no model on a character.
const NOT_SHOWN_TYPES = [0, 2, 11, 12, 18, 24, 27, 28];
const EQUIPMENT_SLOT_OFF_HAND = 16;
const EQUIPMENT_SLOT_RANGED = 17;

// The model a viewer slot covers, so the product replaces what the character wears there.
const SLOT_GROUP = {
  1: "head", 3: "shoulders", 4: "shirt", 5: "chest", 20: "chest", 6: "waist", 7: "legs",
  8: "feet", 9: "wrists", 10: "hands", 16: "back", 19: "tabard",
  21: "main", 17: "main", 15: "main", 25: "main", 26: "main",
  22: "off", 23: "off",
};

// The viewer's front view is azimuth 3π/2; this turns it by about 45 degrees.
const MOUNT_CAMERA_AZIMUTH = (3 * Math.PI) / 2 + 0.8;
const MOUNT_CAMERA_TIMEOUT_MS = 20000;
const DEPENDENCY_TIMEOUT_MS = 20000;

// Slots the visitor can hide with a checkbox below the viewer, keyed by their viewer slot.
const HIDEABLE_SLOTS = [
  [INVENTORY_TYPE.HEAD, "hideHelmet"],
  [INVENTORY_TYPE.CLOAK, "hideCloak"],
  [INVENTORY_TYPE.TABARD, "hideTabard"],
];

const STORAGE_PREFIX = "acore3d:";
const CANVAS_ID = "acore-3d-viewer-canvas";
const RACE_ICON_URL = new URL("../race/", import.meta.url).href;

const select = document.getElementById("acore_char_sel");
const characters = config.characters || [];
let fieldCount = 0;
const ui = buildUi();
let viewer = null;
let renderToken = 0;
const hiddenSlots = new Set();
// items of the character on screen before hiding slots, null when the model isn't a character
let shownItems = null;
const displayCache = new Map();
const productPromise = resolveProduct();
// no gallery to draw in: skip loading the viewer
const libraryPromise = ui ? loadLibrary() : null;

initCharacterSelect();
render();

function buildUi() {
  const gallery = document.querySelector(".woocommerce-product-gallery");
  if (!gallery) {
    return null;
  }
  gallery.innerHTML = "";
  gallery.style.opacity = "1";
  gallery.classList.add("acore-3d-viewer");

  const canvas = document.createElement("div");
  canvas.id = CANVAS_ID;
  canvas.className = "acore-3d-viewer__canvas";

  const status = document.createElement("p");
  status.className = "acore-3d-viewer__status";

  const controls = document.createElement("div");
  controls.className = "acore-3d-viewer__controls";
  controls.hidden = true;
  const race = labelledSelect(controls, config.i18n.race, config.races.map((id) => [id, config.i18n.raceNames[id]]));
  const gender = labelledSelect(controls, config.i18n.gender, [[0, config.i18n.male], [1, config.i18n.female]]);
  race.value = String(config.defaults.race);
  gender.value = String(config.defaults.gender);
  // Like Keira3: race icons follow the selected gender, gender icons the selected race.
  // web/assets/icon-select/icon-select.js, loaded before this module. JS-delay or optimisation
  // plugins can defer or drop it: fall back to the native selects so the viewer still renders.
  const iconSelect = window.acoreIconSelect;
  const plainMenu = { refresh() {} };
  const raceMenu = iconSelect
    ? iconSelect.enhance(race, (option) => [raceIcon(option.value, gender.value)])
    : plainMenu;
  const genderMenu = iconSelect
    ? iconSelect.enhance(gender, (option) => [raceIcon(race.value, option.value)])
    : plainMenu;
  race.addEventListener("change", () => {
    genderMenu.refresh();
    render();
  });
  gender.addEventListener("change", () => {
    raceMenu.refresh();
    render();
  });

  const toggles = document.createElement("div");
  toggles.className = "acore-3d-viewer__toggles";
  toggles.hidden = true;
  for (const [slot, text] of HIDEABLE_SLOTS) {
    const label = document.createElement("label");
    label.dataset.slot = String(slot);
    const checkbox = document.createElement("input");
    checkbox.type = "checkbox";
    checkbox.addEventListener("change", () => toggleSlot(slot, checkbox.checked));
    label.append(checkbox, " " + config.i18n[text]);
    toggles.append(label);
  }

  gallery.append(canvas, controls, toggles, status);
  return { canvas, status, controls, toggles, race, gender };
}

function labelledSelect(parent, text, options) {
  const id = `acore-3d-viewer-field-${++fieldCount}`;
  const field = document.createElement("div");
  field.className = "acore-3d-viewer__field";
  const label = document.createElement("span");
  label.id = `${id}-label`;
  label.textContent = text;
  const sel = document.createElement("select");
  sel.id = id;
  sel.setAttribute("aria-labelledby", label.id);
  for (const [value, name] of options) {
    const option = document.createElement("option");
    option.value = String(value);
    option.textContent = name;
    sel.append(option);
  }
  field.append(label, sel);
  parent.append(field);
  return sel;
}

function raceIcon(race, gender) {
  return `${RACE_ICON_URL}${Number(race)}${Number(gender) === 1 ? "f" : "m"}.webp`;
}

function initCharacterSelect() {
  if (!select || characters.length === 0) {
    return;
  }
  const stored = storageGet(`${STORAGE_PREFIX}character`);
  const isCharacter = (value) => characters.some((c) => String(c.guid) === value);
  const hasOption = (value) => Array.from(select.options).some((o) => o.value === value);
  const initial = stored !== null && isCharacter(stored) ? stored : String(characters[0].guid);
  if (hasOption(initial) && select.value !== initial) {
    select.value = initial;
    select.dispatchEvent(new Event("change"));
  }
  // Gifting needs no character of one's own, but the item cart check still wants a real one
  // selected: when a gift name is typed, send the form with the last real character.
  select.form?.addEventListener("submit", () => {
    const gift = select.form.querySelector("#acore_char_dest");
    if (isPreviewOnly() && gift && gift.value.trim() !== "") {
      const last = storageGet(`${STORAGE_PREFIX}character`);
      const firstReal = Array.from(select.options).find((o) => !o.dataset.previewOnly);
      const fallback = last !== null && isCharacter(last) && hasOption(last) ? last : firstReal?.value;
      if (fallback !== undefined) {
        select.value = fallback;
        select.dispatchEvent(new Event("change"));
      }
    }
  });
  select.addEventListener("change", () => {
    // "No character" is preview only, so the next product page starts again from a real character
    if (!isPreviewOnly()) {
      storageSet(`${STORAGE_PREFIX}character`, select.value);
    }
    render();
  });
}

function selectedCharacter() {
  if (!select) {
    return null;
  }
  const guid = Number(select.value);
  return characters.find((c) => c.guid === guid) || null;
}

function isPreviewOnly() {
  return Boolean(select && select.selectedOptions[0] && select.selectedOptions[0].dataset.previewOnly);
}

async function render() {
  if (!ui) {
    return;
  }
  const token = ++renderToken;
  setStatus(config.i18n.loading);

  let model;
  let generateModels;
  let extraOptions = {};
  let showRaceGender = false;
  try {
    ({ generateModels } = await libraryPromise);
    const product = await productPromise;
    if (!product) {
      destroyViewer();
      setStatus(config.i18n.unavailable);
      ui.controls.hidden = true;
      return;
    }
    const character = selectedCharacter();

    if (product.kind === "npc") {
      if (character && product.isMount) {
        model = characterModel(character, await characterItems(character));
        extraOptions = { mount: { type: MODEL_TYPE.NPC, id: product.npcDisplayId } };
      } else {
        model = { type: MODEL_TYPE.NPC, id: product.npcDisplayId };
      }
    } else if (character) {
      model = characterModel(character, wear(await characterItems(character), product.items, character.race));
    } else if (product.items.length === 1 && standaloneType(product.items[0].inventoryType)) {
      const item = product.items[0];
      model = { type: standaloneType(item.inventoryType), id: item.displayId };
    } else {
      showRaceGender = true;
      const race = Number(ui.race.value);
      model = characterModel(
        { race, gender: Number(ui.gender.value), skin: 0, face: 0, hairStyle: 0, hairColor: 0, facialStyle: 0 },
        wear([], product.items, race),
      );
    }
  } catch (e) {
    console.error("3D viewer:", e);
    if (token === renderToken) {
      setStatus(config.i18n.unavailable);
    }
    return;
  }

  if (token !== renderToken) {
    return;
  }
  ui.controls.hidden = !showRaceGender;
  shownItems = model.items || null;
  // only the checkboxes for pieces the model wears
  let anyToggle = false;
  for (const label of ui.toggles.children) {
    label.hidden = !shownItems || !shownItems.some(([slot]) => String(slot) === label.dataset.slot);
    anyToggle = anyToggle || !label.hidden;
  }
  ui.toggles.hidden = !anyToggle;
  if (shownItems) {
    model = { ...model, items: shownItems.filter(([slot]) => !hiddenSlots.has(slot)) };
  }
  destroyViewer();
  try {
    const created = await generateModels(1, `#${CANVAS_ID}`, model, "live", extraOptions);
    if (token !== renderToken) {
      safeDestroy(created);
      return;
    }
    viewer = created;
    setStatus(isPreviewOnly() ? config.i18n.previewOnly : "");
    if (extraOptions.mount) {
      showRiderFromTheSide(created, token);
    }
  } catch (e) {
    console.error("3D viewer:", e);
    if (token === renderToken) {
      setStatus(config.i18n.unavailable);
    }
  }
}

/**
 * Hides or shows back what the character wears in a slot. The model is rebuilt: swapping the
 * slot in place (updateItemViewer) leaves a hidden helmet's head without its hair.
 */
function toggleSlot(slot, hide) {
  if (hide) {
    hiddenSlots.add(slot);
  } else {
    hiddenSlots.delete(slot);
  }
  if (shownItems && shownItems.some(([itemSlot]) => itemSlot === slot)) {
    render();
  }
}

/**
 * Seen from the front, most mounts hide their rider: once loaded, turn the camera to a
 * three-quarter view.
 */
function showRiderFromTheSide(instance, token) {
  const started = Date.now();
  const timer = setInterval(() => {
    if (token !== renderToken || Date.now() - started > MOUNT_CAMERA_TIMEOUT_MS) {
      clearInterval(timer);
      return;
    }
    let loaded = false;
    try {
      loaded = Boolean(instance.method("isLoaded"));
    } catch (e) {
      loaded = false;
    }
    if (!loaded) {
      return;
    }
    clearInterval(timer);
    instance.setAzimuth(MOUNT_CAMERA_AZIMUTH);
  }, 200);
}

function destroyViewer() {
  safeDestroy(viewer);
  viewer = null;
  ui.canvas.innerHTML = "";
}

function safeDestroy(instance) {
  try {
    // destroy() only detaches the canvas, so free its WebGL context now. The Zam viewer also
    // leaks one probe context per construction (init's WebGL check); the browser drops the oldest.
    const canvas = instance?.renderer?.canvas?.[0];
    canvas?.getContext("webgl")?.getExtension("WEBGL_lose_context")?.loseContext();
    instance?.destroy();
  } catch (e) {
    // a viewer still loading its assets can throw on destroy; it is discarded anyway
  }
}

function setStatus(text) {
  ui.status.textContent = text;
  ui.status.hidden = text === "";
}

function characterModel(c, items) {
  return {
    race: c.race,
    gender: c.gender,
    skin: c.skin,
    face: c.face,
    hairStyle: c.hairStyle,
    hairColor: c.hairColor,
    facialStyle: c.facialStyle,
    items,
  };
}

function standaloneType(inventoryType) {
  if (WEAPON_TYPES.includes(inventoryType)) {
    return MODEL_TYPE.WEAPON;
  }
  if (inventoryType === INVENTORY_TYPE.HEAD) {
    return MODEL_TYPE.HELMET;
  }
  if (inventoryType === INVENTORY_TYPE.SHOULDERS) {
    return MODEL_TYPE.SHOULDER;
  }
  return 0;
}

/**
 * The viewer slot of an item: one-handers go to the hand they are held in, shields and off-hand
 * frills to the off hand (the library drops slots 13 and 14 from character models).
 */
function viewerSlot(inventoryType, inOffHand = false) {
  if (inventoryType === INVENTORY_TYPE.ONE_HAND) {
    return inOffHand ? INVENTORY_TYPE.OFF_HAND : INVENTORY_TYPE.MAIN_HAND;
  }
  if (inventoryType === INVENTORY_TYPE.SHIELD || inventoryType === INVENTORY_TYPE.HELD_IN_OFF_HAND) {
    return INVENTORY_TYPE.OFF_HAND;
  }
  return inventoryType;
}

/**
 * The product items replace whatever the character wears in the same places. Only one product
 * item per place is used: a WotLK itemset id covers both its 10 and 25 player versions, and some
 * sets have an Alliance and a Horde version of a piece. Pieces the race can wear come first.
 */
function wear(baseItems, productItems, race) {
  const fits = (item) => item.raceMask < 0 || (item.raceMask & (1 << (race - 1))) !== 0;
  const ordered = productItems.filter(fits).concat(productItems.filter((item) => !fits(item)));
  const covered = new Set();
  const added = [];
  for (const item of ordered) {
    const slot = viewerSlot(item.inventoryType);
    if (covered.has(SLOT_GROUP[slot])) {
      continue;
    }
    covered.add(SLOT_GROUP[slot]);
    if (slot !== INVENTORY_TYPE.MAIN_HAND && SLOT_GROUP[slot] === "main") {
      // two-handers and ranged weapons leave no room for an off hand
      covered.add("off");
    }
    added.push([slot, item.displayId]);
  }
  return baseItems.filter(([slot]) => !covered.has(SLOT_GROUP[slot])).concat(added);
}

async function characterItems(character) {
  const items = await Promise.all(
    character.gear
      // a ranged weapon would take the main hand of the model
      .filter((g) => g.slot !== EQUIPMENT_SLOT_RANGED)
      .map(async (g) => {
        const item = await lookupItem(g.entry);
        if (!item || item.entity !== "item" || NOT_SHOWN_TYPES.includes(item.inventoryType)) {
          return null;
        }
        return [viewerSlot(item.inventoryType, g.slot === EQUIPMENT_SLOT_OFF_HAND), item.displayId];
      }),
  );
  return items.filter(Boolean);
}

async function resolveProduct() {
  const product = config.product;
  if (product.npcDisplayId) {
    return { kind: "npc", npcDisplayId: product.npcDisplayId, isMount: product.isMount };
  }
  if (product.itemIds.length === 0) {
    return null;
  }

  const found = await Promise.all(product.itemIds.map(lookupItem));
  if (product.kind === "itemset") {
    const items = found
      .map((i, index) => i && { ...i, raceMask: product.raceMasks?.[product.itemIds[index]] ?? -1 })
      .filter((i) => i && i.entity === "item" && !NOT_SHOWN_TYPES.includes(i.inventoryType));
    return items.length > 0 ? { kind: "items", items } : null;
  }

  const item = found[0];
  if (!item) {
    return null;
  }
  if (item.entity === "npc") {
    return { kind: "npc", npcDisplayId: item.displayId, isMount: product.isMount };
  }
  const displayId = product.itemDisplayId || item.displayId;
  return { kind: "items", items: [{ ...item, displayId }] };
}

/**
 * The Zam viewer needs jQuery as soon as it runs, and the library extends ZamModelViewer when
 * imported. Cloudflare Rocket Loader runs classic scripts such as jQuery only after this module,
 * so wait for jQuery, then load the viewer and the library.
 */
async function loadLibrary() {
  await waitFor(() => window.jQuery);
  window.$ = window.$ || window.jQuery;
  if (!window.ZamModelViewer) {
    await loadScript(config.viewerScript);
  }
  const library = await import("../../libraries/wow-model-viewer/index.js");
  // the library sets its own default when imported; the server decides the asset host
  window.CONTENT_PATH = config.contentPath;
  return library;
}

function waitFor(test) {
  return new Promise((resolve, reject) => {
    const started = Date.now();
    const check = () => {
      if (test()) {
        resolve();
      } else if (Date.now() - started > DEPENDENCY_TIMEOUT_MS) {
        reject(new Error("jQuery not loaded"));
      } else {
        setTimeout(check, 100);
      }
    };
    check();
  });
}

function loadScript(src) {
  return new Promise((resolve, reject) => {
    const script = document.createElement("script");
    script.src = src;
    script.dataset.cfasync = "false";
    script.onload = resolve;
    script.onerror = () => reject(new Error(`could not load ${src}`));
    document.head.append(script);
  });
}

/**
 * Display id the viewer data knows for an item (the WotLK one is often missing there), cached
 * per page and in localStorage. Resolves to null when the item cannot be shown.
 */
function lookupItem(entry) {
  if (!displayCache.has(entry)) {
    displayCache.set(entry, fetchItem(entry).catch(() => null));
  }
  return displayCache.get(entry);
}

async function fetchItem(entry) {
  const key = `${STORAGE_PREFIX}item:${entry}`;
  let text = storageGet(key);
  if (text === null) {
    const response = await fetch(`${config.displayIdApi}?type=item&id=${encodeURIComponent(entry)}`);
    if (!response.ok) {
      return null;
    }
    text = (await response.text()).trim();
    if (!/^\d+,(item|npc)(,\d+)?$/.test(text)) {
      return null;
    }
    storageSet(key, text);
  }
  const [displayId, entity, inventoryType] = text.split(",");
  return { displayId: Number(displayId), entity, inventoryType: Number(inventoryType || 0) };
}

function storageGet(key) {
  try {
    return window.localStorage.getItem(key);
  } catch (e) {
    return null;
  }
}

function storageSet(key, value) {
  try {
    window.localStorage.setItem(key, value);
  } catch (e) {
    // storage full or disabled: the page still works, it just asks again next time
  }
}
