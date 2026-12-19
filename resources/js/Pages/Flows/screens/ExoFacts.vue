<script setup>
/* Lane GF6-B: the screen of an info step of the flows executive-order, certify-election,
 * start-organization and propose-bill. The read service answers lines: a key of the flow's
 * catalogue with its numbers and names, and `keys` for a word that is itself a key, and an optional
 * `link` ({ href, key }: a page of the app, with the key of its words; lane Q2)
 * (App\Services\Flows\Civic: ExecutiveOrderGuide, CertifyElectionGuide, OrganizationFoundingGuide,
 * BillProposalGuide). Each line shows as one short sentence, and the lines are said aloud. The
 * words show the moment they come, whether or not sound plays.
 *
 * When the person cannot do the act now, the screen offers the practice run of the same flow. The
 * gate itself is the server's: this screen only shows what the read answered. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const got = ref(null)

/* Keys of the flow's own catalogue, never written inside a t() call here. */
const K = { practice: 'practice_open' }

function text(line) {
    const args = { ...(line.args || {}) }
    for (const [name, key] of Object.entries(line.keys || {})) args[name] = props.flow.t(key)
    return props.flow.t(line.key, args)
}
/* A line marked only: 'voice' is for a voice with no screen ("say show me"): the screen has the link. */
const lines = computed(() => (got.value?.lines || []).filter((l) => l?.only !== 'voice').map(text).filter(Boolean))
const link = computed(() => {
    const l = got.value?.link
    return l && typeof l.href === 'string' && l.href.startsWith('/') && typeof l.key === 'string' ? l : null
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
    <ul v-else class="exo-lines" aria-live="polite">
        <li v-for="(line, i) in lines" :key="i" class="fs-lede">{{ line }}</li>
    </ul>
    <p v-if="link" class="fs-field">
        <a class="fs-btn" :href="link.href">{{ flow.t(link.key) }}</a>
    </p>
    <p v-if="offer" class="fs-field">
        <a class="fs-btn" :href="practiceHref">{{ flow.t(K.practice) }}</a>
    </p>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>

<style scoped>
.exo-lines { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2, 0.5rem); }
.exo-lines li { overflow-wrap: anywhere; }
</style>
