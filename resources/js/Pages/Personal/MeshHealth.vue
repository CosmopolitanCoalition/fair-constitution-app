<script setup>
/**
 * The one mesh status page (W-1116): the list of what needs attention, the map of the linked boxes and
 * each box with one word for how it stands. It lists each node this node knows: its state, when it last answered,
 * when it last sent a message here, and its last error. Under each node it shows the deliveries
 * that wait for it, by kind and age. The node operator presses Retry for one node or for all.
 * Everyone else reads the page.
 * Lane R5b: redrawn in the cards of the frame; the state of a node is a mark and a word.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3'; // lane satellite-node
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import NodeBlockPanel from '@/Components/Mesh/NodeBlockPanel.vue'; // lane node-block-receipts
import AttentionList from '@/Components/Mesh/AttentionList.vue'; // work row W-1116
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import StatusChip from '@/Components/Mesh/StatusChip.vue';
import NodesMap from '@/Components/Map/NodesMap.vue';
import MeshRulingsPanel from '@/Components/Mesh/MeshRulingsPanel.vue'; // work rows W-0996 and W-0998
import { csrfFetch } from '@/lib/csrf';
import { distanceShown, isImperial } from '@/lib/units.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

// Lane satellite-node: own_nodes is this node and your own boxes, each with its kind.
const props = defineProps({ mesh: Object, own_nodes: { type: Array, default: () => [] } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.mesh);
const busy = ref(false), error = ref(''), notice = ref('');
let timer = null;

const when = iso => (iso ? localeFmt.dateTime(new Date(iso)) : t('c_personal.mhl_never'));
/* Where the box shows itself on the map, in words. */
const place = m => (m?.place ? t('c_personal.mpl_area', { place: m.place.name }) : m?.square ? (isImperial() ? t('c_personal.mpl_square_mi', { n: distanceShown(m.square.km) }) : t('c_personal.mpl_square', { km: m.square.km })) : t('c_personal.mst_shows_none'));

async function check() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/mesh-health/check', { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        notice.value = t('c_personal.mst_checked', { asked: j.checked?.asked ?? 0, answer: j.checked?.answer ?? 0 });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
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
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="!state.ready" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.mhl_not_ready') }}</p></div>
        <div v-else-if="!state.enabled" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.mhl_links_off') }}</p></div>

        <!-- Work row W-1116: what needs attention, in one list, and the linked boxes on a map. -->
        <template v-if="state.ready">
            <FrameCard :title="t('c_personal.mst_attention_title')" mark="bell" space="box">
                <AttentionList :attention="state.attention" on-page />
                <div v-if="state.can_check" class="frame-card-foot"><Btn variant="primary" :disabled="busy" @click="check"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.mst_check') }}</Btn></div>
            </FrameCard>
            <FlowLaunchCards surface="settings.mesh-health" />
            <FrameCard v-if="state.nodes.length" :title="t('c_personal.mst_map_title')" mark="map-pin" space="box" more="/settings/map" :more-label="t('c_personal.mst_map_mine')">
                <NodesMap :state="state" />
            </FrameCard>
        </template>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.mhl_all_title')" mark="globe" space="box">
                <p class="frame-row-t">{{ t('c_personal.mhl_waiting_total', { n: state.waiting_total }) }}</p>
                <template v-if="state.operator">
                    <p class="frame-row-s">{{ t('c_personal.mhl_retry_note') }}</p>
                    <div class="frame-card-foot"><Btn variant="primary" :disabled="busy" @click="retry(null)"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.mhl_retry_all') }}</Btn></div>
                </template>
                <p v-else class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.mhl_operator_only') }}</p>
            </FrameCard>

            <!-- Lane satellite-node (travel-box-shape): your own nodes, full or satellite. -->
            <FrameCard v-if="own_nodes.length" :title="t('c_personal.sat_nodes_title')" mark="box" space="box" more="/node/kind" :more-label="t('c_personal.sat_open_kind')">
                <ul class="frame-list">
                    <li v-for="o in own_nodes" :key="o.link_id || 'here'" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ o.name }}</span>
                            <span v-if="o.here" class="frame-row-s">{{ t('c_personal.sat_this_box') }}</span>
                            <span v-if="!o.active" class="frame-row-s">{{ t('c_personal.sat_link_ended') }}</span>
                        </span>
                        <span class="frame-chip frame-chip--info"><Icon :name="o.kind === 'satellite' ? 'radio' : 'box'" size="sm" />{{ o.kind === 'satellite' ? t('c_personal.sat_kind_satellite') : t('c_personal.sat_kind_full') }}</span>
                    </li>
                </ul>
            </FrameCard>
        </div>

        <EmptyState v-if="state.ready && state.nodes.length === 0" icon="globe" :title="t('c_personal.mhl_no_nodes')" />

        <FrameCard v-for="n in state.nodes" :id="'box-' + n.server_id" :key="n.server_id" :title="n.name" mark="globe" space="box">
            <p class="bx-chips">
                <StatusChip :status="n.status" />
                <span class="frame-chip frame-chip--muted"><Icon name="arrow-right" size="sm" />{{ t(`c_personal.mhl_state_${n.state}`) }}</span>
            </p>
            <p v-if="n.address" class="frame-row-s">{{ n.address }}</p>
            <p class="frame-row-s" dir="auto"><Icon name="map-pin" size="sm" /> {{ place(n.map) }}</p>
            <dl class="wz-facts bx-facts">
                <dt>{{ t('c_personal.mhl_last_answer') }}</dt>
                <dd>{{ when(n.last_answer_at) }}</dd>
                <template v-if="n.checked_at">
                    <dt>{{ t('c_personal.mst_last_check') }}</dt>
                    <dd>{{ when(n.checked_at) }}</dd>
                </template>
                <dt>{{ t('c_personal.mhl_last_received') }}</dt>
                <dd>{{ when(n.last_received_at) }}</dd>
                <dt>{{ t('c_personal.mhl_last_error') }}</dt>
                <dd>
                    <template v-if="n.last_error"><span class="bx-detail">{{ n.last_error }}</span> <span class="frame-row-s">({{ when(n.last_error_at) }})</span></template>
                    <template v-else>{{ t('c_personal.mhl_no_error') }}</template>
                </dd>
            </dl>
            <h3 class="bx-h3">{{ t('c_personal.mhl_waiting_title') }}</h3>
            <p v-if="n.waiting_count === 0" class="frame-row-s">{{ t('c_personal.mhl_nothing_waits') }}</p>
            <ul v-else class="frame-list">
                <li v-for="w in n.waiting" :key="w.kind" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.mhl_kind_${w.kind}`) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.mhl_waiting_since', { at: when(w.oldest) }) }}</span>
                    </span>
                    <strong>{{ w.count }}</strong>
                </li>
            </ul>
            <div v-if="n.can_retry" class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="retry(n)">{{ t('c_personal.mhl_retry_one') }}</Btn></div>
            <!-- Lane node-block-receipts (W-0691): the block of this node, and Block or Unblock for the operator. -->
            <NodeBlockPanel :node="n" @changed="j => (state = j)" />
        </FrameCard>

        <!-- Work rows W-0996 and W-0998: the copy of the community records, the wait for a box that does not answer, and the resync. -->
        <MeshRulingsPanel v-if="state.ready && state.copy" id="copies" :state="state" @changed="j => (state = j)" />

        <div v-if="state.ready" class="frame-grid">
            <!-- Lane sec-hostile-node (W-0658): the messages from other nodes that this node refused. -->
            <FrameCard id="refused" :title="t('c_personal.shn_title')" mark="shield" space="box">
                <p class="frame-row-s">{{ t('c_personal.shn_intro') }}</p>
                <EmptyState v-if="!(state.refusals || []).length" icon="shield" :title="t('c_personal.shn_none')" />
                <ul v-else class="frame-list">
                    <li v-for="(r, i) in state.refusals" :key="`${r.server_id}-${r.reason}-${r.last_at}-${i}`" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.name || t('c_personal.shn_unknown_node') }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.shn_reason_${r.reason}`) }} · {{ when(r.last_at) }}<template v-if="r.count > 1"> · {{ t('c_personal.shn_times', { n: r.count }) }}</template></span>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <!-- Lane authority-handover (W-0690): the places this node handed to other nodes or took from them. -->
            <FrameCard :title="t('c_personal.ahv_mesh_title')" mark="map-pin" space="community">
                <p class="frame-row-s">{{ t('c_personal.ahv_mesh_intro') }}</p>
                <EmptyState v-if="!(state.places_held || []).length" icon="map-pin" :title="t('c_personal.ahv_mesh_none')" />
                <ul v-else class="frame-list">
                    <li v-for="p in state.places_held" :key="p.id" class="frame-row">
                        <span class="frame-row-main">
                            <a v-if="p.slug" :href="`/jurisdictions/${p.slug}/handover`" class="frame-row-t">{{ p.place_name }}</a>
                            <span v-else class="frame-row-t">{{ p.place_name }}</span>
                            <span class="frame-row-s">{{ t(`c_personal.ahv_state_${p.side}_${p.status}`) }}<template v-if="p.holder"> · {{ p.holder.here ? t('c_personal.ahv_holder_here', { node: p.holder.name }) : t('c_personal.ahv_holder_there', { node: p.holder.name }) }}</template><template v-if="p.waiting"> · {{ t('c_personal.ahv_waiting') }}</template></span>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </SettingsShell>
</template>
