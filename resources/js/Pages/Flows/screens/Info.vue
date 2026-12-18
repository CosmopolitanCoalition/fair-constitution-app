<script setup>
/* Lane GF1: the built-in screen of an info step: text, the words of a read service when the step
 * has one (said aloud), and the citation panel slot (empty until GF3 fills it). */
import { onMounted } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step

onMounted(async () => {
    if (!s().read) return
    const r = await props.flow.read()
    if (r?.words) props.flow.say(r.words)
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="flow.t(s().title)" :lede="s().lede ? flow.t(s().lede) : null" />
    <p v-if="s().read && flow.words === null" class="fs-note" role="status">{{ flow.t('loading') }}</p>
    <p v-else-if="flow.words" class="fs-lede" aria-live="polite">{{ flow.words }}</p>
    <CitePanel :cite="s().cite || []" :t="flow.t" />
</template>
