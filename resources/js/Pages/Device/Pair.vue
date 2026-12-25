<script setup>
/**
 * Device/Pair: the page a new screen opens (W-0532). It asks the node for a short code and shows
 * it large with plain steps. It then asks the node every few seconds whether a person approved the
 * code. When they did, the node signs this screen in and the page opens the display. The device
 * key stays in a cookie that this page cannot read.
 *
 * The page has no shell and no sign-in. It asks for a new code by itself a few times. After that
 * it waits for a touch, so a screen that nobody uses does not ask for codes without end.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
// Lane qr-short-links (W-0702): a phone scans the code and opens the approval page with the code filled in.
import QrCode from '@/Components/Sharing/QrCode.vue';

defineOptions({ layout: null });
const props = defineProps({ name: String, kind: String, layout: String, code_minutes: Number, renewals: Number });
const { t } = useI18n();

/* asking, code, paused (waits for a touch), offline (the node did not answer), opening, voice_only */
const phase = ref('asking');
const code = ref('');
const approveAt = ref('');
// Lane join (W-0777): the note the pairing API sends beside the approval address ('lan' or 'localhost_only').
const approveNote = ref(null);
const approveNoteKey = n => (n === 'lan' ? 'c_boxaddress.note_lan' : n === 'localhost_only' ? 'c_boxaddress.note_localhost_only' : '');
const codeEnds = ref(null);
const pairLink = computed(() => (approveAt.value && code.value ? `${approveAt.value}?code=${encodeURIComponent(code.value)}` : ''));
let pollToken = '';
let interval = 3;
let expiresAt = 0;
let renewed = 0;
let retryIn = 5;
let timer = null;

const later = (fn, seconds) => { clearTimeout(timer); timer = setTimeout(fn, seconds * 1000); };

async function ask() {
    phase.value = 'asking';
    try {
        const r = await fetch('/api/v1/devices/pair', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ name: props.name || t('c_personal.dvs_default_name'), kind: props.kind || 'tv', layout: props.layout || 'standard' }),
        });
        const j = await r.json().catch(() => ({}));
        if (r.status !== 201 || !j.code) throw new Error('no code');
        code.value = j.code;
        approveAt.value = j.approve_at || '';
        approveNote.value = typeof j.approve_note === 'string' ? j.approve_note : null;
        pollToken = j.poll_token;
        interval = Math.min(30, Math.max(2, Number(j.interval) || 3));
        expiresAt = Date.now() + (Number(j.expires_in) || 600) * 1000;
        codeEnds.value = expiresAt;
        retryIn = 5;
        phase.value = 'code';
        later(poll, interval);
    } catch {
        // The node did not answer or is busy. Try again, with a longer wait each time, up to one minute.
        phase.value = 'offline';
        later(ask, retryIn);
        retryIn = Math.min(60, retryIn * 2);
    }
}

/* The code ran out or was used. A new one comes by itself a few times, then only after a touch. */
function renew() {
    if (renewed >= (props.renewals ?? 6)) { clearTimeout(timer); phase.value = 'paused'; return; }
    renewed += 1;
    ask();
}
function again() { renewed = 0; ask(); }

async function poll() {
    if (Date.now() >= expiresAt) return renew();
    let r = null, j = {};
    try {
        r = await csrfFetch('/pair/enter', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ poll_token: pollToken }) });
        j = await r.json().catch(() => ({}));
    } catch {
        return later(poll, interval); // the node was out of reach for a moment
    }
    if (r.status === 410) return renew();
    if (r.status === 429) return later(poll, interval * 3);
    if (r.ok && j.status === 'paired') {
        if (!j.display) { phase.value = 'voice_only'; return; }
        phase.value = 'opening';
        window.location.replace(typeof j.to === 'string' && j.to.startsWith('/') ? j.to : '/workspace');
        return;
    }
    later(poll, interval);
}

onMounted(ask);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Head :title="t('c_personal.dvs_pair_title')" />
    <main id="main" class="dvs-pair">
        <h1>{{ t('c_personal.dvs_pair_title') }}</h1>

        <template v-if="phase === 'code'">
            <p class="dvs-lead">{{ t('c_personal.dvs_pair_lead') }}</p>
            <p class="dvs-code" aria-live="polite"><span aria-hidden="true">{{ code }}</span><span class="visually-hidden">{{ t('c_personal.dvs_pair_code_label', { code: code.split('').join(' ') }) }}</span></p>
            <ol class="dvs-steps">
                <li>{{ t('c_personal.dvs_pair_step_1') }}</li>
                <li>{{ t('c_personal.dvs_pair_step_2') }} <span v-if="approveAt" class="dvs-where">{{ approveAt }}</span></li>
                <li>{{ t('c_personal.dvs_pair_step_3') }}</li>
                <li>{{ t('c_personal.dvs_pair_step_4') }}</li>
            </ol>
            <p class="dvs-note">{{ t('c_personal.dvs_pair_note', { n: code_minutes }) }}</p>
            <QrCode v-if="pairLink" class="dvs-qr" :value="pairLink" :ends-at="codeEnds" size="min(40vh, 20rem)" :label="t('c_personal.qrl_pair_label')" />
            <p v-if="approveNoteKey(approveNote)" class="dvs-note" data-test="pair-note">{{ t(approveNoteKey(approveNote)) }}</p>
        </template>

        <p v-else-if="phase === 'asking'" class="dvs-lead" role="status">{{ t('c_personal.dvs_pair_asking') }}</p>
        <p v-else-if="phase === 'opening'" class="dvs-lead" role="status">{{ t('c_personal.dvs_pair_opening') }}</p>
        <p v-else-if="phase === 'offline'" class="dvs-lead" role="status">{{ t('c_personal.dvs_pair_offline') }}</p>

        <template v-else-if="phase === 'paused'">
            <p class="dvs-lead">{{ t('c_personal.dvs_pair_paused') }}</p>
            <button type="button" class="dvs-big" @click="again">{{ t('c_personal.dvs_pair_again') }}</button>
        </template>

        <template v-else-if="phase === 'voice_only'">
            <p class="dvs-lead" role="alert">{{ t('c_personal.dvs_pair_voice_only') }}</p>
            <button type="button" class="dvs-big" @click="again">{{ t('c_personal.dvs_pair_again') }}</button>
        </template>

        <!-- W-0813: a person with no second device signs in here, so the box is never closed to its owner. -->
        <a v-if="phase !== 'opening'" class="dvs-here" href="/login" data-test="pair-sign-in">{{ t('c_personal.dvs_pair_sign_in') }}</a>
    </main>
</template>

<style scoped>
.dvs-pair { min-height: 100vh; max-inline-size: 60rem; margin-inline: auto; padding: 3rem 1.5rem; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 1rem;
    color: var(--gov-fg, CanvasText); }
.dvs-pair h1 { font-size: clamp(1.8rem, 4vw, 3rem); margin: 0; }
.dvs-lead { font-size: clamp(1.2rem, 2.5vw, 1.8rem); margin: 0; }
/* The code is read from across a room, so it is as large as the screen allows. */
.dvs-code { margin: 1rem 0; padding: 0.3em 0.6em; font-family: var(--font-mono, monospace); font-weight: 700; font-size: clamp(3rem, 13vw, 10rem); letter-spacing: 0.08em; line-height: 1.1;
    border: 4px solid var(--gov-border-strong, currentColor); border-radius: 1rem; background: var(--gov-surface, Canvas); }
.dvs-steps { text-align: start; font-size: clamp(1.1rem, 2.2vw, 1.6rem); line-height: 1.6; margin: 0; padding-inline-start: 1.5em; }
.dvs-where { display: block; font-family: var(--font-mono, monospace); font-size: 0.85em; overflow-wrap: anywhere; }
.dvs-qr { align-items: center; }
.dvs-note { font-size: clamp(1rem, 1.8vw, 1.3rem); opacity: 0.85; margin: 0; }
.dvs-here { font-size: clamp(1rem, 1.8vw, 1.3rem); padding: 0.75rem 1rem; color: inherit; text-decoration: underline; }
.dvs-here:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 3px; }
.dvs-big { min-block-size: 5rem; padding-inline: 2.5rem; font: inherit; font-size: clamp(1.2rem, 2.5vw, 1.8rem); font-weight: 600; cursor: pointer; border-radius: 1rem;
    border: 2px solid var(--gov-border-strong, currentColor); background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.dvs-big:focus-visible { outline: 4px solid var(--gov-focus, Highlight); outline-offset: 3px; }
</style>
