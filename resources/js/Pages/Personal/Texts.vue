<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const threads = ref([]);
const open = ref(null);
const q = ref('');
const reply = ref('');
const fresh = ref({ to: '', body: '' });
async function load() {
    try { threads.value = (await wapi('/svc/texts')).data; error.value = ''; } catch (e) { error.value = e.message; }
}
onMounted(load);
const shown = computed(() => threads.value.filter(th => !q.value.trim() || th.with.includes(q.value.trim()) || th.messages.some(m => m.body.toLowerCase().includes(q.value.trim().toLowerCase()))));
const current = computed(() => threads.value.find(th => th.with === open.value));
async function send(to, body, clear) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await wapi('/svc/texts', 'POST', { to, body }); notice.value = t('c_personal.tx_sent'); clear(); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') q.value = value;
    else if (verb === 'open' && shown.value[Number(value) - 1]) open.value = shown.value[Number(value) - 1].with;
});
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.tx_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <section class="app-setting-card" aria-labelledby="tx-th">
            <h2 id="tx-th">{{ t('c_personal.tx_threads') }}</h2>
            <Field :label="t('c_personal.notes_search')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="q" type="search" maxlength="60"></template>
            </Field>
            <p v-if="!shown.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul class="ws-list">
                <li v-for="th in shown" :key="th.with"><Btn variant="secondary" @click="open = th.with">{{ th.with }}</Btn> <span class="muted">{{ th.messages[th.messages.length - 1]?.body.slice(0, 60) }}</span></li>
            </ul>
        </section>
        <section v-if="current" class="app-setting-card" aria-labelledby="tx-open">
            <h2 id="tx-open">{{ current.with }}</h2>
            <p v-for="(m, i) in current.messages" :key="i" :class="m.direction === 'out' ? 'out' : ''"><span class="muted">{{ m.direction === 'out' ? t('c_personal.jarvis_you') : current.with }}:</span> {{ m.body }}</p>
            <form @submit.prevent="send(current.with, reply, () => (reply = ''))">
                <Field :label="t('c_personal.tx_reply')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="reply" required maxlength="1600"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.jarvis_send') }}</Btn>
            </form>
        </section>
        <section class="app-setting-card" aria-labelledby="tx-new">
            <h2 id="tx-new">{{ t('c_personal.tx_new') }}</h2>
            <form @submit.prevent="send(fresh.to, fresh.body, () => (fresh = { to: '', body: '' }))">
                <Field :label="t('c_personal.tx_to')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="fresh.to" required pattern="\+[1-9][0-9]{6,14}" placeholder="+15555550100"></template>
                </Field>
                <Field :label="t('c_personal.notes_body')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="fresh.body" required maxlength="1600"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.jarvis_send') }}</Btn>
            </form>
        </section>
        <p v-if="notice" role="status">{{ notice }}</p>
    </PageScaffold>
</template>

<style scoped>p.out { text-align: end; }</style>
