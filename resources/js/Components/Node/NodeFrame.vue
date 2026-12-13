<script setup>
/**
 * Node/NodeFrame — the one frame of every page under /node.
 *
 * It draws, in this order: the page heading with its opening line, the node menu with the
 * current page marked, then the page. A page gives its id in the page registry as `page`.
 * The menu is read from the registry (registry/surfaces.js, NODE_MENU).
 */
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import NodeNav from '@/Components/Node/NodeNav.vue';

defineProps({
    /** The id of this page in the page registry, for example 'node-backups'. Empty marks no page. */
    page: { type: String, default: '' },
    /** The heading. Left out, the heading comes from the page's surface record. */
    title: { type: String, default: null },
});
</script>

<template>
    <PageScaffold :title="title">
        <template v-if="$slots.intro" #intro><slot name="intro" /></template>
        <div class="settings node-frame">
            <NodeNav :page="page" />
            <div class="settings-body"><slot /></div>
        </div>
    </PageScaffold>
</template>
