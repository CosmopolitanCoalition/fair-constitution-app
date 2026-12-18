<script setup>
/**
 * Community/CivicSteps — the one step line of a community process (lane R4): the stages of
 * an election, the path of a bill, the life of a case. Done steps show a check, the current
 * step a filled ring, later steps an empty ring; each step also carries the word (done, now,
 * later) for a screen reader, so the state never rests on colour. A stopped process (a
 * cancelled election, a withdrawn bill) marks its last step "stopped".
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { civicWords } from './civicWords.js';

const props = defineProps({
    /** [{ key, label }] in order. */
    steps: { type: Array, required: true },
    /** The key of the current step. Null: no step has started. */
    current: { type: String, default: null },
    /** Every step is done (the process ended). */
    finished: { type: Boolean, default: false },
    /** The process stopped at the current step. */
    stopped: { type: Boolean, default: false },
    /** The accessible name of the list. */
    label: { type: String, default: '' },
});
const { t } = useI18n({ useScope: 'global' });
const words = civicWords(t);

const nowIndex = computed(() => (props.finished ? props.steps.length : props.steps.findIndex((s) => s.key === props.current)));
const rows = computed(() => props.steps.map((s, i) => {
    const state = i < nowIndex.value ? 'done' : i === nowIndex.value ? (props.stopped ? 'stopped' : 'now') : 'later';
    return { ...s, state };
}));
</script>

<template>
    <ol class="civ-steps" :aria-label="label || undefined">
        <li v-for="s in rows" :key="s.key" :class="'is-' + s.state" :aria-current="s.state === 'now' ? 'step' : undefined">
            <span class="civ-step-dot" aria-hidden="true">
                <Icon v-if="s.state === 'done'" name="check" size="sm" />
                <Icon v-else-if="s.state === 'stopped'" name="x" size="sm" />
            </span>
            <span>{{ s.label }}</span>
            <span v-if="s.state === 'now' || s.state === 'stopped'" class="civ-step-word">{{ words.step(s.state) }}</span>
            <span v-else class="visually-hidden"> ({{ words.step(s.state) }})</span>
        </li>
    </ol>
</template>
