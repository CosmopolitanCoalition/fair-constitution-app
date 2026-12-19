<script setup>
/* Lane GF2: the built-in screen of a check step: a few questions, one choice each. Every pick is
 * kept on the server, which grades it (the right answers never reach the page) and keeps the
 * score. The score shows once every question has an answer. A practice run that finishes records
 * the completion.
 * Ruling 2026-12-19: a wrong answer is asked again until it is right. The server names the
 * questions answered wrong (`again`), never the right option. Their picks are cleared and each
 * shows a line that asks again. */
import { computed, ref, watch } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
// The picks on screen; all of them go to the server once every question has one.
const values = ref({ ...(props.flow.mine?.values || {}) })
const graded = computed(() => (typeof props.flow.mine?.right === 'number' ? props.flow.mine : null))
// The questions the server asks again. A new pick of one of them takes it off the list.
const again = ref([...(props.flow.mine?.again || [])])
function clearWrong(list) {
    again.value = [...(list || [])]
    if (!again.value.length) return
    const kept = { ...values.value }
    again.value.forEach((id) => { delete kept[id] })
    values.value = kept
}
clearWrong(props.flow.mine?.again)
watch(() => props.flow.mine?.again, (list) => clearWrong(list))

function pick(q, value) {
    again.value = again.value.filter((id) => id !== q.id)
    values.value = { ...values.value, [q.id]: value }
    const all = (s().questions || []).every((x) => typeof values.value[x.id] === 'string')
    if (all) props.flow.answer({ values: values.value })
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <fieldset v-for="(q, i) in s().questions" :key="q.id" class="fs-field">
        <legend class="fs-h2">
            <span class="fs-note">{{ flow.t('check_question', { n: i + 1, of: s().questions.length }) }}</span>
            {{ flow.t(q.q) }}
        </legend>
        <p v-if="again.includes(q.id)" class="fs-note" role="status">{{ flow.t('check_again') }}</p>
        <div class="fs-opts fs-opts--one" role="radiogroup" :aria-label="flow.t(q.q)">
            <button v-for="o in q.options" :key="o.value" type="button" class="fs-opt fs-opt--compact" role="radio"
                    :aria-checked="values[q.id] === o.value ? 'true' : 'false'" @click="pick(q, o.value)">
                <span class="fs-opt-t">{{ flow.t(o.label) }}</span>
            </button>
        </div>
    </fieldset>
    <div v-if="graded" role="status" aria-live="polite">
        <p class="fs-h2">{{ flow.t('check_score', { right: graded.right, of: graded.of }) }}</p>
        <p class="fs-note">{{ graded.passed ? flow.t('check_pass') : flow.t('check_fail') }}</p>
    </div>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
