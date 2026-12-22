<script>
import { reactive } from 'vue'

/* Lane GF9: the choice of a referendum ballot between the choose screen and the cast screen. It
 * lives in this page's memory only: never in the run, never in the browser's storage, never on the
 * server before the cast. A reload or leaving the page clears it. The cast screen clears it once
 * the ballot is cast. */
export const moreBallot = reactive({ question: null, choice: null })
export function clearMoreBallot() {
    moreBallot.question = null
    moreBallot.choice = null
}
</script>

<script setup>
/* Lane GF9: the choose step of the vote-referendum flow (resources/flows/vote-referendum.json).
 * It reads the question (rf.ballot, App\Services\Flows\Civic\ReferendumGuide) and shows yes and
 * no. The run keeps only { ready, question_id }: never the choice. Spoken form:
 * App\Services\Flows\Spoken\Screens\MoreSpoken (more-ballot). */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const s = () => props.flow.step
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

function text(line) {
    const args = { ...(line?.args || {}) }
    for (const [name, key] of Object.entries(line?.keys || {})) args[name] = w(key)
    return line?.key ? w(line.key, args) : ''
}

/* Keeps { ready } in step with the choice on screen. A save refused as busy is tried again. */
async function sync() {
    const want = Boolean(moreBallot.choice)
    for (let i = 0; i < 6; i++) {
        if ((props.flow.mine?.ready === true) === want && (!want || props.flow.mine?.question_id === moreBallot.question)) return
        if (await props.flow.answer({ ready: want, question_id: r.value?.question_id || null })) return
        await new Promise((res) => setTimeout(res, 200))
    }
}

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    if (moreBallot.question !== got.question_id) {
        clearMoreBallot()
        moreBallot.question = got.question_id || null
    }
    props.flow.say((got.lines || []).map(text).join(' '))
    // W-1024: the tour kept { ready } for this step and draws it again. It shows the sample choice of its script.
    if (props.flow.tourSealed && props.flow.mine?.ready && !moreBallot.choice) moreBallot.choice = props.flow.tourSealed(got).choice || null
    // A choice the page no longer holds is not ready, whatever the run said before.
    if (got.open) sync()
})

async function pick(it) {
    props.flow.blip?.()
    moreBallot.choice = it.id
    await sync()
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w(s().title || 'rf_choose_h')" :lede="w('rf_choose_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('loading') }}</p>
    <template v-else>
        <p v-for="(line, i) in r.lines || []" :key="'l' + i" class="fs-lede">{{ text(line) }}</p>
        <p v-if="!r.open" class="fs-note" role="note">{{ w('rf_ballot_closed') }}</p>
        <div v-else class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <FsOption v-for="it in r.items || []" :key="it.id" role="radio" :checked="moreBallot.choice === it.id" :title="text(it.line)" @pick="pick(it)" />
        </div>
    </template>
</template>
