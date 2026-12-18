<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Civic/Petitions — the petitions of the viewer's places in the one frame (lane R4).
 *
 * The list is scoped to the viewer's association chain (or the selected place):
 * each row carries the compact SignatureMeter and the revocable Sign toggle. The
 * create form posts the same petition filing as before, with the live threshold
 * preview recomputed per option from props (no request). Creating needs an
 * association; the engine enforces it, the page says so in plain words and links
 * to the residency page. The petition path is drawn with CivicSteps.
 */
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import AdmChip from '@/Components/Ui/AdmChip.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import SignatureMeter from '@/Components/Civic/SignatureMeter.vue';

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

const formMeta = (id) => props.surface.forms?.find((f) => f.id === id);

/* A petition state as a chip: a tone and an icon, and always the word. */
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
const chipOf = (state) => STATE_TONE[state] ?? ['muted', 'minus'];

/* The petition path: the main line only; the two ends that stop a petition show in the note. */
const BRANCHES = ['rejected', 'invalidated'];
const pathSteps = computed(() => props.machine.filter((s) => !BRANCHES.includes(s)).map((key) => ({ key, label: words.petition(key) })));

const mySignatures = computed(() => props.petitions.filter((p) => p.signed_by_me).length);

/* --------------------------------------------- sign / revoke -- */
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

/* -------------------------------------------------- create -- */
const create = useForm({
    title: '',
    law_text: '',
    jurisdiction_id: props.createForm.scaleOptions[0]?.id ?? null,
});

/* LIVE threshold preview — per-option numbers from props, no request. */
const selectedScale = computed(
    () => props.createForm.scaleOptions.find((o) => o.id === create.jurisdiction_id) ?? null,
);

const canCreate = computed(() => props.isAssociated && !!formMeta('F-IND-009'));

function submitCreate() {
    create
        .transform((data) => ({ ...data, form_id: 'F-IND-009', act_type: 'ordinary' }))
        .post('/civic/petitions', {
            preserveScroll: true,
            onSuccess: () => create.reset(),
        });
}
</script>

<template>
    <CivicPage :surface="surface" :title="selectedPlace ? $t('places.petitions_in', { name: selectedPlace.name }) : undefined" :area="t('c_civic_frame.area_civic')">
        <template #intro>
            {{ t('c_civic.petitions.intro', 'Anyone who lives here can draft a law and put it to a vote. Reach the signature threshold, pass an independent check and a constitutionality review, and your proposal goes on the next jurisdiction-wide ballot.') }}
        </template>
        <template #actions>
            <a v-if="canCreate" href="#ra-new-petition" class="btn btn--primary">{{ t('c_civic_frame.ra_pet_start') }}</a>
            <Link v-else href="/civic/residency" class="btn btn--secondary">{{ t('c_civic_frame.ra_pet_say_home') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_pet_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <FrameCard :title="t('c_civic_frame.ra_pet_numbers')">
            <dl class="civ-stats">
                <div><dt>{{ $t('places.petitions_in_view') }}</dt><dd>{{ localeFmt.number(petitions.length) }}</dd></div>
                <div><dt>{{ t('c_civic_frame.ra_pet_threshold') }}</dt><dd>{{ thresholdSetting.pct }}%</dd></div>
                <div><dt>{{ t('c_civic.petitions.stat_signatures', 'your live signatures') }}</dt><dd>{{ localeFmt.number(mySignatures) }}</dd></div>
            </dl>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_pet_threshold_note', { pct: thresholdSetting.pct }) }}</p>
        </FrameCard>

        <!-- The list -->
        <FrameCard :title="t('c_civic.petitions.open_petitions', 'Open petitions')">
            <p class="civ-note">{{ selectedPlace ? $t('places.viewing', { name: selectedPlace.name }) : $t('places.association_view') }}</p>

            <ul v-if="petitions.length" class="frame-list ra-gap">
                <li v-for="petition in petitions" :key="petition.id">
                    <div class="frame-row ra-row">
                        <span class="civ-row-mark" aria-hidden="true"><Icon name="file-text" size="sm" /></span>
                        <span class="frame-row-main">
                            <Link :href="petition.href" class="frame-row-t">{{ petition.title }}</Link>
                            <span class="frame-row-s ra-meta">
                                <AdmChip :level="petition.jurisdiction?.adm_level ?? 0" :label="petition.jurisdiction?.name ?? ''" />
                                <CivicChip :tone="chipOf(petition.state)[0]" :icon="chipOf(petition.state)[1]">{{ words.petition(petition.state) }}</CivicChip>
                            </span>
                            <SignatureMeter
                                class="ra-meter"
                                :signatures="petition.signatures"
                                :threshold="petition.threshold_count"
                                :pct="petition.pct"
                                compact
                            />
                            <span v-if="petition.scale_label || petition.scope_label" class="frame-row-s">
                                {{ t('c_civic.petitions.scale_scope', { scale: petition.scale_label, scope: petition.scope_label }) }}
                            </span>
                        </span>
                        <span class="frame-row-end ra-end">
                            <Btn
                                :variant="petition.signed_by_me ? 'secondary' : 'primary'"
                                :aria-pressed="petition.signed_by_me ? 'true' : 'false'"
                                :disabled="!petition.signable || signing === petition.id"
                                @click="toggleSignature(petition)"
                            >{{ petition.signed_by_me ? t('c_civic.petitions.signed', 'Signed') : t('c_civic.petitions.sign', 'Sign') }}</Btn>
                            <span v-if="!petition.signable" class="civ-note">{{ t('c_civic_frame.ra_pet_frozen') }}</span>
                        </span>
                    </div>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="$t('places.no_petitions')" :body="t('c_civic_frame.ra_pet_none_body')">
                <a v-if="canCreate" href="#ra-new-petition" class="btn btn--secondary">{{ t('c_civic_frame.ra_pet_start') }}</a>
            </EmptyState>

            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_pet_sign_note') }}</p>
        </FrameCard>

        <!-- Create -->
        <FrameCard v-if="canCreate" id="ra-new-petition" :title="t('c_civic_frame.ra_pet_start')">
            <p v-if="selectedPlace" class="civ-note">{{ $t('places.filing_choices') }}</p>
            <form class="civ-form" novalidate @submit.prevent="submitCreate">
                <Field :label="t('c_civic.petitions.title_label', 'Title')" :error="create.errors.title" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input
                            :id="id"
                            v-model="create.title"
                            class="field-input"
                            type="text"
                            :placeholder="t('c_civic.petitions.title_placeholder', 'Short, neutral title for the proposed law')"
                            :aria-invalid="invalid ? 'true' : undefined"
                            :aria-describedby="describedBy"
                        />
                    </template>
                </Field>
                <Field
                    :label="t('c_civic.petitions.law_text_label', 'Law text')"
                    :hint="t('c_civic.petitions.law_text_hint', 'Write the binding text itself, not a summary — this is what voters ratify. It is reviewed for constitutionality before ballot placement.')"
                    :error="create.errors.law_text"
                    required
                >
                    <template #control="{ id, invalid, describedBy }">
                        <textarea
                            :id="id"
                            v-model="create.law_text"
                            class="field-input"
                            rows="5"
                            :aria-invalid="invalid ? 'true' : undefined"
                            :aria-describedby="describedBy"
                        ></textarea>
                    </template>
                </Field>
                <Field
                    :label="t('c_civic_frame.ra_pet_scale_label')"
                    :hint="selectedScale
                        ? t('c_civic.petitions.scale_hint', { count: localeFmt.number(selectedScale.threshold_preview), name: selectedScale.name, population: localeFmt.number(selectedScale.population), pct: selectedScale.threshold_pct })
                        : t('c_civic.petitions.scale_hint_default', 'Threshold preview updates with your selection.')"
                    :error="create.errors.jurisdiction_id"
                >
                    <template #control="{ id }">
                        <select :id="id" v-model="create.jurisdiction_id" class="field-input">
                            <option v-for="option in createForm.scaleOptions" :key="option.id" :value="option.id">
                                {{ t('c_civic.petitions.option', { name: option.name, pop: localeFmt.number(option.population) }) }}
                            </option>
                        </select>
                    </template>
                </Field>
                <p class="civ-note">{{ t('c_civic_frame.ra_pet_create_note') }}</p>
                <p v-if="create.errors.form_id" class="field-error" role="alert">{{ create.errors.form_id }}</p>
                <div class="civ-actions">
                    <Btn type="submit" variant="primary" :disabled="create.processing">
                        {{ t('c_civic.petitions.register', 'Register petition') }}
                    </Btn>
                </div>
            </form>
        </FrameCard>
        <FrameCard v-else :title="t('c_civic_frame.ra_pet_start')">
            <EmptyState icon="map-pin" :title="t('c_civic_frame.ra_pet_who_title')" :body="t('c_civic_frame.ra_pet_who_body')">
                <Link href="/civic/residency" class="btn btn--primary">{{ t('c_civic_frame.ra_pet_say_home') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- The path of a petition -->
        <FrameCard :title="t('c_civic_frame.ra_pet_path')">
            <div class="civ-scroll">
                <CivicSteps :steps="pathSteps" :label="t('c_civic_frame.ra_pet_path')" />
            </div>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_pet_path_note') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-row { flex-wrap: wrap; align-items: flex-start; }
.ra-meta { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ra-meter { margin-block-start: var(--space-2); }
.ra-end { display: flex; flex-direction: column; align-items: flex-end; gap: var(--space-1); }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; flex: 1 1 16rem; }
.civ-scroll :deep(.civ-steps) { min-inline-size: 40rem; }
</style>
