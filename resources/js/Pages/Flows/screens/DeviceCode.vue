<script setup>
/* W-1112: the code step of the own-device guide. The person presses once, and the page endpoint of
 * /node/my-devices makes a code for the device they chose. The code goes into this screen only: the run of
 * the guide never holds it. In practice a sample stands in its place and nothing is asked. */
import { computed, onBeforeUnmount, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import DeviceJoin from '@/Components/Node/DeviceJoin.vue'
import { csrfFetch } from '@/lib/csrf.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const practice = props.flow.mode === 'practice'
const KINDS = ['android', 'iphone', 'windows', 'mac', 'linux']
const picked = props.flow.answers?.which?.value
const kind = KINDS.includes(picked) ? picked : 'android'
const name = ref(w('od_which_' + kind))
const code = ref(null)
const busy = ref(false)
const failed = ref('')
const here = ref(false)
const address = ref('')
const label = computed(() => (busy.value ? props.flow.busyText : w('od_code_button')))
let clock = null

async function make() {
    if (busy.value || name.value.trim() === '') return
    if (practice) {
        code.value = { server: 'https://net.sample-domain.example', key: 'sample-code-for-practice-only' }
        return
    }
    busy.value = true
    failed.value = ''
    try {
        const r = await csrfFetch('/node/my-devices/act', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ act: 'add', name: name.value, kind }) })
        const j = await r.json().catch(() => ({}))
        if (!r.ok || !j.code) { failed.value = j.message || w('od_code_failed'); return }
        code.value = j.code
        clock = setInterval(look, 10000)
    } catch { failed.value = w('od_code_failed') } finally { busy.value = false }
}

async function look() {
    try {
        const r = await fetch('/node/my-devices/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        const j = r.ok ? await r.json() : null
        if (j?.devices?.find((d) => d.id === code.value?.id)?.state !== 'on') return
        here.value = true
        address.value = j.address || ''
        code.value = null
        clearInterval(clock)
        props.flow.say(w('od_code_here'))
    } catch { /* the next turn looks again */ }
}
onBeforeUnmount(() => clearInterval(clock))
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(flow.step.title)" :lede="w(flow.step.lede)" />
    <p v-if="practice" class="fs-note" role="note">{{ w('od_code_sample') }}</p>
    <form v-if="!code && !here" @submit.prevent="make">
        <div class="fs-field">
            <label for="own-device-name">{{ w('od_code_name') }}</label>
            <input id="own-device-name" v-model="name" class="fs-input" type="text" maxlength="80" autocomplete="off" required />
        </div>
        <div class="fs-field">
            <button type="submit" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': busy }" :aria-disabled="busy ? 'true' : 'false'">{{ label }}</button>
        </div>
    </form>
    <p v-if="failed" class="fs-note" role="alert">{{ failed }}</p>
    <DeviceJoin v-if="code" :kind="kind" :code="code" />
    <div role="status" aria-live="polite">
        <p v-if="here" class="fs-h2">{{ w('od_code_here') }}</p>
        <p v-if="here && address" class="fs-lede">{{ w('od_code_open') }} <a :href="address" dir="ltr">{{ address }}</a></p>
    </div>
</template>
