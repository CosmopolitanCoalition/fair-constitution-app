/**
 * Lane GF1: the flow API as the navigator reads it (App\Http\Controllers\Flows\FlowController).
 * Every call carries the run mode and the subject, so a practice run and a real run never mix.
 */
export function createRunClient({ flow, mode = 'real', subject = '', fetcher, errorText = 'error' }) {
    const base = '/api/flows/' + encodeURIComponent(flow);
    const q = '?mode=' + encodeURIComponent(mode) + (subject ? '&subject=' + encodeURIComponent(subject) : '');

    async function call(method, path, body) {
        const r = await fetcher(base + path + q, {
            method,
            headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || errorText);
        return j;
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
        finish: () => call('POST', '/finish'),
        // sealed: the values a sealed act step sends from its screen (lane GF3-B); never kept.
        act: (step, sealed) => call('POST', '/acts/' + encodeURIComponent(step), sealed ? { sealed } : undefined),
        read: (step) => call('GET', '/steps/' + encodeURIComponent(step)),
    };
}
