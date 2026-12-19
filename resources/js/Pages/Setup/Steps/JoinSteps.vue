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
 *
 * Lane polish-2: the page in the first-start pattern (Setup/StepFrame, Setup/ChoiceCards): the
 * frame gives the head, Back and the checklist link; skip or 'finish later' sits in the nav row.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import QrCode from '@/Components/Sharing/QrCode.vue'
import StepFrame from '@/Components/Setup/StepFrame.vue'
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue'
import Btn from '@/Components/Ui/Btn.vue'
import Field from '@/Components/Ui/Field.vue'
import Icon from '@/Components/Ui/Icon.vue'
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
// 'None' stands alone: choosing it clears the others, and choosing another clears it.
const tileModel = computed({
    get: () => tiles.value,
    set: (next) => {
        const added = next.find(x => !tiles.value.includes(x))
        tiles.value = added === 'none' ? ['none'] : next.filter(x => x !== 'none')
    },
})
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

const treeFormId = 'join-tree-form'
const ORG_ICON = { start: 'plus', here: 'building', away: 'link' }
const SHARE_ICON = { members: 'users', calendar: 'calendar', messages: 'message-circle', datastore: 'database', storage: 'hard-drive', compute: 'cpu' }
</script>

<template>
    <StepFrame :title="t(`c_setupjoin.${part}_title`)" :setup="setup" :error="error || ''">
        <template #lede>{{ t(`c_setupjoin.${part}_intro`) }}</template>

        <!-- S2.3 Join a household on this box -->
        <template v-if="part === 'household_here'">
            <div v-for="h in joined" :key="h.household_id" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ t('c_setupjoin.household_joined', { name: h.name }) }}</p></div>
            <div v-for="inv in invitations" :key="inv.household_id" class="js-block">
                <p class="st-lede">{{ inv.by ? t('c_setupjoin.household_invited_by', { name: inv.name, by: inv.by }) : t('c_setupjoin.household_invited', { name: inv.name }) }}</p>
                <div class="wz-actions">
                    <Btn variant="primary" :disabled="busy" @click="answerInvite(inv.household_id, true)">{{ t('c_setupjoin.accept') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="answerInvite(inv.household_id, false)">{{ t('c_setupjoin.refuse') }}</Btn>
                </div>
            </div>
            <p v-if="!invitations.length">{{ t('c_setupjoin.household_none_waiting') }}</p>
            <form class="wz-form js-block" @submit.prevent="askHere">
                <Field :label="t('c_setupjoin.head_email')" :hint="t('c_setupjoin.head_email_note')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="headEmail" type="email" maxlength="190" autocomplete="off" class="field-input" :aria-describedby="describedBy" /></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy || !headEmail.trim()">{{ t('c_setupjoin.ask_to_join') }}</Btn></div>
            </form>
            <p v-if="request" role="status" class="wz-msg"><Icon name="clock" size="sm" />{{ t(statusKey(request.status)) }} {{ request.target }}</p>
        </template>

        <!-- The connect half of a chained page: link the box, compare the digits. -->
        <section v-if="chained && ['connect', 'confirm'].includes(stage)" class="js-block" data-half="connect">
            <h2>{{ t('c_setupjoin.half_1') }}</h2>
            <template v-if="chain && !chain.links_on">
                <p>{{ t('c_setupjoin.links_off') }}</p>
                <div v-if="chain.operator"><Btn variant="primary" :disabled="busy" @click="allow">{{ t('c_setupjoin.links_allow') }}</Btn></div>
            </template>
            <template v-else-if="stage === 'connect'">
                <form v-if="chain && chain.operator" class="wz-form" @submit.prevent="connect">
                    <Field :label="t('c_setupjoin.other_address')" :hint="t('c_setupjoin.reach_first')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="address" type="text" inputmode="url" maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://box.example.org" class="field-input" :aria-describedby="describedBy" /></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('c_setupjoin.connect') }}</Btn></div>
                </form>
                <p v-else class="wz-msg"><Icon name="lock" size="sm" />{{ t('c_setupjoin.owner_links_boxes') }}</p>
                <p v-if="chain && chain.this_box">{{ t('c_setupjoin.this_box_address', { address: chain.this_box }) }}</p>
            </template>
            <div v-else-if="connection">
                <p>{{ t('c_setupjoin.compare_digits', { node: connection.node }) }}</p>
                <p class="js-digits" aria-live="polite">{{ connection.fingerprint }}</p>
                <p v-if="connection.confirmed_here && !connection.confirmed_there" role="status" class="wz-msg"><Icon name="clock" size="sm" />{{ t('c_setupjoin.waiting_other_owner') }}</p>
                <div class="wz-actions">
                    <Btn v-if="connection.can_confirm" variant="primary" :disabled="busy" @click="confirmDigits">{{ t('c_setupjoin.digits_match') }}</Btn>
                    <Btn v-if="connection.can_refuse" variant="ghost" :disabled="busy" @click="mismatch">{{ t('c_setupjoin.digits_differ') }}</Btn>
                    <Btn v-if="connection.can_resend" variant="ghost" :disabled="busy" @click="resend">{{ t('c_setupjoin.send_again') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</Btn>
                </div>
            </div>
        </section>

        <!-- S2.4 the join half: ask to join a household on the linked box. -->
        <form v-if="part === 'household_away' && stage === 'join'" class="wz-form js-block" data-half="join" @submit.prevent="askAway">
            <h2>{{ t('c_setupjoin.half_2') }}</h2>
            <Field v-if="peers.length > 1 || !chain?.peer_id" :label="t('c_setupjoin.which_box')">
                <template #control="{ id }"><select :id="id" v-model="peer" class="select"><option v-for="p in peers" :key="p.id" :value="p.id">{{ p.name }}</option></select></template>
            </Field>
            <Field :label="t('c_setupjoin.head_email')">
                <template #control="{ id }"><input :id="id" v-model="headEmail" type="email" maxlength="190" autocomplete="off" class="field-input" /></template>
            </Field>
            <div><Btn type="submit" variant="primary" :disabled="busy || !peer || !headEmail.trim()">{{ t('c_setupjoin.ask_to_join') }}</Btn></div>
        </form>

        <!-- S2.5 the join half: make this my own box, then wait with the QR code of the approval page. -->
        <template v-if="part === 'pair'">
            <p>{{ t('c_setupjoin.pair_same_email', { email }) }}</p>
            <form v-if="stage === 'join'" class="wz-form js-block" data-half="join" @submit.prevent="makeOwn">
                <h2>{{ t('c_setupjoin.half_2') }}</h2>
                <div><Btn type="submit" variant="primary" :disabled="busy || !peer">{{ t('c_setupjoin.make_own_box') }}</Btn></div>
                <p>{{ t('c_setupjoin.make_own_box_note') }}</p>
            </form>
            <div v-if="stage === 'waiting'" class="js-block">
                <p role="status" class="wz-msg"><Icon name="clock" size="sm" />{{ t('c_setupjoin.pair_waiting') }}</p>
                <template v-if="approve_url">
                    <QrCode :value="approve_url" :label="t('c_setupjoin.pair_qr_label')" />
                    <p>{{ t('c_setupjoin.pair_qr_note') }}</p>
                </template>
                <div><Btn variant="ghost" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</Btn></div>
            </div>
            <p v-if="stage === 'done'" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ t('c_setupjoin.pair_done', { name: main?.name || '' }) }}</p>
        </template>

        <!-- S2.6 Shared calendar -->
        <template v-if="part === 'calendar'">
            <div v-for="h in households" :key="h.id" class="js-block">
                <p class="st-lede">{{ h.name }}</p>
                <p v-if="h.has_calendar" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" />{{ t('c_setupjoin.calendar_ready') }}</p>
                <div v-else><Btn variant="primary" :disabled="busy" @click="makeCalendar(h.id)"><Icon name="calendar" size="sm" />{{ t('c_setupjoin.calendar_yes') }}</Btn></div>
            </div>
            <p v-if="!households.length">{{ t('c_setupjoin.calendar_no_household') }}</p>
        </template>

        <!-- S2.7 Start or join an organization -->
        <template v-if="part === 'organization'">
            <p>{{ t('c_setupjoin.org_what') }}</p>
            <ChoiceCards v-model="orgCard" :label="t('c_setupjoin.organization_title')"
                :options="['start', 'here', 'away'].map((c) => ({ value: c, label: t(`c_setupjoin.org_card_${c}`), icon: ORG_ICON[c] }))" />

            <form v-if="orgCard === 'start'" class="wz-form js-block" @submit.prevent="startOrg">
                <Field :label="t('c_setupjoin.org_name')">
                    <template #control="{ id }"><input :id="id" v-model="orgName" type="text" maxlength="160" class="field-input" /></template>
                </Field>
                <Field :label="t('c_setupjoin.org_type')">
                    <template #control="{ id }"><select :id="id" v-model="orgType" class="select"><option v-for="ty in card?.types || []" :key="ty" :value="ty">{{ t(`c_setupjoin.org_type_${ty}`) }}</option></select></template>
                </Field>
                <ChoiceCards v-model="tileModel" multiple :label="t('c_setupjoin.money_question')"
                    :options="(card?.money_tiles || []).map((tile) => ({ value: tile, label: t(`c_setupjoin.money_${tile}`), icon: tile === 'none' ? 'x-circle' : 'wallet' }))" />
                <p>{{ t('c_setupjoin.money_later') }}</p>
                <div><Btn type="submit" variant="primary" :disabled="busy || orgName.trim().length < 2">{{ t('c_setupjoin.org_start') }}</Btn></div>
            </form>

            <form v-if="orgCard === 'here'" class="wz-form js-block" @submit.prevent="joinOrgHere">
                <Field :label="t('c_setupjoin.org_code')" :hint="t('c_setupjoin.org_code_note')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="orgCode" type="text" maxlength="190" autocomplete="off" class="field-input" :aria-describedby="describedBy" /></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy || !orgCode.trim()">{{ t('c_setupjoin.ask_to_join') }}</Btn></div>
                <p v-if="request_here" role="status" class="wz-msg"><Icon name="clock" size="sm" />{{ t(statusKey(request_here.status)) }} {{ request_here.target }}</p>
            </form>

            <template v-if="orgCard === 'away'">
                <p v-if="!chain?.operator" class="wz-msg"><Icon name="lock" size="sm" />{{ t('c_setupjoin.org_away_owner_only') }}</p>
                <form v-else-if="stage === 'join'" class="wz-form js-block" data-half="join" @submit.prevent="joinOrgAway">
                    <h2>{{ t('c_setupjoin.half_2') }}</h2>
                    <Field :label="t('c_setupjoin.org_code')">
                        <template #control="{ id }"><input :id="id" v-model="orgCode" type="text" maxlength="190" autocomplete="off" class="field-input" /></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy || !peer || !orgCode.trim()">{{ t('c_setupjoin.ask_to_join') }}</Btn></div>
                </form>
                <p v-if="request_away" role="status" class="wz-msg"><Icon name="clock" size="sm" />{{ t(statusKey(request_away.status)) }} {{ request_away.node }}</p>
            </template>

            <ul v-if="card?.plans?.length" class="wz-copy-list">
                <li v-for="p in card.plans" :key="p.id">
                    {{ p.name }}<template v-if="p.status === 'planned'">: {{ t('c_setupjoin.org_plan_waits') }}</template>
                </li>
            </ul>
        </template>

        <!-- S3.2 Find community boxes -->
        <template v-if="part === 'search'">
            <form class="wz-form" role="search" @submit.prevent="search(false)">
                <Field :label="t('c_setupjoin.search_label')">
                    <template #control="{ id }"><input :id="id" v-model="query" type="search" maxlength="120" class="field-input" /></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="searching || !search_url"><Icon name="search" size="sm" />{{ t('c_setupjoin.search') }}</Btn></div>
            </form>
            <div v-if="lan_known">
                <Btn v-if="!askLan" variant="secondary" :disabled="searching || !search_url" @click="askLan = true">{{ t('c_setupjoin.lan_look') }}</Btn>
                <template v-else>
                    <p>{{ t('c_setupjoin.lan_ask') }}</p>
                    <div class="wz-actions">
                        <Btn variant="primary" :disabled="searching" @click="search(true)">{{ t('c_setupjoin.yes') }}</Btn>
                        <Btn variant="ghost" @click="askLan = false">{{ t('c_setupjoin.no') }}</Btn>
                    </div>
                </template>
            </div>
            <p v-if="searching" role="status">{{ t('c_setupjoin.searching') }}</p>
            <p v-if="searchError" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" />{{ searchError }}</p>
            <ul class="wz-copy-list" :aria-label="t('c_setupjoin.results')">
                <li v-for="r in found" :key="r.url" class="js-result">
                    <span class="js-result-text">
                        <strong>{{ r.name }}</strong>
                        <span class="js-url">{{ r.url }}</span>
                        <span v-if="r.runs">{{ t('c_setupjoin.runs_by', { who: r.runs }) }}</span>
                        <span>{{ t(sourceKey(r.source)) }}</span>
                    </span>
                    <Btn variant="primary" :disabled="busy" @click="pick(r.url)">{{ t('c_setupjoin.ask_to_join') }}</Btn>
                </li>
            </ul>
            <p v-if="!found.length && !searching">{{ t('c_setupjoin.no_results') }}</p>
            <form class="wz-form js-block" @submit.prevent="pick(typed)">
                <Field :label="t('c_setupjoin.know_address')">
                    <template #control="{ id }"><input :id="id" v-model="typed" type="text" inputmode="url" maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://box.example.org" class="field-input" /></template>
                </Field>
                <div><Btn type="submit" variant="secondary" :disabled="busy || !typed.trim()">{{ t('c_setupjoin.use_address') }}</Btn></div>
            </form>
        </template>

        <!-- S3.3 the join half: what to share, the payments switch, send. -->
        <template v-if="part === 'community'">
            <form v-if="stage === 'join'" class="wz-form js-block" data-half="join" @submit.prevent="askCommunity">
                <h2>{{ t('c_setupjoin.half_2') }}</h2>
                <ChoiceCards v-model="shareOn" multiple :label="t('c_setupjoin.share_what')"
                    :options="share.map((s) => ({ value: s, label: t(`c_setupjoin.share_${s}`), icon: SHARE_ICON[s] || 'box' }))" />
                <label class="checkbox"><input v-model="payments" type="checkbox" role="switch" /><span>{{ t('c_setupjoin.payments_switch') }}</span></label>
                <p>{{ t('c_setupjoin.payments_note') }}</p>
                <div><Btn type="submit" variant="primary" :disabled="busy || !peer || (!shareOn.length && !payments)">{{ t('c_setupjoin.send_request') }}</Btn></div>
            </form>
            <p>{{ t('c_setupjoin.community_link_note') }}</p>
        </template>

        <!-- The status of a request on a chained page. -->
        <div v-if="chained && ['waiting', 'done'].includes(stage) && part !== 'pair'" class="js-block">
            <p role="status" class="wz-msg" :class="{ 'wz-msg--ok': stage === 'done' }">
                <Icon :name="stage === 'done' ? 'check' : 'clock'" size="sm" />
                {{ stage === 'done' ? t('c_setupjoin.status_approved') : (part === 'household_away' ? t('c_setupjoin.waiting_adult') : t('c_setupjoin.status_waiting')) }}
            </p>
            <p v-if="request?.note">{{ request.note }}</p>
            <div v-if="stage === 'waiting'"><Btn variant="ghost" :disabled="busy" @click="checkAgain">{{ t('c_setupjoin.check_again') }}</Btn></div>
        </div>

        <!-- S3.5 Your name in the tree -->
        <form v-if="part === 'tree_name'" :id="treeFormId" class="wz-form" @submit.prevent="saveName">
            <p v-if="!linked" class="wz-msg"><Icon name="info" size="sm" />{{ t('c_setupjoin.tree_not_linked') }}</p>
            <Field :label="t('c_setupjoin.tree_label')" :hint="suggestion ? t('c_setupjoin.tree_suggestion', { name: suggestion }) + ' ' + t('c_setupjoin.tree_note') : t('c_setupjoin.tree_note')">
                <template #control="{ id, describedBy }"><input :id="id" v-model="treeName" type="text" maxlength="255" autocomplete="off" spellcheck="false" class="field-input" :aria-describedby="describedBy" /></template>
            </Field>
        </form>

        <template #next>
            <Link v-if="setup.next_url" :href="setup.next_url" class="btn btn--ghost">{{ chained ? t('c_setupjoin.finish_later') : t('c_setupjoin.skip') }}</Link>
            <Btn v-if="part === 'tree_name'" type="submit" :form="treeFormId" variant="primary" :disabled="busy || !treeName.trim()">{{ t('c_setupjoin.save') }}</Btn>
        </template>
    </StepFrame>
</template>

<style scoped>
.js-block { display: flex; flex-direction: column; gap: var(--space-3); padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.js-digits { font-family: var(--font-mono, monospace); font-size: var(--text-2xl, 1.75rem); letter-spacing: .08em; overflow-wrap: anywhere; }
.js-result { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3); padding-block: var(--space-2); border-block-end: 1px solid var(--gov-border); }
.js-result-text { display: flex; flex-direction: column; gap: var(--space-1); min-inline-size: 0; }
.js-url { overflow-wrap: anywhere; color: var(--gov-fg-muted); }
</style>
