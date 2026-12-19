<script setup>
/* Lane GF3-A: the screen of an info step that reads facts about one thing (a chamber vote, a case).
 * The read service answers lines: a key of the flow's catalogue with its numbers and names. Each
 * line shows as one short sentence, and the lines are said aloud. The words show the moment they
 * come, whether or not sound plays.
 *
 * When the person cannot do the act (the service says who may), the screen offers the practice run
 * of the same flow. The gate itself is the server's: this screen only says what it will answer. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const got = ref(null)

/* Keys of the flow's own catalogue, never written inside a t() call here: the page words of the
 * shared catalogue are the only literal keys of a screen. */
const K = { practice: 'practice_open' }

function text(line) {
    const args = { ...(line.args || {}) }
    for (const [name, key] of Object.entries(line.keys || {})) args[name] = props.flow.t(key)
    return props.flow.t(line.key, args)
}
const lines = computed(() => (got.value?.lines || []).map(text).filter(Boolean))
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
        <p v-for="(line, i) in lines" :key="i" class="fs-lede">{{ line }}</p>
    </div>
    <p v-if="offer" class="fs-field">
        <a class="fs-btn" :href="practiceHref">{{ flow.t(K.practice) }}</a>
    </p>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
