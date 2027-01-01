/**
 * useAppearance (lane A0): the one owner of how the app looks in the front end.
 *
 *   theme        'light' | 'dark' | 'device' (follow the device)
 *   contrast     'normal' | 'high'
 *   scheme       'standard' | 'blue-orange' | 'magenta-teal' | 'shades'
 *   textSize     'normal' | 'large' | 'largest'
 *   clock        'language' | 'iso' (how a date and a time are written, lib/timeStyle.js)
 *   units        'metric' | 'imperial' (how a weight and a distance are shown, lib/units.js)
 *   screenClass  'touch' | 'monitor' | 'tv' (a fact of this device, see lib/deviceMode.js)
 *
 * The values go on the page root as data-theme (absent for follow the device), data-contrast,
 * data-scheme, data-text and data-screen. The style sheets read only those attributes
 * (resources/css/cga/appearance.css). A page never reads these values to pick a colour.
 *
 * Where a value comes from, highest first:
 *   1. the signed-in person's saved choice (server, App\Support\Appearance, shared "appearance" prop);
 *   2. the copy this browser keeps (localStorage key cga.appearance), so a choice applies before
 *      sign-in and before the first paint (resources/views/app.blade.php applies it inline);
 *   3. the box default the owner set;
 *   4. the built-in default.
 * A shared display (kiosk) keeps no copy of its own: the server values apply there.
 *
 * The screen class is detected from the viewport and the input (lib/deviceMode.js). A choice made by
 * hand is kept on this device only. A paired display (kiosk session) is detected as a TV.
 *
 * API:
 *   const { theme, contrast, scheme, textSize, screenClass, screenChoice, saving, error,
 *           box, canSetBox, set, setBox } = useAppearance();
 *   await set({ theme: 'light', textSize: 'large', screenClass: 'tv' | 'auto' });
 * set() applies the root attributes at once, writes the local copy, and saves to the server when a
 * person is signed in. A failed save puts the old values back and fills `error`.
 */
import { computed, reactive, readonly, ref } from 'vue';
import { applyTheme } from '../lib/theme.js';
import { clockStyle } from '../lib/timeStyle.js';
import { unitStyle } from '../lib/units.js';
import { csrfFetch } from '../lib/csrf.js';
import { say } from '../lib/say.js';
import { ensureDeviceMode, setDeviceMode, setTvDisplay, useDeviceMode, screenClassOf, SCREEN_CLASSES } from '../lib/deviceMode.js';
import { startTvFocus } from '../lib/tvFocus.js';
import { startPointerHide } from '../lib/pointerHide.js';

/** The options of each field, in the names the server and the root attribute use (text = textSize). */
export const APPEARANCE_OPTIONS = Object.freeze({
    theme: ['light', 'dark', 'device'],
    contrast: ['normal', 'high'],
    scheme: ['standard', 'blue-orange', 'magenta-teal', 'shades'],
    text: ['normal', 'large', 'largest'],
    clock: ['language', 'iso'],
    units: ['metric', 'imperial'],
});
export const APPEARANCE_DEFAULTS = Object.freeze({ theme: 'device', contrast: 'normal', scheme: 'standard', text: 'normal', clock: 'language', units: 'metric' });
export const APPEARANCE_KEY = 'cga.appearance';
export { SCREEN_CLASSES };

/** The valid fields of a raw object, in server names. Unknown keys and values are dropped. */
export function cleanLook(raw) {
    const out = {};
    if (!raw || typeof raw !== 'object') return out;
    for (const [field, options] of Object.entries(APPEARANCE_OPTIONS)) {
        if (options.includes(raw[field])) out[field] = raw[field];
    }
    return out;
}

/**
 * The four values that apply, from the server prop and the copy the browser keeps.
 * @param {{values?:object, chosen?:object, display?:boolean}|null} prop
 * @param {object|null} kept
 */
export function resolveAppearance(prop, kept) {
    const look = { ...APPEARANCE_DEFAULTS, ...cleanLook(prop?.values) };
    if (prop?.display) return look;
    const chosen = cleanLook(prop?.chosen);
    for (const [field, value] of Object.entries(cleanLook(kept))) {
        if (!(field in chosen)) look[field] = value;
    }
    return look;
}

/** The root attributes for four values. A null value means the attribute is removed. */
export function rootAttributes(look) {
    const v = { ...APPEARANCE_DEFAULTS, ...cleanLook(look) };
    return {
        'data-theme': v.theme === 'device' ? null : v.theme,
        'data-contrast': v.contrast,
        'data-scheme': v.scheme,
        'data-text': v.text,
    };
}

/** Writes the four values on the root (and the browser-bar colour, through lib/theme.js). */
export function applyAppearance(look, doc = globalThis.document) {
    clockStyle.value = look?.clock === 'iso' ? 'iso' : 'language';
    unitStyle.value = look?.units === 'imperial' ? 'imperial' : 'metric';
    const root = doc?.documentElement;
    if (!root) return;
    const attrs = rootAttributes(look);
    applyTheme(attrs['data-theme'] ?? 'device', doc);
    for (const name of ['data-contrast', 'data-scheme', 'data-text']) root.setAttribute(name, attrs[name]);
}

function readKept() {
    try { return cleanLook(JSON.parse(globalThis.localStorage?.getItem(APPEARANCE_KEY) || 'null')); } catch { return {}; }
}
function writeKept(look) {
    try { globalThis.localStorage?.setItem(APPEARANCE_KEY, JSON.stringify(cleanLook(look))); } catch { /* storage closed: this page only */ }
}

// One state for the whole app.
const look = reactive({ ...APPEARANCE_DEFAULTS });
const prop = ref(null);
const saving = ref(false);
const error = ref('');

function adopt(props) {
    // A page without the prop (none today) reads the theme prop alone, as a choice.
    const shared = props?.appearance ?? (props?.theme ? { values: { theme: props.theme }, chosen: { theme: props.theme } } : null);
    prop.value = shared;
    Object.assign(look, resolveAppearance(shared, readKept()));
    // The person's saved choices become this browser's copy too, so they apply before the next sign-in.
    if (shared?.person && !shared.display) writeKept({ ...readKept(), ...cleanLook(shared.chosen) });
    applyAppearance(look);
    if (typeof window !== 'undefined') setTvDisplay(!!props?.kiosk);
}

/** Boot, once, from app.js with the first page's props. Also starts the device mode, the TV focus and the pointer rule. */
export function startAppearance(props) {
    if (typeof window !== 'undefined') {
        ensureDeviceMode();
        startTvFocus();
        startPointerHide();
    }
    adopt(props);
}

/** After each page visit, with the new page's props. */
export function syncAppearance(props) {
    if (saving.value) return;
    adopt(props);
}

const SERVER_NAMES = { theme: 'theme', contrast: 'contrast', scheme: 'scheme', textSize: 'text', clock: 'clock', units: 'units' };

function screenToMode(value) {
    if (value === 'tv') return 'tv';
    if (value === 'monitor') return 'desktop';
    if (value === 'touch') {
        const { detected } = useDeviceMode();
        return detected.value === 'phone' ? 'phone' : 'tablet';
    }
    return null; // 'auto' or null: back to the detected class
}

async function put(url, body, t) {
    const r = await csrfFetch(url, { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) }, t);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || say('c_pagewords.change_not_saved', 'The change was not saved.'));
    return j;
}

/**
 * Change one or more values. Applies at once; saves for a signed-in person.
 * @param {{theme?:string, contrast?:string, scheme?:string, textSize?:string, screenClass?:string}} values
 * @param {Function} [t] vue-i18n t, for the honest session-expired message of csrfFetch
 */
async function set(values = {}, t = null) {
    if ('screenClass' in values) {
        const v = values.screenClass;
        if (v === null || v === 'auto' || SCREEN_CLASSES.includes(v)) setDeviceMode(screenToMode(v));
    }
    const change = {};
    for (const [name, server] of Object.entries(SERVER_NAMES)) {
        if (name in values && APPEARANCE_OPTIONS[server].includes(values[name])) change[server] = values[name];
    }
    if (!Object.keys(change).length) return { ...look };
    const before = { ...look };
    Object.assign(look, change);
    applyAppearance(look);
    error.value = '';
    if (!prop.value?.display) writeKept({ ...readKept(), ...change });
    if (!prop.value?.person) return { ...look };
    saving.value = true;
    try {
        const j = await put('/settings/appearance', change, t);
        prop.value = { ...prop.value, chosen: cleanLook(j.chosen), box: cleanLook(j.box), values: cleanLook(j.values) };
    } catch (e) {
        Object.assign(look, before);
        applyAppearance(look);
        if (!prop.value?.display) writeKept({ ...readKept(), ...Object.fromEntries(Object.keys(change).map((k) => [k, before[k]])) });
        error.value = e.message || say('c_pagewords.change_not_saved', 'The change was not saved.');
    } finally {
        saving.value = false;
    }
    return { ...look };
}

/**
 * The owner sets the box default (used when a person has no choice, and on shared displays).
 * A value of null removes that field from the default.
 */
async function setBox(values = {}, t = null) {
    const change = {};
    for (const [name, server] of Object.entries(SERVER_NAMES)) {
        if (!(name in values)) continue;
        if (values[name] === null || APPEARANCE_OPTIONS[server].includes(values[name])) change[server] = values[name];
    }
    if (!Object.keys(change).length) return null;
    saving.value = true;
    error.value = '';
    try {
        const j = await put('/settings/appearance/box', change, t);
        prop.value = { ...(prop.value || {}), box: cleanLook(j.box) };
        return cleanLook(j.box);
    } catch (e) {
        error.value = e.message || say('c_pagewords.change_not_saved', 'The change was not saved.');
        return null;
    } finally {
        saving.value = false;
    }
}

export function useAppearance() {
    const device = useDeviceMode();
    return {
        theme: computed(() => look.theme),
        contrast: computed(() => look.contrast),
        scheme: computed(() => look.scheme),
        textSize: computed(() => look.text),
        clock: computed(() => look.clock),
        units: computed(() => look.units),
        screenClass: computed(() => screenClassOf(device.mode.value)),
        /** The class chosen by hand on this device, or 'auto'. */
        screenChoice: computed(() => (device.chosen.value ? screenClassOf(device.chosen.value) : 'auto')),
        /** The fields the signed-in person chose, and the box default. */
        chosen: computed(() => cleanLook(prop.value?.chosen)),
        box: computed(() => cleanLook(prop.value?.box)),
        signedIn: computed(() => !!prop.value?.person),
        sharedDisplay: computed(() => !!prop.value?.display),
        saving: readonly(saving),
        error: readonly(error),
        set,
        setBox,
    };
}
