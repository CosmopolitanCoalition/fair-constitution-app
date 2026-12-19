<script setup>
/* Lane GF3-B: the count step of the ranked-ballot flow. In practice it shows the count of the
 * sample race, round by round, as the sample count officer ran it right after the sample ballots
 * (ballot.tally, kept with the practice cast). In a real run it says that the count runs when the
 * ballot closes: a flow never counts a real election. */
import { computed } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import BallotRounds from './BallotRounds.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const practice = computed(() => props.flow.mode === 'practice')
const count = computed(() => (props.flow.acts?.cast?.others || []).find((o) => o.count)?.count || null)
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('rb_count_h')" :lede="w('rb_count_lede')" />
    <template v-if="practice">
        <BallotRounds v-if="count" :count="count" :w="w" />
        <p v-else class="fs-note" role="alert">{{ w('rb_count_none') }}</p>
    </template>
    <p v-else class="fs-lede">{{ w('rb_count_real') }}</p>
</template>
