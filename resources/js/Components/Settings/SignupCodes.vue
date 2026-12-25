<script setup>
/**
 * Settings/SignupCodes (W-1120): the public sign-up codes of one owner, one form for each service whose
 * programme pays with a code. The page Sign-up credits shows it for the box, and the accounts of an
 * organization show it for the organization. An empty code takes the saved one away.
 */
import { reactive, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    /** SignupCredits::codes: service, name, code, on, where, receiver, new_user, terms. */
    codes: { type: Array, required: true },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['save']);
const { t } = useI18n();
const form = reactive({});
watch(() => props.codes, (list) => { for (const c of list) form[c.service] = { code: c.code, on: c.code === '' || c.on }; }, { immediate: true });
const save = (c) => emit('save', { service: c.service, code: form[c.service].code.trim(), on: form[c.service].on });
const remove = (c) => emit('save', { service: c.service, code: '', on: false });
</script>

<template>
    <p v-if="!codes.length">{{ t('c_personal.suc_no_programme') }}</p>
    <form v-for="c in codes" :key="c.service" class="suc-code" @submit.prevent="save(c)">
        <h3>{{ c.name }}</h3>
        <p v-if="c.receiver">{{ t('c_personal.suc_pays', { gift: c.receiver }) }}</p>
        <Field :label="t('c_personal.suc_code_of', { name: c.name })" :hint="[c.where, t('c_personal.suc_code_hint')].filter(Boolean).join(' ')">
            <template #control="{ id, describedBy }"><input :id="id" v-model="form[c.service].code" class="field-input" type="text" maxlength="300" autocomplete="off" autocapitalize="off" spellcheck="false" :aria-describedby="describedBy"></template>
        </Field>
        <CheckboxField v-model="form[c.service].on">{{ t('c_personal.suc_code_on') }}</CheckboxField>
        <div class="suc-acts">
            <Btn type="submit" variant="primary" :disabled="busy || (!form[c.service].code.trim() && !c.code)">{{ t('c_personal.suc_save') }}</Btn>
            <Btn v-if="c.code" variant="secondary" :disabled="busy" :aria-label="t('c_personal.suc_remove_of', { name: c.name })" @click="remove(c)">{{ t('c_personal.suc_remove') }}</Btn>
            <a class="suc-link" :href="c.terms" target="_blank" rel="noopener noreferrer">{{ t('c_personal.suc_terms', { name: c.name }) }}<span class="visually-hidden">{{ t('c_connectguide.new_tab') }}</span></a>
        </div>
    </form>
</template>

<style scoped>
.suc-code { display: grid; gap: var(--space-3); max-inline-size: 34rem; min-inline-size: 0; }
.suc-code + .suc-code { margin-block-start: var(--space-4); padding-block-start: var(--space-4); border-block-start: 1px solid var(--gov-border); }
.suc-code h3, .suc-code p { margin: 0; }
.suc-acts { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-4); align-items: center; }
.suc-link { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); }
</style>
