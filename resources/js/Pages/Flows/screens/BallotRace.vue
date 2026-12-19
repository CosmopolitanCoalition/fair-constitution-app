<script setup>
/* Lane GF3-B: the race step of the ranked-ballot flow. It reads the race the person may vote in
 * now (ballot.race) and says it plainly: the place, the seats, the candidates, when it closes. When
 * there is nothing to cast (no ballot open in the person's place, or already voted) it says why and
 * offers practice. The run keeps the race ids (where the person votes is not how) and `why`. When
 * several races are open it says how many and answers `many`; the which-race step picks one. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const practice = props.flow.mode === 'practice'

const fmt = useLocaleFormat()
const date = (iso) => {
    try { return fmt.dateTime(iso, { dateStyle: 'long', timeStyle: 'short' }) } catch { return iso }
}

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    const why = got.open ? 'open' : (got.why || 'none')
    // Several open races: `many` puts the which-race step on the path. Before the choice no race is named.
    const answer = !got.open ? { why }
        : got.race_id ? { why, race_id: got.race_id, election_id: got.election_id, jurisdiction_id: got.jurisdiction_id }
        : { why }
    if (got.many) answer.many = true
    const mine = props.flow.mine || {}
    if (mine.why !== answer.why || mine.race_id !== answer.race_id || (mine.many === true) !== (answer.many === true)) await props.flow.answer(answer)
    props.flow.say(got.open && !got.race_id ? w('rb_race_many', { n: got.count })
        : got.open ? w('rb_race_open', { place: got.place, seats: got.seats })
        : why === 'voted' ? w('rb_race_voted') : w('rb_race_none'))
})
</script>

<template>
    <template v-if="r && r.open && !r.race_id">
        <FsHead :eyebrow="flow.chapterText" :title="w('rb_race_many_h')" :lede="w('rb_race_many', { n: r.count })" />
        <p v-if="practice" class="fs-note">{{ w('rb_practice_note') }}</p>
        <p class="fs-note">{{ w('rb_race_where') }}</p>
    </template>
    <template v-else-if="!r || r.open">
        <FsHead :eyebrow="flow.chapterText" :title="w('rb_race_h')" />
        <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
        <p v-else-if="!r" class="fs-note" role="status">{{ w('rb_race_loading') }}</p>
        <template v-else>
            <p v-if="practice" class="fs-note">{{ w('rb_practice_note') }}</p>
            <p class="fs-lede">{{ w('rb_race_open', { place: r.place, seats: r.seats }) }}</p>
            <p class="fs-lede">{{ w('rb_race_candidates', { n: (r.candidates || []).length }) }}</p>
            <p v-if="r.closes_at" class="fs-note">{{ w('rb_race_closes', { date: date(r.closes_at) }) }}</p>
            <p class="fs-note">{{ w('rb_race_where') }}</p>
        </template>
    </template>
    <template v-else>
        <FsHead :eyebrow="flow.chapterText" :title="r.why === 'voted' ? w('rb_race_voted_h') : w('rb_race_none_h')"
                :lede="r.why === 'voted' ? w('rb_race_voted') : w('rb_race_none')" />
        <p v-if="!practice" class="fs-field">
            <a class="fs-btn fs-btn--primary" href="/flows/ranked-ballot?mode=practice">{{ w('rb_try_practice') }}</a>
        </p>
    </template>
    <CitePanel :cite="flow.step.cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
