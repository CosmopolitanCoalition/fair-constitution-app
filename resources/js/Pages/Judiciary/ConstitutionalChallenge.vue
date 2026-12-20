<script setup>
/**
 * Judiciary/ConstitutionalChallenge — a challenge to a law, in the one frame (lane R4c).
 *
 * Any resident may ask the court whether a law contradicts the constitution.
 * When the court finds a contradiction it recommends a remedy, and three paths
 * open: the legislature changes or removes the law; the legislature overrides
 * the finding by two thirds of all serving members inside the window; or the
 * window closes with neither and the court edits the law itself, with every
 * prior version kept. Art4Section5Tracker renders the record and the court's
 * and the legislature's controls; this page adds the filing form.
 *
 * Every threshold, window date and `applied` flag is a server snapshot. A
 * filer who does not live in the law's place is refused by the engine (the
 * reason shows in the alert), never by a hidden page. Findings, remedies and
 * every member's override position are public record.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import Art4Section5Tracker from '@/Components/Judiciary/Art4Section5Tracker.vue';
// Court chain lane (W-0688): every law a finding names, each with its own windows.
import FindingLawWindows from '@/Components/Judiciary/FindingLawWindows.vue';
// Work row W-0886: the judge's guide for this challenge (finding, remedy, the judicial remedy).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** { id, name } | null — the resolved (deepest associated) judiciary. */
    judiciary: { type: Object, default: null },
    /** Art4Section5Tracker `challenge` prop (server-shaped) | null → empty state. */
    challenge: { type: Object, default: null },
    /** constitutional_challenge ESM states (config/cga/state_machines.php). */
    machine: { type: Array, default: () => [] },
    /** F-IND-016 filing options: { lawOptions, scaleOptions, bases }. */
    fileForm: { type: Object, default: () => ({ lawOptions: [], scaleOptions: [], bases: [] }) },
    isAssociated: { type: Boolean, default: false },
    can: { type: Object, default: () => ({}) },
    /** Court chain lane (W-0688): { laws, options, can } for a finding that names several laws. */
    findingLaws: { type: Object, default: () => ({ laws: [], options: [], can: {} }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
/* The engine 422: a ConstitutionalViolation surfaces as errors.constitution
   carrying "{message} ({citation})" — the verbatim rejection. */
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* The F-IND-016 SurfaceMeta record (the canonical filing instrument). */
const fileFormMeta = computed(() => props.surface.forms.find((f) => f.id === 'F-IND-016') ?? null);

/* ----------------------------------------------------- F-IND-016 file --- */
const filing = useForm({
    challenged_law_id: '',
    jurisdiction_id: '',
    claimed_basis: '',
    claim_text: '',
    constitutional_citation: '',
});

function submitFiling() {
    filing.post('/constitutional-challenges', {
        preserveScroll: true,
        onSuccess: () => filing.reset('claim_text', 'constitutional_citation'),
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic_courts.cc_title')">
        <template #intro>{{ t('c_civic_courts.cc_intro') }}</template>
        <template #actions>
            <a v-if="fileFormMeta && isAssociated" href="#file-challenge" class="btn btn--primary">{{ t('c_civic_courts.cc_file') }}</a>
            <Link v-if="judiciary?.id" :href="`/judiciaries/${judiciary.id}/docket`" class="btn btn--ghost">{{ t('c_civic_courts.cd_docket') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.cc_about') }}</p>
            <p v-if="judiciary">{{ t('c_civic_courts.cc_court', { name: judiciary.name }) }}</p>
        </template>

        <!-- The engine's refusal, verbatim. Filing and the four outcome actions
             all land here, so the title stays neutral. -->
        <Banner v-if="constitutionError" tone="emergency" role="alert" :title="t('c_institutions.constitutional_challenge.refused_title', 'This action was refused.')">
            {{ constitutionError }}
        </Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- The record, the step line and the three paths -->
        <Art4Section5Tracker :challenge="challenge" :machine="machine" :file-form="null" :can="can" />
        <!-- The laws a finding names, each with its own windows. -->
        <FindingLawWindows :challenge-id="challenge?.id ?? null" :data="findingLaws" />
        <!-- A judge of the court that hears the challenge is offered the guide. -->
        <FlowLaunchCards v-if="challenge?.id" surface="judiciary.challenge.judge" :subject="'challenge:' + challenge.id" :level="3" />

        <!-- ============================================ file a challenge === -->
        <div v-if="fileFormMeta && isAssociated" id="file-challenge">
            <FormCard
                :form="fileFormMeta"
                :inertia-form="filing"
                :disabled="!can.fileChallenge"
                :submit-label="t('c_institutions.constitutional_challenge.file_submit', 'File the challenge')"
                :processing-label="t('c_institutions.constitutional_challenge.filing', 'Filing…')"
                @submit="submitFiling"
            >
                <p class="cj-measure">{{ t('c_civic_courts.cc_file_body') }}</p>
                <p v-if="!can.fileChallenge" class="cj-reason" role="status">{{ t('c_civic_courts.cc_who_files') }}</p>

                <Field :label="t('c_institutions.constitutional_challenge.law_label', 'Law challenged')" :error="filing.errors.challenged_law_id">
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="filing.challenged_law_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option value="">{{ t('c_civic_courts.cc_choose_law') }}</option>
                            <option v-for="law in fileForm.lawOptions" :key="law.id" :value="law.id">{{ law.label }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_institutions.constitutional_challenge.jurisdiction_label', 'Jurisdiction you file in')" :hint="t('c_civic_courts.cc_place_hint')" :error="filing.errors.jurisdiction_id">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="filing.jurisdiction_id" class="select" :aria-describedby="describedBy">
                            <option value="">{{ t('c_civic_courts.cc_place_default') }}</option>
                            <option v-for="scale in fileForm.scaleOptions" :key="scale.id" :value="scale.id">{{ scale.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_institutions.constitutional_challenge.basis_label', 'Asserted contradiction')" :error="filing.errors.claimed_basis">
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="filing.claimed_basis" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                            <option v-for="basis in fileForm.bases" :key="basis.value" :value="basis.value">{{ basis.label }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_institutions.constitutional_challenge.impede_label', 'How the law impedes your rights')" :hint="t('c_civic_courts.cc_claim_hint')" :error="filing.errors.claim_text">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="filing.claim_text" class="field-input" rows="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_institutions.constitutional_challenge.citation_label', 'Constitutional citation (optional)')" :hint="t('c_institutions.constitutional_challenge.citation_hint', 'The Article/Section the law contradicts, if you can name it.')" :error="filing.errors.constitutional_citation">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="filing.constitutional_citation" class="field-input" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <p class="cj-reason">{{ t('c_civic_courts.cc_no_court_note') }}</p>
            </FormCard>
        </div>

        <!-- A reader who does not live here: read everything, confirm residency to file. -->
        <FrameCard v-else-if="fileFormMeta && !isAssociated" :title="t('c_civic_courts.cc_file')">
            <EmptyState icon="map-pin" :title="t('c_institutions.constitutional_challenge.confirm_residency_title', 'Confirm a residency to file a challenge')" :body="t('c_civic_courts.cc_residency_body')">
                <Link href="/civic/residency" class="btn btn--primary">{{ t('c_civic_courts.dk_residency_link') }}</Link>
            </EmptyState>
        </FrameCard>
    </CivicPage>
</template>
