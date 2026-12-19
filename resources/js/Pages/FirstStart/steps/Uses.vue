<script setup>
/* Lane S5, step "uses": what do you want from this. UsesStep (lane S4) saves through POST
 * /first-start/uses (FirstStartUses, the one map). The answer keeps `steps`, the later screens the
 * server says the answers add; the flow file (resources/flows/first-start.json) reads it, so the map stays in one place. */
import UsesStep from '@/Components/FirstStart/UsesStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

async function done(v) {
    try {
        await props.flow.answer({ uses: v.uses || [], steps: v.steps || [], kits: v.kits || [], from_main: v.from_main || [], skipped: Boolean(v.skipped) })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <UsesStep :initial="flow.mine?.uses || []" @done="done" />
</template>
