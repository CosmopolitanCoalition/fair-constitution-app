<script setup>
/**
 * Links and peers of this box (lane R5b redraw). Who this node is linked to, the path a message
 * takes, the other nodes it knows with their state in words, then connect, join requests and the
 * resource offers. What a person shares under a link is the page at /settings/sharing.
 * Links, join requests and resource offers are all kept by the node. Nothing here is held in the browser.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import Icon from '@/Components/Ui/Icon.vue';
import JoinLinks from '@/Components/Node/JoinLinks.vue';
// Lane connect-node (W-0614): connect to another node, with the numbers both owners compare.
import ConnectNode from '@/Components/Node/ConnectNode.vue';
import ResourceOffers from '@/Components/Node/ResourceOffers.vue';
// resource-offers lane (W-0506): offers between linked nodes, the community targets, the own limits and the roles of member nodes.
import ResourceOfferWire from '@/Components/Node/ResourceOfferWire.vue';
import { peerState } from '@/lib/spaces.js';

defineProps({ sharing: { type: Object, default: () => ({ paths: [] }) }, peers: { type: Array, default: () => [] }, audiences: Array, stores: Array });
const { t } = useI18n();
// The links list is loaded again when a link is ended from the relationship chart.
const linksVersion = ref(0);
</script>

<template>
    <NodeFrame page="node-sharing" :title="t('c_personal.pmg_links_title')">
        <template #intro>{{ t('c_personal.pmg_links_intro') }}</template>
        <div class="wz-msg" role="note">
            <Icon name="info" size="sm" />
            <div class="wz-msg-body">
                <p>{{ t('c_personal.pmg_links_data_note') }}</p>
                <p><Link href="/settings/sharing">{{ t('c_personal.pmg_links_data_link') }}</Link></p>
            </div>
        </div>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.pmg_links_peers')" mark="globe" space="box">
                <ul v-if="peers.length" class="frame-list">
                    <li v-for="p in peers" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.name || t('c_frame.box_unnamed') }}</span></span>
                        <span class="frame-chip" :class="'frame-chip--' + peerState(p.status).tone">
                            <Icon :name="peerState(p.status).icon" size="sm" />{{ t(peerState(p.status).key) }}
                        </span>
                    </li>
                </ul>
                <template v-else>
                    <EmptyState icon="globe" :title="t('c_personal.pmg_links_no_peers')" />
                    <FlowLaunchCards surface="node.sharing" />
                </template>
            </FrameCard>

            <FrameCard :title="t('c_personal.pmg_links_paths')" mark="arrow-right" space="box">
                <ol class="bx-steps">
                    <li v-for="p in sharing.paths || []" :key="p.id"><strong>{{ p.label }}</strong> <span class="frame-row-s">{{ p.note }}</span></li>
                </ol>
                <p class="frame-row-s">{{ t('c_personal.pmg_links_paths_note') }}</p>
            </FrameCard>
        </div>

        <!-- Lane connect-node (W-0614): a new node link also reloads the join requests, which list the known nodes. -->
        <ConnectNode @connected="linksVersion++" />

        <JoinLinks :key="linksVersion" />

        <!-- What this node offers, what it uses from others, the community shares and the relationship chart. -->
        <ResourceOffers @links-changed="linksVersion++" />

        <!-- resource-offers lane (W-0506): offers sent to and taken from linked nodes, and the resource settings. -->
        <ResourceOfferWire />
    </NodeFrame>
</template>
