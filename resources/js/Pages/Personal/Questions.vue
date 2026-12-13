<script setup>
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const { t } = useI18n();
const busy = ref(false), error = ref('');
const items = ref([]);
const status = ref('open');
const own = ref({});
const form = ref({ question: '', options: '' });

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const load = async () => { items.value = (await wapi(`/questions?status=${status.value}`)).data; };
onMounted(() => run(load));
watch(status, () => run(load));

const ask = () => run(async () => {
    const options = form.value.options.split('\n').map(s => s.trim()).filter(Boolean).slice(0, 6);
    await wapi('/questions', 'POST', { question: form.value.question, options });
    form.value = { question: '', options: '' };
    await load();
});
const answer = (q, text) => run(async () => { await wapi(`/questions/${q.id}/answer`, 'POST', { answer: text }); await load(); });
const defer = q => run(async () => { await wapi(`/questions/${q.id}/answer`, 'POST', { defer: true }); await load(); });
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.q_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="q-add">
            <h2 id="q-add">{{ t('c_personal.q_add') }}</h2>
            <form @submit.prevent="ask">
                <Field :label="t('c_personal.q_question')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.question" required maxlength="400"></template>
                </Field>
                <Field :label="t('c_personal.q_options')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.options" rows="3"></textarea></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.q_save') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="q-list">
            <h2 id="q-list">{{ t('c_personal.q_list') }}</h2>
            <Field :label="t('c_personal.notes_show')">
                <template #control="{ id }"><select :id="id" class="select" v-model="status">
                        <option value="open">{{ t('c_personal.q_open') }}</option>
                        <option value="answered">{{ t('c_personal.q_answered') }}</option>
                        <option value="deferred">{{ t('c_personal.q_deferred') }}</option>
                    </select></template>
            </Field>
            <p v-if="!items.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul class="ws-list">
                <li v-for="q in items" :key="q.id">
                    <strong>{{ q.question }}</strong>
                    <p v-if="q.status === 'answered'" class="muted">{{ q.answer }}</p>
                    <template v-if="q.status !== 'answered'">
                        <div class="app-setting-actions">
                            <Btn v-for="o in q.options" :key="o" variant="secondary" :disabled="busy" @click="answer(q, o)">{{ o }}</Btn>
                        </div>
                        <form @submit.prevent="answer(q, own[q.id])">
                            <Field :label="t('c_personal.q_own')">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="own[q.id]" maxlength="4000"></template>
                            </Field>
                            <Btn type="submit" variant="secondary" :disabled="busy || !(own[q.id] || '').trim()">{{ t('c_personal.q_send') }}</Btn>
                            <Btn v-if="q.status === 'open'" variant="secondary" :disabled="busy" @click="defer(q)">{{ t('c_personal.q_defer') }}</Btn>
                        </form>
                    </template>
                </li>
            </ul>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.ws-list li { margin-block: 1rem; }
</style>
