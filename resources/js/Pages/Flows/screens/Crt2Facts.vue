<script setup>
/* Lane GF6-A: the facts screen of the court room guides (jury-service, witness-testimony,
 * judge-verdict, file-appeal). The read service (App\Services\Flows\Civic\CourtRoomGuide) answers
 * lines: a key of the catalogue c_flow_court2 with its names and numbers. Each line shows as one
 * short sentence, and the lines are said aloud. Links the read names (the summons, the court room,
 * a case) show as buttons under the lines. When the person cannot do the act, the screen offers the
 * practice run of the same flow. The gates are the server's: this screen only says what it answered. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const w = (k, a) => props.flow.t(k, a)
const got = ref(null)

/* Keys of the flow's own catalogue, named once here. */
const K = { practice: 'practice_open', loading: 'loading', failed: 'read_failed' }

function text(line) {
    const args = { ...(line.args || {}) }
    for (const [name, key] of Object.entries(line.keys || {})) args[name] = w(key)
    return w(line.key, args)
}
const lines = computed(() => (got.value?.lines || []).map(text).filter(Boolean))
const links = computed(() => (got.value?.links || []).filter((l) => typeof l?.href === 'string' && l.href.startsWith('/') && !l.href.startsWith('//')))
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
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title)" :lede="s().lede ? w(s().lede) : null" />
    <p v-if="s().read && flow.readFailed" class="fs-note" role="alert">{{ w(K.failed) }}</p>
    <p v-else-if="s().read && got === null" class="fs-note" role="status">{{ w(K.loading) }}</p>
    <div v-else aria-live="polite">
        <p v-for="(line, i) in lines" :key="i" class="fs-lede">{{ line }}</p>
    </div>
    <p v-for="(l, i) in links" :key="'l' + i" class="fs-field">
        <a class="fs-btn" :href="l.href">{{ w(l.key, l.args || {}) }}</a>
    </p>
    <p v-if="offer" class="fs-field">
        <a class="fs-btn" :href="practiceHref">{{ w(K.practice) }}</a>
    </p>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
