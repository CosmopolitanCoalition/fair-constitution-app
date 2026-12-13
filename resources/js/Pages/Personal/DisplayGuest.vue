<script setup>
/**
 * Personal/DisplayGuest — what a guest sees on a shared household display: the events, tasks and
 * notes the household shares, and a read-only assistant. Nothing is saved: the questions and answers
 * stay on this page and are gone when the guest leaves. Standalone, no shell.
 */
import { ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { replyAct, runScreenAct } from '@/lib/screenActs';
import { useDisplayIdle } from '@/composables/useDisplayIdle';
import DisplayAlerts from '@/Components/Display/DisplayAlerts.vue';
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: null });
defineProps({ household: String, events: Array, tasks: Array, notes: Array });
const { t, locale } = useI18n();
const talk = ref([]); // { role, text } kept in this page only
const message = ref('');
const busy = ref(false), error = ref('');
/* A guest page nobody uses ends by itself: the display locks and shows the picker. */
useDisplayIdle();
const when = v => new Date(String(v).replace(' ', 'T')).toLocaleString(locale.value, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

async function send(path, data) {
    const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function ask() {
    const text = message.value.trim();
    if (!text) return;
    busy.value = true; error.value = '';
    try {
        const reply = await send('/node/assistant/chat', { message: text, history: talk.value.slice(-10) });
        talk.value.push({ role: 'user', text }, { role: 'assistant', text: reply.text });
        message.value = '';
        /* The guest asked for a page a guest may read. The answer carries the page and this display opens it. */
        runScreenAct(replyAct(reply), { visit: href => window.location.assign(href), here: () => window.location.pathname });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function leave() {
    busy.value = true; error.value = '';
    try { window.location.assign((await send('/display/guest/leave')).redirect); } catch (e) { error.value = e.message; busy.value = false; }
}
</script>

<template>
    <Head :title="t('c_personal.gst_guest_title')" />
    <main id="main" class="gst-page">
        <!-- A guest sees only the alerts raised for guests, and types with the on-screen keyboard. -->
        <DisplayAlerts />
        <OnScreenKeyboard />
        <header class="cluster" style="justify-content: space-between">
            <div>
                <h1>{{ t('c_personal.gst_guest_title') }}</h1>
                <p class="page-intro">{{ t('c_personal.gst_guest_intro', { name: household }) }}</p>
            </div>
            <Btn variant="primary" :disabled="busy" @click="leave">{{ t('c_personal.gst_leave') }}</Btn>
        </header>

        <section class="app-setting-card" aria-labelledby="gst-events">
            <h2 id="gst-events">{{ t('c_personal.gst_events') }}</h2>
            <p v-if="!events.length" class="muted">{{ t('c_personal.gst_events_none') }}</p>
            <ul><li v-for="e in events" :key="e.id"><strong>{{ e.title }}</strong> <span class="muted">{{ when(e.starts_at) }}<template v-if="e.location"> · {{ e.location }}</template></span></li></ul>
        </section>

        <section class="app-setting-card" aria-labelledby="gst-tasks">
            <h2 id="gst-tasks">{{ t('c_personal.gst_tasks') }}</h2>
            <p v-if="!tasks.length" class="muted">{{ t('c_personal.gst_tasks_none') }}</p>
            <ul><li v-for="k in tasks" :key="k.id">{{ k.title }} <span v-if="k.due_at" class="muted">· {{ when(k.due_at) }}</span></li></ul>
        </section>

        <section class="app-setting-card" aria-labelledby="gst-notes">
            <h2 id="gst-notes">{{ t('c_personal.gst_notes') }}</h2>
            <p v-if="!notes.length" class="muted">{{ t('c_personal.gst_notes_none') }}</p>
            <ul><li v-for="n in notes" :key="n.id"><strong v-if="n.title">{{ n.title }}: </strong>{{ n.body }}</li></ul>
        </section>

        <section class="app-setting-card" aria-labelledby="gst-ask">
            <h2 id="gst-ask">{{ t('c_personal.gst_ask_title') }}</h2>
            <p class="muted">{{ t('c_personal.gst_ask_note') }}</p>
            <ul aria-live="polite">
                <li v-for="(m, i) in talk" :key="i"><strong>{{ m.role === 'user' ? t('c_personal.gst_you') : t('c_personal.gst_assistant') }}:</strong> <span style="white-space: pre-line">{{ m.text }}</span></li>
            </ul>
            <form class="cluster" @submit.prevent="ask">
                <Field id="gst-q" :label="t('c_personal.gst_ask_label')"><template #control="{ id }"><input :id="id" v-model="message" maxlength="2000" autocomplete="off" required class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.gst_ask_send') }}</Btn>
            </form>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </main>
</template>

<style scoped>
.gst-page { min-height: 100vh; max-inline-size: 60rem; margin-inline: auto; padding: var(--space-12, 3rem) var(--space-4, 1rem); }
/* The button above the cards is as tall as any other tap target. */
.gst-page .btn { min-block-size: var(--target-min); }
</style>
