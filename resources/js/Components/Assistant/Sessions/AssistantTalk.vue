<script setup>
/**
 * W-1113: the open conversation of an assistant: who reads it, its messages, an approval card where
 * a tool asks for one, and the box to type in. The page above does every request.
 */
import { computed, nextTick, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { answeredLabel, relayNote } from '@/lib/answeredBy';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    /** lib/assistants.js asThread, or null before the first conversation. */
    thread: { type: Object, default: null },
    /** The conversations of the assistant, the newest first. */
    conversations: { type: Array, default: () => [] },
    title: { type: String, default: '' },
    draft: { type: String, default: '' },
    busy: { type: Boolean, default: false },
    sending: { type: Boolean, default: false },
    panel: { type: Boolean, default: false },
    /** The approval card of the last answer: { id, title, detail, risk, decision, failed }. */
    card: { type: Object, default: null },
    /** The page the last answer names: { title, link }. */
    link: { type: Object, default: null },
});
const emit = defineEmits(['send', 'older', 'conversation', 'fresh', 'keep', 'decide', 'panel', 'back', 'update:draft']);
const { t } = useI18n();
const fmt = useLocaleFormat();
const log = ref(null), quiet = ref(false);
const a = computed(() => props.thread?.assistant || null);
const c = computed(() => props.thread?.conversation || null);
const messages = computed(() => props.thread?.messages || []);
const canTalk = computed(() => (c.value ? c.value.can_talk !== false : a.value ? a.value.can_talk : true));
const shared = computed(() => a.value && a.value.owner.kind !== 'person');
const when = (m) => fmt.time(parseTs(m.created_at), { timeStyle: 'short' });
const who = (m) => (m.role !== 'user' ? a.value?.name || t('c_assistants.assistant') : m.speaker && shared.value ? m.speaker : t('c_assistants.you'));
const chatLine = (x) => (x.can_read === false ? t('c_assistants.conversation_hidden')
    : `${x.title} · ${fmt.date(parseTs(x.updated_at), { dateStyle: 'medium' })}${x.sensitive ? ` · ${t('c_assistants.tag_sensitive')}` : ''}`);

/** The page calls these after it changed the messages. */
const toEnd = () => nextTick(() => { if (log.value) log.value.scrollTop = log.value.scrollHeight; });
async function keepPlace(change) {
    const box = log.value;
    const fromEnd = box ? box.scrollHeight - box.scrollTop : 0;
    // The log is quiet while older messages go in, so a screen reader does not read all of them aloud.
    quiet.value = true;
    await nextTick();
    change();
    await nextTick();
    if (box) { box.scrollTop = box.scrollHeight - fromEnd; box.focus({ preventScroll: true }); }
    quiet.value = false;
}
defineExpose({ toEnd, keepPlace });
</script>

<template>
    <section class="frame-card ast-talk" aria-labelledby="ast-talk-h">
        <div class="ast-back"><Btn variant="ghost" size="sm" icon="arrow-left" @click="emit('back')">{{ t('c_assistants.back_list') }}</Btn></div>
        <div class="frame-card-head">
            <span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span>
            <h2 id="ast-talk-h" tabindex="-1">{{ title }}</h2>
            <Btn v-if="thread" variant="ghost" size="sm" icon="sliders" :aria-expanded="String(panel)" @click="emit('panel')">{{ t(panel ? 'c_assistants.panel_close' : 'c_assistants.panel_open') }}</Btn>
        </div>

        <div v-if="a && (conversations.length > 1 || (a.can_talk && a.name))" class="ast-chats">
            <label v-if="conversations.length" class="ast-chat-pick">
                <span class="field-label">{{ t('c_assistants.conversations') }}</span>
                <select class="select" :value="c ? c.id : ''" :disabled="busy" @change="emit('conversation', $event.target.value)">
                    <option v-if="!c" value="">{{ t('c_assistants.start_new') }}</option>
                    <option v-for="x in conversations" :key="x.id" :value="x.id" :disabled="x.can_read === false">{{ chatLine(x) }}</option>
                </select>
            </label>
            <Btn v-if="a.can_talk && a.name" variant="secondary" size="sm" icon="plus" :disabled="busy" @click="emit('fresh')">
                {{ t('c_assistants.new_chat') }}<span class="visually-hidden">: {{ t('c_assistants.conversation_new', { name: a.name }) }}</span>
            </Btn>
        </div>

        <p v-if="c && c.sensitive" class="ast-note"><Icon name="lock" size="sm" />{{ t('c_assistants.sensitive_note') }}</p>
        <p v-else-if="a && a.public_record" class="ast-note"><Icon name="globe" size="sm" />{{ t('c_assistants.public_note') }}</p>
        <p v-else-if="shared" class="ast-note"><Icon name="users" size="sm" />{{ t('c_assistants.shared_note', { owner: a.owner.name || '' }) }}</p>
        <div v-if="a && a.keep === 'throwaway'" class="ast-note">
            <Icon name="clock" size="sm" /><span>{{ t('c_assistants.throwaway_note') }}</span>
            <Btn v-if="a.can_manage" variant="primary" size="sm" :disabled="busy" @click="emit('keep')">{{ t('c_assistants.keep') }}</Btn>
        </div>

        <div ref="log" tabindex="0" class="ast-thread" role="log" :aria-label="t('c_assistants.this_chat')" :aria-live="quiet ? 'off' : 'polite'">
            <div v-if="thread && thread.older" class="ast-older"><Btn variant="secondary" size="sm" :disabled="busy" @click="emit('older')">{{ t('c_assistants.older') }}</Btn></div>
            <p v-if="!messages.length" class="muted">{{ t('c_assistants.empty') }}</p>
            <div v-for="m in messages" :key="m.id" class="ast-msg" :class="m.role">
                <span class="ast-who">{{ who(m) }} · {{ when(m) }}</span>
                <p dir="auto">{{ m.text }}</p>
                <small v-if="answeredLabel(m, t)" class="muted ast-by">{{ answeredLabel(m, t) }}</small>
                <small v-if="relayNote(m, t)" class="muted ast-by">{{ relayNote(m, t) }}</small>
            </div>
            <p v-if="sending" class="muted" role="status">{{ t('c_assistants.thinking') }}</p>
        </div>

        <section v-if="card" class="ast-card" :aria-label="t('c_personal.dra_card')">
            <p class="ast-card-head">{{ t('c_personal.dra_card') }}<span v-if="card.risk === 'high'" class="frame-chip"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.dra_high') }}</span></p>
            <strong>{{ card.title }}</strong>
            <p v-if="card.detail" class="ast-card-detail">{{ card.detail }}</p>
            <div v-if="!card.decision" class="me-seg">
                <Btn variant="primary" :disabled="busy" @click="emit('decide', true)">{{ t('c_personal.dra_approve') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="emit('decide', false)">{{ t('c_personal.dra_reject') }}</Btn>
            </div>
            <p v-else class="muted" role="status">{{ t(`c_personal.dra_${card.decision}`) }}</p>
            <p v-if="card.failed && !card.decision" class="field-error" role="alert">{{ t('c_personal.dra_failed') }}</p>
        </section>
        <p v-if="link"><Link :href="link.link">{{ t('c_assistants.page_link', { title: link.title }) }}</Link></p>

        <form v-if="canTalk" class="ast-form" @submit.prevent="emit('send')">
            <textarea :value="draft" class="field-input" rows="2" maxlength="2000" :aria-label="t('c_assistants.say')" :placeholder="t('c_assistants.say')" autocomplete="off"
                @input="emit('update:draft', $event.target.value)" @keydown.enter.exact="$event.isComposing || ($event.preventDefault(), emit('send'))"></textarea>
            <Btn variant="primary" type="submit" :disabled="busy || !draft.trim()">{{ t('c_assistants.send') }}</Btn>
        </form>
        <p v-else class="muted">{{ t('c_assistants.read_only') }}</p>
    </section>
</template>

<style scoped>
.ast-back { display: none; }
@media (max-width: 48rem) { .ast-back { display: block; margin-block-end: var(--space-2); } }
.ast-chats { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: end; margin-block-end: var(--space-2); }
.ast-chat-pick { flex: 1 1 14rem; min-inline-size: 0; display: grid; gap: var(--space-1); }
.ast-chat-pick select { inline-size: 100%; }
.ast-note { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin: 0 0 var(--space-2); padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-inline-start: 3px solid var(--gov-gold); border-radius: var(--radius-md); font-size: var(--text-sm); }
.ast-note span { flex: 1 1 12rem; }
.ast-thread { max-block-size: 55vh; overflow-y: auto; display: grid; gap: var(--space-2); margin-block: var(--space-3); padding: var(--space-1); }
.ast-msg { max-inline-size: 90%; justify-self: start; padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-bg)); }
.ast-msg.user { justify-self: end; background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); }
[data-theme="hc"] .ast-msg { border: 2px solid var(--gov-fg); }
.ast-who { font-size: var(--text-sm); color: var(--gov-fg-muted); font-weight: 600; }
.ast-msg p { margin: var(--space-1) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.ast-by { display: block; font-size: var(--text-xs); }
.ast-older { justify-self: center; }
.ast-card { display: grid; gap: var(--space-2); padding: var(--space-3); margin-block-end: var(--space-3); border: 2px solid var(--gov-gold); border-radius: var(--radius-lg); }
.ast-card p { margin: 0; }
.ast-card-head { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; font-weight: 600; }
.ast-card-detail { white-space: pre-wrap; overflow-wrap: anywhere; }
.ast-form { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: end; }
.ast-form textarea { flex: 1 1 14rem; min-inline-size: 0; resize: vertical; }
[data-screen="tv"] .ast-thread { font-size: var(--text-lg); max-block-size: 60vh; }
</style>
