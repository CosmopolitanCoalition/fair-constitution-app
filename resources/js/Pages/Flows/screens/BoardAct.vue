<script setup>
/* Lane GF3-B: the two act steps of the board-chair-vote flow. open-ballot files F-ORG-010
 * {action: open}; cast files F-ORG-010 {action: cast} with the ranking of the rank step. Both go
 * through the real engine and every gate (board.open, board.cast). The engine's answer shows in
 * plain words. In practice the same filing runs and nothing is saved; the sample members cast after. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { listText } from '@/lib/listText.js';

const props = defineProps({ flow: { type: Object, required: true } })
const { t: tt } = useI18n()
const w = (k, a) => props.flow.t(k, a)
const s = () => props.flow.step
const isCast = computed(() => s().id === 'cast')
const practice = computed(() => props.flow.mode === 'practice')
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')
const names = computed(() => (isCast.value ? props.flow.answers?.rank?.names || [] : []))
const others = computed(() => (rec.value?.others || []).filter((o) => o.status === 'accepted').length)
const roles = computed(() => listText((rec.value?.who || []).map((r) => tt('c_references.role.' + r))))
const doneText = computed(() => (practice.value ? w('practice_accepted_form', { name: rec.value?.name || '' })
    : isCast.value ? w('bc_cast_done') : w('bc_open_done')))

async function file() {
    if (done.value || props.flow.busy || (isCast.value && !names.value.length)) return
    const r = await props.flow.act()
    const a = r?.act
    if (!a) return
    if (a.status === 'accepted') props.flow.say(doneText.value)
    else if (a.status === 'practice_unavailable') props.flow.say(w('practice_unavailable'))
    else props.flow.say(w('act_refused_form', { name: a.name || '' }))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title)" :lede="done ? null : w(s().lede)" />
    <template v-if="!done">
        <template v-if="isCast">
            <p v-if="!names.length" class="fs-note" role="alert">{{ w('bc_act_empty') }}</p>
            <ol v-else class="fs-opts fs-opts--one">
                <li v-for="(n, i) in names" :key="i" class="fs-opt fs-opt--compact">
                    <span class="fs-opt-t">{{ w('rank_choice', { n: i + 1 }) }}: {{ n }}</span>
                </li>
            </ol>
        </template>
        <p v-if="practice && s().practice_unavailable" class="fs-note" role="note">{{ w('practice_unavailable') }}</p>
        <div v-else-if="!isCast || names.length" class="fs-field">
            <button type="button" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': flow.busy }" :aria-disabled="flow.busy ? 'true' : 'false'"
                :aria-busy="flow.busy ? 'true' : 'false'" @click="file">
                {{ flow.busy ? flow.busyText : rec?.status === 'refused' ? w('act_try_again') : w(flow.step.act?.label || (isCast ? 'bc_cast_button' : 'bc_open_button')) }}
            </button>
        </div>
    </template>

    <div v-if="rec" role="status" aria-live="polite">
        <template v-if="done">
            <p class="fs-h2">{{ doneText }}</p>
            <p v-if="practice && others" class="fs-note">{{ w('bc_cast_others', { n: others }) }}</p>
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
