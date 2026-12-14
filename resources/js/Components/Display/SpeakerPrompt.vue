<script setup>
/* W-0538 - who is speaking at a shared display.
   The room loop proposes a person from their voice. This part shows the question the display must ask:
   "who" asks the person to tap their name, "unlock" sends them to their PIN or passkey, "refuse" says to
   use their own device. A voice never signs anybody in here. It runs on a shared display only. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ people: { type: Array, default: null } });
const emit = defineEmits(['unlock']);
const { t } = useI18n();
const page = usePage();
const speaker = ref(null);
const others = ref(false);
const list = ref(props.people || []);
const error = ref('');
let timer = null;

async function read() {
    try {
        const r = await fetch('/display/speaker', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        speaker.value = r.ok ? (await r.json()).speaker : null;
    } catch { speaker.value = null; }
}
async function people() {
    if (list.value.length) return;
    try {
        const r = await fetch('/display/people', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        list.value = r.ok ? (await r.json()).people || [] : [];
    } catch { list.value = []; }
}
function unlock(userId) {
    // The page that holds the picker opens the PIN pad itself. Elsewhere the picker opens with this person first.
    if (props.people) emit('unlock', userId);
    else window.location.assign('/display?who=' + encodeURIComponent(userId));
}
/* A tap on a name answers the question. For a private act the answer is the PIN or passkey of that person. */
async function itIs(userId) {
    error.value = '';
    const act = speaker.value?.act || 'open';
    try {
        const r = await csrfFetch('/display/speaker/answer', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ user_id: userId, act }) });
        const j = await r.json().catch(() => ({}));
        if (r.status === 409 && j.ask === 'unlock') { unlock(userId); return; }
        if (!r.ok) { error.value = j.message || t('c_personal.failed'); return; }
        speaker.value = null; others.value = false;
    } catch { error.value = t('c_personal.failed'); }
}
async function someoneElse() { await people(); others.value = true; }

onMounted(() => {
    if (!page.props.kiosk && !props.people) return;
    read();
    timer = setInterval(read, 4000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <section v-if="speaker && speaker.ask !== 'none'" class="pas-ask" role="status" aria-live="polite">
        <template v-if="speaker.ask === 'refuse'">
            <p>{{ t('c_personal.pas_refuse') }}</p>
        </template>
        <template v-else-if="speaker.ask === 'unlock'">
            <p>{{ speaker.name ? t('c_personal.pas_unlock_named', { name: speaker.name }) : t('c_personal.pas_unlock') }}</p>
            <button v-if="speaker.user_id" type="button" class="pas-btn" @click="unlock(speaker.user_id)">{{ t('c_personal.pas_unlock_go', { name: speaker.name }) }}</button>
            <button type="button" class="pas-btn" @click="someoneElse">{{ t('c_personal.pas_someone_else') }}</button>
        </template>
        <template v-else>
            <p>{{ speaker.name ? t('c_personal.pas_is_this', { name: speaker.name }) : t('c_personal.pas_who') }}</p>
            <button v-if="speaker.user_id" type="button" class="pas-btn" @click="itIs(speaker.user_id)">{{ t('c_personal.pas_yes_me', { name: speaker.name }) }}</button>
            <button type="button" class="pas-btn" @click="someoneElse">{{ t('c_personal.pas_someone_else') }}</button>
        </template>
        <div v-if="others && speaker.ask !== 'refuse'" class="pas-list" role="group" :aria-label="t('c_personal.pas_pick')">
            <button v-for="p in list" :key="p.user_id" type="button" class="pas-btn" @click="itIs(p.user_id)">{{ p.name }}</button>
        </div>
        <p v-if="error" role="alert">{{ error }}</p>
    </section>
</template>

<style scoped>
.pas-ask { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; flex: 1 1 100%; padding: 0.6rem 0.9rem; border-radius: 0.75rem;
    border: 2px solid var(--gov-primary, Highlight); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); font-size: 1.15rem; }
.pas-ask p { margin: 0; }
.pas-list { display: flex; flex-wrap: wrap; gap: 0.4rem; flex: 1 1 100%; }
.pas-btn { min-height: 2.75rem; padding: 0.4rem 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.pas-btn:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 1px; }
</style>
