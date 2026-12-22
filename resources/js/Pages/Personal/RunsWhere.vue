<script setup>
/**
 * The "What runs where" page (W-0550). For each feature and each set of data it says: this box
 * runs it, a node you are linked to runs it, or no node runs it. It also shows the person's
 * communities, read from the box or node that keeps them. The page only reads.
 * Lane R5b: redrawn in the cards of the frame; where a part runs is a mark and a word.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
// map-sources lane (W-0610): the map data section.
import MapSourcesSection from '@/Components/MapSources/MapSourcesSection.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ map: Object, is_operator: Boolean });
const { t } = useI18n();
const map = ref(props.map);
const places = ref(null);
const loading = ref(true);
const error = ref('');
const open = ref({});

async function getJson(url) {
    const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error(String(r.status));
    return r.json();
}

async function load() {
    error.value = ''; loading.value = true;
    try {
        // The communities are read first. That read asks a linked node what it offers when this box does not know yet.
        places.value = await getJson('/settings/runs-where/communities');
        map.value = await getJson('/settings/runs-where/data');
    } catch { error.value = t('c_personal.ncp_load_failed'); } finally { loading.value = false; }
}
onMounted(load);

const keyOf = c => `${c.node?.server_id || 'here'}:${c.id}`;

async function showSummary(c) {
    const key = keyOf(c);
    if (open.value[key] && !open.value[key].failed) { open.value = { ...open.value, [key]: null }; return; }
    open.value = { ...open.value, [key]: { busy: true } };
    try {
        const url = `/settings/runs-where/communities/${c.id}${c.node ? `?node=${encodeURIComponent(c.node.server_id)}` : ''}`;
        const j = await getJson(url);
        open.value = { ...open.value, [key]: j.ok ? { summary: j.summary } : { failed: true, reason: j.reason } };
    } catch { open.value = { ...open.value, [key]: { failed: true, reason: 'unreachable' } }; }
}

const firstNode = row => row.nodes?.[0]?.name || '';
// A refused answer and an answer that did not arrive get different words. A refused answer is never shown.
const forged = reason => ['signature', 'wrong_box', 'mismatch', 'stale', 'malformed', 'too_large'].includes(reason);
/* Where a part runs: a mark and a tone, never a colour alone. */
const look = state => (state === 'here' ? ['check', 'ok'] : state === 'linked' ? ['globe', 'info'] : ['minus', 'warn']);
const kitName = kit => t(`c_personal.ncp_kit_${kit}`);

function stateText(row) {
    if (row.state === 'here') return t('c_personal.ncp_state_here');
    if (row.state === 'linked') return t('c_personal.ncp_state_linked', { node: firstNode(row) });
    return t('c_personal.ncp_state_none');
}

function whatToDo(row) {
    if (row.state === 'linked' && row.readable === false) return t('c_personal.ncp_do_not_readable');
    if (row.state !== 'none') return '';
    if (row.why === 'not_built') return t('c_personal.ncp_do_not_built');
    if (row.why === 'kit_off') return t(props.is_operator ? 'c_personal.ncp_do_kit_off_owner' : 'c_personal.ncp_do_kit_off', { kit: kitName(row.kit) });
    return t('c_personal.ncp_do_no_node');
}
</script>

<template>
    <SettingsShell current="runs-where" :title="t('c_personal.ncp_title')">
        <template #intro>{{ t('c_personal.ncp_intro') }}</template>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>

        <FrameCard :title="t('c_personal.ncp_comm_title')" mark="landmark" space="community">
            <p v-if="loading && !places" class="frame-row-s" role="status">{{ t('c_personal.ncp_loading') }}</p>
            <template v-if="places">
                <p v-if="places.source === 'here'">{{ t('c_personal.ncp_comm_here') }}</p>
                <p v-else-if="places.source === 'linked'">{{ t('c_personal.ncp_comm_linked') }}</p>
                <EmptyState v-else icon="landmark" :title="t('c_personal.ncp_comm_none')">
                    <Link href="/settings/sharing?part=links" class="btn btn--secondary">{{ t('c_personal.ncp_comm_none_join') }}</Link>
                    <Link v-if="is_operator && places.why === 'kit_off'" href="/node" class="btn btn--ghost">{{ t('c_personal.ncp_comm_none_host') }}</Link>
                </EmptyState>

                <template v-for="n in places.nodes" :key="n.server_id">
                    <div v-if="!n.ok" class="wz-msg wz-msg--bad" role="status">
                        <Icon name="alert-triangle" size="sm" /><p>{{ forged(n.reason) ? t('c_personal.ncp_node_refused', { node: n.name }) : t('c_personal.ncp_node_silent', { node: n.name }) }}</p>
                    </div>
                </template>

                <p v-if="places.source === 'here' && places.communities.length === 0" class="frame-row-s">{{ t('c_personal.ncp_comm_here_empty') }}</p>
                <p v-if="places.source === 'linked' && places.communities.length === 0 && places.nodes.every(n => n.ok)" class="frame-row-s">{{ t('c_personal.ncp_comm_linked_empty') }}</p>

                <ul v-if="places.communities.length" class="frame-list">
                    <li v-for="c in places.communities" :key="keyOf(c)" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ c.name }}</span>
                            <span class="frame-row-s">{{ c.node ? t('c_personal.ncp_comm_from_node', { node: c.node.name }) : t('c_personal.ncp_comm_from_here') }}</span>
                        </span>
                        <Btn size="sm" variant="secondary" :disabled="open[keyOf(c)]?.busy" :aria-expanded="!!open[keyOf(c)]?.summary" @click="showSummary(c)">
                            {{ open[keyOf(c)]?.summary ? t('c_personal.ncp_summary_hide') : t('c_personal.ncp_summary_show') }}
                        </Btn>
                        <div v-if="open[keyOf(c)]?.failed" role="status" class="bx-detail bx-row-actions">
                            {{ forged(open[keyOf(c)].reason) ? t('c_personal.ncp_summary_refused') : t('c_personal.ncp_summary_failed') }}
                        </div>
                        <div v-if="open[keyOf(c)]?.summary" role="status" class="bx-row-actions">
                            <p v-if="open[keyOf(c)].summary.parent" class="frame-row-s">{{ t('c_personal.ncp_summary_parent', { name: open[keyOf(c)].summary.parent }) }}</p>
                            <p v-if="open[keyOf(c)].summary.population !== null" class="frame-row-s">{{ t('c_personal.ncp_summary_population', { n: lf.number(open[keyOf(c)].summary.population) }) }}</p>
                            <p v-if="open[keyOf(c)].summary.records.length === 0" class="frame-row-s">{{ t('c_personal.ncp_summary_no_records') }}</p>
                            <template v-else>
                                <p>{{ t('c_personal.ncp_summary_records') }}</p>
                                <ul class="bx-marks">
                                    <li v-for="(r, i) in open[keyOf(c)].summary.records" :key="i"><Icon name="file-text" size="sm" />{{ r.title }}<span v-if="r.published_at" class="frame-row-s"> · {{ r.published_at }}</span></li>
                                </ul>
                            </template>
                        </div>
                    </li>
                </ul>
            </template>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.ncp_features_title')" mark="list-checks" space="box">
                <p class="frame-row-s">{{ t('c_personal.ncp_features_note') }}</p>
                <ul class="frame-list">
                    <li v-for="f in map.features" :key="f.id" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t(`c_personal.ncp_feature_${f.id}`) }}</span>
                            <span v-if="whatToDo(f)" class="frame-row-s">{{ whatToDo(f) }}</span>
                        </span>
                        <span class="frame-chip" :class="'frame-chip--' + look(f.state)[1]"><Icon :name="look(f.state)[0]" size="sm" />{{ stateText(f) }}</span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.ncp_stores_title')" mark="folder" space="box">
                <p class="frame-row-s">{{ t('c_personal.ncp_stores_note') }}</p>
                <ul class="frame-list">
                    <li v-for="s in map.stores" :key="s.id" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ s.name }}</span>
                            <span v-if="whatToDo(s)" class="frame-row-s">{{ whatToDo(s) }}</span>
                        </span>
                        <span class="frame-chip" :class="'frame-chip--' + look(s.state)[1]"><Icon :name="look(s.state)[0]" size="sm" />{{ stateText(s) }}</span>
                    </li>
                </ul>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.ncp_nodes_title')" mark="globe" space="box">
            <p v-if="map.this_node?.name" class="frame-row-t">{{ t('c_personal.ncp_this_box', { name: map.this_node.name }) }}</p>
            <EmptyState v-if="map.nodes.length === 0" icon="globe" :title="t('c_personal.ncp_nodes_empty')" />
            <ul v-else class="frame-list">
                <li v-for="n in map.nodes" :key="n.server_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ n.name }}</span>
                        <span class="frame-row-s">{{ n.known ? t('c_personal.ncp_node_offers', { n: n.stores.length }) : t('c_personal.ncp_node_unknown') }}</span>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn variant="secondary" :disabled="loading" @click="load"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.ncp_check_again') }}</Btn>
                <Link href="/settings/sharing?part=links" class="btn btn--ghost">{{ t('c_personal.ncp_nodes_manage') }}</Link>
            </div>
        </FrameCard>

        <!-- map-sources lane (W-0610): where the map data comes from, in order. -->
        <MapSourcesSection />
    </SettingsShell>
</template>
