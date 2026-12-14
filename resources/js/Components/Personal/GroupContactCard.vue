<script setup>
// Lane group-contacts (W-0682): the part of an open contact card that is about its list.
// A group contact shows its group, the edit form for a person who may change the list, and a
// button to copy it to the person's own list. An own contact can be offered to a group as a copy.
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { wapi } from '@/lib/workspaceApi';

const props = defineProps({
    row: { type: Object, required: true },
    sources: { type: Array, default: () => [] },
});
const emit = defineEmits(['changed', 'removed']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), said = ref('');
const form = ref({});
const target = ref('');

const isGroup = computed(() => props.row.source_type === 'household' || props.row.source_type === 'organization');
const isMine = computed(() => props.row.source_type === 'mine');
// The groups whose lists the person may add to.
const groups = computed(() => props.sources.filter(s => s.type !== 'mine' && s.can_edit));
const groupName = computed(() => props.row.source_name || t('c_personal.gct_unnamed'));

function reset() {
    const r = props.row;
    form.value = { name: r.name || '', phone: r.phone || '', email: r.email || '', organization: r.organization || '' };
    target.value = groups.value[0]?.key || '';
    error.value = ''; said.value = '';
}
watch(() => props.row.id, reset, { immediate: true });

async function act(fn) {
    busy.value = true; error.value = ''; said.value = '';
    try { await fn(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const save = () => act(async () => {
    const f = form.value;
    await wapi(`/group-contacts/${props.row.id}`, 'PATCH', { name: f.name, phone: f.phone || null, email: f.email || null, organization: f.organization || null });
    said.value = t('c_personal.gct_saved');
    emit('changed');
});
const remove = () => act(async () => {
    if (!window.confirm(t('c_personal.gct_remove_confirm', { name: props.row.name }))) return;
    await wapi(`/group-contacts/${props.row.id}`, 'DELETE');
    emit('removed');
});
const copy = () => act(async () => {
    await wapi(`/group-contacts/${props.row.id}/copy`, 'POST');
    said.value = t('c_personal.gct_copied');
    emit('changed');
});
const offer = () => act(async () => {
    const [type, group] = target.value.split(':');
    if (!type || !group) return;
    await wapi(`/group-contacts/${props.row.id}/offer`, 'POST', { type, group });
    said.value = t('c_personal.gct_offered');
    emit('changed');
});
</script>

<template>
    <div class="gct-card">
        <template v-if="isGroup">
            <p class="muted">{{ t(row.source_type === 'household' ? 'c_personal.gct_from_household' : 'c_personal.gct_from_organization', { name: groupName }) }}</p>
            <p v-if="row.copied_from_label" class="muted">{{ t('c_personal.gct_offered_by', { name: row.copied_from_label }) }}</p>
            <form v-if="row.can_edit" @submit.prevent="save">
                <Field :label="t('c_personal.crm_name')"><template #control="{ id }"><input :id="id" v-model="form.name" required maxlength="160" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_phone')"><template #control="{ id }"><input :id="id" v-model="form.phone" type="tel" maxlength="40" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_email')"><template #control="{ id }"><input :id="id" v-model="form.email" type="email" maxlength="255" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_org')"><template #control="{ id }"><input :id="id" v-model="form.organization" maxlength="160" class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.gct_save') }}</Btn>
                <Btn variant="secondary" type="button" :disabled="busy" @click="remove">{{ t('c_personal.gct_remove') }}</Btn>
            </form>
            <p v-else class="muted">{{ t('c_personal.gct_read_only') }}</p>
            <Btn variant="secondary" :disabled="busy" @click="copy">{{ t('c_personal.gct_copy') }}</Btn>
            <p class="muted">{{ t('c_personal.gct_copy_hint') }}</p>
        </template>
        <template v-else-if="isMine">
            <p v-if="row.copied_from_label" class="muted">{{ t('c_personal.gct_copied_from', { name: row.copied_from_label }) }}</p>
            <form v-if="groups.length" @submit.prevent="offer">
                <Field :label="t('c_personal.gct_offer_to')"><template #control="{ id }">
                    <select :id="id" v-model="target" class="select">
                        <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.name || t('c_personal.gct_unnamed') }}</option>
                    </select>
                </template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy || !target">{{ t('c_personal.gct_offer') }}</Btn>
                <p class="muted">{{ t('c_personal.gct_offer_hint') }}</p>
            </form>
        </template>
        <p v-if="said" role="status">{{ said }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>
