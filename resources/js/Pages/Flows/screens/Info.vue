<script setup>
/* Lane GF1: the built-in screen of an info step: text, the words of a read service when the step
 * has one (said aloud), and the citation panel.
 * Lane GF2: the words show the moment they come, whether or not sound plays; the screen never waits
 * on audio, and a failed read says so instead of waiting for ever. */
import { onMounted } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step

onMounted(async () => {
    if (!s().read) return
    const r = await props.flow.read()
    if (r?.words) {
        try { props.flow.say(r.words) } catch { /* the words are on screen; sound is extra */ }
    }
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <p v-if="s().read && flow.readFailed" class="fs-note" role="alert">{{ flow.t('read_failed') }}</p>
    <p v-else-if="s().read && flow.words === null" class="fs-note" role="status">{{ flow.t('loading') }}</p>
    <p v-else-if="flow.words" class="fs-lede" aria-live="polite">{{ flow.words }}</p>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
