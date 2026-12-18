<script setup>
import { computed, ref, watch } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { formatWhen as formatWhenRaw } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);
const props = defineProps({
    surface: { type: Object, default: null },
    tab: { type: String, default: 'applications' },
    organizations: { type: Object, default: () => ({ data: [], previous: null, next: null }) },
    organization: { type: Object, default: null },
    postings: { type: Object, default: () => ({ data: [], previous: null, next: null }) },
    posting: { type: Object, default: null },
    applications: { type: Object, default: () => ({ data: [], previous: null, next: null }) },
});
const page = usePage();
const job = useForm(`work-post:${page.props.auth?.user?.id ?? 'session'}:${props.organization?.id ?? 'none'}`, { title: '', terms: '' });
const offer = useForm({ offer_terms: '' });
const action = useForm({});
const offerFor = ref(null);
const busy = computed(() => action.processing || offer.processing || job.processing);
const errors = computed(() => [...new Set(Object.values(page.props.errors ?? {}))]);
watch(() => [props.organization?.id, props.posting?.id, props.tab], () => {
    offer.reset(); offerFor.value = null;
});
function publish() {
    if (busy.value || !props.organization) return;
    job.post(`/economy/work/organizations/${props.organization.id}/postings`, {
        preserveScroll: true, onSuccess: () => job.reset(),
    });
}
function startOffer(application) {
    offer.clearErrors();
    offer.offer_terms = props.posting?.terms ?? '';
    offerFor.value = application.id;
}
function sendOffer() {
    if (busy.value || !offerFor.value) return;
    offer.post(`/economy/work/applications/${offerFor.value}/offer`, {
        preserveScroll: true, onSuccess: () => { offerFor.value = null; offer.reset(); },
    });
}
function decide(application, decision) {
    if (busy.value) return;
    action.post(`/economy/work/applications/${application.id}/${decision}`, { preserveScroll: true });
}
function closePosting() {
    if (busy.value || !props.posting) return;
    action.post(`/economy/work/postings/${props.posting.id}/close`, { preserveScroll: true });
}
function postingWord(status) {
    return status === 'open' ? t('c_economy.work.posting_open', 'Open') : status === 'filled' ? t('c_economy.work.posting_filled', 'Offer accepted') : t('c_economy.work.posting_closed', 'Closed');
}
function postingTone(status) {
    return status === 'open' ? { tone: 'ok', icon: 'check' } : { tone: 'muted', icon: 'minus' };
}
/* The tone and icon of an application state; the word is statusLabel(). */
function applicationTone(application) {
    if (application.status === 'accepted') return { tone: 'ok', icon: 'check' };
    if (application.status === 'applied' && application.posting_status === 'open') return { tone: application.offered_at ? 'info' : 'warn', icon: application.offered_at ? 'file-text' : 'clock' };
    return { tone: 'muted', icon: 'minus' };
}
function statusLabel(application) {
    if (application.status === 'applied') {
        if (application.posting_status !== 'open') return t('c_economy.work.status_posting_closed', 'Posting closed');
        return application.offered_at ? t('c_economy.work.status_offer_ready', 'Offer ready') : t('c_economy.work.status_awaiting_review', 'Awaiting review');
    }
    return { accepted: t('c_economy.work.status_accepted', 'Offer accepted — review the agreement'), declined: t('c_economy.work.status_declined', 'Application declined'), withdrawn: t('c_economy.work.status_withdrawn', 'Application withdrawn') }[application.status] ?? t('c_economy.work.status_recorded', 'Application recorded');
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.work.title', 'My work & hiring')" :intro="t('c_economy.work.intro', 'Review applications, agree on terms and follow each work agreement through both signatures.')">
            <Link href="/economy/market?tab=work" class="btn btn--ghost btn--sm">{{ t('c_economy.work.back_label', 'Find work') }}</Link>
        </SpaceHead>
        <TradeTabs active="work" />
        <Banner v-if="page.props.flash?.status" tone="info" role="status">{{ page.props.flash.status }}</Banner>
        <Banner v-if="errors.length" tone="emergency" role="alert"><p v-for="error in errors" :key="error">{{ error }}</p></Banner>
        <p v-if="busy" role="status" class="work-muted">{{ t('c_economy.work.saving', 'Saving…') }}</p>
        <nav class="frame-filters" :aria-label="t('c_economy.work.workspace_nav', 'Work workspace')">
            <Link href="/economy/work" class="frame-fchip work-fchip" :aria-current="tab === 'applications' ? 'page' : undefined"><Icon v-if="tab === 'applications'" name="check" size="sm" aria-hidden="true" />{{ t('c_economy.work.my_applications', 'My applications') }}</Link>
            <Link href="/economy/work?tab=hiring" class="frame-fchip work-fchip" :aria-current="tab === 'hiring' ? 'page' : undefined"><Icon v-if="tab === 'hiring'" name="check" size="sm" aria-hidden="true" />{{ t('c_economy.work.hire_for_org', 'Hire for an organization') }}</Link>
        </nav>

        <div v-if="tab === 'hiring'" class="frame-grid">
            <FrameCard :title="t('c_economy.work.choose_org', 'Choose an organization')">
                <p class="work-muted">{{ t('c_economy.work.manage_hiring_note', 'You can manage hiring for organizations where you are the current agent.') }}</p>
                <ul v-if="organizations.data.length" class="frame-list">
                    <li v-for="org in organizations.data" :key="org.id">
                        <Link :href="org.href" class="frame-row" :aria-current="organization?.id === org.id ? 'true' : undefined">
                            <span class="frame-row-main"><span class="frame-row-t">{{ org.name }}</span></span>
                            <span v-if="organization?.id === org.id" class="frame-chip frame-chip--info"><Icon name="check" size="sm" aria-hidden="true" />{{ t('c_orgspace_trade.chosen') }}</span>
                            <Icon v-else name="chevron-right" size="sm" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="building" :title="t('c_economy.work.no_orgs', 'No organizations on this page. Hiring requires a current organization agent role.')" :body="t('c_orgspace_trade.no_orgs_body')">
                    <Link href="/organizations" class="btn btn--primary btn--sm">{{ t('c_orgspace_trade.start_org') }}</Link>
                    <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_orgspace_trade.join_org') }}</Link>
                </EmptyState>
                <nav v-if="organizations.previous || organizations.next" class="work-pages" :aria-label="t('c_economy.work.org_pages', 'Organization pages')">
                    <Link v-if="organizations.previous" :href="organizations.previous" rel="prev">{{ t('c_economy.work.previous_orgs', 'Previous organizations') }}</Link>
                    <Link v-if="organizations.next" :href="organizations.next" rel="next">{{ t('c_economy.work.next_orgs', 'Next organizations') }}</Link>
                </nav>
            </FrameCard>
            <template v-if="organization">
                <FrameCard :title="t('c_economy.work.hiring_for', { name: organization.name })" :more="`/organizations/${organization.id}`" :more-label="t('c_economy.work.view_organization', 'View organization')">
                    <details class="work-compose">
                        <summary>{{ t('c_economy.work.post_opportunity_summary', 'Post a work opportunity') }}</summary>
                        <form class="work-form" @submit.prevent="publish">
                            <Field :label="t('c_economy.work.job_title_label', 'Job title')" required :error="job.errors.title">
                                <template #control="{ id, describedBy, invalid }"><input :id="id" v-model="job.title" class="field-input" :aria-describedby="describedBy" :aria-invalid="invalid" maxlength="160" required /></template>
                            </Field>
                            <Field :label="t('c_economy.work.work_terms_label', 'Work and terms')" required :error="job.errors.terms" :hint="t('c_economy.work.work_terms_hint', 'Include duties, pay and its currency (or say unpaid), schedule and any other conditions. These details appear on the public posting.')">
                                <template #control="{ id, describedBy, invalid }"><textarea :id="id" v-model="job.terms" class="field-input" :aria-describedby="describedBy" :aria-invalid="invalid" rows="5" maxlength="10000" required /></template>
                            </Field>
                            <div class="frame-card-foot"><Btn type="submit" :disabled="busy">{{ job.processing ? t('c_economy.work.publishing', 'Publishing…') : t('c_economy.work.publish_opportunity', 'Publish opportunity') }}</Btn></div>
                        </form>
                    </details>
                    <h3 class="work-h3">{{ t('c_economy.work.work_postings', 'Work postings') }}</h3>
                    <ul v-if="postings.data.length" class="frame-list">
                        <li v-for="item in postings.data" :key="item.id">
                            <Link :href="item.href" class="frame-row" :aria-current="posting?.id === item.id ? 'true' : undefined">
                                <span class="frame-row-main"><span class="frame-row-t">{{ item.title }}</span></span>
                                <span class="frame-chip" :class="'frame-chip--' + postingTone(item.status).tone"><Icon :name="postingTone(item.status).icon" size="sm" aria-hidden="true" />{{ postingWord(item.status) }}</span>
                            </Link>
                        </li>
                    </ul>
                    <p v-else class="work-muted">{{ t('c_economy.work.no_postings', 'No postings on this page.') }}</p>
                    <nav v-if="postings.previous || postings.next" class="work-pages" :aria-label="t('c_economy.work.posting_pages', 'Posting pages')">
                        <Link v-if="postings.previous" :href="postings.previous" rel="prev">{{ t('c_economy.work.previous_postings', 'Previous postings') }}</Link>
                        <Link v-if="postings.next" :href="postings.next" rel="next">{{ t('c_economy.work.next_postings', 'Next postings') }}</Link>
                    </nav>
                </FrameCard>
                <FrameCard v-if="posting" :title="posting.title">
                    <p class="work-terms">{{ posting.terms }}</p>
                    <div class="frame-card-foot">
                        <Link :href="`/economy/requests/${posting.id}`" class="btn btn--ghost btn--sm">{{ t('c_economy.work.view_public_posting', 'View public posting') }}</Link>
                        <Btn v-if="posting.status === 'open'" variant="secondary" :disabled="busy" @click="closePosting">{{ t('c_economy.work.close_posting', 'Close posting') }}</Btn>
                    </div>
                    <p v-if="posting.status === 'open'" class="work-muted">{{ t('c_economy.work.closing_note', 'Closing stops new applications and acceptance of outstanding offers.') }}</p>
                </FrameCard>
                <p v-else class="work-muted">{{ t('c_economy.work.choose_posting', 'Choose a posting to review its applications.') }}</p>
            </template>
        </div>

        <section v-if="tab === 'applications' || posting" class="frame-card" aria-labelledby="work-applications-title">
            <div class="frame-card-head"><h2 id="work-applications-title">{{ tab === 'hiring' ? t('c_economy.work.private_applications', 'Private applications') : t('c_economy.work.my_applications', 'My applications') }}</h2></div>
            <p v-if="tab === 'hiring'" class="work-muted">{{ t('c_economy.work.applications_hint', 'Review the applicant\'s note and offer complete terms. The applicant must accept before you can countersign the agreement.') }}</p>
            <EmptyState v-if="!applications.data.length" icon="briefcase" :title="t('c_economy.work.no_applications', 'No applications on this page.')">
                <Link v-if="tab !== 'hiring'" href="/economy/market?tab=work" class="btn btn--primary btn--sm">{{ t('c_economy.work.back_label', 'Find work') }}</Link>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="application in applications.data" :key="application.id" class="work-application">
                    <div class="frame-row work-app-head">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ application.title }}</span>
                            <span v-if="application.organization_name" class="frame-row-s">{{ application.organization_name }}</span>
                            <span v-if="application.created_at" class="frame-row-s">{{ t('c_economy.work.applied_when', { when: formatWhen(application.created_at) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + applicationTone(application).tone"><Icon :name="applicationTone(application).icon" size="sm" aria-hidden="true" />{{ statusLabel(application) }}</span>
                        </span>
                    </div>
                    <p v-if="application.note" class="work-terms">{{ application.note }}</p>
                    <p v-else class="work-muted">{{ t('c_economy.work.no_note', 'No application note provided.') }}</p>
                    <template v-if="application.offered_at">
                        <h4 class="work-h4">{{ t('c_economy.work.offered_terms', 'Offered terms') }}</h4>
                        <p class="work-terms">{{ application.offer_terms }}</p>
                    </template>
                    <p v-if="application.canAccept" class="work-muted">{{ t('c_economy.work.accepting_note', 'Accepting signs these terms as the worker. Work becomes active after the organization countersigns.') }}</p>
                    <div class="frame-card-foot">
                        <Btn v-if="application.canAccept" :disabled="busy" @click="decide(application, 'accept')">{{ t('c_economy.work.accept_sign', 'Accept offer and sign as worker') }}</Btn>
                        <Btn v-if="application.canWithdraw" variant="secondary" :disabled="busy" @click="decide(application, 'withdraw')">{{ t('c_economy.work.withdraw_application', 'Withdraw application') }}</Btn>
                        <Btn v-if="application.canOffer && offerFor !== application.id" :disabled="busy" @click="startOffer(application)">{{ t('c_economy.work.prepare_offer', 'Prepare offer') }}</Btn>
                        <Btn v-if="application.canDecline" variant="secondary" :disabled="busy" @click="decide(application, 'decline')">{{ t('c_economy.work.decline_application', 'Decline application') }}</Btn>
                        <Link v-if="application.agreementHref" :href="application.agreementHref" class="btn btn--ghost btn--sm">{{ tab === 'hiring' ? t('c_economy.work.review_countersign', 'Review and countersign agreement') : t('c_economy.work.review_agreement', 'Review work agreement') }}</Link>
                    </div>
                    <form v-if="offerFor === application.id && application.canOffer" class="work-form" @submit.prevent="sendOffer">
                        <Field :label="t('c_economy.work.complete_offer_label', 'Complete offer terms')" required :error="offer.errors.offer_terms" :hint="t('c_economy.work.complete_offer_hint', 'Include pay, currency, duties and schedule. Sent terms cannot be edited; the worker chooses whether to accept them.')">
                            <template #control="{ id, describedBy, invalid }"><textarea :id="id" v-model="offer.offer_terms" class="field-input" :aria-describedby="describedBy" :aria-invalid="invalid" rows="6" maxlength="10000" required /></template>
                        </Field>
                        <div class="frame-card-foot"><Btn type="submit" :disabled="busy">{{ offer.processing ? t('c_economy.work.sending', 'Sending…') : t('c_economy.work.send_offer', 'Send offer') }}</Btn><Btn variant="secondary" :disabled="busy" @click="offerFor = null">{{ t('c_economy.work.cancel', 'Cancel') }}</Btn></div>
                    </form>
                </li>
            </ul>
            <nav v-if="applications.previous || applications.next" class="work-pages" :aria-label="t('c_economy.work.application_pages', 'Application pages')">
                <Link v-if="applications.previous" :href="applications.previous" rel="prev">{{ t('c_economy.work.previous_applications', 'Previous applications') }}</Link>
                <Link v-if="applications.next" :href="applications.next" rel="next">{{ t('c_economy.work.next_applications', 'Next applications') }}</Link>
            </nav>
        </section>
    </div>
</template>

<style scoped>
.work-fchip { text-decoration: none; padding-inline-start: var(--space-3); }
.work-fchip[aria-current="page"] { background: color-mix(in oklch, var(--gov-primary) 35%, var(--gov-surface)); border-color: var(--gov-fg-muted); }
a.frame-row[aria-current] { box-shadow: inset 3px 0 0 var(--gov-gold); padding-inline-start: var(--space-2); }
.work-muted { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.work-terms { white-space: pre-wrap; overflow-wrap: anywhere; margin: var(--space-2) 0; }
.work-h3 { margin: var(--space-4) 0 var(--space-2); font-size: var(--text-base); }
.work-h4 { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-sm); }
.work-compose > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.work-form { display: flex; flex-direction: column; gap: var(--space-3); margin-block: var(--space-3); }
.work-application { padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.work-application:first-child { border-block-start: 0; }
.work-app-head { border: 0; padding-block: 0; }
.work-pages { display: flex; flex-wrap: wrap; gap: var(--space-3); margin-block-start: var(--space-3); }
.work-pages a { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-1) var(--space-4); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-md); }
a:focus-visible, summary:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
