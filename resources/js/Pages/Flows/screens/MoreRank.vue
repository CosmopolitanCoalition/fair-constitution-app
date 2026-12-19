<script setup>
/* Lane GF9: the rank step of the committee-preferences flow. It reads the committees that wait for
 * members (cp.committees, App\Services\Flows\Civic\CommitteePreferenceGuide) and ranks them with
 * BallotRanker. A committee ranking is public, so the run keeps it as the step's answer
 * ({ rankings: committee ids, names }); the file step files it. Spoken form:
 * App\Services\Flows\Spoken\Screens\MoreSpoken (more-rank). */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import BallotRanker from './BallotRanker.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const draft = ref([])

function text(line) {
    const args = { ...(line?.args || {}) }
    for (const [name, key] of Object.entries(line?.keys || {})) args[name] = w(key)
    return line?.key ? w(line.key, args) : ''
}
const items = computed(() => (r.value?.items || []).map((c) => ({ id: c.id, name: c.name })))

async function save(list) {
    for (let i = 0; i < 6; i++) {
        const want = list.map((c) => c.id)
        if (JSON.stringify(props.flow.mine?.rankings || []) === JSON.stringify(want)) return
        const body = want.length ? { rankings: want, names: list.map((c) => c.name) } : {}
        if (await props.flow.answer(body)) return
        await new Promise((res) => setTimeout(res, 200))
    }
}
const list = computed({
    get: () => draft.value,
    set: (v) => { draft.value = v; save(v) },
})

onMounted(async () => {
    const got = await props.flow.read()
    if (!got || !Array.isArray(got.items)) { failed.value = true; return }
    r.value = got
    const ids = props.flow.mine?.rankings || []
    draft.value = ids.map((id) => items.value.find((m) => m.id === id)).filter(Boolean)
    props.flow.say((got.lines || []).map(text).join(' '))
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title || 'cp_rank_h')" :lede="w('cp_rank_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
    <template v-else>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede">{{ text(line) }}</p>
        <BallotRanker v-if="items.length" v-model="list" :items="items" :w="w" :say="flow.say" />
    </template>
</template>
