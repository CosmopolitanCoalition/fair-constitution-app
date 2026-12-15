<script setup>
/*
 * W-0559 - the personal first run of a new node.
 * One page shows one step: what the box is for, the hardware and software check, the owner
 * account, the name with time zone and language, and the finish page.
 * The server decides which step is open. This page only shows it and sends the answers.
 */
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import { csrfFetch } from '@/lib/csrf'
import { useLocaleFormat } from '@/composables/useLocaleFormat'
// Lane owner-guide (W-0616): the guide for a new node owner, opened beside the first run.
import { OWNER_GUIDE_HREF } from '@/lib/ownerGuide.js'

const { t } = useI18n()
const { number } = useLocaleFormat()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    step: { type: String, required: true },
    steps: { type: Array, required: true },
    choice: { type: Object, required: true },
    node_name: { type: String, default: null },
    has_owner: { type: Boolean, default: false },
    owner: { type: Object, default: null },
    check: { type: Object, default: null },
    locales: { type: Array, default: () => [] },
    kits_on: { type: Array, default: () => [] },
    // first-run-links (W-0612): the name other nodes see, and whether links are on.
    links: { type: Object, default: () => ({ available: false, name: null, saved: false, on: false }) },
    // Lane satellite-node (travel-box-shape): full or satellite.
    node_kind: { type: String, default: 'full' },
})

const busy = ref(false)
const error = ref(null)

// Sends one answer. A full page load follows a sign-in, a language change and the finish,
// so the next page starts with the new session and the new language.
async function send(path, body, { reload = false, to = null } = {}) {
    if (busy.value) return
    busy.value = true
    error.value = null
    try {
        const res = await csrfFetch(`/api/setup/personal/${path}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        }, t)
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            const first = data.errors ? Object.values(data.errors)[0]?.[0] : null
            error.value = first || data.error || data.message || t('c_personal.fno_failed')
            return
        }
        if (reload) window.location.assign(to || data.next)
        else router.visit(to || data.next)
    } catch (e) {
        error.value = e.message || t('c_personal.fno_failed')
    } finally {
        busy.value = false
    }
}

// Step 1 - what this box is for.
const uses = ref([...(props.choice.uses || [])])
const community = ref(Boolean(props.choice.community))
const justMe = computed(() => uses.value.length === 0)
function toggleUse(kit) {
    uses.value = uses.value.includes(kit) ? uses.value.filter(k => k !== kit) : [...uses.value, kit]
}
// Lane satellite-node (travel-box-shape): a satellite node is a light box of yours that gets the rest from your main node. It hosts no community.
const satellite = ref(props.node_kind === 'satellite')
const savePurpose = () => send('purpose', { uses: uses.value, community: satellite.value ? false : community.value, node_kind: satellite.value ? 'satellite' : 'full' })

// Step 2 - the check. Sizes are shown in gigabytes with one decimal.
const gb = bytes => (bytes == null ? t('c_personal.fno_unknown') : t('c_personal.fno_gb', { n: number(bytes / 1073741824, { maximumFractionDigits: 1 }) }))
const afterCheck = computed(() => (props.choice.community ? '/setup/mode' : (props.has_owner ? '/setup/personal/profile' : '/setup/personal/owner')))
function canRunText(row) {
    if (row.id === 'personal') return t(`c_personal.fno_run_personal_${row.state}`)
    return t(`c_personal.fno_run_${row.id}_${row.state}`, { need: gb(row.need), have: gb(row.have) })
}

// Step 3 - the owner account.
const account = ref({ name: '', email: '', password: '', password_confirmation: '' })
const saveOwner = () => send('owner', account.value, { reload: true })

// Step 3 continued - the name, the time zone and the language.
const browserZone = (() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone } catch (e) { return 'UTC' } })()
const zones = (() => { try { return Intl.supportedValuesOf('timeZone') } catch (e) { return [] } })()
const startZone = props.owner?.timezone && props.owner.timezone !== 'UTC' ? props.owner.timezone : (browserZone || 'UTC')
const zoneList = computed(() => (zones.includes(startZone) ? zones : [startZone, ...zones]))
const profile = ref({
    node_name: props.node_name || '',
    timezone: startZone,
    locale: props.owner?.locale || 'en',
    // first-run-links (W-0612): starts with the saved name or the default the server made from the host name.
    link_name: props.links?.name || '',
})
const saveProfile = () => send('profile', profile.value, { reload: true })

// Step 4 - finish.
// Setup ends first, then the browser opens the chosen page. The pages below open only after setup ends.
const finish = (to = null) => send('finish', {}, { reload: true, to })
const nextSteps = [
    { id: 'person', href: '/node/people' },
    { id: 'account', href: '/connections' },
    { id: 'backup', href: '/node/backups' },
    { id: 'mesh', href: '/node/sharing' },
]
</script>

<template>
    <div class="max-w-3xl mx-auto px-6 py-12 w-full">
        <ol class="flex flex-wrap gap-2 mb-8 text-xs" :aria-label="t('c_personal.fno_steps_label')">
            <li v-for="(s, i) in steps" :key="s"
                class="px-3 py-1 rounded-full border"
                :class="s === step ? 'border-emerald-600 text-emerald-300' : 'border-gray-800 text-gray-500'"
                :aria-current="s === step ? 'step' : undefined">
                {{ i + 1 }}. {{ t(`c_personal.fno_step_${s}`) }}
            </li>
        </ol>

        <!-- Lane owner-guide (W-0616): the guide opens in a new tab, so the first run stays open here. -->
        <p class="mb-6 text-sm text-gray-400">
            <a :href="OWNER_GUIDE_HREF" target="_blank" rel="noopener" class="text-emerald-300 underline">{{ t('c_personal.ogd_first_run_link') }}</a>
            <span class="block text-gray-500">{{ t('c_personal.ogd_first_run_hint') }}</span>
        </p>

        <div v-if="error" role="alert" class="mb-6 text-sm text-red-400">{{ error }}</div>

        <!-- 1. What is this box for? -->
        <section v-if="step === 'purpose'">
            <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.fno_purpose_title') }}</h1>
            <p class="text-gray-400 mb-6">{{ t('c_personal.fno_purpose_intro') }}</p>

            <div class="grid md:grid-cols-3 gap-4">
                <button type="button" :aria-pressed="justMe" @click="uses = []"
                    class="text-left bg-gray-900 border rounded-xl p-5 transition-colors"
                    :class="justMe ? 'border-emerald-600' : 'border-gray-800 hover:border-gray-600'">
                    <h2 class="text-white font-semibold mb-1">{{ t('c_personal.fno_use_me') }}</h2>
                    <p class="text-gray-400 text-sm">{{ t('c_personal.fno_use_me_note') }}</p>
                </button>
                <button v-for="kit in ['household', 'organization']" :key="kit" type="button"
                    :aria-pressed="uses.includes(kit)" @click="toggleUse(kit)"
                    class="text-left bg-gray-900 border rounded-xl p-5 transition-colors"
                    :class="uses.includes(kit) ? 'border-emerald-600' : 'border-gray-800 hover:border-gray-600'">
                    <h2 class="text-white font-semibold mb-1">{{ t(`c_personal.fno_use_${kit}`) }}</h2>
                    <p class="text-gray-400 text-sm">{{ t(`c_personal.fno_use_${kit}_note`) }}</p>
                </button>
            </div>

            <!-- Lane satellite-node: a light box of yours, for example in a car or behind a TV. -->
            <label class="flex items-start gap-3 mt-6 bg-gray-900 border rounded-xl p-5 cursor-pointer"
                :class="satellite ? 'border-sky-600' : 'border-gray-800'">
                <input v-model="satellite" type="checkbox" class="mt-1" />
                <span>
                    <span class="block text-white font-semibold">{{ t('c_personal.sat_first_run_label') }}</span>
                    <span class="block text-gray-400 text-sm">{{ t('c_personal.sat_first_run_note') }}</span>
                </span>
            </label>

            <label v-if="!satellite" class="flex items-start gap-3 mt-6 bg-gray-900 border rounded-xl p-5 cursor-pointer"
                :class="community ? 'border-sky-600' : 'border-gray-800'">
                <input v-model="community" type="checkbox" class="mt-1" />
                <span>
                    <span class="block text-white font-semibold">{{ t('c_personal.fno_use_community') }}</span>
                    <span class="block text-gray-400 text-sm">{{ t('c_personal.fno_use_community_note') }}</span>
                </span>
            </label>
            <p class="text-gray-500 text-sm mt-3">{{ community && !satellite ? t('c_personal.fno_path_community') : t('c_personal.fno_path_personal') }}</p>

            <button type="button" :disabled="busy" @click="savePurpose"
                class="mt-6 px-5 py-2 bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                {{ t('c_personal.fno_continue') }}
            </button>
        </section>

        <!-- 2. What this box has and what it can run. -->
        <section v-else-if="step === 'check' && check">
            <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.fno_check_title') }}</h1>
            <p class="text-gray-400 mb-6">{{ t('c_personal.fno_check_intro') }}</p>

            <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-4">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.fno_check_has') }}</h2>
                <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
                    <dt class="text-gray-400">{{ t('c_personal.fno_cores') }}</dt>
                    <dd class="text-gray-100">{{ check.host.cores ?? t('c_personal.fno_unknown') }}</dd>
                    <dt class="text-gray-400">{{ t('c_personal.fno_memory') }}</dt>
                    <dd class="text-gray-100">{{ gb(check.host.memory_total) }}</dd>
                    <dt class="text-gray-400">{{ t('c_personal.fno_memory_free') }}</dt>
                    <dd class="text-gray-100">{{ gb(check.host.memory_free) }}</dd>
                    <template v-for="disk in check.host.disks" :key="disk.id">
                        <dt class="text-gray-400">{{ t(`c_personal.fno_disk_${disk.id}`) }}</dt>
                        <dd class="text-gray-100">{{ t('c_personal.fno_disk_free', { free: gb(disk.free), total: gb(disk.total) }) }}</dd>
                    </template>
                    <dt class="text-gray-400">{{ t('c_personal.fno_limit_memory') }}</dt>
                    <dd class="text-gray-100">{{ check.container.memory_limit == null ? t('c_personal.fno_no_limit') : gb(check.container.memory_limit) }}</dd>
                    <dt class="text-gray-400">{{ t('c_personal.fno_limit_cpu') }}</dt>
                    <dd class="text-gray-100">{{ check.container.cpu_limit == null ? t('c_personal.fno_no_limit') : check.container.cpu_limit }}</dd>
                </dl>
            </div>

            <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-4">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.fno_check_services') }}</h2>
                <ul class="space-y-1 text-sm">
                    <li v-for="s in check.services" :key="s.id" class="flex justify-between">
                        <span class="text-gray-300">{{ t(`c_personal.fno_service_${s.id}`) }}</span>
                        <span :class="s.ok ? 'text-emerald-400' : 'text-red-400'">{{ s.ok ? t('c_personal.fno_answers') : t('c_personal.fno_no_answer') }}</span>
                    </li>
                </ul>
            </div>

            <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.fno_check_can') }}</h2>
                <ul class="space-y-2 text-sm">
                    <li v-for="row in check.can_run" :key="row.id"
                        :class="row.state === 'yes' ? 'text-emerald-300' : (row.state === 'no' ? 'text-amber-300' : 'text-gray-300')">
                        {{ canRunText(row) }}
                    </li>
                    <li v-if="check.busy === true" class="text-amber-300">{{ t('c_personal.fno_busy') }}</li>
                </ul>
            </div>

            <div class="mt-6 flex gap-3">
                <Link href="/setup/personal/purpose" class="px-5 py-2 border border-gray-700 text-gray-200 rounded-md">{{ t('c_personal.fno_back') }}</Link>
                <Link :href="afterCheck" class="px-5 py-2 bg-emerald-600 hover:bg-emerald-500 text-white rounded-md">{{ t('c_personal.fno_continue') }}</Link>
            </div>
        </section>

        <!-- 3. The owner account. -->
        <section v-else-if="step === 'owner'">
            <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.fno_owner_title') }}</h1>
            <p class="text-gray-400 mb-6">{{ t('c_personal.fno_owner_intro') }}</p>
            <form class="space-y-4" @submit.prevent="saveOwner">
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_owner_name') }}</span>
                    <input v-model="account.name" type="text" required maxlength="255" autocomplete="name"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                </label>
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_owner_email') }}</span>
                    <input v-model="account.email" type="email" required maxlength="255" autocomplete="email"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                </label>
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_owner_password') }}</span>
                    <input v-model="account.password" type="password" required minlength="8" autocomplete="new-password"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                </label>
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_owner_password_again') }}</span>
                    <input v-model="account.password_confirmation" type="password" required minlength="8" autocomplete="new-password"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                </label>
                <p class="text-gray-500 text-sm">{{ t('c_personal.fno_owner_note') }}</p>
                <button type="submit" :disabled="busy"
                    class="px-5 py-2 bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                    {{ t('c_personal.fno_owner_create') }}
                </button>
            </form>
        </section>

        <!-- 3, continued. Name, time zone, language. -->
        <section v-else-if="step === 'profile'">
            <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.fno_profile_title') }}</h1>
            <p class="text-gray-400 mb-6">{{ t('c_personal.fno_profile_intro') }}</p>
            <form class="space-y-4" @submit.prevent="saveProfile">
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_profile_name') }}</span>
                    <input v-model="profile.node_name" type="text" required maxlength="120"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                    <span class="block text-xs text-gray-500 mt-1">{{ t('c_personal.fno_profile_name_note') }}</span>
                </label>
                <!-- first-run-links (W-0612): the name other nodes see. -->
                <label v-if="links.available" class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.frl_link_name') }}</span>
                    <input v-model="profile.link_name" type="text" maxlength="255" autocomplete="off" spellcheck="false"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                    <span class="block text-xs text-gray-500 mt-1">{{ t('c_personal.frl_link_name_note') }}</span>
                </label>
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_profile_zone') }}</span>
                    <select v-if="zoneList.length > 1" v-model="profile.timezone"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100">
                        <option v-for="z in zoneList" :key="z" :value="z">{{ z }}</option>
                    </select>
                    <input v-else v-model="profile.timezone" type="text" required
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100" />
                </label>
                <label class="block">
                    <span class="block text-sm text-gray-300 mb-1">{{ t('c_personal.fno_profile_language') }}</span>
                    <select v-model="profile.locale"
                        class="w-full bg-gray-950 border border-gray-800 rounded px-3 py-2 text-gray-100">
                        <option v-for="l in locales" :key="l.code" :value="l.code">{{ l.name }}</option>
                    </select>
                </label>
                <button type="submit" :disabled="busy"
                    class="px-5 py-2 bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                    {{ t('c_personal.fno_continue') }}
                </button>
            </form>
        </section>

        <!-- 4. Finish. -->
        <section v-else-if="step === 'finish'">
            <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.fno_finish_title') }}</h1>
            <p class="text-gray-400 mb-6">{{ t('c_personal.fno_finish_intro', { name: node_name || '' }) }}</p>

            <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-4">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.fno_finish_on') }}</h2>
                <ul class="space-y-1 text-sm text-gray-200">
                    <li v-for="kit in kits_on" :key="kit">{{ t(`c_personal.fno_kit_${kit}`) }}</li>
                </ul>
                <p class="text-gray-500 text-sm mt-3">{{ t('c_personal.fno_finish_on_note') }}</p>
            </div>

            <!-- first-run-links (W-0612): links turn on when setup ends. -->
            <div v-if="links.available" class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-4">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.frl_finish_links') }}</h2>
                <p class="text-sm text-gray-200">{{ t('c_personal.frl_finish_name', { name: links.name || '' }) }}</p>
                <p class="text-gray-500 text-sm mt-3">{{ t('c_personal.frl_finish_links_note') }}</p>
            </div>

            <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
                <h2 class="text-white font-semibold mb-3">{{ t('c_personal.fno_finish_next') }}</h2>
                <ul class="space-y-2 text-sm">
                    <li v-for="n in nextSteps" :key="n.id">
                        <button type="button" :disabled="busy" class="text-left text-emerald-300 underline" @click="finish(n.href)">{{ t(`c_personal.fno_next_${n.id}`) }}</button>
                        <span class="block text-gray-500">{{ t(`c_personal.fno_next_${n.id}_note`) }}</span>
                    </li>
                </ul>
                <p class="text-gray-500 text-sm mt-3">{{ t('c_personal.fno_finish_next_note') }}</p>
            </div>

            <button type="button" :disabled="busy" @click="finish()"
                class="mt-6 px-5 py-2 bg-emerald-600 hover:bg-emerald-500 disabled:bg-gray-700 disabled:text-gray-500 text-white rounded-md">
                {{ t('c_personal.fno_finish_button') }}
            </button>
        </section>
    </div>
</template>
