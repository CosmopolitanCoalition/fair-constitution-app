<script setup>
/* Lane GF3-B: the cast step of the ranked-ballot flow: check the ranking, then cast it. The button
 * files F-IND-007 through the real ballot path (the engine, every gate, BallotBox) with the
 * ranking SEALED: it goes with the act request only (flow.act({ rankings })) and the run keeps
 * only that the step was done. The receipt shows here once and is never kept. In practice the
 * sample ballot goes through the same gates and nothing is saved. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { ballotDraft, clearBallotDraft } from './BallotRank.vue'
import { listText } from '@/lib/listText.js';

const props = defineProps({ flow: { type: Object, required: true } })
const { t: tt } = useI18n()
const w = (k, a) => props.flow.t(k, a)
const s = () => props.flow.step
const practice = computed(() => props.flow.mode === 'practice')
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')
const ranking = computed(() => ballotDraft.list)
const voters = computed(() => (rec.value?.others || []).filter((o) => o.form && o.status === 'accepted').length)
const roles = computed(() => listText((rec.value?.who || []).map((r) => tt('c_references.role.' + r))))

async function cast() {
    if (done.value || props.flow.busy || !ranking.value.length) return
    const r = await props.flow.act({ rankings: ranking.value.map((c) => c.id) })
    const a = r?.act
    if (!a) return
    if (a.status === 'accepted') {
        clearBallotDraft()
        props.flow.say(practice.value ? w('rb_cast_practice_done') : w('rb_cast_done'))
    } else if (a.status === 'practice_unavailable') {
        props.flow.say(w('practice_unavailable'))
    } else {
        props.flow.say(w('act_refused_form', { name: a.name || '' }))
    }
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title)" :lede="done ? null : w(s().lede)" />
    <template v-if="!done">
        <p v-if="!ranking.length" class="fs-note" role="alert">{{ w('rb_cast_lost') }}</p>
        <ol v-else class="fs-opts fs-opts--one">
            <li v-for="(c, i) in ranking" :key="c.id" class="fs-opt fs-opt--compact">
                <span class="fs-opt-t">{{ w('rank_choice', { n: i + 1 }) }}: {{ c.name }}</span>
            </li>
        </ol>
        <div v-if="ranking.length" class="fs-field">
            <button type="button" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': flow.busy }" :aria-disabled="flow.busy ? 'true' : 'false'"
                :aria-busy="flow.busy ? 'true' : 'false'" @click="cast">
                {{ flow.busy ? flow.busyText : rec?.status === 'refused' ? w('act_try_again') : w(flow.step.act?.label || 'rb_cast_button') }}
            </button>
        </div>
    </template>

    <div v-if="rec" role="status" aria-live="polite">
        <template v-if="done">
            <p class="fs-h2">{{ practice ? w('rb_cast_practice_done') : w('rb_cast_done') }}</p>
            <template v-if="rec.receipt">
                <p class="fs-lede">{{ w('rb_cast_receipt', { hash: rec.receipt }) }}</p>
                <p class="fs-note">{{ w('rb_cast_receipt_note') }}</p>
            </template>
            <p v-if="practice && voters" class="fs-note">{{ w('rb_cast_others', { n: voters }) }}</p>
            <p v-if="rec.again" class="fs-note">{{ w('act_again') }}</p>
        </template>
        <p v-else-if="rec.status === 'practice_unavailable'" class="fs-note">{{ w('practice_unavailable') }}</p>
        <p v-else-if="rec.status === 'error'" class="fs-note">{{ w('practice_error') }}</p>
        <template v-else-if="rec.status === 'refused'">
            <p class="fs-h2">{{ practice ? w('practice_refused_form', { name: rec.name }) : w('act_refused_form', { name: rec.name }) }}</p>
            <p v-if="rec.reason" class="fs-note">{{ w('act_reason', { reason: rec.reason }) }}</p>
            <p v-if="rec.citation" class="fs-note">{{ w('act_citation', { citation: rec.citation }) }}</p>
            <p v-if="roles" class="fs-note">{{ w('act_who', { roles }) }}</p>
        </template>
    </div>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
