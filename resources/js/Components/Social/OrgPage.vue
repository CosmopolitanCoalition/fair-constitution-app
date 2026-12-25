<script setup>
/** W-1114: a page inside one organization: the head and the one row of its sections, then the name of the page. */
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';

defineProps({ organization: { type: Object, required: true }, title: { type: String, required: true }, intro: { type: String, required: true }, current: { type: String, default: 'rooms' } });
</script>

<template>
    <div class="frame-page sp-organizations org-social">
        <OrganizationNav :organization="organization" :current="current" :intro="intro" />
        <div class="org-social-head"><h2>{{ title }}</h2><div v-if="$slots.actions" class="frame-card-foot"><slot name="actions" /></div></div>
        <slot />
    </div>
</template>

<style scoped>
.org-social-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2); }
.org-social-head h2 { margin: 0; font-size: var(--text-xl); }
.org-social-head .frame-card-foot { margin: 0; }
.org-social :deep(.muted) { color: var(--gov-fg-muted); }
.org-social :deep(.me-form) { display: grid; gap: var(--space-3); max-inline-size: 40rem; }
.org-social :deep(.me-form-pair) { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr)); }
.org-social :deep(.me-prose) { white-space: pre-wrap; overflow-wrap: anywhere; }
.org-social :deep(:is(.btn, .select, .field-input)) { min-block-size: var(--frame-target, 2.75rem); }
</style>
