<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/Petitions — residents' petitions, in the one frame (lane R4b).
 *
 * The path a petition takes as a step line · the open petitions as rows (signature meter,
 * state in words, Sign at the row end) · the form to start one with the live signature
 * count it will need. Starting and signing need residency in the place; everyone reads.
 */
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import SignatureMeter from '@/Components/Civic/SignatureMeter.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import { percentText, writtenText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const words = civicWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    petitions: { type: Array, default: () => [] },
    machine: { type: Array, default: () => [] },
    thresholdSetting: { type: Object, required: true },
    createForm: { type: Object, required: true },
    isAssociated: { type: Boolean, default: false },
    selectedPlace: { type: Object, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

const TONE = {
    created: 'info', gathering: 'info', threshold_reached: 'ok', signature_audit: 'warn',
    constitutional_review: 'warn', validated: 'ok', on_ballot: 'ok', adopted: 'ok',
    rejected: 'bad', invalidated: 'bad',
};
const ICON = { rejected: 'x', invalidated: 'x', adopted: 'check', validated: 'check', on_ballot: 'vote' };

/* The happy path as a step line; the two ways a petition can stop are said below it. */
const STOPS = ['rejected', 'invalidated'];
const pathSteps = computed(() => {
    const states = props.machine.length ? props.machine : ['created', 'gathering', 'threshold_reached', 'signature_audit', 'constitutional_review', 'validated', 'on_ballot', 'adopted'];
    return states.filter((s) => !STOPS.includes(s)).map((s) => ({ key: s, label: words.petition(s) }));
});

const mySignatures = computed(() => props.petitions.filter((p) => p.signed_by_me).length);
const createOpen = ref(false);

/* ------------------------------------------------------ sign / take back -- */
const signing = ref(null);
function toggleSignature(petition) {
    signing.value = petition.id;
    const options = {
        preserveScroll: true,
        onFinish: () => {
            signing.value = null;
        },
    };
    if (petition.signed_by_me) {
        router.delete(petition.sign_url, { data: { form_id: 'F-IND-010' }, ...options });
    } else {
        router.post(petition.sign_url, { form_id: 'F-IND-010' }, options);
    }
}

/* --------------------------------------------------------------- start -- */
const create = useForm({
    title: '',
    law_text: '',
    jurisdiction_id: props.createForm.scaleOptions[0]?.id ?? null,
});

/* The live count it will need: per-option numbers from the page, no request. */
const selectedScale = computed(
    () => props.createForm.scaleOptions.find((o) => o.id === create.jurisdiction_id) ?? null,
);

function submitCreate() {
    create
        .transform((data) => ({ ...data, form_id: 'F-IND-009', act_type: 'ordinary' }))
        .post('/civic/petitions', {
            preserveScroll: true,
            onSuccess: () => { create.reset(); createOpen.value = false; },
        });
}
</script>

<template>
    <CivicPage :surface="surface" :title="selectedPlace ? $t('places.petitions_in', { name: selectedPlace.name }) : t('c_civic_leg.pt_title')">
        <template #intro>{{ t('c_civic_leg.pt_intro') }}</template>
        <template #actions>
            <Btn v-if="isAssociated && formMeta('F-IND-009')" variant="secondary" :aria-expanded="createOpen ? 'true' : 'false'" aria-controls="pt-create" @click="createOpen = !createOpen">{{ t('c_civic_leg.pt_start') }}</Btn>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.pt_about', { pct: writtenText(thresholdSetting.pct) }) }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ==================================== the path ================= -->
        <FrameCard :title="t('c_civic_leg.pt_path_title')">
            <CivicSteps :steps="pathSteps" :label="t('c_civic_leg.pt_path_title')" />
            <p class="civ-note">{{ t('c_civic_leg.pt_stops') }}</p>
            <dl class="civ-stats frame-card-foot">
                <div><dt>{{ $t('places.petitions_in_view') }}</dt><dd>{{ localeFmt.number(petitions.length) }}</dd></div>
                <div><dt>{{ t('c_civic_leg.pt_needed') }}</dt><dd>{{ percentText(thresholdSetting.pct) }}</dd></div>
                <div><dt>{{ t('c_civic_leg.pt_mine') }}</dt><dd>{{ localeFmt.number(mySignatures) }}</dd></div>
            </dl>
            <p class="civ-note">{{ t('c_civic_leg.pt_needed_note', { pct: writtenText(thresholdSetting.pct) }) }}</p>
        </FrameCard>

        <!-- Lane GF9: start a petition with a guide, or practise it on a sample first. -->
        <FlowLaunchCards surface="civic.petitions.create" :subject="selectedPlace?.id ? 'jurisdiction:' + selectedPlace.id : ''" :level="3" />
        <!-- ==================================== start one ================ -->
        <div v-if="isAssociated && createOpen && formMeta('F-IND-009')" id="pt-create">
            <p v-if="selectedPlace" class="civ-note">{{ $t('places.filing_choices') }}</p>
            <FormCard :form="formMeta('F-IND-009')" :inertia-form="create" :submit-label="t('c_civic_leg.pt_register')" @submit="submitCreate">
                <Field :label="t('c_civic.petitions.title_label', 'Title')" :error="create.errors.title" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="create.title" class="field-input" type="text" :placeholder="t('c_civic.petitions.title_placeholder', 'Short, neutral title for the proposed law')" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_civic.petitions.law_text_label', 'Law text')" :hint="t('c_civic_leg.pt_law_hint')" :error="create.errors.law_text" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="create.law_text" class="field-input" rows="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <Field :label="t('c_civic_leg.pt_where')"
                       :hint="selectedScale ? t('c_civic_leg.pt_where_hint', { count: localeFmt.number(selectedScale.threshold_preview), name: selectedScale.name, population: localeFmt.number(selectedScale.population), pct: writtenText(selectedScale.threshold_pct) }) : null"
                       :error="create.errors.jurisdiction_id">
                    <template #control="{ id }">
                        <select :id="id" v-model="create.jurisdiction_id" class="select">
                            <option v-for="option in createForm.scaleOptions" :key="option.id" :value="option.id">{{ t('c_civic_leg.pt_option', { name: option.name, pop: localeFmt.number(option.population), count: localeFmt.number(option.population) }) }}</option>
                        </select>
                    </template>
                </Field>
                <p class="civ-note">{{ t('c_civic_leg.pt_opens_now') }}</p>
            </FormCard>
        </div>

        <!-- ==================================== the list ================= -->
        <FrameCard :title="t('c_civic.petitions.open_petitions', 'Open petitions')">
            <p class="civ-note">{{ selectedPlace ? $t('places.viewing', { name: selectedPlace.name }) : $t('places.association_view') }}</p>
            <ul v-if="petitions.length" class="frame-list">
                <li v-for="petition in petitions" :key="petition.id" class="frame-row pt-row">
                    <span class="frame-row-main">
                        <Link :href="petition.href" class="frame-row-t">{{ petition.title }}</Link>
                        <span class="frame-row-s">{{ petition.jurisdiction.name }}</span>
                        <span class="pt-chips">
                            <CivicChip :tone="TONE[petition.state] ?? 'muted'" :icon="ICON[petition.state] ?? 'clock'">{{ words.petition(petition.state) }}</CivicChip>
                            <CivicChip v-if="petition.signed_by_me" tone="ok" icon="check">{{ t('c_civic_leg.pt_you_signed') }}</CivicChip>
                        </span>
                        <SignatureMeter class="pt-meter" :signatures="petition.signatures" :threshold="petition.threshold_count" :pct="petition.pct" compact />
                    </span>
                    <span class="frame-row-end">
                        <Btn v-if="isAssociated"
                             :variant="petition.signed_by_me ? 'secondary' : 'primary'"
                             size="sm"
                             :aria-pressed="petition.signed_by_me ? 'true' : 'false'"
                             :disabled="!petition.signable || signing === petition.id"
                             @click="toggleSignature(petition)">{{ petition.signed_by_me ? t('c_civic_leg.pt_take_back') : t('c_civic.petitions.sign', 'Sign') }}</Btn>
                        <Link :href="petition.href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.pt_open') }}</Link>
                    </span>
                    <span v-if="isAssociated && !petition.signable" class="civ-note pt-full">{{ t('c_civic_leg.pt_frozen') }}</span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="$t('places.no_petitions')" :body="isAssociated ? t('c_civic_leg.pt_empty_can') : t('c_civic_leg.pt_empty_cannot')">
                <Btn v-if="isAssociated && formMeta('F-IND-009')" variant="secondary" size="sm" @click="createOpen = true">{{ t('c_civic_leg.pt_start') }}</Btn>
            </EmptyState>
        </FrameCard>

        <!-- ==================================== who may ================== -->
        <FrameCard v-if="!isAssociated" :title="t('c_civic_leg.pt_who_title')">
            <p>{{ t('c_civic_leg.pt_who_body') }}</p>
            <div class="civ-actions">
                <Link href="/civic/residency" class="btn btn--primary btn--sm">{{ t('c_civic_leg.pt_residency') }}</Link>
            </div>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.pt-row { align-items: flex-start; flex-wrap: wrap; }
.pt-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block-start: var(--space-1); }
.pt-meter { margin-block-start: var(--space-2); }
.pt-full { flex-basis: 100%; }
</style>
