/**
 * Lane S1: the first start. THE ONE OWNER OF THE STEP LIST AND THE BRANCH LOGIC in the front end.
 * The page is resources/js/Pages/FirstStart/Flow.vue. The server half is App\Services\FirstStart\FirstStart.
 *
 * ============================================================================================
 * CONTRACT FOR STEP AUTHORS
 * ============================================================================================
 *
 * 1. LIST THE STEP HERE. One entry in STEPS, in flow order:
 *      { id, component, chapter, say, valid?, when?, modes?, optional?, server?, planned?, hero?, next? }
 *    id         kebab-case, unique. It is the key of the step's answer and its server address.
 *    component  the file name of resources/js/Pages/FirstStart/steps/<component>.vue.
 *    chapter    the key of the progress label: c_firststart.ch_<chapter>.
 *    say        the key of the assistant caption: c_firststart.<say>. The box's own voice speaks it.
 *               Or a function (answers, mode) => key, when the caption depends on earlier answers.
 *    valid      (answers) => boolean. Next stays off until it is true. Absent: always valid.
 *    when       (answers, { mode }) => boolean. The branch condition. False: the step is skipped.
 *    modes      the runs that show the step: 'box' (no person yet, the full flow), 'owner' (the owner
 *               runs it again), 'person' (a new person on a box with an owner, the short version).
 *               Absent: every mode.
 *    optional   true: the "Skip for now" button shows. A skipped step keeps no answer.
 *    server     true: the step has a server class (FirstStart::HANDLERS) and saves through
 *               PUT /api/first-start/steps/<id>. Absent: the answer is kept by PUT /api/first-start/answer.
 *    planned    true: the step is not built yet. The engine skips it. A lane that builds the step
 *               writes the component, removes `planned` and, if it changes a setting, adds a server class.
 *    own        true: the screen has its own buttons (a lane component that emits done). The screen
 *               marks its go-on button with data-fs-next; that button hides in the stage and the nav
 *               Next (always shown) presses it, with its words and its disabled state. The screen
 *               calls flow.next() when it is done.
 *    hero       true: the centred welcome layout. next: the key of the Next button label.
 *
 * 2. WRITE THE STEP: one Vue file, resources/js/Pages/FirstStart/steps/<component>.vue. It gets one
 *    prop, `flow`, and uses only it:
 *      flow.answers          every answer of the run, by step id (reactive, read only). Its own: flow.mine
 *      flow.mine             this step's answer, or undefined
 *      flow.mode             'box' | 'owner' | 'person';  flow.signedIn: boolean
 *      flow.answer(values)   keeps the step's answer. With `server: true` it calls
 *                            PUT /api/first-start/steps/<id> (the real setting) and keeps what the
 *                            server answers; else PUT /api/first-start/answer. Returns a promise.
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
 *
 * 3. SERVER CLASS (only for a step that changes a real setting): implement
 *    App\Services\FirstStart\FirstStartStep (data, rules, apply) and add it to FirstStart::HANDLERS.
 *    apply() must be safe to run twice: the owner gets the box's answers again at sign-up.
 *
 * 4. ENGLISH TEXT goes in resources/js/i18n/locales/en/c_firststart.json.
 *
 * 5. TEST the branch in tests/js/firstStartSteps.test.mjs.
 * ============================================================================================
 */

export const MODES = Object.freeze(['box', 'owner', 'person']);

/* The later screens the answers of "What you want" add. The server owns the map
   (App\Services\FirstStart\FirstStartUses::MAP); its answer carries the list as `steps`. */
const adds = (answers, step) => Array.isArray(answers?.uses?.steps) && answers.uses.steps.includes(step);
const started = (answers) => answers?.start?.choice ?? 'new';
const notRestore = (answers) => started(answers) !== 'restore';

/** The sound buttons in the corner of every screen keep their answer under this id. */
export const SOUND_STEP = 'sound';

/** The step list, in flow order. "tap" is the overlay before the first screen; it is never a position. */
export const STEPS = Object.freeze([
    { id: 'tap', component: 'TapToBegin', chapter: 'welcome', overlay: true },
    { id: 'welcome', component: 'Welcome', chapter: 'welcome', say: 'say_welcome', hero: true, next: 'btn_begin' },
    { id: 'language', component: 'Language', chapter: 'your_way', say: 'say_language', server: true,
        valid: (a) => Boolean(a?.language?.locale) },
    { id: 'look', component: 'LightDark', chapter: 'seeing', say: 'say_look', server: true, optional: true },
    { id: 'colours', component: 'Colours', chapter: 'seeing', say: 'say_colours', server: true, optional: true },
    { id: 'size', component: 'TextSize', chapter: 'seeing', say: 'say_size', server: true, optional: true },
    { id: 'hearing', component: 'SoundsAndWords', chapter: 'seeing', say: 'say_hearing', server: true, optional: true },
    { id: 'assistant', component: 'Assistant', chapter: 'your_way', say: 'say_assistant', server: true,
        valid: (a) => Boolean(a?.assistant?.mode) },
    { id: 'voice', component: 'Voice', chapter: 'your_way', say: 'say_voice', server: true, optional: true,
        when: (a) => a?.assistant?.mode === 'voice' },

    // Lane S5. "own: true" marks a screen with its own buttons: the engine shows Back only.
    { id: 'start', component: 'StartPoint', chapter: 'getting_started', say: 'say_start', server: true, own: true, modes: ['box'],
        valid: (a) => Boolean(a?.start?.choice) },
    { id: 'find', component: 'FindBox', chapter: 'getting_started', say: 'say_find', own: true, modes: ['box'],
        when: (a) => started(a) === 'join' },
    { id: 'restore', component: 'Restore', chapter: 'getting_started', say: 'say_restore', own: true, modes: ['box'],
        when: (a) => started(a) === 'restore' },
    { id: 'who', component: 'Who', chapter: 'about_you', say: 'say_who', own: true, modes: ['box'], when: notRestore },
    { id: 'home', component: 'Home', chapter: 'about_you', say: 'say_home', own: true, modes: ['box', 'person'], when: notRestore },
    { id: 'uses', component: 'Uses', chapter: 'about_you', say: 'say_uses', own: true, modes: ['box', 'owner'], when: notRestore },
    { id: 'where', component: 'Where', chapter: 'places', say: 'say_where', own: true, modes: ['box', 'owner'], when: notRestore },
    // Skip on "Where is this box?" files no place and skips "Your places" too; "on the move" has no fixed place.
    { id: 'places', component: 'Places', chapter: 'places', say: 'say_places', own: true, modes: ['box', 'owner'],
        when: (a) => notRestore(a) && a?.where?.mode !== 'move' && !a?.where?.skipped },
    { id: 'ready', component: 'Ready', chapter: 'ready', say: 'say_ready', server: true, own: true, modes: ['box'], when: notRestore },
    { id: 'accounts', component: 'Accounts', chapter: 'extras', say: 'say_accounts', server: true, optional: true, modes: ['box', 'owner'],
        when: notRestore },
    { id: 'people', component: 'People', chapter: 'extras', say: 'say_people', server: true, optional: true, modes: ['box', 'owner'],
        when: (a) => notRestore(a) && adds(a, 'people') },
    { id: 'reach', component: 'Reach', chapter: 'extras', say: 'say_reach', own: true, optional: true, modes: ['box', 'owner'],
        when: (a) => notRestore(a) && adds(a, 'reach') },
    { id: 'orgstart', component: 'OrgStart', chapter: 'extras', say: 'say_orgstart', server: true, optional: true, modes: ['box', 'owner'],
        when: (a) => notRestore(a) && adds(a, 'organization'), valid: (a) => Boolean(a?.orgstart?.shape) },
    { id: 'community', component: 'Community', chapter: 'extras', say: 'say_community', server: true, optional: true, modes: ['box', 'owner'],
        when: (a) => notRestore(a) && adds(a, 'community') },
    { id: 'done', component: 'Done', chapter: 'done', say: 'say_done', next: 'btn_open_home' },
]);

const BY_ID = new Map(STEPS.map((s) => [s.id, s]));

export function stepById(id) {
    return BY_ID.get(id) || null;
}

/** True when the step shows in this run: built, in this mode, and its condition holds. */
export function isShown(step, answers = {}, mode = 'box') {
    if (!step || step.overlay || step.planned) return false;
    if (step.modes && !step.modes.includes(mode)) return false;
    if (typeof step.when === 'function' && !step.when(answers || {}, { mode })) return false;
    return true;
}

/** The ids of the screens this run shows, in order. */
export function pathFor(answers = {}, mode = 'box') {
    return STEPS.filter((s) => isShown(s, answers, mode)).map((s) => s.id);
}

/** The first screen of a run. */
export function firstStep(answers = {}, mode = 'box') {
    return pathFor(answers, mode)[0] || null;
}

/** The next shown screen after this one, or null at the end of the built flow. */
export function nextStep(id, answers = {}, mode = 'box') {
    const at = STEPS.findIndex((s) => s.id === id);
    for (let i = at + 1; i < STEPS.length; i++) {
        if (isShown(STEPS[i], answers, mode)) return STEPS[i].id;
    }
    return null;
}

/** The shown screen before this one, or null on the first. */
export function prevStep(id, answers = {}, mode = 'box') {
    const at = STEPS.findIndex((s) => s.id === id);
    for (let i = at - 1; i >= 0; i--) {
        if (isShown(STEPS[i], answers, mode)) return STEPS[i].id;
    }
    return null;
}

/**
 * Where a run resumes: the kept position when it still shows; else the next screen that shows after
 * it (a step became planned, or an answer changed the branch); else the first screen.
 */
export function resumeAt(at, answers = {}, mode = 'box') {
    const step = stepById(at);
    if (step && isShown(step, answers, mode)) return at;
    if (step) {
        const next = nextStep(at, answers, mode);
        if (next) return next;
    }
    return firstStep(answers, mode);
}

/** True when Next may go on from this screen. */
export function canGoOn(id, answers = {}) {
    const step = stepById(id);
    return !step || typeof step.valid !== 'function' || Boolean(step.valid(answers || {}));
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
    const path = pathFor(answers, mode);
    const index = Math.max(0, path.indexOf(id));
    const count = path.length;
    return {
        index,
        count,
        pct: count > 1 ? Math.round((index / (count - 1)) * 100) : 100,
        chapter: stepById(id)?.chapter || 'welcome',
    };
}
