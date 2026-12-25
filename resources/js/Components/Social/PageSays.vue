<script setup>
/** W-1114: the answer of the last act on a page: one notice, or the refusal with its problems. */
import Icon from '@/Components/Ui/Icon.vue';

defineProps({ notice: { type: String, default: '' }, error: { type: String, default: '' }, problems: { type: Array, default: () => [] } });
</script>

<template>
    <p v-if="notice" role="status" class="frame-chip frame-chip--ok so-says"><Icon name="check" size="sm" />{{ notice }}</p>
    <div v-if="error" role="alert" class="field-error so-says">
        <p><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <ul v-if="problems.length"><li v-for="p in problems" :key="p">{{ p }}</li></ul>
    </div>
</template>

<style scoped>
.so-says { justify-self: start; }
.so-says p { margin: 0; }
</style>
