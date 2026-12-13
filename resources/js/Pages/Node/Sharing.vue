<script setup>
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import NodeNav from '@/Components/Node/NodeNav.vue';
import PreviewBanner from '@/Components/Node/PreviewBanner.vue';
import JoinLinks from '@/Components/Node/JoinLinks.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { useNodeChoices } from '@/lib/nodeChoices.js';

const props = defineProps({ sharing: Object, peers: Array, audiences: Array, stores: Array });
const { t } = useI18n();
// Links and join requests are kept by the node (JoinLinks). Only the resource offers are choices.
const state = useNodeChoices('sharing', {
    resources: Object.fromEntries(props.sharing.resources.map(r => [r.id, { on: false, amount: 0, audience: 'community' }])),
});
</script>

<template>
    <PageScaffold :title="t('c_node.sharing.title', 'Sharing and peers')">
        <template #intro>{{ t('c_node.sharing.intro', 'Households and organizations link to each other directly. Data stays local and takes the shortest path. A link is a signed grant that either side can end.') }}</template>
        <NodeNav current="sharing" />
        <PreviewBanner />

        <section class="app-setting-card" aria-labelledby="sh-paths">
            <h2 id="sh-paths">{{ t('c_node.sharing.paths', 'The path a message takes') }}</h2>
            <ol>
                <li v-for="p in sharing.paths" :key="p.id"><strong>{{ p.label }}</strong> <span class="muted">{{ p.note }}</span></li>
            </ol>
            <p class="muted">{{ t('c_node.sharing.paths_note', 'The client tries each step in order and shows which one it used.') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="sh-links">
            <h2 id="sh-links">{{ t('c_node.sharing.links', 'Peer circles') }}</h2>
            <p v-if="!peers.length" class="muted">{{ t('c_node.sharing.no_peers', 'No federation peers are known to this box yet.') }}</p>
            <ul v-if="peers.length">
                <li v-for="p in peers" :key="p.id">{{ p.name }} <StatusBadge tone="info">{{ p.status }}</StatusBadge></li>
            </ul>
        </section>

        <JoinLinks />

        <section class="app-setting-card" aria-labelledby="sh-res">
            <h2 id="sh-res">{{ t('c_node.sharing.resources', 'Resources you lend') }}</h2>
            <p>{{ t('c_node.sharing.resources_body', 'Nothing is offered by default. Each offer names who may use it.') }}</p>
            <div v-for="r in sharing.resources" :key="r.id" class="grid">
                <label><input type="checkbox" v-model="state.resources[r.id].on"> <strong>{{ r.label }}</strong> <span class="muted">{{ r.note }}</span></label>
                <label>{{ r.unit }} <input type="number" min="0" v-model.number="state.resources[r.id].amount" :disabled="!state.resources[r.id].on"></label>
                <label>{{ t('c_node.sharing.for', 'For') }}
                    <select v-model="state.resources[r.id].audience" :disabled="!state.resources[r.id].on">
                        <option v-for="a in audiences" :key="a.id" :value="a.id">{{ a.label }}</option>
                    </select>
                </label>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="sh-chart">
            <h2 id="sh-chart">{{ t('c_node.sharing.chart', 'Who holds what') }}</h2>
            <table>
                <thead><tr><th>{{ t('c_node.sharing.store', 'Store') }}</th><th>{{ t('c_node.sharing.owner', 'Owner') }}</th></tr></thead>
                <tbody><tr v-for="s in stores" :key="s.id"><td>{{ s.name }}</td><td>{{ s.owner }}</td></tr></tbody>
            </table>
            <p class="muted">{{ t('c_node.sharing.chart_note', 'The explainable relationship chart, showing which box holds each copy and why, comes with the replication work.') }}</p>
        </section>
    </PageScaffold>
</template>
