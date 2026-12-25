<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const props = defineProps({
    agreements: { type: Array, default: () => [] },
    pagination: { type: Object, default: () => ({}) },
});
const groups = computed(() => [
    { key: 'org', title: t('c_economy.agreements.group_org_title', 'Work & sales'), hint: t('c_economy.agreements.group_org_hint', 'Agreements with organizations you work with or belong to.'), rows: props.agreements.filter(a => a.family === 'org') },
    { key: 'resident', title: t('c_economy.agreements.group_resident_title', 'Between people'), hint: t('c_economy.agreements.group_resident_hint', 'Agreements you offered or were invited to sign.'), rows: props.agreements.filter(a => a.family === 'resident') },
]);
const kinds = computed(() => ({ labor_recurring: t('c_economy.agreements.kind_labor_recurring', 'Ongoing work'), labor_single: t('c_economy.agreements.kind_labor_single', 'One-off work'), commercial: t('c_economy.agreements.kind_commercial', 'Sale'), other: t('c_economy.agreements.kind_other', 'Other agreement') }));
const status = computed(() => ({ draft: t('c_economy.agreements.status_draft', 'Draft'), offered: t('c_economy.agreements.status_offered', 'Awaiting signatures'), active: t('c_economy.agreements.status_active', 'Active'), ended: t('c_economy.agreements.status_ended', 'Ended'), voided: t('c_economy.agreements.status_voided', 'Voided') }));
const TONE = { draft: ['warn', 'clock'], offered: ['warn', 'clock'], active: ['ok', 'check'], ended: ['muted', 'minus'], voided: ['muted', 'x'] };
const tone = (s) => TONE[s] ?? ['muted', 'minus'];
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.agreements.title', 'My agreements')" :intro="t('c_economy.agreements.intro', 'Review terms, signatures and proposed changes in the agreements available to you.')">
            <Link href="/economy/resident-agreements?new=1" class="btn btn--primary btn--sm">{{ t('c_economy.agreements.offer_between_people', 'Offer an agreement between people') }}</Link>
            <Link href="/signatures" class="btn btn--ghost btn--sm">{{ t('c_personal.sgn_title') }}</Link>
            <Link href="/economy/joint-ledgers" class="btn btn--ghost btn--sm">{{ t('c_economy.agreements.manage_shared_funds', 'Manage shared funds') }}</Link>
        </SpaceHead>
        <TradeTabs active="agreements" />
        <p class="agreement-note">{{ t('c_economy.agreements.terms_private_note', 'Agreement terms are private. Work and sale agreements appear when the corresponding transaction is recorded.') }}</p>

        <div class="frame-grid agreement-grid">
            <FrameCard v-for="group in groups" :key="group.key" :title="group.title">
                <p class="agreement-note">{{ group.hint }}</p>
                <EmptyState v-if="!group.rows.length" icon="file-text" :title="t('c_economy.agreements.none_in_section', 'No agreements in this section.')">
                    <Link v-if="group.key === 'resident'" href="/economy/resident-agreements?new=1" class="btn btn--primary btn--sm">{{ t('c_economy.agreements.offer_between_people', 'Offer an agreement between people') }}</Link>
                    <Link v-else href="/economy/market?tab=work" class="btn btn--ghost btn--sm">{{ t('c_economy.work.back_label', 'Find work') }}</Link>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="agreement in group.rows" :key="agreement.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-s">{{ agreement.family === 'org' ? (kinds[agreement.kind] ?? t('c_economy.agreements.kind_fallback', 'Agreement')) : t('c_economy.agreements.personal_agreement', 'Personal agreement') }}</span>
                            <Link :href="agreement.href" class="frame-row-t">{{ agreement.family === 'org' ? `${agreement.org_name} · ${agreement.counterparty}` : agreement.title }}</Link>
                            <span v-if="agreement.family === 'org'" class="frame-row-s">
                                {{ agreement.org_name }}: {{ agreement.signed_by_org ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }} ·
                                {{ agreement.counterparty }}: {{ agreement.signed_by_counterparty ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }}
                            </span>
                            <span v-else class="frame-row-s">
                                <span v-for="(signer, index) in agreement.signers" :key="index"><template v-if="index"> · </template>{{ signer.name }}{{ signer.is_me ? t('c_economy.agreements.you_suffix', ' (you)') : '' }}: {{ signer.signed ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }}</span>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + tone(agreement.status)[0]"><Icon :name="tone(agreement.status)[1]" size="sm" aria-hidden="true" />{{ status[agreement.status] ?? t('c_economy.agreements.kind_fallback', 'Agreement') }}</span>
                            <Link :href="agreement.href" class="btn btn--ghost btn--sm">{{ t('c_orgspace_trade.open') }}</Link>
                        </span>
                    </li>
                </ul>
                <nav v-if="pagination[group.key]?.previous || pagination[group.key]?.next" class="agreement-pager" :aria-label="t('c_economy.agreements.group_pages', { title: group.title })">
                    <Link v-if="pagination[group.key].previous" :href="pagination[group.key].previous" preserve-scroll>{{ t('c_economy.agreements.newer_agreements', 'Newer agreements') }}</Link>
                    <Link v-if="pagination[group.key].next" :href="pagination[group.key].next" preserve-scroll>{{ t('c_economy.agreements.older_agreements', 'Older agreements') }}</Link>
                </nav>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.agreement-grid { grid-template-columns: repeat(auto-fill, minmax(min(100%, 28rem), 1fr)); }
.agreement-note { margin: 0 0 var(--space-2); color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.frame-row-s { overflow-wrap: anywhere; }
.agreement-pager { display: flex; flex-wrap: wrap; justify-content: space-between; gap: var(--space-3); margin-block-start: var(--space-3); }
.agreement-pager a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-3); }
a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
