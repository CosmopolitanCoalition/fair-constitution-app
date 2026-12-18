<script setup>
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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
    <MePage page="workspace-questions">
        <template #intro>{{ t('c_personal.q_intro') }}</template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_personal.notes_show')">
                <Btn v-for="st in ['open', 'answered', 'deferred']" :key="st" size="sm" :variant="status === st ? 'primary' : 'secondary'" :pressed="status === st" @click="status = st"><Icon v-if="status === st" name="check" size="sm" />{{ t('c_personal.q_' + st) }}</Btn>
            </div>
        </template>

        <section class="frame-card" aria-labelledby="q-list">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="info" size="sm" /></span><h2 id="q-list">{{ t('c_personal.q_list') }}</h2></div>
            <EmptyState v-if="!items.length" icon="check" :title="t('c_me.q_none_' + status)" :body="status === 'open' ? t('c_me.q_none_open_body') : ''" />
            <ul v-else class="frame-list">
                <li v-for="q in items" :key="q.id" class="frame-row q-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ q.question }}</span>
                        <span v-if="q.status === 'answered'" class="frame-row-s">{{ q.answer }}</span>
                    </span>
                    <div v-if="q.status !== 'answered'" class="q-answer">
                        <div v-if="q.options?.length" class="me-seg">
                            <Btn v-for="o in q.options" :key="o" variant="secondary" size="sm" :disabled="busy" @click="answer(q, o)">{{ o }}</Btn>
                        </div>
                        <form class="q-own" @submit.prevent="answer(q, own[q.id])">
                            <Field :label="t('c_personal.q_own')">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="own[q.id]" maxlength="4000"></template>
                            </Field>
                            <Btn type="submit" variant="primary" size="sm" :disabled="busy || !(own[q.id] || '').trim()">{{ t('c_personal.q_send') }}</Btn>
                            <Btn v-if="q.status === 'open'" variant="ghost" size="sm" :disabled="busy" @click="defer(q)">{{ t('c_personal.q_defer') }}</Btn>
                        </form>
                    </div>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="q-add">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="q-add">{{ t('c_personal.q_add') }}</h2></div>
            <form class="me-form" @submit.prevent="ask">
                <Field :label="t('c_personal.q_question')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.question" required maxlength="400"></template>
                </Field>
                <Field :label="t('c_personal.q_options')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.options" rows="3"></textarea></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.q_save') }}</Btn></div>
            </form>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.q-row { flex-wrap: wrap; align-items: flex-start; }
.q-answer { flex-basis: 100%; display: grid; gap: var(--space-2); }
.q-own { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; }
.q-own .field { flex: 1 1 14rem; margin: 0; }
</style>
