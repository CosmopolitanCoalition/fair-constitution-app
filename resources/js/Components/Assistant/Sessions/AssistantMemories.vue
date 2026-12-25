<script setup>
/** W-1113: the memories of one assistant. A manager keeps, pins and deletes. Another person who writes here proposes. */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { wapi } from '@/lib/workspaceApi';

const props = defineProps({ assistant: { type: Object, required: true } });
const { t } = useI18n();
const rows = ref([]), text = ref(''), busy = ref(false), loaded = ref(false), error = ref(''), notice = ref('');
const base = `/assistants/${props.assistant.id}/memories`;
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const load = async () => { rows.value = (await wapi(base)).data; loaded.value = true; };
onMounted(() => run(load));
const add = () => run(async () => {
    const m = (await wapi(base, 'POST', { text: text.value.trim() })).data;
    text.value = '';
    await load();
    if (m.status !== 'kept') notice.value = t('c_assistants.memory_noted');
});
const change = (m, body) => run(async () => { rows.value = (await wapi(`${base}/${m.id}`, 'PATCH', body)).data; });
const drop = (m) => run(async () => { await wapi(`${base}/${m.id}`, 'DELETE'); await load(); });
</script>

<template>
    <div>
        <p class="muted">{{ t('c_assistants.memories_intro') }}</p>
        <p v-if="loaded && !rows.length" class="muted">{{ t('c_assistants.memories_none') }}</p>
        <ul v-if="rows.length" class="frame-list">
            <li v-for="m in rows" :key="m.id" class="frame-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ m.readable === false ? t('c_assistants.memory_unreadable') : m.text }}</span>
                    <span v-if="m.status !== 'kept'" class="frame-chip">{{ t('c_assistants.memory_waits') }}</span>
                </span>
                <template v-if="assistant.can_manage">
                    <Btn v-if="m.status !== 'kept'" variant="secondary" size="sm" :disabled="busy" @click="change(m, { keep: true })">{{ t('c_assistants.memory_yes') }}</Btn>
                    <Btn v-else variant="ghost" size="sm" :pressed="!!m.pinned" :disabled="busy" @click="change(m, { pinned: !m.pinned })"><Icon name="flag" size="sm" /><span class="visually-hidden">{{ t(m.pinned ? 'c_assistants.memory_unpin' : 'c_assistants.memory_pin') }}</span></Btn>
                    <Btn variant="ghost" size="sm" :disabled="busy" @click="drop(m)"><Icon name="x" size="sm" /><span class="visually-hidden">{{ t('c_assistants.memory_delete') }}: {{ m.text }}</span></Btn>
                </template>
            </li>
        </ul>
        <form v-if="assistant.can_talk || assistant.can_manage" class="me-form" @submit.prevent="add">
            <Field :label="t('c_assistants.memory_add')"><template #control="{ id }"><input :id="id" v-model="text" required maxlength="500" class="field-input" autocomplete="off"></template></Field>
            <div><Btn variant="secondary" size="sm" type="submit" :disabled="busy || !text.trim()">{{ t('c_assistants.memory_add_do') }}</Btn></div>
        </form>
        <p v-if="notice" class="muted" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>
