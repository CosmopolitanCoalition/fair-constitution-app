<script setup>
/* Lane GF5-B: the place step of the flow `become-resident`. The person names the smallest place they
 * live in. In practice the read (resident.places) gives the sample town, the only choice. In a real
 * run the person searches the places of this box by name (GET /civic/jurisdictions/search, the search of
 * the residency page). Only a place is named: its id and its name. No street address is asked for,
 * and none is kept. The run keeps { jurisdiction_id, name }. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const practice = props.flow.mode === 'practice'
const places = ref(null)
const failed = ref(false)
const q = ref('')
const searching = ref(false)
const searched = ref(false)
let timer = null
let asked = 0

const label = (p) => (p.parent ? w('res_place_in', { place: p.name, parent: p.parent }) : p.name)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    places.value = got.places || []
    props.flow.say(w('res_place_say'))
})

async function search() {
    const text = q.value.trim()
    if (text.length < 2 || typeof fetch !== 'function') { places.value = []; searched.value = false; return }
    const mine = ++asked
    searching.value = true
    try {
        const r = await fetch('/civic/jurisdictions/search?q=' + encodeURIComponent(text), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        const body = r.ok ? await r.json() : { results: [] }
        if (mine !== asked) return
        places.value = (body.results || []).map((x) => ({ id: x.id, name: x.name, parent: x.parent_name || null }))
        searched.value = true
    } catch {
        if (mine === asked) { places.value = []; searched.value = true }
    } finally {
        if (mine === asked) searching.value = false
    }
}

function typed() {
    clearTimeout(timer)
    timer = setTimeout(search, 300)
}

async function pick(p) {
    props.flow.blip?.()
    await props.flow.answer({ jurisdiction_id: p.id, name: p.name })
    props.flow.say(w('res_place_chosen', { place: p.name }))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('res_place_h')" :lede="w('res_place_lede')" />
    <p v-if="practice" class="fs-note">{{ w('res_place_practice') }}</p>
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="places === null" class="fs-note" role="status">{{ w('loading') }}</p>
    <template v-else>
        <label v-if="!practice" class="fs-field">
            <span class="fs-h2">{{ w('res_place_search') }}</span>
            <input v-model="q" class="fs-inp" type="search" autocomplete="off" :aria-describedby="'cit-place-hint'" @input="typed" />
            <span id="cit-place-hint" class="fs-note">{{ w('res_place_search_hint') }}</span>
        </label>
        <p v-if="searching" class="fs-note" role="status">{{ w('res_place_searching') }}</p>
        <p v-else-if="searched && places.length === 0" class="fs-note">{{ w('res_place_none') }}</p>
        <div v-if="places.length" class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <FsOption v-for="p in places" :key="p.id" role="radio" :checked="flow.mine?.jurisdiction_id === p.id" :title="label(p)" @pick="pick(p)" />
        </div>
        <p v-if="flow.mine?.name" class="fs-lede" aria-live="polite">{{ w('res_place_chosen', { place: flow.mine.name }) }}</p>
    </template>
</template>
