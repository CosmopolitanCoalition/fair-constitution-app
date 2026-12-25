<script setup>
/* Lane S5, step "reach": reach from outside. ReachCheckStep (lane S2) runs the network check of
 * this box and offers one way: open ports with router steps, a tunnel, or stay inside the home. */
import ReachCheckStep from '@/Components/Reach/ReachCheckStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

async function done(v) {
    try {
        await props.flow.answer({ way: v.way || null, chosen: v.chosen || null, reason: v.reason || null, check_id: v.check_id || null })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <ReachCheckStep :heading-level="1" :can-run="flow.signedIn" :autostart="flow.signedIn" @done="done" />
</template>
