<script setup>
/**
 * Elections/CandidacyRegistration — FE-B3 (PHASE_B_DESIGN_frontend.md
 * §B.2; mockups/electoral/candidacy-registration.html).
 *
 * F-IND-011 FormCard (R-03 — residency is the ONLY requirement): office
 * select limited to races whose footprint contains one of the viewer's
 * active associations, optional platform statement + position-tag chips,
 * and the one attestation that may exist. The result card replaces the
 * mockup's scenario toggle — production has one truth (`myCandidacy`).
 *
 * Edge states: registration window closed (CLK-18) → submit disabled +
 * warning PhaseBanner (the engine independently 422s — UI disabling is
 * UX, never the boundary); already registered → result card only;
 * R-01/R-02 viewer → "establish residency" card.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FormCard from '@/Components/Surface/FormCard.vue';
import PhaseBanner from '@/Components/Electoral/PhaseBanner.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import ChipToggle from '@/Components/Ui/ChipToggle.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane GF5-B: the guided flow of standing for office (resources/flows/stand-for-office.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    election: { type: Object, required: true },
    phase: { type: String, required: true },
    registrationOpen: { type: Boolean, default: false },
    offices: { type: Array, default: () => [] },
    tagVocabulary: { type: Array, default: () => [] },
    machine: { type: Array, default: () => [] },
    viewerAssociated: { type: Boolean, default: false },
    myCandidacy: { type: Object, default: null },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

const form = useForm({
    race_id: props.offices.length === 1 ? props.offices[0].race_id : '',
    platform_statement: '',
    position_tags: [],
    residency_attested: false,
});

function toggleTag(tag) {
    form.position_tags = form.position_tags.includes(tag)
        ? form.position_tags.filter((t) => t !== tag)
        : [...form.position_tags, tag];
}

function submit() {
    form.post(`/elections/${props.election.id}/candidacy`, { preserveScroll: true });
}

/* Result-card state machine: myCandidacy drives everything post-submit. */
const inPool = computed(() =>
    ['validated', 'in_pool', 'finalist'].includes(props.myCandidacy?.status),
);
const machineCurrent = computed(() => {
    const status = props.myCandidacy?.status ?? null;
    if (status === null) return null;
    return props.machine.includes(status) ? status : null;
});
/* The candidacy's path in words (CandidacyController::machineFor): an off-path end
   (rejected, withdrawn, not a finalist, defeated) shows as the stopped last step. */
const words = civicWords(t);
const candSteps = computed(() => props.machine.map((key) => ({ key, label: words.candidacy(key) })));
const stoppedEnd = computed(() => ['rejected', 'withdrawn', 'non_finalist', 'defeated'].includes(props.myCandidacy?.status));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_elections.candidacy.page_title', { name: election.jurisdiction_name })">
        <template #intro>
            {{ t('c_civic_frame.cand_intro') }}
        </template>
        <template #actions>
            <Link :href="`/elections/${election.id}`" class="btn btn--ghost">{{ t('c_civic_frame.ballot_back_election') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_elections.candidacy.intro', 'If you live somewhere, you can run for office there. That\'s the only requirement. Sign-ups stay open the whole time between elections: they open the moment the last election is certified and close only when the final ballot locks (the finalist cutoff).') }}</p>
            <p>{{ t('c_civic_frame.cand_about') }}</p>
        </template>

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>
        <Banner v-if="errors.constitution" tone="warning" :title="t('c_civic_frame.refused_title')">
            {{ errors.constitution }} {{ t('c_civic_frame.refused_recorded') }}
        </Banner>

        <PhaseBanner :phase="phase" context="registration" />

        <!-- ───────────── no home here yet: the one step that fills it ───── -->
        <EmptyState v-if="!viewerAssociated && !myCandidacy" icon="map-pin"
                    :title="t('c_elections.candidacy.establish_title', 'Establish residency to stand for office')"
                    :body="t('c_elections.candidacy.establish_body', 'Voting and candidacy unlock together the moment residency verifies. No other requirement exists, by constitutional design.')">
            <Link href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_elections.candidacy.declare_residency', 'Declare residency') }}</Link>
        </EmptyState>

        <!-- ─────────────────────── your candidacy (myCandidacy non-null) ── -->
        <FrameCard v-else-if="myCandidacy" :title="t('c_elections.candidacy.result_title', 'Your candidacy in this election')">
            <CivicSteps :steps="candSteps" :current="machineCurrent" :finished="myCandidacy.status === 'elected'" :stopped="stoppedEnd" :label="t('c_civic_frame.cand_steps_label')" />
            <p class="frame-card-foot">
                <CivicChip :tone="inPool || myCandidacy.status === 'elected' ? 'ok' : stoppedEnd ? 'warn' : 'info'" :icon="inPool ? 'check-circle' : stoppedEnd ? 'x-circle' : 'clock'">{{ words.candidacy(myCandidacy.status) }}</CivicChip>
                <CivicChip v-if="myCandidacy.office_label" tone="muted" icon="landmark">{{ myCandidacy.office_label }}</CivicChip>
            </p>
            <p v-if="myCandidacy.status === 'registered'" class="frame-card-foot">{{ t('c_civic_frame.cand_registered_body') }}</p>
            <template v-else-if="inPool">
                <p class="frame-card-foot">{{ t('c_elections.candidacy.pool_title', 'Validated. You are in the approval pool.') }}</p>
                <div class="civ-actions frame-card-foot">
                    <Link :href="`/elections/${election.id}/open-ballot`" class="btn btn--secondary">{{ t('c_elections.candidacy.see_standing', 'See your standing on the open ballot') }}</Link>
                    <Link :href="`/candidates/${myCandidacy.id}`" class="btn btn--secondary">{{ t('c_civic_frame.cand_profile') }}</Link>
                </div>
            </template>
            <p v-else-if="myCandidacy.status === 'rejected'" class="frame-card-foot">
                {{ t('c_elections.candidacy.rejected_pool_before', 'The only permissible ground for rejection is the absence of a residency association in the selected jurisdiction. Anything else would violate Art. I. If you believe this is wrong, correct your residency declaration or') }}
                <Link href="/judiciary/docket">{{ t('c_elections.candidacy.rejected_pool_link', 'challenge the decision in court') }}</Link>{{ t('c_elections.candidacy.rejected_pool_after', '.') }}
            </p>
            <p v-else-if="myCandidacy.status === 'withdrawn'" class="frame-card-foot">{{ t('c_elections.candidacy.withdrawn_body', 'Withdrawal is a permanent public record.') }}</p>
            <div v-else class="civ-actions frame-card-foot">
                <Link :href="`/candidates/${myCandidacy.id}`" class="btn btn--secondary">{{ t('c_elections.candidacy.open_profile', 'Open your public profile') }}</Link>
            </div>
        </FrameCard>

        <!-- ─────────────────────────────── the form + what happens next ── -->
        <div v-else class="civ-split">
            <FormCard
                :form="formMeta('F-IND-011')"
                :inertia-form="form"
                :submit-label="registrationOpen ? t('c_civic_frame.cand_submit') : t('c_elections.candidacy.submit_closed', 'Registration window is closed')"
                :processing-label="t('c_civic_frame.cand_submitting')"
                :disabled="!registrationOpen || !offices.length"
                @submit="submit"
            >
                <Field :label="t('c_elections.candidacy.office_label', 'Office (election race)')" :hint="t('c_elections.candidacy.office_hint', 'Only jurisdictions you are associated with are listed. Candidacy follows residency, nothing else.')" :error="form.errors.race_id" required>
                    <template #control="{ id, invalid, describedBy }">
                        <select :id="id" v-model="form.race_id" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                            <option value="" disabled>{{ t('c_elections.candidacy.select_race', 'Select a race') }}</option>
                            <option v-for="office in offices" :key="office.race_id" :value="office.race_id">
                                {{ t('c_elections.candidacy.office_option', { label: office.label, seats: office.seats, count: office.seats }) }}
                            </option>
                        </select>
                    </template>
                </Field>
                <p v-if="!offices.length" class="civ-note">{{ t('c_elections.candidacy.no_offices', 'No race footprint of this election contains one of your associations. This election may simply not be yours to stand in.') }}</p>

                <Field :label="t('c_elections.candidacy.platform_label', 'Platform statement (optional)')" :hint="t('c_civic_frame.cand_platform_hint')" :error="form.errors.platform_statement">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="form.platform_statement" class="field-input" rows="4" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>

                <div v-if="tagVocabulary.length" class="field">
                    <span class="field-label">{{ t('c_elections.candidacy.tags_label', 'Position tags (optional)') }}</span>
                    <span class="civ-actions">
                        <ChipToggle v-for="tag in tagVocabulary" :key="tag" :pressed="form.position_tags.includes(tag)" @update:pressed="toggleTag(tag)">{{ tag }}</ChipToggle>
                    </span>
                    <span v-if="form.errors.position_tags" class="field-error">{{ form.errors.position_tags }}</span>
                </div>

                <div class="field" :class="{ 'field--invalid': form.errors.residency_attested }">
                    <CheckboxField v-model="form.residency_attested" name="residency_attested">
                        {{ t('c_elections.candidacy.attest', 'I attest that I reside in the selected jurisdiction.') }}
                        <strong>{{ t('c_elections.candidacy.attest_strong', 'Nothing else is asked of me.') }}</strong>
                    </CheckboxField>
                    <span v-if="form.errors.residency_attested" class="field-error">{{ form.errors.residency_attested }}</span>
                </div>

                <template #actions>
                    <span v-if="!registrationOpen" class="civ-note">{{ t('c_civic_frame.cand_closed_note') }}</span>
                </template>
            </FormCard>

            <FrameCard :title="t('c_elections.candidacy.next_title', 'What happens next')">
                <CivicSteps :steps="candSteps" :current="null" :label="t('c_civic_frame.cand_steps_label')" />
                <ol class="cand-next frame-card-foot">
                    <li>{{ t('c_civic_frame.cand_next_1') }}</li>
                    <li>{{ t('c_civic_frame.cand_next_2') }}</li>
                    <li>{{ t('c_civic_frame.cand_next_3') }}</li>
                </ol>
            </FrameCard>
        </div>
        <!-- Lane GF5-B: declare with a guide, or practise it on a sample election. -->
        <FlowLaunchCards surface="elections.candidacy" />
    </CivicPage>
</template>

<style scoped>
.cand-next { margin-block-end: 0; padding-inline-start: var(--space-5); display: grid; gap: var(--space-2); }
</style>
