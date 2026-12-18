<script setup>
/* Lane GF1: the built-in screen of an act step. It shows what will be saved, one button files it,
 * and the engine's answer shows in plain words: done, already done (never twice), or not done with
 * the reason, the rule and who may do it. A practice run never files. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t: tt } = useI18n()
const s = () => props.flow.step
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')
const name = computed(() => rec.value?.name || null)
const review = computed(() => Object.values(s().act?.payload || {})
    .map((ref) => ref.split('.').slice(1).reduce((v, k) => (v && typeof v === 'object' ? v[k] : undefined), props.flow.answers))
    .filter((v) => v !== undefined && v !== null && v !== ''))
const roles = computed(() => (rec.value?.who || []).map((r) => tt('c_references.role.' + r)).join(', '))

async function file() {
    if (done.value || props.flow.busy) return
    const r = await props.flow.act()
    const a = r?.act
    if (!a) return
    if (a.status === 'accepted') props.flow.say(a.words || props.flow.t(a.form ? 'act_accepted_form' : 'act_accepted', { name: a.name }))
    else if (a.status === 'practice_unbuilt') props.flow.say(props.flow.t('practice_unbuilt'))
    else props.flow.say(props.flow.t(a.form ? 'act_refused_form' : 'act_refused', { name: a.name }))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <ul v-if="review.length" class="fs-opts fs-opts--one">
        <li v-for="(v, i) in review" :key="i" class="fs-opt fs-opt--compact"><span class="fs-opt-t">{{ v }}</span></li>
    </ul>
    <p v-if="!rec" class="fs-note">{{ flow.t('act_review') }}</p>

    <div v-if="!done && rec?.status !== 'practice_unbuilt'" class="fs-field">
        <button type="button" class="fs-btn fs-btn--primary" :aria-disabled="flow.busy ? 'true' : 'false'" @click="file">
            {{ flow.busy ? flow.t('act_filing') : rec?.status === 'refused' ? flow.t('act_try_again') : s().act?.form && name ? flow.t('act_file_form', { name }) : flow.t('act_file') }}
        </button>
    </div>

    <div v-if="rec" role="status" aria-live="polite">
        <template v-if="rec.status === 'accepted'">
            <p class="fs-h2">{{ rec.form ? flow.t('act_accepted_form', { name }) : flow.t('act_accepted') }}</p>
            <p v-if="rec.words" class="fs-lede">{{ rec.words }}</p>
            <p v-if="rec.again" class="fs-note">{{ flow.t('act_again') }}</p>
        </template>
        <p v-else-if="rec.status === 'practice_unbuilt'" class="fs-h2">{{ flow.t('practice_unbuilt') }}</p>
        <template v-else-if="rec.status === 'refused'">
            <p class="fs-h2">{{ rec.form ? flow.t('act_refused_form', { name }) : flow.t('act_refused') }}</p>
            <p v-if="rec.reason" class="fs-note">{{ flow.t('act_reason', { reason: rec.reason }) }}</p>
            <p v-if="rec.citation" class="fs-note">{{ flow.t('act_citation', { citation: rec.citation }) }}</p>
            <p v-if="roles" class="fs-note">{{ flow.t('act_who', { roles }) }}</p>
            <p v-if="rec.training" class="fs-note">
                {{ flow.t('act_training') }}
                <a v-if="rec.training.lesson_href" :href="rec.training.lesson_href">{{ flow.t('act_training_open') }}</a>
            </p>
        </template>
    </div>
    <CitePanel :cite="s().cite || []" :t="flow.t" />
</template>
