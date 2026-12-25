<script setup>
/**
 * One conversation with a person who has no node: email, texts and calls (W-0547, W-0548).
 * The messages page and the page People outside the mesh both show it, so it works the same in both.
 *
 * It reads the conversation by its id, holds a reply until the person presses Send, places a call,
 * and plays a voicemail. It reads again every ten seconds while the page is in front. It tells the
 * page when the list of conversations changed.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import { useAnswerInView } from '@/composables/useAnswerInView.js';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CarSayIt from '@/Components/Ui/CarSayIt.vue';

const props = defineProps({
    id: { type: String, required: true },
    /** Shows "All conversations" on a phone, for a page that shows the list or the conversation. */
    back: { type: Boolean, default: false },
});
const emit = defineEmits(['changed', 'back']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const thread = ref(null), messages = ref([]), canReply = ref(true);
const busy = ref(false), error = ref(''), notice = ref(''), reply = ref('');
const answers = useAnswerInView([error, notice]);
let timer = null;
// The unsent words follow the person to their next screen.
const unsent = useDraft(() => (thread.value ? `outside:${props.id}` : null), { get: () => ({ text: reply.value }), set: d => { reply.value = d.text || ''; } });

function take(j) {
    if (!j?.messages || (j.thread && j.thread.id !== props.id)) return;
    thread.value = j.thread; messages.value = j.messages; canReply.value = j.can_reply !== false;
    emit('changed', j.threads || []);
}
async function call(path, method = 'GET', data = null, done = '', quiet = false) {
    if (!quiet) { busy.value = true; error.value = ''; notice.value = ''; }
    try {
        const r = await csrfFetch(`/outside${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        take(j);
        if (done) notice.value = done;
        return j;
    } catch (e) { if (!quiet) error.value = e.message; return null; } finally { if (!quiet) busy.value = false; }
}
const load = () => call(`/threads/${props.id}`);
const again = () => { if (!document.hidden && !busy.value && thread.value) call(`/threads/${props.id}`, 'GET', null, '', true); };
const hold = () => call(`/threads/${props.id}/reply`, 'POST', { body: reply.value }, t('c_personal.olc_held')).then(j => { if (j) { reply.value = ''; unsent.sent(); } });
const send = m => call(`/messages/${m.id}/send`, 'POST', null, t('c_personal.olc_sent_note'));
const discard = m => call(`/messages/${m.id}/discard`, 'POST', null, t('c_personal.olc_discarded'));
// The notice follows the state the server gave: a number of the person, the softphone, or what is missing.
const ring = () => call(`/threads/${props.id}/call`, 'POST').then(j => { if (j) notice.value = callText({ status: j.call }); });
const KNOWN = ['calling', 'needs_device', 'failed', 'completed', 'busy', 'no_answer', 'canceled', 'ringing', 'answered', 'missed', 'recording', 'voicemail'];
const callText = m => {
    if (m.status === 'needs_service') return t('c_personal.olc_call_needs');
    if (m.status === 'placed') return t('c_personal.olc_call_placed');
    return KNOWN.includes(m.status) ? t(`c_personal.twl_call_${m.status}`) : t('c_personal.twl_call_other');
};
const when = iso => { const d = iso ? parseTs(iso) : null; return d && !Number.isNaN(d.getTime()) ? localeFmt.dateTime(d) : ''; };
const who = computed(() => thread.value?.name || thread.value?.address || '');
const isPhone = computed(() => thread.value?.kind === 'telephone');
const STATUS_LOOK = {
    pending: ['warn', 'clock'], failed: ['warn', 'alert-triangle'], sent: ['ok', 'check'], approved: ['info', 'check'], rejected: ['muted', 'x'], received: ['muted', 'mail'],
};
const look = s => STATUS_LOOK[s] || ['muted', 'info'];

watch(() => props.id, () => { thread.value = null; messages.value = []; reply.value = ''; load(); });
onMounted(() => { load(); timer = setInterval(again, 10000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <section class="frame-card olc-card" aria-labelledby="olc-open">
        <Btn v-if="back" variant="ghost" size="sm" class="olc-back" @click="emit('back')"><Icon name="arrow-left" size="sm" />{{ t('c_personal.dmx_all') }}</Btn>
        <div ref="answers" class="page-answers">
            <p v-if="notice" role="status" class="frame-chip frame-chip--ok olc-note"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="error" role="alert" class="frame-chip frame-chip--warn olc-note"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
        </div>
        <template v-if="thread">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="isPhone ? 'phone' : 'mail'" size="sm" /></span>
                <h2 id="olc-open">{{ who }}</h2>
            </div>
            <p class="muted">{{ t(`c_personal.olc_kind_${thread.kind}`) }} · <bdi>{{ thread.address }}</bdi>
                <template v-if="thread.contact_id"> · <a href="/workspace/contacts">{{ t('c_personal.olc_open_contact') }}</a></template>
                <template v-else> · {{ t('c_personal.olc_no_contact') }}</template>
            </p>
            <p class="frame-chip olc-note" role="note"><Icon name="info" size="sm" />{{ t(isPhone ? 'c_personal.olc_protect_phone' : 'c_personal.olc_protect_mail') }}</p>
            <div v-if="isPhone" class="me-seg">
                <Btn variant="secondary" :disabled="busy" @click="ring"><Icon name="phone" size="sm" />{{ t('c_personal.olc_call') }}</Btn>
            </div>
            <div role="log" aria-live="polite" :aria-label="t('c_personal.dmx_thread_label')"><ul class="frame-list olc-messages">
                <li v-for="m in messages" :key="m.id" class="frame-row olc-msg" :class="{ 'olc-msg--out': m.direction === 'out' }">
                    <span class="frame-row-main">
                        <span class="frame-row-s">{{ m.direction === 'out' ? t('c_personal.olc_you') : who }} · {{ when(m.created_at) }}</span>
                        <template v-if="m.kind === 'call'">
                            <span>{{ callText(m) }}</span>
                            <audio v-if="m.status === 'voicemail'" controls preload="none" :src="`/outside/phone/voicemail/${m.id}`" :aria-label="t('c_personal.twl_voicemail_play')"></audio>
                        </template>
                        <template v-else>
                            <span v-if="m.subject" class="frame-row-t">{{ m.subject }}</span>
                            <span class="me-prose olc-body">{{ m.body }}</span>
                            <span v-if="m.error" class="frame-row-s">{{ m.error }}</span>
                        </template>
                    </span>
                    <span v-if="m.kind !== 'call' && m.direction === 'out'" class="frame-row-end">
                        <span class="frame-chip" :class="`frame-chip--${look(m.status)[0]}`"><Icon :name="look(m.status)[1]" size="sm" />{{ t(`c_personal.olc_status_${m.status}`) }}</span>
                        <template v-if="m.status === 'pending' || m.status === 'failed'">
                            <Btn variant="primary" size="sm" :disabled="busy" @click="send(m)">{{ m.status === 'failed' ? t('c_personal.olc_send_again') : t('c_personal.olc_send') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="discard(m)">{{ t('c_personal.olc_discard') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul></div>
            <CarSayIt :example="t('c_me.car_ex_messages')" />
            <form class="me-form olc-reply car-hide" @submit.prevent="hold">
                <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                    <Btn variant="ghost" size="sm" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                </p>
                <Field :label="t('c_personal.olc_reply')" :hint="t('c_personal.olc_reply_note')">
                    <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="reply" required maxlength="5000" rows="3" :aria-describedby="describedBy" @blur="unsent.leave()"></textarea></template>
                </Field>
                <p v-if="!canReply" class="muted">{{ t('c_personal.olc_need_setup') }} <a href="/outside#olc-channels">{{ t('c_personal.olc_channels') }}</a></p>
                <div><Btn type="submit" variant="primary" :disabled="busy || !canReply">{{ t('c_personal.olc_hold') }}</Btn></div>
            </form>
        </template>
        <h2 v-else id="olc-open">{{ error ? t('c_personal.dmx_no_name') : t('c_personal.olc_loading') }}</h2>
    </section>
</template>

<style scoped>
.olc-card { display: grid; gap: var(--space-3); min-inline-size: 0; scroll-margin-block-start: calc(var(--frame-head-h, 4rem) + var(--space-2)); }
.olc-card > .frame-card-head { margin: 0; }
.muted { color: var(--gov-fg-muted); overflow-wrap: anywhere; margin: 0; }
.olc-note { justify-self: start; white-space: normal; }
.olc-back { justify-self: start; display: none; }
@media (max-width: 63.99rem) { .olc-back { display: inline-flex; } }
[data-screen="tv"] .olc-back { display: none; }
.olc-msg { flex-wrap: wrap; align-items: flex-start; }
.olc-msg .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.olc-msg--out { padding-inline-start: var(--space-4); border-inline-start: 3px solid var(--gov-border); }
.olc-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.olc-msg audio { max-inline-size: 100%; }
</style>
