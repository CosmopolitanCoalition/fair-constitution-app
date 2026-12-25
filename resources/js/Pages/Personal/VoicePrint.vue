<script setup>
/**
 * Personal/VoicePrint — the person's own voice print (W-0538).
 *
 * A person may teach the room speaker their voice. The print is sealed in their own space and never
 * leaves this node. They delete it here at any time. A voice alone never opens private items, a
 * locked area, a payment or a vote: the shared display still asks for a PIN or a passkey.
 *
 * Work row W-1119: the person agrees here, apart from teaching the voice, that meetings use the print to write the
 * own name beside the own words. It is off until the person presses the switch.
 *
 * Lane R1b: the page in the Me pattern. One card for the print (state as a chip with a word, the
 * actions at the card foot), one card for the rules as a list of rows.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ print: Object, waiting: Boolean, can_enrol: Boolean });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ print: props.print, waiting: props.waiting, can_enrol: props.can_enrol });
const busy = ref(false), error = ref(''), notice = ref('');

async function call(method, path, done, body = null) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const start = () => call('POST', '/settings/voice-print/start', t('c_personal.pas_print_started'));
function remove() {
    if (!window.confirm(t('c_personal.pas_print_delete_confirm'))) return;
    call('DELETE', '/settings/voice-print', t('c_personal.pas_print_deleted'));
}
async function agree(box) {
    const on = box.checked;
    await call('POST', '/settings/voice-print/meetings', on ? t('c_personal.pas_print_meet_given') : t('c_personal.pas_print_meet_taken'), { on });
    box.checked = state.value.print.meetings; // a refused act leaves the box as it was
}
const refresh = () => call('GET', '/settings/voice-print/data', '');
const when = v => { try { return localeFmt.dateTime(v); } catch { return v; } };
const RULES = [
    ['lock', 'pas_print_rule_sealed'], ['box', 'pas_print_rule_node'], ['users', 'pas_print_rule_ask'],
    ['shield', 'pas_print_rule_never'], ['x', 'pas_print_rule_delete'],
];
</script>

<template>
    <MePage settings :title="t('c_personal.pas_print_title')">
        <template #intro>{{ t('c_personal.pas_print_intro') }}</template>
        <template #actions>
            <Btn variant="ghost" size="sm" :disabled="busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.pas_print_refresh') }}</Btn>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>

        <FrameCard :title="t('c_personal.pas_print_now')" mark="mic" space="me">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ state.print.enrolled ? t('c_personal.pas_print_have', { n: state.print.samples }) : t('c_personal.pas_print_none') }}</span>
                        <span v-if="state.print.enrolled && state.print.updated_at" class="frame-row-s">{{ t('c_personal.pas_print_when', { when: when(state.print.updated_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="state.waiting" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_me.vp_waiting') }}</span>
                        <span v-else-if="state.print.enrolled" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.vp_known') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.vp_not_known') }}</span>
                    </span>
                </li>
            </ul>
            <p v-if="state.waiting" role="status">{{ t('c_personal.pas_print_waiting') }}</p>
            <p v-if="!state.can_enrol" class="frame-row-s">{{ t('c_personal.pas_print_own_device') }}</p>
            <div class="frame-card-foot">
                <Btn variant="primary" :disabled="busy || !state.can_enrol" @click="start"><Icon name="mic" size="sm" />{{ state.print.enrolled ? t('c_personal.pas_print_again') : t('c_personal.pas_print_start') }}</Btn>
                <Btn v-if="state.print.enrolled || state.waiting" variant="danger" :disabled="busy" @click="remove">{{ t('c_personal.pas_print_delete') }}</Btn>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_personal.pas_print_meet')" mark="users" space="me">
            <p id="vp-meet-what">{{ t('c_personal.pas_print_meet_what') }}</p>
            <p class="frame-row-s">{{ t('c_personal.pas_print_meet_note') }}</p>
            <p v-if="!state.print.enrolled" class="frame-row-s">{{ t('c_personal.pas_print_meet_first') }}</p>
            <CheckboxField v-else :model-value="state.print.meetings" aria-describedby="vp-meet-what" :disabled="busy || (!state.print.meetings && !state.can_enrol)" @change="agree($event.target)">{{ t('c_personal.pas_print_meet_switch') }}</CheckboxField>
        </FrameCard>

        <FrameCard :title="t('c_personal.pas_print_rules')" mark="shield" space="me">
            <ul class="frame-list">
                <li v-for="[icon, key] in RULES" :key="key" class="frame-row">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="icon" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.' + key) }}</span></span>
                </li>
            </ul>
        </FrameCard>
    </MePage>
</template>
