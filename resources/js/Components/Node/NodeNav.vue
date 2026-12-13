<script setup>
/**
 * Node/NodeNav — the node menu. The tabs and every address come from the page registry.
 * The current page is marked. A node page that is not one of the tabs is shown as one more
 * item at the end, marked, so every node page shows where the person is.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { NODE_PAGES } from './nodeNavigation.js';
import { PAGES } from '../../registry/surfaces.js';

const props = defineProps({
    /** The id of the current page in the page registry. */
    page: { type: String, default: '' },
    /** The key of the current tab. Older callers pass this in place of `page`. */
    current: { type: String, default: '' },
});
const { t } = useI18n();

const items = computed(() => {
    const tabs = NODE_PAGES.map(p => ({ key: p.key, href: p.href, text: t('c_node.nav.' + p.key, p.label), here: p.page === props.page || (!!props.current && p.key === props.current) }));
    if (!props.page || tabs.some(x => x.here)) return tabs;
    const row = PAGES.find(p => p.id === props.page);
    return row ? [...tabs, { key: row.id, href: row.href, text: t(row.labelKey, row.label), here: true }] : tabs;
});
</script>

<template>
    <nav :aria-label="t('c_node.nav.label', 'Node sections')" class="node-nav">
        <Link v-for="p in items" :key="p.key" :href="p.href"
              :class="{ active: p.here }" :aria-current="p.here ? 'page' : undefined">
            {{ p.text }}
        </Link>
    </nav>
</template>

<style scoped>
.node-nav { display: flex; flex-wrap: wrap; gap: .35rem; border-block-end: 1px solid var(--gov-border); padding-block-end: .5rem; min-inline-size: 0; }
.node-nav a { display: inline-flex; align-items: center; min-block-size: var(--target-min); padding: .5rem .7rem; border-radius: var(--radius-sm); color: var(--gov-fg); text-decoration: none; overflow-wrap: anywhere; }
.node-nav a.active { background: var(--gov-surface-2); font-weight: var(--weight-semibold); box-shadow: inset 0 -2px var(--gov-primary); }
.node-nav a:focus-visible { outline: 2px solid var(--gov-primary); outline-offset: 2px; }
</style>
