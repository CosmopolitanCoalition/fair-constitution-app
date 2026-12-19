<script setup>
/* Lane GF11: the numbers step of the join-mesh guide. It reads the newest request that waits
 * (mesh.digits): the name of the other box and its six groups of numbers, made from the keys of the
 * two boxes. The two owners read the numbers to each other. The run keeps { id } of the request, so
 * the next acts confirm or end that one request. No request: it says so and keeps { id: null }. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const r = ref(null)
const failed = ref(false)

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    r.value = got
    await props.flow.answer({ id: got.id || null })
    try { props.flow.say(got.id ? w('jm_digits_spoken', { box: got.box, digits: String(got.digits).split(' ').join(', ') }) : w('jm_digits_none')) } catch { /* the words are on screen */ }
})
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('jm_digits_h')" :lede="w('jm_digits_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!r" class="fs-note" role="status">{{ w('bx_loading') }}</p>
    <p v-else-if="!r.id" class="fs-note" role="status">{{ w('jm_digits_none') }}</p>
    <template v-else>
        <p class="fs-lede">{{ w('jm_digits_box', { box: r.box }) }}</p>
        <p class="fs-field bx-digits" aria-live="polite">{{ r.digits }}</p>
        <p v-if="!r.can_confirm" class="fs-note">{{ w('jm_digits_cannot') }}</p>
    </template>
</template>

<style scoped>
.bx-digits { font-size: 1.6rem; letter-spacing: 0.08em; font-variant-numeric: tabular-nums; word-spacing: 0.4em; }
</style>
