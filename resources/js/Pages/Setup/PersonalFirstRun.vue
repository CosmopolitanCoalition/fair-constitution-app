<script setup>
/*
 * W-0559, W-0768, W-0772, W-0773 - the personal first run of a new node, stage S1 of the setup flow.
 * Four parts, one per page: language (S1.1), kind (S1.2), account and box (S1.3), finish (S1.4).
 *
 * Prop contract (W-0768): all data arrives through defineProps. The part comes from props.setup.part.
 * Facts about the box and the browser (secure address, box kind, light install) come from
 * props.setup.context. Every save goes through useSetupSubmit, so the rehearsal shows this same
 * page with sample props and saves nothing.
 *
 * Lane R5b: drawn in the first-start pattern inside the frame (Setup/StepFrame). One question on
 * each screen, choice cards for the language and the kind, Back and Continue in the same place on
 * every part. The setup list holds these four steps; each returns to it.
 */
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import AccountFields from '@/Components/Setup/AccountFields.vue'
import StepFrame from '@/Components/Setup/StepFrame.vue'
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue'
import WizardSteps from '@/Components/Wizard/WizardSteps.vue'
import Field from '@/Components/Ui/Field.vue'
import Btn from '@/Components/Ui/Btn.vue'
import Icon from '@/Components/Ui/Icon.vue'
import { useSetupSubmit } from '@/composables/useSetupSubmit'
import { useLocaleFormat } from '@/composables/useLocaleFormat'
// Lane owner-guide (W-0616): the guide for a new node owner, opened beside the first run.
import { OWNER_GUIDE_HREF } from '@/lib/ownerGuide.js'

const { t } = useI18n()
const { number } = useLocaleFormat()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    // App\Support\SetupRun::props: mode, step, part, save_url, next_url, back_url, context, locked.
    setup: { type: Object, required: true },
    step: { type: String, default: null },
    steps: { type: Array, default: () => ['language', 'kind', 'account', 'finish'] },
    // S1.1 language
    locales: { type: Array, default: () => [] },
    locale: { type: String, default: 'en' },
    // S1.2 kind
    node_kind: { type: String, default: 'full' },
    light: { type: Boolean, default: false },
    check: { type: Object, default: null },
    suggest_satellite: { type: Boolean, default: false },
    main_box_url: { type: String, default: null },
    locked: { type: Boolean, default: false },
    satellite_offered: { type: Boolean, default: true },
    // S1.3 account and box
    has_owner: { type: Boolean, default: false },
    owner: { type: Object, default: null },
    node_name: { type: String, default: null },
    links: { type: Object, default: () => ({ available: false, name: null, saved: false, on: false }) },
    sample_person: { type: Object, default: null },
    // S1.4 finish
    kits_on: { type: Array, default: () => [] },
    links_on: { type: Boolean, default: false },
})

const part = computed(() => props.setup?.part || props.step)
const context = computed(() => props.setup?.context || {})
const { busy, error, errors, send } = useSetupSubmit(() => props.setup, t)

// S1.1 - the language. One large tile for each language.
const chosenLocale = ref(props.locale)
const saveLanguage = () => send({ locale: chosenLocale.value }, { reload: true })

// S1.2 - the kind of box. Set once.
const kind = ref(props.node_kind === 'satellite' ? 'satellite' : 'full')
const mainBox = ref(props.main_box_url || '')
const kindLocked = computed(() => props.locked || Boolean(props.setup?.locked))
const linkedOnly = computed(() => props.light || kind.value === 'satellite')
const gb = bytes => (bytes == null ? t('c_personal.fno_unknown') : t('c_personal.fno_gb', { n: number(bytes / 1073741824, { maximumFractionDigits: 1 }) }))
function canRunText(row) {
    if (row.id === 'personal') return t(`c_personal.fno_run_personal_${row.state}`)
    return t(`c_personal.fno_run_${row.id}_${row.state}`, { need: gb(row.need), have: gb(row.have) })
}
const saveKind = () => send({ node_kind: kind.value, main_box_url: kind.value === 'satellite' ? mainBox.value.trim() : null })

// S1.3 - the account half and the box half.
const account = ref({
    name: props.sample_person?.name || '',
    email: props.sample_person?.email || '',
    password: '',
    password_confirmation: '',
    timezone: props.sample_person?.timezone || '',
})
const box = ref({ node_name: props.node_name || '', link_name: props.links?.name || '' })
function saveAccount() {
    const body = { ...box.value }
    if (!props.has_owner) Object.assign(body, account.value)
    return send(body)
}

// The step row. A done step opens again; the address is the first run's or the setup list's.
const at = computed(() => Math.max(0, props.steps.indexOf(part.value)))
const stepRow = computed(() => props.steps.map((s, i) => ({ label: t(`c_personal.frs_step_${s}`), done: i < at.value })))
const personalPath = computed(() => [props.setup?.next_url, props.setup?.back_url].some(u => String(u || '').startsWith('/setup/personal')))
function goStep(i) {
    if (i >= at.value || props.setup?.mode === 'rehearsal') return
    router.visit(personalPath.value ? `/setup/personal/${props.steps[i]}` : `/setup/walk/S1.${i + 1}`)
}
const titles = { language: 'frs_language_title', kind: 'frs_kind_title', account: 'frs_account_title', finish: 'frs_finish_title' }
const title = computed(() => t('c_personal.' + (titles[part.value] || 'frs_finish_title')))
const languageOptions = computed(() => props.locales.map(l => ({ value: l.code, label: l.name })))
const kindOptions = computed(() => [
    { value: 'full', label: t('c_personal.frs_kind_full'), note: t('c_personal.frs_kind_full_note'), icon: 'box', disabled: kindLocked.value },
    ...(props.satellite_offered ? [{ value: 'satellite', label: t('c_personal.frs_kind_satellite'), note: t('c_personal.frs_kind_satellite_note'), icon: 'radio', disabled: kindLocked.value }] : []),
])
const canRunLook = row => (row.state === 'yes' ? 'check' : row.state === 'no' ? 'alert-triangle' : 'minus')

// S1.4 - finish. Setup ends and the browser opens the home page.
const finish = () => send({}, { reload: true })
</script>

<template>
    <StepFrame :title="title" :setup="setup" :error="error || ''">
        <template #lede>
            <template v-if="part === 'language'">{{ t('c_personal.frs_language_intro') }}</template>
            <template v-else-if="part === 'kind'">{{ kindLocked ? t('c_personal.frs_kind_locked') : t('c_personal.frs_kind_once') }}</template>
            <template v-else-if="part === 'finish'">{{ t('c_personal.frs_finish_intro') }}</template>
        </template>

        <WizardSteps :steps="stepRow" :at="at" :label="t('c_personal.fno_steps_label')" @go="goStep" />

        <!-- S1.1 Language -->
        <section v-if="part === 'language'" :aria-label="t('c_personal.frs_language_title')">
            <ChoiceCards v-model="chosenLocale" :options="languageOptions" :label="t('c_personal.frs_language_title')" />
        </section>

        <!-- S1.2 What kind of box is this -->
        <section v-else-if="part === 'kind'" :aria-label="t('c_personal.frs_kind_title')">
            <ChoiceCards v-model="kind" :options="kindOptions" :label="t('c_personal.frs_kind_title')" />
            <div v-if="suggest_satellite && !kindLocked" class="wz-msg"><Icon name="alert-triangle" size="sm" /><p>{{ t('c_personal.frs_kind_suggest') }}</p></div>
            <div v-if="linkedOnly" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.frs_kind_linked') }}</p></div>

            <Field v-if="kind === 'satellite'" :label="t('c_personal.frs_main_box')" :hint="t('c_personal.frs_main_box_note')" :error="errors.main_box_url?.[0]">
                <template #control="{ id, describedBy }"><input :id="id" v-model="mainBox" :aria-describedby="describedBy" type="url" maxlength="255" inputmode="url" autocomplete="off" spellcheck="false" :disabled="kindLocked" class="field-input"></template>
            </Field>

            <!-- One line of the hardware check, the rest in a fold. -->
            <div v-if="check" class="bx-sub">
                <p>{{ t('c_personal.frs_check_line', { cores: check.host.cores ?? t('c_personal.fno_unknown'), count: check.host.cores ?? t('c_personal.fno_unknown'), memory: gb(check.host.memory_total) }) }}</p>
                <details class="bx-more">
                    <summary>{{ t('c_personal.frs_check_details') }}</summary>
                    <dl class="wz-facts">
                        <div><dt>{{ t('c_personal.fno_memory_free') }}</dt><dd>{{ gb(check.host.memory_free) }}</dd></div>
                        <div v-for="disk in check.host.disks" :key="disk.id"><dt>{{ t(`c_personal.fno_disk_${disk.id}`) }}</dt><dd>{{ t('c_personal.fno_disk_free', { free: gb(disk.free), total: gb(disk.total) }) }}</dd></div>
                        <div><dt>{{ t('c_personal.fno_limit_memory') }}</dt><dd>{{ check.container.memory_limit == null ? t('c_personal.fno_no_limit') : gb(check.container.memory_limit) }}</dd></div>
                        <div><dt>{{ t('c_personal.fno_limit_cpu') }}</dt><dd>{{ check.container.cpu_limit == null ? t('c_personal.fno_no_limit') : check.container.cpu_limit }}</dd></div>
                    </dl>
                    <ul class="frame-list">
                        <li v-for="s in check.services" :key="s.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ t(`c_personal.fno_service_${s.id}`) }}</span></span>
                            <span class="frame-chip" :class="s.ok ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="s.ok ? 'check' : 'alert-triangle'" size="sm" />{{ s.ok ? t('c_personal.fno_answers') : t('c_personal.fno_no_answer') }}</span>
                        </li>
                    </ul>
                    <ul class="bx-marks">
                        <li v-for="row in check.can_run" :key="row.id"><Icon :name="canRunLook(row)" size="sm" /><span>{{ canRunText(row) }}</span></li>
                        <li v-if="check.busy === true"><Icon name="alert-triangle" size="sm" /><span>{{ t('c_personal.fno_busy') }}</span></li>
                    </ul>
                </details>
            </div>
        </section>

        <!-- S1.3 Your account and your box -->
        <form v-else-if="part === 'account'" id="frs-account" class="wz-form" @submit.prevent="saveAccount">
            <h2 class="bx-h3">{{ t('c_personal.frs_account_half') }}</h2>
            <template v-if="has_owner">
                <p>{{ t('c_personal.frs_account_set', { name: owner?.name || '' }) }}</p>
                <p v-if="owner?.email" class="frame-row-s">{{ owner.email }}</p>
            </template>
            <template v-else>
                <p class="frame-row-s">{{ t('c_personal.fno_owner_intro') }}</p>
                <AccountFields v-model="account" :errors="errors" />
            </template>
            <!-- A passkey belongs to an account: the line shows only when a person is signed in. -->
            <template v-if="owner">
                <p v-if="context.secure"><a href="/connections/security" target="_blank" rel="noopener">{{ t('c_personal.frs_passkey_add') }}</a></p>
                <p v-else class="frame-row-s">{{ t('c_personal.frs_passkey_later') }}</p>
            </template>

            <h2 class="bx-h3">{{ t('c_personal.frs_box_half') }}</h2>
            <Field :label="t('c_personal.fno_profile_name')" :hint="t('c_personal.fno_profile_name_note')" :error="errors.node_name?.[0]">
                <template #control="{ id, describedBy }"><input :id="id" v-model="box.node_name" :aria-describedby="describedBy" type="text" required maxlength="120" class="field-input"></template>
            </Field>
            <!-- first-run-links (W-0612): the name other boxes see, in the More fold. -->
            <details v-if="links.available" class="bx-more">
                <summary>{{ t('c_personal.frs_more') }}</summary>
                <Field :label="t('c_personal.frl_link_name')" :hint="t('c_personal.frl_link_name_note')" :error="errors.link_name?.[0]">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="box.link_name" :aria-describedby="describedBy" type="text" maxlength="255" autocomplete="off" spellcheck="false" class="field-input"></template>
                </Field>
            </details>
        </form>

        <!-- Lane owner-guide (W-0616): the guide opens in a new tab, so the first run stays open here. -->
        <p class="frame-row-s">
            <a :href="OWNER_GUIDE_HREF" target="_blank" rel="noopener">{{ t('c_personal.ogd_first_run_link') }}</a>.
            {{ t('c_personal.ogd_first_run_hint') }}
        </p>

        <template #next>
            <Btn v-if="part === 'language'" variant="primary" :disabled="busy" @click="saveLanguage">{{ t('c_personal.fno_continue') }}<Icon name="chevron-right" size="sm" /></Btn>
            <template v-else-if="part === 'kind'">
                <Link v-if="kindLocked && setup.next_url" :href="setup.next_url" class="btn btn--primary">{{ t('c_personal.fno_continue') }}<Icon name="chevron-right" size="sm" /></Link>
                <Btn v-else variant="primary" :disabled="busy" @click="saveKind">{{ t('c_personal.fno_continue') }}<Icon name="chevron-right" size="sm" /></Btn>
            </template>
            <Btn v-else-if="part === 'account'" type="submit" form="frs-account" variant="primary" :disabled="busy">{{ t('c_personal.fno_continue') }}<Icon name="chevron-right" size="sm" /></Btn>
            <Btn v-else-if="part === 'finish'" variant="primary" :disabled="busy" @click="finish">{{ t('c_personal.frs_finish_button') }}</Btn>
        </template>
    </StepFrame>
</template>
