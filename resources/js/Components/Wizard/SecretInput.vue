<script setup>
/**
 * Wizard/SecretInput (lane R5) — one labelled field for a key or a client secret, in the shape of
 * Ui/Field (label, field, hint, error). It is a plain text field, never type=password, so no
 * browser offers a saved sign-in password for it. What is typed is hidden by a font mark until
 * the person presses Show. Nothing typed is kept by the page.
 */
import { computed, ref, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    label: { type: String, required: true },
    hint: { type: String, default: null },
    error: { type: String, default: null },
    placeholder: { type: String, default: '' },
    name: { type: String, default: '' },
});
const { t } = useI18n({ useScope: 'global' });
const shown = ref(false);
const fid = `secret-${useId()}`;
const describedBy = computed(() => [props.hint ? `${fid}-hint` : '', props.error ? `${fid}-error` : ''].filter(Boolean).join(' ') || undefined);
</script>

<template>
    <div class="field" :class="{ 'field--invalid': !!error }">
        <label class="field-label" :for="fid">{{ label }}</label>
        <div class="wz-secret">
            <input :id="fid" v-model="model" :aria-describedby="describedBy" :aria-invalid="error ? 'true' : undefined" type="text"
                   class="field-input settings-secret" :class="{ 'is-hidden': !shown }"
                   maxlength="8000" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"
                   :name="name || undefined" :placeholder="placeholder">
            <button type="button" class="btn btn--ghost" :aria-pressed="shown" :aria-controls="fid" @click="shown = !shown">
                <Icon name="lock" size="sm" />{{ shown ? t('c_boxspace.hide') : t('c_boxspace.show') }}
            </button>
        </div>
        <span v-if="hint" :id="`${fid}-hint`" class="field-hint">{{ hint }}</span>
        <span v-if="error" :id="`${fid}-error`" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</span>
    </div>
</template>
