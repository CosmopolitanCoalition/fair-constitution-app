<script setup>
/*
 * W-0559, W-0768, W-0772, W-0773 - the personal first run of a new node, stage S1 of the setup flow.
 * Four parts, one per page: language (S1.1), kind (S1.2), account and box (S1.3), finish (S1.4).
 *
 * Prop contract (W-0768): all data arrives through defineProps. The part comes from props.setup.part.
 * Facts about the box and the browser (secure address, box kind, light install) come from
 * props.setup.context. Every save goes through useSetupSubmit, so the rehearsal shows this same
 * page with sample props and saves nothing.
 */
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import AccountFields from '@/Components/Setup/AccountFields.vue'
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

// S1.4 - finish. Setup ends and the browser opens the home page.
const finish = () => send({}, { reload: true })
</script>

<template>
    <div class="max-w-3xl mx-auto px-6 py-12 w-full">
        <ol class="flex flex-wrap gap-2 mb-8 text-sm" :aria-label="t('c_personal.fno_steps_label')">
            <li v-for="(s, i) in steps" :key="s"
                class="px-3 py-1 rounded-full border"
                :class="s === part ? 'border-emerald-600 text-status-success' : 'border-gov-border text-gov-fg-subtle'"
                :aria-current="s === part ? 'step' : undefined">
                {{ i + 1 }}. {{ t(`c_personal.frs_step_${s}`) }}
            </li>
        </ol>

        <!-- Lane owner-guide (W-0616): the guide opens in a new tab, so the first run stays open here. -->
        <p class="mb-6 text-sm text-gov-fg-muted">
            <a :href="OWNER_GUIDE_HREF" target="_blank" rel="noopener" class="text-status-success underline">{{ t('c_personal.ogd_first_run_link') }}</a>
            <span class="block text-gov-fg-subtle">{{ t('c_personal.ogd_first_run_hint') }}</span>
        </p>

        <div v-if="error" role="alert" class="mb-6 text-status-danger">{{ error }}</div>

        <!-- S1.1 Language -->
        <section v-if="part === 'language'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_personal.frs_language_title') }}</h1>
            <p class="text-gov-fg-muted mb-6">{{ t('c_personal.frs_language_intro') }}</p>
            <div class="grid grid-cols-2 md:grid-cols-3 gap-3" role="radiogroup" :aria-label="t('c_personal.frs_language_title')">
                <button v-for="l in locales" :key="l.code" type="button" role="radio" :lang="l.code"
                    :aria-checked="chosenLocale === l.code ? 'true' : 'false'" @click="chosenLocale = l.code"
                    class="min-h-14 text-left text-lg bg-gov-surface border rounded-xl px-4 py-3 transition-colors"
                    :class="chosenLocale === l.code ? 'border-emerald-600 text-gov-fg' : 'border-gov-border text-gov-fg-strong hover:border-gov-border-strong'">
                    {{ l.name }}
                </button>
            </div>
            <button type="button" :disabled="busy" @click="saveLanguage"
                class="mt-8 min-h-14 px-8 text-lg bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                {{ t('c_personal.fno_continue') }}
            </button>
        </section>

        <!-- S1.2 What kind of box is this -->
        <section v-else-if="part === 'kind'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_personal.frs_kind_title') }}</h1>
            <p v-if="kindLocked" class="text-gov-fg-muted mb-6">{{ t('c_personal.frs_kind_locked') }}</p>
            <p v-else class="text-gov-fg-muted mb-6">{{ t('c_personal.frs_kind_once') }}</p>

            <div class="grid md:grid-cols-2 gap-4" role="radiogroup" :aria-label="t('c_personal.frs_kind_title')">
                <button type="button" role="radio" :aria-checked="kind === 'full' ? 'true' : 'false'" :disabled="kindLocked"
                    @click="kind = 'full'"
                    class="min-h-32 text-left bg-gov-surface border rounded-xl p-6 transition-colors disabled:cursor-default"
                    :class="kind === 'full' ? 'border-emerald-600' : 'border-gov-border hover:border-gov-border-strong'">
                    <span class="block text-gov-fg text-lg font-semibold mb-1">{{ t('c_personal.frs_kind_full') }}</span>
                    <span class="block text-gov-fg-muted">{{ t('c_personal.frs_kind_full_note') }}</span>
                </button>
                <button v-if="satellite_offered" type="button" role="radio" :aria-checked="kind === 'satellite' ? 'true' : 'false'"
                    :disabled="kindLocked" @click="kind = 'satellite'"
                    class="min-h-32 text-left bg-gov-surface border rounded-xl p-6 transition-colors disabled:cursor-default"
                    :class="kind === 'satellite' ? 'border-emerald-600' : 'border-gov-border hover:border-gov-border-strong'">
                    <span class="block text-gov-fg text-lg font-semibold mb-1">{{ t('c_personal.frs_kind_satellite') }}</span>
                    <span class="block text-gov-fg-muted">{{ t('c_personal.frs_kind_satellite_note') }}</span>
                </button>
            </div>

            <p v-if="suggest_satellite && !kindLocked" class="mt-4 text-status-warning">{{ t('c_personal.frs_kind_suggest') }}</p>
            <p v-if="linkedOnly" class="mt-4 text-status-info">{{ t('c_personal.frs_kind_linked') }}</p>

            <label v-if="kind === 'satellite'" class="block mt-6">
                <span class="block text-gov-fg-strong mb-1">{{ t('c_personal.frs_main_box') }}</span>
                <input v-model="mainBox" type="url" maxlength="255" inputmode="url" autocomplete="off" spellcheck="false" :disabled="kindLocked"
                    class="w-full bg-gov-surface-2 border border-gov-border rounded px-4 py-3 text-lg text-gov-fg" />
                <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_personal.frs_main_box_note') }}</span>
                <span v-if="errors.main_box_url" class="block text-sm text-status-danger mt-1">{{ errors.main_box_url[0] }}</span>
            </label>

            <!-- One line of the hardware check, the rest in a fold. -->
            <div v-if="check" class="mt-6 bg-gov-surface border border-gov-border rounded-xl p-5">
                <p class="text-gov-fg-strong">{{ t('c_personal.frs_check_line', { cores: check.host.cores ?? t('c_personal.fno_unknown'), memory: gb(check.host.memory_total) }) }}</p>
                <details class="mt-3">
                    <summary class="cursor-pointer text-status-success min-h-11 flex items-center">{{ t('c_personal.frs_check_details') }}</summary>
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm mt-3">
                        <dt class="text-gov-fg-muted">{{ t('c_personal.fno_memory_free') }}</dt>
                        <dd class="text-gov-fg">{{ gb(check.host.memory_free) }}</dd>
                        <template v-for="disk in check.host.disks" :key="disk.id">
                            <dt class="text-gov-fg-muted">{{ t(`c_personal.fno_disk_${disk.id}`) }}</dt>
                            <dd class="text-gov-fg">{{ t('c_personal.fno_disk_free', { free: gb(disk.free), total: gb(disk.total) }) }}</dd>
                        </template>
                        <dt class="text-gov-fg-muted">{{ t('c_personal.fno_limit_memory') }}</dt>
                        <dd class="text-gov-fg">{{ check.container.memory_limit == null ? t('c_personal.fno_no_limit') : gb(check.container.memory_limit) }}</dd>
                        <dt class="text-gov-fg-muted">{{ t('c_personal.fno_limit_cpu') }}</dt>
                        <dd class="text-gov-fg">{{ check.container.cpu_limit == null ? t('c_personal.fno_no_limit') : check.container.cpu_limit }}</dd>
                    </dl>
                    <ul class="space-y-1 text-sm mt-3">
                        <li v-for="s in check.services" :key="s.id" class="flex justify-between">
                            <span class="text-gov-fg-strong">{{ t(`c_personal.fno_service_${s.id}`) }}</span>
                            <span :class="s.ok ? 'text-status-success' : 'text-status-danger'">{{ s.ok ? t('c_personal.fno_answers') : t('c_personal.fno_no_answer') }}</span>
                        </li>
                    </ul>
                    <ul class="space-y-2 text-sm mt-3">
                        <li v-for="row in check.can_run" :key="row.id"
                            :class="row.state === 'yes' ? 'text-status-success' : (row.state === 'no' ? 'text-status-warning' : 'text-gov-fg-strong')">
                            {{ canRunText(row) }}
                        </li>
                        <li v-if="check.busy === true" class="text-status-warning">{{ t('c_personal.fno_busy') }}</li>
                    </ul>
                </details>
            </div>

            <div class="mt-8 flex flex-wrap gap-3">
                <Link v-if="setup.back_url" :href="setup.back_url" class="min-h-14 px-6 flex items-center border border-gov-border-strong text-gov-fg-strong rounded-md">{{ t('c_personal.fno_back') }}</Link>
                <Link v-if="kindLocked && setup.next_url" :href="setup.next_url"
                    class="min-h-14 px-8 flex items-center text-lg bg-emerald-600 hover:bg-emerald-500 text-white rounded-md">{{ t('c_personal.fno_continue') }}</Link>
                <button v-else type="button" :disabled="busy" @click="saveKind"
                    class="min-h-14 px-8 text-lg bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                    {{ t('c_personal.fno_continue') }}
                </button>
            </div>
        </section>

        <!-- S1.3 Your account and your box -->
        <section v-else-if="part === 'account'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-6">{{ t('c_personal.frs_account_title') }}</h1>
            <form class="space-y-8" @submit.prevent="saveAccount">
                <div>
                    <h2 class="text-lg text-gov-fg font-semibold mb-1">{{ t('c_personal.frs_account_half') }}</h2>
                    <template v-if="has_owner">
                        <p class="text-gov-fg-strong">{{ t('c_personal.frs_account_set', { name: owner?.name || '' }) }}</p>
                        <p v-if="owner?.email" class="text-gov-fg-subtle">{{ owner.email }}</p>
                    </template>
                    <template v-else>
                        <p class="text-gov-fg-muted mb-4">{{ t('c_personal.fno_owner_intro') }}</p>
                        <AccountFields v-model="account" :errors="errors" />
                    </template>
                    <!-- A passkey belongs to an account: the line shows only when a person is signed in. -->
                    <template v-if="owner">
                        <p v-if="context.secure" class="mt-3">
                            <a href="/connections/security" target="_blank" rel="noopener" class="text-status-success underline">{{ t('c_personal.frs_passkey_add') }}</a>
                        </p>
                        <p v-else class="mt-3 text-sm text-gov-fg-subtle">{{ t('c_personal.frs_passkey_later') }}</p>
                    </template>
                </div>

                <div>
                    <h2 class="text-lg text-gov-fg font-semibold mb-3">{{ t('c_personal.frs_box_half') }}</h2>
                    <label class="block">
                        <span class="block text-gov-fg-strong mb-1">{{ t('c_personal.fno_profile_name') }}</span>
                        <input v-model="box.node_name" type="text" required maxlength="120"
                            class="w-full bg-gov-surface-2 border border-gov-border rounded px-4 py-3 text-lg text-gov-fg" />
                        <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_personal.fno_profile_name_note') }}</span>
                        <span v-if="errors.node_name" class="block text-sm text-status-danger mt-1">{{ errors.node_name[0] }}</span>
                    </label>
                    <!-- first-run-links (W-0612): the name other boxes see, in the More fold. -->
                    <details v-if="links.available" class="mt-4">
                        <summary class="cursor-pointer text-status-success min-h-11 flex items-center">{{ t('c_personal.frs_more') }}</summary>
                        <label class="block mt-3">
                            <span class="block text-gov-fg-strong mb-1">{{ t('c_personal.frl_link_name') }}</span>
                            <input v-model="box.link_name" type="text" maxlength="255" autocomplete="off" spellcheck="false"
                                class="w-full bg-gov-surface-2 border border-gov-border rounded px-4 py-3 text-lg text-gov-fg" />
                            <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_personal.frl_link_name_note') }}</span>
                            <span v-if="errors.link_name" class="block text-sm text-status-danger mt-1">{{ errors.link_name[0] }}</span>
                        </label>
                    </details>
                </div>

                <div class="flex flex-wrap gap-3">
                    <Link v-if="setup.back_url" :href="setup.back_url" class="min-h-14 px-6 flex items-center border border-gov-border-strong text-gov-fg-strong rounded-md">{{ t('c_personal.fno_back') }}</Link>
                    <button type="submit" :disabled="busy"
                        class="min-h-14 px-8 text-lg bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                        {{ t('c_personal.fno_continue') }}
                    </button>
                </div>
            </form>
        </section>

        <!-- S1.4 Finish -->
        <section v-else-if="part === 'finish'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_personal.frs_finish_title') }}</h1>
            <p class="text-gov-fg-muted mb-8">{{ t('c_personal.frs_finish_intro') }}</p>
            <button type="button" :disabled="busy" @click="finish"
                class="min-h-14 px-8 text-lg bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                {{ t('c_personal.frs_finish_button') }}
            </button>
        </section>
    </div>
</template>
