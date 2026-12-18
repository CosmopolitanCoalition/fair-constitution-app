<script setup>
/* Lane wi-voice-state-card - the proof of what the assistant just made or changed.
   It says what was made and where, with an Open button (the page of the record) and an Undo button.
   Undo takes the record back through the routes the pages use, as the signed-in person.
   The card stays until it is closed, or for 30 seconds. A record of the person's main box shows
   with no Open and no Undo: it is changed on that box. The sizes follow the device mode, so the card
   reads on a television and on a 7 inch touch screen. */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { router } from '@inertiajs/vue3';
import { csrfFetch } from '@/lib/csrf';
import { RESULT_SECONDS, resultCard, undoRequest } from '@/lib/assistantResult';

const props = defineProps({ result: { type: Object, default: null }, floating: { type: Boolean, default: false } });
const emit = defineEmits(['close']);
const { t } = useI18n();
const card = computed(() => resultCard(props.result));
const undo = computed(() => undoRequest(props.result));
const state = ref('shown'); // shown | undoing | undone | failed
let timer = null;

function close() { clearTimeout(timer); emit('close'); }
function arm() {
    clearTimeout(timer);
    state.value = 'shown';
    if (card.value) timer = setTimeout(close, RESULT_SECONDS * 1000);
}
watch(() => card.value && card.value.id + (card.value.n || ''), arm, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));

function open() {
    if (!card.value) return;
    const href = card.value.link;
    close();
    router.visit(href);
}
async function takeBack() {
    const u = undo.value;
    if (!u || state.value === 'undoing') return;
    state.value = 'undoing';
    try {
        const r = await csrfFetch(u.url, { method: u.method, headers: { Accept: 'application/json', ...(u.body ? { 'Content-Type': 'application/json' } : {}) },
            ...(u.body ? { body: JSON.stringify(u.body) } : {}) });
        state.value = r.ok ? 'undone' : 'failed';
    } catch {
        state.value = 'failed';
    }
    if (state.value === 'undone') { clearTimeout(timer); timer = setTimeout(close, 4000); }
}
</script>

<template>
    <section v-if="card" class="rc" :class="{ 'rc--floating': floating }" role="status" aria-live="polite" :aria-label="t('c_personal.res_card')" data-jarvis-card>
        <p class="rc-head">{{ t(`c_personal.res_made_${card.kind}`) }}</p>
        <p class="rc-title">{{ card.title }}</p>
        <p v-if="card.list" class="rc-where">{{ t('c_personal.res_in', { list: card.list }) }}</p>
        <p v-if="card.remote" class="rc-note">{{ t('c_personal.res_remote') }}</p>
        <p v-if="state === 'undone'" class="rc-note">{{ t('c_personal.res_undone') }}</p>
        <p v-else-if="state === 'failed'" class="rc-note rc-err" role="alert">{{ t('c_personal.res_undo_failed') }}</p>
        <div class="rc-row">
            <button v-if="!card.remote && state !== 'undone'" type="button" class="rc-btn rc-btn--main" @click="open">{{ t('c_personal.res_open') }}</button>
            <button v-if="undo && state !== 'undone'" type="button" class="rc-btn" :disabled="state === 'undoing'" @click="takeBack">
                {{ state === 'undoing' ? t('c_personal.res_undoing') : t('c_personal.res_undo') }}
            </button>
            <button type="button" class="rc-btn rc-btn--quiet" @click="close">{{ t('c_personal.res_close') }}</button>
        </div>
    </section>
</template>

<style scoped>
.rc { display: flex; flex-direction: column; gap: var(--space-2); padding: var(--space-4); border-radius: var(--radius-lg);
    border: 2px solid var(--gov-success); border-inline-start-width: var(--space-2); background: var(--gov-surface); color: var(--gov-fg); }
.rc--floating { position: fixed; z-index: 96; inset-inline-start: 50%; inset-block-start: var(--space-6); transform: translateX(-50%);
    inline-size: min(40rem, 92vw); box-shadow: var(--shadow-lg); }
[dir="rtl"] .rc--floating { transform: translateX(50%); }
.rc p { margin: 0; }
.rc-head { font-size: var(--text-base); font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; color: var(--gov-fg-muted); }
.rc-title { font-size: var(--text-2xl); line-height: var(--lh-2xl); font-weight: 700; overflow-wrap: anywhere; }
.rc-where { font-size: var(--text-lg); }
.rc-note { font-size: var(--text-base); color: var(--gov-fg-muted); }
.rc-err { color: var(--gov-danger); }
.rc-row { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-2); }
.rc-btn { flex: 1 1 8rem; min-block-size: max(var(--target-min), 3rem); padding-block: var(--space-2); padding-inline: var(--space-4);
    border-radius: var(--radius-md); border: 1px solid var(--gov-border-strong); background: transparent; color: inherit; font: inherit; font-size: var(--text-lg); cursor: pointer; }
.rc-btn--main { background: var(--gov-primary); color: var(--gov-primary-fg); border-color: var(--gov-primary); }
.rc-btn--quiet { flex: 0 1 auto; }
.rc-btn:disabled { opacity: 0.6; cursor: progress; }
.rc-btn:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
</style>
