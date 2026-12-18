<script setup>
/**
 * Wizard/WizardSteps (lane R5) — the numbered steps of a wizard. Each step shows its number (or a
 * check mark when done), its name and its state in words: done, now or to do. A step is a button
 * that opens it. Arrow keys move between the steps on a television.
 */
import { useI18n } from 'vue-i18n';

defineProps({
    /** [{ label, done }] */
    steps: { type: Array, required: true },
    at: { type: Number, required: true },
    label: { type: String, required: true },
});
const emit = defineEmits(['go']);
const { t } = useI18n({ useScope: 'global' });

function move(e, i, n) {
    const d = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key];
    if (!d) return;
    const next = e.currentTarget.closest('ol')?.querySelectorAll('button')[Math.min(Math.max(i + d, 0), n - 1)];
    if (next) { e.preventDefault(); next.focus(); }
}
</script>

<template>
    <nav :aria-label="label">
        <ol class="wz-steps">
            <li v-for="(s, i) in steps" :key="i">
                <button type="button" class="wz-step" :class="{ 'is-done': s.done }" :aria-current="i === at ? 'step' : undefined"
                        @click="emit('go', i)" @keydown="move($event, i, steps.length)">
                    <span class="wz-num" aria-hidden="true">{{ s.done ? '\u2713' : i + 1 }}</span>
                    <span class="wz-step-text">
                        <span>{{ s.label }}</span>
                        <span class="wz-step-state">{{ i === at ? t('c_boxspace.step_now') : s.done ? t('c_boxspace.step_done') : t('c_boxspace.step_todo') }}</span>
                    </span>
                </button>
            </li>
        </ol>
    </nav>
</template>
