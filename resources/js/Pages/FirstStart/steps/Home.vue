<script setup>
/* Lane S5, step "home": do you live where the box is. HomeStep (lane S4) makes the household of one
 * (HomeHousehold) and names it through POST /first-start/home. */
import HomeStep from '@/Components/FirstStart/HomeStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })

async function done(v) {
    try {
        await props.flow.answer({ member: v.member, household: v.household || null, just_you: Boolean(v.just_you) })
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <HomeStep :initial="flow.mine?.member || null" @done="done" />
</template>
