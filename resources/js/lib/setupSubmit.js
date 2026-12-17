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

/**
 * Where to go after a result. Gives { how, url }: how is 'visit' (an Inertia visit), 'assign' (a
 * full page load of url), 'reload' (a full load of this page, url null) or 'stay'.
 *   rehearsal  always setup.next_url with a visit. 'to', 'reload' and the server answer are not
 *              read, so a page cannot leave the rehearsal for a real page.
 *   real/again 'to', else the server's next, else setup.next_url; a full page load when 'reload'
 *              is asked or the server answers reload. With no address and a reload asked
 *              or answered, the page reloads itself (a new session, a new language).
 * A failed result stays. */
export function afterSave(setup, result, { reload = false, to = null } = {}) {
    if (!result?.ok) return { how: 'stay', url: null };
    if (setup?.mode === 'rehearsal') {
        const url = setup.next_url ?? null;
        return { how: url ? 'visit' : 'stay', url };
    }
    const url = to ?? result.next ?? setup?.next_url ?? null;
    const full = reload || result.reload === true;
    // No address to go to: a save that asks for a new session reloads this page; else stay.
    if (!url) return { how: full ? 'reload' : 'stay', url: null };
    return { how: full ? 'assign' : 'visit', url };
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
