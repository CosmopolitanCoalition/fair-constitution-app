<script setup>
/**
 * W-1118: the bridges to outside chats on the page Tools to add. One part for each service: what it
 * does, what the outside service thinks of it, the licence with the link to the source, its state, and
 * for Telegram the two values of the app of this box. The page asks the box to start or stop a bridge
 * (the event `ask`), as for every other program.
 */
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    bridges: { type: Array, default: () => [] },
    /** The rows of the programs list, for the newest state after a request. */
    programs: { type: Array, default: () => [] },
    canProgram: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
defineEmits(['ask']);
const { t } = useI18n();

const saved = ref(null); // the answer of the last save
const rows = computed(() => (saved.value || props.bridges).map(b => {
    const p = props.programs.find(x => x.id === b.program);
    return { ...b, row: p || { id: b.program }, state: p?.health?.state || b.state, waiting: p ? p.health?.waiting?.status || null : null, lines: p?.health?.lines || b.lines };
}));
const LOOK = { running: ['check', 'ok'], stopped: ['minus', 'muted'], unhealthy: ['alert-triangle', 'warn'] };
const look = s => LOOK[s] || ['minus', 'muted'];

const app = reactive({ number: '', hash: '' });
const saving = ref(false), error = ref(''), done = ref(false);
async function save() {
    if (saving.value) return;
    saving.value = true; error.value = ''; done.value = false;
    try {
        const r = await csrfFetch('/node/bundles/bridges/telegram', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ number: app.number, hash: app.hash }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        saved.value = j.bridges;
        app.number = ''; app.hash = '';
        done.value = true;
    } catch (e) { error.value = e.message; } finally { saving.value = false; }
}
</script>

<template>
    <FrameCard v-if="rows.length" :title="t('c_personal.cbr_title')" mark="gear" space="box">
        <p>{{ t('c_personal.cbr_intro') }}</p>
        <p class="frame-row-s">{{ t('c_personal.cbr_private') }}</p>
        <p class="frame-row-s">{{ t('c_personal.cbr_texts') }}</p>
        <FlowStart surface="node.bundles.bridges" flow="chat-bridges" variant="primary" :label="t('c_personal.cbr_guide')" />
        <p v-if="!canProgram" class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.bnd_prog_operator_only') }}</p>

        <article v-for="b in rows" :key="b.id" class="bx-sub" :data-bridge="b.id" :aria-labelledby="'cbr-' + b.id">
            <h3 :id="'cbr-' + b.id" class="bx-h3">{{ b.name }}</h3>
            <p class="bx-chips">
                <span class="frame-chip" :class="'frame-chip--' + look(b.state)[1]"><Icon :name="look(b.state)[0]" size="sm" />{{ t(`c_personal.bnd_prog_state_${b.state}`) }}</span>
                <StateChip v-if="b.waiting" state="pending">{{ t(`c_personal.bnd_prog_status_${b.waiting}`) }}</StateChip>
            </p>
            <h4 class="bx-h3">{{ t('c_personal.cbr_risk') }}</h4>
            <p>{{ b.risk }}</p>
            <p v-if="b.lacks" class="frame-row-s"><Icon name="info" size="sm" /> {{ b.lacks }}</p>
            <div role="status"><ul class="bx-marks"><li v-for="(line, i) in b.lines" :key="i"><Icon name="info" size="sm" />{{ line }}</li></ul></div>

            <form v-if="b.id === 'telegram' && canProgram" class="wz-form" @submit.prevent="save">
                <h4 class="bx-h3">{{ t('c_personal.cbr_tel_title') }}</h4>
                <p class="frame-row-s">{{ b.lacks ? t('c_personal.cbr_tel_note') : t('c_personal.cbr_tel_saved') }}</p>
                <p><a href="https://my.telegram.org/apps" target="_blank" rel="noopener noreferrer">{{ t('c_personal.cbr_tel_page') }}</a></p>
                <Field :label="t('c_personal.cbr_tel_number')" :hint="t('c_personal.cbr_tel_number_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="app.number" :aria-describedby="describedBy" class="field-input" maxlength="20" inputmode="numeric" autocomplete="off" required></template>
                </Field>
                <SecretInput v-model="app.hash" :label="t('c_personal.cbr_tel_hash')" :hint="t('c_personal.cbr_tel_hash_hint')" name="telegram-app-hash" required />
                <p v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" />{{ error }}</p>
                <p v-if="done" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ t('c_personal.cbr_tel_done') }}</p>
                <div class="wz-actions"><Btn type="submit" size="sm" variant="secondary" :disabled="saving">{{ t('c_personal.cbr_tel_save') }}</Btn></div>
            </form>

            <div v-if="canProgram" class="wz-actions">
                <Btn size="sm" variant="secondary" :disabled="busy || !!b.lacks" :aria-label="t('c_personal.bnd_prog_start') + ': ' + b.name" @click="$emit('ask', b.row, 'start')"><Icon name="play" size="sm" />{{ t('c_personal.bnd_prog_start') }}</Btn>
                <Btn size="sm" variant="secondary" :disabled="busy" :aria-label="t('c_personal.bnd_prog_stop') + ': ' + b.name" @click="$emit('ask', b.row, 'stop')"><Icon name="stop" size="sm" />{{ t('c_personal.bnd_prog_stop') }}</Btn>
                <Btn size="sm" variant="secondary" :disabled="busy" :aria-label="t('c_personal.bnd_prog_ask') + ': ' + b.name" @click="$emit('ask', b.row, 'check')">{{ t('c_personal.bnd_prog_ask') }}</Btn>
            </div>
            <p class="frame-row-s">{{ t('c_personal.cbr_licence', { version: b.version, licence: b.licence }) }} <a :href="b.source" target="_blank" rel="noopener noreferrer">{{ t('c_personal.cbr_source', { name: b.name }) }}</a></p>
        </article>
    </FrameCard>
</template>
