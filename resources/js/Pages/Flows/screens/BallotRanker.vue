<script setup>
/* Lane GF3-B: the ranking control of the civic flows (BallotRank, BoardRank). Not a step screen by
 * itself. No drag: every move is a button, so it works the same by touch, by keyboard (Tab and
 * Enter) and by the arrows and OK of a TV remote (lib/tvFocus.js moves between the buttons).
 *   - "Not ranked yet": Add puts a name at the bottom of the ranking.
 *   - "Your ranking": Up, Down and Remove on each row. After a move the focus stays on the moved
 *     name, so the next press moves it again.
 * Each change is said aloud (`say`) and shown in a live region. The ranking lives in the caller's
 * `modelValue` (a list of { id, name }); this control keeps nothing. */
import { computed, nextTick, ref } from 'vue'

const props = defineProps({
    items: { type: Array, required: true },
    modelValue: { type: Array, required: true },
    w: { type: Function, required: true },
    say: { type: Function, default: () => {} },
})
const emit = defineEmits(['update:modelValue'])
const root = ref(null)
const status = ref('')

const ranked = computed(() => props.modelValue)
const pool = computed(() => props.items.filter((c) => !props.modelValue.some((r) => r.id === c.id)))

function tell(text) {
    status.value = text
    props.say(text)
}
async function focus(id, act) {
    await nextTick()
    const el = root.value?.querySelector(`[data-rank="${id}"][data-act="${act}"]`)
        || root.value?.querySelector(`[data-rank="${id}"] button:not([disabled])`)
        || root.value?.querySelector('button:not([disabled])')
    el?.focus({ preventScroll: false })
}
function set(list) {
    emit('update:modelValue', list)
}
function add(c) {
    const list = [...ranked.value, { id: c.id, name: c.name }]
    set(list)
    tell(props.w('rank_added', { name: c.name, n: list.length }))
    const left = pool.value.filter((x) => x.id !== c.id)
    if (left.length) focus(left[0].id, 'add')
    else focus(c.id, 'up')
}
function move(i, by) {
    const j = i + by
    if (j < 0 || j >= ranked.value.length) return
    const list = [...ranked.value]
    ;[list[i], list[j]] = [list[j], list[i]]
    set(list)
    tell(props.w('rank_moved', { name: list[j].name, n: j + 1 }))
    const atEdge = (by < 0 && j === 0) || (by > 0 && j === list.length - 1)
    focus(list[j].id, atEdge ? (by < 0 ? 'down' : 'up') : (by < 0 ? 'up' : 'down'))
}
function remove(i) {
    const list = [...ranked.value]
    const [gone] = list.splice(i, 1)
    set(list)
    tell(props.w('rank_removed', { name: gone.name }))
    if (list.length) focus(list[Math.min(i, list.length - 1)].id, 'remove')
    else focus(gone.id, 'add')
}
</script>

<template>
    <div ref="root" class="br">
        <h2 class="fs-h2">{{ w('rank_yours') }}</h2>
        <p v-if="!ranked.length" class="fs-note">{{ w('rank_empty') }}</p>
        <ol v-else class="br-list">
            <li v-for="(r, i) in ranked" :key="r.id" class="br-row fs-opt fs-opt--compact" :data-rank="r.id">
                <span class="br-n" aria-hidden="true">{{ i + 1 }}</span>
                <span class="fs-opt-t br-name"><span class="br-sr">{{ w('rank_choice', { n: i + 1 }) }}: </span>{{ r.name }}</span>
                <span class="br-btns">
                    <button type="button" class="fs-btn fs-btn--ghost" data-act="up" :disabled="i === 0"
                            :aria-label="w('rank_up_name', { name: r.name })" @click="move(i, -1)">{{ w('rank_up') }}</button>
                    <button type="button" class="fs-btn fs-btn--ghost" data-act="down" :disabled="i === ranked.length - 1"
                            :aria-label="w('rank_down_name', { name: r.name })" @click="move(i, 1)">{{ w('rank_down') }}</button>
                    <button type="button" class="fs-btn fs-btn--text" data-act="remove"
                            :aria-label="w('rank_remove_name', { name: r.name })" @click="remove(i)">{{ w('rank_remove') }}</button>
                </span>
            </li>
        </ol>

        <h2 class="fs-h2">{{ w('rank_pool') }}</h2>
        <p v-if="!pool.length && items.length" class="fs-note">{{ w('rank_all') }}</p>
        <ul v-else class="br-list">
            <li v-for="c in pool" :key="c.id" class="br-row fs-opt fs-opt--compact" :data-rank="c.id">
                <span class="fs-opt-t br-name">{{ c.name }}</span>
                <span class="br-btns">
                    <button type="button" class="fs-btn fs-btn--primary" data-act="add"
                            :aria-label="w('rank_add_name', { name: c.name })" @click="add(c)">{{ w('rank_add') }}</button>
                </span>
            </li>
        </ul>
        <p class="br-sr" role="status" aria-live="polite">{{ status }}</p>
    </div>
</template>

<style scoped>
.br-list { list-style: none; margin: 0 0 1rem; padding: 0; display: grid; gap: .5rem; }
.br-row { display: flex; align-items: center; gap: .75rem; flex-wrap: wrap; }
.br-n { min-width: 2ch; font-weight: 700; font-variant-numeric: tabular-nums; }
.br-name { flex: 1 1 10rem; }
.br-btns { display: flex; gap: .5rem; flex-wrap: wrap; }
.br-btns button[disabled] { opacity: .4; }
.br-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
