<script setup>
/* Lane S5, step "places": your places, each with its chain up to the planet. PlacesStep (lane S4)
 * saves them through POST /first-start/places (PersonPlaces) and files the home through the
 * residency path. It starts from the saved places, else from the place of the "where" step. */
import { computed } from 'vue'
import PlacesStep from '@/Components/FirstStart/PlacesStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

const start = computed(() => {
    const saved = props.flow.mine?.places
    if (Array.isArray(saved) && saved.length) {
        // A saved fixed place is sent again by its place id; the point was never kept.
        return saved.map((p) => (p.jurisdiction_id
            ? { label: p.label, mode: 'place', jurisdiction_id: p.jurisdiction_id, chain: p.chain || null }
            : { label: p.label, mode: 'move', chain: null }))
    }
    const where = props.flow.answers.where
    return where && where.mode && !where.skipped ? [where] : []
})

async function done(v) {
    try {
        await props.flow.answer({ places: v.places || [], residency: v.residency || 'none', skipped: Boolean(v.skipped) })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <PlacesStep :places="start" :inside="flow.inside" @done="done" />
</template>
