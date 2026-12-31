<script setup>
/* W-0551 - the state of the room voice loop and its microphone, always true.
   It shows when the microphone records, when only the wake word is heard, the seconds left to say
   yes or no, and a failure in one plain sentence with what to do. The overlay passes the state.
   Lane R2: each state has its own mark (an open microphone, a closed one, a warning), so the state
   never rests on colour alone. Sizes come from the text tokens and follow the text size.
   Lane tv (W-0628): on a phone the resting state (microphone closed, only the wake word is heard) is
   the small mark alone; its words stay for a screen reader. An open microphone, a wait for an answer
   and every failure keep their words on every screen. */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { micView } from '@/lib/voiceLoopState';
import Icon from '@/Components/Ui/Icon.vue';
import { useCornerStack, VOICE_CHIP } from '@/composables/useCornerStack.js';

const props = defineProps({ voice: { type: Object, default: null } });
const { t } = useI18n();
const view = computed(() => micView(props.voice));
const line = computed(() => view.value.key === 'waiting' ? t('c_personal.vlp_state_waiting', { n: view.value.left }) : t(`c_personal.vlp_state_${view.value.key}`));
const bad = computed(() => !!view.value?.fault || ['offline', 'none', 'error'].includes(view.value?.key));
const mark = computed(() => (bad.value ? 'alert-triangle' : view.value?.open ? 'mic' : 'mic-off'));
// At rest there is nothing to say (operator, 2026-12-31). The microphone itself shows in the corner of the box screen.
const rest = computed(() => view.value?.key === 'closed' && !bad.value);
const box = ref(null);
useCornerStack(box, VOICE_CHIP);
</script>

<template>
    <div v-if="view && !rest" ref="box" class="vlp" :class="{ open: view.open, bad }" role="status" aria-live="polite" :aria-label="t('c_personal.vlp_group')" :data-state="view.key">
        <span class="dot" aria-hidden="true"><Icon :name="mark" /></span>
        <span class="vlp-line" :title="line">{{ line }}</span>
        <span v-if="view.fault" class="why">{{ t(`c_personal.vlp_fault_${view.fault}`) }}</span>
    </div>
</template>

<style scoped>
.vlp { position: fixed; z-index: 89; inset-inline-start: calc(var(--shell-rail-w, 0rem) + var(--space-4)); bottom: calc(var(--frame-foot-h, 0rem) + var(--space-4)); max-inline-size: min(34rem, calc(100vw - var(--shell-rail-w, 0rem) - 2 * var(--space-4)));
    display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg);
    border: 1px solid var(--gov-border-strong); background: var(--gov-surface); color: var(--gov-fg); font-size: var(--text-base); box-shadow: var(--shadow-md); }
.dot { inline-size: 2rem; block-size: 2rem; border-radius: var(--radius-full); display: grid; place-items: center; flex: none; border: 2px solid var(--gov-border-strong); color: var(--gov-fg-muted); }
.dot :deep(.icon) { inline-size: 1.1rem; block-size: 1.1rem; }
.vlp.open .dot { background: var(--gov-gold); border-color: var(--gov-gold); color: var(--gov-bg); }
.vlp.open { border-color: var(--gov-gold); }
.vlp.bad { border-color: var(--status-danger); }
.vlp.bad .dot { border-color: var(--status-danger); color: var(--status-danger-fg); }
.vlp-line { flex: 1; min-inline-size: 0; overflow-wrap: anywhere; }
.why { flex-basis: 100%; color: var(--status-danger-fg); overflow-wrap: anywhere; }
[data-screen="tv"] .vlp { font-size: var(--text-xl); }
/* A phone at rest: the mark alone, small, so it stands on no card and no button of the page. */
[data-device="phone"] .vlp[data-state="closed"]:not(.bad) { padding: var(--space-1); border-radius: var(--radius-full); }
[data-device="phone"] .vlp[data-state="closed"]:not(.bad) .vlp-line { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
</style>
