<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import SetupStepper from '@/Components/SetupStepper.vue'
import { csrfFetch } from '@/lib/csrf'
import { fixedText, percentText } from '@/lib/numberText.js';

const { t } = useI18n()

// Setup wizard: minimal chrome (header + footer, no sidebar), wide canvas.
defineOptions({
    // ShellV2 (operator, 2026-08-04). Setup ran on the v1 shell with
    // `chrome: 'minimal'`, which is why it had NO bottom command bar and the
    // OLD dev controls: CmdBar and the Dev* panels are ShellV2 components, so
    // a v1 setup page could never receive either. Menus that cannot work yet
    // are locked by MenuNav while instance.setupComplete is false.
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    step: { type: Number, required: true },
    settings: { type: Object, required: true },
    // Current constitutional defaults — comes from the planet row's
    // constitutional_settings (post-Map-Data) or pending_constitutional_defaults
    // (pre-Map-Data stash) or Fair Constitution Template defaults (fresh wizard).
    // Lets the form display the actual saved state when the operator revisits
    // Step 1 instead of always re-showing 5/9 template defaults.
    constants: {
        type: Object,
        default: () => ({}),
    },
})

// Pull from props.constants with the legacy hardcoded values as final fallback.
const c = props.constants ?? {}

// ── Legislature sizing ──────────────────────────────────────────────
const minSeats   = ref(c.legislature_min_seats   ?? 5)
const maxSeats   = ref(c.legislature_max_seats   ?? 9)
const sizingLaw  = ref(c.legislature_sizing_law  ?? 'cube_root')
// Default line-split method the autoseeder uses when a jurisdiction earns
// more seats than the ceiling allows but has no child subdivisions to group
// (a "childless leaf giant" — its polygon is cut directly).
const autoseedTemplate = ref(c.districting_autoseed_template ?? 'shortest')

// ── Elections ──────────────────────────────────────────────────────
const electionInterval       = ref(c.election_interval_months  ?? 60)
const votingMethod           = ref(c.voting_method             ?? 'stv_droop')
const specialElectionMinDays = ref(c.special_election_min_days ?? 90)
const specialElectionMaxDays = ref(c.special_election_max_days ?? 180)

// ── Governance ─────────────────────────────────────────────────────
const supermajorityN         = ref(c.supermajority_numerator     ?? 2)
const supermajorityD         = ref(c.supermajority_denominator   ?? 3)
const maxDaysBetweenMeetings = ref(c.max_days_between_meetings   ?? 90)
const emergencyPowersMaxDays = ref(c.emergency_powers_max_days   ?? 90)

// ── Appointments & Judiciary ───────────────────────────────────────
const civilAppointmentYears      = ref(c.civil_appointment_years        ?? 10)
const judicialAppointmentYears   = ref(c.judicial_appointment_years     ?? 10)
const judiciaryMinJudgesPerRace  = ref(c.judiciary_min_judges_per_race  ?? 5)
const judiciaryIsElected         = ref(c.judiciary_is_elected           ?? false)

// ── Organizations & Workers ────────────────────────────────────────
const workerRepMinEmployees      = ref(c.worker_rep_min_employees       ?? 100)
const workerRepParityEmployees   = ref(c.worker_rep_parity_employees    ?? 2000)

// ── Residency & Initiative ─────────────────────────────────────────
const residencyConfirmationDays       = ref(c.residency_confirmation_days        ?? 30)
const initiativePetitionThresholdPct  = ref(c.initiative_petition_threshold_pct  ?? 5.00)

// ── Economy ─────────────────────────────────────────────────────────
// The starting economy for the world — these cascade to child
// jurisdictions just like the constitutional defaults above.
const currencyName       = ref(c.currency_name       ?? 'Civic Value Unit')
const currencyCode       = ref(c.currency_code       ?? 'CVU')
const currencySymbol     = ref(c.currency_symbol     ?? 'ç')
const civicStipendFloor  = ref(c.civic_stipend_floor ?? 50)
const stipendBumpCap     = ref(c.stipend_bump_cap    ?? 20)
const payNodeOperator    = ref(c.pay_node_operator   ?? 8)
const paySocialModerator = ref(c.pay_social_moderator ?? 5)
const payOfficeHolder    = ref(c.pay_office_holder   ?? 12)
const stipendInterval    = ref(c.stipend_interval    ?? 'monthly')

const STIPEND_INTERVALS = [
    { id: 'monthly',   label: t('c_setup.step1_constants.interval_monthly', 'Monthly') },
    { id: 'quarterly', label: t('c_setup.step1_constants.interval_quarterly', 'Quarterly') },
    { id: 'per_cycle', label: t('c_setup.step1_constants.interval_per_cycle', 'Per cycle') },
]

// ── Game Mode (WORLD property) ──────────────────────────────────────
// Seeded from the world settings, not the per-jurisdiction constants.
// Selecting a mode saves immediately (own endpoint), independent of the
// constitutional-defaults submit below.
const gameMode       = ref(props.settings.game_mode ?? 'production')
const gameModeSaving = ref(false)
const gameModeError  = ref(null)

const GAME_MODES = [
    {
        id: 'production',
        label: t('c_setup.step1_constants.game_mode_production', 'Production'),
        blurb: t('c_setup.step1_constants.game_mode_production_blurb', 'The world operates strictly within its constitutional constraints. Every role, qualification, and gate is enforced as written.'),
    },
    {
        id: 'sandbox',
        label: t('c_setup.step1_constants.game_mode_sandbox', 'Sandbox / Dev'),
        blurb: t('c_setup.step1_constants.game_mode_sandbox_blurb', 'No constitutional hardening. A dev toolbox can assume any role and manufacture qualifications. For demoing, testing, and building the world before it goes live.'),
    },
]

async function selectGameMode(mode) {
    if (mode === gameMode.value || gameModeSaving.value) return
    const previous = gameMode.value
    gameMode.value = mode // optimistic
    gameModeSaving.value = true
    gameModeError.value = null
    try {
        const res = await csrfFetch('/api/setup/game-mode', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ game_mode: mode }),
        })
        const data = await res.json()
        if (!res.ok) {
            gameMode.value = previous // revert
            gameModeError.value = data.error || data.message || t('c_setup.step1_constants.err_game_mode', 'Could not save game mode.')
            return
        }
        gameMode.value = data.settings?.game_mode ?? mode
    } catch (e) {
        gameMode.value = previous // revert
        gameModeError.value = e.message || t('c_setup.step1_constants.err_game_mode_network', 'Network error saving game mode.')
    } finally {
        gameModeSaving.value = false
    }
}

const submitting = ref(false)
const submitError = ref(null)

const SIZING_LAWS = [
    { id: 'cube_root', label: t('c_setup.step1_constants.sizing_law_cube_root', 'Cube-Root Law: round(population^(1/3))'), enabled: true },
]

// Mirrors SubdivisionAutoseedService::TEMPLATES — the line-split methods for
// a childless giant. 'shortest' is the compactness-preserving default.
const AUTOSEED_TEMPLATES = [
    { id: 'shortest',          label: t('c_setup.step1_constants.autoseed_shortest', 'Shortest split-line: shortest balanced cuts (compact, default)') },
    { id: 'vertical_strips',   label: t('c_setup.step1_constants.autoseed_vertical', 'Vertical strips: north-south cuts') },
    { id: 'horizontal_strips', label: t('c_setup.step1_constants.autoseed_horizontal', 'Horizontal strips: east-west cuts') },
    { id: 'community_cells',   label: t('c_setup.step1_constants.autoseed_cells', 'Community cells: balanced population cells') },
]

const VOTING_METHODS = [
    { id: 'stv_droop', label: t('c_setup.step1_constants.voting_method_stv', 'STV with Droop Quota'), enabled: true },
]

const supermajorityRatio = computed(() => {
    if (!supermajorityD.value) return '0%'
    return percentText((supermajorityN.value / supermajorityD.value) * 100, 1)
})

const supermajorityValid = computed(() =>
    supermajorityD.value >= 2 && (supermajorityN.value / supermajorityD.value) > 0.5
)

const seatsValid = computed(() => minSeats.value >= 1 && maxSeats.value >= minSeats.value)

const specialElectionValid = computed(() =>
    specialElectionMinDays.value >= 1 && specialElectionMaxDays.value >= specialElectionMinDays.value
)

const workerThresholdsValid = computed(() =>
    workerRepMinEmployees.value >= 1 && workerRepParityEmployees.value >= workerRepMinEmployees.value
)

const acceleratedHint = computed(() => {
    if (props.settings.time_mode !== 'accelerated') return null
    const secondsPerYear = props.settings.time_scale_seconds_per_year ?? 31536000
    const totalSeconds = secondsPerYear * (electionInterval.value / 12)
    if (totalSeconds < 60) return t('c_setup.step1_constants.accel_seconds', { n: fixedText(totalSeconds, 0) })
    if (totalSeconds < 3600) return t('c_setup.step1_constants.accel_minutes', { n: fixedText(totalSeconds / 60, 1) })
    if (totalSeconds < 86400) return t('c_setup.step1_constants.accel_hours', { n: fixedText(totalSeconds / 3600, 1) })
    if (totalSeconds < 31536000) return t('c_setup.step1_constants.accel_days', { n: fixedText(totalSeconds / 86400, 1) })
    return t('c_setup.step1_constants.accel_years', { n: fixedText(totalSeconds / 31536000, 1) })
})

const canSubmit = computed(() =>
    supermajorityValid.value &&
    seatsValid.value &&
    specialElectionValid.value &&
    workerThresholdsValid.value &&
    electionInterval.value > 0 &&
    maxDaysBetweenMeetings.value > 0 &&
    emergencyPowersMaxDays.value > 0 &&
    civilAppointmentYears.value > 0 &&
    judicialAppointmentYears.value > 0 &&
    judiciaryMinJudgesPerRace.value >= 1 &&
    residencyConfirmationDays.value > 0 &&
    initiativePetitionThresholdPct.value > 0
)

async function onSubmit() {
    submitting.value = true
    submitError.value = null
    try {
        const res = await csrfFetch('/api/setup/constants', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                legislature_min_seats: minSeats.value,
                legislature_max_seats: maxSeats.value,
                legislature_sizing_law: sizingLaw.value,
                districting_autoseed_template: autoseedTemplate.value,
                election_interval_months: electionInterval.value,
                voting_method: votingMethod.value,
                special_election_min_days: specialElectionMinDays.value,
                special_election_max_days: specialElectionMaxDays.value,
                supermajority_numerator: supermajorityN.value,
                supermajority_denominator: supermajorityD.value,
                max_days_between_meetings: maxDaysBetweenMeetings.value,
                emergency_powers_max_days: emergencyPowersMaxDays.value,
                civil_appointment_years: civilAppointmentYears.value,
                judicial_appointment_years: judicialAppointmentYears.value,
                judiciary_min_judges_per_race: judiciaryMinJudgesPerRace.value,
                judiciary_is_elected: judiciaryIsElected.value,
                worker_rep_min_employees: workerRepMinEmployees.value,
                worker_rep_parity_employees: workerRepParityEmployees.value,
                residency_confirmation_days: residencyConfirmationDays.value,
                initiative_petition_threshold_pct: initiativePetitionThresholdPct.value,
                // Economy defaults — backend now requires these.
                currency_name: currencyName.value,
                currency_code: currencyCode.value,
                currency_symbol: currencySymbol.value,
                civic_stipend_floor: civicStipendFloor.value,
                stipend_bump_cap: stipendBumpCap.value,
                pay_node_operator: payNodeOperator.value,
                pay_social_moderator: paySocialModerator.value,
                pay_office_holder: payOfficeHolder.value,
                stipend_interval: stipendInterval.value,
            }),
        })
        const data = await res.json()
        if (!res.ok) {
            submitError.value = data.error || data.message || t('c_setup.step1_constants.err_submit', 'Submission failed')
            return
        }
        router.visit(data.next || '/setup/step/2')
    } catch (e) {
        submitError.value = e.message || t('c_setup.step1_constants.err_network', 'Network error')
    } finally {
        submitting.value = false
    }
}
</script>

<template>
    <div class="max-w-4xl mx-auto px-6 py-8 w-full">
            <Head :title="t('c_setup.step1_constants.heading', 'Constitution & Economy Defaults')" />
            <SetupStepper :current="1" :completed="settings.setup_step_completed" :steps="settings.ladder" />

            <header class="mt-8 mb-6">
                <h1 class="text-3xl font-bold text-gov-fg mb-2">
                    {{ t('c_setup.step1_constants.heading', 'Constitution & Economy Defaults') }}
                </h1>
                <p class="text-gov-fg-muted text-sm max-w-3xl">
                    {{ t('c_setup.step1_constants.intro', 'You are founding the constitution and its economy now. The values below are the Fair Constitution Template\'s suggested defaults (the "defaults of defaults"), shown as reference. You can depart from them here. After setup, any further amendments must go through valid legislative acts.') }}
                </p>
            </header>

            <!-- Set once, inherited everywhere. -->
            <div class="flex items-start gap-3 bg-status-info/15 border border-status-info rounded-lg p-4 mb-6">
                <div class="text-status-info mt-0.5" data-no-i18n>ℹ</div>
                <p class="text-sm text-gov-fg-strong" v-html="t('c_setup.step1_constants.inherit_note', '<span class=&quot;font-semibold text-gov-fg&quot;>Set once, inherited everywhere.</span> Every constitutional and economic default here seeds each jurisdiction\'s own amendable settings and cascades to new child jurisdictions as they come online, so they don\'t reinvent the wheel. Each jurisdiction can still amend its own values locally once its legitimacy gate activates. The <span class=&quot;font-semibold text-gov-fg&quot;>game mode</span> below is a world-wide property, not per-jurisdiction.')"></p>
            </div>

            <!-- ─────────── Game Mode (WORLD property) ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-1">{{ t('c_setup.step1_constants.game_mode_heading', 'Game Mode') }}</h2>
                <p class="text-sm text-gov-fg-muted mb-4">
                    {{ t('c_setup.step1_constants.game_mode_intro', 'A world-wide setting. Choose how strictly this world enforces its constitution. Saved immediately when you pick.') }}
                </p>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <button
                        v-for="mode in GAME_MODES"
                        :key="mode.id"
                        type="button"
                        :disabled="gameModeSaving"
                        @click="selectGameMode(mode.id)"
                        :class="[
                            'text-start rounded-lg border p-4 transition-colors disabled:opacity-60 disabled:cursor-not-allowed',
                            gameMode === mode.id
                                ? 'border-status-info bg-status-info/15 ring-1 ring-blue-500'
                                : 'border-gov-border-strong bg-gov-surface-2 hover:border-gov-border-strong',
                        ]"
                    >
                        <div class="flex items-center justify-between mb-1">
                            <span class="font-semibold text-gov-fg">{{ mode.label }}</span>
                            <span
                                v-if="gameMode === mode.id"
                                class="text-xs font-semibold text-status-info bg-status-info/15 rounded px-2 py-0.5"
                            >
                                {{ t('c_setup.step1_constants.selected', 'Selected') }}
                            </span>
                        </div>
                        <p class="text-xs text-gov-fg-muted leading-relaxed">{{ mode.blurb }}</p>
                    </button>
                </div>
                <p v-if="gameModeError" class="text-xs text-status-danger mt-3">{{ gameModeError }}</p>
                <p v-else-if="gameModeSaving" class="text-xs text-gov-fg-muted mt-3">{{ t('c_setup.step1_constants.saving', 'Saving…') }}</p>
            </section>

            <!-- ─────────── Legislature ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_legislature', 'Legislature') }}</h2>
                <div class="space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.min_seats_label', 'Minimum seats per legislature') }}
                            </label>
                            <input
                                v-model.number="minSeats" :aria-label="t('c_setup.step1_constants.min_seats_label', 'Minimum seats per legislature')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.min_seats_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>5</span> · Art. II §2')"></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.max_seats_label', 'Maximum seats per legislature') }}
                            </label>
                            <input
                                v-model.number="maxSeats" :aria-label="t('c_setup.step1_constants.max_seats_label', 'Maximum seats per legislature')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.max_seats_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>9</span> (before mandatory subdivision) · Art. II §2')"></p>
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.sizing_law_label', 'Legislature Sizing Law') }}
                        </label>
                        <select
                            v-model="sizingLaw" :aria-label="t('c_setup.step1_constants.sizing_law_label', 'Legislature Sizing Law')"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg"
                        >
                            <option v-for="law in SIZING_LAWS" :key="law.id" :value="law.id" :disabled="!law.enabled">
                                {{ law.label }}
                            </option>
                        </select>
                        <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.sizing_law_hint', 'Total legislature size is computed from population, then clamped to <code class=&quot;text-gov-fg-muted&quot;>[min, max]</code>, then partitioned into districts of size <code class=&quot;text-gov-fg-muted&quot;>[min_seats, max_seats]</code>.')"></p>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.autoseed_label', 'District Auto-Draw Method (undivided areas)') }}
                        </label>
                        <select
                            v-model="autoseedTemplate" :aria-label="t('c_setup.step1_constants.autoseed_label', 'District Auto-Draw Method (undivided areas)')"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg"
                        >
                            <option v-for="t in AUTOSEED_TEMPLATES" :key="t.id" :value="t.id">
                                {{ t.label }}
                            </option>
                        </select>
                        <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.autoseed_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>Shortest split-line</span> · When an area earns more seats than the maximum but has no smaller subdivisions to group, the autoseeder cuts its territory directly using this method. The district mapper can still override per run.')"></p>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.max_days_label', 'Max Days Between Meetings') }}
                        </label>
                        <input
                            v-model.number="maxDaysBetweenMeetings" :aria-label="t('c_setup.step1_constants.max_days_label', 'Max Days Between Meetings')"
                            type="number"
                            min="1"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                        />
                        <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.max_days_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>90</span> days · Art. II §2')"></p>
                    </div>
                </div>
            </section>

            <!-- ─────────── Elections ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_elections', 'Elections') }}</h2>
                <div class="space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.election_interval_label', 'Election Interval (months)') }}
                            </label>
                            <input
                                v-model.number="electionInterval" :aria-label="t('c_setup.step1_constants.election_interval_label', 'Election Interval (months)')"
                                type="number"
                                min="1"
                                max="1200"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1">
                                <span v-html="t('c_setup.step1_constants.election_interval_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>60</span> months (5 years) · Art. II §2')"></span>
                                <span v-if="acceleratedHint" class="block">{{ acceleratedHint }}</span>
                            </p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.voting_method_label', 'Voting Method') }}
                            </label>
                            <select
                                v-model="votingMethod" :aria-label="t('c_setup.step1_constants.voting_method_label', 'Voting Method')"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg"
                            >
                                <option v-for="m in VOTING_METHODS" :key="m.id" :value="m.id" :disabled="!m.enabled">
                                    {{ m.label }}
                                </option>
                            </select>
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.voting_method_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>STV Droop</span> · Art. II §2 · currently the only implemented algorithm.')"></p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.special_min_label', 'Special Election: Min Days After Vacancy') }}
                            </label>
                            <input
                                v-model.number="specialElectionMinDays" :aria-label="t('c_setup.step1_constants.special_min_label', 'Special Election: Min Days After Vacancy')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.special_min_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>90</span> days · Art. II §5')"></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.special_max_label', 'Special Election: Max Days After Vacancy') }}
                            </label>
                            <input
                                v-model.number="specialElectionMaxDays" :aria-label="t('c_setup.step1_constants.special_max_label', 'Special Election: Max Days After Vacancy')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p
                                :class="[
                                    'text-xs mt-1',
                                    specialElectionValid ? 'text-gov-fg-muted' : 'text-status-danger',
                                ]"
                                v-html="t('c_setup.step1_constants.special_max_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>180</span> days · Art. II §5 · must be ≥ min.')"
                            ></p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ─────────── Governance Thresholds ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_governance', 'Governance Thresholds') }}</h2>
                <div class="space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.supermajority_label', 'Supermajority') }}
                            </label>
                            <div class="flex items-center gap-2">
                                <input
                                    v-model.number="supermajorityN" :aria-label="t('c_setup.step1_constants.supermajority_numerator', 'Supermajority numerator')"
                                    type="number"
                                    min="1"
                                    class="w-16 bg-gov-surface-2 border border-gov-border-strong rounded-md px-2 py-2 text-gov-fg text-center"
                                />
                                <span class="text-gov-fg-muted">/</span>
                                <input
                                    v-model.number="supermajorityD" :aria-label="t('c_setup.step1_constants.supermajority_denominator', 'Supermajority denominator')"
                                    type="number"
                                    min="2"
                                    class="w-16 bg-gov-surface-2 border border-gov-border-strong rounded-md px-2 py-2 text-gov-fg text-center"
                                />
                                <span class="text-xs text-gov-fg-muted ms-2">= {{ supermajorityRatio }}</span>
                            </div>
                            <p
                                :class="[
                                    'text-xs mt-1',
                                    supermajorityValid ? 'text-gov-fg-muted' : 'text-status-danger',
                                ]"
                                v-html="t('c_setup.step1_constants.supermajority_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>2/3</span> · Art. VII · must exceed 1/2 (simple majority).')"
                            ></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.emergency_label', 'Emergency Powers Max Duration (days)') }}
                            </label>
                            <input
                                v-model.number="emergencyPowersMaxDays" :aria-label="t('c_setup.step1_constants.emergency_label', 'Emergency Powers Max Duration (days)')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.emergency_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>90</span> days · Art. II §7')"></p>
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.initiative_label', 'Citizen Initiative Petition Threshold (% of population)') }}
                        </label>
                        <input
                            v-model.number="initiativePetitionThresholdPct" :aria-label="t('c_setup.step1_constants.initiative_label', 'Citizen Initiative Petition Threshold (% of population)')"
                            type="number"
                            min="0.01"
                            max="100"
                            step="0.01"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                        />
                        <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.initiative_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>5.00%</span> · Art. II §6')"></p>
                    </div>
                </div>
            </section>

            <!-- ─────────── Appointments & Judiciary ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_judiciary', 'Appointments & Judiciary') }}</h2>
                <div class="space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.civil_term_label', 'Civil Appointment Term (years)') }}
                            </label>
                            <input
                                v-model.number="civilAppointmentYears" :aria-label="t('c_setup.step1_constants.civil_term_label', 'Civil Appointment Term (years)')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.civil_term_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>10</span> years · Art. II §9')"></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.judicial_term_label', 'Judicial Appointment Term (years)') }}
                            </label>
                            <input
                                v-model.number="judicialAppointmentYears" :aria-label="t('c_setup.step1_constants.judicial_term_label', 'Judicial Appointment Term (years)')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.judicial_term_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>10</span> years · Art. IV §4')"></p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.min_judges_label', 'Minimum Judges per Race') }}
                            </label>
                            <input
                                v-model.number="judiciaryMinJudgesPerRace" :aria-label="t('c_setup.step1_constants.min_judges_label', 'Minimum Judges per Race')"
                                type="number"
                                min="1"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.min_judges_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>5</span> · Art. IV §4')"></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.judiciary_method_label', 'Judiciary Selection Method') }}
                            </label>
                            <div class="flex items-center gap-3 mt-2">
                                <label class="flex items-center gap-2 text-sm text-gov-fg-strong">
                                    <input
                                        type="radio"
                                        :value="false"
                                        v-model="judiciaryIsElected"
                                        class="text-blue-500 focus:ring-blue-500"
                                    />
                                    {{ t('c_setup.step1_constants.judiciary_appointed', 'Appointed') }}
                                </label>
                                <label class="flex items-center gap-2 text-sm text-gov-fg-strong">
                                    <input
                                        type="radio"
                                        :value="true"
                                        v-model="judiciaryIsElected"
                                        class="text-blue-500 focus:ring-blue-500"
                                    />
                                    {{ t('c_setup.step1_constants.judiciary_elected', 'Elected') }}
                                </label>
                            </div>
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.judiciary_method_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>Appointed</span> · Art. IV §1')"></p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ─────────── Organizations & Workers ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_orgs', 'Organizations & Workers') }}</h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.worker_min_label', 'Worker Rep: First Seat Threshold (employees)') }}
                        </label>
                        <input
                            v-model.number="workerRepMinEmployees" :aria-label="t('c_setup.step1_constants.worker_min_label', 'Worker Rep: First Seat Threshold (employees)')"
                            type="number"
                            min="1"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                        />
                        <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.worker_min_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>100</span> · Art. III §6')"></p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.worker_parity_label', 'Worker : Shareholder Parity (employees)') }}
                        </label>
                        <input
                            v-model.number="workerRepParityEmployees" :aria-label="t('c_setup.step1_constants.worker_parity_label', 'Worker : Shareholder Parity (employees)')"
                            type="number"
                            min="1"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                        />
                        <p
                            :class="[
                                'text-xs mt-1',
                                workerThresholdsValid ? 'text-gov-fg-muted' : 'text-status-danger',
                            ]"
                            v-html="t('c_setup.step1_constants.worker_parity_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>2000</span> · Art. III §6 · must be ≥ first-seat threshold.')"
                        ></p>
                    </div>
                </div>
            </section>

            <!-- ─────────── Residency ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-4">{{ t('c_setup.step1_constants.section_residency', 'Residency') }}</h2>
                <div>
                    <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                        {{ t('c_setup.step1_constants.residency_label', 'Residency Confirmation Window (days)') }}
                    </label>
                    <input
                        v-model.number="residencyConfirmationDays" :aria-label="t('c_setup.step1_constants.residency_label', 'Residency Confirmation Window (days)')"
                        type="number"
                        min="1"
                        class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                    />
                    <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.residency_hint', 'Default of defaults: <span class=&quot;text-gov-fg-strong&quot;>30</span> days of qualifying GPS pings before residency is confirmed and voting/candidacy rights unlock.')"></p>
                </div>
            </section>

            <!-- ─────────── Economy ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-5">
                <h2 class="text-lg font-semibold text-gov-fg mb-1">{{ t('c_setup.step1_constants.section_economy', 'Economy defaults') }}</h2>
                <p class="text-sm text-gov-fg-muted mb-4">
                    {{ t('c_setup.step1_constants.economy_intro', 'The starting economy for your world. These cascade to child jurisdictions just like the constitutional ones.') }}
                </p>
                <div class="space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.currency_name_label', 'Currency name') }}
                            </label>
                            <input
                                v-model="currencyName" :aria-label="t('c_setup.step1_constants.currency_name_label', 'Currency name')"
                                type="text"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1">{{ t('c_setup.step1_constants.currency_name_hint', 'The abstract unit of account.') }}</p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.currency_symbol_label', 'Currency symbol') }}
                            </label>
                            <input
                                v-model="currencySymbol" :aria-label="t('c_setup.step1_constants.currency_symbol_label', 'Currency symbol')"
                                type="text"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1">{{ t('c_setup.step1_constants.currency_symbol_hint', 'Shown on wallets and the exchange.') }}</p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.currency_code_label', 'Currency code') }}
                            </label>
                            <input
                                v-model="currencyCode" :aria-label="t('c_setup.step1_constants.currency_code_label', 'Currency code')"
                                type="text"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1">{{ t('c_setup.step1_constants.currency_code_hint', 'Short ticker, e.g. CVU.') }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.stipend_floor_label', 'Civic stipend: residency floor') }}
                            </label>
                            <input
                                v-model.number="civicStipendFloor" :aria-label="t('c_setup.step1_constants.stipend_floor_label', 'Civic stipend: residency floor')"
                                type="number"
                                min="0"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.stipend_floor_hint', 'Everyone with active residency receives this. Default: <span class=&quot;text-gov-fg-strong&quot;>50</span>')"></p>
                        </div>
                        <div>
                            <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                {{ t('c_setup.step1_constants.bump_cap_label', 'Stipend bump cap (max stacked)') }}
                            </label>
                            <input
                                v-model.number="stipendBumpCap" :aria-label="t('c_setup.step1_constants.bump_cap_label', 'Stipend bump cap (max stacked)')"
                                type="number"
                                min="0"
                                class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                            />
                            <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.bump_cap_hint', 'The most the role differentials can add. Default: <span class=&quot;text-gov-fg-strong&quot;>20</span>')"></p>
                        </div>
                    </div>

                    <div>
                        <p class="text-sm font-semibold text-gov-fg-strong mb-2">{{ t('c_setup.step1_constants.per_role_pay', 'Per-role pay') }}</p>
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                            <div>
                                <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                    {{ t('c_setup.step1_constants.pay_node_label', 'Node operators') }}
                                </label>
                                <input
                                    v-model.number="payNodeOperator" :aria-label="t('c_setup.step1_constants.pay_node_aria', 'Node operators pay')"
                                    type="number"
                                    min="0"
                                    class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                                />
                                <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.pay_node_hint', 'Civic-duty pay for the people running nodes. Default: <span class=&quot;text-gov-fg-strong&quot;>8</span>')"></p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                    {{ t('c_setup.step1_constants.pay_moderator_label', 'Social moderators') }}
                                </label>
                                <input
                                    v-model.number="paySocialModerator" :aria-label="t('c_setup.step1_constants.pay_moderator_aria', 'Social moderators pay')"
                                    type="number"
                                    min="0"
                                    class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                                />
                                <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.pay_moderator_hint', 'Civic-duty pay for moderators. Default: <span class=&quot;text-gov-fg-strong&quot;>5</span>')"></p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                                    {{ t('c_setup.step1_constants.pay_officer_label', 'Civic office-holders') }}
                                </label>
                                <input
                                    v-model.number="payOfficeHolder" :aria-label="t('c_setup.step1_constants.pay_officer_aria', 'Civic office-holders pay')"
                                    type="number"
                                    min="0"
                                    class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg focus:border-blue-500 focus:outline-none"
                                />
                                <p class="text-xs text-gov-fg-muted mt-1" v-html="t('c_setup.step1_constants.pay_officer_hint', 'Civic-duty pay for elected &amp; appointed officers. Default: <span class=&quot;text-gov-fg-strong&quot;>12</span>')"></p>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-gov-fg-strong mb-1">
                            {{ t('c_setup.step1_constants.stipend_interval_label', 'Stipend interval') }}
                        </label>
                        <select
                            v-model="stipendInterval" :aria-label="t('c_setup.step1_constants.stipend_interval_label', 'Stipend interval')"
                            class="w-full bg-gov-surface-2 border border-gov-border-strong rounded-md px-3 py-2 text-gov-fg"
                        >
                            <option v-for="i in STIPEND_INTERVALS" :key="i.id" :value="i.id">
                                {{ i.label }}
                            </option>
                        </select>
                        <p class="text-xs text-gov-fg-muted mt-1">
                            {{ t('c_setup.step1_constants.stipend_interval_hint', 'How often the economic clock pays out.') }}
                        </p>
                    </div>
                </div>
            </section>

            <!-- ─────────── Submit ─────────── -->
            <section class="bg-gov-surface border border-gov-border rounded-lg p-6">
                <div v-if="submitError" class="text-sm text-status-danger bg-status-danger/15 border border-status-danger rounded p-2 mb-3">
                    {{ submitError }}
                </div>
                <div class="flex justify-between pt-2">
                    <a href="/setup/step/0" class="text-gov-fg-muted hover:text-gov-fg-strong text-sm px-2 py-2">
                        {{ t('c_setup.step1_constants.back', '← Back') }}
                    </a>
                    <button
                        type="button"
                        :disabled="!canSubmit || submitting"
                        @click="onSubmit"
                        class="bg-blue-600 hover:bg-blue-500 disabled:bg-gray-700 disabled:cursor-not-allowed text-white px-5 py-2 rounded-md font-semibold transition-colors"
                    >
                        {{ submitting ? t('c_setup.step1_constants.saving', 'Saving…') : t('c_setup.step1_constants.continue', 'Continue →') }}
                    </button>
                </div>
            </section>
    </div>
</template>
