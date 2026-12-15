<script setup>
/**
 * The mesh health page. It lists each node this node knows: its state, when it last answered,
 * when it last sent a message here, and its last error. Under each node it shows the deliveries
 * that wait for it, by kind and age. The node operator presses Retry for one node or for all.
 * Everyone else reads the page.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3'; // lane satellite-node
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Btn from '@/Components/Ui/Btn.vue';
import NodeBlockPanel from '@/Components/Mesh/NodeBlockPanel.vue'; // lane node-block-receipts
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

// Lane satellite-node: own_nodes is this node and your own boxes, each with its kind.
const props = defineProps({ mesh: Object, own_nodes: { type: Array, default: () => [] } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.mesh);
const busy = ref(false), error = ref(''), notice = ref('');
let timer = null;

const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : t('c_personal.mhl_never'));
const tone = h => ({ good: 'success', trouble: 'danger' }[h] || 'neutral');

async function retry(node) {
    busy.value = true; error.value = ''; notice.value = '';
    const path = node ? `/settings/mesh-health/${node.id || node.server_id}/retry` : '/settings/mesh-health/retry';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        notice.value = t('c_personal.mhl_retry_done', { n: j.delivered ?? 0 });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function refresh() {
    try {
        const r = await fetch('/settings/mesh-health/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = await r.json();
    } catch { /* The next refresh tries again. */ }
}

onMounted(() => { timer = setInterval(refresh, 30000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <SettingsShell current="mesh-health" :title="t('c_personal.mhl_title')">
        <template #intro>{{ t('c_personal.mhl_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.mhl_not_ready') }}</p>
        <p v-else-if="!state.enabled" role="status" class="settings-notice">{{ t('c_personal.mhl_links_off') }}</p>

        <section class="app-setting-card" aria-labelledby="mhl-all">
            <h3 id="mhl-all">{{ t('c_personal.mhl_all_title') }}</h3>
            <p>{{ t('c_personal.mhl_waiting_total', { n: state.waiting_total }) }}</p>
            <template v-if="state.operator">
                <p class="muted">{{ t('c_personal.mhl_retry_note') }}</p>
                <Btn variant="primary" :disabled="busy" @click="retry(null)">{{ t('c_personal.mhl_retry_all') }}</Btn>
            </template>
            <p v-else class="muted">{{ t('c_personal.mhl_operator_only') }}</p>
        </section>

        <!-- Lane satellite-node (travel-box-shape): your own nodes, full or satellite. -->
        <section v-if="own_nodes.length" class="app-setting-card" aria-labelledby="sat-own-nodes">
            <h3 id="sat-own-nodes">{{ t('c_personal.sat_nodes_title') }}</h3>
            <ul>
                <li v-for="o in own_nodes" :key="o.link_id || 'here'">
                    <strong>{{ o.name }}</strong>
                    <StatusBadge :tone="o.kind === 'satellite' ? 'info' : 'success'">{{ o.kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</StatusBadge>
                    <span v-if="o.here" class="muted"> {{ t('c_personal.sat_this_box') }}</span>
                    <span v-if="!o.active" class="muted"> {{ t('c_personal.sat_link_ended') }}</span>
                </li>
            </ul>
            <p><Link href="/node/kind">{{ t('c_personal.sat_open_kind') }}</Link></p>
        </section>

        <p v-if="state.ready && state.nodes.length === 0" class="muted">{{ t('c_personal.mhl_no_nodes') }}</p>

        <section v-for="n in state.nodes" :key="n.server_id" class="app-setting-card" :aria-labelledby="`mhl-${n.server_id}`">
            <h3 :id="`mhl-${n.server_id}`">{{ n.name }}</h3>
            <p class="cluster">
                <StatusBadge :tone="tone(n.health)">{{ t(`c_personal.mhl_health_${n.health}`) }}</StatusBadge>
                <span class="settings-pill">{{ t(`c_personal.mhl_state_${n.state}`) }}</span>
                <span v-if="n.address" class="muted mhl-address">{{ n.address }}</span>
            </p>
            <dl class="mhl">
                <dt>{{ t('c_personal.mhl_last_answer') }}</dt>
                <dd>{{ when(n.last_answer_at) }}</dd>
                <dt>{{ t('c_personal.mhl_last_received') }}</dt>
                <dd>{{ when(n.last_received_at) }}</dd>
                <dt>{{ t('c_personal.mhl_last_error') }}</dt>
                <dd>
                    <template v-if="n.last_error">{{ n.last_error }} <span class="muted">({{ when(n.last_error_at) }})</span></template>
                    <template v-else>{{ t('c_personal.mhl_no_error') }}</template>
                </dd>
            </dl>
            <h4>{{ t('c_personal.mhl_waiting_title') }}</h4>
            <p v-if="n.waiting_count === 0" class="muted">{{ t('c_personal.mhl_nothing_waits') }}</p>
            <ul v-else class="mhl-list">
                <li v-for="w in n.waiting" :key="w.kind">
                    {{ t(`c_personal.mhl_kind_${w.kind}`) }}: <strong>{{ w.count }}</strong>
                    <span class="muted"> · {{ t('c_personal.mhl_waiting_since', { at: when(w.oldest) }) }}</span>
                </li>
            </ul>
            <Btn v-if="n.can_retry" variant="secondary" :disabled="busy" @click="retry(n)">{{ t('c_personal.mhl_retry_one') }}</Btn>
            <!-- Lane node-block-receipts (W-0691): the block of this node, and Block or Unblock for the operator. -->
            <NodeBlockPanel :node="n" @changed="j => (state = j)" />
        </section>

        <!-- Lane sec-hostile-node (W-0658): the messages from other nodes that this node refused. -->
        <section v-if="state.ready" class="app-setting-card" aria-labelledby="shn-refused">
            <h3 id="shn-refused">{{ t('c_personal.shn_title') }}</h3>
            <p class="muted">{{ t('c_personal.shn_intro') }}</p>
            <p v-if="!(state.refusals || []).length" class="muted">{{ t('c_personal.shn_none') }}</p>
            <ul v-else class="mhl-list">
                <li v-for="(r, i) in state.refusals" :key="`${r.server_id}-${r.reason}-${r.last_at}-${i}`">
                    <strong>{{ r.name || t('c_personal.shn_unknown_node') }}</strong>:
                    {{ t(`c_personal.shn_reason_${r.reason}`) }}
                    <span class="muted"> · {{ when(r.last_at) }}</span>
                    <span v-if="r.count > 1" class="muted"> · {{ t('c_personal.shn_times', { n: r.count }) }}</span>
                </li>
            </ul>
        </section>

        <!-- Lane authority-handover (W-0690): the places this node handed to other nodes or took from them. -->
        <section v-if="state.ready" class="app-setting-card" aria-labelledby="ahv-places">
            <h3 id="ahv-places">{{ t('c_personal.ahv_mesh_title') }}</h3>
            <p class="muted">{{ t('c_personal.ahv_mesh_intro') }}</p>
            <p v-if="!(state.places_held || []).length" class="muted">{{ t('c_personal.ahv_mesh_none') }}</p>
            <ul v-else class="mhl-list">
                <li v-for="p in state.places_held" :key="p.id">
                    <a v-if="p.slug" :href="`/jurisdictions/${p.slug}/handover`"><strong>{{ p.place_name }}</strong></a>
                    <strong v-else>{{ p.place_name }}</strong>:
                    {{ t(`c_personal.ahv_state_${p.side}_${p.status}`) }}
                    <span v-if="p.holder" class="muted"> · {{ p.holder.here ? t('c_personal.ahv_holder_here', { node: p.holder.name }) : t('c_personal.ahv_holder_there', { node: p.holder.name }) }}</span>
                    <span v-if="p.waiting" class="muted"> · {{ t('c_personal.ahv_waiting') }}</span>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>

<style scoped>
.mhl { display: grid; grid-template-columns: minmax(10rem, max-content) 1fr; gap: 0.25rem 1rem; margin: 0 0 0.75rem; }
.mhl dt { font-weight: 600; } .mhl dd { margin: 0; overflow-wrap: anywhere; }
.mhl-address { overflow-wrap: anywhere; }
.mhl-list { margin: 0 0 0.75rem; padding-inline-start: 1.25rem; }
@media (max-width: 30rem) { .mhl { grid-template-columns: 1fr; } }
</style>
