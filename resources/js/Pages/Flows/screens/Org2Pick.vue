<script setup>
/* Lane GF12: the pick screen of the flows inside an organization (join-organization, board-election,
 * worker-representation, make-agreement, endorse-candidate). It reads the step's service: an
 * organization, a board race, an employer, a person, a change, a candidacy or a request. One item is
 * the choice; of several the person picks one. The run keeps { id, name } and the values the item
 * carries under `keep` (a race keeps its place, a candidacy whether the board checked it).
 * Spoken form: App\Services\Flows\Spoken\Screens\Org2Spoken (org-pick). */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import CitePanel from '@/flows/CitePanel.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
/* Keys of the flow's own catalogue, never written inside a t() call here. */
const K = { practice: 'practice_open' }
const offer = computed(() => props.flow.mode !== 'practice' && r.value?.offer_practice === true)
const practiceHref = computed(() => (typeof window === 'undefined' ? '' : window.location.pathname) + '?mode=practice')

function text(line) {
    const args = { ...(line?.args || {}) }
    for (const [name, key] of Object.entries(line?.keys || {})) args[name] = w(key)
    return line?.key ? w(line.key, args) : ''
}

function more(it) {
    return (it.lines || []).map(text).join(' ')
}

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    const items = got.items || []
    if (items.length === 1 && props.flow.mine?.id !== items[0].id) {
        await pick(items[0], false)
        return
    }
    props.flow.say((got.lines || []).map(text).join(' '))
})

async function pick(it, sound = true) {
    if (sound) props.flow.blip?.()
    await props.flow.answer({ id: it.id, name: it.name, ...(it.keep || {}) })
    props.flow.say([text(it.line), more(it)].filter(Boolean).join(' '))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title)" :lede="s().lede ? w(s().lede) : null" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
    <template v-else>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede">{{ text(line) }}</p>
        <div v-if="(r.items || []).length" class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <FsOption v-for="it in r.items" :key="it.id" role="radio" :checked="flow.mine?.id === it.id" :title="text(it.line)"
                :desc="more(it) || null" @pick="pick(it)" />
        </div>
        <p v-if="offer" class="fs-field">
            <a class="fs-btn" :href="practiceHref">{{ w(K.practice) }}</a>
        </p>
    </template>
    <CitePanel :cite="s().cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
