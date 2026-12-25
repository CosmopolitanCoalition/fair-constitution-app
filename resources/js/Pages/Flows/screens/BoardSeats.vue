<script setup>
/* Lane GF3-B: the board step of the board-chair-vote flow: who sits on the person's board, on the
 * owner side and the worker side, and why the worker side has its size (the Art. III section 6
 * rule with the thresholds in force, read by board.seats). With nothing to do (no seat, a chair
 * already elected, or this seat cast already) it says why and offers practice. */
import { computed, onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import CitePanel from '@/flows/CitePanel.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)
const practice = props.flow.mode === 'practice'
const sides = computed(() => {
    const out = []
    for (const side of ['owner', 'worker', 'governor']) {
        const people = (r.value?.members || []).filter((m) => m.side === side)
        if (people.length) out.push({ side, people })
    }
    return out
})
const fmt = useLocaleFormat()
const num = (n) => fmt.number(n)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    const answer = got.open ? { why: 'open', organization_id: got.organization_id, vote_open: Boolean(got.vote_open) } : { why: got.why || 'none' }
    const mine = props.flow.mine || {}
    if (mine.why !== answer.why || mine.organization_id !== answer.organization_id || mine.vote_open !== answer.vote_open) await props.flow.answer(answer)
    if (got.why === 'none') props.flow.say(w('bc_board_none'))
})
</script>

<template>
    <FsHead v-if="r && r.why === 'none'" :eyebrow="flow.chapterText" :title="w('bc_board_none_h')" :lede="w('bc_board_none')" />
    <FsHead v-else :eyebrow="flow.chapterText" :title="r && r.organization ? r.organization : w('bc_board_h')"
            :lede="r && r.organization ? w('bc_board_h') : null" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('bc_board_loading') }}</p>
    <template v-else-if="r.why !== 'none'">
        <p v-if="practice" class="fs-note">{{ w('bc_practice_note') }}</p>
        <section v-for="g in sides" :key="g.side" class="fs-field">
            <h2 class="fs-h2">
                {{ g.side === 'owner' ? w('bc_board_owner', { n: g.people.length }) : g.side === 'worker' ? w('bc_board_worker', { n: g.people.length }) : w('bc_board_side_governor') }}
            </h2>
            <ul class="fs-opts fs-opts--one">
                <li v-for="m in g.people" :key="m.id" class="fs-opt fs-opt--compact">
                    <span class="fs-opt-t">{{ m.mine ? w('bc_board_you', { name: m.name }) : m.name }}</span>
                </li>
            </ul>
        </section>
        <p class="fs-lede">{{ w('bc_board_why', { workers: num(r.workers), count: num(r.workers), min: num(r.first_worker_seat_at), par: num(r.parity_at) }) }}</p>
        <p class="fs-note">{{ w('bc_board_rule', { n: r.worker_seats_by_rule }) }}</p>
        <p v-if="r.owner_seats > 0 && r.worker_seats_by_rule >= r.owner_seats" class="fs-note">{{ w('bc_board_parity', { n: r.owner_seats }) }}</p>
        <p v-if="r.next_worker_seat_at" class="fs-note">{{ w('bc_board_next', { n: num(r.next_worker_seat_at) }) }}</p>
        <div v-if="r.why === 'chair' || r.why === 'voted'" role="status">
            <p class="fs-h2">{{ r.why === 'chair' ? w('bc_board_chair_h') : w('bc_board_voted_h') }}</p>
            <p class="fs-note">{{ r.why === 'chair' ? w('bc_board_chair', { name: r.chair || '' }) : w('bc_board_voted') }}</p>
        </div>
    </template>
    <p v-if="r && !r.open && !practice" class="fs-field">
        <a class="fs-btn fs-btn--primary" href="/flows/board-chair-vote?mode=practice">{{ w('bc_try_practice') }}</a>
    </p>
    <CitePanel :cite="flow.step.cite || []" :t="flow.t" :resolve="flow.cite" />
</template>
