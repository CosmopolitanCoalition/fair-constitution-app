<script setup>
/**
 * Economy/Home — Work and trade, a page of the Organizations space (lane R3 redesign).
 * The frame gives the space and the way back; this page holds one head, the trade sections and
 * cards. The balance comes from the person's own account; nothing here is invented.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { formatMoney } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
defineProps({
    currency: { type: Object, default: null },
    account: { type: Object, default: null },
});

// Strings live in the c_economy namespace (loader-visible, translatable); the
// verbatim English is the fallback so nothing changes for an English viewer. A
// local messages block would be invisible to the i18n loader.
const { t: i18nT } = useI18n();
const HOME_EN = {
    title: 'Work & trade',
    intro: 'Find useful work, trade goods and services, and organize with others.',
    start: 'What would you like to do?',
    market: 'Buy or sell',
    marketHint: 'Browse goods and services, or offer something of your own.',
    marketAction: 'Open the market',
    work: 'Find work',
    workHint: 'Explore open jobs and see what organizations need.',
    workAction: 'Browse work',
    wallet: 'My wallet',
    walletHint: 'Your balance, payments, and items in one place.',
    balance: 'Your balance',
    noWallet: 'No wallet is linked to your account in this currency.',
    walletAction: 'Open my wallet',
    currencyMissing: 'A currency has not been defined yet',
    currencyMissingHint: 'You can explore organizations and work. Priced transactions become available after the currency is defined.',
    together: 'Work together',
    organizations: 'Organizations',
    organizationsHint: 'Find a group, join its work, or manage an organization.',
    agreements: 'My agreements',
    agreementsHint: 'Review terms, negotiate changes, and sign agreements.',
    assistance: 'Give or find help',
    assistanceHint: 'Browse public requests for support.',
    finance: 'Public money & shared funds',
    financeHint: 'Accounts, currency rules, and other financial tools',
    treasury: 'Public accounts',
    units: 'Currency & monetary policy',
    stipend: 'Civic stipend',
    exchange: 'Buy or sell shares',
    joint: 'Shared funds',
    unit: 'Currency',
};
const t = (key) => i18nT('c_economy.home.' + key, HOME_EN[key] ?? key);

const startActions = [
    { href: '/economy/market', key: 'market', icon: 'box' },
    { href: '/economy/market?tab=work', key: 'work', icon: 'briefcase' },
];
const sharedActions = [
    { href: '/organizations', key: 'organizations', icon: 'building' },
    { href: '/economy/agreements', key: 'agreements', icon: 'file-text' },
    { href: '/economy/market?tab=assistance', key: 'assistance', icon: 'users' },
];
const financeActions = [
    { href: '/economy/exchange', key: 'exchange', icon: 'bar-chart' },
    { href: '/economy/joint-ledgers', key: 'joint', icon: 'users' },
    { href: '/economy/treasury', key: 'treasury', icon: 'landmark' },
    { href: '/economy/units', key: 'units', icon: 'scale' },
    { href: '/economy/stipend', key: 'stipend', icon: 'award' },
];
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('title')" :intro="t('intro')" />
        <TradeTabs />

        <EmptyState v-if="!currency" icon="info" :title="t('currencyMissing')" :body="t('currencyMissingHint')" />

        <div class="frame-grid">
            <FrameCard :title="t('start')">
                <ul class="frame-list">
                    <li v-for="a in startActions" :key="a.key">
                        <Link :href="a.href" class="frame-row">
                            <Icon :name="a.icon" size="sm" aria-hidden="true" />
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t(a.key) }}</span>
                                <span class="frame-row-s">{{ t(a.key + 'Hint') }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('wallet')" more="/economy/wallet" :more-label="t('walletAction')">
                <template v-if="account">
                    <p class="econ-label">{{ t('balance') }}</p>
                    <p class="frame-big econ-balance">{{ formatMoney(account.balance, currency) }}</p>
                </template>
                <p v-else class="econ-label">{{ currency ? t('noWallet') : t('walletHint') }}</p>
            </FrameCard>

            <FrameCard :title="t('together')">
                <ul class="frame-list">
                    <li v-for="a in sharedActions" :key="a.key">
                        <Link :href="a.href" class="frame-row">
                            <Icon :name="a.icon" size="sm" aria-hidden="true" />
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t(a.key) }}</span>
                                <span class="frame-row-s">{{ t(a.key + 'Hint') }}</span>
                            </span>
                            <Icon name="chevron-right" size="sm" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('finance')">
                <p class="econ-label">{{ t('financeHint') }}</p>
                <p v-if="currency" class="econ-label">{{ t('unit') }}: {{ currency.name }} · {{ currency.code }}</p>
                <ul class="frame-list">
                    <li v-for="a in financeActions" :key="a.key">
                        <Link :href="a.href" class="frame-row">
                            <Icon :name="a.icon" size="sm" aria-hidden="true" />
                            <span class="frame-row-main"><span class="frame-row-t">{{ t(a.key) }}</span></span>
                            <Icon name="chevron-right" size="sm" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.econ-label { margin: 0 0 var(--space-2); color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.econ-balance { margin: 0; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
a.frame-row:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; border-radius: var(--radius-md); }
</style>
