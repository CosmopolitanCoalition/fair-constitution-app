<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/EmergencyPowers — emergency powers, in the one frame (lane R4b).
 *
 * Each power in force: its clock as a clear countdown in words (day, days left, the end
 * date; it ends by itself, nothing rolls over), its path as a step line, the cause, area
 * and methods, the renewal (a fresh two-thirds vote, only inside the renewal window) and
 * court review (any resident asks a court through a constitutional challenge) · the open
 * votes · the invocation form (two causes only; the length is checked before any vote) ·
 * the rails no emergency can cross · the ended powers.
 */
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, useForm, usePage } from '@inertiajs/vue3';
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
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import { legWords } from '@/Components/Community/legWords.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const lw = legWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    pending: { type: Array, default: () => [] },
    active: { type: Array, default: () => [] },
    expired: { type: Array, default: () => [] },
    invokeForm: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);
const bicameral = computed(() => props.legislature.mode === 'bicameral');
const placeName = computed(() => props.legislature.jurisdiction?.name ?? props.legislature.name);

/* The two causes, and only these two. */
const CAUSE = {
    natural_disaster: () => t('c_legislature_pages.emergency_powers.cause_natural_disaster', 'Natural disaster'),
    actual_invasion: () => t('c_legislature_pages.emergency_powers.cause_actual_invasion', 'Actual invasion'),
};
const causeWord = (c) => (CAUSE[c] ? CAUSE[c]() : t('c_civic_frame.stage_unknown'));
const causeOptions = computed(() => props.invokeForm.causes.map((cause) => ({ value: cause, label: causeWord(cause) })));

/* The path of a power: adopted, in force, ended. A court can stop it on the way. */
function powerSteps(power) {
    const steps = [
        { key: 'adopted', label: t('c_civic_leg.em_step_adopted') },
        { key: 'active', label: lw.emergency(power.status === 'renewed' ? 'renewed' : 'active') },
        { key: 'expired', label: lw.emergency('expired') },
    ];
    if (power.status === 'under_review' || power.status === 'narrowed') {
        steps.splice(2, 0, { key: power.status, label: lw.emergency(power.status) });
    }
    return steps;
}
const stepNow = (power) => (power.status === 'renewed' ? 'active' : power.status);
const daysLeft = (power) => Math.max(0, power.max_days - power.day);

/* ----------------------------------------------------- invoke ---------- */
const invokeOpen = ref(false);
const invoke = useForm({
    cause: 'natural_disaster',
    label: '',
    duration_days: 30,
    area_jurisdiction_id: props.invokeForm.areaOptions[0]?.id ?? null,
    methods: '',
});

/* The length check shows inline; the engine is the guard and refuses a direct filing above the ceiling. */
const durationError = computed(() => {
    const n = Number(invoke.duration_days);
    if (Number.isFinite(n) && (n < 1 || n > props.invokeForm.maxDays)) {
        return t('c_civic_leg.em_duration_error', { max: props.invokeForm.maxDays });
    }
    return invoke.errors.duration_days ?? constitutionError.value ?? null;
});

function submitInvoke() {
    invoke
        .transform((data) => ({ ...data, form_id: 'F-LEG-024', duration_days: Number(data.duration_days) }))
        .post(props.urls.invoke, {
            preserveScroll: true,
            onSuccess: () => { invoke.reset(); invokeOpen.value = false; },
        });
}

/* ------------------------------------------------------ renew ---------- */
const renewTarget = ref(null);
const renewForm = useForm({ extension_days: 30 });
function submitRenew(power) {
    renewForm
        .transform((data) => ({ ...data, form_id: 'F-LEG-025', extension_days: Number(data.extension_days) }))
        .post(power.renew_url, {
            preserveScroll: true,
            onSuccess: () => {
                renewForm.reset();
                renewTarget.value = null;
            },
        });
}

/* ------------------------------------------------------------- casting -- */
const casting = ref(null);
function cast(row, { value, explanation }) {
    casting.value = row.id;
    router.post(row.vote.cast_url, { value, explanation }, {
        preserveScroll: true,
        onFinish: () => {
            casting.value = null;
        },
    });
}

function fmtDate(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.date(new Date(iso));
    } catch {
        return iso;
    }
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_pages.emergency_powers.title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.em_intro', { max: invokeForm.maxDays }) }}</template>
        <template v-if="can.invoke" #actions>
            <Btn variant="secondary" :aria-expanded="invokeOpen ? 'true' : 'false'" aria-controls="em-invoke" @click="invokeOpen = !invokeOpen">{{ t('c_civic_leg.em_invoke') }}</Btn>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.em_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ==================================== powers in force ========== -->
        <template v-if="active.length">
            <FrameCard v-for="power in active" :key="power.id" :title="t('c_legislature_pages.emergency_powers.active_title', { label: power.label })">
                <!-- The clock: a countdown in words. -->
                <div class="em-clock" role="timer" :aria-label="t('c_civic_leg.em_clock_aria', { left: daysLeft(power), date: fmtDate(power.expires_at) })">
                    <span class="em-clock-mark" aria-hidden="true"><Icon name="clock" /></span>
                    <span class="em-clock-main">
                        <span class="em-clock-big">{{ t('c_civic_leg.em_days_left', { n: daysLeft(power) }, daysLeft(power)) }}</span>
                        <span class="em-clock-line">{{ t('c_civic_leg.em_day_of', { day: power.day, max: power.max_days }) }}</span>
                        <span class="em-clock-line">{{ t('c_civic_leg.em_ends_on', { date: fmtDate(power.expires_at) }) }}</span>
                    </span>
                </div>
                <ThresholdMeter :value="power.day" :max="power.max_days" :threshold="power.max_days" :label="t('c_civic_leg.em_meter_label')">
                    {{ t('c_civic_leg.em_day_of', { day: power.day, max: power.max_days }) }}
                    <template #note>{{ t('c_civic_leg.em_ceiling', { max: invokeForm.maxDays }) }}</template>
                </ThresholdMeter>

                <div class="frame-card-foot em-block">
                    <CivicSteps :steps="powerSteps(power)" :current="stepNow(power)" :label="t('c_civic_leg.em_steps_label')" />
                </div>

                <dl class="civ-facts frame-card-foot">
                    <dt>{{ t('c_civic_leg.em_cause') }}</dt><dd>{{ causeWord(power.cause) }}</dd>
                    <dt>{{ t('c_civic_leg.em_area') }}</dt>
                    <dd><a v-if="power.area.geom_href" :href="power.area.geom_href">{{ power.area.label }}</a><template v-else>{{ power.area.label }}</template></dd>
                    <dt>{{ t('c_civic_leg.em_methods') }}</dt><dd>{{ power.methods }}</dd>
                </dl>

                <details v-if="power.invoke_vote" class="frame-card-foot em-block">
                    <summary class="em-summary">{{ t('c_civic_leg.em_invoke_record') }}</summary>
                    <VoteTally v-bind="power.invoke_vote" basis="Art. II §7" />
                </details>

                <!-- Renewal -->
                <h3 class="civ-section-title frame-card-foot">{{ t('c_legislature_pages.emergency_powers.renewal', 'Renewal') }}</h3>
                <p>
                    <CivicChip :tone="power.renewal_window.open_now ? 'warn' : 'muted'" icon="clock">
                        {{ power.renewal_window.open_now ? t('c_civic_leg.em_renew_open') : t('c_civic_leg.em_renew_opens', { date: fmtDate(power.renewal_window.opens_at) }) }}
                    </CivicChip>
                </p>
                <p class="civ-note">{{ t('c_civic_leg.em_renew_rule', { max: invokeForm.maxDays }) }}</p>
                <ul v-if="power.renewals.length" class="frame-list">
                    <li v-for="(renewal, ri) in power.renewals" :key="ri" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.em_renewed_by', { days: renewal.extension_days }) }}</span><span class="frame-row-s">{{ renewal.vote_summary }}</span></span>
                    </li>
                </ul>
                <div v-if="can.renew" class="civ-actions frame-card-foot">
                    <Btn variant="secondary" size="sm" :disabled="!power.renewal_window.open_now" :aria-expanded="renewTarget === power.id ? 'true' : 'false'" @click="renewTarget = renewTarget === power.id ? null : power.id">{{ t('c_civic_leg.em_renew') }}</Btn>
                    <span v-if="!power.renewal_window.open_now" class="civ-note">{{ t('c_civic_leg.em_renew_wait', { date: fmtDate(power.renewal_window.opens_at) }) }}</span>
                </div>
                <p v-else class="civ-note">{{ t('c_civic_leg.em_who_renews') }}</p>
                <div v-if="renewTarget === power.id" class="civ-form frame-card-foot">
                    <Field :label="t('c_legislature_pages.emergency_powers.extension_label', 'Extension (days)')" :hint="t('c_civic_leg.em_extension_hint', { max: invokeForm.maxDays })" :error="renewForm.errors.extension_days" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="renewForm.extension_days" class="field-input em-num" type="number" min="1" :max="invokeForm.maxDays" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <Btn variant="primary" size="sm" :disabled="renewForm.processing" @click="submitRenew(power)">{{ t('c_legislature_pages.emergency_powers.put_renewal', 'Put renewal to a vote') }}</Btn>
                    </div>
                </div>

                <!-- Court review -->
                <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_leg.em_review_title') }}</h3>
                <p>
                    <CivicChip :tone="power.judicial_review === 'pending' ? 'warn' : 'muted'" icon="scale">
                        {{ power.judicial_review === 'pending' ? t('c_legislature_pages.emergency_powers.review_pending', 'Review pending') : t('c_legislature_pages.emergency_powers.review_none', 'No review in progress') }}
                    </CivicChip>
                </p>
                <div class="civ-actions">
                    <span class="civ-note">{{ t('c_civic_leg.em_review_note') }}</span>
                    <a href="/constitutional-challenges" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.em_review_ask') }}</a>
                </div>
            </FrameCard>
        </template>
        <FrameCard v-else :title="t('c_civic_leg.em_none_title')">
            <EmptyState icon="check"
                        :title="t('c_legislature_pages.emergency_powers.no_active', 'No active emergency powers')"
                        :body="expired.length ? t('c_civic_leg.em_none_body_past', { name: placeName }) : t('c_civic_leg.em_none_body_never', { name: placeName })" />
        </FrameCard>

        <!-- ==================================== open votes =============== -->
        <FrameCard v-if="pending.length" :title="t('c_civic_leg.em_pending_title')">
            <ul class="frame-list">
                <li v-for="row in pending" :key="row.id" class="frame-row em-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.label }}</span>
                        <span class="frame-row-s">{{ row.summary }}</span>
                        <span v-if="row.vote" class="em-vote">
                            <VoteTally v-bind="row.vote.tally" basis="Art. II §7" :can-cast="can.invoke && row.vote.open && !row.vote.my_cast" :casting="casting === row.id" @cast="cast(row, $event)" />
                            <span v-if="row.vote.my_cast"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.cm_cast_recorded') }}</CivicChip></span>
                            <span v-else-if="!can.invoke" class="civ-note">{{ t('c_civic_leg.rf_who_votes') }}</span>
                            <details v-if="row.vote.casts.length">
                                <summary class="em-summary">{{ t('c_legislature_pages.emergency_powers.published_casts', { count: row.vote.casts.length }) }}</summary>
                                <div class="civ-scroll"><VoteCastList :casts="row.vote.casts" :group-by-kind="bicameral" /></div>
                            </details>
                        </span>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Lane GF9: declare an emergency with a guide, or practise it on a sample first. -->
        <FlowLaunchCards surface="legislature.emergency-powers.declare" :subject="'legislature:' + legislature.id" :level="3" />
        <!-- ==================================== invoke =================== -->
        <div v-if="can.invoke && invokeOpen && formMeta('F-LEG-024')" id="em-invoke">
            <FormCard :form="formMeta('F-LEG-024')" :inertia-form="invoke" :submit-label="t('c_legislature_pages.emergency_powers.put_invocation', 'Put invocation to a vote')" @submit="submitInvoke">
                <p class="civ-note">{{ t('c_civic_leg.em_invoke_note', { need: legislature.supermajority, serving: legislature.serving }) }}</p>
                <div class="civ-split">
                    <RadioGroup v-model="invoke.cause" :label="t('c_civic_leg.em_cause_label')" :options="causeOptions" />
                    <Field :label="t('c_legislature_pages.emergency_powers.duration_label', 'Duration (days)')" :hint="t('c_civic_leg.em_duration_hint', { max: invokeForm.maxDays })" :error="durationError" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="invoke.duration_days" class="field-input em-num" type="number" min="1" :max="invokeForm.maxDays" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>
                <p class="civ-note">{{ t('c_legislature_pages.emergency_powers.no_other_cause', 'No other cause exists. Economic, political, or public-order rationales are rejected pre-vote.') }}</p>
                <Field :label="t('c_legislature_pages.emergency_powers.name_label', 'Name the emergency')" :error="invoke.errors.label" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="invoke.label" class="field-input" type="text" :placeholder="t('c_legislature_pages.emergency_powers.name_placeholder', 'e.g. River Ausa flooding')" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <div class="civ-split">
                    <Field :label="t('c_legislature_pages.emergency_powers.area_label', 'Area')" :hint="t('c_civic_leg.em_area_hint')" :error="invoke.errors.area_jurisdiction_id">
                        <template #control="{ id }">
                            <select :id="id" v-model="invoke.area_jurisdiction_id" class="select">
                                <option v-for="area in invokeForm.areaOptions" :key="area.id" :value="area.id">{{ area.name }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages.emergency_powers.methods_label', 'Methods')" :hint="t('c_civic_leg.em_methods_hint')" :error="invoke.errors.methods" required>
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="invoke.methods" class="field-input" rows="2" :placeholder="t('c_legislature_pages.emergency_powers.methods_placeholder', 'e.g. evacuation orders, shelter requisition, debris-clearance contracting')" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                        </template>
                    </Field>
                </div>
            </FormCard>
        </div>
        <p v-if="!can.invoke" class="civ-note">{{ t('c_civic_leg.em_who_invokes') }}</p>

        <!-- ==================================== the rails ================ -->
        <FrameCard :title="t('c_legislature_pages.emergency_powers.rails_title', 'The hard rails')">
            <ul class="frame-list">
                <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.em_rail_civic') }}</span></span></li>
                <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="clock" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.em_rail_expiry', { max: invokeForm.maxDays }) }}</span></span></li>
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="list-checks" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.em_rail_first') }}</span></span>
                    <span class="frame-row-end"><a :href="`/legislatures/${legislature.id}/session`" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.em_session') }}</a></span>
                </li>
                <li class="frame-row"><span class="civ-row-mark" aria-hidden="true"><Icon name="scale" size="sm" /></span><span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.em_rail_review') }}</span></span></li>
            </ul>
        </FrameCard>

        <!-- ==================================== ended powers ============= -->
        <FrameCard v-if="expired.length" :title="t('c_civic_leg.em_ended_title')">
            <ul class="frame-list">
                <li v-for="row in expired" :key="row.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.label }}</span>
                        <span class="frame-row-s">{{ t('c_civic_leg.em_ended_on', { date: fmtDate(row.expired_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="row.status === 'struck' ? 'warn' : 'muted'" :icon="row.status === 'struck' ? 'scale' : 'check'">{{ lw.emergency(row.status) }}</CivicChip>
                        <a v-if="row.record_href" :href="row.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.cd_record') }}</a>
                    </span>
                </li>
            </ul>
            <p class="civ-note frame-card-foot">{{ t('c_civic_leg.em_ended_note') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.em-clock { display: flex; gap: var(--space-3); align-items: center; padding: var(--space-3); margin-block-end: var(--space-3);
  border: 2px solid var(--status-warning); border-radius: var(--radius-lg); background: color-mix(in oklch, var(--status-warning) 10%, var(--gov-surface)); }
.em-clock-mark { inline-size: 3rem; block-size: 3rem; border-radius: var(--radius-full); display: grid; place-items: center; flex: none;
  background: var(--gov-surface); color: var(--gov-fg); border: 2px solid var(--status-warning); }
.em-clock-main { display: flex; flex-direction: column; min-inline-size: 0; }
.em-clock-big { font-size: var(--text-2xl); font-weight: 700; line-height: 1.15; overflow-wrap: anywhere; }
.em-clock-line { color: var(--gov-fg); overflow-wrap: anywhere; }
.em-block { display: block; }
.em-row { align-items: flex-start; }
.em-vote { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-2); min-inline-size: 0; }
.em-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.em-num { inline-size: min(100%, 8rem); }
</style>
