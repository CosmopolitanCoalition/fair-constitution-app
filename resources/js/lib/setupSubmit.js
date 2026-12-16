/* Setup flow wave V1 (W-0768): the one save helper of every setup step page.
 *
 * A step page gets the prop `setup` from the server (App\Support\SetupRun::props). In the real
 * flow the helper posts the answers to setup.save_url, the one real save address. In the
 * rehearsal it posts them to setup.check_url, which runs the same validation rules and saves
 * nothing; the answer then always goes on to setup.next_url and never reloads the page.
 *
 * This file has no imports, so node --test loads it. The caller passes the fetch function
 * (csrfFetch in the page, a fake in the tests). */

/** Posts the answers of one step. Gives { ok: true, next, reload, data } or { ok: false, status, error, errors }. */
export async function submitStep({ setup, body, fetcher }) {
    const rehearsal = setup?.mode === 'rehearsal';
    const url = rehearsal ? setup.check_url : setup.save_url;
    let res;
    try {
        res = await fetcher(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body ?? {}),
        });
    } catch (e) {
        return { ok: false, status: 0, error: e?.message ?? String(e), errors: {} };
    }
    let data = {};
    try {
        data = await res.json();
    } catch {
        data = {};
    }
    if (!res.ok || data?.ok === false) {
        return {
            ok: false,
            status: res.status,
            error: data?.error ?? data?.message ?? null,
            errors: data?.errors ?? {},
        };
    }
    if (rehearsal) {
        return { ok: true, next: setup.next_url ?? null, reload: false, data };
    }
    return { ok: true, next: data?.next ?? setup?.next_url ?? null, reload: data?.reload === true, data };
}

/** The first message of a failed result: the first validation message, then error, then message. */
export function firstError(result) {
    const errors = result?.errors ?? {};
    for (const value of Object.values(errors)) {
        const first = Array.isArray(value) ? value[0] : value;
        if (first) return String(first);
    }
    return result?.error ?? result?.message ?? null;
}

/** The answers without any key whose name holds 'password', for notes and events. */
export function redactAnswers(body) {
    const out = {};
    for (const [key, value] of Object.entries(body ?? {})) {
        if (key.toLowerCase().includes('password')) continue;
        out[key] = value;
    }
    return out;
}
