<script setup>
/**
 * Lane satellite-node (W-0722, W-0723, W-0726). The kind of this node.
 *
 * A full node runs every part it is set to run. A satellite node is a light node of its own: it
 * runs your own tools and gets the rest from your main node. The page shows the kind and what
 * it means, your nodes with their kinds, the step that joins this box to your main node as your
 * own box, the catch-up with the main node, and where this box turns speech into text.
 * Anyone signed in reads the page. The node owner changes the voice setting. The kind is read
 * only: it is chosen at the first setup (operator correction 2026-12-14).
 * Lane R5b: redrawn in the cards of the frame; every state is a mark and a word.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { whenText } from '@/lib/boxPages.js';

const props = defineProps({ state: Object });
const { t, locale } = useI18n();
const state = ref(props.state || {});
const busy = ref(false), error = ref(''), notice = ref('');
const mainPeer = ref('');

async function call(path, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { error.value = j.message || t('c_personal.sat_failed'); return null; }
        if (j.state) state.value = j.state;
        return j;
    } finally { busy.value = false; }
}

const kind = computed(() => state.value.node?.kind || 'full');
async function join() {
    if (!mainPeer.value) { error.value = t('c_personal.sat_join_choose'); return; }
    if (await call('/node/kind/join', { peer: mainPeer.value })) notice.value = t('c_personal.sat_join_sent');
}
async function syncNow() {
    const link = state.value.catch_up?.link_id;
    if (!link) return;
    const j = await call(`/settings/own-sync/${link}/run`);
    if (j) {
        notice.value = t('c_personal.sat_sync_done');
        const r = await fetch('/node/kind/data', { headers: { Accept: 'application/json' } }).catch(() => null);
        if (r && r.ok) state.value = await r.json();
    }
}
const voice = computed(() => state.value.voice || {});
const voiceOptions = computed(() => [
    { value: 'auto', label: t('c_personal.sat_voice_auto'), disabled: !state.value.can_change || busy.value },
    { value: 'here', label: t('c_personal.sat_voice_here'), disabled: !state.value.can_change || busy.value },
    { value: 'main', label: t('c_personal.sat_voice_main'), disabled: !state.value.can_change || busy.value },
]);
async function setVoice(value) {
    if (value === voice.value.choice) return;
    if (await call('/node/kind/voice', { choice: value })) notice.value = t('c_personal.sat_voice_saved');
}
const when = (v) => whenText(v, t('c_personal.sat_never'), locale.value);
const waitingText = (n, limit) => (n > limit ? t('c_personal.sat_waiting_more', { n: limit }) : String(n));
const STORE_KEYS = { calendar: 'c_personal.sat_store_calendar', contacts: 'c_personal.hsh_store_contacts', notes: 'c_personal.hsh_store_notes', assistant_memory: 'c_personal.hsh_store_memory' };
const storeName = (s) => t(STORE_KEYS[s] || 'c_personal.sat_store_tasks');
</script>

<template>
    <NodeFrame page="node-kind" :title="t('c_personal.sat_title')">
        <template #intro>{{ t('c_personal.sat_intro') }}</template>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.sat_kind_title')" mark="box" space="box">
                <p class="frame-big bx-kind">{{ kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</p>
                <p>{{ kind === 'satellite' ? t('c_personal.sat_kind_satellite_note') : t('c_personal.sat_kind_full_note') }}</p>
                <div v-if="!state.node?.available" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ t('c_personal.sat_not_ready') }}</p></div>
                <p class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.sat_kind_fixed') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.sat_nodes_title')" mark="globe" space="box">
                <ul v-if="(state.nodes || []).length" class="frame-list">
                    <li v-for="n in state.nodes" :key="n.link_id || 'here'" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ n.name }}</span>
                            <span v-if="n.here" class="frame-row-s">{{ t('c_personal.sat_this_box') }}</span>
                            <span v-if="n.household" class="frame-row-s">{{ t('c_personal.sat_household', { name: n.household }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--info"><Icon :name="n.kind === 'satellite' ? 'radio' : 'box'" size="sm" />{{ n.kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</span>
                            <StateChip v-if="!n.active" state="stale">{{ t('c_personal.sat_link_ended') }}</StateChip>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="globe" :title="t('c_boxpages.kind_no_nodes')" />
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.sat_what_title')" mark="list-checks" space="box">
            <div class="bx-cols">
                <div>
                    <h3 class="bx-h3">{{ t('c_personal.sat_runs_title') }}</h3>
                    <ul class="bx-marks"><li v-for="k in state.node?.runs || []" :key="'r' + k"><Icon name="check" size="sm" />{{ t('c_personal.sat_run_' + k) }}</li></ul>
                </div>
                <div>
                    <h3 class="bx-h3">{{ t('c_personal.sat_from_title') }}</h3>
                    <ul class="bx-marks"><li v-for="k in state.node?.from_main || []" :key="'f' + k"><Icon name="arrow-down" size="sm" />{{ t('c_personal.sat_from_' + k) }}</li></ul>
                </div>
                <div>
                    <h3 class="bx-h3">{{ t('c_personal.sat_off_title') }}</h3>
                    <ul class="bx-marks"><li v-for="k in state.node?.off || []" :key="'o' + k"><Icon name="minus" size="sm" />{{ t('c_personal.sat_off_' + k) }}</li></ul>
                </div>
            </div>
            <div class="frame-card-foot"><Link href="/node/community-dormant" class="btn btn--ghost">{{ t('c_personal.sat_open_dormant') }}</Link></div>
        </FrameCard>

        <FrameCard :title="t('c_personal.sat_join_title')" mark="arrow-up" space="box">
            <div v-if="state.main" role="status" class="wz-msg wz-msg--ok">
                <Icon name="check" size="sm" />
                <div class="wz-msg-body">
                    <p>{{ t('c_personal.sat_joined', { name: state.main.name }) }}</p>
                    <p v-if="state.main.household" class="frame-row-s">{{ t('c_personal.sat_household', { name: state.main.household }) }}</p>
                </div>
            </div>
            <template v-else>
                <p>{{ t('c_personal.sat_join_intro') }}</p>
                <ol class="wz-steps-plain">
                    <li><p>{{ t('c_personal.sat_join_step1', { email: state.email }) }}</p></li>
                    <li><p>{{ t('c_personal.sat_join_step2') }}</p><p><Link href="/node/connect">{{ t('c_personal.sat_open_connect') }}</Link></p></li>
                    <li><p>{{ t('c_personal.sat_join_step3') }}</p></li>
                    <li><p>{{ t('c_personal.sat_join_step4') }}</p></li>
                </ol>
                <div v-if="state.pending" role="status" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ t('c_personal.sat_join_waiting', { name: state.pending.node }) }}</p></div>
                <template v-else>
                    <EmptyState v-if="!(state.choices || []).length" icon="globe" :title="t('c_personal.sat_join_no_nodes')" />
                    <div v-else class="wz-form">
                        <Field :label="t('c_personal.sat_join_main')">
                            <template #control="{ id }">
                                <select :id="id" v-model="mainPeer" class="select">
                                    <option value="">{{ t('c_personal.sat_join_pick') }}</option>
                                    <option v-for="c in state.choices" :key="c.id" :value="c.id">{{ c.name }}</option>
                                </select>
                            </template>
                        </Field>
                        <div class="wz-actions"><Btn variant="primary" :disabled="busy || !mainPeer" @click="join">{{ t('c_personal.sat_join_ask') }}</Btn></div>
                    </div>
                </template>
            </template>
        </FrameCard>

        <FrameCard v-if="state.catch_up" :title="t('c_personal.sat_sync_title')" mark="refresh-cw" space="box">
            <p>{{ t('c_personal.sat_sync_intro') }}</p>
            <dl class="wz-facts bx-facts">
                <dt>{{ t('c_personal.sat_sync_last_ok') }}</dt><dd>{{ when(state.catch_up.last_ok_at) }}</dd>
                <dt>{{ t('c_personal.sat_sync_next') }}</dt><dd>{{ when(state.catch_up.next_try_at) }}</dd>
                <template v-if="state.catch_up.last_result"><dt>{{ t('c_personal.sat_sync_last_result') }}</dt><dd>{{ state.catch_up.last_result }}</dd></template>
            </dl>
            <div v-if="state.catch_up.fail_count > 0" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ t('c_personal.sat_sync_away', { n: state.catch_up.fail_count }) }}</p></div>
            <h3 class="bx-h3">{{ t('c_personal.sat_waiting_title') }}</h3>
            <ul class="frame-list">
                <li v-for="(n, s) in state.catch_up.waiting" :key="s" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ storeName(s) }}</span></span><span>{{ waitingText(n, state.catch_up.waiting_limit) }}</span></li>
            </ul>
            <div class="frame-card-foot">
                <Btn :disabled="busy" @click="syncNow"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.sat_sync_now') }}</Btn>
                <Link href="/settings/own-sync" class="btn btn--ghost">{{ t('c_personal.sat_open_own_sync') }}</Link>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_personal.sat_voice_title')" mark="mic" space="box">
            <p>{{ t('c_personal.sat_voice_intro') }}</p>
            <p v-if="!state.can_change" class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.sat_only_owner') }}</p>
            <p class="frame-row-s">{{ t('c_personal.sat_voice_host', { mb: voice.host?.memory_mb ?? '-', cores: voice.host?.cores ?? '-', count: voice.host?.cores ?? '-' }) }}</p>
            <p class="frame-row-s">{{ voice.auto_would === 'main' ? t('c_personal.sat_voice_auto_main') : t('c_personal.sat_voice_auto_here') }}</p>
            <RadioGroup :model-value="voice.choice" name="sat-voice" :label="t('c_personal.sat_voice_title')" :options="voiceOptions" @update:model-value="setVoice" />
            <p role="status" class="frame-chip frame-chip--info"><Icon name="mic" size="sm" />{{ voice.effective === 'main' ? t('c_personal.sat_voice_now_main') : t('c_personal.sat_voice_now_here') }}</p>
        </FrameCard>
    </NodeFrame>
</template>
