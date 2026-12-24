<script setup>
/** The settings of one work list (W-1109): its name, the letters of its numbers, its statuses and its sections. */
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { wapi } from '@/lib/workspaceApi';
import { keyFor, statusName } from '@/lib/workList.js';

const props = defineProps({ list: { type: Object, required: true } });
const emit = defineEmits(['saved']);
const { t } = useI18n();
const busy = ref(false), error = ref('');
const copy = l => ({ name: l.name, number_prefix: l.number_prefix || '', statuses: l.statuses.map(s => ({ ...s, shown: statusName(t, s.key, l.statuses) })), sections: l.sections.map(s => ({ ...s })) });
const d = ref(copy(props.list));
watch(() => props.list, l => { d.value = copy(l); });

async function save() {
    busy.value = true; error.value = '';
    try {
        const taken = d.value.statuses.map(s => s.key).filter(Boolean);
        const ids = d.value.sections.map(s => s.id).filter(Boolean);
        const statuses = d.value.statuses.filter(s => s.shown.trim()).map(s => {
            const key = s.key || keyFor(s.shown, taken);
            if (!s.key) taken.push(key);
            // A name the person did not touch stays the common word, so it is read in every language.
            const own = s.key && s.shown === statusName(t, s.key, props.list.statuses) ? s.name : s.shown.trim();
            return { key, is: s.is, ...(own ? { name: own } : {}) };
        });
        const sections = d.value.sections.filter(s => s.name.trim()).map(s => {
            const id = s.id || keyFor(s.name, ids);
            if (!s.id) ids.push(id);
            return { id, name: s.name.trim() };
        });
        await wapi(`/projects/${props.list.id}`, 'PATCH', { name: d.value.name, number_prefix: d.value.number_prefix.trim() || null, statuses, sections });
        emit('saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <form class="me-form" @submit.prevent="save">
        <div class="me-form-pair">
            <Field :label="t('c_worklist.name')">
                <template #control="{ id }"><input :id="id" v-model="d.name" class="field-input" required maxlength="120"></template>
            </Field>
            <Field :label="t('c_worklist.prefix')" :hint="t('c_worklist.prefix_hint')">
                <template #control="{ id, describedBy }"><input :id="id" v-model="d.number_prefix" class="field-input" maxlength="16" :aria-describedby="describedBy"></template>
            </Field>
        </div>
        <fieldset class="wl-set">
            <legend>{{ t('c_worklist.statuses') }}</legend>
            <p class="field-hint">{{ t('c_worklist.statuses_hint') }}</p>
            <div v-for="(s, i) in d.statuses" :key="s.key || `new-${i}`" class="wl-set-row">
                <Field :label="t('c_worklist.status_name')"><template #control="{ id }"><input :id="id" v-model="s.shown" class="field-input" maxlength="60"></template></Field>
                <Field :label="t('c_worklist.means')"><template #control="{ id }"><select :id="id" v-model="s.is" class="select"><option v-for="m in ['open', 'done', 'cancelled']" :key="m" :value="m">{{ t(`c_worklist.means_${m}`) }}</option></select></template></Field>
                <Btn variant="ghost" size="sm" :aria-label="t('c_worklist.take_away', { name: s.shown })" @click="d.statuses.splice(i, 1)">{{ t('c_personal.ws_remove') }}</Btn>
            </div>
            <Btn variant="secondary" size="sm" :disabled="d.statuses.length >= 20" @click="d.statuses.push({ key: '', is: 'open', name: null, shown: '' })">{{ t('c_worklist.status_add') }}</Btn>
        </fieldset>
        <fieldset class="wl-set">
            <legend>{{ t('c_worklist.sections') }}</legend>
            <div v-for="(s, i) in d.sections" :key="s.id || `new-${i}`" class="wl-set-row">
                <Field :label="s.id ? `${t('c_worklist.section_name')} ${s.id}` : t('c_worklist.section_name')"><template #control="{ id }"><input :id="id" v-model="s.name" class="field-input" maxlength="200"></template></Field>
                <Btn variant="ghost" size="sm" :aria-label="t('c_worklist.take_away', { name: s.name })" @click="d.sections.splice(i, 1)">{{ t('c_personal.ws_remove') }}</Btn>
            </div>
            <Btn variant="secondary" size="sm" :disabled="d.sections.length >= 300" @click="d.sections.push({ id: '', name: '' })">{{ t('c_worklist.section_add') }}</Btn>
        </fieldset>
        <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_worklist.settings_save') }}</Btn></div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </form>
</template>

<style scoped>
.wl-set { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); display: grid; gap: var(--space-3); min-inline-size: 0; margin: 0; }
.wl-set legend { font-weight: 600; padding-inline: var(--space-1); }
.wl-set-row { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-2); }
.wl-set-row > .field { flex: 1 1 12rem; min-inline-size: 0; }
.wl-set > .btn { justify-self: start; }
</style>
