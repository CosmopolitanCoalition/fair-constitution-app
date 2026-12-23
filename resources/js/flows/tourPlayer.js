/**
 * Lane T1: the player of the grand tour, kept free of Vue, of the network and of sound so it is
 * tested on its own (tests/js/flowTour.test.mjs). The flow page (Pages/Flows/Run.vue) makes one
 * when it has a `tour` prop (App\Http\Controllers\Flows\FlowTourController::play).
 *
 * The tour plays ONE flow on its practice run: for each step it waits until the assistant line is
 * said, does what a person would do, shows it, and goes on. The script is a `prove` walk of the
 * flow's scenario (App\Services\Flows\Tour\FlowTour::script): no second script is written. A
 * flow with more than one walk has one tour run per walk: each walk is a branch of the flow.
 *
 *   an info step, or an own step with no answer in the script   the tour goes on
 *   a choice, input or own step with an answer in the script     the tour keeps that answer, the
 *                                                                screen is drawn again with it, the tour goes on
 *   an act step                                                  the tour does the act (rehearsed on the
 *                                                                server: nothing is saved), shows its answer, goes on
 *   a check step                                                 the tour waits for the viewer; in "watch"
 *                                                                the node answers it (the page sends
 *                                                                { watch: true }; the right answers
 *                                                                never come to the page, work row W-1030)
 *
 * An answer of the script that is a text "read.<step>.<path>" is the value at that path in what the
 * step read (`*` takes every item of a list), as App\Services\Flows\Practice\PracticeProver::resolve
 * reads it: an own screen is answered with the ids it was shown.
 *
 * createTourPlayer({ nav, script, tour, hooks, sleep })
 *   nav      the navigator of the page (flows/navigator.js)
 *   script   { answers, sealed }
 *   tour     an object to keep the state in (Run.vue passes a reactive one):
 *            status  'paused' | 'playing' | 'waiting' (the viewer answers a check) | 'stopped' (a step
 *                    did not go on) | 'summary' (the flow is over and its summary shows) | 'ended'
 *                    (the next flow opens)
 *            summary the text of the summary of the flow, while it shows
 *            held    true when the viewer paused on the summary: the next flow waits for Next
 *            doing   '' | 'answer' | 'act' | 'check' | 'wait_check'   what the tour does on this step
 *   hooks    say()        says the assistant line of the step on screen again
 *            hush()       stops the voice
 *            caption()    the assistant line of the step on screen
 *            voice()      true when a voice says the lines
 *            speaking()   true while the voice speaks
 *            coming()     true while the box still makes the sound of the line
 *            readMs()     the time a viewer needs to read the screen, in ms
 *            redraw()     draws the screen of the step again (it then shows the kept answer)
 *            watch()      true in "watch": the tour answers the check questions
 *            summary()    the short summary of what the flow did, and which flow is next (summaryText)
 *            speak(text)  shows and says a text in the place of the assistant line
 *            ended(how)   the flow is over: 'finished' or 'skipped'
 *   sleep    (ms) => Promise   (a test passes one that does not wait)
 *
 * The controls: play(), pause(), nextStep(), backStep(), repeat(), skipFlow(), command(word). Each one
 * ends the wait of the one before it, so a control never waits on the voice.
 *
 * Work row W-1022. REPEAT says the line of the step on screen again; the tour stays on that step
 * (a playing tour waits for the line again before it does the step). THE SUMMARY: when a flow ends,
 * the screen shows and the voice says a short summary of what the flow did and which flow is next.
 * The next flow opens on Next, or by itself after the time to read the summary. Repeat says the
 * summary again; Pause holds it until Next or Play.
 */

/**
 * Work row W-1022: the summary of a flow of the tour, from what it did. `w(key, args)` gives the
 * words (catalogue c_flow_tour). `title` the flow, `branch` the branch that played (or null),
 * `acts` the titles of the acts the tour did, `next` the title of the next stop (or null: the last).
 */
export function summaryText({ title = '', branch = null, acts = [], next = null, w = (k) => k } = {}) {
    const parts = [w('sum_done', { title })];
    if (branch) parts.push(w('sum_branch', { branch }));
    parts.push(acts.length ? w('sum_acts', { acts: acts.join('; ') }) : w('sum_no_acts'));
    parts.push(next ? w('sum_next', { title: next }) : w('sum_last'));
    return parts.filter(Boolean).join(' ');
}

/** The value of a script answer: a text "read.<step>.<path>" is read from what the steps read. */
export function resolveRead(v, reads) {
    if (Array.isArray(v)) return v.map((x) => resolveRead(x, reads));
    if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, resolveRead(x, reads)]));
    if (typeof v !== 'string' || !v.startsWith('read.')) return v;
    let at = [reads];
    for (const part of v.split('.').slice(1)) {
        const next = [];
        for (const node of at) {
            if (part === '*' && node && typeof node === 'object') next.push(...Object.values(node));
            else if (node && typeof node === 'object' && Object.prototype.hasOwnProperty.call(node, part)) next.push(node[part]);
        }
        at = next;
    }
    return v.includes('.*') ? at : at[0] ?? null;
}

/** The steps whose reads a script answer names. */
export function readSteps(v, out = new Set()) {
    if (Array.isArray(v)) v.forEach((x) => readSteps(x, out));
    else if (v && typeof v === 'object') Object.values(v).forEach((x) => readSteps(x, out));
    else if (typeof v === 'string' && v.startsWith('read.')) {
        const id = v.split('.')[1];
        if (id) out.add(id);
    }
    return out;
}

/** The spoken controls of the tour, each with its list of words (c_flow_tour, words_<control>). */
export const TOUR_CONTROLS = ['next', 'back', 'pause', 'play', 'skip', 'repeat'];

/** The words of the page with no marks, in lower case, single spaces. */
export function plainWords(text) {
    return String(text || '').toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
}

/**
 * The control a viewer said: 'next' | 'back' | 'pause' | 'play' | 'skip' | 'repeat' | null. `lists` holds the
 * words of each control in the viewer's language (the catalogue c_flow_tour, keys words_*: one
 * list, commas between the words). Only a whole phrase that is one of the words counts, so a word
 * inside the line the voice itself says never moves the tour.
 */
export function tourWord(said, lists) {
    const heard = plainWords(said);
    if (!heard) return null;
    for (const control of TOUR_CONTROLS) {
        const words = String(lists?.[control] || '').split(',').map(plainWords).filter(Boolean);
        if (words.includes(heard)) return control;
    }
    return null;
}

/**
 * The control of a key of a remote or a keyboard, or null: the media keys of a remote, and Space
 * when the focus is on no control (`free`). 'toggle' is Play or Pause, whichever applies.
 */
export function tourKey(e, free = false) {
    const key = e?.key;
    if (key === 'MediaPlayPause' || (free && (key === ' ' || key === 'Spacebar'))) return 'toggle';
    if (key === 'MediaPlay') return 'play';
    if (key === 'MediaPause' || key === 'MediaStop') return 'pause';
    if (key === 'MediaTrackNext') return 'skip';
    if (key === 'MediaFastForward') return 'next';
    if (key === 'MediaTrackPrevious' || key === 'MediaRewind') return 'back';
    return null;
}

/** The time a viewer needs for a text of `chars` letters, in ms: between `min` and `max`. */
export function readingMs(chars, per = 45, min = 1500, max = 9000) {
    return Math.max(min, Math.min(max, Math.round((Number(chars) || 0) * per)));
}

const ANSWERED = ['choice', 'input', 'check'];


export function createTourPlayer({ nav, script = {}, tour = {}, hooks = {}, sleep = (ms) => new Promise((r) => setTimeout(r, ms)) }) {
    const state = nav.state;
    const answers = script.answers || {};
    const sealedOf = script.sealed || {};
    Object.assign(tour, { status: 'paused', doing: '' });
    // Each control starts a new turn: a wait of an older turn ends without doing anything more.
    let turn = 0;
    const alive = (mine) => mine === turn;
    const h = (name, ...args) => (typeof hooks[name] === 'function' ? hooks[name](...args) : undefined);

    async function wait(ms, mine) {
        for (let left = ms; left > 0 && alive(mine); left -= 100) await sleep(Math.min(100, left));
    }

    /* Until the read of the step has landed and no move is under way. */
    async function settled(mine) {
        for (let t = 0; alive(mine) && nav.waiting() && t < 60000; t += 100) await sleep(100);
    }

    /* Until the assistant line is said, then the time to read the screen. With no voice: the time to read the line too. */
    async function heard(mine, text = null) {
        const line = readingMs(String(text ?? h('caption') ?? '').length, 55, 1800, 15000);
        if (!h('voice')) {
            await wait(line + (h('readMs') || 0), mine);
            return;
        }
        let t = 0;
        // The box makes the sound before it plays: the voice may start a few seconds after the line shows. While the
        // box still makes it the tour waits, as long as the box itself waits for its speech service (WyomingSpeech: 120 s).
        // Seen on Defiant (W-1024): 12 s for the first line after a pause, 90 s while the disk was busy.
        for (; alive(mine) && !h('speaking') && t < (h('coming') ? 120000 : 8000); t += 100) await sleep(100);
        if (h('speaking')) {
            for (let s = 0; alive(mine) && h('speaking') && s < 180000; s += 100) await sleep(100);
        } else {
            await wait(Math.max(0, line - t), mine);
        }
        await wait(h('readMs') || 0, mine);
    }

    /* What the steps a script value names read, by step id. */
    async function readsFor(value) {
        const reads = {};
        for (const id of readSteps(value)) reads[id] = (await nav.read(id)) || {};
        return reads;
    }

    async function go(s) {
        const open = state.run.answers?.[s.id] === undefined;
        // An optional step the script does not answer is passed with "Skip for now" (an own screen too:
        // its rule may need an answer the tour does not give).
        const r = s.optional && open && (ANSWERED.includes(s.kind) || s.kind === 'own') ? await nav.skip() : await nav.next({ decided: true });
        return r === 'finished' ? 'finished' : r === 'moved' ? 'moved' : 'stop';
    }

    /* Keeps an answer of the script and draws the screen again with it. */
    async function keep(s, values, mine, linger) {
        nav.setDraft(null);
        try {
            await nav.keep(s.id, values);
        } catch {
            return false;
        }
        h('redraw');
        if (linger) await wait(linger, mine);
        return true;
    }

    /**
     * Does the step on screen as a person would, then goes on. Answers 'moved', 'finished', 'wait'
     * (the viewer answers the check), 'stop' (the step did not go on) or null (another control took over).
     */
    async function perform(mine, linger) {
        const s = nav.step();
        if (!s) return 'finished';
        await settled(mine);
        if (!alive(mine)) return null;
        const id = s.id;
        if (s.kind === 'act') {
            if (!nav.actOf(id) && !s.practice_unavailable) {
                tour.doing = 'act';
                const has = Object.prototype.hasOwnProperty.call(sealedOf, id);
                const sealed = has ? resolveRead(sealedOf[id], await readsFor(sealedOf[id])) : undefined;
                if (!alive(mine)) return null;
                if (!(await nav.act(sealed))) return 'stop';
                // The answer of the act shows: accepted, and what the sample others did.
                if (linger) await wait(linger + (h('readMs') || 0), mine);
            }
        } else if (s.kind === 'check') {
            if (!state.run.answers?.[id]?.passed) {
                if (!h('watch')) {
                    tour.doing = 'wait_check';
                    return 'wait';
                }
                tour.doing = 'check';
                // The node answers the check of a tour run itself: no right answer is on the page.
                if (!(await keep(s, { watch: true }, mine, linger))) return 'stop';
            }
        } else if (Object.prototype.hasOwnProperty.call(answers, id)) {
            tour.doing = 'answer';
            const values = resolveRead(answers[id], await readsFor(answers[id]));
            if (!alive(mine)) return null;
            if (!(await keep(s, values, mine, linger))) return 'stop';
        } else if ((s.kind === 'choice' || s.kind === 'input') && !s.optional && state.run.answers?.[id] === undefined) {
            return 'stop';
        }
        // The screen drawn again may read again: the move waits for it.
        await settled(mine);
        if (!alive(mine)) return null;
        const r = await go(s);
        tour.doing = '';
        return r;
    }

    /* The flow is over: the next flow opens. */
    function close(how) {
        turn++;
        tour.status = 'ended';
        tour.doing = '';
        tour.summary = '';
        tour.held = false;
        h('ended', how);
    }

    /* Work row W-1022: the summary shows and is said; after the time to read it the next flow opens. */
    async function summaryWait(mine) {
        await heard(mine, tour.summary);
        if (alive(mine) && tour.status === 'summary' && !tour.held) close('finished');
    }

    function showSummary() {
        const mine = ++turn;
        tour.status = 'summary';
        tour.doing = '';
        tour.held = false;
        tour.summary = String(h('summary') || '');
        h('speak', tour.summary);
        summaryWait(mine);
    }

    function land(r) {
        if (r === 'finished') {
            showSummary();
        } else if (r === 'wait') tour.status = 'waiting';
        else if (r === 'stop') tour.status = 'stopped';
        return r;
    }

    async function run(mine) {
        while (alive(mine)) {
            await settled(mine);
            await heard(mine);
            if (!alive(mine)) return;
            const r = await perform(mine, 1800);
            if (!alive(mine) || r === null) return;
            if (land(r) !== 'moved') return;
            // The page says the line of the new step itself (its watch of the step).
            await sleep(0);
        }
    }

    const player = {
        tour,
        /** Plays from the step on screen. The line of the step is said again first. */
        play() {
            if (tour.status === 'ended') return;
            if (tour.status === 'summary') {
                // A held summary goes on: the next flow opens after the time to read it.
                tour.held = false;
                summaryWait(++turn);
                return;
            }
            const mine = ++turn;
            tour.status = 'playing';
            tour.doing = '';
            h('say');
            run(mine);
        },
        pause() {
            if (tour.status === 'ended') return;
            if (tour.status === 'summary') {
                // The summary stays on the screen; the next flow waits for Next or Play.
                turn++;
                tour.held = true;
                h('hush');
                return;
            }
            turn++;
            tour.status = 'paused';
            tour.doing = '';
            h('hush');
        },
        toggle() {
            if (tour.status === 'playing' || (tour.status === 'summary' && !tour.held)) player.pause();
            else player.play();
        },
        /**
         * One step on, now: the tour does the step on screen without waiting for the voice. A tour
         * that was playing, or waiting for the viewer, plays on from the new step; a paused tour stays paused.
         */
        async nextStep() {
            if (tour.status === 'ended') return null;
            // On the summary, Next opens the next flow now.
            if (tour.status === 'summary') {
                close('finished');
                return 'finished';
            }
            const was = tour.status;
            const mine = ++turn;
            const s = nav.step();
            // A check the viewer answers: Next goes on when it is answered; the tour never answers it outside "watch".
            const r = await perform(mine, 0);
            if (!alive(mine) || r === null) return null;
            if (r === 'wait') {
                tour.status = 'waiting';
                h('need', s);
                return r;
            }
            if (land(r) === 'moved') {
                if (was === 'playing' || was === 'waiting') {
                    tour.status = 'playing';
                    run(mine);
                } else tour.status = 'paused';
            }
            return r;
        },
        /** One step back. The tour pauses there. */
        async backStep() {
            if (tour.status === 'ended' || tour.status === 'summary') return null;
            turn++;
            tour.status = 'paused';
            tour.doing = '';
            h('hush');
            return nav.back();
        },
        /**
         * Work row W-1022: says the line of the step on screen again, and the tour stays on that step.
         * A playing tour waits for the line again before it does the step; a paused or waiting tour
         * stays as it is. On the summary, the summary is said again.
         */
        repeat() {
            if (tour.status === 'ended') return;
            if (tour.status === 'summary') {
                const mine = ++turn;
                h('hush');
                h('speak', tour.summary);
                if (!tour.held) summaryWait(mine);
                return;
            }
            const mine = ++turn;
            h('hush');
            h('say');
            if (tour.status === 'playing') {
                tour.doing = '';
                run(mine);
            }
        },
        /** Leaves this flow for the next one of the tour. */
        skipFlow() {
            h('hush');
            close('skipped');
        },
        /** A control by its name (a spoken word, a key of a remote). Answers true when it was one. */
        command(word) {
            if (word === 'toggle') player.toggle();
            else if (word === 'next') player.nextStep();
            else if (word === 'back') player.backStep();
            else if (word === 'pause') player.pause();
            else if (word === 'play') player.play();
            else if (word === 'skip') player.skipFlow();
            else if (word === 'repeat') player.repeat();
            else return false;
            return true;
        },
        /** Ends every wait (the page goes away). */
        stop() {
            turn++;
        },
    };
    return player;
}
