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
 *
 * Lane polish-2: each part is one screen in the first-start pattern (Setup/StepFrame,
 * Setup/ChoiceCards). The main act sits at the end of the nav row on every part.
 */
import { computed, onMounted, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import StepFrame from '@/Components/Setup/StepFrame.vue'
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue'
import Btn from '@/Components/Ui/Btn.vue'
import Field from '@/Components/Ui/Field.vue'
import CheckboxField from '@/Components/Ui/CheckboxField.vue'
import Icon from '@/Components/Ui/Icon.vue'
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
const formId = 's8-form'
const TITLES = { data: 'data_title', rules: 'rules_title', roles: 'roles_title', home: 'home_title', host: 'host_title', walk: 'walk_title' }
const LEDES = { rules: 'rules_intro', roles: 'roles_intro', home: 'home_intro', host: 'host_intro' }
const title = computed(() => (TITLES[part.value] ? t('c_setupstage8.' + TITLES[part.value]) : t('c_setupstage8.stage')))
const lede = computed(() => {
    if (part.value === 'home' && (!props.declares_here || homeState.value !== 'none')) return ''
    return LEDES[part.value] ? t('c_setupstage8.' + LEDES[part.value]) : ''
})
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
const saveAll = () => send({ mode: 'all' })
const saveSome = () => send({ mode: 'some', capabilities: chosen.value })
const anyLocked = computed(() => props.channels.some((c) => c.locked))
// One card per channel. A locked channel shows its state and cannot be changed here.
const channelOptions = computed(() => props.channels.map((c) => ({
    value: c.capability,
    label: c.established ? `${c.label} (${t('c_setupstage8.roles_on')})` : c.label,
    note: [c.what, c.needs_setup ? t('c_setupstage8.roles_needs_setup') : '', c.locked ? t('c_setupstage8.roles_locked') : (c.governed ? t('c_setupstage8.roles_governed') : '')].filter(Boolean).join(' '),
    icon: c.locked ? 'lock' : 'users',
    disabled: busy.value || !!c.locked,
})))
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
    <StepFrame :title="title" :setup="setup" :error="error || ''">
        <template v-if="lede" #lede>{{ lede }}</template>

        <!-- S8.1 Community data ready -->
        <template v-if="part === 'data'">
            <template v-if="state === 'ready'">
                <p class="st-lede">{{ t('c_setupstage8.data_ready') }}</p>
                <ul class="wz-copy-list">
                    <li>{{ t('c_setupstage8.data_places', { count: counts.places }) }}</li>
                    <li>{{ t('c_setupstage8.data_maps', { count: counts.maps }) }}</li>
                    <li>{{ t('c_setupstage8.data_chambers', { count: counts.chambers }) }}</li>
                </ul>
                <p>{{ t('c_setupstage8.data_people') }}</p>
                <div v-if="!learn_ready" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_setupstage8.data_learn') }}</p></div>
            </template>
            <template v-else-if="state === 'running'">
                <div role="status" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ t('c_setupstage8.data_running') }}</p></div>
                <p>{{ t('c_setupstage8.data_running_back') }}</p>
            </template>
            <div v-else role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ state === 'parked' ? t('c_setupstage8.data_parked') : t('c_setupstage8.data_empty') }}</p></div>
        </template>

        <!-- S8.2 Founding rules -->
        <template v-else-if="part === 'rules'">
            <p>{{ t('c_setupstage8.rules_kept') }}</p>
            <h2>{{ t('c_setupstage8.rules_hard') }}</h2>
            <ul class="wz-copy-list">
                <li v-for="rule in hard" :key="rule.id"><Icon name="lock" size="sm" /> {{ ruleText(rule) }} ({{ t('c_setupstage8.rules_locked') }})</li>
            </ul>
            <h2>{{ t('c_setupstage8.rules_amendable') }}</h2>
            <ul v-if="!editing" class="wz-copy-list">
                <li v-for="rule in amendable" :key="rule.id">{{ ruleText(rule) }}</li>
            </ul>
            <form v-if="editable && editing" :id="formId" class="wz-form" @submit.prevent="saveRules">
                <p>{{ t('c_setupstage8.rules_edit_intro') }}</p>
                <template v-for="rule in amendable" :key="rule.id">
                    <CheckboxField v-if="typeof rule.value === 'boolean'" v-model="draft[rule.id]">{{ t('c_setupstage8.rules_field_' + rule.id) }}</CheckboxField>
                    <Field v-else :label="t('c_setupstage8.rules_field_' + rule.id)">
                        <template #control="{ id }"><input :id="id" v-model.number="draft[rule.id]" type="number" :step="rule.id === 'initiative_petition_threshold_pct' ? '0.01' : '1'" class="field-input"></template>
                    </Field>
                </template>
            </form>
            <p v-if="!editable" class="wz-msg"><Icon name="lock" size="sm" />{{ t('c_setupstage8.rules_closed') }}</p>
        </template>

        <!-- S8.3 Founding roles and channels -->
        <template v-else-if="part === 'roles'">
            <div class="wz-msg"><Icon name="user" size="sm" /><p>{{ t('c_setupstage8.roles_owner', { name: owner }) }} {{ t('c_setupstage8.roles_owner_note') }}</p></div>
            <template v-if="open">
                <ChoiceCards v-model="chosen" multiple one :label="t('c_setupstage8.roles_title')" :options="channelOptions" />
                <p v-if="anyLocked">
                    {{ t('c_setupstage8.roles_locked_note') }}
                    <Link :href="console_href">{{ t('c_setupstage8.roles_console') }}</Link>
                </p>
            </template>
            <template v-else>
                <p>{{ t('c_setupstage8.roles_closed') }}</p>
                <p><Link :href="console_href">{{ t('c_setupstage8.roles_console') }}</Link></p>
            </template>
        </template>

        <!-- S8.4 Say where you live -->
        <template v-else-if="part === 'home'">
            <p v-if="!declares_here" class="st-lede">{{ t('c_setupstage8.home_elsewhere') }}</p>
            <template v-else-if="homeState !== 'none'">
                <div role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ homeState === 'confirmed' ? t('c_setupstage8.home_done') : t('c_setupstage8.home_waiting') }}</p></div>
                <CheckInDaysRow :data="check_in" always :residency_href="urls.residency" />
                <p>{{ t('c_setupstage8.home_wake') }}</p>
                <p><Link :href="urls.residency || '/civic/residency'">{{ t('c_setupstage8.home_page') }}</Link></p>
            </template>
            <template v-else>
                <div><Btn variant="secondary" :disabled="busy" @click="useLocation"><Icon name="map-pin" size="sm" />{{ t('c_setupstage8.home_locate') }}</Btn></div>
                <form v-if="address_lookup" class="wz-form" @submit.prevent="findAddress">
                    <Field :label="t('c_setupstage8.home_address_label')">
                        <template #control="{ id }"><input :id="id" v-model="address" type="text" autocomplete="street-address" class="field-input"></template>
                    </Field>
                    <div><Btn type="submit" variant="ghost">{{ t('c_setupstage8.home_address') }}</Btn></div>
                </form>
                <form class="wz-form" @submit.prevent="search">
                    <Field :label="t('c_setupstage8.home_search_label')">
                        <template #control="{ id }"><input :id="id" v-model="query" type="search" class="field-input"></template>
                    </Field>
                    <div><Btn type="submit" variant="ghost">{{ t('c_setupstage8.home_search') }}</Btn></div>
                </form>
                <ChoiceCards v-if="results.length" :model-value="found?.id ?? null" one :label="t('c_setupstage8.home_search_label')"
                    :options="results.map((row) => ({ value: row.id, label: row.name, note: row.parent_name || '', icon: 'map-pin' }))"
                    @update:model-value="(id) => pick(results.find((row) => row.id === id))" />
                <p v-if="lookError" role="status" class="wz-msg"><Icon name="alert-triangle" size="sm" />{{ lookError }}</p>
                <div v-if="found">
                    <h2>{{ t('c_setupstage8.home_chain') }}</h2>
                    <ol class="wz-copy-list">
                        <li v-for="row in chain" :key="row.id">{{ row.name }}</li>
                    </ol>
                </div>
                <p>{{ shownRule.instant ? t('c_setupstage8.home_rule_instant') : t('c_setupstage8.home_rule_window', { days: shownRule.days }) }}</p>
                <p>{{ t('c_setupstage8.home_wake') }}</p>
                <p>{{ t('c_setupstage8.home_wallet') }}</p>
                <CheckboxField v-model="consent">{{ t('c_setupstage8.home_consent') }}</CheckboxField>
            </template>
        </template>

        <!-- S8.5 Host for other boxes -->
        <template v-else-if="part === 'host'">
            <ChoiceCards v-model="chosenPolicy" one :label="t('c_setupstage8.host_intro')"
                :options="policies.map((p) => ({ value: p, label: t('c_setupstage8.host_' + p), note: t('c_setupstage8.host_' + p + '_note'), icon: p === 'open' ? 'unlock' : 'shield' }))" />
            <p v-if="waiting > 0">
                {{ t('c_setupstage8.host_waiting', { count: waiting }) }}
                <Link :href="queue_href">{{ t('c_setupstage8.host_queue') }}</Link>
            </p>
        </template>

        <!-- S8.6 Walk the community tools -->
        <template v-else-if="part === 'walk' && current">
            <p class="wz-count">{{ t('c_setupstage8.walk_page', { page, pages }) }}</p>
            <h2>{{ t('c_setupstage8.walk_' + current.key + '_title') }}</h2>
            <p>{{ t('c_setupstage8.walk_' + current.key + '_intro') }}</p>
            <p v-if="current.key === 'place'">
                <Link v-if="placeHref" :href="placeHref">{{ t('c_setupstage8.walk_place_yours', { place: place.name }) }}</Link>
                <span v-else>{{ t('c_setupstage8.walk_place_none') }}</span>
            </p>
            <ul class="wz-copy-list s8-stops">
                <li v-for="stop in current.stops" :key="stop.index">
                    <Link :href="stop.link"><strong>{{ stopTitle(stop) }}</strong></Link>
                    <span>{{ stopBlurb(stop) }}</span>
                </li>
            </ul>
            <template v-if="current.key === 'elections'">
                <p>
                    {{ t('c_setupstage8.walk_room') }}
                    <Link :href="pageHref('rooms')">{{ t('c_setupstage8.walk_room_link') }}</Link>
                </p>
                <p>{{ t('c_setupstage8.walk_guest_note') }}</p>
                <div class="wz-actions">
                    <Btn v-if="guests.calls_ready" variant="secondary" :disabled="guestBusy" @click="inviteGuest"><Icon name="user-plus" size="sm" />{{ t('c_setupstage8.walk_invite_guest') }}</Btn>
                    <span v-else>{{ t('c_setupstage8.walk_calls_off') }}</span>
                    <Link v-if="guests.walk_in_href" :href="guests.walk_in_href" class="btn btn--ghost">{{ t('c_setupstage8.walk_join_guest') }}</Link>
                </div>
                <p v-if="guestError" role="status" class="wz-msg"><Icon name="alert-triangle" size="sm" />{{ guestError }}</p>
            </template>
            <p v-if="current.key === 'courts'" class="wz-actions">
                <Link :href="pageHref('marketplace')">{{ t('c_setupstage8.walk_market') }}</Link>
                <Link href="/setup/walk/S8.4a">{{ t('c_setupstage8.walk_money') }}</Link>
            </p>
            <p class="wz-actions">
                <Link :href="deeperHref">{{ t('c_setupstage8.walk_deeper') }}</Link>
                <LearnLink>{{ t('c_setupstage8.learn_open') }}</LearnLink>
            </p>
        </template>

        <template #next>
            <template v-if="part === 'data'">
                <Btn v-if="state === 'ready'" variant="primary" :disabled="busy" @click="openCommunity">{{ busy ? t('c_setupstage8.saving') : t('c_setupstage8.data_open') }}</Btn>
                <Link v-else :href="downloads_href" class="btn btn--primary">{{ state === 'running' ? t('c_setupstage8.data_downloads') : t('c_setupstage8.data_parked_link') }}</Link>
            </template>
            <template v-else-if="part === 'rules' && editable">
                <template v-if="editing">
                    <Btn variant="ghost" :disabled="busy" @click="editing = false">{{ t('c_setupstage8.back') }}</Btn>
                    <Btn type="submit" :form="formId" variant="primary" :disabled="busy">{{ busy ? t('c_setupstage8.saving') : t('c_setupstage8.rules_save') }}</Btn>
                </template>
                <template v-else>
                    <Btn variant="ghost" :disabled="busy" @click="changeRules">{{ t('c_setupstage8.rules_change') }}</Btn>
                    <Btn variant="primary" :disabled="busy" @click="keepRules">{{ t('c_setupstage8.rules_keep') }}</Btn>
                </template>
            </template>
            <template v-else-if="part === 'roles' && open">
                <Btn variant="ghost" :disabled="busy" @click="skipRoles">{{ t('c_setupstage8.roles_skip') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !chosen.length" @click="saveSome">{{ t('c_setupstage8.roles_save') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="saveAll">{{ t('c_setupstage8.roles_all') }}</Btn>
            </template>
            <Btn v-else-if="part === 'home' && declares_here && homeState === 'none'" variant="primary" :disabled="busy || !found || !consent" @click="declare">{{ t('c_setupstage8.home_declare') }}</Btn>
            <Btn v-else-if="part === 'host'" variant="primary" :disabled="busy" @click="saveHost">{{ t('c_setupstage8.save') }}</Btn>
            <template v-else-if="part === 'walk' && current">
                <Btn v-if="page > 1" variant="ghost" @click="goPage(page - 1)">{{ t('c_setupstage8.back') }}</Btn>
                <Btn v-if="page < pages" variant="primary" @click="goPage(page + 1)">{{ t('c_setupstage8.walk_next') }}</Btn>
                <Btn v-else variant="primary" :disabled="busy" @click="finishWalk">{{ t('c_setupstage8.walk_finish') }}</Btn>
            </template>
        </template>
    </StepFrame>
</template>

<style scoped>
.s8-stops li { display: flex; flex-direction: column; gap: var(--space-1); padding-block: var(--space-2); border-block-end: 1px solid var(--gov-border); }
.s8-stops a { min-block-size: var(--frame-target, 2.75rem); display: inline-flex; align-items: center; }
</style>
