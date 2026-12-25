<script setup>
/**
 * Wizard/WizardSteps (lane R5) — the numbered steps of a wizard. Each step shows its number (or a
 * check mark when done), its name and its state in words: done, now or to do. A step is a button
 * that opens it. Arrow keys move between the steps on a television.
 *
 * On a narrow screen, a touch screen and a TV the steps are one scrolling row of numbers, and the
 * name of the open step is on its own line below the row (.wz-now-name). The names in the row are
 * then read by a screen reader only, so a long name never squeezes into a number's width.
 */
import { useI18n } from 'vue-i18n';
import { tvFocusOn } from '@/lib/tvFocus.js';

defineProps({
    /** [{ label, done }] */
    steps: { type: Array, required: true },
    at: { type: Number, required: true },
    label: { type: String, required: true },
});
const emit = defineEmits(['go']);
const { t } = useI18n({ useScope: 'global' });

/* On a television the remote engine (lib/tvInput.js) moves the focus, in the steps and out of them. */
function move(e, i, n) {
    if (tvFocusOn()) return;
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
        <p v-if="steps[at]" class="wz-now-name" aria-hidden="true">
            <span class="wz-now-num">{{ at + 1 }}</span> {{ steps[at].label }}
        </p>
    </nav>
</template>
