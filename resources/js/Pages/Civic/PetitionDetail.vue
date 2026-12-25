<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/PetitionDetail — one petition, in the one frame (lane R4b).
 *
 * The path as a step line (a stop shows as the stopped step) · the proposed law text ·
 * the signatures with Sign at the end · the signature check by the election board · the
 * court review (said plainly when no court was seated to hear it) · the ballot it rides ·
 * endorsements. Everyone reads; residents of the place sign.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import SignatureMeter from '@/Components/Civic/SignatureMeter.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import { listText } from '@/lib/listText.js';
import { writtenText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const words = civicWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    petition: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    currentState: { type: String, required: true },
    audit: { type: Object, default: null },
    review: { type: Object, default: null },
    ballot: { type: Object, default: null },
    urls: { type: Object, required: true },
    /** Ruling 2026-12-19: { items:[{ name, signed_on }], page, pages, total, per_page }: the public list of live signers, one page. */
    signers: { type: Object, default: () => ({ items: [], page: 1, pages: 1, total: 0, per_page: 50 }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const signedIn = computed(() => Boolean(page.props.auth?.user));

/* The happy path as a step line. A stop (rejected, invalidated) marks the step where it stopped. */
const STOPS = ['rejected', 'invalidated'];
const stopped = computed(() => STOPS.includes(props.currentState));
const pathSteps = computed(() => props.machine.filter((s) => !STOPS.includes(s)).map((s) => ({ key: s, label: words.petition(s) })));
/* Where it stopped: at the signature check when the audit failed, else at court review. */
const currentStep = computed(() => {
    if (!stopped.value) return props.currentState;
    if (props.audit && !props.audit.result?.still_above) return 'signature_audit';
    return 'constitutional_review';
});
const finished = computed(() => props.currentState === 'adopted');

const TONE = {
    created: 'info', gathering: 'info', threshold_reached: 'ok', signature_audit: 'warn',
    constitutional_review: 'warn', validated: 'ok', on_ballot: 'ok', adopted: 'ok',
    rejected: 'bad', invalidated: 'bad',
};

/* The place name without the server's "(forming · …)" note; the court is said plainly below. */
const scopePlace = computed(() => String(props.petition.scope_label ?? '').replace(/\s*\([^)]*\)\s*$/, ''));

/* ------------------------------------------------------ sign / take back -- */
const signing = ref(false);
function toggleSignature() {
    signing.value = true;
    const options = {
        preserveScroll: true,
        onFinish: () => {
            signing.value = false;
        },
    };
    if (props.petition.signed_by_me) {
        router.delete(props.urls.signatures, { data: { form_id: 'F-IND-010' }, ...options });
    } else {
        router.post(props.urls.signatures, { form_id: 'F-IND-010' }, options);
    }
}

/* The public list of signers, one page at a time (ruling 2026-12-19). */
const signersBusy = ref(false);
const signersPaged = computed(() => props.signers.pages > 1);
const signersAtFirst = computed(() => props.signers.page <= 1);
const signersAtLast = computed(() => props.signers.page >= props.signers.pages);
const signerColumns = computed(() => [
    { key: 'name', label: t('c_civic_leg.pd_signers_col_name', 'Name') },
    { key: 'signed_on', label: t('c_civic_leg.pd_signers_col_date', 'Signed on') },
]);
/* The server sorts the list (App\Support\TableSort): a new sort starts at page 1. */
const signersSort = (sort) => signersPage(1, sort, true);
function signersPage(n, sort = props.signers.sort ?? '', force = false) {
    if (signersBusy.value || n < 1 || (n > props.signers.pages && !force)) {
        return;
    }
    router.get(props.urls.self ?? `/civic/petitions/${props.petition.id}`, { signers_page: n, ...(sort ? { signers_sort: sort } : {}) }, {
        only: ['signers'],
        preserveScroll: true,
        preserveState: true,
        replace: true,
        onStart: () => { signersBusy.value = true; },
        onFinish: () => { signersBusy.value = false; },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="petition.title">
        <template #intro>{{ t('c_civic_leg.pd_intro', { name: petition.jurisdiction.name, creator: petition.creator ?? t('c_civic_leg.pd_a_resident') }) }}</template>
        <template #actions>
            <Link href="/civic/petitions" class="btn btn--ghost">{{ t('c_civic_leg.pd_all') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.pd_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ==================================== the path ================= -->
        <FrameCard :title="t('c_civic_leg.pt_path_title')">
            <p><CivicChip :tone="TONE[currentState] ?? 'muted'" :icon="stopped ? 'x' : 'clock'">{{ words.petition(currentState) }}</CivicChip></p>
            <CivicSteps :steps="pathSteps" :current="currentStep" :finished="finished" :stopped="stopped" :label="t('c_civic_leg.pt_path_title')" />
            <p class="civ-note">{{ t('c_civic_leg.pt_stops') }}</p>
        </FrameCard>

        <!-- ==================================== law text ================= -->
        <FrameCard :title="t('c_civic.petition_detail.law_text_title', 'Proposed law text')">
            <blockquote class="pd-law">{{ petition.law_text }}</blockquote>
            <p class="civ-note">{{ t('c_civic_leg.pd_law_note') }}</p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_civic_leg.pd_where') }}</dt><dd>{{ listText(petition.scale) || petition.jurisdiction.name }}</dd>
                <dt>{{ t('c_civic_leg.pd_court') }}</dt><dd>{{ t('c_civic_leg.pd_court_value', { name: scopePlace || petition.jurisdiction.name }) }}</dd>
            </dl>
        </FrameCard>

        <!-- ==================================== signatures =============== -->
        <FrameCard :title="t('c_civic.petition_detail.signatures', 'Signatures')">
            <SignatureMeter :signatures="petition.signatures" :threshold="petition.threshold_count" :pct="petition.pct" compact />
            <p class="civ-note">{{ t('c_civic_leg.pd_threshold', { count: localeFmt.number(petition.threshold_count), pct: writtenText(petition.pct), basis: localeFmt.number(petition.population_basis) }) }}</p>
            <div class="civ-actions frame-card-foot">
                <Btn v-if="signedIn"
                     :variant="petition.signed_by_me ? 'secondary' : 'primary'"
                     :aria-pressed="petition.signed_by_me ? 'true' : 'false'"
                     :disabled="!petition.signable || signing"
                     @click="toggleSignature">{{ petition.signed_by_me ? t('c_civic_leg.pt_take_back') : t('c_civic.petition_detail.sign_this', 'Sign this petition') }}</Btn>
                <CivicChip v-if="petition.signed_by_me" tone="ok" icon="check">{{ t('c_civic_leg.pt_you_signed') }}</CivicChip>
            </div>
            <!-- Ruling 2026-12-19: the person is told before signing that the name will be public -->
            <p v-if="petition.signable && !petition.signed_by_me" class="civ-note" data-testid="signature-public-notice">{{ t('c_civic_leg.pd_name_public') }}</p>
            <p v-if="!petition.signable" class="civ-note">{{ t('c_civic_leg.pt_frozen') }}</p>
            <p class="civ-note">{{ t('c_civic_leg.pd_who_signs') }}</p>
            <FlowLaunchCards surface="civic.petition.sign" :subject="'petition:' + petition.id" :level="3" />
        </FrameCard>

        <!-- ============ the people who signed (ruling 2026-12-19) ========= -->
        <FrameCard :title="t('c_civic_leg.pd_signers_title')" data-testid="petition-signers">
            <p class="civ-note">{{ t('c_civic_leg.pd_signers_note') }}</p>
            <!-- Ruling petition-signer-order (W-1018): the table sorts by any column. The server pages it, so the server sorts it. -->
            <DataTable
                v-if="signers.items.length"
                :columns="signerColumns"
                :rows="signers.items"
                :caption="t('c_civic_leg.pd_signers_title')"
                remote
                :sort="signers.sort ?? ''"
                @sort="signersSort"
            >
                <template #cell-name="{ value }"><span data-no-i18n>{{ value }}</span></template>
                <template #cell-signed_on="{ value }">{{ value ? localeFmt.date(value) : '' }}</template>
            </DataTable>
            <p v-else class="civ-note">{{ t('c_civic_leg.pd_signers_none') }}</p>
            <div v-if="signersPaged" class="civ-actions frame-card-foot">
                <Btn variant="ghost" :disabled="signersBusy || signersAtFirst" @click="signersPage(signers.page - 1)">{{ t('c_civic_leg.pd_signers_prev') }}</Btn>
                <span class="civ-note" role="status">{{ t('c_civic_leg.pd_signers_page', { page: signers.page, pages: signers.pages, total: localeFmt.number(signers.total), count: localeFmt.number(signers.total) }) }}</span>
                <Btn variant="ghost" :disabled="signersBusy || signersAtLast" @click="signersPage(signers.page + 1)">{{ t('c_civic_leg.pd_signers_next') }}</Btn>
            </div>
        </FrameCard>

        <div class="civ-split">
            <!-- ================================== signature check ======= -->
            <FrameCard :title="t('c_civic_leg.pd_audit_title')">
                <template v-if="audit">
                    <p>
                        <CivicChip :tone="audit.result.still_above ? 'ok' : 'bad'" :icon="audit.result.still_above ? 'check' : 'x'">
                            {{ audit.result.still_above ? t('c_civic_leg.pd_audit_ok') : t('c_civic_leg.pd_audit_failed') }}
                        </CivicChip>
                    </p>
                    <p>{{ t('c_civic_leg.pd_audit_counts', { count: audit.result.checked, valid: localeFmt.number(audit.result.valid), checked: localeFmt.number(audit.result.checked), pct: writtenText(audit.result.pct_valid), threshold: localeFmt.number(petition.threshold_count) }) }}</p>
                    <p v-if="audit.completed_at" class="civ-note">{{ t('c_civic_leg.pd_audit_when', { when: audit.completed_at, board: audit.board_name }) }}</p>
                    <div v-if="audit.record_href" class="civ-actions"><a :href="audit.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.cd_record') }}</a></div>
                </template>
                <p v-else>{{ t('c_civic_leg.pd_audit_empty') }}</p>
            </FrameCard>

            <!-- ================================== court review ========== -->
            <FrameCard :title="t('c_civic_leg.pd_review_title')">
                <template v-if="review">
                    <p>
                        <CivicChip :tone="review.status === 'pending' ? 'warn' : review.status === 'validated' ? 'ok' : 'bad'" icon="scale">
                            {{ review.status === 'pending' ? t('c_civic_leg.pd_review_pending') : review.status === 'validated' ? t('c_civic_leg.pd_review_ok') : t('c_civic_leg.pd_review_failed') }}
                        </CivicChip>
                    </p>
                    <p v-if="review.stubbed && review.status === 'pending'">{{ t('c_civic_leg.pd_review_wait', { name: petition.jurisdiction.name }) }}</p>
                    <p v-else-if="review.stubbed">{{ t('c_civic_leg.pd_review_skipped') }}</p>
                </template>
                <p v-else>{{ t('c_civic_leg.pd_review_empty') }}</p>
            </FrameCard>
        </div>

        <!-- ==================================== on the ballot ============ -->
        <FrameCard v-if="ballot" :title="t('c_civic.petition_detail.on_ballot_title', 'On the ballot')">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ ballot.label }}</span>
                        <span class="frame-row-s">{{ t('c_civic_leg.pd_ballot_note') }}</span>
                    </span>
                    <span class="frame-row-end"><Link :href="ballot.href" class="btn btn--secondary btn--sm">{{ t('c_civic_leg.pd_open_election') }}</Link></span>
                </li>
            </ul>
        </FrameCard>

        <section class="frame-card">
            <CivicEndorsements kind="petition" :subject-id="petition.id" />
        </section>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="petition" :item-id="petition.id" :item-title="petition.title" />
    </CivicPage>
</template>

<style scoped>
.pd-law { margin: 0; border-inline-start: 3px solid var(--gov-border-strong); padding-inline-start: var(--space-4);
  color: var(--gov-fg-strong); white-space: pre-wrap; overflow-wrap: anywhere; font-size: var(--text-base); line-height: 1.6; }
</style>
