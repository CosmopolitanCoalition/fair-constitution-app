<script setup>
/**
 * Setup flow wave V2, lane join (W-0780): the page of the join steps of the setup flow.
 *
 *   household_here  S2.3 join a household on this box
 *   household_away  S2.4 join a household that lives on another box (link the box, then ask)
 *   pair            S2.5 a satellite pairs with its main box (link the box, then 'Make this my own box')
 *   calendar        S2.6 a shared calendar for the household
 *   organization    S2.7 start or join an organization, with the money tiles
 *   search          S3.2 find community boxes
 *   community       S3.3 ask to join a community box (link the box, then ask), with the payments switch
 *   tree_name       S3.5 the name of this box in the community tree
 *
 * Prop contract (W-0768): all data arrives through defineProps; the part comes from props.part
 * (the step list gives these steps no page row). Every save goes through useSetupSubmit, so the
 * rehearsal shows this same page with sample props and saves nothing. A save that keeps the
 * person on the step answers with the address of this step, so the page opens again with fresh
 * props: each half of a chained page resumes where it stopped.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import QrCode from '@/Components/Sharing/QrCode.vue'
import { useSetupSubmit } from '@/composables/useSetupSubmit'

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    setup: { type: Object, required: true },
    part: { type: String, required: true },
    half: { type: String, default: null },
    chain: { type: Object, default: null },
    peers: { type: Array, default: () => [] },
    request: { type: Object, default: null },
    // S2.3
    invitations: { type: Array, default: () => [] },
    joined: { type: Array, default: () => [] },
    // S2.5
    main_box_url: { type: String, default: null },
    approve_url: { type: String, default: null },
    poll_url: { type: String, default: null },
    email: { type: String, default: '' },
    main: { type: Object, default: null },
    // S2.6
    households: { type: Array, default: () => [] },
    // S2.7
    card: { type: Object, default: null },
    request_here: { type: Object, default: null },
    request_away: { type: Object, default: null },
    // S3.2
    results: { type: Array, default: () => [] },
    search_url: { type: String, default: null },
    picked: { type: String, default: null },
    lan_known: { type: Boolean, default: false },
    // S3.3
    share: { type: Array, default: () => [] },
    share_on: { type: Array, default: () => [] },
    economy: { type: Boolean, default: false },
    // S3.5
    name: { type: String, default: null },
    suggestion: { type: String, default: null },
    linked: { type: Boolean, default: false },
})

const { busy, error, send } = useSetupSubmit(() => props.setup, t)
const rehearsal = computed(() => props.setup?.mode === 'rehearsal')
const chained = computed(() => ['household_away', 'pair', 'community'].includes(props.part) || (props.part === 'organization' && orgCard.value === 'away'))
const stage = computed(() => props.half || props.chain?.half || 'connect')
const connection = computed(() => props.chain?.connection || null)

// The connect half: type the address, compare the digits, confirm.
const address = ref(props.chain?.address || props.main_box_url || props.picked || '')
const connect = () => send({ action: 'connect', address: address.value })
const allow = () => send({ action: 'allow' })
const confirmDigits = () => send({ action: 'confirm', connection: connection.value?.id })
const mismatch = () => send({ action: 'refuse', connection: connection.value?.id, mismatch: true })
const resend = () => send({ action: 'resend', connection: connection.value?.id })
const checkAgain = () => router.reload()

// The join half: the box it goes to. The link the page just made comes first.
const peer = ref(props.chain?.peer_id || props.peers[0]?.id || '')

// S2.3 and S2.4: the email address of a head of the household.
const headEmail = ref('')
const answerInvite = (household, accept) => send({ action: accept ? 'accept' : 'refuse', household })
const askHere = () => send({ action: 'ask', email: headEmail.value })
const askAway = () => send({ action: 'join', peer: peer.value, email: headEmail.value })

// S2.5: make this my own box. While the request waits, ask the satellite page every few seconds.
const makeOwn = () => send({ action: 'own', peer: peer.value })
let pollTimer = null
async function pollMain() {
    try {
        const r = await fetch(props.poll_url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        const j = await r.json().catch(() => ({}))
        if (r.ok && j.main) {
            clearInterval(pollTimer)
            router.reload()
        }
    } catch {
        // The box did not answer for a moment. The next round asks again.
    }
}
onMounted(() => {
    if (props.part === 'pair' && stage.value === 'waiting' && props.poll_url && !rehearsal.value) {
        pollTimer = setInterval(pollMain, 5000)
    }
})
onBeforeUnmount(() => clearInterval(pollTimer))

// S2.6
const makeCalendar = household => send({ household })

// S2.7: three cards, then the start form with the money tiles.
const orgCard = ref(props.request_away ? 'away' : null)
const orgName = ref('')
const orgType = ref(props.card?.types?.[0] || 'informal')
const tiles = ref([])
function toggleTile(tile) {
    if (tile === 'none') { tiles.value = tiles.value.includes('none') ? [] : ['none']; return }
    const rest = tiles.value.filter(x => x !== 'none')
    tiles.value = rest.includes(tile) ? rest.filter(x => x !== tile) : [...rest, tile]
}
const orgCode = ref('')
const startOrg = () => send({ action: 'start', name: orgName.value, type: orgType.value, tiles: tiles.value })
const joinOrgHere = () => send({ action: 'here', code: orgCode.value })
const joinOrgAway = () => send({ action: 'away', peer: peer.value, code: orgCode.value })

// S3.2: the search. 'Look on my home network' asks first.
const query = ref('')
const found = ref(props.results)
const searching = ref(false)
const searchError = ref(null)
const askLan = ref(false)
async function search(lan = false) {
    if (!props.search_url) return
    searching.value = true
    searchError.value = null
    askLan.value = false
    try {
        const qs = new URLSearchParams({ q: query.value, lan: lan ? '1' : '0' })
        const r = await fetch(`${props.search_url}?${qs}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        const j = await r.json().catch(() => ({}))
        if (!r.ok) throw new Error(j.message || t('c_setupjoin.search_failed'))
        found.value = Array.isArray(j.results) ? j.results : []
        searchError.value = j.lan_error || null
    } catch (e) {
        searchError.value = e.message
    } finally {
        searching.value = false
    }
}
const typed = ref(props.picked || '')
const pick = url => send({ address: url })

// S3.3: what to share, and the payments switch (off by default).
const shareOn = ref([...props.share_on])
const payments = ref(props.economy)
const askCommunity = () => send({ action: 'join', peer: peer.value, scopes: shareOn.value, economy: payments.value })

// S3.5
const treeName = ref(props.name || props.suggestion || '')
const saveName = () => send({ name: treeName.value })

const sourceKey = s => ({ bootstrap: 'c_setupjoin.source_front_door', directory: 'c_setupjoin.source_directory', lan: 'c_setupjoin.source_lan' }[s] || 'c_setupjoin.source_directory')
const statusKey = s => ({ pending: 'c_setupjoin.status_waiting', approved: 'c_setupjoin.status_approved', refused: 'c_setupjoin.status_refused', withdrawn: 'c_setupjoin.status_withdrawn' }[s] || 'c_setupjoin.status_waiting')

const btn = 'min-h-14 px-6 text-lg rounded-md disabled:bg-gray-700 disabled:text-gray-500'
const primary = `${btn} bg-emerald-600 hover:bg-emerald-500 text-white`
const plain = `${btn} border border-gov-border-strong text-gov-fg-strong`
const input = 'w-full bg-gov-surface-2 border border-gov-border rounded px-4 py-3 text-lg text-gov-fg'
const box = 'bg-gov-surface border border-gov-border rounded-xl p-5'
</script>

<template>
    <main class="max-w-3xl mx-auto px-4 py-8 space-y-6">
        <header>
            <h1 class="text-2xl font-semibold text-gov-fg mb-2">{{ t(`c_setupjoin.${part}_title`) }}</h1>
            <p class="text-gov-fg-muted">{{ t(`c_setupjoin.${part}_intro`) }}</p>
        </header>

        <p v-if="error" role="alert" class="text-status-danger">{{ error }}</p>

        <!-- S2.3 Join a household on this box -->
        <section v-if="part === 'household_here'" class="space-y-4">
            <div v-for="h in joined" :key="h.household_id" :class="box">
                <p class="text-status-success">{{ t('c_setupjoin.household_joined', { name: h.name }) }}</p>
            </div>
            <div v-for="inv in invitations" :key="inv.household_id" :class="box">
                <p class="text-gov-fg text-lg">{{ inv.by ? t('c_setupjoin.household_invited_by', { name: inv.name, by: inv.by }) : t('c_setupjoin.household_invited', { name: inv.name }) }}</p>
                <div class="mt-3 flex flex-wrap gap-3">
                    <button type="button" :class="primary" :disabled="busy" @click="answerInvite(inv.household_id, true)">{{ t('c_setupjoin.accept') }}</button>
                    <button type="button" :class="plain" :disabled="busy" @click="answerInvite(inv.household_id, false)">{{ t('c_setupjoin.refuse') }}</button>
                </div>
            </div>
            <p v-if="!invitations.length" class="text-gov-fg-muted">{{ t('c_setupjoin.household_none_waiting') }}</p>
            <form :class="box" @submit.prevent="askHere">
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.head_email') }}</span>
                    <input v-model="headEmail" type="email" maxlength="190" autocomplete="off" :class="input" />
                    <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_setupjoin.head_email_note') }}</span>
                </label>
                <button type="submit" class="mt-3" :class="primary" :disabled="busy || !headEmail.trim()">{{ t('c_setupjoin.ask_to_join') }}</button>
            </form>
            <p v-if="request" role="status" class="text-status-info">{{ t(statusKey(request.status)) }} {{ request.target }}</p>
        </section>

        <!-- The connect half of a chained page: link the box, compare the digits. -->
        <section v-if="chained && ['connect', 'confirm'].includes(stage)" class="space-y-4" data-half="connect">
            <h2 class="text-xl text-gov-fg">{{ t('c_setupjoin.half_1') }}</h2>
            <template v-if="chain && !chain.links_on">
                <p class="text-gov-fg-strong">{{ t('c_setupjoin.links_off') }}</p>
                <button v-if="chain.operator" type="button" :class="primary" :disabled="busy" @click="allow">{{ t('c_setupjoin.links_allow') }}</button>
            </template>
            <template v-else-if="stage === 'connect'">
                <form v-if="chain && chain.operator" :class="box" @submit.prevent="connect">
                    <label class="block">
                        <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.other_address') }}</span>
                        <input v-model="address" type="text" inputmode="url" maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://box.example.org" :class="input" />
                        <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_setupjoin.reach_first') }}</span>
                    </label>
                    <button type="submit" class="mt-3" :class="primary" :disabled="busy || !address.trim()">{{ t('c_setupjoin.connect') }}</button>
                </form>
                <p v-else class="text-status-warning">{{ t('c_setupjoin.owner_links_boxes') }}</p>
                <p v-if="chain && chain.this_box" class="text-sm text-gov-fg-subtle">{{ t('c_setupjoin.this_box_address', { address: chain.this_box }) }}</p>
            </template>
            <div v-else-if="connection" :class="box">
                <p class="text-gov-fg-strong">{{ t('c_setupjoin.compare_digits', { node: connection.node }) }}</p>
                <p class="my-4 font-mono text-3xl text-gov-fg tracking-wider" aria-live="polite">{{ connection.fingerprint }}</p>
                <p v-if="connection.confirmed_here && !connection.confirmed_there" role="status" class="text-status-info">{{ t('c_setupjoin.waiting_other_owner') }}</p>
                <div class="flex flex-wrap gap-3">
                    <button v-if="connection.can_confirm" type="button" :class="primary" :disabled="busy" @click="confirmDigits">{{ t('c_setupjoin.digits_match') }}</button>
                    <button v-if="connection.can_refuse" type="button" :class="plain" :disabled="busy" @click="mismatch">{{ t('c_setupjoin.digits_differ') }}</button>
                    <button v-if="connection.can_resend" type="button" :class="plain" :disabled="busy" @click="resend">{{ t('c_setupjoin.send_again') }}</button>
                    <button type="button" :class="plain" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</button>
                </div>
            </div>
        </section>

        <!-- S2.4 the join half: ask to join a household on the linked box. -->
        <section v-if="part === 'household_away' && stage === 'join'" class="space-y-4" data-half="join">
            <h2 class="text-xl text-gov-fg">{{ t('c_setupjoin.half_2') }}</h2>
            <form :class="box" @submit.prevent="askAway">
                <label v-if="peers.length > 1 || !chain?.peer_id" class="block mb-3">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.which_box') }}</span>
                    <select v-model="peer" :class="input"><option v-for="p in peers" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                </label>
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.head_email') }}</span>
                    <input v-model="headEmail" type="email" maxlength="190" autocomplete="off" :class="input" />
                </label>
                <button type="submit" class="mt-3" :class="primary" :disabled="busy || !peer || !headEmail.trim()">{{ t('c_setupjoin.ask_to_join') }}</button>
            </form>
        </section>

        <!-- S2.5 the join half: make this my own box, then wait with the QR code of the approval page. -->
        <section v-if="part === 'pair'" class="space-y-4">
            <p class="text-gov-fg-muted">{{ t('c_setupjoin.pair_same_email', { email }) }}</p>
            <form v-if="stage === 'join'" :class="box" data-half="join" @submit.prevent="makeOwn">
                <h2 class="text-xl text-gov-fg mb-3">{{ t('c_setupjoin.half_2') }}</h2>
                <button type="submit" :class="primary" :disabled="busy || !peer">{{ t('c_setupjoin.make_own_box') }}</button>
                <p class="text-sm text-gov-fg-subtle mt-2">{{ t('c_setupjoin.make_own_box_note') }}</p>
            </form>
            <div v-if="stage === 'waiting'" :class="box">
                <p role="status" class="text-status-info">{{ t('c_setupjoin.pair_waiting') }}</p>
                <template v-if="approve_url">
                    <QrCode class="mt-4" :value="approve_url" :label="t('c_setupjoin.pair_qr_label')" />
                    <p class="text-sm text-gov-fg-subtle mt-2">{{ t('c_setupjoin.pair_qr_note') }}</p>
                </template>
                <button type="button" class="mt-3" :class="plain" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</button>
            </div>
            <p v-if="stage === 'done'" class="text-status-success">{{ t('c_setupjoin.pair_done', { name: main?.name || '' }) }}</p>
        </section>

        <!-- S2.6 Shared calendar -->
        <section v-if="part === 'calendar'" class="space-y-4">
            <div v-for="h in households" :key="h.id" :class="box">
                <p class="text-gov-fg text-lg">{{ h.name }}</p>
                <p v-if="h.has_calendar" class="text-status-success mt-2">{{ t('c_setupjoin.calendar_ready') }}</p>
                <button v-else type="button" class="mt-3" :class="primary" :disabled="busy" @click="makeCalendar(h.id)">{{ t('c_setupjoin.calendar_yes') }}</button>
            </div>
            <p v-if="!households.length" class="text-gov-fg-muted">{{ t('c_setupjoin.calendar_no_household') }}</p>
        </section>

        <!-- S2.7 Start or join an organization -->
        <section v-if="part === 'organization'" class="space-y-4">
            <p class="text-gov-fg-muted">{{ t('c_setupjoin.org_what') }}</p>
            <div class="grid md:grid-cols-3 gap-4" role="radiogroup" :aria-label="t('c_setupjoin.organization_title')">
                <button v-for="c in ['start', 'here', 'away']" :key="c" type="button" role="radio" :aria-checked="orgCard === c ? 'true' : 'false'"
                    class="min-h-24 text-left bg-gov-surface border rounded-xl p-5" :class="orgCard === c ? 'border-emerald-600' : 'border-gov-border hover:border-gov-border-strong'"
                    @click="orgCard = c">
                    <span class="block text-gov-fg text-lg">{{ t(`c_setupjoin.org_card_${c}`) }}</span>
                </button>
            </div>

            <form v-if="orgCard === 'start'" :class="box" class="space-y-3" @submit.prevent="startOrg">
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.org_name') }}</span>
                    <input v-model="orgName" type="text" maxlength="160" :class="input" />
                </label>
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.org_type') }}</span>
                    <select v-model="orgType" :class="input"><option v-for="ty in card?.types || []" :key="ty" :value="ty">{{ t(`c_setupjoin.org_type_${ty}`) }}</option></select>
                </label>
                <fieldset>
                    <legend class="text-gov-fg-strong mb-2">{{ t('c_setupjoin.money_question') }}</legend>
                    <div class="grid md:grid-cols-3 gap-3">
                        <button v-for="tile in card?.money_tiles || []" :key="tile" type="button" :aria-pressed="tiles.includes(tile) ? 'true' : 'false'"
                            class="min-h-14 text-left bg-gov-surface-2 border rounded-lg px-4 py-3" :class="tiles.includes(tile) ? 'border-emerald-600 text-gov-fg' : 'border-gov-border text-gov-fg-strong'"
                            @click="toggleTile(tile)">{{ t(`c_setupjoin.money_${tile}`) }}</button>
                    </div>
                    <p class="text-sm text-gov-fg-subtle mt-2">{{ t('c_setupjoin.money_later') }}</p>
                </fieldset>
                <button type="submit" :class="primary" :disabled="busy || orgName.trim().length < 2">{{ t('c_setupjoin.org_start') }}</button>
            </form>

            <form v-if="orgCard === 'here'" :class="box" @submit.prevent="joinOrgHere">
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.org_code') }}</span>
                    <input v-model="orgCode" type="text" maxlength="190" autocomplete="off" :class="input" />
                    <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_setupjoin.org_code_note') }}</span>
                </label>
                <button type="submit" class="mt-3" :class="primary" :disabled="busy || !orgCode.trim()">{{ t('c_setupjoin.ask_to_join') }}</button>
                <p v-if="request_here" role="status" class="text-status-info mt-2">{{ t(statusKey(request_here.status)) }} {{ request_here.target }}</p>
            </form>

            <template v-if="orgCard === 'away'">
                <p v-if="!chain?.operator" class="text-status-warning">{{ t('c_setupjoin.org_away_owner_only') }}</p>
                <form v-else-if="stage === 'join'" :class="box" data-half="join" @submit.prevent="joinOrgAway">
                    <h2 class="text-xl text-gov-fg mb-3">{{ t('c_setupjoin.half_2') }}</h2>
                    <label class="block">
                        <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.org_code') }}</span>
                        <input v-model="orgCode" type="text" maxlength="190" autocomplete="off" :class="input" />
                    </label>
                    <button type="submit" class="mt-3" :class="primary" :disabled="busy || !peer || !orgCode.trim()">{{ t('c_setupjoin.ask_to_join') }}</button>
                </form>
                <p v-if="request_away" role="status" class="text-status-info">{{ t(statusKey(request_away.status)) }} {{ request_away.node }}</p>
            </template>

            <ul v-if="card?.plans?.length" class="space-y-2">
                <li v-for="p in card.plans" :key="p.id" :class="box">
                    <span class="text-gov-fg">{{ p.name }}</span>
                    <span v-if="p.status === 'planned'" class="block text-status-warning text-sm">{{ t('c_setupjoin.org_plan_waits') }}</span>
                </li>
            </ul>
        </section>

        <!-- S3.2 Find community boxes -->
        <section v-if="part === 'search'" class="space-y-4">
            <form :class="box" class="flex flex-wrap gap-3 items-end" @submit.prevent="search(false)">
                <label class="block flex-1 min-w-60">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.search_label') }}</span>
                    <input v-model="query" type="search" maxlength="120" :class="input" />
                </label>
                <button type="submit" :class="primary" :disabled="searching || !search_url">{{ t('c_setupjoin.search') }}</button>
            </form>
            <div v-if="lan_known" :class="box">
                <button v-if="!askLan" type="button" :class="plain" :disabled="searching || !search_url" @click="askLan = true">{{ t('c_setupjoin.lan_look') }}</button>
                <template v-else>
                    <p class="text-gov-fg-strong">{{ t('c_setupjoin.lan_ask') }}</p>
                    <div class="mt-3 flex gap-3">
                        <button type="button" :class="primary" :disabled="searching" @click="search(true)">{{ t('c_setupjoin.yes') }}</button>
                        <button type="button" :class="plain" @click="askLan = false">{{ t('c_setupjoin.no') }}</button>
                    </div>
                </template>
            </div>
            <p v-if="searching" role="status" class="text-gov-fg-muted">{{ t('c_setupjoin.searching') }}</p>
            <p v-if="searchError" role="alert" class="text-status-warning">{{ searchError }}</p>
            <ul class="space-y-3" :aria-label="t('c_setupjoin.results')">
                <li v-for="r in found" :key="r.url" :class="box" class="flex flex-wrap items-center gap-3 justify-between">
                    <div>
                        <p class="text-gov-fg text-lg">{{ r.name }}</p>
                        <p class="text-sm text-gov-fg-muted break-all">{{ r.url }}</p>
                        <p v-if="r.runs" class="text-sm text-gov-fg-muted">{{ t('c_setupjoin.runs_by', { who: r.runs }) }}</p>
                        <p class="text-xs text-gov-fg-subtle">{{ t(sourceKey(r.source)) }}</p>
                    </div>
                    <button type="button" :class="primary" :disabled="busy" @click="pick(r.url)">{{ t('c_setupjoin.ask_to_join') }}</button>
                </li>
            </ul>
            <p v-if="!found.length && !searching" class="text-gov-fg-muted">{{ t('c_setupjoin.no_results') }}</p>
            <form :class="box" @submit.prevent="pick(typed)">
                <label class="block">
                    <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.know_address') }}</span>
                    <input v-model="typed" type="text" inputmode="url" maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://box.example.org" :class="input" />
                </label>
                <button type="submit" class="mt-3" :class="primary" :disabled="busy || !typed.trim()">{{ t('c_setupjoin.use_address') }}</button>
            </form>
        </section>

        <!-- S3.3 the join half: what to share, the payments switch, send. -->
        <section v-if="part === 'community'" class="space-y-4">
            <form v-if="stage === 'join'" :class="box" class="space-y-3" data-half="join" @submit.prevent="askCommunity">
                <h2 class="text-xl text-gov-fg">{{ t('c_setupjoin.half_2') }}</h2>
                <fieldset>
                    <legend class="text-gov-fg-strong mb-2">{{ t('c_setupjoin.share_what') }}</legend>
                    <label v-for="s in share" :key="s" class="flex items-center gap-3 min-h-11 text-gov-fg-strong">
                        <input v-model="shareOn" type="checkbox" :value="s" class="h-5 w-5" />{{ t(`c_setupjoin.share_${s}`) }}
                    </label>
                </fieldset>
                <label class="flex items-center gap-3 min-h-11 text-gov-fg-strong">
                    <input v-model="payments" type="checkbox" role="switch" class="h-5 w-5" />{{ t('c_setupjoin.payments_switch') }}
                </label>
                <p class="text-sm text-gov-fg-subtle">{{ t('c_setupjoin.payments_note') }}</p>
                <button type="submit" :class="primary" :disabled="busy || !peer || (!shareOn.length && !payments)">{{ t('c_setupjoin.send_request') }}</button>
            </form>
            <p class="text-gov-fg-muted">{{ t('c_setupjoin.community_link_note') }}</p>
        </section>

        <!-- The status of a request on a chained page. -->
        <section v-if="chained && ['waiting', 'done'].includes(stage) && part !== 'pair'" :class="box">
            <p role="status" :class="stage === 'done' ? 'text-status-success' : 'text-status-info'">
                {{ stage === 'done' ? t('c_setupjoin.status_approved') : (part === 'household_away' ? t('c_setupjoin.waiting_adult') : t('c_setupjoin.status_waiting')) }}
            </p>
            <p v-if="request?.note" class="text-gov-fg-muted mt-2">{{ request.note }}</p>
            <button v-if="stage === 'waiting'" type="button" class="mt-3" :class="plain" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</button>
        </section>

        <!-- S3.5 Your name in the tree -->
        <form v-if="part === 'tree_name'" :class="box" class="space-y-3" @submit.prevent="saveName">
            <p v-if="!linked" class="text-status-warning">{{ t('c_setupjoin.tree_not_linked') }}</p>
            <label class="block">
                <span class="block text-gov-fg-strong mb-1">{{ t('c_setupjoin.tree_label') }}</span>
                <input v-model="treeName" type="text" maxlength="255" autocomplete="off" spellcheck="false" :class="input" />
                <span v-if="suggestion" class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_setupjoin.tree_suggestion', { name: suggestion }) }}</span>
                <span class="block text-sm text-gov-fg-subtle mt-1">{{ t('c_setupjoin.tree_note') }}</span>
            </label>
            <button type="submit" :class="primary" :disabled="busy || !treeName.trim()">{{ t('c_setupjoin.save') }}</button>
        </form>

        <nav class="flex flex-wrap gap-3 pt-2">
            <Link v-if="setup.back_url" :href="setup.back_url" :class="plain" class="flex items-center">{{ t('c_setupjoin.back') }}</Link>
            <Link v-if="setup.next_url" :href="setup.next_url" :class="plain" class="flex items-center">{{ chained ? t('c_setupjoin.finish_later') : t('c_setupjoin.skip') }}</Link>
        </nav>
    </main>
</template>
