<script>
import { reactive } from 'vue'

/* Lane GF3-B: the ranking of a ballot between the rank screen and the cast screen. It lives in
 * this page's memory only: never in the run, never in the browser's storage, never on the server
 * before the cast. A reload or leaving the page clears it. The cast screen clears it once the
 * ballot is cast. */
export const ballotDraft = reactive({ race: null, list: [] })
export function clearBallotDraft() {
    ballotDraft.race = null
    ballotDraft.list = []
}
</script>

<script setup>
/* Lane GF3-B: the rank step of the ranked-ballot flow (resources/flows/ranked-ballot.json). It
 * reads the race and its candidates (ballot.race) and ranks them with BallotRanker. The run keeps
 * only { ready: true } once one name is ranked: no name, no order. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import BallotRanker from './BallotRanker.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const race = ref(null)
const failed = ref(false)

/* Keeps { ready } in step with the ranking on screen. A save refused as busy is tried again. */
async function sync() {
    for (let i = 0; i < 6; i++) {
        const want = ballotDraft.list.length > 0
        if ((props.flow.mine?.ready === true) === want) return
        if (!(await props.flow.answer({ ready: want }))) await new Promise((r) => setTimeout(r, 200))
    }
}
const list = computed({
    get: () => ballotDraft.list,
    set: (v) => {
        ballotDraft.list = v
        sync()
    },
})

onMounted(async () => {
    const r = await props.flow.read()
    if (!r || !r.open) { failed.value = !r; return }
    race.value = r
    if (ballotDraft.race !== r.race_id) {
        clearBallotDraft()
        ballotDraft.race = r.race_id
    }
    // W-1024: the tour kept { ready } for this step and draws it again. It shows the sample ballot of its script.
    if (props.flow.tourSealed && props.flow.mine?.ready && !ballotDraft.list.length) {
        const ids = props.flow.tourSealed(r).rankings || []
        ballotDraft.list = ids.map((id) => (r.candidates || []).find((c) => c.id === id)).filter(Boolean).map((c) => ({ id: c.id, name: c.name }))
    }
    // A ranking the page no longer holds is not ready, whatever the run said before.
    sync()
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('rb_rank_h')" :lede="w('rb_rank_lede')" />
    <p v-if="flow.mode === 'practice'" class="fs-note">{{ w('rb_practice_note') }}</p>
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!race" class="fs-note" role="status">{{ w('loading') }}</p>
    <BallotRanker v-else v-model="list" :items="race.candidates || []" :w="w" :say="flow.say" />
</template>
