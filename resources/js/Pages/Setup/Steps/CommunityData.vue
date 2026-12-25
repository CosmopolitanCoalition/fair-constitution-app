<script setup>
/*
 * Setup flow stage 4 (W-0779): where the community tools run and the community data.
 * Five parts, one per step:
 *   where       S3.4  host here, read from a linked box, or not now
 *   data        S4.1  download, copy from a linked box, restore a file, build here, or not now
 *   background  S4.2  a file on this box, a web map service, both, or none
 *   downloads   S4.3  the Downloads card: long tasks keep running
 *   films       S4.4  teaching films: stream, copy to this box, or skip
 *
 * Prop contract (W-0768): all data arrives through defineProps; the part comes from
 * props.setup.part; every save goes through useSetupSubmit, so the rehearsal shows this page with
 * sample props and saves nothing. In the rehearsal the Downloads card runs the sample clock.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import DownloadsCard from '@/Components/Setup/DownloadsCard.vue'
import ImportBackupPanel from '@/Components/Setup/ImportBackupPanel.vue'
import { useSetupSubmit } from '@/composables/useSetupSubmit'
import { taskAt } from '@/lib/rehearsalClock'
import { fixedText } from '@/lib/numberText.js';

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    // App\Support\SetupRun::props: mode, step, part, save_url, next_url, back_url, context, locked.
    setup: { type: Object, required: true },
    // The part also rides with the handler props, for a step list that does not name it yet.
    part: { type: String, default: null },
    choice: { type: String, default: null },
    // S3.4
    linked: { type: Array, default: () => [] },
    room: { type: String, default: null },
    recommended: { type: String, default: null },
    // S4.1
    scope: { type: String, default: 'world' },
    countries: { type: Array, default: () => [] },
    here: { type: Object, default: null },
    baseline: { type: Object, default: null },
    copy: { type: Object, default: null },
    download_bytes: { type: Number, default: null },
    // W-0779: the published community data bundle, {url, bytes, files, manifest_sha256, commit}, or null.
    bundle: { type: Object, default: null },
    sizes_are_samples: { type: Boolean, default: false },
    build_url: { type: String, default: '/setup/step/2' },
    // What a copy from a linked box left out: { from, absent, build_url, build_step }, or null.
    // build_url is the wizard step that opens now (2 or 3), or null when none opens yet.
    gap: { type: Object, default: null },
    // S4.1 and S4.3: the first answer of the Downloads card.
    downloads: { type: Object, default: null },
    // S4.2
    size: { type: String, default: null },
    sizes: { type: Array, default: () => ['city', 'region', 'planet'] },
    web_url: { type: String, default: null },
    attribution: { type: String, default: null },
    // S4.4
    films: { type: Object, default: null },
    library_present: { type: Boolean, default: false },
})

const part = computed(() => props.setup?.part || props.part || 'where')
const rehearsal = computed(() => props.setup?.mode === 'rehearsal')
const { busy, error, errors, send } = useSetupSubmit(() => props.setup, t)

// The rehearsal clock of the Downloads card (design R5): seconds since the page opened.
const elapsed = ref(0)
let ticker = null
onMounted(() => {
    if (rehearsal.value && typeof setInterval === 'function') ticker = setInterval(() => { elapsed.value += 1 }, 1000)
})
onBeforeUnmount(() => { if (ticker) clearInterval(ticker) })
const sampleTasks = computed(() => (rehearsal.value ? [taskAt({ elapsedSeconds: elapsed.value })] : null))

const gb = (bytes) => (bytes == null ? null : fixedText(bytes / 1073741824, 1))

// S3.4 - where the community tools run.
const tools = ref(props.choice || props.recommended || 'host')
const toolCards = computed(() => [
    { id: 'host', shown: true },
    { id: 'linked', shown: props.linked.length > 0 },
    { id: 'later', shown: true },
].filter((c) => c.shown))
const saveWhere = () => send({ community_tools: tools.value })

// S4.1 - the community data.
const data = ref(props.choice || props.recommended || 'download')
const dataScope = ref(props.scope || 'world')
const countryText = ref((props.countries || []).join(' '))
const serverId = ref(props.linked[0]?.server_id || '')
const online = computed(() => props.setup?.context?.online !== false)
const dataCards = computed(() => [
    { id: 'download', shown: online.value },
    { id: 'copy', shown: props.linked.length > 0 },
    { id: 'restore', shown: true },
    { id: 'build', shown: online.value },
    { id: 'later', shown: true },
].filter((c) => c.shown))
const countryList = computed(() => countryText.value.toUpperCase().split(/[^A-Z]+/).filter((c) => c.length === 3))
function saveData() {
    const body = { choice: data.value }
    if (data.value === 'download') {
        body.scope = dataScope.value
        if (dataScope.value === 'countries') body.countries = countryList.value
    }
    if (data.value === 'copy') body.server_id = serverId.value
    return send(body)
}

// The gap of a copy, when no wizard step opens yet: the choice 'build' records the first two
// wizard steps with no question, and its answer names the map data step. The page goes there.
const openMapStep = () => send({ choice: 'build' })

// S4.2 - the map background.
const background = ref(props.choice || 'file')
const fileSize = ref(props.size || 'region')
const tileUrl = ref(props.web_url || '')
const credit = ref(props.attribution || '')
const needsService = computed(() => background.value === 'service' || background.value === 'both')
const needsFile = computed(() => background.value === 'file' || background.value === 'both')
function saveBackground() {
    const body = { choice: background.value }
    if (needsFile.value) body.size = fileSize.value
    if (needsService.value) Object.assign(body, { web_url: tileUrl.value.trim(), attribution: credit.value.trim() })
    return send(body)
}

// S4.3 - the Downloads card. One button goes on; the tasks keep running.
const goOn = () => send({})

// S4.4 - teaching films.
const filmChoice = ref(props.choice || 'stream')
const saveFilms = () => send({ choice: filmChoice.value })

/* The title of the browser page: the h1 of the part on screen. */
const TITLES = { where: 'where_title', data: 'data_title', background: 'bg_title', downloads: 'dl_page_title', films: 'films_title' }
const pageTitle = computed(() => (TITLES[part.value] ? t('c_setupdata.' + TITLES[part.value]) : ''))

const cardClass = (on) => (on ? 'border-emerald-600 bg-status-success/15' : 'border-gov-border bg-gov-surface')
</script>

<template>
    <Head :title="pageTitle" />
    <div class="max-w-3xl mx-auto px-6 py-12 w-full space-y-6">
        <div v-if="error" role="alert" class="text-status-danger">{{ error }}</div>

        <!-- S3.4 Where the community tools run -->
        <section v-if="part === 'where'" data-part="where">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupdata.where_title') }}</h1>
            <p class="text-gov-fg-muted mb-6">{{ t('c_setupdata.where_intro') }}</p>
            <div class="grid gap-3" role="radiogroup" :aria-label="t('c_setupdata.where_title')">
                <button v-for="c in toolCards" :key="c.id" type="button" role="radio" :data-card="c.id"
                    :aria-checked="tools === c.id ? 'true' : 'false'" @click="tools = c.id"
                    class="text-start border rounded-xl px-4 py-3" :class="cardClass(tools === c.id)">
                    <span class="block text-lg text-gov-fg">{{ t('c_setupdata.where_' + c.id) }}</span>
                    <span class="block text-sm text-gov-fg-muted">{{ t('c_setupdata.where_' + c.id + '_note', { box: linked[0]?.name || '' }) }}</span>
                    <span v-if="recommended === c.id" class="block text-xs text-[var(--status-success-fg)] mt-1">{{ t('c_setupdata.recommended') }}</span>
                </button>
            </div>
            <p v-if="room === 'no'" class="text-sm text-status-warning mt-3">{{ t('c_setupdata.where_small') }}</p>
            <button type="button" :disabled="busy" @click="saveWhere" class="mt-6 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-md">{{ t('c_setupdata.continue') }}</button>
        </section>

        <!-- S4.1 Get the community data -->
        <section v-else-if="part === 'data'" data-part="data">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupdata.data_title') }}</h1>
            <p class="text-gov-fg-muted mb-2">{{ t('c_setupdata.data_intro') }}</p>
            <div v-if="gap" class="border border-status-warning bg-status-warning/15 rounded-xl px-4 py-3 mb-4" role="status" data-gap>
                <p class="text-[var(--status-warning-fg)] font-medium">{{ t('c_setupdata.gap_title') }}</p>
                <p class="text-sm text-gov-fg-strong mt-1">{{ gap.from ? t('c_setupdata.gap_came', { box: gap.from }) : t('c_setupdata.gap_came_no_name') }}</p>
                <p class="text-sm text-gov-fg-strong mt-1">{{ t('c_setupdata.gap_absent') }}</p>
                <p class="text-sm text-gov-fg-strong mt-1">{{ t('c_setupdata.gap_next') }}</p>
                <!-- The link opens the step the owner can open now. The districts step opens only
                     after the map data step is done, so a copy that just ended goes to that step first. -->
                <p v-if="gap.build_step !== 3" class="text-sm text-gov-fg-strong mt-1" data-gap-via>{{ t('c_setupdata.gap_via_map_step') }}</p>
                <a v-if="gap.build_url" :href="gap.build_url" data-gap-build class="inline-block mt-3 px-4 py-2 rounded-md border border-status-warning text-[var(--status-warning-fg)]">{{ t(gap.build_step === 3 ? 'c_setupdata.gap_build' : 'c_setupdata.gap_open_map_step') }}</a>
                <button v-else type="button" :disabled="busy" data-gap-build @click="openMapStep" class="inline-block mt-3 px-4 py-2 rounded-md border border-status-warning text-[var(--status-warning-fg)]">{{ t('c_setupdata.gap_open_map_step') }}</button>
            </div>
            <p v-else-if="here?.loaded" class="text-sm text-status-success mb-4">{{ t('c_setupdata.data_here') }}</p>
            <div class="grid gap-3" role="radiogroup" :aria-label="t('c_setupdata.data_title')">
                <button v-for="c in dataCards" :key="c.id" type="button" role="radio" :data-card="c.id"
                    :aria-checked="data === c.id ? 'true' : 'false'" @click="data = c.id"
                    class="text-start border rounded-xl px-4 py-3" :class="cardClass(data === c.id)">
                    <span class="block text-lg text-gov-fg">{{ t('c_setupdata.data_' + c.id) }}</span>
                    <span class="block text-sm text-gov-fg-muted">{{ t('c_setupdata.data_' + c.id + '_note') }}</span>
                    <span v-if="c.id === 'download'" class="block text-xs text-gov-fg-subtle mt-1">
                        {{ download_bytes != null ? t('c_setupdata.data_size', { gb: gb(download_bytes) }) : t('c_setupdata.data_size_unknown') }}
                        <template v-if="sizes_are_samples"> {{ t('c_setupdata.sample_sizes') }}</template>
                    </span>
                    <span v-if="recommended === c.id" class="block text-xs text-[var(--status-success-fg)] mt-1">{{ t('c_setupdata.recommended') }}</span>
                </button>
            </div>

            <div v-if="data === 'download'" class="mt-4 space-y-2">
                <label class="block text-sm text-gov-fg-strong"><input v-model="dataScope" type="radio" value="world" /> {{ t('c_setupdata.scope_world') }}</label>
                <label class="block text-sm text-gov-fg-strong"><input v-model="dataScope" type="radio" value="countries" /> {{ t('c_setupdata.scope_countries') }}</label>
                <label v-if="dataScope === 'countries'" class="block text-sm text-gov-fg-strong">
                    {{ t('c_setupdata.scope_countries_field') }}
                    <input v-model="countryText" type="text" class="mt-1 w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg" />
                    <span v-if="errors.countries" class="block text-status-danger">{{ errors.countries[0] }}</span>
                </label>
            </div>
            <label v-if="data === 'copy'" class="block mt-4 text-sm text-gov-fg-strong">
                {{ t('c_setupdata.copy_from') }}
                <select v-model="serverId" class="mt-1 w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg">
                    <option v-for="n in linked" :key="n.server_id" :value="n.server_id">{{ n.name }}</option>
                </select>
            </label>
            <div v-if="data === 'restore'" class="mt-4">
                <p v-if="rehearsal" class="text-sm text-gov-fg-muted">{{ t('c_setupdata.restore_rehearsal') }}</p>
                <ImportBackupPanel v-else :title="t('c_setupdata.restore_title')" :disabled="busy" />
            </div>
            <p v-if="data === 'build'" class="mt-4 text-sm text-gov-fg-muted">{{ t('c_setupdata.build_detail') }}</p>
            <p v-if="data === 'later'" class="mt-4 text-sm text-gov-fg-muted">{{ t('c_setupdata.later_detail') }}</p>

            <button type="button" :disabled="busy" @click="saveData" class="mt-6 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-md">{{ t('c_setupdata.continue') }}</button>
            <div class="mt-8">
                <DownloadsCard :data="downloads" :tasks="sampleTasks" />
            </div>
        </section>

        <!-- S4.2 Map background -->
        <section v-else-if="part === 'background'" data-part="background">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupdata.bg_title') }}</h1>
            <p class="text-gov-fg-muted mb-6">{{ t('c_setupdata.bg_intro') }}</p>
            <div class="grid gap-3" role="radiogroup" :aria-label="t('c_setupdata.bg_title')">
                <button v-for="c in ['file', 'service', 'both', 'none']" :key="c" type="button" role="radio" :data-card="c"
                    :aria-checked="background === c ? 'true' : 'false'" @click="background = c"
                    class="text-start border rounded-xl px-4 py-3" :class="cardClass(background === c)">
                    <span class="block text-lg text-gov-fg">{{ t('c_setupdata.bg_' + c) }}</span>
                    <span class="block text-sm text-gov-fg-muted">{{ t('c_setupdata.bg_' + c + '_note') }}</span>
                </button>
            </div>
            <fieldset v-if="needsFile" class="mt-4 space-y-1">
                <legend class="text-sm text-gov-fg-strong">{{ t('c_setupdata.bg_size') }}</legend>
                <label v-for="s in sizes" :key="s" class="block text-sm text-gov-fg-strong"><input v-model="fileSize" type="radio" :value="s" /> {{ t('c_setupdata.bg_size_' + s) }}</label>
                <p class="text-xs text-gov-fg-subtle">{{ t('c_setupdata.bg_file_how') }}</p>
            </fieldset>
            <div v-if="needsService" class="mt-4 space-y-3">
                <label class="block text-sm text-gov-fg-strong">{{ t('c_setupdata.bg_url') }}
                    <input v-model="tileUrl" type="url" class="mt-1 w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg" />
                    <span v-if="errors.web_url" class="block text-status-danger">{{ errors.web_url[0] }}</span>
                </label>
                <label class="block text-sm text-gov-fg-strong">{{ t('c_setupdata.bg_credit') }}
                    <input v-model="credit" type="text" class="mt-1 w-full bg-gov-surface-2 border border-gov-border rounded px-3 py-2 text-gov-fg" />
                    <span v-if="errors.attribution" class="block text-status-danger">{{ errors.attribution[0] }}</span>
                </label>
            </div>
            <button type="button" :disabled="busy" @click="saveBackground" class="mt-6 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-md">{{ t('c_setupdata.continue') }}</button>
        </section>

        <!-- S4.3 Long tasks keep running -->
        <section v-else-if="part === 'downloads'" data-part="downloads">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupdata.dl_page_title') }}</h1>
            <p class="text-gov-fg-muted mb-6">{{ t('c_setupdata.dl_page_intro') }}</p>
            <DownloadsCard :data="downloads" :tasks="sampleTasks" />
            <button type="button" :disabled="busy" @click="goOn" class="mt-6 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-md">{{ t('c_setupdata.continue') }}</button>
        </section>

        <!-- S4.4 Teaching films -->
        <section v-else-if="part === 'films'" data-part="films">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupdata.films_title') }}</h1>
            <p class="text-gov-fg-muted mb-6">{{ t('c_setupdata.films_intro') }}</p>
            <p v-if="library_present" class="text-sm text-status-success mb-4">{{ t('c_setupdata.films_here') }}</p>
            <div class="grid gap-3" role="radiogroup" :aria-label="t('c_setupdata.films_title')">
                <button v-for="c in ['stream', 'copy', 'skip']" :key="c" type="button" role="radio" :data-card="c"
                    :aria-checked="filmChoice === c ? 'true' : 'false'" @click="filmChoice = c"
                    class="text-start border rounded-xl px-4 py-3" :class="cardClass(filmChoice === c)">
                    <span class="block text-lg text-gov-fg">{{ t('c_setupdata.films_' + c) }}</span>
                    <span class="block text-sm text-gov-fg-muted">{{ t('c_setupdata.films_' + c + '_note') }}</span>
                </button>
            </div>
            <button type="button" :disabled="busy" @click="saveFilms" class="mt-6 px-5 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-md">{{ t('c_setupdata.continue') }}</button>
            <div v-if="films" class="mt-8">
                <DownloadsCard :data="{ films }" :tasks="sampleTasks" />
            </div>
        </section>
    </div>
</template>
