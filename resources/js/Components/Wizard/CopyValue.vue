<script setup>
/**
 * Wizard/CopyValue (lane R5) — one value the person copies into an outside service's console:
 * its name, the value as text and a Copy button. The words "Copied" are read out once.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import '../../../css/cga/box-space.css';

const props = defineProps({
    label: { type: String, required: true },
    value: { type: String, required: true },
    hint: { type: String, default: '' },
    /** The words of the button, when a page names its own (lane R5b). Left out: Copy. */
    copyLabel: { type: String, default: '' },
});
const { t } = useI18n({ useScope: 'global' });
const done = ref(false);
async function copy() {
    try {
        await navigator.clipboard.writeText(props.value);
        done.value = true;
        setTimeout(() => { done.value = false; }, 4000);
    } catch {
        done.value = false;
    }
}
</script>

<template>
    <div class="wz-copy">
        <span class="wz-copy-label">{{ label }}</span>
        <span v-if="hint" class="frame-row-s">{{ hint }}</span>
        <div class="wz-copy-row">
            <code>{{ value }}</code>
            <button type="button" class="btn btn--secondary" @click="copy">
                <Icon :name="done ? 'check' : 'copy'" size="sm" />{{ done ? t('c_boxspace.copied') : (copyLabel || t('c_boxspace.copy')) }}
            </button>
        </div>
        <span class="visually-hidden" aria-live="polite">{{ done ? t('c_boxspace.copied_label', { name: label }) : '' }}</span>
    </div>
</template>
