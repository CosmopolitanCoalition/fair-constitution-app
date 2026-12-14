<script setup>
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import JoinLinks from '@/Components/Node/JoinLinks.vue';
// Lane connect-node (W-0614): connect to another node, with the numbers both owners compare.
import ConnectNode from '@/Components/Node/ConnectNode.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import ResourceOffers from '@/Components/Node/ResourceOffers.vue';
// resource-offers lane (W-0506): offers between linked nodes, the community targets, the own limits and the roles of member nodes.
import ResourceOfferWire from '@/Components/Node/ResourceOfferWire.vue';
import { ref } from 'vue';

defineProps({ sharing: Object, peers: Array, audiences: Array, stores: Array });
const { t } = useI18n();
// This page is about who this node is linked to. What a person shares under a link is the page at /settings/sharing.
// Links, join requests and resource offers are all kept by the node. Nothing on this page is held in the browser.
// The links list is loaded again when a link is ended from the relationship chart.
const linksVersion = ref(0);
</script>

<template>
    <NodeFrame page="node-sharing" :title="t('c_personal.pmg_links_title')">
        <template #intro>{{ t('c_personal.pmg_links_intro') }}</template>
        <p class="app-setting-card" role="note">
            {{ t('c_personal.pmg_links_data_note') }}
            <Link href="/settings/sharing">{{ t('c_personal.pmg_links_data_link') }}</Link>
        </p>

        <section class="app-setting-card" aria-labelledby="sh-paths">
            <h2 id="sh-paths">{{ t('c_personal.pmg_links_paths') }}</h2>
            <ol>
                <li v-for="p in sharing.paths" :key="p.id"><strong>{{ p.label }}</strong> <span class="muted">{{ p.note }}</span></li>
            </ol>
            <p class="muted">{{ t('c_personal.pmg_links_paths_note') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="sh-links">
            <h2 id="sh-links">{{ t('c_personal.pmg_links_peers') }}</h2>
            <p v-if="!peers.length" class="muted">{{ t('c_personal.pmg_links_no_peers') }}</p>
            <ul v-if="peers.length">
                <li v-for="p in peers" :key="p.id">{{ p.name }} <StatusBadge tone="info">{{ p.status }}</StatusBadge></li>
            </ul>
        </section>

        <!-- Lane connect-node (W-0614): a new node link also reloads the join requests, which list the known nodes. -->
        <ConnectNode @connected="linksVersion++" />

        <JoinLinks :key="linksVersion" />

        <!-- What this node offers, what it uses from others, the community shares and the relationship chart. -->
        <ResourceOffers @links-changed="linksVersion++" />

        <!-- resource-offers lane (W-0506): offers sent to and taken from linked nodes, and the resource settings. -->
        <ResourceOfferWire />
    </NodeFrame>
</template>
