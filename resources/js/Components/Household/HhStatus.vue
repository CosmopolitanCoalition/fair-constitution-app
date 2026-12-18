<script setup>
/**
 * Household/HhStatus — the status line of a Household page (lane R2). A saved change reads with a
 * check mark, a failure with a warning mark, and a plain note with an info mark. The words carry the
 * meaning; the colour only repeats it.
 */
import Icon from '@/Components/Ui/Icon.vue';

defineProps({
    notice: { type: String, default: '' },
    error: { type: String, default: '' },
    info: { type: String, default: '' },
});
</script>

<template>
    <p v-if="error" role="alert" class="hh-msg hh-msg--error"><Icon name="alert-triangle" /><span>{{ error }}</span></p>
    <p v-if="notice" role="status" class="hh-msg hh-msg--ok"><Icon name="check" /><span>{{ notice }}</span></p>
    <p v-if="info" role="status" class="hh-msg"><Icon name="info" /><span>{{ info }}</span></p>
</template>
