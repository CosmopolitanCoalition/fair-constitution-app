<script setup>
/* Lane GF3-B: the result step of the board-chair-vote flow. It reads the board's latest chair
 * ballot (board.result): still open (how many seats have cast), closed with the new chair and each
 * round of the count, or replaced. In practice the sample members cast after the person, so the
 * sample ballot closes and its count shows. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import BallotRounds from './BallotRounds.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    if (got.state === 'closed' && got.winner) props.flow.say(w('bc_result_winner', { name: got.winner }))
    else if (got.state === 'open') props.flow.say(w('bc_result_open', { cast: got.cast, serving: got.serving }))
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('bc_result_h')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('bc_result_loading') }}</p>
    <template v-else>
        <p v-if="flow.mode === 'practice'" class="fs-note">{{ w('bc_practice_note') }}</p>
        <p v-if="r.state === 'open'" class="fs-lede">{{ w('bc_result_open', { cast: r.cast, serving: r.serving }) }}</p>
        <p v-else-if="r.state === 'replaced'" class="fs-lede">{{ w('bc_result_replaced') }}</p>
        <p v-else-if="r.state === 'none'" class="fs-lede">{{ w('bc_result_none') }}</p>
        <template v-else>
            <p class="fs-h2" role="status">{{ r.winner ? w('bc_result_winner', { name: r.winner }) : w('bc_result_failed') }}</p>
            <p class="fs-note">{{ w('bc_result_how') }}</p>
            <BallotRounds v-if="r.count" :count="r.count" :w="w" :quota="false" majority />
        </template>
    </template>
</template>
