<script setup>
import { tail } from '@/lib/joinText.js';
import { computed } from 'vue';
import { useForm, usePage, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { formatMoney, formatCount, formatWhen as formatWhenRaw } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);
const props = defineProps({
    currency: { type: Object, default: null },
    posting: { type: Object, required: true },
    codetermination: { type: Object, required: true },
    can_apply: { type: Boolean, default: false },
    has_applied: { type: Boolean, default: false },
});
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const apply = useForm({ note: '' });
function submitApply() {
    apply.post(`/economy/requests/${props.posting.id}/apply`, {
        preserveScroll: true,
        onSuccess: () => apply.reset(),
    });
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="posting.title" :intro="t('c_economy.request_detail.intro', 'Review the work and send a private application to the organization.')">
            <Link href="/economy/market?tab=work" class="btn btn--ghost btn--sm">{{ t('c_economy.request_detail.back_label', 'Work opportunities') }}</Link>
        </SpaceHead>
        <TradeTabs active="work" />
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <div class="frame-grid">
            <FrameCard :title="t('c_economy.request_detail.the_work', 'The work')">
                <div class="frame-row work-heading">
                    <span class="frame-row-main">
                        <Link v-if="posting.org_id" :href="posting.org_href ?? `/organizations/${posting.org_id}`" class="frame-row-t">{{ posting.org_name }}</Link>
                        <span v-else class="frame-row-t">{{ posting.org_name }}</span>
                        <span class="frame-row-s">{{ t('c_economy.request_detail.applications_meta', { count: formatCount(posting.applications) }) }} · {{ t('c_economy.request_detail.posted_meta', { when: formatWhen(posting.at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <strong>{{ posting.rate ? formatMoney(posting.rate, currency) : t('c_economy.request_detail.rate_on_agreement', 'Rate on agreement') }}</strong>
                        <span class="frame-chip" :class="posting.status === 'open' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="posting.status === 'open' ? 'check' : 'minus'" size="sm" aria-hidden="true" />{{ posting.status === 'open' ? t('c_economy.request_detail.hiring_now', 'Hiring now') : t('c_economy.request_detail.closed', 'Closed') }}</span>
                    </span>
                </div>
                <p class="work-terms">{{ posting.terms }}</p>
            </FrameCard>

            <FrameCard v-if="can_apply" :title="t('c_economy.request_detail.apply_title', 'Apply for this work')">
                <form class="work-form" @submit.prevent="submitApply">
                    <Field :label="t('c_economy.request_detail.note_label', 'A note to the organization (optional)')" :error="apply.errors.note">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="apply.note" class="field-input" :aria-describedby="describedBy" rows="3" maxlength="500" />
                        </template>
                    </Field>
                    <p class="work-meta">{{ t('c_economy.request_detail.apply_note', 'Only you and the organization can read your application. Applying does not create a contract.') }}</p>
                    <div class="frame-card-foot"><Btn type="submit" :disabled="apply.processing">{{ apply.processing ? t('c_economy.request_detail.applying', 'Applying…') : t('c_economy.request_detail.send_application', 'Send application') }}</Btn></div>
                </form>
            </FrameCard>
            <FrameCard v-else-if="has_applied" :title="t('c_economy.request_detail.recorded_title', 'Your application is recorded')">
                <p class="work-meta">{{ t('c_economy.request_detail.check_prefix', 'Check') }} <Link href="/economy/work">{{ t('c_economy.request_detail.my_applications', 'My applications') }}</Link>{{ tail(t('c_economy.request_detail.recorded_after', 'for its status, any offered terms and the resulting agreement.')) }}</p>
            </FrameCard>
            <FrameCard v-else-if="posting.status !== 'open'" :title="t('c_economy.request_detail.closed_title', 'This posting is closed')">
                <p class="work-meta">{{ t('c_economy.request_detail.closed_body', 'This organization is no longer taking applications for this work.') }}</p>
                <div class="frame-card-foot"><Link href="/economy/market?tab=work" class="btn btn--ghost btn--sm">{{ t('c_economy.request_detail.back_label', 'Work opportunities') }}</Link></div>
            </FrameCard>
            <FrameCard v-else :title="t('c_economy.request_detail.before_apply_title', 'Before you apply')">
                <p class="work-meta">{{ t('c_economy.request_detail.before_apply_prefix', 'You need an account in this world\'s currency to apply. Check') }} <Link href="/economy/wallet">{{ t('c_economy.request_detail.my_wallet', 'My wallet') }}</Link>.</p>
            </FrameCard>
        </div>

        <details class="frame-card work-about">
            <summary>{{ t('c_economy.request_detail.after_applying_summary', 'What happens after applying?') }}</summary>
            <p>{{ t('c_economy.request_detail.after_applying_body', 'The organization reviews your application and offers terms. You accept and sign as the worker, then the organization countersigns to activate the work agreement. The terms remain private.') }}</p>
            <p>{{ t('c_economy.request_detail.codetermination_note', { first: formatCount(codetermination.first_seat_at), count: formatCount(codetermination.first_seat_at), parity: formatCount(codetermination.parity_at) }) }}</p>
            <p>{{ t('c_economy.request_detail.headcount_note', { count: formatCount(codetermination.headcount) }) }}</p>
            <Link v-if="posting.org_id" :href="`/organizations/co-determination?org=${posting.org_id}`">{{ t('c_economy.request_detail.view_worker_rep', 'View this organization\'s worker representation') }}</Link>
        </details>
    </div>
</template>

<style scoped>
.work-heading { border: 0; padding-block-start: 0; }
.work-meta { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.work-terms { white-space: pre-wrap; overflow-wrap: anywhere; margin: var(--space-3) 0 0; }
.work-form { display: flex; flex-direction: column; gap: var(--space-3); }
.work-about > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.work-about p { line-height: 1.6; overflow-wrap: anywhere; }
.work-about summary:focus-visible, a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
