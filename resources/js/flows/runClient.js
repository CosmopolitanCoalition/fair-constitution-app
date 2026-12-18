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
        next: (from) => call('POST', '/next', { from }),
        back: (from) => call('POST', '/back', { from }),
        restart: () => call('POST', '/restart'),
        finish: () => call('POST', '/finish'),
        act: (step) => call('POST', '/acts/' + encodeURIComponent(step)),
        read: (step) => call('GET', '/steps/' + encodeURIComponent(step)),
    };
}
