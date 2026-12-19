<script setup>
/* Lane GF3-A: the facts screen of the court flow. A case reads the same way a chamber vote does:
 * lines from the read service, said aloud, and the practice offer when the person holds no seat. */
import LegFacts from './LegFacts.vue'

defineProps({ flow: { type: Object, required: true } })
</script>

<template>
    <LegFacts :flow="flow" />
</template>
