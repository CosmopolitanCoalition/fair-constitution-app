<script setup>
/* Lane GF9: the vote step of the vote-referendum flow: check the choice, then cast it. The button
 * files F-IND-008 through the real ballot path (the engine, every gate, BallotBox) with the choice
 * SEALED: it goes with the act request only (flow.act({ choice })) and the run keeps only that the
 * step was done. The receipt shows here once and is never kept. In practice the sample ballot goes
 * through the same gates and nothing is saved. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { moreBallot, clearMoreBallot } from './MoreBallot.vue'
import { listText } from '@/lib/listText.js';

const props = defineProps({ flow: { type: Object, required: true } })
const { t: tt } = useI18n()
const w = (k, a) => props.flow.t(k, a)
const s = () => props.flow.step
const practice = computed(() => props.flow.mode === 'practice')
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')
const choice = computed(() => moreBallot.choice)
const others = computed(() => (rec.value?.others || []).filter((o) => o.status === 'accepted').length)
const roles = computed(() => listText((rec.value?.who || []).map((r) => tt('c_references.role.' + r))))

async function cast() {
    if (done.value || props.flow.busy || !choice.value) return
    const r = await props.flow.act({ choice: choice.value })
    const a = r?.act
    if (!a) return
    if (a.status === 'accepted') {
        clearMoreBallot()
        props.flow.say(practice.value ? w('rf_vote_practice_done') : w('rf_vote_done'))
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
        <p v-if="!choice" class="fs-note" role="alert">{{ w('rf_vote_lost') }}</p>
        <template v-else>
            <p class="fs-h2">{{ w('rf_vote_choice', { choice: w(choice === 'yes' ? 'rf_yes' : 'rf_no') }) }}</p>
            <div class="fs-field">
                <button type="button" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': flow.busy }" :aria-disabled="flow.busy ? 'true' : 'false'"
                    :aria-busy="flow.busy ? 'true' : 'false'" @click="cast">
                    {{ flow.busy ? flow.busyText : rec?.status === 'refused' ? w('act_try_again') : w(s().act?.label || 'rf_vote_button') }}
                </button>
            </div>
        </template>
    </template>

    <div v-if="rec" role="status" aria-live="polite">
        <template v-if="done">
            <p class="fs-h2">{{ practice ? w('rf_vote_practice_done') : w('rf_vote_done') }}</p>
            <template v-if="rec.receipt">
                <p class="fs-lede">{{ w('rf_vote_receipt', { hash: rec.receipt }) }}</p>
                <p class="fs-note">{{ w('rf_vote_receipt_note') }}</p>
            </template>
            <p v-if="practice && others" class="fs-note">{{ w('rf_vote_others', { n: others }) }}</p>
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
