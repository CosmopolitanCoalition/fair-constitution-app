/* Nearest box (W-0500): the browser side. It keeps the signed-in person's list of boxes in browser
   storage, measures which box answers fastest, and falls back to the next box when one does not
   answer. The rules are in lib/nearestBox.js. This file adds the storage, the clock and the network. */
import { computed, ref } from 'vue';
import {
    WELL_KNOWN_PATH, baseOf, currentBox, fetchOptionsFor, measure, mergeList, offering, orderBoxes, readStore, tryBoxes, writeStore,
} from '@/lib/nearestBox.js';

/** How long one box may take to answer a measurement, in milliseconds. */
const PING_TIMEOUT_MS = 4000;

const storage = () => (typeof window !== 'undefined' ? window.localStorage : { getItem: () => null, setItem: () => {} });
const here = () => (typeof window !== 'undefined' ? window.location.origin : '');

/** Asks one box for its public signed document. No cookies and no sign-in headers are sent. */
async function ping(box) {
    const base = baseOf(box);
    if (base === null) throw new Error('no address');
    const stop = new AbortController();
    const timer = setTimeout(() => stop.abort(), PING_TIMEOUT_MS);
    try {
        const r = await fetch(base + WELL_KNOWN_PATH, { credentials: 'omit', cache: 'no-store', signal: stop.signal, headers: { Accept: 'application/json' } });
        // This box answered even when it serves no document. Another box must serve one.
        if (!r.ok && box.tier !== 'this_box') throw new Error('no answer');
    } finally {
        clearTimeout(timer);
    }
}

export function useNearestBox(personId) {
    const state = ref(readStore(storage(), personId));
    const busy = ref(false);
    const save = next => { state.value = next; writeStore(storage(), personId, next); };

    const ordered = computed(() => orderBoxes(state.value.boxes, state.value.timings, state.value.pick));
    const current = computed(() => currentBox(state.value.boxes, state.value.timings, state.value.pick));

    /** Gets the list from this node, which is where the person is signed in. */
    async function refresh(store = null) {
        const r = await fetch(`/settings/boxes/list${store ? `?store=${encodeURIComponent(store)}` : ''}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error('list');
        const fresh = await r.json();
        save(mergeList(state.value, fresh));
        return fresh;
    }

    /** Measures every box on the list once. */
    async function measureAll() {
        busy.value = true;
        try {
            const timings = await measure(state.value.boxes, ping, () => performance.now());
            for (const t of Object.values(timings)) if (t.ms !== null) t.ms = Math.round(t.ms);
            save({ ...state.value, timings });
        } finally { busy.value = false; }
    }

    /** The person picks a box. Null means the client chooses. */
    function choose(serverId) {
        save({ ...state.value, pick: state.value.boxes.some(b => b.server_id === serverId) ? serverId : null });
    }

    /**
     * Sends a request to the box in use and falls back to the next box when one does not answer.
     * The sign-in is sent only to a box on the list. A box that fails is marked, so the next
     * request starts with a box that answers. With a datastore, only the boxes that offer it
     * are asked, nearest first.
     */
    async function boxFetch(path, options = {}, store = null) {
        const candidates = offering(ordered.value, store).filter(b => baseOf(b) !== null);
        const result = await tryBoxes(candidates, async box => {
            const url = baseOf(box) + path;
            const r = await fetch(url, fetchOptionsFor(url, state.value.boxes, here(), options));
            if (r.status >= 500) throw new Error('box error');
            return r;
        });
        if (result.failed.length > 0) {
            const timings = { ...state.value.timings };
            for (const id of result.failed) timings[id] = { ms: null, failed: true };
            save({ ...state.value, timings });
        }
        if (result.box === null) throw new Error('no box answers');
        return result.value;
    }

    return { state, busy, ordered, current, refresh, measureAll, choose, boxFetch };
}
