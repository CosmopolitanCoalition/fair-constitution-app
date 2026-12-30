<script setup>
/* Lane S5, step "start": start new, join a box of the household, or bring back a backup.
 * The choice is StartPointStep (lane S3); the server half is Steps\StartStep (a new or joining box
 * becomes a full box through setup step S1.2). */
import { onMounted, ref } from 'vue'
import StartPointStep from '@/Components/FirstStart/StartPointStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

/* The size of this box shows only on a box with little memory. Without the answer the step works as before. */
const size = ref(null)
onMounted(async () => {
    try { const d = await props.flow.data(); if (d?.light) size.value = { gb: d.full_gb || null } } catch { /* the choices stay */ }
})

async function done(v) {
    props.flow.blip()
    try {
        await props.flow.answer({ choice: v.choice })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <StartPointStep :model-value="flow.mine?.choice || null" :small="size" @done="done" />
</template>
