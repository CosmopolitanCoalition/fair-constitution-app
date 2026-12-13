/* ============================================================================
   CGA — composables/useContinue.js
   Continue here (W-0589): the person's place follows them from screen to screen.

   The shell starts it once:
     import { startContinue } from '@/composables/useContinue';
     startContinue();            // records the page address on each visit

   A page that has one item in front tells which:
     const { setItem } = useContinue();
     setItem({ kind: 'note', id: note.id, title: note.title });   // null when none is in front
   A page never passes a ballot, a password, a key or any field marked secret.
   An item with `secret: true` is not sent.

   A page that Open goes to reads the item to open, once:
     const item = takeOpenItem('note');     // { kind, id, title } or null

   The record belongs to the signed-in person. It is written at most once per
   20 seconds, and it is read with a poll that slows down when nothing changes.
   Rules: lib/continueHere.js. Server: /api/continue-here.
   ============================================================================ */
import { computed, readonly, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';
import { useDeviceMode } from '@/lib/deviceMode';
import { nextPollDelay } from '@/lib/pollBackoff';
import { DEVICE_KEY, OPEN_KEY, admitAddress, cardFor, createContinueWriter, safeItem } from '@/lib/continueHere';

/** The normal pace of the read. */
const READ_MS = 60000;
/** A call that takes longer than this is given up. */
const TIMEOUT_MS = 4000;

const record = ref(null);
const item = ref(null);
const address = ref('');
const signedIn = ref(false);
const dismissed = ref([]);
let started = false;
let readTimer = null;
let reading = false;
let readWait = READ_MS;
let memoryDevice = null;

/** This browser's own device name. It is a random name kept on this device. It names no person. */
export function continueDevice() {
    if (memoryDevice) return memoryDevice;
    let name = null;
    try { name = window.localStorage.getItem(DEVICE_KEY); } catch (e) { /* storage is closed on this device */ }
    if (!name || !/^[A-Za-z0-9-]{8,64}$/.test(name)) {
        name = typeof window.crypto?.randomUUID === 'function'
            ? window.crypto.randomUUID()
            : 'd-' + Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
        try { window.localStorage.setItem(DEVICE_KEY, name); } catch (e) { /* the name then lasts for this page only */ }
    }
    memoryDevice = name;
    return name;
}

/** One call with a short time limit. Returns the answer as data, or null on any failure. */
async function call(url, options = null) {
    const stop = new AbortController();
    const limit = setTimeout(() => stop.abort(), TIMEOUT_MS);
    try {
        const response = options
            ? await csrfFetch(url, { ...options, signal: stop.signal, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } })
            : await fetch(url, { credentials: 'same-origin', signal: stop.signal, headers: { Accept: 'application/json' } });
        return response.ok ? await response.json() : null;
    } catch (e) {
        return null;
    } finally {
        clearTimeout(limit);
    }
}

const writer = createContinueWriter({
    send(visit) {
        const { mode } = useDeviceMode();
        call('/api/continue-here', {
            method: 'PUT',
            body: JSON.stringify({ device: continueDevice(), device_kind: mode.value, address: visit.address, item: visit.item }),
        });
    },
});

/** Tell the writer where the person is now. An address that is never recorded is not sent. */
function note() {
    if (!signedIn.value) return;
    const admitted = admitAddress(address.value);
    if (!admitted) {
        writer.cancel();
        return;
    }
    writer.visit({ address: admitted, item: safeItem(item.value) });
}

async function read() {
    readTimer = null;
    if (!signedIn.value || reading) return;
    if (typeof document !== 'undefined' && document.hidden) {
        readTimer = setTimeout(read, readWait);
        return;
    }
    const startedAt = Date.now();
    // One read at a time. A page opened while a read is in flight does not start a second poll.
    reading = true;
    let answer = null;
    try {
        answer = await call('/api/continue-here?device=' + encodeURIComponent(continueDevice()));
    } finally {
        reading = false;
    }
    if (!signedIn.value) return;
    const next = answer ? answer.continue ?? null : record.value;
    const changed = JSON.stringify(next) !== JSON.stringify(record.value);
    if (answer) record.value = next;
    readWait = nextPollDelay(READ_MS, readWait, { ok: !!answer, changed, tookMs: Date.now() - startedAt });
    readTimer = setTimeout(read, readWait);
}

/** A page was opened. The item in front belongs to the page before, so it is cleared. */
function onNavigate(page) {
    signedIn.value = !!page?.props?.auth?.user;
    address.value = page?.url ?? (typeof window !== 'undefined' ? window.location.pathname + window.location.search : '');
    item.value = null;
    if (!signedIn.value) {
        writer.cancel();
        record.value = null;
        return;
    }
    note();
    if (readTimer === null && !reading) read();
}

/**
 * Start once, from the shell. Records the page address on each visit and reads the record of the
 * person's other devices. Does nothing for a visitor who is not signed in.
 * @param {object|null} page  the page the shell is drawn with (usePage()), for the first visit
 */
export function startContinue(page = null) {
    if (typeof window === 'undefined' || started) return;
    started = true;
    router.on('navigate', (event) => onNavigate(event.detail.page));
    if (page) onNavigate(page);
}

/** The item in front on this page, or null. Call it again when the person opens another item. */
function setItem(next) {
    item.value = next ?? null;
    note();
}

/** Hide the offer. The server keeps it hidden until the person goes somewhere else on the other device. */
async function dismiss(id) {
    if (!id) return;
    dismissed.value = [...dismissed.value, id];
    await call('/api/continue-here/dismiss', { method: 'POST', body: JSON.stringify({ id }) });
}

/** Go to the offered page. The item to open is kept for that page to read once, and the offer is closed. */
function open(card) {
    if (!card) return;
    try {
        if (card.item) window.sessionStorage.setItem(OPEN_KEY, JSON.stringify(card.item));
        else window.sessionStorage.removeItem(OPEN_KEY);
    } catch (e) { /* the page then opens without the item */ }
    dismiss(card.id);
    router.visit(card.href);
}

/** The item the Continue card asked this page to open, read once. Null when there is none of this kind. */
export function takeOpenItem(kind = null) {
    try {
        const kept = JSON.parse(window.sessionStorage.getItem(OPEN_KEY) || 'null');
        if (!kept || (kind && kept.kind !== kind)) return null;
        window.sessionStorage.removeItem(OPEN_KEY);
        return safeItem(kept);
    } catch (e) {
        return null;
    }
}

export function useContinue() {
    const page = usePage();
    /** What the card shows, or null. The page address comes from the page itself, so it is right before the first navigate event. */
    const card = computed(() => cardFor(record.value, {
        device: typeof window === 'undefined' ? '' : continueDevice(),
        address: address.value || page.url || '',
        item: item.value,
        dismissed: dismissed.value,
    }));
    return { card, record: readonly(record), setItem, dismiss, open, takeOpenItem, startContinue };
}

export default useContinue;
