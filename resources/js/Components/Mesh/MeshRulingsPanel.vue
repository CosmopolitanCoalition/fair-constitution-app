<script setup>
/**
 * Work rows W-0996 and W-0998 (operator rulings of 2026-12-19, night), on the mesh health page.
 *   The copy: the records of the communities on this box are copied to each linked box. The card
 *   shows how far each copy is and what this box keeps for other boxes.
 *   The wait: the days this box waits for a box that does not answer. The operators of the
 *   linked boxes agree on it. The operator proposes a value or answers a proposal here.
 *   The resync: the operator starts it for one box. The result is shown in words.
 *   A place another box holds: when that box has not answered for the wait, the operator opens
 *   the place here from the copy.
 * Everyone signed in reads. Only the operator of the box acts.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ state: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const busy = ref(false), error = ref(''), notice = ref(''), days = ref('');
const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : t('c_personal.mhl_never'));
const resyncOf = server => (props.state.resyncs || []).find(r => r.server_id === server);
const known = () => (props.state.nodes || []).filter(n => n.id);

async function post(path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = done(j);
        emit('changed', j);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const resync = n => post(`/settings/mesh-health/${n.id}/resync`, null, j => j.resync?.sentence || '');
const propose = () => post('/settings/mesh-health/wait', { days: days.value }, () => { days.value = ''; return t('c_personal.mrl_wait_proposed'); });
const answer = (p, yes) => post(`/settings/mesh-health/wait/${p.id}/answer`, { yes }, () => t('c_personal.mrl_wait_answered'));
const openCopy = o => post(`/settings/mesh-health/${o.server_id}/open-copy`, { jurisdiction_id: o.jurisdiction_id }, j => j.opened || '');
</script>

<template>
    <div class="frame-grid">
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <FrameCard :title="t('c_personal.mrl_copy_title')" mark="copy" space="community">
            <p class="frame-row-s">{{ t('c_personal.mrl_copy_intro', { n: state.copy?.target_seconds ?? 5 }) }}</p>
            <p class="frame-row-s">{{ t('c_personal.mrl_batch_intro', { n: state.copy?.ballot_batch?.size ?? 20, m: state.copy?.ballot_batch?.minutes ?? 60 }) }}</p>
            <p v-if="!(state.copy?.to || []).length && !(state.copy?.from || []).length" class="frame-row-s">{{ t('c_personal.mrl_copy_none') }}</p>
            <ul v-else class="frame-list">
                <li v-for="c in state.copy.to" :key="'to-' + c.server_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_personal.mrl_copy_to', { node: c.node }) }}</span>
                        <span class="frame-row-s">{{ c.first_copy_done ? t('c_personal.mrl_copy_state', { waiting: c.waiting, sent: c.rows_sent, at: when(c.last_sent_at) }) : t('c_personal.mrl_copy_first', { sent: c.rows_sent }) }}</span>
                        <span v-if="c.last_error" class="frame-row-s"><Icon name="alert-triangle" size="sm" /> {{ c.last_error }} ({{ when(c.last_error_at) }})</span>
                    </span>
                </li>
                <li v-for="c in state.copy.from" :key="'from-' + c.server_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_personal.mrl_copy_from', { node: c.node }) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.mrl_copy_kept', { n: c.rows_received, at: when(c.last_received_at) }) }}</span>
                        <span v-if="(c.closed_batches || []).length && !(c.vote_again || []).length" class="frame-row-s">{{ t('c_personal.mrl_batch_closed', { n: c.closed_batches.reduce((s, b) => s + b.ballots, 0), node: c.node }) }}</span>
                        <template v-for="b in c.vote_again || []" :key="b.batch_id">
                            <span class="frame-row-s"><Icon name="alert-triangle" size="sm" /> {{ t('c_personal.mrl_batch_lost', { n: b.people.length, node: c.node, at: when(b.hour) }) }}</span>
                            <span class="frame-row-s">{{ listText(b.people.map(p => p.name || t('c_personal.mrl_batch_person'))) }}</span>
                        </template>
                    </span>
                </li>
            </ul>
            <ul v-if="(state.openable || []).length" class="frame-list">
                <li v-for="o in state.openable" :key="o.jurisdiction_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_personal.mrl_open_place', { place: o.place, node: o.node }) }}</span>
                        <span class="frame-row-s">{{ o.refusal || t('c_personal.mrl_open_ready', { node: o.node }) }}</span>
                    </span>
                    <Btn v-if="!o.refusal" variant="secondary" :disabled="busy" @click="openCopy(o)">{{ t('c_personal.mrl_open_button') }}</Btn>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.mrl_wait_title')" mark="clock" space="box">
            <p class="frame-row-t">{{ t('c_personal.mrl_wait_now', { n: state.wait?.days ?? 7 }) }}</p>
            <p class="frame-row-s">{{ state.wait?.source === 'agreed' ? t('c_personal.mrl_wait_agreed') : t('c_personal.mrl_wait_desk') }} {{ t('c_personal.mrl_wait_place') }}</p>
            <ul v-if="(state.wait?.proposals || []).length" class="frame-list">
                <li v-for="p in state.wait.proposals" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.from ? t('c_personal.mrl_wait_from', { node: p.from, n: p.days }) : t('c_personal.mrl_wait_mine', { n: p.days }) }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.mrl_wait_status_${p.status}`) }} · {{ t('c_personal.mrl_wait_count', { yes: p.yes, no: p.no, required: p.required, nodes: p.nodes, count: p.nodes }) }}</span>
                    </span>
                    <span v-if="p.can_answer" class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="answer(p, true)">{{ t('c_personal.mrl_wait_yes') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="answer(p, false)">{{ t('c_personal.mrl_wait_no') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="state.wait?.can_propose" class="frame-card-foot" @submit.prevent="propose">
                <Field id="mrl-wait-days" :label="t('c_personal.mrl_wait_field')">
                    <template #control="{ id }"><input :id="id" v-model="days" class="field-input" type="number" inputmode="numeric" :min="state.wait.min" :max="state.wait.max" required></template>
                </Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.mrl_wait_propose') }}</Btn>
            </form>
        </FrameCard>

        <FrameCard v-if="known().length" :title="t('c_personal.mrl_resync_title')" mark="refresh-cw" space="box">
            <p class="frame-row-s">{{ t('c_personal.mrl_resync_intro') }}</p>
            <ul class="frame-list">
                <li v-for="n in known()" :key="n.server_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ n.name }}</span>
                        <span v-if="resyncOf(n.server_id)" class="frame-row-s">{{ resyncOf(n.server_id).sentence }} ({{ when(resyncOf(n.server_id).at) }})</span>
                        <span v-else class="frame-row-s">{{ t('c_personal.mrl_resync_never') }}</span>
                    </span>
                    <Btn v-if="state.can_resync" variant="secondary" :disabled="busy" @click="resync(n)">{{ t('c_personal.mrl_resync_button') }}</Btn>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>
