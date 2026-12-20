<script setup>
/**
 * Speech/DictateButton — the microphone beside a text field (work row W-0905).
 *
 * `v-model` is the text of the field. A press starts listening and the spoken words are added
 * after the text. A second press stops. The button is a full-size target on touch and on a TV,
 * and a remote reaches it as it reaches any button. A browser with no speech recognition draws
 * nothing, so no dead control is shown. It is a plain button with the .btn classes and no icon
 * component, so a guide step that holds it loads with no other part of the interface.
 */
import { onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { createDictation, dictationCtor } from '@/lib/dictation.js';

const props = defineProps({
    modelValue: { type: String, default: '' },
    /** The name of the field, for the label of the button: "Speak the text: Law text". */
    field: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();

const supported = !!dictationCtor();
const listening = ref(false);
const dictation = createDictation({
    lang: typeof document !== 'undefined' ? document.documentElement.lang : '',
    onText: (text) => emit('update:modelValue', text),
    onState: (on) => { listening.value = on; },
});

function toggle() {
    if (listening.value) dictation.stop();
    else dictation.start(props.modelValue);
}
onBeforeUnmount(() => dictation.stop());
</script>

<template>
    <span v-if="supported" class="dictate">
        <button
            type="button"
            class="btn btn--secondary dictate__btn"
            :aria-pressed="String(listening)"
            :aria-label="field ? t('c_civic_components.dictate.label_field', { action: listening ? t('c_civic_components.dictate.stop') : t('c_civic_components.dictate.start'), field }) : undefined"
            @click="toggle"
        >
            {{ listening ? t('c_civic_components.dictate.stop') : t('c_civic_components.dictate.start') }}
        </button>
        <span role="status" class="dictate__state">{{ listening ? t('c_civic_components.dictate.listening') : '' }}</span>
    </span>
</template>

<style scoped>
.dictate { display: inline-flex; align-items: center; gap: 0.6rem; flex-wrap: wrap; margin-block-start: 0.4rem; }
.dictate__btn { min-block-size: 44px; }
.dictate__state { color: var(--ink-muted, inherit); font-size: 0.9em; }
:global(:root[data-screen="tv"]) .dictate__btn { min-block-size: 56px; }
</style>
