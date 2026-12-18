<script setup>
/* W-0551 - the state of the room voice loop and its microphone, always true.
   It shows when the microphone records, when only the wake word is heard, the seconds left to say
   yes or no, and a failure in one plain sentence with what to do. The overlay passes the state. */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { micView } from '@/lib/voiceLoopState';

const props = defineProps({ voice: { type: Object, default: null } });
const { t } = useI18n();
const view = computed(() => micView(props.voice));
const line = computed(() => view.value.key === 'waiting' ? t('c_personal.vlp_state_waiting', { n: view.value.left }) : t(`c_personal.vlp_state_${view.value.key}`));
</script>

<template>
    <div v-if="view" class="vlp" :class="{ open: view.open, bad: !!view.fault || view.key === 'offline' }" role="status" aria-live="polite" :aria-label="t('c_personal.vlp_group')">
        <span class="dot" aria-hidden="true"></span>
        <span>{{ line }}</span>
        <span v-if="view.fault" class="why">{{ t(`c_personal.vlp_fault_${view.fault}`) }}</span>
    </div>
</template>

<style scoped>
.vlp { position: fixed; z-index: 89; inset-inline-start: calc(var(--shell-rail-w, 0rem) + 1.5rem); bottom: calc(var(--frame-foot-h, 0rem) + 1.5rem); max-width: min(34rem, 80vw); display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;
    padding: 0.5rem 0.9rem; border-radius: 1rem; border: 1px solid var(--gov-border-strong, currentColor); background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); font-size: 1.05rem; }
.dot { width: 0.8rem; height: 0.8rem; border-radius: 50%; border: 2px solid currentColor; flex: none; }
.vlp.open .dot { background: var(--gov-primary, Highlight); border-color: var(--gov-primary, Highlight); }
.vlp.bad { border-color: var(--gov-danger, currentColor); }
.why { flex-basis: 100%; color: var(--gov-danger, inherit); }
</style>
