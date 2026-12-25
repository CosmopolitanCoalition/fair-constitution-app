<script setup>
/**
 * Wizard/KeyFileInput (W-1117): a key that is a file, for a provider where the owner registers an app of
 * their own. The person chooses the file, or pastes its text. The text goes to the server when the person
 * saves, and it is never shown: the page says only that a file is chosen.
 */
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { readKeyFile } from '@/lib/keyFile.js';
import '../../../css/cga/secret-field.css';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    label: { type: String, required: true },
    hint: { type: String, default: null },
    error: { type: String, default: null },
    /** A file is stored already. */
    kept: { type: Boolean, default: false },
    required: { type: Boolean, default: false },
});
const { t } = useI18n({ useScope: 'global' });
const fid = `keyfile-${useId()}`;
const fileName = ref(''), refused = ref(''), picker = ref(null);
const problem = computed(() => (refused.value ? t(refused.value === 'big' ? 'c_boxspace.keyfile_big' : 'c_boxspace.keyfile_wrong') : props.error));
const state = computed(() => {
    if (fileName.value) return t('c_boxspace.keyfile_chosen', { name: fileName.value });
    if (model.value) return t('c_boxspace.keyfile_pasted');
    return t(props.kept ? 'c_boxspace.keyfile_kept' : 'c_boxspace.keyfile_none');
});
const describedBy = computed(() => [`${fid}-state`, props.hint ? `${fid}-hint` : '', problem.value ? `${fid}-error` : ''].filter(Boolean).join(' '));

async function choose(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    const got = await readKeyFile(file);
    refused.value = got.refused;
    fileName.value = got.refused ? '' : file.name;
    model.value = got.text;
}
function paste(e) { refused.value = ''; fileName.value = ''; model.value = e.target.value; }
// The guide empties the value after it is saved.
watch(model, (v) => { if (!v) { fileName.value = ''; if (picker.value) picker.value.value = ''; } });
</script>

<template>
    <div class="field" :class="{ 'field--invalid': !!problem }">
        <label class="field-label" :for="fid">{{ label }}<span v-if="required" aria-hidden="true"> *</span></label>
        <input :id="fid" ref="picker" class="field-input" type="file" accept=".pem,.key,.txt,.json" :aria-describedby="describedBy" :aria-invalid="problem ? 'true' : undefined" @change="choose">
        <p :id="`${fid}-state`" class="field-hint" role="status"><Icon :name="model || kept ? 'check' : 'info'" size="sm" /> {{ state }}</p>
        <details class="cg-other">
            <summary>{{ t('c_boxspace.keyfile_paste') }}</summary>
            <label class="field-label" :for="`${fid}-text`">{{ t('c_boxspace.keyfile_paste_label') }}</label>
            <textarea :id="`${fid}-text`" class="field-input settings-secret is-hidden" rows="4" maxlength="8000" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" :value="fileName ? '' : model" @input="paste"></textarea>
        </details>
        <Btn v-if="model" variant="ghost" size="sm" @click="model = ''">{{ t('c_boxspace.keyfile_clear') }}</Btn>
        <span v-if="hint" :id="`${fid}-hint`" class="field-hint">{{ hint }}</span>
        <span v-if="problem" :id="`${fid}-error`" class="field-error" role="alert"><Icon name="alert-triangle" size="sm" /> {{ problem }}</span>
    </div>
</template>
