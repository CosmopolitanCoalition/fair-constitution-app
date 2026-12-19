<script setup>
/* Lane GF3-B: the rank step of the board-chair-vote flow. It reads the seated members
 * (board.seats) and ranks them with BallotRanker. A board vote is public, so the run keeps the
 * ranking as the step's answer ({ rankings: seat ids, names }); the cast step files it. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import BallotRanker from './BallotRanker.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const draft = ref([])

const items = computed(() => (r.value?.members || []).map((m) => ({ id: m.id, name: m.mine ? w('bc_board_you', { name: m.name }) : m.name })))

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
    if (!got || !got.members) { failed.value = true; return }
    r.value = got
    const ids = props.flow.mine?.rankings || []
    draft.value = ids.map((id) => items.value.find((m) => m.id === id)).filter(Boolean)
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('bc_rank_h')" :lede="w('bc_rank_lede')" />
    <p v-if="flow.mode === 'practice'" class="fs-note">{{ w('bc_practice_note') }}</p>
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
    <BallotRanker v-else v-model="list" :items="items" :w="w" :say="flow.say" />
</template>
