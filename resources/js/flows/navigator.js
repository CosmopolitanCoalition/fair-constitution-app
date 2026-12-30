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
 *
 * Reads. The navigator owns the reads of the steps: one request per step while nothing in the run
 * changes. A second read of a step whose read is under way gets the same answer (never a second
 * request, never a dropped answer); a read of a step read already, with the same answers and acts,
 * answers at once from what came. A changed answer, act or pass makes the next read ask again.
 * `state.inflight[id]` is true while the read of step `id` is under way: Next waits on it.
 *
 * Lane GF7: the facts come from the run (`variant`, `signed_in`), so a flow with variants draws the
 * path its run follows. `keep(id, values)` keeps the answer of a step, or of an extra answer of the
 * flow, and answers what the server kept; it rejects when the server refuses, and it is never
 * dropped: it waits its turn behind a move, and a move waits behind it. `next({ decided })`: a
 * screen with its own buttons has decided to go on; the server still checks. `signIn()`: a person
 * signed in on this page (the first start made the owner).
 *
 * Lane F29-W1: `adopt(run)` takes a run moved elsewhere (flows/follow.js asks for it); `state.moves`
 * counts the answers of the server the page took.
 */
import * as engine from './engine.js';

/** A run's subject, as App\Services\Flows\FlowActs::SUBJECT reads it. */
const SUBJECT = /^[a-z][a-z0-9_-]{0,39}:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/;

/** What a read depends on in a run: a change here makes the next read of a step ask again. */
function stampOf(run) {
    // Work row W-0889: `live` is the stamp of the event the step on screen reads (App\Services\Flows\FlowLive).
    return JSON.stringify([run?.mode, run?.subject, run?.pass, run?.answers || {}, run?.acts || {}, run?.live ?? null]);
}

export function createNavigator({ definition, run, api, state = {} }) {
    const steps = definition.steps;
    Object.assign(state, { run, at: run.at, error: '', busy: false, draft: null, lastAct: null, words: null, readFailed: false, finished: Boolean(run.finished), nextUrl: null, completion: null, training: [], inflight: {}, stamp: stampOf(run), moves: 0, signedIn: false });
    const reads = new Map();

    /*
     * The facts the path reads, as the server makes them (App\Services\Flows\FlowRuns::facts). A
     * run is about one thing (facts.subject.named) when its subject is "<kind>:<uuid>" or it is a
     * practice run (its scenario makes the thing). Without it the page drew a shorter path than the
     * server walks (chamber-vote, court-hearing): a wrong last step, Back and progress.
     */
    const facts = () => ({
        mode: state.run.mode,
        variant: state.run.variant ?? null,
        signed_in: state.signedIn || state.run.signed_in !== false,
        subject: { named: state.run.mode === 'practice' || SUBJECT.test(String(state.run.subject || '')) },
    });
    const answers = () => state.run.answers || {};
    const step = () => steps.find((s) => s.id === state.at) || null;

    /*
     * Takes the server's answer. A new step clears what the last step showed (its act answer and
     * its words) BEFORE `at` changes: the page mounts the new screen as soon as `at` changes, and
     * that screen may start its own read at once (the add-task fault, GF2: the read was refused as
     * busy and the words then wiped, so "Your list" stayed on "Getting the words").
     */
    function take(r) {
        const { act, again, next, completion, training, ...rest } = r || {};
        // Work row W-0889: only the poll carries the stamp of the event. An answer of a move or of
        // an act on the same step keeps the stamp the page holds, so it asks for no read again.
        if (rest.live === undefined && rest.at === state.at && state.run?.live !== undefined) rest.live = state.run.live;
        if (rest.at !== state.at) {
            state.lastAct = null;
            state.words = null;
            state.readFailed = false;
        }
        state.run = rest;
        // Lane F29-W1: every answer of the server counts, so the follower knows an older answer (flows/follow.js).
        state.moves += 1;
        state.stamp = stampOf(rest);
        state.at = rest.at;
        state.finished = Boolean(rest.finished);
        return r;
    }

    /* The words of an info step show on screen as the read answers. */
    function showWords(id, r, failed) {
        if (state.at !== id) return;
        state.words = failed ? '' : typeof r?.words === 'string' ? r.words : '';
        state.readFailed = Boolean(failed);
    }

    /* One request to the run at a time, in the order they were made: a move and a kept answer never race. */
    let tail = Promise.resolve();
    function inTurn(fn) {
        const p = tail.then(fn);
        tail = p.catch(() => {});
        return p;
    }

    async function call(fn) {
        if (state.busy) return null;
        state.busy = true;
        state.error = '';
        try {
            return await inTurn(fn);
        } catch (e) {
            state.error = e?.message || 'error';
            return null;
        } finally {
            state.busy = false;
        }
    }

    const nav = {
        facts,
        state,
        step,
        /** Lane GF4: a step of the definition by id, or null (the act screen names a choice by its label). */
        stepById(id) {
            return steps.find((s) => s.id === id) || null;
        },
        /**
         * Lane F29-W1: takes a run that was moved somewhere else (by voice, or on another screen).
         * Answers true when the page changed. The page's own move wins: nothing is taken while one
         * is under way. A draft stays while the run is on the same step and the same pass.
         */
        adopt(r) {
            if (state.busy || !r || typeof r.at !== 'string') return false;
            if (r.at === state.at && Boolean(r.finished) === state.finished && stampOf(r) === state.stamp) return false;
            if (r.at !== state.at || r.pass !== state.run.pass) state.draft = null;
            state.error = '';
            take(r);
            return true;
        },
        /** The act record of the step on screen in this pass, or null. */
        actOf(id = state.at) {
            return state.run.acts?.[id] || null;
        },
        /** True while a move, an act or the read of the step on screen is under way: Next waits. */
        waiting() {
            return Boolean(state.busy || state.inflight?.[state.at]);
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
            // A practice step that a rehearsal cannot hold goes on: Next records that it was not practised.
            if (s.kind === 'act') return Boolean(nav.actOf(s.id)) || (state.run.mode === 'practice' && Boolean(s.practice_unavailable));
            // An input step reads its draft as its answer: Next saves the draft first.
            const merged = s.kind === 'input' && state.draft !== null ? { ...answers(), [s.id]: state.draft } : answers();
            if (s.kind === 'input') {
                const values = merged[s.id] ?? {};
                const filled = (s.fields || []).every((f) => !f.required || String(values[f.name] ?? '').trim() !== '');
                if (!filled || (merged[s.id] === undefined && !s.optional)) return false;
            }
            if (s.kind === 'choice' && !s.optional && merged[s.id] === undefined) return false;
            if (s.kind === 'check') {
                const values = merged[s.id]?.values || {};
                if (!s.optional && !(s.questions || []).every((q) => typeof values[q.id] === 'string')) return false;
            }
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
        /**
         * Lane GF7: keeps the answer of step `id` (or of an extra answer of the flow). Resolves to
         * what the server kept; rejects when the server refuses (state.error has the words).
         */
        keep(id, values) {
            return inTurn(async () => {
                state.error = '';
                try {
                    const r = take(await api.answer(id, values));
                    return r.answers?.[id];
                } catch (e) {
                    state.error = e?.message || 'error';
                    throw e;
                }
            });
        },
        /** Lane GF7: the lists a `server` step shows. Asked anew each time; it waits on nothing. */
        data(id = state.at) {
            return api.read(id);
        },
        /** Lane GF7: a person signed in on this page. The path reads facts.signed_in. */
        signIn() {
            state.signedIn = true;
        },
        /**
         * Goes on. Answers 'moved', 'finished' or null (refused or busy). decided: a screen with
         * its own buttons said go on (flow.next()); the page's own check is passed over, the
         * server's is not.
         */
        async next({ decided = false } = {}) {
            const s = step();
            // A press while the step still loads or moves does nothing; it is never a refusal.
            if (nav.waiting()) return null;
            if (!decided && !nav.canNext()) {
                state.error = 'need_pick';
                return null;
            }
            if (s.kind === 'input' && state.draft !== null) {
                const saved = await nav.answer(state.draft);
                if (!saved) return null;
                state.draft = null;
            }
            if (s.kind === 'act' && !nav.actOf(s.id)) {
                const recorded = await nav.act();
                if (!recorded) return null;
            }
            const r = await call(async () => take(await api.next(s.id)));
            if (!r) return null;
            return state.finished ? 'finished' : 'moved';
        },
        /** Skips an optional step: Next with no answer. */
        async skip() {
            const s = step();
            if (!s?.optional) return null;
            state.draft = null;
            const r = await call(async () => take(await api.next(s.id, true)));
            return r ? (state.finished ? 'finished' : 'moved') : null;
        },
        async back() {
            if (!nav.hasBack()) return null;
            state.draft = null;
            const r = await call(async () => take(await api.back(state.at)));
            return r ? 'moved' : null;
        },
        async restart() {
            state.draft = null;
            return call(async () => take(await api.restart()));
        },
        async finish() {
            const r = await call(async () => take(await api.finish()));
            if (r) {
                state.nextUrl = r.next || '/';
                state.completion = r.completion || null;
                // Ruling 2026-12-19: the tracks whose training this practice completed.
                state.training = Array.isArray(r.training) ? r.training : [];
            }
            return r;
        },
        /**
         * Performs the act of the step on screen. The server files it once. `sealed`: the values a
         * sealed step sends from its screen (lane GF3-B). A ballot's receipt is kept here only.
         */
        async act(sealed) {
            const id = state.at;
            const r = await call(async () => take(await (sealed ? api.act(id, sealed) : api.act(id))));
            if (r) state.lastAct = { ...r.act, again: Boolean(r.again), ...(r.receipt ? { receipt: r.receipt } : {}) };
            return r;
        },
        /**
         * Reads the step `id` (default: the step on screen). A read never waits on the busy lock of
         * the moves (the screen starts it the moment it shows) and never on sound. A failed read ends
         * the wait: the screen says the words did not come instead of waiting for ever. Answers the
         * read service's answer, or null when it failed.
         */
        read(id = state.at) {
            const have = reads.get(id);
            if (have && have.stamp === state.stamp) {
                if (have.promise) return have.promise;
                if (!have.failed) {
                    showWords(id, have.data, false);
                    return Promise.resolve(have.data);
                }
            }
            const entry = { stamp: state.stamp, promise: null, data: null, failed: false };
            reads.set(id, entry);
            state.inflight = { ...state.inflight, [id]: true };
            entry.promise = (async () => {
                try {
                    entry.data = await api.read(id);
                } catch (e) {
                    entry.failed = true;
                }
                entry.promise = null;
                if (reads.get(id) === entry) {
                    const { [id]: done, ...rest } = state.inflight;
                    state.inflight = rest;
                    showWords(id, entry.data, entry.failed);
                }
                return entry.failed ? null : entry.data;
            })();
            return entry.promise;
        },
    };
    return nav;
}
