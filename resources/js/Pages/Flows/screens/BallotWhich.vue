<script setup>
/* The which-race step of the ranked-ballot flow. It shows only when several races are open for the
 * person (the race step answered `many`). It reads every open race (ballot.races) and lists each as
 * one choice: the place, the seats, when it closes. The run keeps the chosen race ids (where the
 * person votes, not how). With one race the flow skips this step. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const races = ref(null)
const failed = ref(false)

const fmt = useLocaleFormat()
const date = (iso) => {
    try { return fmt.dateTime(iso, { dateStyle: 'long', timeStyle: 'short' }) } catch { return iso }
}

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    races.value = got.races || []
    props.flow.say(w('rb_which_count', { n: races.value.length }))
})

async function pick(r) {
    props.flow.blip?.()
    await props.flow.answer({ race_id: r.race_id, election_id: r.election_id, jurisdiction_id: r.jurisdiction_id })
    props.flow.say(w('rb_race_open', { place: r.place, seats: r.seats }))
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('rb_which_h')" :lede="w('rb_which_lede')" />
    <p v-if="flow.mode === 'practice'" class="fs-note">{{ w('rb_practice_note') }}</p>
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!races" class="fs-note" role="status">{{ w('rb_race_loading') }}</p>
    <p v-else-if="races.length === 0" class="fs-note">{{ w('rb_race_none') }}</p>
    <div v-else class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
        <FsOption v-for="r in races" :key="r.race_id" role="radio" :checked="flow.mine?.race_id === r.race_id"
                  :title="w('rb_race_open', { place: r.place, seats: r.seats })"
                  :desc="r.closes_at ? w('rb_race_closes', { date: date(r.closes_at) }) : null" @pick="pick(r)" />
    </div>
</template>
