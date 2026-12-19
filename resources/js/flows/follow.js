/**
 * Lane F29-W1: one run, one position. A run may be moved somewhere else while this page shows it:
 * by voice (App\Services\Flows\Spoken\SpokenFlows), or on another screen of the same person. The
 * follower asks the server for the run at a calm pace and hands a changed run to the navigator
 * (navigator.adopt), so the page shows the step the run is on.
 *
 * Kept free of Vue and of the DOM, so it is tested on its own (tests/js/flowFollow.test.mjs).
 *
 * createFollower({ nav, api, everyMs?, visible?, onMoved?, timers? })
 *   nav      the navigator of the page (state, adopt)
 *   api      { state() } resolves to the run state (runClient.state)
 *   everyMs  the pause between two asks (default 2500)
 *   visible  () => boolean: a hidden page does not ask
 *   onMoved  ({ from, to, finished, run }) after the page took a run moved elsewhere
 *   timers   { setTimeout, clearTimeout } (the tests pass their own)
 *
 * The page's own moves always win. An ask is skipped while the page moves, acts or reads, and an
 * answer that comes back after the page moved in the meantime is dropped: it is older than what
 * the page holds. A failed ask is tried again at the next pause; it shows no error.
 */
export function createFollower({ nav, api, everyMs = 2500, visible = () => true, onMoved = () => {}, timers = globalThis }) {
    let timer = null;
    let on = false;
    let asking = false;

    /** One ask. Answers true when the page took a moved run. */
    async function tick() {
        const state = nav.state;
        if (asking || state.busy || !visible()) return false;
        const seq = state.moves;
        asking = true;
        let run = null;
        try {
            run = await api.state();
        } catch {
            return false;
        } finally {
            asking = false;
        }
        // The page moved, or is moving, since the ask: its own answer is the newer one.
        if (!run || state.busy || state.moves !== seq) return false;
        const from = state.at;
        if (!nav.adopt(run)) return false;
        onMoved({ from, to: state.at, finished: state.finished, run });
        return true;
    }

    function plan() {
        if (!on) return;
        timer = timers.setTimeout(async () => {
            await tick();
            plan();
        }, everyMs);
        // In a test under Node the pause never holds the process open. A browser has no unref.
        timer?.unref?.();
    }

    return {
        tick,
        start() {
            if (on) return;
            on = true;
            plan();
        },
        stop() {
            on = false;
            if (timer !== null) timers.clearTimeout(timer);
            timer = null;
        },
    };
}
