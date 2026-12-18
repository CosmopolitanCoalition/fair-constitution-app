<script setup>
/* Lane wi-voice-state-card - one clear word for what the assistant does now, each state with its own look.
   listening: a filled dot that pulses, the primary colour, a solid edge.
   transcribing: three dots in a row, the information colour, a dashed edge. The microphone is closed.
   thinking: a ring that turns, the warning colour, a dotted edge.
   speaking: three bars, the success colour, a double edge.
   The look does not rest on colour alone: the word, the mark and the edge differ too. */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { ASSISTANT_STATES } from '@/lib/assistantResult';

const props = defineProps({ state: { type: String, default: null }, size: { type: String, default: 'md' } });
const { t } = useI18n();
const shown = computed(() => (ASSISTANT_STATES.includes(props.state) ? props.state : null));
</script>

<template>
    <p v-if="shown" class="asb" :class="[`asb--${shown}`, `asb--${size}`]" role="status" aria-live="polite" :aria-label="t('c_personal.ast_group')" :data-state="shown">
        <span class="asb-mark" aria-hidden="true">
            <i v-if="shown === 'transcribing' || shown === 'speaking'"></i><i v-if="shown === 'transcribing' || shown === 'speaking'"></i><i v-if="shown === 'transcribing' || shown === 'speaking'"></i>
        </span>
        <span class="asb-word">{{ t(`c_personal.ast_state_${shown}`) }}</span>
    </p>
</template>

<style scoped>
.asb { --asb-c: var(--gov-primary); display: inline-flex; align-items: center; gap: var(--space-2); margin: 0; min-block-size: var(--target-min);
    padding-block: var(--space-1); padding-inline: var(--space-3); border-radius: var(--radius-md); border: 2px solid var(--asb-c);
    background: color-mix(in oklch, var(--asb-c) 14%, var(--gov-surface)); color: var(--gov-fg); font-size: var(--text-lg); font-weight: 600; line-height: var(--lh-lg); }
.asb--lg { font-size: var(--text-2xl); line-height: var(--lh-2xl); padding-inline: var(--space-4); gap: var(--space-3); }
.asb-mark { display: inline-flex; align-items: center; justify-content: center; gap: 0.15em; inline-size: 1.1em; block-size: 1.1em; flex: none; }
.asb-word { overflow-wrap: anywhere; }

/* Listening: the microphone records. A filled dot that pulses. */
.asb--listening { --asb-c: var(--gov-primary); }
.asb--listening .asb-mark { border-radius: 50%; background: var(--asb-c); animation: asb-pulse 1.2s ease-in-out infinite; }

/* Transcribing: the microphone closed, the words are written down. Three dots that fill in turn. */
.asb--transcribing { --asb-c: var(--status-info); border-style: dashed; }
.asb--transcribing .asb-mark i { inline-size: 0.25em; block-size: 0.25em; border-radius: 50%; background: var(--asb-c); animation: asb-step 1s ease-in-out infinite; }
.asb--transcribing .asb-mark i:nth-child(2) { animation-delay: 0.2s; }
.asb--transcribing .asb-mark i:nth-child(3) { animation-delay: 0.4s; }

/* Thinking: a ring that turns. */
.asb--thinking { --asb-c: var(--status-warning); border-style: dotted; }
.asb--thinking .asb-mark { border-radius: 50%; border: 0.15em solid var(--asb-c); border-inline-end-color: transparent; animation: asb-turn 1s linear infinite; }

/* Speaking: three bars that rise and fall. */
.asb--speaking { --asb-c: var(--status-success); border-style: double; border-width: 4px; }
.asb--speaking .asb-mark i { inline-size: 0.18em; block-size: 0.9em; border-radius: var(--radius-sm); background: var(--asb-c); transform-origin: center; animation: asb-bar 0.9s ease-in-out infinite; }
.asb--speaking .asb-mark i:nth-child(2) { animation-delay: 0.15s; }
.asb--speaking .asb-mark i:nth-child(3) { animation-delay: 0.3s; }

@keyframes asb-pulse { 50% { transform: scale(0.7); opacity: 0.6; } }
@keyframes asb-step { 50% { opacity: 0.25; } }
@keyframes asb-turn { to { transform: rotate(1turn); } }
@keyframes asb-bar { 50% { transform: scaleY(0.4); } }
@media (prefers-reduced-motion: reduce) {
    .asb-mark, .asb-mark i { animation: none !important; }
}
</style>
