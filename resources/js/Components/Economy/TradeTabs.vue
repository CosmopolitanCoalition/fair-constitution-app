<script setup>
/**
 * Economy/TradeTabs — the one local row of the Work and trade pages in the Organizations space
 * (lane R3). The frame gives the space, the page name and the way back, so this row holds only
 * the sections. The current one is underlined AND bold AND aria-current, never colour alone.
 * It scrolls inside itself on a narrow screen; the page never scrolls sideways.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n({ useScope: 'global' });

defineProps({
    /** The key of the current section: market, work, agreements, shares, funds, linked. */
    active: { type: String, default: '' },
});

const sections = computed(() => [
    { key: 'market', label: t('c_orgspace_trade.tab_market'), href: '/economy/market' },
    { key: 'work', label: t('c_orgspace_trade.tab_work'), href: '/economy/work' },
    { key: 'agreements', label: t('c_orgspace_trade.tab_agreements'), href: '/economy/agreements' },
    { key: 'shares', label: t('c_orgspace_trade.tab_shares'), href: '/economy/exchange' },
    { key: 'funds', label: t('c_orgspace_trade.tab_funds'), href: '/economy/joint-ledgers' },
    { key: 'linked', label: t('c_orgspace_trade.tab_linked'), href: '/economy/linked' },
]);
</script>

<template>
    <nav class="trade-tabs" :aria-label="t('c_orgspace_trade.tabs_aria')">
        <ul>
            <li v-for="s in sections" :key="s.key">
                <Link :href="s.href" :aria-current="active === s.key ? 'page' : undefined">{{ s.label }}</Link>
            </li>
        </ul>
    </nav>
</template>

<style scoped>
.trade-tabs { margin-block-start: calc(var(--space-2) * -1); border-block-end: 1px solid var(--gov-border); overflow-x: auto; scrollbar-width: thin; }
.trade-tabs ul { list-style: none; margin: 0; padding: 0 0 var(--space-1); display: flex; gap: var(--space-1); inline-size: max-content; min-inline-size: 100%; }
.trade-tabs a {
    display: inline-flex; align-items: center; white-space: nowrap;
    min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3);
    border-radius: var(--radius-md); color: var(--gov-fg-muted); text-decoration: none; font-weight: 600;
}
.trade-tabs a:hover { color: var(--gov-fg); background: color-mix(in oklch, var(--gov-fg) 6%, transparent); }
.trade-tabs a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: -3px; }
.trade-tabs a[aria-current="page"] { color: var(--gov-fg); background: var(--gov-surface-2, var(--gov-surface)); box-shadow: inset 0 -3px 0 var(--gov-gold); }
[data-theme="hc"] .trade-tabs a[aria-current="page"] { outline: 2px solid var(--gov-fg); outline-offset: -2px; }
</style>
