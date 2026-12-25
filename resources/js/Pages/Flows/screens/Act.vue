<script setup>
/* Lane GF1: the built-in screen of an act step. It shows what will be saved, one button files it,
 * and the engine's answer shows in plain words: done, already done (never twice), or not done with
 * the reason, the rule and who may do it.
 * Lane GF2: in a practice run the same button rehearses the act through the same gates and the same
 * answer shows, marked practice; nothing is saved. What the simulated others did shows below it.
 * A step whose form a rehearsal cannot hold says practice is not available.
 * Lane GF4: the button says the act in the flow file's words (act.label: "Cast my vote"); the
 * review shows a chosen option by its label, never its raw value; what each sample person did
 * reads from the scripted move's own label ("Sample member A voted yes."). */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { listText } from '@/lib/listText.js';

const props = defineProps({ flow: { type: Object, required: true } })
const { t: tt } = useI18n()
const s = () => props.flow.step
const practice = computed(() => props.flow.mode === 'practice')
const unavailable = computed(() => practice.value && (s().practice_unavailable || rec.value?.status === 'practice_unavailable'))
const rec = computed(() => props.flow.lastAct || props.flow.actRecord)
const done = computed(() => rec.value?.status === 'accepted')
const ended = computed(() => done.value || ['practice_unavailable', 'error'].includes(rec.value?.status))
const name = computed(() => rec.value?.name || null)
/* One payload ref as the person reads it: an answer of a choice step shows its option's label. */
function shown(ref) {
    if (typeof ref !== 'string' || !ref.startsWith('answers.')) return undefined
    const parts = ref.split('.')
    const v = parts.slice(1).reduce((o, k) => (o && typeof o === 'object' ? o[k] : undefined), props.flow.answers)
    const from = props.flow.stepOf?.(parts[1])
    if (parts[2] === 'value' && from?.kind === 'choice' && typeof v === 'string') {
        const opt = (from.options || []).find((o) => o.value === v)
        if (opt?.label) return props.flow.t(opt.label)
    }
    // A thing the person picked shows by its name, never by its id or its kind (W-0527).
    const picked = props.flow.answers?.[parts[1]]?.name
    if (from?.kind === 'own' && parts.length === 3 && parts[2] !== 'name' && typeof v === 'string' && typeof picked === 'string' && picked) return picked
    return typeof v === 'object' ? undefined : v
}
/* The id and the kind of one picked thing read as the same name, so that name shows once. Two answers that
 * happen to be equal (5 shares at a price of 5) both show. */
const review = computed(() => {
    const seen = new Set()
    const out = []
    for (const ref of Object.values(s().act?.payload || {})) {
        for (const one of Array.isArray(ref) ? ref : [ref]) {
            const v = shown(one)
            if (v === undefined || v === null || v === '') continue
            const step = String(one).split('.')[1]
            const key = props.flow.stepOf?.(step)?.kind === 'own' ? step + '\n' + v : null
            if (!key || !seen.has(key)) out.push(v)
            if (key) seen.add(key)
            break
        }
    }
    return out
})
const roles = computed(() => listText((rec.value?.who || []).map((r) => tt('c_references.role.' + r))))
const heldCount = computed(() => Object.values(rec.value?.held || {}).reduce((a, b) => a + (Number(b) || 0), 0))
const others = computed(() => rec.value?.others || [])
/* What one sample person did, in words: the move's own label when it went through. */
function otherLine(o) {
    if (o.status === 'accepted' && o.label) return props.flow.t(o.label, { by: o.by })
    return props.flow.t('practice_other', { by: o.by, what: o.words || (o.status === 'accepted' ? props.flow.t('practice_other_done') : props.flow.t('practice_other_refused')) })
}
/* The act button: the act in the flow file's own words. */
const buttonText = computed(() => {
    if (rec.value?.status === 'refused') return props.flow.t('act_try_again')
    if (s().act?.label) return props.flow.t(s().act.label)
    return s().act?.form && name.value ? props.flow.t('act_file_form', { name: name.value }) : props.flow.t('act_file')
})

function heading(r) {
    const form = Boolean(r.form)
    if (r.status === 'accepted') {
        if (practice.value) return form ? props.flow.t('practice_accepted_form', { name: r.name }) : props.flow.t('practice_accepted')
        return form ? props.flow.t('act_accepted_form', { name: r.name }) : props.flow.t('act_accepted')
    }
    if (practice.value) return form ? props.flow.t('practice_refused_form', { name: r.name }) : props.flow.t('practice_refused')
    return form ? props.flow.t('act_refused_form', { name: r.name }) : props.flow.t('act_refused')
}

async function file() {
    if (ended.value || props.flow.busy || unavailable.value) return
    const r = await props.flow.act()
    const a = r?.act
    if (!a) return
    if (a.status === 'practice_unavailable') props.flow.say(props.flow.t('practice_unavailable'))
    else if (a.status === 'error') props.flow.say(props.flow.t('practice_error'))
    else if (a.status === 'accepted' && a.words) props.flow.say(a.words)
    else props.flow.say(heading(a))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <ul v-if="review.length" class="fs-opts fs-opts--one">
        <li v-for="(v, i) in review" :key="i" class="fs-opt fs-opt--compact"><span class="fs-opt-t">{{ v }}</span></li>
    </ul>
    <p v-if="unavailable" class="fs-note" role="note">{{ flow.t('practice_unavailable') }}</p>
    <p v-else-if="!rec" class="fs-note">{{ flow.t('act_review') }}</p>

    <div v-if="!ended && !unavailable" class="fs-field">
        <button type="button" class="fs-btn fs-btn--primary" :class="{ 'fs-btn--busy': flow.busy }" :aria-disabled="flow.busy ? 'true' : 'false'"
                :aria-busy="flow.busy ? 'true' : 'false'" @click="file">
            {{ flow.busy ? flow.busyText : buttonText }}
        </button>
    </div>

    <div v-if="rec && rec.status !== 'practice_unavailable'" role="status" aria-live="polite">
        <p v-if="rec.status === 'error'" class="fs-h2">{{ flow.t('practice_error') }}</p>
        <template v-else-if="rec.status === 'accepted'">
            <p class="fs-h2">{{ heading(rec) }}</p>
            <p v-if="rec.words" class="fs-lede">{{ rec.words }}</p>
            <p v-if="rec.again" class="fs-note">{{ flow.t('act_again') }}</p>
        </template>
        <template v-else-if="rec.status === 'refused'">
            <p class="fs-h2">{{ heading(rec) }}</p>
            <p v-if="rec.reason" class="fs-note">{{ flow.t('act_reason', { reason: rec.reason }) }}</p>
            <p v-if="rec.citation" class="fs-note">{{ flow.t('act_citation', { citation: rec.citation }) }}</p>
            <p v-if="roles" class="fs-note">{{ flow.t('act_who', { roles }) }}</p>
            <p v-if="rec.training" class="fs-note">
                {{ flow.t('act_training') }}
                <a v-if="rec.training.lesson_href" :href="rec.training.lesson_href">{{ flow.t('act_training_open') }}</a>
            </p>
        </template>
        <p v-if="practice && heldCount" class="fs-note">{{ flow.t('practice_held', { n: heldCount }) }}</p>
        <section v-if="others.length" :aria-label="flow.t('practice_others')">
            <p class="fs-cap-who">{{ flow.t('practice_others') }}</p>
            <ul>
                <li v-for="(o, i) in others" :key="i">
                    {{ otherLine(o) }}
                </li>
            </ul>
        </section>
    </div>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
