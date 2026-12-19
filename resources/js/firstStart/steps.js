/**
 * Lane S1: the first start. The front-end owner of the first start's step list and branch logic.
 * The page is resources/js/Pages/FirstStart/Flow.vue. The server half is App\Services\FirstStart\FirstStart.
 *
 * Lane GF1 (one guided-flow engine): THE STEP LIST IS DATA NOW. It lives in
 * resources/flows/first-start.json, in the flow format every guided flow uses (the author contract is
 * at the top of resources/js/flows/definition.js). The branch conditions are conditions of the flow
 * language (resources/js/flows/condition.js), checked by the linter (tests/js/flowEngine.test.mjs and
 * tests/Feature/Flows/FlowLinterTest.php). The path functions are the engine's (resources/js/flows/engine.js).
 *
 * This file is the adapter: it reads the data file and gives the first start the same STEPS and the
 * same functions as before, so Flow.vue and the step screens did not change. What still lives in code:
 * the Flow.vue page itself (sound, language switch, the own-button Next, TapToBegin, finish), the step
 * screens, and the FirstStart::HANDLERS server classes.
 *
 * A step of first-start.json, as this adapter gives it to Flow.vue:
 *    id -> id, screen -> component, chapter, say, variants -> modes, when / valid (conditions, here as
 *    functions (answers, { mode }) => boolean), optional, server, ownButtons -> own, hero, next, overlay, planned.
 *
 * THE STEP SCREEN CONTRACT (unchanged): one Vue file, resources/js/Pages/FirstStart/steps/<component>.vue,
 * with one prop, `flow`:
 *      flow.answers          every answer of the run, by step id (reactive, read only). Its own: flow.mine
 *      flow.mine             this step's answer, or undefined
 *      flow.mode             'box' | 'owner' | 'person';  flow.signedIn: boolean
 *      flow.answer(values)   keeps the step's answer. With `server: true` it calls
 *                            PUT /api/first-start/steps/<id> (the real setting) and keeps what the
 *                            server answers; else PUT /api/first-start/answer. Returns a promise.
 *      flow.confirm(fn)      a screen that shows a default registers fn () => values (or null). Next with no
 *                            answer yet keeps fn()'s values as the answer, so the summary lists the shown
 *                            default too. Skip keeps nothing.
 *      flow.data()           GET /api/first-start/steps/<id>: the lists the step shows (server steps).
 *      flow.say(text)        a new caption (spoken when the voice is on). Use t() text.
 *      flow.blip()           the short choice sound (silent when sound is off).
 *      flow.next()           goes on, as the Next button does.
 *      flow.back()           goes one screen back, as the Back button does.
 *      flow.signIn()         tells the engine that a person is now signed in (the who step made the owner).
 *      flow.sound            { all, music } the two sound buttons; flow.setSound({ all?, music? })
 *      flow.hear(voice, tempo)  plays the voice sample of the box.
 *    Markup: use the classes of resources/css/cga/first-start.css (fs-head, fs-opts, fs-opt, fs-switch).
 *    An option is a <button role="radio" aria-checked> (or role="checkbox"), so arrows and Enter work
 *    on a TV (lib/tvFocus.js) and a check mark shows the choice, never colour alone.
 *    own (ownButtons in the data): the screen marks its go-on button with data-fs-next; that button
 *    hides in the stage and the nav Next presses it. The screen calls flow.next() when it is done.
 *
 * SERVER CLASS (only for a step that changes a real setting): implement
 * App\Services\FirstStart\FirstStartStep (data, rules, apply) and add it to FirstStart::HANDLERS.
 * apply() must be safe to run twice: the owner gets the box's answers again at sign-up.
 * English text goes in resources/js/i18n/locales/en/c_firststart.json. Test the branch in
 * tests/js/firstStartSteps.test.mjs.
 */
import definition from '../../flows/first-start.json' with { type: 'json' };
import { evaluate } from '../flows/condition.js';
import * as engine from '../flows/engine.js';

/** The first-start definition as data (resources/flows/first-start.json). */
export const DEFINITION = definition;

export const MODES = Object.freeze(['box', 'owner', 'person']);

/** The sound buttons in the corner of every screen keep their answer under this id. */
export const SOUND_STEP = 'sound';

const rule = (cond) => (answers, facts = {}) => evaluate(cond, { answers: answers || {}, facts: facts || {} });

/** One step of the data file in the shape Flow.vue reads. */
function adapt(s) {
    const out = { id: s.id, component: s.screen, chapter: s.chapter };
    if (s.say !== undefined) out.say = s.say;
    if (s.overlay) out.overlay = true;
    if (s.planned) out.planned = true;
    if (s.hero) out.hero = true;
    if (s.next !== undefined) out.next = s.next;
    if (s.server) out.server = true;
    if (s.ownButtons) out.own = true;
    if (s.optional) out.optional = true;
    if (s.variants !== undefined) out.modes = Object.freeze([...s.variants]);
    if (s.when !== undefined) out.when = rule(s.when);
    if (s.valid !== undefined) out.valid = rule(s.valid);
    return Object.freeze(out);
}

/** The step list, in flow order. "tap" is the overlay before the first screen; it is never a position. */
export const STEPS = Object.freeze(definition.steps.map(adapt));

const BY_ID = new Map(STEPS.map((s) => [s.id, s]));
const facts = (mode) => ({ variant: mode, mode });

export function stepById(id) {
    return BY_ID.get(id) || null;
}

/** True when the step shows in this run: built, in this mode, and its condition holds. */
export function isShown(step, answers = {}, mode = 'box') {
    return engine.isShown(step, answers || {}, facts(mode));
}

/** The ids of the screens this run shows, in order. */
export function pathFor(answers = {}, mode = 'box') {
    return engine.pathFor(STEPS, answers, facts(mode));
}

/** The first screen of a run. */
export function firstStep(answers = {}, mode = 'box') {
    return engine.firstStep(STEPS, answers, facts(mode));
}

/** The next shown screen after this one, or null at the end of the built flow. */
export function nextStep(id, answers = {}, mode = 'box') {
    return engine.nextStep(STEPS, id, answers, facts(mode));
}

/** The shown screen before this one, or null on the first. */
export function prevStep(id, answers = {}, mode = 'box') {
    return engine.prevStep(STEPS, id, answers, facts(mode));
}

/**
 * Where a run resumes: the kept position when it still shows; else the next screen that shows after
 * it (a step became planned, or an answer changed the branch); else the first screen.
 */
export function resumeAt(at, answers = {}, mode = 'box') {
    return engine.resumeAt(STEPS, at, answers, facts(mode));
}

/** True when Next may go on from this screen. */
export function canGoOn(id, answers = {}) {
    return engine.canGoOn(STEPS, id, answers || {}, {});
}

/**
 * True when the engine goes on from this screen. A screen with its own buttons (own: true) that
 * calls flow.next() has decided (its answer, or its own Skip): it goes on whatever the state of its
 * marked go-on button. Any other move needs the screen to be valid (canNext).
 */
export function shouldGoOn(step, fromStep, canNext) {
    if (step?.own && fromStep === true) return true
    return Boolean(canNext)
}

/** The caption key of a screen. */
export function captionKey(id, answers = {}, mode = 'box') {
    const step = stepById(id);
    if (!step || !step.say) return null;
    return typeof step.say === 'function' ? step.say(answers || {}, mode) : step.say;
}

/** The progress of a screen: position, count, percent and chapter key. */
export function progress(id, answers = {}, mode = 'box') {
    const p = engine.progress(STEPS, id, answers, facts(mode));
    return { ...p, chapter: p.chapter || 'welcome' };
}
