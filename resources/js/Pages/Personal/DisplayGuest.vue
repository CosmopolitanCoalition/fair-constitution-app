<script setup>
/**
 * Personal/DisplayGuest — what a guest sees on a shared household display: the events, tasks and
 * notes the household shares, and a read-only assistant. Nothing is saved: the questions and answers
 * stay on this page and are gone when the guest leaves. Standalone, no shell.
 * Lane R2: the cards, rows and sizes of the one frame, so a guest screen looks like every other screen.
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
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import '../../../css/cga/household.css';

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
    <main id="main" class="gst-page hh-page frame-page">
        <!-- A guest sees only the alerts raised for guests, and types with the on-screen keyboard. -->
        <DisplayAlerts />
        <OnScreenKeyboard />
        <header class="frame-page-head sp-household">
            <div class="frame-ph-text">
                <p class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ t('c_frame.space_household') }}</p>
                <h1>{{ t('c_personal.gst_guest_title') }}</h1>
                <p class="frame-intro">{{ t('c_personal.gst_guest_intro', { name: household }) }}</p>
            </div>
            <div class="frame-card-foot"><Btn variant="primary" :disabled="busy" @click="leave">{{ t('c_personal.gst_leave') }}</Btn></div>
        </header>
        <HhStatus :error="error" />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.gst_events')">
                <ul v-if="events.length" class="frame-list">
                    <li v-for="e in events" :key="e.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ e.title }}</span><span class="frame-row-s">{{ when(e.starts_at) }}<template v-if="e.location"> · {{ e.location }}</template></span></span></li>
                </ul>
                <EmptyState v-else icon="clock" :title="t('c_personal.gst_events_none')" />
            </FrameCard>

            <FrameCard :title="t('c_personal.gst_tasks')">
                <ul v-if="tasks.length" class="frame-list">
                    <li v-for="k in tasks" :key="k.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ k.title }}</span><span v-if="k.due_at" class="frame-row-s">{{ when(k.due_at) }}</span></span></li>
                </ul>
                <EmptyState v-else icon="list-checks" :title="t('c_personal.gst_tasks_none')" />
            </FrameCard>

            <FrameCard :title="t('c_personal.gst_notes')">
                <ul v-if="notes.length" class="frame-list">
                    <li v-for="n in notes" :key="n.id" class="frame-row"><span class="frame-row-main"><span v-if="n.title" class="frame-row-t">{{ n.title }}</span><span class="gst-body">{{ n.body }}</span></span></li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_personal.gst_notes_none')" />
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.gst_ask_title')">
            <p class="hh-note">{{ t('c_personal.gst_ask_note') }}</p>
            <ul v-if="talk.length" class="frame-list" aria-live="polite">
                <li v-for="(m, i) in talk" :key="i" class="frame-row"><span class="frame-row-main"><span class="frame-row-s">{{ m.role === 'user' ? t('c_personal.gst_you') : t('c_personal.gst_assistant') }}</span><span class="gst-body">{{ m.text }}</span></span></li>
            </ul>
            <form class="hh-form" @submit.prevent="ask">
                <Field id="gst-q" :label="t('c_personal.gst_ask_label')"><template #control="{ id }"><input :id="id" v-model="message" maxlength="2000" autocomplete="off" required class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.gst_ask_send') }}</Btn>
            </form>
        </FrameCard>
    </main>
</template>

<style scoped>
.gst-page { min-block-size: 100dvh; max-inline-size: 72rem; margin-inline: auto; padding: var(--space-7) var(--space-4); }
.gst-body { white-space: pre-line; overflow-wrap: anywhere; }
</style>
