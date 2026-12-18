<script setup>
/* Lane S5, step "start": start new, join a box of the household, or bring back a backup.
 * The choice is StartPointStep (lane S3); the server half is Steps\StartStep (a new or joining box
 * becomes a full box through setup step S1.2). */
import StartPointStep from '@/Components/FirstStart/StartPointStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

async function done(v) {
    props.flow.blip()
    try {
        await props.flow.answer({ choice: v.choice })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <StartPointStep :model-value="flow.mine?.choice || null" @done="done" />
</template>
