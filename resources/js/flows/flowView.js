/**
 * The screen side of the flow page (Pages/Flows/Run.vue), kept free of Vue so a test mounts a
 * screen with the same `flow` prop the page gives it (tests/js/flowPageWalk.test.mjs).
 *
 * screenName(step)  the component file name of a step's screen: an `own` step names it; any other
 *                   kind uses its `screen` when it names one (an info step that reads facts), else
 *                   the built-in screen of the kind.
 * flowView({ step, nav, state, t, cite, chapterText, next, back, say, blip })
 *                   the one prop of a screen. Its getters read the navigator state when the screen
 *                   draws, so a changed state never makes a new screen.
 */
export const BUILT_IN = Object.freeze({ choice: 'Choice', input: 'Input', info: 'Info', act: 'Act', check: 'Check' });

export function screenName(s) {
    if (!s) return null;
    return s.kind === 'own' ? s.screen || null : s.screen || BUILT_IN[s.kind] || null;
}

export function flowView({ step: s, nav, state, t, cite, chapterText = '', next, back, say, blip }) {
    const practice = state.run?.mode === 'practice';
    return {
        step: s,
        get mine() { return state.run.answers?.[s?.id] },
        get answers() { return state.run.answers || {} },
        get busy() { return state.busy },
        // The words of a running act: a practice act builds the sample world first and takes seconds.
        get busyText() { return t(practice ? 'practice_checking' : 'act_filing') },
        get words() { return state.words },
        get lastAct() { return state.lastAct },
        get readFailed() { return state.readFailed },
        cite,
        get actRecord() { return nav.actOf(s?.id) },
        // Lane GF4: a step of the flow by id (the act screen shows a choice by its option's label).
        stepOf: (id) => (typeof nav.stepById === 'function' ? nav.stepById(id) : null),
        // Lane GF3-B: the act records of the run, by step id (a result screen reads an earlier act).
        get acts() { return state.run.acts || {} },
        mode: state.run?.mode,
        chapterText,
        t,
        answer: (values) => nav.answer(values),
        setDraft: (values) => nav.setDraft(values),
        next,
        back,
        act: (sealed) => nav.act(sealed),
        read: () => nav.read(s?.id),
        say,
        blip,
    };
}
