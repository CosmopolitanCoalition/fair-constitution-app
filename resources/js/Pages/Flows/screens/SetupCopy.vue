<script setup>
/* W-0498, W-0673: a part of SetupRecords and SetupConnect, not a step screen. One value to copy into an
 * outside page: its name, the value as text and a Copy button that says when it worked. */
import { ref } from 'vue'

const props = defineProps({
    label: { type: String, required: true },
    value: { type: String, required: true },
    copyText: { type: String, required: true },
    copiedText: { type: String, required: true },
})
const copied = ref(false)

async function copy() {
    try {
        await navigator.clipboard.writeText(props.value)
        copied.value = true
        setTimeout(() => (copied.value = false), 1800)
    } catch {
        /* The clipboard is blocked. The value stays on the screen as text to select. */
    }
}
</script>

<template>
    <div class="setup-copy">
        <span class="fs-note">{{ label }}</span>
        <code class="setup-copy-v">{{ value }}</code>
        <button type="button" class="fs-btn fs-btn--ghost" :aria-label="copyText + ': ' + label" @click="copy"><span aria-live="polite">{{ copied ? copiedText : copyText }}</span></button>
    </div>
</template>

<style scoped>
.setup-copy { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: var(--space-1) var(--space-3); }
.setup-copy .fs-note { grid-column: 1 / -1; margin: 0; }
.setup-copy-v { overflow-wrap: anywhere; font-size: var(--text-lg); }
</style>
