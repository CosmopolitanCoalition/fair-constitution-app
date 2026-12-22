/**
 * The driving rule of the car layout (work row W-0925).
 *
 * A screen paired with the car layout knows two states: moving and parked. While the car moves,
 * the pages of the car layout show no typing field and no message body. The driver speaks, and
 * the car reads aloud. When the car is parked the fields and the bodies are back.
 *
 * The state comes from a speed in metres per second. Two sources give a speed:
 *   device     the position service of the browser (GeolocationCoordinates.speed);
 *   simulated  a "car:speed" event on the window, with the speed in event.detail.mps. The node
 *              turns this source on (config devices.car_speed_source), for a development box.
 *
 * The rule: a speed at or above the moving limit means moving at once. A speed below the limit
 * means parked only after it stayed below the limit for the hold time, so a short stop in traffic
 * does not bring the typing fields back. With no speed known the screen counts as parked, as
 * before this rule existed.
 */
import { readonly, ref } from 'vue';

/** The limits used when the node names none. */
export const MOTION_DEFAULTS = Object.freeze({ movingMps: 2, parkedAfterS: 10 });

/** The name of the event of the simulated source. */
export const SPEED_EVENT = 'car:speed';

/** The name of the event that presses the voice button of the car bar. */
export const TALK_EVENT = 'car:talk';

/** The limits of the rule, with a safe value for each part that is missing or not a number. */
export function motionRule(given = {}) {
    const moving = Number(given?.movingMps ?? given?.moving_mps);
    const hold = Number(given?.parkedAfterS ?? given?.parked_after_s);
    return {
        movingMps: Number.isFinite(moving) && moving > 0 ? moving : MOTION_DEFAULTS.movingMps,
        parkedAfterS: Number.isFinite(hold) && hold >= 0 ? hold : MOTION_DEFAULTS.parkedAfterS,
    };
}

/** The state before any speed is known: parked. */
export const parkedState = () => ({ moving: false, slowSince: null });

/**
 * One step of the rule. Pure: the same state and reading give the same answer.
 * @param {{moving: boolean, slowSince: number|null}} state
 * @param {{mps: number|null, at: number}} reading  the speed, and the time in milliseconds
 * @param {{movingMps: number, parkedAfterS: number}} rule
 */
export function motionStep(state, reading, rule = MOTION_DEFAULTS) {
    const mps = reading?.mps === null || reading?.mps === undefined ? NaN : Number(reading.mps);
    // A reading with no speed in it changes nothing.
    if (!Number.isFinite(mps) || mps < 0) return state;
    if (mps >= rule.movingMps) return { moving: true, slowSince: null };
    if (!state.moving) return { moving: false, slowSince: null };
    const since = state.slowSince ?? reading.at;
    return reading.at - since >= rule.parkedAfterS * 1000 ? { moving: false, slowSince: null } : { moving: true, slowSince: since };
}

/* ------------------------------------------------------------------ the running state */
const moving = ref(false);
let state = parkedState();
let rule = motionRule();
let last = null;
let stops = [];

function mark() {
    moving.value = state.moving;
    try {
        const root = document.documentElement;
        if (state.moving) root.dataset.carMoving = '1';
        else delete root.dataset.carMoving;
    } catch { /* no page to mark */ }
}

/** Give the rule one speed. The time is now unless a test names one. */
export function feedSpeed(mps, at = Date.now()) {
    const n = mps === null || mps === undefined ? NaN : Number(mps);
    if (Number.isFinite(n) && n >= 0) last = n;
    state = motionStep(state, { mps: n, at }, rule);
    mark();
    return state.moving;
}

/** The hold time passes with no new reading: the last speed counts again. */
export function tickMotion(at = Date.now()) {
    return last === null ? state.moving : feedSpeed(last, at);
}

/** Stop the sources and return to parked. */
export function stopCarMotion() {
    for (const stop of stops) { try { stop(); } catch { /* already stopped */ } }
    stops = [];
    state = parkedState();
    last = null;
    mark();
}

/**
 * Start the rule on a screen paired with the car layout. On any other screen it stops: the state
 * is parked and no source runs.
 * @param {{car?: boolean, source?: string, moving_mps?: number, parked_after_s?: number}} how
 */
export function startCarMotion(how = {}) {
    stopCarMotion();
    if (typeof window === 'undefined' || !how.car) return;
    rule = motionRule(how);
    if (how.source === 'simulated') {
        const heard = (e) => feedSpeed(e?.detail?.mps);
        window.addEventListener(SPEED_EVENT, heard);
        stops.push(() => window.removeEventListener(SPEED_EVENT, heard));
    } else {
        try {
            const geo = window.navigator?.geolocation;
            if (geo?.watchPosition) {
                const id = geo.watchPosition((pos) => feedSpeed(pos?.coords?.speed), () => {}, { enableHighAccuracy: true, maximumAge: 2000 });
                stops.push(() => geo.clearWatch(id));
            }
        } catch { /* this screen has no position service: it counts as parked */ }
    }
    const timer = setInterval(() => tickMotion(), 1000);
    stops.push(() => clearInterval(timer));
}

/** The simulated source: say a speed. Used by the simulator strip of the car home page and by tests. */
export function simulateSpeed(mps) {
    try { window.dispatchEvent(new CustomEvent(SPEED_EVENT, { detail: { mps } })); } catch { /* no window */ }
}

/** Press the voice button of the car bar from a page. */
export function pressTalk() {
    try { window.dispatchEvent(new Event(TALK_EVENT)); } catch { /* no window */ }
}

/** Read a text aloud with the speech service of the browser. Returns false when there is none. */
export function readAloud(text) {
    try {
        if (!text || !window.speechSynthesis) return false;
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(String(text));
        u.lang = document.documentElement.lang || 'en-US';
        window.speechSynthesis.speak(u);
        return true;
    } catch { return false; }
}

export function useCarMotion() {
    return { moving: readonly(moving) };
}
