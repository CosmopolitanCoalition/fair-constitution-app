<script setup>
/*
 * Setup flow stage 8 (W-0788): turn on the community and walk its tools. One page, one part per
 * step: data (S8.1), rules (S8.2), roles (S8.3), home (S8.4), host (S8.5), walk (S8.6).
 * The handlers are app/Services/Setup/Steps/S8_1.php to S8_6.php.
 *
 * Prop contract (W-0768): all data arrives through defineProps; facts about the box come from
 * props.setup.context; every save goes through useSetupSubmit, so the rehearsal shows this page
 * with sample props and saves nothing. The walk and the home search read the server with plain
 * reads; the walk reports its page to setup_progress only outside the rehearsal.
 */
import { computed, onMounted, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import CheckInDaysRow from '@/Components/Setup/CheckInDaysRow.vue'
import LearnLink from '@/Components/ShellV2/LearnLink.vue'
import { useSetupSubmit } from '@/composables/useSetupSubmit'
import { csrfFetch } from '@/lib/csrf'
import { COMMUNITY_WALK, TOUR, pageHref } from '@/registry/surfaces.js'
import { walkPageHref, walkPages } from '@/composables/tourMode.js'

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    setup: { type: Object, required: true },
    part: { type: String, default: null },
    // S8.1 data
    state: { type: String, default: 'empty' },
    counts: { type: Object, default: () => ({ places: 0, maps: 0, chambers: 0 }) },
    learn_ready: { type: Boolean, default: false },
    downloads_href: { type: String, default: '/setup/walk/S4.1' },
    // S8.2 rules
    hard: { type: Array, default: () => [] },
    amendable: { type: Array, default: () => [] },
    editable: { type: Boolean, default: true },
    // S8.3 roles
    owner: { type: String, default: '' },
    channels: { type: Array, default: () => [] },
    open: { type: Boolean, default: true },
    console_href: { type: String, default: '/operator/roles' },
    // S8.4 home
    rule: { type: Object, default: () => ({ instant: false, days: 30 }) },
    check_in: { type: Object, default: null },
    declares_here: { type: Boolean, default: true },
    address_lookup: { type: Boolean, default: false },
    urls: { type: Object, default: () => ({}) },
    // S8.5 host
    policy: { type: String, default: 'approve' },
    policies: { type: Array, default: () => ['approve', 'open'] },
    waiting: { type: Number, default: 0 },
    queue_href: { type: String, default: '/operator/mesh' },
    // S8.6 walk
    page: { type: Number, default: 1 },
    pages: { type: Number, default: 3 },
    place: { type: Object, default: null },
    progress_url: { type: String, default: '/api/setup/walk/progress' },
    guests: { type: Object, default: () => ({ calls_ready: false, room_url: '/api/setup/walk/guest-room', walk_in_href: null }) },
    finish_url: { type: String, default: '/workspace' },
})

const part = computed(() => props.part || props.setup?.part)
const rehearsal = computed(() => props.setup?.mode === 'rehearsal')
const { busy, error, send } = useSetupSubmit(() => props.setup, t)

// S8.1 data
const openCommunity = () => send({})

// S8.2 rules
const ruleText = (rule) => {
    if (typeof rule.value === 'boolean') {
        return t('c_setupstage8.rule_' + rule.id, { value: rule.value ? t('c_setupstage8.rules_yes') : t('c_setupstage8.rules_no') })
    }
    return t('c_setupstage8.rule_' + rule.id, { value: rule.value })
}
const keepRules = () => send({ choice: 'keep' })
// 'Change before launch' opens the editor here: each amendable value becomes a field.
const editing = ref(false)
const draft = ref({})
function changeRules() {
    draft.value = Object.fromEntries(props.amendable.map((rule) => [rule.id, rule.value]))
    editing.value = true
}
const saveRules = async () => {
    const result = await send({ choice: 'change', values: { ...draft.value } })
    if (result?.ok) editing.value = false
}

// S8.3 roles
const chosen = ref(props.channels.filter((c) => c.established).map((c) => c.capability))
const toggle = (cap) => {
    if (props.channels.find((c) => c.capability === cap)?.locked) return
    chosen.value = chosen.value.includes(cap) ? chosen.value.filter((c) => c !== cap) : [...chosen.value, cap]
}
const saveAll = () => send({ mode: 'all' })
const saveSome = () => send({ mode: 'some', capabilities: chosen.value })
const anyLocked = computed(() => props.channels.some((c) => c.locked))
const skipRoles = () => send({ mode: 'skip' })

// S8.4 home
const chain = ref([])
const found = ref(null)
const results = ref([])
const query = ref('')
const address = ref('')
const consent = ref(false)
const lookError = ref('')
// The window of the found place, when the server gave one; else the rule of the box.
const placeRule = ref(null)
const shownRule = computed(() => placeRule.value ?? props.rule)
async function locate(lat, lng) {
    lookError.value = ''
    const res = await csrfFetch(props.urls.locate, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ lat, lng }),
    }, t)
    const body = await res.json().catch(() => ({}))
    if (!res.ok || !body.found) {
        found.value = null
        chain.value = []
        lookError.value = t('c_setupstage8.home_no_place')
        return
    }
    found.value = body.jurisdiction
    chain.value = body.chain ?? []
    placeRule.value = body.rule ?? null
}
function useLocation() {
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
        lookError.value = t('c_setupstage8.home_no_place')
        return
    }
    navigator.geolocation.getCurrentPosition(
        (pos) => locate(pos.coords.latitude, pos.coords.longitude),
        () => { lookError.value = t('c_setupstage8.home_no_place') },
    )
}
async function findAddress() {
    lookError.value = ''
    const res = await csrfFetch(props.urls.address, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ address: address.value }),
    }, t)
    const body = await res.json().catch(() => ({}))
    const first = (body.matches ?? [])[0]
    if (!res.ok || !first) {
        lookError.value = t('c_setupstage8.home_no_place')
        return
    }
    await locate(first.lat, first.lng)
}
async function search() {
    lookError.value = ''
    const res = await fetch(props.urls.search + '?q=' + encodeURIComponent(query.value), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    const body = await res.json().catch(() => ({}))
    results.value = body.results ?? []
    if (!results.value.length) lookError.value = t('c_setupstage8.home_no_place')
}
function pick(row) {
    placeRule.value = null
    found.value = row
    chain.value = [row]
    results.value = []
}
const declare = () => send({ jurisdiction_id: found.value?.id, ping_consent: consent.value })
const homeState = computed(() => props.check_in?.state ?? 'none')

// S8.5 host
const chosenPolicy = ref(props.policy)
const saveHost = () => send({ policy: chosenPolicy.value })

// S8.6 walk
const walk = computed(() => walkPages(COMMUNITY_WALK, TOUR))
const current = computed(() => walk.value[Math.max(0, Math.min(walk.value.length, props.page) - 1)] ?? null)
const stopTitle = (stop) => t('c_tour.stop.' + stop.index + '.title', stop.title)
const stopBlurb = (stop) => t('c_tour.stop.' + stop.index + '.blurb', stop.blurb)
const walkBase = computed(() => '/setup/walk/' + (props.setup?.step || 'S8.6'))
const placeHref = computed(() => (props.place?.slug ? '/jurisdictions/' + encodeURIComponent(props.place.slug) : null))
const deeperHref = computed(() => (current.value?.journey ? '/journeys/' + current.value.journey : pageHref('journeys')))
function goPage(n) {
    if (rehearsal.value) return
    router.visit(walkPageHref(walkBase.value, n, props.pages))
}
const finishWalk = () => send({ finished: true }, { to: props.finish_url })
// Page 2, 'Invite a guest': the server makes the person's call room once and answers its address.
const guestBusy = ref(false)
const guestError = ref('')
async function inviteGuest() {
    if (rehearsal.value || guestBusy.value) return
    guestBusy.value = true
    guestError.value = ''
    try {
        const res = await csrfFetch(props.guests.room_url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: '{}',
        }, t)
        const body = await res.json().catch(() => ({}))
        if (res.ok && body.href) {
            router.visit(body.href)
            return
        }
        guestError.value = body.message || t('c_setupstage8.walk_guest_failed')
    } catch {
        guestError.value = t('c_setupstage8.walk_guest_failed')
    } finally {
        guestBusy.value = false
    }
}
onMounted(() => {
    if (part.value !== 'walk' || rehearsal.value) return
    csrfFetch(props.progress_url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ page: props.page }),
    }, t).catch(() => {})
})
</script>

<template>
    <div class="max-w-3xl mx-auto px-6 py-12 w-full">
        <p class="mb-2 text-sm text-gov-fg-subtle">{{ t('c_setupstage8.stage') }}</p>
        <div v-if="error" role="alert" class="mb-6 text-status-danger">{{ error }}</div>

        <!-- S8.1 Community data ready -->
        <section v-if="part === 'data'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-4">{{ t('c_setupstage8.data_title') }}</h1>
            <template v-if="state === 'ready'">
                <p class="text-gov-fg-strong mb-3">{{ t('c_setupstage8.data_ready') }}</p>
                <ul class="mb-3 text-gov-fg-strong">
                    <li>{{ t('c_setupstage8.data_places', { count: counts.places }) }}</li>
                    <li>{{ t('c_setupstage8.data_maps', { count: counts.maps }) }}</li>
                    <li>{{ t('c_setupstage8.data_chambers', { count: counts.chambers }) }}</li>
                </ul>
                <p class="text-gov-fg-muted mb-3">{{ t('c_setupstage8.data_people') }}</p>
                <p v-if="!learn_ready" class="text-gov-fg-muted mb-6">{{ t('c_setupstage8.data_learn') }}</p>
                <button type="button" class="btn btn--primary" :disabled="busy" @click="openCommunity">
                    {{ busy ? t('c_setupstage8.saving') : t('c_setupstage8.data_open') }}
                </button>
            </template>
            <template v-else-if="state === 'running'">
                <p class="text-gov-fg-strong mb-2">{{ t('c_setupstage8.data_running') }}</p>
                <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.data_running_back') }}</p>
                <Link :href="downloads_href" class="text-status-success underline">{{ t('c_setupstage8.data_downloads') }}</Link>
            </template>
            <template v-else>
                <p class="text-gov-fg-strong mb-4">{{ state === 'parked' ? t('c_setupstage8.data_parked') : t('c_setupstage8.data_empty') }}</p>
                <Link :href="downloads_href" class="text-status-success underline">{{ t('c_setupstage8.data_parked_link') }}</Link>
            </template>
        </section>

        <!-- S8.2 Founding rules -->
        <section v-else-if="part === 'rules'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.rules_title') }}</h1>
            <p class="text-gov-fg-muted mb-2">{{ t('c_setupstage8.rules_intro') }}</p>
            <p class="text-gov-fg-muted mb-6">{{ t('c_setupstage8.rules_kept') }}</p>
            <h2 class="text-lg font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.rules_hard') }}</h2>
            <ul class="mb-6 text-gov-fg-strong">
                <li v-for="rule in hard" :key="rule.id">
                    {{ ruleText(rule) }} <span class="text-gov-fg-subtle">({{ t('c_setupstage8.rules_locked') }})</span>
                </li>
            </ul>
            <h2 class="text-lg font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.rules_amendable') }}</h2>
            <ul class="mb-6 text-gov-fg-strong">
                <li v-for="rule in amendable" :key="rule.id">{{ ruleText(rule) }}</li>
            </ul>
            <form v-if="editable && editing" class="mb-6 grid gap-3" @submit.prevent="saveRules">
                <p class="text-gov-fg-muted">{{ t('c_setupstage8.rules_edit_intro') }}</p>
                <label v-for="rule in amendable" :key="rule.id" class="grid gap-1 text-gov-fg-strong">
                    <span>{{ t('c_setupstage8.rules_field_' + rule.id) }}</span>
                    <input v-if="typeof rule.value === 'boolean'" v-model="draft[rule.id]" type="checkbox" class="justify-self-start">
                    <input v-else v-model.number="draft[rule.id]" type="number" :step="rule.id === 'initiative_petition_threshold_pct' ? '0.01' : '1'" class="input">
                </label>
                <div class="flex flex-wrap gap-3">
                    <button type="submit" class="btn btn--primary" :disabled="busy">{{ busy ? t('c_setupstage8.saving') : t('c_setupstage8.rules_save') }}</button>
                    <button type="button" class="btn btn--ghost" :disabled="busy" @click="editing = false">{{ t('c_setupstage8.back') }}</button>
                </div>
            </form>
            <div v-else-if="editable" class="flex flex-wrap gap-3">
                <button type="button" class="btn btn--primary" :disabled="busy" @click="keepRules">{{ t('c_setupstage8.rules_keep') }}</button>
                <button type="button" class="btn btn--ghost" :disabled="busy" @click="changeRules">{{ t('c_setupstage8.rules_change') }}</button>
            </div>
            <p v-else class="text-gov-fg-muted">{{ t('c_setupstage8.rules_closed') }}</p>
        </section>

        <!-- S8.3 Founding roles and channels -->
        <section v-else-if="part === 'roles'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.roles_title') }}</h1>
            <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.roles_intro') }}</p>
            <div class="mb-6 rounded border border-gov-border p-4">
                <p class="text-gov-fg">{{ t('c_setupstage8.roles_owner', { name: owner }) }}</p>
                <p class="text-gov-fg-muted text-sm">{{ t('c_setupstage8.roles_owner_note') }}</p>
            </div>
            <template v-if="open">
                <ul class="mb-6 grid gap-3">
                    <li v-for="c in channels" :key="c.capability" class="rounded border border-gov-border p-3">
                        <label class="flex items-start gap-3">
                            <input type="checkbox" :checked="chosen.includes(c.capability)" :disabled="busy || c.locked" @change="toggle(c.capability)">
                            <span>
                                <strong class="text-gov-fg">{{ c.label }}</strong>
                                <span v-if="c.established" class="ml-2 text-status-success text-sm">{{ t('c_setupstage8.roles_on') }}</span>
                                <span class="block text-gov-fg-muted text-sm">{{ c.what }}</span>
                                <span v-if="c.needs_setup" class="block text-status-warning text-sm">{{ t('c_setupstage8.roles_needs_setup') }}</span>
                                <span v-if="c.locked" class="block text-status-warning text-sm">{{ t('c_setupstage8.roles_locked') }}</span>
                                <span v-else-if="c.governed" class="block text-gov-fg-subtle text-sm">{{ t('c_setupstage8.roles_governed') }}</span>
                            </span>
                        </label>
                    </li>
                </ul>
                <p v-if="anyLocked" class="mb-4 text-gov-fg-muted">
                    {{ t('c_setupstage8.roles_locked_note') }}
                    <Link :href="console_href" class="text-status-success underline">{{ t('c_setupstage8.roles_console') }}</Link>
                </p>
                <div class="flex flex-wrap gap-3">
                    <button type="button" class="btn btn--primary" :disabled="busy" @click="saveAll">{{ t('c_setupstage8.roles_all') }}</button>
                    <button type="button" class="btn btn--ghost" :disabled="busy || !chosen.length" @click="saveSome">{{ t('c_setupstage8.roles_save') }}</button>
                    <button type="button" class="btn btn--ghost" :disabled="busy" @click="skipRoles">{{ t('c_setupstage8.roles_skip') }}</button>
                </div>
            </template>
            <template v-else>
                <p class="text-gov-fg-muted mb-3">{{ t('c_setupstage8.roles_closed') }}</p>
                <Link :href="console_href" class="text-status-success underline">{{ t('c_setupstage8.roles_console') }}</Link>
            </template>
        </section>

        <!-- S8.4 Say where you live -->
        <section v-else-if="part === 'home'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.home_title') }}</h1>
            <template v-if="!declares_here">
                <p class="text-gov-fg-strong">{{ t('c_setupstage8.home_elsewhere') }}</p>
            </template>
            <template v-else-if="homeState !== 'none'">
                <p class="text-gov-fg-strong mb-4">{{ homeState === 'confirmed' ? t('c_setupstage8.home_done') : t('c_setupstage8.home_waiting') }}</p>
                <CheckInDaysRow :data="check_in" always :residency_href="urls.residency" />
                <p class="text-gov-fg-muted mt-4">{{ t('c_setupstage8.home_wake') }}</p>
                <Link :href="urls.residency || '/civic/residency'" class="text-status-success underline">{{ t('c_setupstage8.home_page') }}</Link>
            </template>
            <template v-else>
                <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.home_intro') }}</p>
                <div class="flex flex-wrap gap-3 mb-4">
                    <button type="button" class="btn btn--primary" :disabled="busy" @click="useLocation">{{ t('c_setupstage8.home_locate') }}</button>
                </div>
                <form v-if="address_lookup" class="mb-4 grid gap-2" @submit.prevent="findAddress">
                    <label for="s8-address" class="text-gov-fg-strong">{{ t('c_setupstage8.home_address_label') }}</label>
                    <input id="s8-address" v-model="address" type="text" autocomplete="street-address" class="input">
                    <button type="submit" class="btn btn--ghost">{{ t('c_setupstage8.home_address') }}</button>
                </form>
                <form class="mb-4 grid gap-2" @submit.prevent="search">
                    <label for="s8-search" class="text-gov-fg-strong">{{ t('c_setupstage8.home_search_label') }}</label>
                    <input id="s8-search" v-model="query" type="search" class="input">
                    <button type="submit" class="btn btn--ghost">{{ t('c_setupstage8.home_search') }}</button>
                </form>
                <ul v-if="results.length" class="mb-4 grid gap-2">
                    <li v-for="row in results" :key="row.id">
                        <button type="button" class="btn btn--ghost" @click="pick(row)">{{ row.name }}<span v-if="row.parent_name" class="text-gov-fg-subtle">, {{ row.parent_name }}</span></button>
                    </li>
                </ul>
                <p v-if="lookError" role="status" class="mb-4 text-status-warning">{{ lookError }}</p>
                <div v-if="found" class="mb-4">
                    <h2 class="text-lg font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.home_chain') }}</h2>
                    <ol class="text-gov-fg-strong mb-4">
                        <li v-for="row in chain" :key="row.id">{{ row.name }}</li>
                    </ol>
                </div>
                <p class="text-gov-fg-strong mb-2">{{ shownRule.instant ? t('c_setupstage8.home_rule_instant') : t('c_setupstage8.home_rule_window', { days: shownRule.days }) }}</p>
                <p class="text-gov-fg-muted mb-2">{{ t('c_setupstage8.home_wake') }}</p>
                <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.home_wallet') }}</p>
                <label class="flex items-start gap-3 mb-4 text-gov-fg-strong">
                    <input v-model="consent" type="checkbox">
                    <span>{{ t('c_setupstage8.home_consent') }}</span>
                </label>
                <button type="button" class="btn btn--primary" :disabled="busy || !found || !consent" @click="declare">{{ t('c_setupstage8.home_declare') }}</button>
            </template>
        </section>

        <!-- S8.5 Host for other boxes -->
        <section v-else-if="part === 'host'">
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.host_title') }}</h1>
            <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.host_intro') }}</p>
            <div class="grid gap-3 mb-6" role="radiogroup" :aria-label="t('c_setupstage8.host_intro')">
                <button v-for="p in policies" :key="p" type="button" role="radio" :aria-checked="chosenPolicy === p ? 'true' : 'false'"
                    class="rounded border p-4 text-left" :class="chosenPolicy === p ? 'border-emerald-600' : 'border-gov-border'" @click="chosenPolicy = p">
                    <strong class="block text-gov-fg">{{ t('c_setupstage8.host_' + p) }}</strong>
                    <span class="block text-gov-fg-muted text-sm">{{ t('c_setupstage8.host_' + p + '_note') }}</span>
                </button>
            </div>
            <p v-if="waiting > 0" class="text-gov-fg-strong mb-4">
                {{ t('c_setupstage8.host_waiting', { count: waiting }) }}
                <Link :href="queue_href" class="text-status-success underline">{{ t('c_setupstage8.host_queue') }}</Link>
            </p>
            <button type="button" class="btn btn--primary" :disabled="busy" @click="saveHost">{{ t('c_setupstage8.save') }}</button>
        </section>

        <!-- S8.6 Walk the community tools -->
        <section v-else-if="part === 'walk' && current">
            <h1 class="text-2xl font-semibold text-gov-fg mb-1">{{ t('c_setupstage8.walk_title') }}</h1>
            <p class="text-gov-fg-subtle mb-4">{{ t('c_setupstage8.walk_page', { page, pages }) }}</p>
            <h2 class="text-xl font-semibold text-gov-fg mb-2">{{ t('c_setupstage8.walk_' + current.key + '_title') }}</h2>
            <p class="text-gov-fg-muted mb-4">{{ t('c_setupstage8.walk_' + current.key + '_intro') }}</p>
            <p v-if="current.key === 'place'" class="mb-4">
                <Link v-if="placeHref" :href="placeHref" class="text-status-success underline">{{ t('c_setupstage8.walk_place_yours', { place: place.name }) }}</Link>
                <span v-else class="text-gov-fg-muted">{{ t('c_setupstage8.walk_place_none') }}</span>
            </p>
            <ul class="grid gap-3 mb-6">
                <li v-for="stop in current.stops" :key="stop.index" class="rounded border border-gov-border p-3">
                    <strong class="block text-gov-fg">{{ stopTitle(stop) }}</strong>
                    <span class="block text-gov-fg-muted text-sm mb-1">{{ stopBlurb(stop) }}</span>
                    <Link :href="stop.link" class="text-status-success underline text-sm">{{ t('c_setupstage8.walk_open') }}</Link>
                </li>
            </ul>
            <div v-if="current.key === 'elections'" class="mb-6 grid gap-3">
                <p class="text-gov-fg-strong">
                    {{ t('c_setupstage8.walk_room') }}
                    <Link :href="pageHref('rooms')" class="text-status-success underline">{{ t('c_setupstage8.walk_room_link') }}</Link>
                </p>
                <p class="text-gov-fg-muted">{{ t('c_setupstage8.walk_guest_note') }}</p>
                <div class="flex flex-wrap items-center gap-3">
                    <button v-if="guests.calls_ready" type="button" class="btn btn--ghost" :disabled="guestBusy" @click="inviteGuest">{{ t('c_setupstage8.walk_invite_guest') }}</button>
                    <span v-else class="text-gov-fg-muted">{{ t('c_setupstage8.walk_calls_off') }}</span>
                    <Link v-if="guests.walk_in_href" :href="guests.walk_in_href" class="btn btn--ghost">{{ t('c_setupstage8.walk_join_guest') }}</Link>
                </div>
                <p v-if="guestError" role="status" class="text-status-warning">{{ guestError }}</p>
            </div>
            <p v-if="current.key === 'courts'" class="mb-6 flex flex-wrap gap-4">
                <Link :href="pageHref('marketplace')" class="text-status-success underline">{{ t('c_setupstage8.walk_market') }}</Link>
                <Link href="/setup/walk/S8.4a" class="text-status-success underline">{{ t('c_setupstage8.walk_money') }}</Link>
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <button v-if="page > 1" type="button" class="btn btn--ghost" @click="goPage(page - 1)">{{ t('c_setupstage8.back') }}</button>
                <button v-if="page < pages" type="button" class="btn btn--primary" @click="goPage(page + 1)">{{ t('c_setupstage8.walk_next') }}</button>
                <button v-else type="button" class="btn btn--primary" :disabled="busy" @click="finishWalk">{{ t('c_setupstage8.walk_finish') }}</button>
                <Link :href="deeperHref" class="btn btn--ghost">{{ t('c_setupstage8.walk_deeper') }}</Link>
                <LearnLink class="text-status-success underline">{{ t('c_setupstage8.learn_open') }}</LearnLink>
            </div>
        </section>
    </div>
</template>
