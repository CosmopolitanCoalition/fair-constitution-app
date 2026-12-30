/**
 * Device mode: which of five kinds of screen a page is drawn for.
 *
 *   phone · tablet · desktop · tv · car
 *
 * One shell draws all five. The mode is stamped on the root element as
 * `data-device="<mode>"`, so style rules and pages read one value. A person may set the
 * mode by hand on a device; that choice is kept on that device only. A screen paired with
 * the car layout is always a car: the node limits that session to the car pages, so the
 * pairing comes before the choice made by hand.
 *
 * Pages import `useDeviceMode()` and read `mode` or one of the helpers. They do not
 * look at the window size themselves.
 */
import { computed, readonly, ref } from 'vue';
import { boxScreen } from './boxScreen.js';

export const DEVICE_MODES = ['phone', 'tablet', 'desktop', 'tv', 'car'];
export const DEVICE_MODE_KEY = 'cga.deviceMode';

/**
 * Lane A0: the three screen classes the design names. Each device mode belongs to one class:
 * phone, tablet and car are touch, desktop is monitor, tv is tv. The class is stamped on the
 * root as `data-screen` beside `data-device`, so a rule that cares only for the class reads one value.
 */
export const SCREEN_CLASSES = ['touch', 'monitor', 'tv'];
const MODE_SCREEN = { phone: 'touch', tablet: 'touch', car: 'touch', desktop: 'monitor', tv: 'tv' };

/** The screen class of a device mode. An unknown mode is a monitor. */
export function screenClassOf(value) {
    return MODE_SCREEN[value] || 'monitor';
}

const TV_AGENT = /\b(smart-?tv|tizen|web0s|webos|aft[a-z]|crkey|bravia|android tv|googletv|hbbtv|roku|appletv|viera|netcast)\b/i;
const CAR_AGENT = /\b(android automotive|qtcarbrowser|carplay|automotive)\b/i;

/**
 * Work out the mode from plain facts about the screen. Pure: the same facts give the same mode.
 *
 * A paired display (`display`, the kiosk session) follows its real screen, like any other screen:
 * a laptop paired as a display has a fine pointer and is a desktop (monitor class); a 7-inch touch
 * screen has a coarse pointer only and is a tablet or a phone (touch class); a television (its
 * browser names it, or `tv` says so) is a TV. One more rule holds for a paired display only: with
 * no pointer at all (no mouse, no touch) at any width from 600 up, it is driven by a remote or by
 * voice, so it is a TV. A choice made by hand on the screen (kept on that screen) wins over all of it.
 * @param {{width:number, height?:number, coarse?:boolean, fine?:boolean, hover?:boolean, agent?:string, car?:boolean, tv?:boolean, display?:boolean}} facts
 */
export function detectDeviceMode(facts = {}) {
    const width = Number(facts.width) || 0;
    const agent = String(facts.agent || '');
    if (facts.car || CAR_AGENT.test(agent)) return 'car';
    // A screen said to be a TV, or a television browser.
    if (facts.tv || TV_AGENT.test(agent)) return 'tv';
    // A paired display with no pointer at all is driven by a remote or by voice.
    if (facts.display && width >= 600 && facts.fine === false && facts.coarse === false) return 'tv';
    // A large screen with no pointer that can hover and no touch is driven by a remote.
    if (width >= 1280 && facts.fine === false && facts.coarse === false) return 'tv';
    if (width > 0 && width < 600) return 'phone';
    if (width < 1100 && facts.coarse === true && facts.fine !== true) return 'tablet';
    return 'desktop';
}

const detected = ref('desktop');
const chosen = ref(null);
const carSession = ref(false);
/* A paired display (the kiosk session). It is a detection fact, not a class: the screen class follows
 * the real screen (detectDeviceMode), and a choice made by hand on the device still wins. */
const pairedDisplay = ref(false);
/* The setup rehearsal layout picker (W-0769, design R4). It lasts for this page only and is never
 * written to storage, so the person's real choice on this device stays as it was. */
const override = ref(null);
const mode = computed(() => (carSession.value ? 'car' : override.value || chosen.value || detected.value));
let started = false;

function readFacts() {
    const match = (query) => (typeof window.matchMedia === 'function' ? window.matchMedia(query).matches : false);
    const coarse = match('(any-pointer: coarse)');
    return {
        width: window.innerWidth,
        height: window.innerHeight,
        coarse,
        // The box says that its own screen is a TV. A touch screen on the box follows its size, as before.
        tv: !coarse && window.innerWidth >= 600 && boxScreen(window) === 'tv',
        fine: match('(any-pointer: fine)'),
        hover: match('(any-hover: hover)'),
        agent: window.navigator?.userAgent || '',
        car: carSession.value,
        display: pairedDisplay.value,
    };
}

function stamp() {
    if (typeof document === 'undefined') return;
    document.documentElement.dataset.device = mode.value;
    document.documentElement.dataset.screen = screenClassOf(mode.value);
}

function refresh() {
    detected.value = detectDeviceMode(readFacts());
    stamp();
}

/** Start once, from the shell. `car` is true for a screen paired with the car layout. */
export function startDeviceMode({ car = false } = {}) {
    if (typeof window === 'undefined') return;
    carSession.value = !!car;
    if (!started) {
        started = true;
        try {
            const kept = window.localStorage.getItem(DEVICE_MODE_KEY);
            if (DEVICE_MODES.includes(kept)) chosen.value = kept;
        } catch (e) { /* storage is closed on this device: the detected mode is used */ }
        window.addEventListener('resize', refresh, { passive: true });
    }
    refresh();
}

/**
 * Lane people (W-0778, design S9.11): the kinds of screen that show the QR hand-off card. A TV or
 * a tablet is often a shared screen, so a new person finishes getting started on their own phone.
 * A phone, a computer and a car do not show the card.
 */
export const HANDOFF_MODES = ['tv', 'tablet'];

/** True when a screen of this mode shows the QR hand-off card. */
export function showsHandoff(value) {
    return HANDOFF_MODES.includes(value);
}

/** Start the mode on a page with no shell (the sign-up page). A shell that started it already is left as it is. */
export function ensureDeviceMode() {
    if (!started) startDeviceMode();
}

/** Mark this screen as a paired display (true) or not. Detection runs again at once; the class
 * still follows the real screen (see detectDeviceMode). */
export function setTvDisplay(on) {
    pairedDisplay.value = !!on;
    if (started) refresh();
}

/** Set the mode by hand on this device. `null` returns to the detected mode. */
export function setDeviceMode(value) {
    chosen.value = DEVICE_MODES.includes(value) ? value : null;
    try {
        if (chosen.value) window.localStorage.setItem(DEVICE_MODE_KEY, chosen.value);
        else window.localStorage.removeItem(DEVICE_MODE_KEY);
    } catch (e) { /* the choice then lasts for this page only */ }
    stamp();
}

/**
 * Set the mode for this page only (the setup rehearsal). `null` returns to the mode the device
 * had. Never writes storage; setDeviceMode stays the one way to keep a choice on the device.
 */
export function setDeviceModeOverride(value) {
    override.value = DEVICE_MODES.includes(value) ? value : null;
    stamp();
}

export function useDeviceMode() {
    return {
        mode: readonly(mode),
        /** Lane A0: touch, monitor or tv. */
        screenClass: computed(() => screenClassOf(mode.value)),
        detected: readonly(detected),
        chosen: readonly(chosen),
        /** True on a screen paired with the car layout. The choice by hand does not apply there. */
        carSession: readonly(carSession),
        setDeviceMode,
        /** One column, bottom bar. */
        isPhone: computed(() => mode.value === 'phone'),
        /** Driven from across the room with arrow keys. */
        isTenFoot: computed(() => mode.value === 'tv'),
        /** Large touch targets, short glances. */
        isCar: computed(() => mode.value === 'car'),
        /** Fingers first: phone, tablet and car. */
        isTouchFirst: computed(() => ['phone', 'tablet', 'car'].includes(mode.value)),
        /** Tools that need a mouse and a keyboard (map editors, wide tables) show here only. */
        hasDeskTools: computed(() => mode.value === 'desktop'),
    };
}
