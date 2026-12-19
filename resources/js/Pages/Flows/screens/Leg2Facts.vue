<script setup>
/* Lane GF5-A: the screen of an info step of the legislature flows (speaker-session,
 * committee-meeting, sign-petition). The read service answers lines: a key of the flow's catalogue
 * with its numbers and names (App\Services\Flows\Civic: SpeakerSessionFlow, CommitteeMeetingFlow,
 * PetitionFlow). Each line shows as one short sentence, and the lines are said aloud. The words
 * show the moment they come, whether or not sound plays.
 *
 * A read may also answer a count against a threshold (`meter`: { have, need }): members present
 * against the quorum, yes votes against the votes needed, signatures against the threshold. The
 * screen shows it as a meter with its words ("4 of 5").
 *
 * When the person cannot do the act, the screen offers the practice run of the same flow. The
 * gate itself is the server's: this screen only says what it will answer. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const got = ref(null)

/* Keys of the flow's own catalogue, never written inside a t() call here. */
const K = { practice: 'practice_open', meter: 'meter_label' }

function text(line) {
    const args = { ...(line.args || {}) }
    for (const [name, key] of Object.entries(line.keys || {})) args[name] = props.flow.t(key)
    return props.flow.t(line.key, args)
}
const lines = computed(() => (got.value?.lines || []).map(text).filter(Boolean))
const meter = computed(() => {
    const m = got.value?.meter
    if (!m || !Number.isFinite(Number(m.have)) || !Number.isFinite(Number(m.need)) || Number(m.need) <= 0) return null
    const have = Math.max(0, Number(m.have))
    const need = Number(m.need)
    return { have, need, value: Math.min(have, need), words: props.flow.t(K.meter, { have, need }) }
})
const offer = computed(() => props.flow.mode !== 'practice' && got.value?.offer_practice === true)
const practiceHref = computed(() => (typeof window === 'undefined' ? '' : window.location.pathname) + '?mode=practice')

onMounted(async () => {
    if (!s().read) return
    got.value = await props.flow.read()
    if (lines.value.length) {
        try { props.flow.say(lines.value.join(' ')) } catch { /* the words are on screen; sound is extra */ }
    }
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <p v-if="s().read && flow.readFailed" class="fs-note" role="alert">{{ flow.t('read_failed') }}</p>
    <p v-else-if="s().read && got === null" class="fs-note" role="status">{{ flow.t('loading') }}</p>
    <div v-else aria-live="polite">
        <p v-if="meter" class="fs-field leg2-meter">
            <meter :value="meter.value" min="0" :max="meter.need" :aria-label="meter.words"></meter>
            <span class="fs-lede">{{ meter.words }}</span>
        </p>
        <p v-for="(line, i) in lines" :key="i" class="fs-lede">{{ line }}</p>
    </div>
    <p v-if="offer" class="fs-field">
        <a class="fs-btn" :href="practiceHref">{{ flow.t(K.practice) }}</a>
    </p>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>

<style scoped>
.leg2-meter { display: flex; align-items: center; gap: var(--space-2, 0.5rem); }
.leg2-meter meter { inline-size: min(100%, 16rem); block-size: 1rem; }
</style>
