<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/PetitionDetail — one petition in the one frame (lane R4).
 *
 * The petition path (CivicSteps; a stopped petition shows where it stopped), the
 * proposed law text, the full SignatureMeter and the revocable sign toggle, the
 * election board's signature audit as a read-only record, the court's
 * constitutionality review, the ballot it rides and the public endorsements.
 * Props, endpoints and the sign filing are unchanged.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import SignatureMeter from '@/Components/Civic/SignatureMeter.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue'; // lane civic-endorse (W-0700)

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
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* The main path; a petition that stopped (rejected or invalidated) shows stopped at the step it reached. */
const BRANCHES = ['rejected', 'invalidated'];
const stopped = computed(() => BRANCHES.includes(props.currentState));
const pathSteps = computed(() => props.machine.filter((s) => !BRANCHES.includes(s)).map((key) => ({ key, label: words.petition(key) })));
/* Where a stopped petition stopped: invalidated after review when the audit passed, else at the audit; rejected on the ballot. */
const stepNow = computed(() => {
    if (props.currentState === 'invalidated') return props.review ? 'constitutional_review' : 'signature_audit';
    if (props.currentState === 'rejected') return 'on_ballot';
    return props.currentState;
});
const finished = computed(() => props.currentState === 'adopted');

const STATE_TONE = {
    created: ['info', 'info'],
    gathering: ['info', 'users'],
    threshold_reached: ['ok', 'check'],
    signature_audit: ['warn', 'search'],
    constitutional_review: ['warn', 'scale'],
    validated: ['ok', 'check'],
    on_ballot: ['info', 'vote'],
    adopted: ['ok', 'check'],
    rejected: ['bad', 'x'],
    invalidated: ['bad', 'x'],
};
const stateChip = computed(() => STATE_TONE[props.currentState] ?? ['muted', 'minus']);

/* The review state in words. */
const REVIEW = {
    pending: { tone: 'warn', icon: 'clock', word: () => t('c_civic_frame.ra_pd_review_pending') },
    validated: { tone: 'ok', icon: 'check', word: () => t('c_civic_frame.ra_pd_review_validated') },
    invalidated: { tone: 'bad', icon: 'x', word: () => t('c_civic_frame.ra_pd_review_invalidated') },
};
const reviewChip = computed(() => (props.review ? REVIEW[props.review.status] ?? { tone: 'muted', icon: 'minus', word: () => t('c_civic_frame.stage_unknown') } : null));

/* --------------------------------------------- sign / revoke -- */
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
</script>

<template>
    <CivicPage :surface="surface" :title="petition.title" :area="t('c_civic_frame.area_civic')">
        <template #intro>
            {{ t('c_civic.petition_detail.intro', { name: petition.jurisdiction.name, creator: petition.creator ?? t('c_civic.petition_detail.an_associated_resident', 'an associated resident') }) }}
        </template>
        <template #actions>
            <Btn
                :variant="petition.signed_by_me ? 'secondary' : 'primary'"
                :aria-pressed="petition.signed_by_me ? 'true' : 'false'"
                :disabled="!petition.signable || signing"
                @click="toggleSignature"
            >{{ petition.signed_by_me ? t('c_civic.petition_detail.signed', 'Signed') : t('c_civic.petition_detail.sign_this', 'Sign this petition') }}</Btn>
            <Link href="/civic/petitions" class="btn btn--ghost">{{ t('c_civic_frame.ra_pd_all') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_pd_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- The path -->
        <FrameCard :title="t('c_civic_frame.ra_pet_path')">
            <p><CivicChip :tone="stateChip[0]" :icon="stateChip[1]">{{ words.petition(currentState) }}</CivicChip></p>
            <div class="civ-scroll ra-gap">
                <CivicSteps :steps="pathSteps" :current="stepNow" :finished="finished" :stopped="stopped" :label="t('c_civic_frame.ra_pet_path')" />
            </div>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_pet_path_note') }}</p>
        </FrameCard>

        <!-- Signatures -->
        <FrameCard :title="t('c_civic.petition_detail.signatures', 'Signatures')">
            <SignatureMeter
                :signatures="petition.signatures"
                :threshold="petition.threshold_count"
                :pct="petition.pct"
            />
            <p class="civ-note ra-gap">
                {{ t('c_civic_frame.ra_pd_threshold_line', { count: localeFmt.number(petition.threshold_count), pct: petition.pct, basis: localeFmt.number(petition.population_basis) }) }}
            </p>
            <p v-if="petition.signed_by_me" class="ra-gap">
                <CivicChip tone="ok" icon="check">{{ t('c_civic.petition_detail.appended', 'Your signature is appended to the record') }}</CivicChip>
            </p>
            <p class="civ-note ra-gap">
                {{ petition.signable ? t('c_civic_frame.ra_pet_sign_note') : t('c_civic_frame.ra_pd_frozen') }}
            </p>
        </FrameCard>

        <!-- The proposed law -->
        <FrameCard :title="t('c_civic.petition_detail.law_text_title', 'Proposed law text')">
            <blockquote class="ra-law">{{ petition.law_text }}</blockquote>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_pd_law_note') }}</p>
            <dl class="civ-facts ra-gap">
                <dt>{{ t('c_civic.petition_detail.scale', 'Scale') }}</dt>
                <dd><AdmChip :level="petition.jurisdiction.adm_level ?? 0" :label="(petition.scale || []).join(' · ') || petition.jurisdiction.name" /></dd>
                <dt>{{ t('c_civic.petition_detail.scope', 'Scope') }}</dt>
                <dd>{{ petition.scope_label }}</dd>
            </dl>
        </FrameCard>

        <div class="civ-split">
            <!-- The signature audit by the election board -->
            <FrameCard :title="t('c_civic.petition_detail.audit_h', 'Signature audit')">
                <template v-if="audit">
                    <p>
                        <CivicChip :tone="audit.result.still_above ? 'ok' : 'bad'" :icon="audit.result.still_above ? 'check' : 'x'">
                            {{ audit.result.still_above ? t('c_civic_frame.ra_pd_audit_ok') : t('c_civic_frame.ra_pd_audit_below') }}
                        </CivicChip>
                    </p>
                    <dl class="civ-facts ra-gap">
                        <dt>{{ t('c_civic_frame.ra_pd_audit_valid') }}</dt>
                        <dd>{{ t('c_civic_frame.ra_pd_audit_valid_n', { valid: localeFmt.number(audit.result.valid), checked: localeFmt.number(audit.result.checked), pct: audit.result.pct_valid }) }}</dd>
                        <dt>{{ t('c_civic_frame.ra_pd_audit_needed') }}</dt>
                        <dd>{{ localeFmt.number(petition.threshold_count) }}</dd>
                        <template v-if="audit.completed_at">
                            <dt>{{ t('c_civic_frame.ra_pd_audit_done') }}</dt>
                            <dd>{{ audit.completed_at }}<template v-if="audit.board_name"> · {{ audit.board_name }}</template></dd>
                        </template>
                    </dl>
                    <p v-if="audit.record_href" class="ra-gap">
                        <a :href="audit.record_href">{{ t('c_civic_frame.ra_pd_sealed_record') }}</a>
                    </p>
                </template>
                <EmptyState v-else icon="search" :title="t('c_civic_frame.ra_pd_audit_wait_title')" :body="t('c_civic_frame.ra_pd_audit_wait_body')" />
            </FrameCard>

            <!-- The constitutionality review by the court -->
            <FrameCard :title="t('c_civic.petition_detail.review_h', 'Constitutionality review')">
                <template v-if="review">
                    <p><CivicChip :tone="reviewChip.tone" :icon="reviewChip.icon">{{ reviewChip.word() }}</CivicChip></p>
                    <p v-if="review.status === 'pending'" class="ra-gap">{{ t('c_civic_frame.ra_pd_review_pending_body', { court: review.court_label }) }}</p>
                    <p v-else-if="review.stubbed" class="civ-note ra-gap">{{ t('c_civic_frame.ra_pd_review_stub_body') }}</p>
                </template>
                <EmptyState v-else icon="scale" :title="t('c_civic_frame.ra_pd_review_wait_title')" :body="t('c_civic_frame.ra_pd_review_wait_body')" />
            </FrameCard>
        </div>

        <!-- On the ballot -->
        <FrameCard v-if="ballot" :title="t('c_civic.petition_detail.on_ballot_title', 'On the ballot')">
            <p>{{ t('c_civic_frame.ra_pd_ballot_body') }}</p>
            <div class="civ-actions ra-gap">
                <Link :href="ballot.href" class="btn btn--secondary">{{ t('c_civic_frame.ra_pd_ballot_open') }}</Link>
            </div>
        </FrameCard>

        <!-- Public endorsements of this petition. -->
        <section class="frame-card">
            <CivicEndorsements kind="petition" :subject-id="petition.id" />
        </section>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="petition" :item-id="petition.id" :item-title="petition.title" />
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-law {
    margin: 0;
    border-inline-start: 3px solid var(--gov-border-strong);
    padding-inline-start: var(--space-4);
    color: var(--gov-fg-strong);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.civ-scroll :deep(.civ-steps) { min-inline-size: 40rem; }
</style>
