<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
import { useAssistant } from '@/composables/useAssistant';
import { pressTalk, readAloud, useCarMotion } from '@/lib/carMotion.js';

const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const threads = ref([]);
const open = ref(null);
const q = ref('');
const reply = ref('');
const fresh = ref({ to: '', body: '' });
async function load() {
    try { threads.value = (await wapi('/svc/texts')).data; error.value = ''; } catch (e) { error.value = e.message; }
}
onMounted(load);
const shown = computed(() => threads.value.filter(th => !q.value.trim() || th.with.includes(q.value.trim()) || th.messages.some(m => m.body.toLowerCase().includes(q.value.trim().toLowerCase()))));
const current = computed(() => threads.value.find(th => th.with === open.value));
async function send(to, body, clear) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await wapi('/svc/texts', 'POST', { to, body }); notice.value = t('c_personal.tx_sent'); clear(); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
/* Work row W-0925, the driving rule. While the car moves no message text and no typing field is
   shown. The messages are read aloud, and the reply is spoken and read back before it is sent. */
const { moving } = useCarMotion();
const { listening, speechSupported, startListening, stopListening } = useAssistant();
const READ_LAST = 5;
const line = (th, m) => (m.direction === 'out' ? t('c_personal.drv_read_mine', { body: m.body }) : t('c_personal.drv_read_from', { who: th.with, body: m.body }));
const readThread = th => readAloud(th.messages.slice(-READ_LAST).map(m => line(th, m)).join(' '));
const readOne = (th, m) => readAloud(line(th, m));
function speakReply() {
    if (listening.value) { stopListening(); return; }
    reply.value = '';
    startListening(heard => { reply.value = String(heard || '').trim().slice(0, 1600); });
}
watch(listening, now => { if (!now && moving.value && reply.value) readAloud(t('c_personal.drv_reply_heard', { body: reply.value })); });
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') q.value = value;
    else if (verb === 'open' && shown.value[Number(value) - 1]) open.value = shown.value[Number(value) - 1].with;
});
</script>

<template>
    <MePage page="workspace-texts">
        <template #intro>{{ t('c_personal.tx_intro') }}</template>
        <template #actions><a href="#tx-new" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.tx_new') }}</a></template>
        <EmptyState v-if="error" icon="alert-triangle" :title="error" :body="t('c_me.tx_error_body')">
            <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
        </EmptyState>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok tx-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="tx-th">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="tx-th">{{ t('c_personal.tx_threads') }}</h2></div>
                <p v-if="moving" role="status" class="muted">{{ t('c_personal.drv_bodies_hidden') }}</p>
                <Field v-else :label="t('c_personal.notes_search')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="q" type="search" maxlength="60"></template>
                </Field>
                <p v-if="!shown.length" class="muted">{{ t('c_personal.notes_none') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="th in shown" :key="th.with">
                        <Btn variant="row" class="frame-row tx-row" :aria-current="open === th.with ? 'true' : undefined" @click="open = th.with">
                            <span class="frame-row-main"><span class="frame-row-t">{{ th.with }}</span><span v-if="!moving" class="frame-row-s tx-preview" data-preview>{{ th.messages[th.messages.length - 1]?.body }}</span></span>
                            <Icon name="chevron-right" size="sm" />
                        </Btn>
                    </li>
                </ul>
            </section>
            <section v-if="current" class="frame-card" aria-labelledby="tx-open">
                <div class="frame-card-head"><h2 id="tx-open">{{ current.with }}</h2></div>
                <div v-if="moving" class="tx-voice" data-car-moving-voice>
                    <Btn variant="primary" @click="readThread(current)"><Icon name="play" size="sm" />{{ t('c_personal.drv_read_thread') }}</Btn>
                    <ul class="frame-list">
                        <li v-for="(m, i) in current.messages.slice(-READ_LAST)" :key="i" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ m.direction === 'out' ? t('c_personal.jarvis_you') : current.with }}</span></span>
                            <Btn variant="secondary" @click="readOne(current, m)"><Icon name="play" size="sm" />{{ t('c_personal.drv_read_one') }}</Btn>
                        </li>
                    </ul>
                    <p v-if="!speechSupported" role="status">{{ t('c_personal.drv_no_speech') }}</p>
                    <template v-else>
                        <Btn variant="secondary" :pressed="listening" @click="speakReply">{{ listening ? t('c_personal.dvs_car_voice_stop') : t('c_personal.drv_speak_reply') }}</Btn>
                        <p v-if="reply && !listening" role="status">{{ t('c_personal.drv_reply_ready') }}</p>
                        <Btn v-if="reply && !listening" variant="primary" :disabled="busy" @click="send(current.with, reply, () => (reply = ''))">{{ t('c_personal.jarvis_send') }}</Btn>
                    </template>
                </div>
                <template v-else>
                <div tabindex="0" :aria-label="t('c_frame.scroll_box')" class="tx-thread" role="log">
                    <p v-for="(m, i) in current.messages" :key="i" class="tx-msg" :class="{ out: m.direction === 'out' }"><span class="tx-who">{{ m.direction === 'out' ? t('c_personal.jarvis_you') : current.with }}</span>{{ m.body }}</p>
                </div>
                <form class="me-form" @submit.prevent="send(current.with, reply, () => (reply = ''))">
                    <Field :label="t('c_personal.tx_reply')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="reply" required maxlength="1600"></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.jarvis_send') }}</Btn></div>
                </form>
                </template>
            </section>
            <section class="frame-card" aria-labelledby="tx-new">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="tx-new">{{ t('c_personal.tx_new') }}</h2></div>
                <div v-if="moving" data-car-moving-voice>
                    <p role="status">{{ t('c_personal.drv_new_parked') }}</p>
                    <Btn variant="primary" @click="pressTalk">{{ t('c_personal.dvs_car_voice') }}</Btn>
                </div>
                <form v-else class="me-form" @submit.prevent="send(fresh.to, fresh.body, () => (fresh = { to: '', body: '' }))">
                    <Field :label="t('c_personal.tx_to')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="fresh.to" required pattern="\+[1-9][0-9]{6,14}" placeholder="+15555550100" inputmode="tel"></template>
                    </Field>
                    <Field :label="t('c_personal.notes_body')">
                        <template #control="{ id }"><textarea :id="id" class="field-input" v-model="fresh.body" required maxlength="1600" rows="3"></textarea></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.jarvis_send') }}</Btn></div>
                </form>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.tx-note { justify-self: start; }
.tx-voice { display: grid; gap: var(--space-3); justify-items: start; }
.tx-row { inline-size: 100%; text-align: start; background: none; border-inline: 0; border-block-end: 0; color: inherit; font: inherit; cursor: pointer; }
.tx-row[aria-current] { box-shadow: inset 3px 0 0 var(--gov-gold); }
li:first-child > .tx-row { border-block-start: 0; }
.tx-preview { overflow: hidden; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.tx-thread { display: grid; gap: var(--space-2); max-block-size: 50vh; overflow-y: auto; margin-block-end: var(--space-3); }
.tx-msg { margin: 0; padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); max-inline-size: 90%; justify-self: start; overflow-wrap: anywhere; }
.tx-msg.out { justify-self: end; background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); }
.tx-who { display: block; font-size: var(--text-sm); color: var(--gov-fg-muted); font-weight: 600; }
</style>
