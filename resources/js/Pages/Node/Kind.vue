<script setup>
/**
 * Lane satellite-node (W-0722, W-0723, W-0726). The kind of this node.
 *
 * A full node runs every part it is set to run. A satellite node is a light node of its own: it
 * runs your own tools and gets the rest from your main node. The page shows the kind and what
 * it means, your nodes with their kinds, the step that joins this box to your main node as your
 * own box, the catch-up with the main node, and where this box turns speech into text.
 * Anyone signed in reads the page. The node owner changes the kind and the voice setting.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ state: Object });
const { t } = useI18n();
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
const kindOptions = computed(() => [
    { value: 'full', label: t('c_personal.sat_kind_full'), disabled: !state.value.can_change || busy.value },
    { value: 'satellite', label: t('c_personal.sat_kind_satellite'), disabled: !state.value.can_change || busy.value },
]);
async function setKind(value) {
    if (value === kind.value) return;
    if (await call('/node/kind', { kind: value })) notice.value = t('c_personal.sat_kind_saved');
}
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
const when = (v) => (v ? new Date(v).toLocaleString() : t('c_personal.sat_never'));
const waitingText = (n, limit) => (n > limit ? t('c_personal.sat_waiting_more', { n: limit }) : String(n));
const storeName = (s) => (s === 'calendar' ? t('c_personal.sat_store_calendar') : t('c_personal.sat_store_tasks'));
</script>

<template>
    <NodeFrame page="node-kind" :title="t('c_personal.sat_title')">
        <template #intro>{{ t('c_personal.sat_intro') }}</template>
        <p v-if="error" class="warn" role="alert">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>

        <section class="app-setting-card" aria-labelledby="sat-kind">
            <h2 id="sat-kind">{{ t('c_personal.sat_kind_title') }}</h2>
            <p>
                <StatusBadge :tone="kind === 'satellite' ? 'info' : 'success'">{{ kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</StatusBadge>
            </p>
            <p>{{ kind === 'satellite' ? t('c_personal.sat_kind_satellite_note') : t('c_personal.sat_kind_full_note') }}</p>
            <p v-if="!state.node?.available" class="warn">{{ t('c_personal.sat_not_ready') }}</p>
            <p v-if="!state.can_change" class="muted">{{ t('c_personal.sat_only_owner') }}</p>
            <RadioGroup :model-value="kind" name="node-kind" :label="t('c_personal.sat_kind_title')" :options="kindOptions" @update:model-value="setKind" />
        </section>

        <section class="app-setting-card" aria-labelledby="sat-what">
            <h2 id="sat-what">{{ t('c_personal.sat_what_title') }}</h2>
            <h3>{{ t('c_personal.sat_runs_title') }}</h3>
            <ul><li v-for="k in state.node?.runs || []" :key="'r' + k">{{ t('c_personal.sat_run_' + k) }}</li></ul>
            <h3>{{ t('c_personal.sat_from_title') }}</h3>
            <ul><li v-for="k in state.node?.from_main || []" :key="'f' + k">{{ t('c_personal.sat_from_' + k) }}</li></ul>
            <h3>{{ t('c_personal.sat_off_title') }}</h3>
            <ul><li v-for="k in state.node?.off || []" :key="'o' + k">{{ t('c_personal.sat_off_' + k) }}</li></ul>
            <p><Link href="/node/community-dormant">{{ t('c_personal.sat_open_dormant') }}</Link></p>
        </section>

        <section class="app-setting-card" aria-labelledby="sat-nodes">
            <h2 id="sat-nodes">{{ t('c_personal.sat_nodes_title') }}</h2>
            <ul>
                <li v-for="n in state.nodes || []" :key="n.link_id || 'here'">
                    <strong>{{ n.name }}</strong>
                    <StatusBadge :tone="n.kind === 'satellite' ? 'info' : 'success'">{{ n.kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</StatusBadge>
                    <span v-if="n.here" class="muted"> {{ t('c_personal.sat_this_box') }}</span>
                    <span v-if="n.household" class="muted"> {{ t('c_personal.sat_household', { name: n.household }) }}</span>
                    <span v-if="!n.active" class="muted"> {{ t('c_personal.sat_link_ended') }}</span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="sat-join">
            <h2 id="sat-join">{{ t('c_personal.sat_join_title') }}</h2>
            <template v-if="state.main">
                <p role="status">{{ t('c_personal.sat_joined', { name: state.main.name }) }}</p>
                <p v-if="state.main.household" class="muted">{{ t('c_personal.sat_household', { name: state.main.household }) }}</p>
            </template>
            <template v-else>
                <p>{{ t('c_personal.sat_join_intro') }}</p>
                <ol>
                    <li>{{ t('c_personal.sat_join_step1', { email: state.email }) }}</li>
                    <li>{{ t('c_personal.sat_join_step2') }} <Link href="/node/connect">{{ t('c_personal.sat_open_connect') }}</Link></li>
                    <li>{{ t('c_personal.sat_join_step3') }}</li>
                    <li>{{ t('c_personal.sat_join_step4') }}</li>
                </ol>
                <p v-if="state.pending" role="status">{{ t('c_personal.sat_join_waiting', { name: state.pending.node }) }}</p>
                <template v-else>
                    <p v-if="!(state.choices || []).length" class="muted">{{ t('c_personal.sat_join_no_nodes') }}</p>
                    <Field v-else :label="t('c_personal.sat_join_main')">
                        <template #control="{ id }">
                            <select :id="id" v-model="mainPeer" class="select">
                                <option value="">{{ t('c_personal.sat_join_pick') }}</option>
                                <option v-for="c in state.choices" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </template>
                    </Field>
                    <Btn variant="primary" :disabled="busy || !(state.choices || []).length" @click="join">{{ t('c_personal.sat_join_ask') }}</Btn>
                </template>
            </template>
        </section>

        <section v-if="state.catch_up" class="app-setting-card" aria-labelledby="sat-sync">
            <h2 id="sat-sync">{{ t('c_personal.sat_sync_title') }}</h2>
            <p>{{ t('c_personal.sat_sync_intro') }}</p>
            <dl>
                <dt>{{ t('c_personal.sat_sync_last_ok') }}</dt><dd>{{ when(state.catch_up.last_ok_at) }}</dd>
                <dt>{{ t('c_personal.sat_sync_next') }}</dt><dd>{{ when(state.catch_up.next_try_at) }}</dd>
                <dt v-if="state.catch_up.last_result">{{ t('c_personal.sat_sync_last_result') }}</dt><dd v-if="state.catch_up.last_result">{{ state.catch_up.last_result }}</dd>
            </dl>
            <p v-if="state.catch_up.fail_count > 0" class="muted">{{ t('c_personal.sat_sync_away', { n: state.catch_up.fail_count }) }}</p>
            <h3>{{ t('c_personal.sat_waiting_title') }}</h3>
            <ul>
                <li v-for="(n, s) in state.catch_up.waiting" :key="s">{{ storeName(s) }}: {{ waitingText(n, state.catch_up.waiting_limit) }}</li>
            </ul>
            <Btn :disabled="busy" @click="syncNow">{{ t('c_personal.sat_sync_now') }}</Btn>
            <p><Link href="/settings/own-sync">{{ t('c_personal.sat_open_own_sync') }}</Link></p>
        </section>

        <section class="app-setting-card" aria-labelledby="sat-voice">
            <h2 id="sat-voice">{{ t('c_personal.sat_voice_title') }}</h2>
            <p>{{ t('c_personal.sat_voice_intro') }}</p>
            <p class="muted">{{ t('c_personal.sat_voice_host', { mb: voice.host?.memory_mb ?? '-', cores: voice.host?.cores ?? '-' }) }}</p>
            <p class="muted">{{ voice.auto_would === 'main' ? t('c_personal.sat_voice_auto_main') : t('c_personal.sat_voice_auto_here') }}</p>
            <RadioGroup :model-value="voice.choice" name="sat-voice" :label="t('c_personal.sat_voice_title')" :options="voiceOptions" @update:model-value="setVoice" />
            <p role="status">{{ voice.effective === 'main' ? t('c_personal.sat_voice_now_main') : t('c_personal.sat_voice_now_here') }}</p>
        </section>
    </NodeFrame>
</template>
