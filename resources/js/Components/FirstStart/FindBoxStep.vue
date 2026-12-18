<script setup>
/**
 * Lane start-point (S3): find a box of the household and ask to join it (design screen "Find a box").
 *
 * 1. Searches the home network when it opens (POST {base}/find), or reads one typed address.
 *    Each row shows the name, the kind and the address exactly as the box reported them.
 * 2. "Ask to join" sends the link request (POST {base}/join). Both boxes show the same digits.
 * 3. The person says the digits match here. The owner of the other box approves on its own page
 *    (/node/connect). This screen reads the state every few seconds (GET {base}/join/{id}).
 *
 * Props:   base   the address prefix, default /first-start/start-point
 * Emits:   done   { joined: true, connection_id, peer_id, server_id, name, address, kind }
 *                 when the other box approved. The other box is then a trusted node of this box.
 *          back   when the person goes back to the start point
 * Keys:    arrow keys, Home and End move between found boxes; every control is a large button.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
import { choiceTabIndex, onChoiceKey } from './choiceKeys.js'

const { t } = useI18n()

const props = defineProps({
    base: { type: String, default: '/first-start/start-point' },
})
const emit = defineEmits(['done', 'back'])

const POLL_MS = 3000

const searching = ref(false)
const boxes = ref([])
const findError = ref(null)
const chosen = ref(null)
const typing = ref(false)
const address = ref('')
const asking = ref(false)
const askError = ref(null)
const notice = ref(null)
const status = ref(null) // { connection, stage, peer_id }
let timer = null

const ids = computed(() => boxes.value.map((b) => b.address))
const chosenBox = computed(() => boxes.value.find((b) => b.address === chosen.value) || null)
const stage = computed(() => status.value?.stage || null)
const target = computed(() => (typing.value && address.value.trim() ? address.value.trim() : chosen.value))

function pickBox(id) {
    chosen.value = id
    typing.value = false
}

function kindLabel(kind) {
    if (kind === 'full') return t('c_firststart.kind_full')
    if (kind === 'satellite') return t('c_firststart.kind_satellite')
    return ''
}

async function call(method, path, body) {
    const res = await csrfFetch(props.base + path, {
        method,
        headers: body ? { 'Content-Type': 'application/json' } : {},
        body: body ? JSON.stringify(body) : undefined,
    }, t)
    let json = {}
    try { json = await res.json() } catch { json = {} }
    return { ok: res.ok, status: res.status, json }
}

async function search(typed = null) {
    searching.value = true
    findError.value = null
    try {
        const { ok, status: code, json } = await call('POST', '/find', typed ? { address: typed } : {})
        if (!ok) {
            findError.value = code === 403 ? 'forbidden' : code === 429 ? 'slow_down' : 'failed'
            return
        }
        const found = Array.isArray(json.boxes) ? json.boxes : []
        if (typed) {
            const known = new Set(boxes.value.map((b) => b.address))
            boxes.value = [...boxes.value, ...found.filter((b) => !known.has(b.address))]
            if (found[0]) { chosen.value = found[0].address; typing.value = false }
        } else {
            boxes.value = found
            if (!chosen.value && found.length === 1) chosen.value = found[0].address
        }
        findError.value = json.error || (found.length ? null : 'none_found')
    } catch {
        findError.value = 'failed'
    } finally {
        searching.value = false
    }
}

async function ask() {
    if (!target.value || asking.value) return
    asking.value = true
    askError.value = null
    notice.value = null
    try {
        const { json } = await call('POST', '/join', { address: target.value })
        askError.value = json.error || null
        notice.value = json.notice || null
        if (json.connection) {
            status.value = json
            poll()
        }
    } catch {
        askError.value = t('c_firststart.find_error_failed')
    } finally {
        asking.value = false
    }
}

async function confirmDigits(match) {
    const id = status.value?.connection?.id
    if (!id) return
    const { json } = await call('POST', `/join/${id}/${match ? 'confirm' : 'cancel'}`, match ? {} : { mismatch: true })
    askError.value = json.error || null
    if (json.connection) status.value = json
    poll()
}

async function stop() {
    const id = status.value?.connection?.id
    if (id && ['sending', 'compare', 'waiting'].includes(stage.value)) {
        await call('POST', `/join/${id}/cancel`, {})
    }
    clearTimeout(timer)
    status.value = null
}

async function refresh() {
    const id = status.value?.connection?.id
    if (!id) return
    try {
        const { ok, json } = await call('GET', `/join/${id}`)
        if (ok) status.value = json
    } catch {
        // The next read tries again.
    }
    poll()
}

function poll() {
    clearTimeout(timer)
    if (stage.value === 'joined') {
        const box = chosenBox.value
        emit('done', {
            joined: true,
            connection_id: status.value.connection.id,
            peer_id: status.value.peer_id || null,
            server_id: box?.server_id || null,
            name: box?.name || status.value.connection.node || null,
            address: status.value.connection.address || target.value,
            kind: box?.kind || null,
        })
        return
    }
    if (['sending', 'compare', 'waiting'].includes(stage.value)) {
        timer = setTimeout(refresh, POLL_MS)
    }
}

onMounted(() => search())
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
    <section class="fs-step" aria-labelledby="fs-find-title">
        <p class="fs-kicker">{{ t('c_firststart.kicker') }}</p>
        <h1 id="fs-find-title" class="fs-title">{{ t('c_firststart.find_title') }}</h1>

        <template v-if="!status">
            <div v-if="searching" class="fs-panel" role="status">{{ t('c_firststart.find_searching') }}</div>
            <template v-else>
                <p v-if="findError" class="fs-panel" role="status">{{ t('c_firststart.find_error_' + findError) }}</p>
                <div v-if="boxes.length" class="fs-choices" role="radiogroup" aria-labelledby="fs-find-title" @keydown="onChoiceKey($event, ids, chosen, pickBox)">
                    <button
                        v-for="b in boxes"
                        :key="b.address"
                        type="button"
                        role="radio"
                        class="fs-choice"
                        :data-choice="b.address"
                        :aria-checked="chosen === b.address && !typing ? 'true' : 'false'"
                        :tabindex="choiceTabIndex(b.address, ids, chosen)"
                        @click="pickBox(b.address)"
                    >
                        <span class="fs-choice-mark" aria-hidden="true"></span>
                        <span class="fs-choice-text">
                            <span class="fs-choice-title">{{ b.name || b.address }}</span>
                            <span class="fs-choice-desc">
                                <template v-if="kindLabel(b.kind)">{{ kindLabel(b.kind) }} · </template>{{ b.address }}
                            </span>
                        </span>
                    </button>
                </div>
            </template>

            <div class="fs-row">
                <button type="button" class="fs-btn fs-btn-text" :aria-expanded="typing ? 'true' : 'false'" aria-controls="fs-find-typed" @click="typing = !typing">
                    {{ t('c_firststart.find_type_instead') }}
                </button>
                <button type="button" class="fs-btn fs-btn-text" :disabled="searching" @click="search()">{{ t('c_firststart.find_again') }}</button>
            </div>
            <div v-if="typing" id="fs-find-typed" class="fs-row">
                <label class="fs-field" style="flex: 1 1 20rem">
                    <span>{{ t('c_firststart.find_address_label') }}</span>
                    <input v-model="address" class="fs-input" type="text" inputmode="url" autocomplete="off" spellcheck="false" @keydown.enter.prevent="search(address.trim())">
                    <small class="fs-hint">{{ t('c_firststart.find_address_hint') }}</small>
                </label>
                <button type="button" class="fs-btn" :disabled="!address.trim() || searching" @click="search(address.trim())">{{ t('c_firststart.find_look') }}</button>
            </div>

            <p v-if="askError" class="fs-panel fs-panel-bad" role="alert">{{ askError }}</p>
            <div class="fs-row">
                <button type="button" class="fs-btn" @click="emit('back')">{{ t('c_firststart.back') }}</button>
                <button data-fs-next type="button" class="fs-btn fs-btn-primary" :disabled="!target || asking" @click="ask">
                    {{ asking ? t('c_firststart.join_asking') : t('c_firststart.join_ask') }}
                </button>
            </div>
        </template>

        <template v-else>
            <div class="fs-panel" :class="{ 'fs-panel-ok': stage === 'joined', 'fs-panel-bad': stage === 'refused' }" role="status" aria-live="polite">
                <p style="margin: 0">{{ t('c_firststart.join_stage_' + stage) }}</p>
                <template v-if="['compare', 'waiting', 'sending'].includes(stage) && status.connection.fingerprint">
                    <p class="fs-hint" style="margin: var(--space-3) 0 0">{{ t('c_firststart.join_digits_intro') }}</p>
                    <p class="fs-digits">{{ status.connection.fingerprint }}</p>
                </template>
            </div>
            <p v-if="notice" class="fs-panel">{{ notice }}</p>
            <p v-if="askError" class="fs-panel fs-panel-bad" role="alert">{{ askError }}</p>
            <div class="fs-row">
                <template v-if="stage === 'compare'">
                    <button type="button" class="fs-btn fs-btn-primary" @click="confirmDigits(true)">{{ t('c_firststart.join_digits_match') }}</button>
                    <button type="button" class="fs-btn" @click="confirmDigits(false)">{{ t('c_firststart.join_digits_differ') }}</button>
                </template>
                <button v-if="['sending', 'compare', 'waiting'].includes(stage)" type="button" class="fs-btn fs-btn-text" @click="stop">{{ t('c_firststart.join_stop') }}</button>
                <button v-if="stage === 'refused'" type="button" class="fs-btn" @click="status = null">{{ t('c_firststart.join_try_again') }}</button>
            </div>
        </template>
    </section>
</template>

<style scoped src="./firstStart.css"></style>
