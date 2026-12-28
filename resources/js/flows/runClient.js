/**
 * Lane GF1: the flow API as the navigator reads it (App\Http\Controllers\Flows\FlowController).
 * Every call carries the run mode and the subject, so a practice run and a real run never mix.
 */
export function createRunClient({ flow, mode = 'real', subject = '', fetcher, errorText = 'error', onSignIn = null, onHeld = null, wait = (ms) => new Promise((ok) => setTimeout(ok, ms)) }) {
    const base = '/api/flows/' + encodeURIComponent(flow);
    const q = '?mode=' + encodeURIComponent(mode) + (subject ? '&subject=' + encodeURIComponent(subject) : '');

    async function call(method, path, body) {
        const r = await fetcher(base + path + q, {
            method,
            headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        const j = await r.json().catch(() => ({}));
        // The run waits for a person now: the setup was finished on another device (onSignIn opens the sign-in).
        if (r.status === 403 && onSignIn) onSignIn();
        // Another device has the run now (BoxClaim): the page shows that (Pages/Flows/Held.vue).
        if (r.status === 423 && onHeld) onHeld();
        if (!r.ok) throw Object.assign(new Error(j.message || errorText), { status: r.status });
        return j;
    }

    /* W-0616: a small box that is still starting its parts can stop for a moment. A page that got no
     * data then stayed empty, with no way to go on. A read changes nothing, so it is asked again. */
    async function readAgain(path) {
        for (const ms of [2000, 4000, 8000]) {
            try {
                return await call('GET', path);
            } catch (e) {
                if (e.status && ![409, 429].includes(e.status) && e.status < 500) throw e;
                await wait(ms);
            }
        }
        return call('GET', path);
    }

    return {
        speakUrl: base + '/speak',
        state: () => call('GET', ''),
        answer: (step, answer) => call('PUT', '/answer', { step, answer }),
        position: (at) => call('PUT', '/position', { at }),
        // skip: "Skip for now" on an optional step (the server then does not wait for the step's `valid`).
        next: (from, skip = false) => call('POST', '/next', skip ? { from, skip: true } : { from }),
        back: (from) => call('POST', '/back', { from }),
        restart: () => call('POST', '/restart'),
        // The run of a box goes on, on a phone, and back at the first screen (flows/handover.js).
        offerPhone: () => call('POST', '/handover'),
        takeOver: (code) => call('POST', '/handover/take', { code }),
        goOnHere: () => call('POST', '/handover/back'),
        finish: () => call('POST', '/finish'),
        // sealed: the values a sealed act step sends from its screen (lane GF3-B); never kept.
        act: (step, sealed) => call('POST', '/acts/' + encodeURIComponent(step), sealed ? { sealed } : undefined),
        read: (step) => readAgain('/steps/' + encodeURIComponent(step)),
    };
}
