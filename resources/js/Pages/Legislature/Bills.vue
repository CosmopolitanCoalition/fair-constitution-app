<script setup>
/**
 * Legislature/Bills — the bills of one chamber, in the one frame (lane R4b).
 *
 * The path of a bill as one step line · the list of bills as rows (state in words, the
 * law it became, a court challenge) with filters · the introduction form for a seated
 * member: the kind of act and the share it needs, the places it binds (fixed at
 * introduction, checked by the engine), the court that hears disputes, and the setting
 * change path with the live range check (POST /legislatures/{l}/bills/validate — a pure
 * check; a real out-of-range filing is still recorded as a refused entry).
 *
 * Deep link: ?intro=1&setting={key} opens the form as a setting change with the key
 * locked; ?targets_challenge_id= ties the bill to a court challenge it answers.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import DictateButton from '@/Components/Speech/DictateButton.vue';
import { settingLabel } from '@/lib/referenceLabels.js';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    bills: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({ status: [], act_type: [] }) },
    introForm: { type: Object, required: true },
    can: { type: Object, default: () => ({ introduce: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

/* ------------------------------------------------------- words --------- */
const BILL = {
    introduced: () => t('c_civic_frame.bill_introduced'),
    referred: () => t('c_civic_frame.bill_referred'),
    in_committee: () => t('c_civic_frame.bill_in_committee'),
    reported: () => t('c_civic_frame.bill_reported'),
    on_floor: () => t('c_civic_frame.bill_on_floor'),
    passed: () => t('c_civic_frame.bill_passed'),
    enacted: () => t('c_civic_frame.bill_enacted'),
    tabled: () => t('c_civic_frame.bill_tabled'),
    failed: () => t('c_civic_frame.bill_failed'),
    withdrawn: () => t('c_civic_frame.bill_withdrawn'),
};
const billWord = (s) => (Object.prototype.hasOwnProperty.call(BILL, s) ? BILL[s]() : t('c_civic_frame.stage_unknown'));
const BILL_CHIP = {
    introduced: ['info', 'file-text'], referred: ['info', 'arrow-right'], in_committee: ['info', 'users'], reported: ['info', 'check'],
    on_floor: ['warn', 'vote'], passed: ['ok', 'check'], enacted: ['ok', 'check'], tabled: ['muted', 'minus'],
    failed: ['bad', 'x'], withdrawn: ['muted', 'minus'],
};
const chip = (s) => BILL_CHIP[s] ?? ['muted', 'minus'];

/* The kind of act in words; the server label is the fallback for a kind this page does not know. */
const ACT = {
    ordinary: () => t('c_civic_leg.bl_act_ordinary'),
    setting_change: () => t('c_civic_leg.bl_act_setting'),
    supermajority: () => t('c_civic_leg.bl_act_super'),
    dual_supermajority: () => t('c_civic_leg.bl_act_dual'),
};
const ACT_NEEDS = {
    ordinary: () => t('c_civic_leg.bl_needs_ordinary'),
    setting_change: () => t('c_civic_leg.bl_needs_setting'),
    supermajority: () => t('c_civic_leg.bl_needs_super'),
    dual_supermajority: () => t('c_civic_leg.bl_needs_dual'),
};
function actWord(value) {
    if (Object.prototype.hasOwnProperty.call(ACT, value)) return ACT[value]();
    return props.introForm.actTypes?.find((a) => a.value === value)?.label ?? t('c_civic_frame.stage_unknown');
}

/* The path every bill walks, shown once as the step line. */
const PATH = ['introduced', 'referred', 'in_committee', 'reported', 'on_floor', 'passed', 'enacted'];
const pathSteps = computed(() => PATH.map((key) => ({ key, label: billWord(key) })));

/* ----------------------------------------------------------- filters --- */
const statusFilter = ref('');
const typeFilter = ref('');
const filteredBills = computed(() =>
    props.bills.filter(
        (bill) =>
            (!statusFilter.value || bill.status === statusFilter.value) &&
            (!typeFilter.value || bill.act_type === typeFilter.value),
    ),
);

/* ------------------------------------------------------ introduction --- */
const query = new URLSearchParams(typeof window !== 'undefined' ? window.location.search : '');
const presetSetting = query.get('setting');
/* A bill deep-linked from a court challenge carries the challenge id, so the enacted
   bill closes that challenge (ConstitutionalChallengeService::onRemedialEnactment). */
const presetChallenge = query.get('targets_challenge_id');
const introOpen = ref(query.get('intro') === '1' || presetSetting !== null || presetChallenge !== null);

const form = useForm({
    title: '',
    law_text: '',
    act_type: presetSetting ? 'setting_change' : 'ordinary',
    scale: [props.legislature.jurisdiction.id],
    scope_judiciary_id: '',
    targets_setting_key: presetSetting ?? '',
    proposed_value: '',
    targets_challenge_id: presetChallenge ?? '',
});

const isSettingBill = computed(() => form.act_type === 'setting_change');
const settingLocked = presetSetting !== null;

async function openIntro() {
    introOpen.value = true;
    await nextTick();
    document.getElementById('bill-intro')?.scrollIntoView({ block: 'start' });
    document.getElementById('bill-intro')?.querySelector('input, textarea, select')?.focus();
}

/* A cultural institution's recognition: a supermajority chamber decision. The institution
   holds no power, and its record is created only on adoption. */
const culturalOpen = ref(false);
const culturalForm = useForm({ name: '', description: '' });
function submitCultural() {
    culturalForm.post(`/legislatures/${props.legislature.id}/cultural-institutions`, {
        preserveScroll: true,
        onSuccess: () => { culturalForm.reset(); culturalOpen.value = false; },
    });
}

const selectedSetting = computed(() => props.introForm.settingKeys.find((s) => s.key === form.targets_setting_key) ?? null);
const settingName = (key) => settingLabel(key, { translate: (k, fallback) => t(k, fallback) });

/* A court that is still forming is named so, in words; the server's own note is dropped. */
function scopeLabel(option) {
    const base = String(option.label ?? '').replace(/\s*\([^)]*\)\s*$/, '');
    return option.phase ? t('c_civic_leg.bl_court_forming', { name: base }) : base;
}

/* The live range pre-check: a pure check, debounced. */
const preflight = ref(null);
let preflightTimer = null;
watch(
    () => [form.targets_setting_key, form.proposed_value, form.act_type],
    () => {
        preflight.value = null;
        if (!isSettingBill.value || !form.targets_setting_key || form.proposed_value === '') return;
        clearTimeout(preflightTimer);
        preflightTimer = setTimeout(async () => {
            try {
                const response = await fetch(`/legislatures/${props.legislature.id}/bills/validate`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({ setting_key: form.targets_setting_key, value: form.proposed_value }),
                });
                preflight.value = await response.json();
            } catch {
                preflight.value = null;
            }
        }, 350);
    },
);

function submit() {
    form.transform((data) => ({
        ...data,
        form_id: 'F-LEG-003',
        scope_judiciary_id: data.scope_judiciary_id || null,
        targets_setting_key: isSettingBill.value ? data.targets_setting_key : null,
        proposed_value: isSettingBill.value ? data.proposed_value : null,
    }));
    form.post(`/legislatures/${props.legislature.id}/bills`, {
        preserveScroll: true,
        onSuccess: () => form.reset('title', 'law_text', 'proposed_value'),
    });
}

function boundsLabel(bounds) {
    if (!bounds) return t('c_civic_leg.bl_bounds_engine');
    if (bounds.allowed) return t('c_civic_leg.bl_bounds_allowed', { list: listText([].concat(bounds.allowed)) });
    return t('c_civic_leg.bl_bounds_range', { min: bounds.min, max: bounds.max });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_pages.bills.title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.bl_intro') }}</template>
        <template v-if="can.introduce" #actions>
            <Btn variant="primary" @click="openIntro">{{ t('c_legislature_pages.bills.introduce_h2', 'Introduce a bill') }}</Btn>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.bl_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">
            {{ constitutionError }}
            <span class="civ-note">{{ t('c_civic_leg.bl_refused_note') }}</span>
        </Banner>

        <!-- ======================================== the path ============ -->
        <FrameCard :title="t('c_civic_leg.bl_path_title')">
            <CivicSteps :steps="pathSteps" :current="null" :label="t('c_civic_frame.bill_steps_label')" />
            <p class="civ-note frame-card-foot">{{ t('c_civic_leg.bl_path_note') }}</p>
        </FrameCard>

        <!-- ============================================= the list ======= -->
        <FrameCard :title="t('c_civic_leg.bl_list_title')">
            <div v-if="bills.length" class="civ-actions bl-filters">
                <div class="field">
                    <label class="field-label" for="bill-status-filter">{{ t('c_civic_leg.bl_filter_state') }}</label>
                    <select id="bill-status-filter" v-model="statusFilter" class="select">
                        <option value="">{{ t('c_civic_leg.bl_filter_all') }}</option>
                        <option v-for="status in filters.status" :key="status" :value="status">{{ billWord(status) }}</option>
                    </select>
                </div>
                <div class="field">
                    <label class="field-label" for="bill-type-filter">{{ t('c_civic_leg.bl_filter_kind') }}</label>
                    <select id="bill-type-filter" v-model="typeFilter" class="select">
                        <option value="">{{ t('c_civic_leg.bl_filter_all') }}</option>
                        <option v-for="type in filters.act_type" :key="type" :value="type">{{ actWord(type) }}</option>
                    </select>
                </div>
            </div>

            <EmptyState v-if="!bills.length" icon="file-text"
                        :title="t('c_civic_leg.bl_empty_title')"
                        :body="can.introduce ? t('c_civic_leg.bl_empty_member') : t('c_civic_leg.bl_empty_reader')">
                <Btn v-if="can.introduce" variant="secondary" size="sm" @click="openIntro">{{ t('c_legislature_pages.bills.introduce_h2', 'Introduce a bill') }}</Btn>
            </EmptyState>
            <p v-else-if="!filteredBills.length" class="civ-note">{{ t('c_legislature_pages.bills.empty_no_match', 'No bills match the filter.') }}</p>

            <ul v-else class="frame-list" :aria-label="t('c_legislature_pages.bills.table_caption', 'Bills of this chamber')">
                <li v-for="row in filteredBills" :key="row.id" class="frame-row bl-row">
                    <span class="frame-row-main">
                        <Link :href="row.href || `/bills/${row.id}`" class="frame-row-t">{{ row.title }}</Link>
                        <span class="frame-row-s">
                            {{ t('c_civic_leg.bl_by', { name: row.sponsor.name }) }} · {{ actWord(row.act_type) }}
                            <template v-if="row.scale_label"> · {{ t('c_civic_leg.bl_binds', { places: row.scale_label }) }}</template>
                        </span>
                        <span v-if="row.committee" class="frame-row-s">{{ t('c_legislature_pages.bills.committee_row', { name: row.committee.name }) }}</span>
                        <span class="bl-chips">
                            <CivicChip :tone="chip(row.status)[0]" :icon="chip(row.status)[1]">{{ billWord(row.status) }}</CivicChip>
                            <Link v-if="row.enacted_law" :href="row.enacted_law.href" class="bl-chip-link">
                                <CivicChip tone="ok" icon="book-open">{{ t('c_civic_leg.bl_law', { n: row.enacted_law.act_number }) }}</CivicChip>
                            </Link>
                            <Link v-if="row.challenge" :href="row.challenge.href" class="bl-chip-link">
                                <CivicChip :tone="row.challenge.active ? 'warn' : 'muted'" icon="scale">
                                    {{ row.challenge.active ? t('c_civic_leg.bl_challenged_open') : t('c_civic_leg.bl_challenged_closed') }}<template v-if="row.challenge.count > 1"> ({{ row.challenge.count }})</template>
                                </CivicChip>
                            </Link>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <Link :href="row.href || `/bills/${row.id}`" class="btn btn--ghost btn--sm" :aria-label="t('c_civic_leg.bl_open_aria', { title: row.title })">{{ t('c_civic_leg.bl_open') }}</Link>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Lane GF6-B: the guided flow of a bill, beside the introduction. -->
        <FlowLaunchCards surface="legislature.bills.introduce" :subject="'legislature:' + legislature.id" :level="3" />

        <!-- ========================================== introduction ====== -->
        <FrameCard v-if="can.introduce" id="bill-intro" :title="t('c_legislature_pages.bills.introduce_h2', 'Introduce a bill')">
            <p class="civ-note">{{ t('c_civic_leg.bl_intro_note') }}</p>
            <div class="civ-actions frame-card-foot">
                <Btn variant="secondary" size="sm" :aria-expanded="introOpen ? 'true' : 'false'" aria-controls="bill-intro-form" @click="introOpen = !introOpen">
                    {{ introOpen ? t('c_legislature_pages.bills.toggle_hide', 'Hide') : t('c_legislature_pages.bills.toggle_open', 'Open the form') }}
                </Btn>
            </div>

            <div v-if="introOpen && formMeta('F-LEG-003')" id="bill-intro-form" class="frame-card-foot bl-form">
                <FormCard
                    :form="formMeta('F-LEG-003')"
                    :inertia-form="form"
                    :submit-label="t('c_legislature_pages.bills.submit_introduce', 'Introduce bill')"
                    :processing-label="t('c_legislature_pages.bills.processing_introduce', 'Introducing…')"
                    @submit="submit"
                >
                    <p v-if="form.targets_challenge_id" role="status" class="civ-note">
                        {{ t('c_civic_leg.bl_answers_challenge') }}
                        <Link :href="`/constitutional-challenges/${form.targets_challenge_id}`">{{ t('c_civic_leg.bl_open_challenge') }}</Link>
                    </p>

                    <Field :label="t('c_legislature_pages.bills.field_title', 'Title')" :error="form.errors.title" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="form.title" class="field-input" type="text" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>

                    <Field :label="t('c_legislature_pages.bills.field_law_text', 'Law text')" :hint="t('c_civic_leg.bl_hint_text')" :error="form.errors.law_text" required>
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="form.law_text" class="field-input" rows="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                            <DictateButton v-model="form.law_text" :field="t('c_legislature_pages.bills.field_law_text', 'Law text')" />
                        </template>
                    </Field>

                    <Field :label="t('c_civic_leg.bl_field_kind')" :hint="ACT_NEEDS[form.act_type] ? ACT_NEEDS[form.act_type]() : ''" :error="form.errors.act_type">
                        <template #control="{ id }">
                            <select :id="id" v-model="form.act_type" class="select" :disabled="settingLocked">
                                <option v-for="type in introForm.actTypes" :key="type.value" :value="type.value">{{ actWord(type.value) }}</option>
                            </select>
                        </template>
                    </Field>

                    <Field :label="t('c_civic_leg.bl_field_scale')" :hint="t('c_civic_leg.bl_hint_scale')" :error="form.errors.scale">
                        <template #control="{ id }">
                            <select :id="id" v-model="form.scale" class="select" multiple size="4">
                                <option v-for="option in introForm.scaleOptions" :key="option.id" :value="option.id">{{ option.name }}</option>
                            </select>
                        </template>
                    </Field>

                    <Field :label="t('c_civic_leg.bl_field_scope')" :hint="t('c_civic_leg.bl_hint_scope')" :error="form.errors.scope_judiciary_id">
                        <template #control="{ id }">
                            <select :id="id" v-model="form.scope_judiciary_id" class="select">
                                <option value="">{{ t('c_civic_leg.bl_scope_default') }}</option>
                                <option v-for="option in introForm.scopeOptions" :key="option.id" :value="option.id">{{ scopeLabel(option) }}</option>
                            </select>
                        </template>
                    </Field>

                    <!-- A setting change names the setting and the new value, with the live range check. -->
                    <template v-if="isSettingBill">
                        <Field :label="t('c_civic_leg.bl_field_setting')" :hint="settingLocked ? t('c_civic_leg.bl_hint_setting_locked') : t('c_civic_leg.bl_hint_setting')" :error="form.errors.targets_setting_key">
                            <template #control="{ id }">
                                <select :id="id" v-model="form.targets_setting_key" class="select" :disabled="settingLocked">
                                    <option value="">{{ t('c_civic_leg.bl_setting_pick') }}</option>
                                    <option v-for="setting in introForm.settingKeys" :key="setting.key" :value="setting.key">{{ settingName(setting.key) }}</option>
                                </select>
                            </template>
                        </Field>

                        <p v-if="selectedSetting" class="civ-note">
                            {{ t('c_civic_leg.bl_setting_now', { value: selectedSetting.current ?? t('c_civic_leg.bl_inherited') }) }}
                            · {{ boundsLabel(selectedSetting.bounds) }}
                        </p>

                        <Field :label="t('c_legislature_pages.bills.field_proposed_value', 'Proposed value')" :hint="t('c_civic_leg.bl_hint_value')" :error="form.errors.proposed_value ?? form.errors.constitution">
                            <template #control="{ id, invalid, describedBy }">
                                <input :id="id" v-model="form.proposed_value" class="field-input bl-value" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                            </template>
                        </Field>

                        <p v-if="preflight && preflight.ok" role="status"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.bl_in_range') }}</CivicChip></p>
                        <Banner v-else-if="preflight && !preflight.ok" tone="emergency" :title="t('c_civic_leg.bl_out_of_range')">
                            {{ preflight.message }} {{ t('c_civic_leg.bl_out_of_range_body') }}
                        </Banner>
                    </template>
                </FormCard>
            </div>
        </FrameCard>

        <!-- ================================ cultural institution ======== -->
        <FrameCard v-if="can.introduce" :title="t('c_legislature_pages.bills.cultural_h2', 'Recognise a cultural institution')">
            <p class="civ-note">{{ t('c_civic_leg.bl_cultural_note') }}</p>
            <div class="civ-actions frame-card-foot">
                <Btn variant="secondary" size="sm" :aria-expanded="culturalOpen ? 'true' : 'false'" aria-controls="bill-cultural-form" @click="culturalOpen = !culturalOpen">
                    {{ culturalOpen ? t('c_legislature_pages.bills.toggle_hide', 'Hide') : t('c_legislature_pages.bills.toggle_open', 'Open the form') }}
                </Btn>
            </div>
            <div v-if="culturalOpen && formMeta('F-LEG-028')" id="bill-cultural-form" class="frame-card-foot bl-form">
                <FormCard
                    :form="formMeta('F-LEG-028')"
                    :inertia-form="culturalForm"
                    :submit-label="t('c_legislature_pages.bills.submit_cultural', 'Propose recognition')"
                    :processing-label="t('c_legislature_pages.bills.processing_cultural', 'Proposing…')"
                    @submit="submitCultural"
                >
                    <Field :label="t('c_legislature_pages.bills.field_name', 'Name')" :error="culturalForm.errors.name" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="culturalForm.name" class="field-input" :aria-invalid="invalid" :aria-describedby="describedBy" maxlength="200" />
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages.bills.field_description', 'Description (optional)')" :error="culturalForm.errors.description">
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="culturalForm.description" class="field-input" rows="3" :aria-invalid="invalid" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </FormCard>
            </div>
        </FrameCard>

        <!-- A reader sees who may introduce, in words. -->
        <FrameCard v-if="!can.introduce" :title="t('c_legislature_pages.bills.introduction_title', 'Introduction')">
            <p class="civ-note">{{ t('c_civic_leg.bl_who_may') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.bl-filters { margin-block-end: var(--space-3); align-items: flex-end; }
.bl-filters .field { margin: 0; min-inline-size: min(100%, 12rem); }
.bl-row { align-items: flex-start; }
.bl-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); align-items: center; margin-block-start: var(--space-1); }
.bl-chip-link { text-decoration: none; display: inline-flex; min-block-size: var(--frame-target, 2.75rem); align-items: center; }
.bl-form { display: block; }
.bl-value { inline-size: min(100%, 12rem); }
</style>
