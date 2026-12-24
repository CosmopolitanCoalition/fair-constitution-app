<script setup>
/* Work row W-1108: the one list of connections as a page offers it. The first start
 * (Pages/FirstStart/steps/Accounts.vue) and the place in Settings (Pages/Personal/ConnectionOffer.vue)
 * both draw this component, so a person meets the same list in both.
 *
 * The list is App\Services\Integrations\ConnectionList for one owner: the person, a household or an
 * organization. It comes in groups. A group shows a few connections; one button shows the rest, so
 * nobody reads sixty names at once. For each connection the person:
 *   connects it now    a link to the page of its guide (the key is typed there, never here)
 *   puts it off        tonight, tomorrow, at the weekend, in a week, or on a day; a reminder comes then
 *   says no            it is offered no more, until the person asks for it again
 *   uses a phone       a code on this screen opens the same guide on the phone (HomeQr). The link works
 *                      one time. This screen asks the box every few seconds and goes on by itself when
 *                      the connection is saved.
 * No key is typed, shown or kept in this component. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
import { useLocaleFormat } from '@/composables/useLocaleFormat'
import HomeQr from '@/Pages/Flows/screens/HomeQr.vue'
import {
    PHONE_POLL_SECONDS, STATE_CHIPS, WHENS, groupCounts, guideHref, hiddenCount, laterBody, opensAtStart, ownerQuery, phoneNext, shownItems, today,
} from '@/lib/connectionOffers.js'

const props = defineProps({
    /** The list of one owner (ConnectionList::offered), or null while there is none. */
    list: { type: Object, default: null },
    /** The owners the person can connect for. With one owner no choice shows. */
    owners: { type: Array, default: () => [] },
    /** The words for "later" the box takes. */
    whens: { type: Array, default: () => WHENS },
    /** The page that offers the list, for the way back from a guide: 'first-start' or ''. */
    from: { type: String, default: '' },
    /** The look of the first start (large buttons). Without it: the look of a Settings page. */
    fs: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])
const { t } = useI18n()
const fmt = useLocaleFormat()
const w = (k, a) => t('c_connlist.' + k, a)

const list = ref(props.list)
watch(() => props.list, (v) => { list.value = v })
const owner = computed(() => list.value?.owner || null)
const busy = ref(false)
const error = ref('')
const said = ref('')
const whole = ref({})
const opened = ref({})
const laterFor = ref('')
const day = ref('')
const phoneFor = ref('')
const phone = ref(null)
let timer = null

const btn = (kind) => (props.fs
    ? ['fs-btn', kind === 'primary' ? 'fs-btn--primary' : kind === 'ghost' ? 'fs-btn--ghost' : '']
    : ['btn', 'btn--sm', kind === 'primary' ? 'btn--primary' : kind === 'ghost' ? 'btn--ghost' : 'btn--secondary'])
const href = (item) => guideHref(item.href, props.from)
const dayOf = (iso) => fmt.dateTime(iso, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })

async function call(url, method = 'GET', body = null) {
    busy.value = true
    error.value = ''
    try {
        const r = await csrfFetch(url, { method, headers: { 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
        const j = await r.json().catch(() => ({}))
        if (!r.ok) { error.value = j.message || w('failed'); return null }
        return j
    } catch {
        error.value = w('failed')
        return null
    } finally {
        busy.value = false
    }
}

function took(j) {
    if (j?.list) { list.value = j.list; emit('changed', j.list) }
    if (j?.message) said.value = j.message
}

async function load(next = owner.value) {
    const q = new URLSearchParams(ownerQuery(next)).toString()
    const j = await call('/connections/offer/data' + (q ? '?' + q : ''))
    if (j) took(j)
}

/* The button a person pressed can leave the page with its answer. Then the keyboard and the screen reader go on at the
 * same connection: its button, else its first control, else its group. A person who is elsewhere by now is not moved. */
async function keepPlace(id, button = '') {
    const group = (list.value?.groups || []).find((g) => g.items.some((i) => i.id === id))?.id
    await nextTick()
    try {
        const at = document.activeElement
        if (at && at !== document.body) return
        const row = document.getElementById('cnl-item-' + id)
        ;((button && document.getElementById(button + id)) || row?.querySelector('a, button') || document.getElementById('cnl-group-' + group))?.focus()
    } catch { /* no page: nothing to focus */ }
}

async function choose(item, body) {
    const j = await call('/connections/offer/' + item.id, 'PUT', { ...body, ...ownerQuery(owner.value) })
    if (!j) return
    took(j)
    laterFor.value = ''
    keepPlace(item.id, body.choice === 'later' ? 'cnl-lt-' : '')
}
const laterClose = (item) => { laterFor.value = ''; keepPlace(item.id, 'cnl-lt-') }

async function askLater(item) {
    laterFor.value = laterFor.value === item.id ? '' : item.id
    day.value = ''
    phoneClose()
    await nextTick()
    try { document.getElementById('cnl-later-' + item.id)?.querySelector('button')?.focus() } catch { /* no page: nothing to focus */ }
}
const pickWhen = (item, when) => { const body = laterBody(when, day.value); if (body) choose(item, body) }

/* The phone. The code is asked for one connection; the answer holds the link and nothing else. */
async function phoneOpen(item) {
    phoneClose()
    laterFor.value = ''
    const j = await call('/connections/phone', 'POST', { service: item.id, ...ownerQuery(owner.value) })
    if (!j?.url) return
    phoneFor.value = item.id
    phone.value = { ...j, service: item.id, name: item.name, opened: false, expired: false }
    timer = setInterval(phoneAsk, PHONE_POLL_SECONDS * 1000)
}
async function phoneAsk() {
    const step = phone.value
    if (!step) return
    let state = null
    try {
        const r = await csrfFetch('/connections/phone/' + step.id)
        // A step the box does not know any more is over.
        state = r.ok ? await r.json() : r.status === 404 ? { opened: false, connected: false, expired: true } : null
    } catch { /* the box did not answer: ask again at the next turn */ }
    if (!state || phone.value?.id !== step.id) return
    const next = phoneNext(state)
    if (next === 'done') {
        const name = step.name
        phoneStop()
        await load()
        said.value = w('phone_done', { name })
        keepPlace(step.service)
    } else {
        phone.value = { ...step, opened: !!state.opened, expired: next === 'expired' }
        if (next === 'expired') clearInterval(timer)
    }
}
function phoneStop() {
    clearInterval(timer)
    timer = null
    phone.value = null
    phoneFor.value = ''
}
function phoneClose() {
    const step = phone.value
    phoneStop()
    // The link stops working when the code leaves the screen.
    if (step?.id) csrfFetch('/connections/phone/' + step.id, { method: 'DELETE' }).catch(() => {})
}

/* Read again when the person comes back to this tab from a guide. */
const back = () => { if (typeof document !== 'undefined' && document.visibilityState === 'visible' && !busy.value) load() }
onMounted(() => { if (typeof document !== 'undefined') document.addEventListener?.('visibilitychange', back) })
onBeforeUnmount(() => {
    if (typeof document !== 'undefined') document.removeEventListener?.('visibilitychange', back)
    phoneClose()
})

const pickOwner = (e) => {
    const [type, id] = String(e.target.value).split(':')
    const next = props.owners.find((o) => o.type === type && o.id === id)
    if (next) { phoneClose(); laterFor.value = ''; whole.value = {}; opened.value = {}; load(next) }
}
</script>

<template>
    <div class="cnl" :class="{ 'cnl--fs': fs }">
        <p v-if="error" class="cnl-msg cnl-msg--bad" role="alert">{{ error }}</p>
        <p class="cnl-msg" role="status" aria-live="polite">{{ said }}</p>

        <label v-if="owners.length > 1 && owner" class="cnl-owner">
            <span>{{ w('owner_label') }}</span>
            <select class="select" :value="owner.type + ':' + owner.id" :disabled="busy" @change="pickOwner">
                <option v-for="o in owners" :key="o.type + o.id" :value="o.type + ':' + o.id">{{ o.label }}</option>
            </select>
        </label>

        <p v-if="!list" class="cnl-msg">{{ w('loading') }}</p>
        <template v-else>
            <p class="cnl-sum">{{ w('sum', list.counts) }}</p>
            <p v-if="!list.groups.length" class="cnl-msg">{{ w('empty') }}</p>

            <details v-for="(g, gi) in list.groups" :key="owner.id + g.id" class="cnl-group" :open="opened[g.id] ?? opensAtStart(g, gi)" :data-group="g.id" @toggle="opened[g.id] = $event.target.open">
                <summary :id="'cnl-group-' + g.id" class="cnl-group-head">
                    <span class="cnl-group-t">{{ w('group_' + g.id) }}</span>
                    <span class="cnl-group-n">{{ w('group_count', groupCounts(g)) }}</span>
                </summary>
                <ul class="cnl-items">
                    <li v-for="item in shownItems(g, !!whole[g.id])" :id="'cnl-item-' + item.id" :key="item.id" class="cnl-item" :data-service="item.id" :data-state="item.state">
                        <div class="cnl-row">
                            <div class="cnl-tx">
                                <span class="cnl-name">{{ item.name }}</span>
                                <span v-if="STATE_CHIPS[item.state]" class="frame-chip" :class="STATE_CHIPS[item.state][0]">{{ w('state_' + item.state) }}</span>
                                <span class="cnl-does">{{ item.does }}</span>
                                <span v-if="item.state === 'later' && item.remind_at" class="cnl-does">{{ w('remind_on', { day: dayOf(item.remind_at) }) }}</span>
                            </div>
                            <div class="cnl-acts">
                                <template v-if="item.state === 'connected'">
                                    <a v-if="href(item)" :class="btn('ghost')" :href="href(item)" :aria-label="w('open_for', { name: item.name })">{{ w('open') }}</a>
                                </template>
                                <template v-else-if="item.state === 'no'">
                                    <button type="button" :class="btn()" :disabled="busy" :aria-label="w('again_for', { name: item.name })" @click="choose(item, { choice: 'clear' })">{{ w('again') }}</button>
                                </template>
                                <template v-else>
                                    <a v-if="href(item)" :class="btn('primary')" :href="href(item)" :aria-label="w('now_for', { name: item.name })">{{ w('now') }}</a>
                                    <button :id="'cnl-ph-' + item.id" type="button" :class="btn()" :disabled="busy" :aria-expanded="phoneFor === item.id" :aria-label="w('phone_for', { name: item.name })" @click="phoneFor === item.id ? phoneClose() : phoneOpen(item)">{{ w('phone') }}</button>
                                    <button :id="'cnl-lt-' + item.id" type="button" :class="btn()" :disabled="busy" :aria-expanded="laterFor === item.id" :aria-controls="'cnl-later-' + item.id" :aria-label="w(item.state === 'later' ? 'time_for' : 'later_for', { name: item.name })" @click="askLater(item)">{{ w(item.state === 'later' ? 'change_time' : 'later') }}</button>
                                    <button v-if="item.state === 'later'" type="button" :class="btn('ghost')" :disabled="busy" :aria-label="w('again_for', { name: item.name })" @click="choose(item, { choice: 'clear' })">{{ w('again') }}</button>
                                    <button type="button" :class="btn('ghost')" :disabled="busy" :aria-label="w('no_for', { name: item.name })" @click="choose(item, { choice: 'no' })">{{ w('no') }}</button>
                                </template>
                            </div>
                        </div>

                        <fieldset v-if="laterFor === item.id" :id="'cnl-later-' + item.id" class="cnl-panel">
                            <legend>{{ w('later_title', { name: item.name }) }}</legend>
                            <div class="cnl-acts">
                                <button v-for="when in whens.filter((x) => x !== 'date')" :key="when" type="button" :class="btn()" :disabled="busy" @click="pickWhen(item, when)">{{ w('when_' + when) }}</button>
                            </div>
                            <div v-if="whens.includes('date')" class="cnl-date">
                                <label :for="'cnl-day-' + item.id">{{ w('date_label') }}</label>
                                <input :id="'cnl-day-' + item.id" v-model="day" class="field-input" type="date" :min="today()">
                                <button type="button" :class="btn()" :disabled="busy || !day" @click="pickWhen(item, 'date')">{{ w('date_set') }}</button>
                            </div>
                            <p class="cnl-does">{{ w('later_note') }}</p>
                            <div class="cnl-acts"><button type="button" :class="btn('ghost')" @click="laterClose(item)">{{ w('cancel') }}</button></div>
                        </fieldset>

                        <section v-if="phoneFor === item.id && phone" class="cnl-panel" :aria-label="w('phone_title', { name: item.name })">
                            <p class="cnl-name">{{ w('phone_title', { name: item.name }) }}</p>
                            <template v-if="!phone.expired">
                                <p>{{ w('phone_body') }}</p>
                                <p v-if="phone.note === 'localhost_only'" class="cnl-msg cnl-msg--bad">{{ w('phone_local') }}</p>
                                <HomeQr :value="phone.url" :label="w('phone_title', { name: item.name })" :copy-text="w('copy')" :copied-text="w('copied')" />
                                <p class="cnl-does" role="status" aria-live="polite">{{ phone.opened ? w('phone_opened') : w('phone_wait') }}</p>
                            </template>
                            <p v-else role="status">{{ w('phone_expired') }}</p>
                            <div class="cnl-acts">
                                <button v-if="phone.expired" type="button" :class="btn('primary')" :disabled="busy" @click="phoneOpen(item)">{{ w('phone_new') }}</button>
                                <button type="button" :class="btn('ghost')" @click="phoneClose(); keepPlace(item.id, 'cnl-ph-')">{{ w('phone_close') }}</button>
                            </div>
                        </section>
                    </li>
                </ul>
                <div v-if="hiddenCount(g)" class="cnl-acts cnl-more">
                    <button type="button" :class="btn('ghost')" :aria-expanded="!!whole[g.id]" @click="whole = { ...whole, [g.id]: !whole[g.id] }">
                        {{ whole[g.id] ? w('fewer') : w('more', { n: hiddenCount(g) }) }}
                    </button>
                </div>
            </details>
        </template>
    </div>
</template>

<style scoped>
.cnl { display: grid; gap: var(--space-3); }
.cnl-msg { margin: 0; color: var(--gov-fg-muted); }
/* An empty message stays in the page: a screen reader says a change only of a part it already knows. */
.cnl-msg:empty { block-size: 0; }
.cnl-msg--bad { color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.cnl-sum { margin: 0; color: var(--gov-fg-muted); }
.cnl-owner { display: grid; gap: var(--space-1); max-inline-size: 28rem; font-weight: 600; }
.cnl-group { border: 1px solid var(--gov-border); border-radius: var(--radius-md, .5rem); background: var(--gov-surface); }
.cnl-group-head { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: baseline; justify-content: space-between; padding: var(--space-3) var(--space-4); cursor: pointer; min-block-size: 2.75rem; }
.cnl-group-head:focus-visible { outline: 3px solid var(--gov-primary); outline-offset: 2px; }
.cnl-group-t { font-weight: 600; font-size: var(--text-lg, 1.125rem); }
.cnl-group-n { color: var(--gov-fg-muted); font-size: var(--text-sm, .875rem); }
.cnl-items { list-style: none; margin: 0; padding: 0; }
.cnl-item { border-block-start: 1px solid var(--gov-border); padding: var(--space-3) var(--space-4); display: grid; gap: var(--space-3); }
.cnl-row { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; justify-content: space-between; }
.cnl-tx { flex: 1 1 16rem; min-inline-size: 0; display: flex; flex-wrap: wrap; gap: var(--space-1) var(--space-2); align-items: center; }
.cnl-name { font-weight: 600; overflow-wrap: anywhere; margin: 0; }
.cnl-does { flex: 1 0 100%; margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm, .875rem); }
.cnl-acts { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.cnl-more { padding: var(--space-3) var(--space-4); border-block-start: 1px solid var(--gov-border); }
.cnl-panel { margin: 0; padding: var(--space-3); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-md, .5rem); background: var(--gov-surface-2, var(--gov-surface)); display: grid; gap: var(--space-3); min-inline-size: 0; }
.cnl-panel legend { font-weight: 600; padding-inline: var(--space-1); }
.cnl-panel p { margin: 0; }
.cnl-date { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: end; }
.cnl-date label { flex: 1 0 100%; font-weight: 600; }
.cnl-date input { max-inline-size: 14rem; }
.cnl--fs .cnl-group-t { font-size: 1.25rem; }
@media (max-width: 40rem) {
    .cnl-acts > * { flex: 1 1 auto; }
}
</style>
