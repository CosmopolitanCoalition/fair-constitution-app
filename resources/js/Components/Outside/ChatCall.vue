<script setup>
/**
 * W-1118 - a call with the people of an outside chat. The person opens the panel, reads and changes the message,
 * and presses Send: only then a link goes into the chat. While the link works the panel shows the way into
 * the call, where the person lets each guest in. End the link closes it for everybody.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({
    chat: { type: Object, required: true },
    /** { on, reach: any | home | none, secure, number, live: { path, link, until } | null } */
    call: { type: Object, required: true },
    busy: Boolean,
    /** Sends to the box: (method, data) => the new chat, or null when it was refused. */
    run: { type: Function, required: true },
});
const { t } = useI18n({ useScope: 'global' });
const fmt = useLocaleFormat();
const open = ref(false), text = ref('');
let key = null;
const until = computed(() => { const d = new Date(props.call.live?.until || ''); return Number.isNaN(d.getTime()) ? '' : `${fmt.date(d)} ${fmt.time(d)}`; });
// No own id on an old browser: the box makes one.
const nameKey = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : null);

function show() {
    open.value = !open.value;
    if (!open.value) return;
    text.value = t('c_personal.bcl_words'); key = nameKey();
    nextTick(() => document.getElementById('bcl-text')?.focus());
}
async function send() {
    // One key for one message: a second press after a lost answer posts nothing twice.
    if (await props.run('POST', { text: text.value, ...(key ? { key } : {}) })) open.value = false;
}
watch(() => props.chat.id, () => { open.value = false; });
</script>

<template>
    <div v-if="call.on" class="bcl car-hide">
        <div v-if="call.live" class="bcl-live" role="group" :aria-label="t('c_personal.bcl_open')">
            <p><Icon name="phone" size="sm" /> <strong>{{ t('c_personal.bcl_open') }}</strong> {{ t('c_personal.bcl_open_note') }} <span v-if="until" class="muted">{{ t('c_personal.bcl_until', { when: until }) }}</span></p>
            <div class="me-seg">
                <a class="btn btn--primary btn--sm" :href="call.live.path">{{ t('c_personal.bcl_go') }}</a>
                <Btn v-if="!chat.left" variant="ghost" size="sm" :disabled="busy" :aria-expanded="open" @click="show">{{ t('c_personal.bcl_again') }}</Btn>
                <Btn variant="ghost" size="sm" @click="run('DELETE')">{{ t('c_personal.bcl_end') }}</Btn>
            </div>
        </div>
        <div v-else-if="!chat.left"><Btn variant="secondary" size="sm" :disabled="busy" :aria-expanded="open" @click="show"><Icon name="phone" size="sm" />{{ t('c_personal.bcl_call') }}</Btn></div>

        <form v-if="open && !chat.left" class="me-form bcl-form" :aria-label="t('c_personal.bcl_call')" @submit.prevent="send">
            <p v-if="call.reach === 'none'" role="alert">{{ t('c_personal.bcl_reach_none') }}</p>
            <template v-else>
                <p>{{ t('c_personal.bcl_how', { name: chat.service_name }) }}</p>
                <p v-if="call.reach === 'home'" class="frame-chip frame-chip--warn bcl-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.bcl_reach_home') }}</p>
                <p v-if="!call.secure" class="frame-chip frame-chip--warn bcl-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.bcl_plain') }}</p>
                <Field id="bcl-text" :label="t('c_personal.bcl_text')" :hint="call.number ? t('c_personal.bcl_text_phone', { number: call.number }) : t('c_personal.bcl_text_note')">
                    <template #control="{ id, describedBy }"><textarea :id="id" v-model="text" class="field-input" rows="2" maxlength="1000" dir="auto" :aria-describedby="describedBy"></textarea></template>
                </Field>
                <div class="me-seg">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.bcl_send', { name: chat.service_name }) }}</Btn>
                    <Btn variant="ghost" @click="open = false">{{ t('c_personal.dmx_cancel') }}</Btn>
                </div>
            </template>
        </form>
    </div>
</template>

<style scoped>
.bcl, .bcl-live, .bcl-form { display: grid; gap: var(--space-2); min-inline-size: 0; }
.bcl p { margin: 0; overflow-wrap: anywhere; }
.bcl-live { padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-inline-start: 3px solid var(--gov-gold-line, var(--gov-border-strong)); border-radius: var(--radius-lg); }
.bcl-form { max-inline-size: none; }
.bcl-note { justify-self: start; white-space: normal; }
</style>
