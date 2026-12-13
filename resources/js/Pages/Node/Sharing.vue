<script setup>
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import NodeNav from '@/Components/Node/NodeNav.vue';
import PreviewBanner from '@/Components/Node/PreviewBanner.vue';
import JoinLinks from '@/Components/Node/JoinLinks.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import ResourceOffers from '@/Components/Node/ResourceOffers.vue';
import { ref } from 'vue';

defineProps({ sharing: Object, peers: Array, audiences: Array, stores: Array });
const { t } = useI18n();
// Links, join requests and resource offers are all kept by the node. Nothing on this page is held in the browser.
// The links list is loaded again when a link is ended from the relationship chart.
const linksVersion = ref(0);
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

        <JoinLinks :key="linksVersion" />

        <!-- What this node offers, what it uses from others, the community shares and the relationship chart. -->
        <ResourceOffers @links-changed="linksVersion++" />
    </PageScaffold>
</template>
