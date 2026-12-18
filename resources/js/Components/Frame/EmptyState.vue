<script setup>
/** Frame/EmptyState — an honest empty state (lane F1): what is not there yet, and the step that fills it. Never invented data. */
import Icon from '@/Components/Ui/Icon.vue';

defineProps({
    icon: { type: String, default: 'info' },
    title: { type: String, required: true },
    body: { type: String, default: '' },
});
</script>

<template>
    <div class="frame-empty">
        <span class="frame-empty-art" aria-hidden="true"><Icon :name="icon" size="sm" /></span>
        <div>
            <h3>{{ title }}</h3>
            <p v-if="body">{{ body }}</p>
            <div v-if="$slots.default" class="frame-card-foot"><slot /></div>
        </div>
    </div>
</template>
