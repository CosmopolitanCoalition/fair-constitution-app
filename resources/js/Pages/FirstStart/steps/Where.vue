<script setup>
/* Lane S5, step "where": where is this box. WhereStep (lane S4) finds the place (reads only); the
 * places step saves it. "On the move" skips the places step. */
import WhereStep from '@/Components/FirstStart/WhereStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

async function done(v) {
    try {
        await props.flow.answer(v.skipped ? { skipped: true } : {
            label: v.label, mode: v.mode, jurisdiction_id: v.jurisdiction_id || null,
            lat: v.lat ?? null, lng: v.lng ?? null, chain: Array.isArray(v.chain) ? v.chain : null,
        })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <WhereStep :first="true" :initial-label="flow.mine?.label || ''" @done="done" />
</template>
