/**
 * Lane GF1: the step navigation of the flow page (Pages/Flows/Run.vue), kept free of Vue and of
 * the network so it is tested on its own (tests/js/flowEngine.test.mjs).
 *
 * The server keeps the position and decides Next and Back (App\Services\Flows\FlowRuns); this
 * navigator asks it and shows what it answers. It uses the engine's path rules only to know, before
 * asking, whether Next may go on, whether there is a Back, and the progress.
 *
 * createNavigator({ definition, run, api, state? })
 *   api: { answer(step, values), next(from), back(from), restart(), finish(), act(step), read(step) }
 *        each resolves to the run state (act: { act, again, ...run }; finish: { next, ...run }; read: { words })
 *   state: an object to keep the state in (Run.vue passes a reactive one)
 */
import * as engine from './engine.js';

export function createNavigator({ definition, run, api, state = {} }) {
    const steps = definition.steps;
    Object.assign(state, { run, at: run.at, error: '', busy: false, draft: null, lastAct: null, words: null, finished: Boolean(run.finished), nextUrl: null });

    const facts = () => ({ mode: state.run.mode, variant: null, signed_in: true });
    const answers = () => state.run.answers || {};
    const step = () => steps.find((s) => s.id === state.at) || null;

    function take(r) {
        const { act, again, next, ...rest } = r || {};
        state.run = rest;
        state.at = rest.at;
        state.finished = Boolean(rest.finished);
        return r;
    }

    async function call(fn) {
        if (state.busy) return null;
        state.busy = true;
        state.error = '';
        try {
            return await fn();
        } catch (e) {
            state.error = e?.message || 'error';
            return null;
        } finally {
            state.busy = false;
        }
    }

    const nav = {
        state,
        step,
        /** The act record of the step on screen in this pass, or null. */
        actOf(id = state.at) {
            return state.run.acts?.[id] || null;
        },
        hasBack() {
            return engine.prevStep(steps, state.at, answers(), facts()) !== null;
        },
        isLast() {
            return engine.nextStep(steps, state.at, answers(), facts()) === null;
        },
        progress() {
            return engine.progress(steps, state.at, answers(), facts());
        },
        /** True when Next may go on from the step on screen. */
        canNext() {
            const s = step();
            if (!s) return false;
            if (s.kind === 'act') return Boolean(nav.actOf(s.id));
            // An input step reads its draft as its answer: Next saves the draft first.
            const merged = s.kind === 'input' && state.draft !== null ? { ...answers(), [s.id]: state.draft } : answers();
            if (s.kind === 'input') {
                const values = merged[s.id] ?? {};
                const filled = (s.fields || []).every((f) => !f.required || String(values[f.name] ?? '').trim() !== '');
                if (!filled || (merged[s.id] === undefined && !s.optional)) return false;
            }
            if (s.kind === 'choice' && !s.optional && merged[s.id] === undefined) return false;
            return engine.canGoOn(steps, s.id, merged, facts());
        },
        /** Keeps the draft of an input step; Next saves it. */
        setDraft(values) {
            state.draft = values ? { ...values } : null;
        },
        async answer(values) {
            const id = state.at;
            return call(async () => take(await api.answer(id, values)));
        },
        /** Goes on. Answers 'moved', 'finished' or null (refused or busy). */
        async next() {
            const s = step();
            if (!nav.canNext()) {
                state.error = 'need_pick';
                return null;
            }
            if (s.kind === 'input' && state.draft !== null) {
                const saved = await nav.answer(state.draft);
                if (!saved) return null;
                state.draft = null;
            }
            const r = await call(async () => take(await api.next(s.id)));
            if (!r) return null;
            state.lastAct = null;
            state.words = null;
            return state.finished ? 'finished' : 'moved';
        },
        /** Skips an optional step: Next with no answer. */
        async skip() {
            const s = step();
            if (!s?.optional) return null;
            state.draft = null;
            const r = await call(async () => take(await api.next(s.id)));
            return r ? (state.finished ? 'finished' : 'moved') : null;
        },
        async back() {
            if (!nav.hasBack()) return null;
            state.draft = null;
            const r = await call(async () => take(await api.back(state.at)));
            state.lastAct = null;
            state.words = null;
            return r ? 'moved' : null;
        },
        async restart() {
            state.draft = null;
            return call(async () => take(await api.restart()));
        },
        async finish() {
            const r = await call(async () => take(await api.finish()));
            if (r) state.nextUrl = r.next || '/';
            return r;
        },
        /** Performs the act of the step on screen. The server files it once. */
        async act() {
            const id = state.at;
            const r = await call(async () => take(await api.act(id)));
            if (r) state.lastAct = { ...r.act, again: Boolean(r.again) };
            return r;
        },
        async read() {
            const id = state.at;
            const r = await call(async () => api.read(id));
            if (r && state.at === id) state.words = r.words ?? null;
            return r;
        },
    };
    return nav;
}
