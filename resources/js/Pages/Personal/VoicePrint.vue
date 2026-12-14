<script setup>
/**
 * Personal/VoicePrint — the person's own voice print (W-0538).
 *
 * A person may teach the room speaker their voice. The print is sealed in their own space and never
 * leaves this node. They delete it here at any time. A voice alone never opens private items, a
 * locked area, a payment or a vote: the shared display still asks for a PIN or a passkey.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ print: Object, waiting: Boolean, can_enrol: Boolean });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ print: props.print, waiting: props.waiting, can_enrol: props.can_enrol });
const busy = ref(false), error = ref(''), notice = ref('');

async function call(method, path, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json' } });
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
const refresh = () => call('GET', '/settings/voice-print/data', '');
const when = v => { try { return localeFmt.dateTime ? localeFmt.dateTime(v) : new Date(v).toLocaleString(); } catch { return v; } };
</script>

<template>
    <SettingsShell current="voice-print" :title="t('c_personal.pas_print_title')">
        <template #intro>{{ t('c_personal.pas_print_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="pas-print-now">
            <h3 id="pas-print-now">{{ t('c_personal.pas_print_now') }}</h3>
            <p v-if="state.print.enrolled">{{ t('c_personal.pas_print_have', { n: state.print.samples }) }}
                <span v-if="state.print.updated_at" class="muted">{{ t('c_personal.pas_print_when', { when: when(state.print.updated_at) }) }}</span></p>
            <p v-else>{{ t('c_personal.pas_print_none') }}</p>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy || !state.can_enrol" @click="start">{{ state.print.enrolled ? t('c_personal.pas_print_again') : t('c_personal.pas_print_start') }}</Btn>
                <Btn v-if="state.print.enrolled || state.waiting" variant="danger" :disabled="busy" @click="remove">{{ t('c_personal.pas_print_delete') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="refresh">{{ t('c_personal.pas_print_refresh') }}</Btn>
            </div>
            <p v-if="!state.can_enrol" class="muted">{{ t('c_personal.pas_print_own_device') }}</p>
            <p v-if="state.waiting" role="status">{{ t('c_personal.pas_print_waiting') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="pas-print-rules">
            <h3 id="pas-print-rules">{{ t('c_personal.pas_print_rules') }}</h3>
            <ul class="settings-list">
                <li>{{ t('c_personal.pas_print_rule_sealed') }}</li>
                <li>{{ t('c_personal.pas_print_rule_node') }}</li>
                <li>{{ t('c_personal.pas_print_rule_ask') }}</li>
                <li>{{ t('c_personal.pas_print_rule_never') }}</li>
                <li>{{ t('c_personal.pas_print_rule_delete') }}</li>
            </ul>
        </section>
    </SettingsShell>
</template>
