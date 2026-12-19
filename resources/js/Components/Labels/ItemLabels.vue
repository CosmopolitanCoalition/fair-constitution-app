<script setup>
/**
 * Labels/ItemLabels: the labels on one item of a list, with a way to add one and to take one off (W-0604).
 *
 * The item is a note, a contact, a task, a mail message or a media file. The key is the id of the
 * item, or the path of a media file. All rows of a list ask the server together in one call.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { itemSlot, labelState, loadLabels, putLabel, takeLabel, wantLabels } from '@/lib/labels';

const props = defineProps({
    kind: { type: String, required: true },
    itemKey: { type: String, required: true },
});
const emit = defineEmits(['changed']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), pick = ref('');

const ask = () => { loadLabels().catch(() => {}); wantLabels(props.kind, props.itemKey); };
onMounted(ask);
watch(() => [props.kind, props.itemKey], ask);

const ids = computed(() => labelState.byItem[itemSlot(props.kind, props.itemKey)] || []);
const on = computed(() => ids.value.map(id => labelState.list.find(l => l.id === id)).filter(Boolean));
const free = computed(() => labelState.list.filter(l => l.status === 'active' && !ids.value.includes(l.id)));

async function act(work) {
    busy.value = true; error.value = '';
    try { await work(); emit('changed'); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const add = () => { const id = pick.value; pick.value = ''; if (id) act(() => putLabel(id, props.kind, props.itemKey)); };
const take = l => act(() => takeLabel(l.id, props.kind, props.itemKey));
</script>

<template>
    <span v-if="labelState.list.length" class="lbl-item">
        <span v-for="l in on" :key="l.id" class="settings-pill lbl-chip" :style="l.color ? { borderColor: l.color } : null">
            <a :href="`/labels/projects/${l.id}`">{{ l.name }}</a>
            <button type="button" class="lbl-x" :disabled="busy" :aria-label="t('c_personal.lbl_take_off', { name: l.name })" @click="take(l)">×</button>
        </span>
        <select v-if="free.length" v-model="pick" class="select lbl-add" :disabled="busy" :aria-label="t('c_personal.lbl_add_to_item')" @change="add">
            <option value="">{{ t('c_personal.lbl_add_to_item') }}</option>
            <option v-for="l in free" :key="l.id" :value="l.id">{{ t(`c_personal.lbl_kind_${l.kind}`) }}: {{ l.name }}</option>
        </select>
        <span v-if="error" role="alert" class="field-error">{{ error }}</span>
    </span>
</template>

<style scoped>
.lbl-item { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; margin-inline-start: 0.4rem; }
.lbl-chip::before { content: none; }
.lbl-x { border: 0; background: none; color: inherit; cursor: pointer; font-size: 1rem; line-height: 1; }
/* Lane F29-W3: small under a mouse only; a finger and a remote get the target size of cga/civic-devices.css. */
[data-screen="monitor"] .lbl-x { min-inline-size: 1.5rem; min-block-size: 1.5rem; }
.lbl-add { width: auto; max-width: 14rem; }
</style>
