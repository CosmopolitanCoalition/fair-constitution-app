<script setup>
/**
 * W-0605: choose which note folder, contact book or media library a list shows, and change the
 * list of them (add, rename, delete an empty one). v-model is "all", "default" or the id of one.
 * The list of groupings goes to the page through v-model:groupings, for the move control.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { addGrouping, deleteGrouping, isOneGrouping, listGroupings, lockKindOf, renameGrouping } from '@/lib/groupings';
import { lockedCall } from '@/lib/lockedArea';

const props = defineProps({
    kind: { type: String, required: true },
    modelValue: { type: String, default: 'all' },
    groupings: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue', 'update:groupings', 'locked']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), editing = ref(false);
const newName = ref(''), rename = ref('');
const chosen = computed(() => props.groupings.find(g => g.id === props.modelValue) || null);

async function act(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function read() {
    const list = await listGroupings(props.kind);
    emit('update:groupings', list);
    // The chosen one can be gone (deleted on another screen). The list then shows all.
    if (isOneGrouping(props.modelValue) && !list.some(g => g.id === props.modelValue)) emit('update:modelValue', 'all');
}
onMounted(() => act(read));
const choose = value => { emit('update:modelValue', value); rename.value = ''; };
const add = () => act(async () => {
    const made = await addGrouping(props.kind, newName.value);
    newName.value = '';
    await read();
    emit('update:modelValue', made.id);
});
const saveName = () => act(async () => {
    await renameGrouping(props.kind, chosen.value.id, rename.value);
    rename.value = '';
    await read();
});
// W-0607: lock the chosen folder or library. While the locked area is closed it then leaves this
// list, so the list goes back to "all". The page hears "locked" and reads its items again.
const lockKind = computed(() => lockKindOf(props.kind));
const media = computed(() => props.kind === 'media_library');
const lock = () => act(async () => {
    await lockedCall('/items', 'POST', { kind: lockKind.value, id: chosen.value.id });
    emit('update:modelValue', media.value ? 'default' : 'all');
    await read();
    emit('locked');
});
const remove = () => act(async () => {
    await deleteGrouping(props.kind, chosen.value.id);
    emit('update:modelValue', 'all');
    await read();
});
</script>

<template>
    <div class="fld-bar">
        <div class="app-setting-actions">
            <Field :label="t(`c_personal.fld_${kind}_label`)">
                <template #control="{ id }">
                    <select :id="id" class="select" :value="modelValue" @change="choose($event.target.value)">
                        <option value="all">{{ t('c_personal.fld_all') }}</option>
                        <option value="default">{{ t(`c_personal.fld_${kind}_default`) }}</option>
                        <option v-for="g in groupings" :key="g.id" :value="g.id">{{ g.name }}</option>
                    </select>
                </template>
            </Field>
            <Btn variant="secondary" :pressed="editing" @click="editing = !editing">{{ t('c_personal.fld_manage') }}</Btn>
        </div>
        <div v-if="editing" class="fld-edit">
            <form class="app-setting-actions" @submit.prevent="add">
                <Field :label="t(`c_personal.fld_${kind}_new`)">
                    <template #control="{ id }"><input :id="id" v-model="newName" class="field-input" required maxlength="80"></template>
                </Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.fld_add') }}</Btn>
            </form>
            <form v-if="chosen" class="app-setting-actions" @submit.prevent="saveName">
                <Field :label="t('c_personal.fld_new_name', { name: chosen.name })">
                    <template #control="{ id }"><input :id="id" v-model="rename" class="field-input" required maxlength="80"></template>
                </Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.fld_rename') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="remove">{{ t('c_personal.fld_delete', { name: chosen.name }) }}</Btn>
                <Btn v-if="lockKind" variant="secondary" :disabled="busy" @click="lock">{{ media ? t('c_personal.pvm_hide_library', { name: chosen.name }) : t('c_personal.fld_lock', { name: chosen.name }) }}</Btn>
            </form>
            <p v-if="chosen && lockKind" class="muted">{{ media ? t('c_personal.pvm_hide_hint') : t('c_personal.fld_lock_hint') }} <a href="/settings/locked-area">{{ t('c_personal.lck_title') }}</a></p>
            <p v-if="chosen" class="muted">{{ t('c_personal.fld_delete_hint') }}</p>
            <p v-else class="muted">{{ t('c_personal.fld_pick_hint') }}</p>
        </div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>

<style scoped>
.fld-bar { margin-block: 0.5rem; }
.fld-edit { margin-block: 0.5rem; }
</style>
