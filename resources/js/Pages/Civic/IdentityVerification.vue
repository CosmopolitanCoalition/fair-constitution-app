<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/IdentityVerification — link a government ID, optional, in the one frame (lane R4).
 *
 * The arrival path (CivicSteps), where the person stands, and the manual attestation
 * request filed through the engine. No document data is ever accepted or stored.
 * The first card says the rule: verification is never a rights requirement, and
 * skipping is always allowed. Props and the request endpoint are unchanged.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** PHP-owned Individual onboarding arc (4 states). */
    machine: { type: Array, default: () => [] },
    /** The viewer's current node on that arc, derived server-side. */
    journeyStatus: { type: String, default: 'registered' },
    identity: { type: Object, required: true },
    declaredJurisdiction: { type: Object, default: null },
});

/* Plain labels for the arrival path. */
const LABELS = {
    registered: () => t('c_civic.identity_verification.label_registered', 'Registered'),
    identity_verified: () => t('c_civic.identity_verification.label_identity_verified', 'ID linked'),
    residency_declared: () => t('c_civic.identity_verification.label_residency_declared', 'Residency declared'),
    jurisdictionally_associated: () => t('c_civic.identity_verification.label_jurisdictionally_associated', 'Represented'),
};
const pathSteps = computed(() => props.machine.map((key) => ({ key, label: LABELS[key] ? LABELS[key]() : t('c_civic_frame.stage_unknown') })));
const pathFinished = computed(() => props.machine.length > 0 && props.journeyStatus === props.machine.at(-1));

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});

const isVerified = computed(() => props.identity.status === 'identity_verified');
const isPending = computed(
    () => !isVerified.value && props.identity.attestation_requested_at != null,
);

function formatDate(iso) {
    if (!iso) return t('c_civic_frame.not_yet');
    try {
        return localeFmt.date(new Date(iso), { dateStyle: 'medium' });
    } catch {
        return iso;
    }
}

const formMeta = (id) => props.surface.forms?.find((f) => f.id === id);
const canRequest = computed(() => !isVerified.value && !!formMeta('F-IND-004'));

const requestForm = useForm({});

function submitRequest() {
    requestForm
        .transform((data) => ({ ...data, form_id: 'F-IND-004' }))
        .post('/civic/identity/request', { preserveScroll: true });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic.identity_verification.page_title', 'Link a government ID (optional)')" :area="t('c_civic_frame.area_civic')">
        <template #intro>{{ t('c_civic_frame.ra_id_intro') }}</template>
        <template #actions>
            <Link href="/civic/residency" class="btn btn--primary">{{ t('c_civic.identity_verification.intro_link', 'skip straight to saying where you live') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_id_about') }}</p>
        </template>

        <!-- The rule, first. -->
        <Banner tone="info" :title="t('c_civic.identity_verification.banner_title', 'Verification is never a rights requirement.')">
            {{ t('c_civic.identity_verification.banner_body', 'Voting and candidacy depend on jurisdictional residency alone. No identity check, document, course, or fee can ever be added between you and your rights. Skipping this page is always allowed and changes nothing.') }}
        </Banner>

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>
        <Banner v-if="errors.constitution" tone="warning" :title="t('c_civic_frame.refused_title')">
            {{ errors.constitution }}
        </Banner>

        <!-- Where you are -->
        <FrameCard :title="t('c_civic.identity_verification.where_you_are', 'Where you are')">
            <p>
                <CivicChip v-if="isVerified" tone="ok" icon="check">
                    {{ t('c_civic.identity_verification.identity_verified', 'Identity verified') }}<template v-if="identity.verified_at"> · {{ formatDate(identity.verified_at) }}</template>
                </CivicChip>
                <CivicChip v-else-if="isPending" tone="warn" icon="clock">
                    {{ t('c_civic_frame.ra_id_pending', { when: formatDate(identity.attestation_requested_at) }) }}
                </CivicChip>
                <CivicChip v-else tone="muted" icon="user">{{ t('c_civic_frame.ra_id_not_verified') }}</CivicChip>
            </p>
            <div v-if="pathSteps.length" class="civ-scroll ra-gap">
                <CivicSteps :steps="pathSteps" :current="journeyStatus" :finished="pathFinished" :label="t('c_civic_frame.ra_id_path')" class="ra-line" />
            </div>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_id_optional_step') }}</p>
        </FrameCard>

        <!-- The manual path: an attestation request -->
        <FrameCard v-if="canRequest" :title="t('c_civic_frame.ra_id_request_title')">
            <p>
                <template v-if="declaredJurisdiction">
                    {{ t('c_civic_frame.ra_id_request_office') }}
                    <AdmChip :level="declaredJurisdiction.adm_level" :label="declaredJurisdiction.name" />
                </template>
                <template v-else>
                    {{ t('c_civic_frame.ra_id_request_unscoped') }}
                    <Link href="/civic/residency">{{ t('c_civic.identity_verification.declare_link', 'declare residency') }}</Link>
                </template>
            </p>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_id_no_documents') }}</p>
            <p v-if="isPending" class="civ-note ra-gap">{{ t('c_civic.identity_verification.pending_note', { when: formatDate(identity.attestation_requested_at) }) }}</p>
            <form class="civ-actions frame-card-foot" novalidate @submit.prevent="submitRequest">
                <Btn type="submit" variant="primary" :disabled="requestForm.processing">
                    {{ isPending ? t('c_civic.identity_verification.request_again', 'Request again') : t('c_civic.identity_verification.request_appointment', 'Request attestation appointment') }}
                </Btn>
            </form>
        </FrameCard>

        <!-- Automatic check: honest state -->
        <FrameCard :title="t('c_civic.identity_verification.auto_check_title', 'Automatic ID check')">
            <p class="civ-note">{{ t('c_civic_frame.ra_id_auto_none') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
/* The step line keeps its width on a wide screen only. A narrow screen reads the steps top to bottom. */
@media (min-width: 40.01rem) { .ra-line { min-inline-size: 28rem; } }
</style>
