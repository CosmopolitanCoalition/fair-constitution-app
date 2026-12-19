<script setup>
/**
 * Ui/MicCheck: the one microphone check of the app (lane P1). A button asks the browser for the
 * microphone, a bar shows the level for a few seconds, then the microphone is let go. Nothing is
 * recorded or sent (lib/micCheck.js). The page gives the words, so each page keeps its own text:
 * the guest join page of a call, the sound step of the voice guide, the Voice page.
 *
 * Emits `result` with heard, quiet or none when the check ends.
 */
import { onBeforeUnmount, ref } from 'vue';
import { startMicCheck } from '@/lib/micCheck.js';

const props = defineProps({
    /** The words of the button. */
    label: { type: String, required: true },
    /** The words while the bar shows the level. */
    listening: { type: String, required: true },
    heard: { type: String, required: true },
    quiet: { type: String, required: true },
    none: { type: String, required: true },
    /** The classes of the button and of the lines, so the check fits the page around it. */
    buttonClass: { type: String, default: 'btn btn--secondary' },
    noteClass: { type: String, default: 'mic-check-note' },
    /** Milliseconds the level is read. */
    ms: { type: Number, default: undefined },
    /** The browser parts, for a test. */
    media: { type: Object, default: undefined },
    audioContext: { type: Function, default: undefined },
});
const emit = defineEmits(['result']);

const state = ref('');
const level = ref(0);
let check = null;

async function run() {
    if (state.value === 'busy') return;
    state.value = 'busy';
    const opts = { onLevel: (v) => { level.value = v; } };
    if (props.ms !== undefined) opts.ms = props.ms;
    if (props.media !== undefined) opts.media = props.media;
    if (props.audioContext !== undefined) opts.Ctx = props.audioContext;
    check = startMicCheck(opts);
    const word = await check.done;
    check = null;
    state.value = word;
    emit('result', word);
}

onBeforeUnmount(() => { check?.stop(); });

defineExpose({ run, state });
</script>

<template>
    <div class="mic-check">
        <button type="button" :class="buttonClass" :disabled="state === 'busy'" @click="run">{{ label }}</button>
        <template v-if="state === 'busy'">
            <p :class="noteClass" role="status">{{ listening }}</p>
            <meter class="mic-check-level" min="0" max="100" :value="level" :aria-label="label" />
        </template>
        <p v-else-if="state === 'heard'" :class="noteClass" role="status">{{ heard }}</p>
        <p v-else-if="state === 'quiet'" :class="noteClass" role="alert">{{ quiet }}</p>
        <p v-else-if="state === 'none'" :class="noteClass" role="alert">{{ none }}</p>
    </div>
</template>

<style scoped>
.mic-check { display: grid; gap: var(--space-2, .5rem); justify-items: start; min-width: 0; }
.mic-check-level { inline-size: 100%; block-size: 1rem; }
.mic-check-note { margin: 0; overflow-wrap: anywhere; }
</style>
