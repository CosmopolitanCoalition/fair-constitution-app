<script setup>
/**
 * The "What runs where" page (W-0550). For each feature and each set of data it says: this box
 * runs it, a node you are linked to runs it, or no node runs it. It also shows the person's
 * communities, read from the box or node that keeps them. The page only reads.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
// map-sources lane (W-0610): the map data section.
import MapSourcesSection from '@/Components/MapSources/MapSourcesSection.vue';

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
const pill = state => (state === 'here' ? 'settings-pill settings-pill--ok' : state === 'linked' ? 'settings-pill' : 'settings-pill settings-pill--warn');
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
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="ncp-communities">
            <h3 id="ncp-communities">{{ t('c_personal.ncp_comm_title') }}</h3>
            <p v-if="loading && !places" class="muted" role="status">{{ t('c_personal.ncp_loading') }}</p>
            <template v-if="places">
                <p v-if="places.source === 'here'">{{ t('c_personal.ncp_comm_here') }}</p>
                <p v-else-if="places.source === 'linked'">{{ t('c_personal.ncp_comm_linked') }}</p>
                <template v-else>
                    <p>{{ t('c_personal.ncp_comm_none') }}</p>
                    <p><Link href="/node/sharing">{{ t('c_personal.ncp_comm_none_join') }}</Link></p>
                    <p v-if="is_operator && places.why === 'kit_off'"><Link href="/node">{{ t('c_personal.ncp_comm_none_host') }}</Link></p>
                </template>

                <template v-for="n in places.nodes" :key="n.server_id">
                    <p v-if="!n.ok" class="settings-notice settings-notice--error" role="status">
                        {{ forged(n.reason) ? t('c_personal.ncp_node_refused', { node: n.name }) : t('c_personal.ncp_node_silent', { node: n.name }) }}
                    </p>
                </template>

                <p v-if="places.source === 'here' && places.communities.length === 0" class="muted">{{ t('c_personal.ncp_comm_here_empty') }}</p>
                <p v-if="places.source === 'linked' && places.communities.length === 0 && places.nodes.every(n => n.ok)" class="muted">{{ t('c_personal.ncp_comm_linked_empty') }}</p>

                <ul class="settings-list">
                    <li v-for="c in places.communities" :key="keyOf(c)">
                        <div class="cluster" style="justify-content: space-between">
                            <span>
                                <strong>{{ c.name }}</strong>
                                <br>
                                <small class="muted">{{ c.node ? t('c_personal.ncp_comm_from_node', { node: c.node.name }) : t('c_personal.ncp_comm_from_here') }}</small>
                            </span>
                            <Btn variant="secondary" :disabled="open[keyOf(c)]?.busy" :aria-expanded="!!open[keyOf(c)]?.summary" @click="showSummary(c)">
                                {{ open[keyOf(c)]?.summary ? t('c_personal.ncp_summary_hide') : t('c_personal.ncp_summary_show') }}
                            </Btn>
                        </div>
                        <div v-if="open[keyOf(c)]?.failed" role="status" class="muted">
                            {{ forged(open[keyOf(c)].reason) ? t('c_personal.ncp_summary_refused') : t('c_personal.ncp_summary_failed') }}
                        </div>
                        <div v-if="open[keyOf(c)]?.summary" role="status">
                            <p v-if="open[keyOf(c)].summary.parent" class="muted">{{ t('c_personal.ncp_summary_parent', { name: open[keyOf(c)].summary.parent }) }}</p>
                            <p v-if="open[keyOf(c)].summary.population !== null" class="muted">{{ t('c_personal.ncp_summary_population', { n: open[keyOf(c)].summary.population.toLocaleString() }) }}</p>
                            <p v-if="open[keyOf(c)].summary.records.length === 0" class="muted">{{ t('c_personal.ncp_summary_no_records') }}</p>
                            <template v-else>
                                <p>{{ t('c_personal.ncp_summary_records') }}</p>
                                <ul>
                                    <li v-for="(r, i) in open[keyOf(c)].summary.records" :key="i">{{ r.title }}<small v-if="r.published_at" class="muted"> · {{ r.published_at }}</small></li>
                                </ul>
                            </template>
                        </div>
                    </li>
                </ul>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="ncp-features">
            <h3 id="ncp-features">{{ t('c_personal.ncp_features_title') }}</h3>
            <p class="muted">{{ t('c_personal.ncp_features_note') }}</p>
            <ul class="settings-list">
                <li v-for="f in map.features" :key="f.id">
                    <strong>{{ t(`c_personal.ncp_feature_${f.id}`) }}</strong>
                    <span :class="pill(f.state)">{{ stateText(f) }}</span>
                    <template v-if="whatToDo(f)"><br><small class="muted">{{ whatToDo(f) }}</small></template>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="ncp-stores">
            <h3 id="ncp-stores">{{ t('c_personal.ncp_stores_title') }}</h3>
            <p class="muted">{{ t('c_personal.ncp_stores_note') }}</p>
            <ul class="settings-list">
                <li v-for="s in map.stores" :key="s.id">
                    <strong>{{ s.name }}</strong>
                    <span :class="pill(s.state)">{{ stateText(s) }}</span>
                    <template v-if="whatToDo(s)"><br><small class="muted">{{ whatToDo(s) }}</small></template>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="ncp-nodes">
            <h3 id="ncp-nodes">{{ t('c_personal.ncp_nodes_title') }}</h3>
            <p v-if="map.this_node?.name">{{ t('c_personal.ncp_this_box', { name: map.this_node.name }) }}</p>
            <p v-if="map.nodes.length === 0" class="muted">{{ t('c_personal.ncp_nodes_empty') }}</p>
            <ul class="settings-list">
                <li v-for="n in map.nodes" :key="n.server_id">
                    <strong>{{ n.name }}</strong>
                    <br>
                    <small v-if="n.known" class="muted">{{ t('c_personal.ncp_node_offers', { n: n.stores.length }) }}</small>
                    <small v-else class="muted">{{ t('c_personal.ncp_node_unknown') }}</small>
                </li>
            </ul>
            <p><Link href="/node/sharing">{{ t('c_personal.ncp_nodes_manage') }}</Link></p>
            <Btn variant="secondary" :disabled="loading" @click="load">{{ t('c_personal.ncp_check_again') }}</Btn>
        </section>

        <!-- map-sources lane (W-0610): where the map data comes from, in order. -->
        <MapSourcesSection />
    </SettingsShell>
</template>
