<script setup>
/**
 * The routines page. A routine is a named list of steps the person owns. It starts by voice
 * ("run my morning routine", or the words the person picks), at a time of day, or with the button here.
 * The steps come from a fixed list: say a line, read what is next today, read the tasks due,
 * say how much mail is unread, add a task, or start a scene in the person's own Home Assistant.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ routines: Array, kinds: Array, max_steps: Number, home_assistant: Boolean, timezone: String });
const { t } = useI18n();
const list = ref(props.routines);
const busy = ref(false), error = ref(''), notice = ref('');
const said = ref({}); // routine id -> what the last run on this page said
const DAYS = [1, 2, 3, 4, 5, 6, 7];
const blank = () => ({ id: null, name: '', phrase: '', steps: [{ kind: 'say', text: '' }], run_at: '', days: [], enabled: true });
const form = ref(blank());
const reset = () => { form.value = blank(); };
const needsWords = kind => props.kinds.find(k => k.id === kind)?.needs_words;

async function call(path, method, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/routines${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        list.value = j.routines;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function save() {
    const f = form.value;
    const body = { name: f.name, phrase: f.phrase || null, run_at: f.run_at || null, days: f.days, enabled: f.enabled,
        steps: f.steps.map(s => (needsWords(s.kind) ? { kind: s.kind, text: s.text } : { kind: s.kind })) };
    const done = await (f.id ? call(`/${f.id}`, 'PATCH', body) : call('', 'POST', body));
    if (done) { notice.value = t('c_personal.vrt_saved'); form.value = blank(); }
}
const edit = r => {
    form.value = { id: r.id, name: r.name, phrase: r.phrase || '', steps: r.steps.map(s => ({ kind: s.kind, text: s.text || '' })), run_at: r.run_at || '', days: [...r.days], enabled: r.enabled };
    document.getElementById('vrt-form')?.scrollIntoView({ behavior: 'smooth' });
};
const remove = async r => { if (await call(`/${r.id}`, 'DELETE')) { notice.value = t('c_personal.vrt_removed'); if (form.value.id === r.id) form.value = blank(); } };
const runNow = async r => { const j = await call(`/${r.id}/run`, 'POST'); if (j) said.value = { ...said.value, [r.id]: j.said }; };
const addStep = () => { if (form.value.steps.length < props.max_steps) form.value.steps.push({ kind: 'say', text: '' }); };
const dropStep = i => form.value.steps.splice(i, 1);
const moveStep = (i, by) => {
    const s = form.value.steps, j = i + by;
    if (j < 0 || j >= s.length) return;
    [s[i], s[j]] = [s[j], s[i]];
};
const stepWords = s => (s.text ? t(`c_personal.vrt_step_${s.kind}_with`, { text: s.text }) : t(`c_personal.vrt_kind_${s.kind}`));
const whenWords = r => {
    if (!r.run_at) return t('c_personal.vrt_when_never');
    const days = r.days.length ? r.days.map(d => t(`c_personal.vrt_day_${d}`)).join(', ') : t('c_personal.vrt_every_day');
    return t('c_personal.vrt_when_at', { time: r.run_at, days });
};
</script>

<template>
    <PageScaffold :title="t('c_personal.vrt_title')">
        <template #intro>{{ t('c_personal.vrt_intro') }}</template>
        <p><Link href="/workspace/tasks">{{ t('c_personal.vrt_to_tasks') }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="vrt-mine">
            <h2 id="vrt-mine">{{ t('c_personal.vrt_mine') }}</h2>
            <p v-if="!list.length" class="muted">{{ t('c_personal.vrt_none') }}</p>
            <ul class="vrt-list">
                <li v-for="r in list" :key="r.id">
                    <h3>{{ r.name }} <span v-if="!r.enabled" class="settings-pill">{{ t('c_personal.vrt_off') }}</span></h3>
                    <p>{{ t('c_personal.vrt_say_name', { name: r.name }) }}<template v-if="r.phrase"> {{ t('c_personal.vrt_say_phrase', { phrase: r.phrase }) }}</template></p>
                    <p>{{ whenWords(r) }}</p>
                    <ol>
                        <li v-for="(s, i) in r.steps" :key="i">{{ stepWords(s) }}</li>
                    </ol>
                    <p v-if="said[r.id] || r.last_said" class="muted" role="status">{{ t('c_personal.vrt_last_said', { text: said[r.id] || r.last_said }) }}</p>
                    <div class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="runNow(r)">{{ t('c_personal.vrt_run') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="edit(r)">{{ t('c_personal.vrt_change') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="remove(r)">{{ t('c_personal.ws_remove') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>

        <section id="vrt-form" class="app-setting-card" aria-labelledby="vrt-edit">
            <h2 id="vrt-edit">{{ form.id ? t('c_personal.vrt_edit_title') : t('c_personal.vrt_new_title') }}</h2>
            <form @submit.prevent="save">
                <Field :label="t('c_personal.vrt_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.name" required maxlength="80" :placeholder="t('c_personal.vrt_name_example')"></template>
                </Field>
                <Field :label="t('c_personal.vrt_phrase')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.phrase" maxlength="80" :placeholder="t('c_personal.vrt_phrase_example')"></template>
                </Field>
                <p class="muted">{{ t('c_personal.vrt_phrase_hint') }}</p>

                <fieldset>
                    <legend>{{ t('c_personal.vrt_steps') }}</legend>
                    <p class="muted">{{ t('c_personal.vrt_steps_hint') }}</p>
                    <ol class="vrt-steps">
                        <li v-for="(s, i) in form.steps" :key="i">
                            <Field :label="t('c_personal.vrt_step_n', { n: i + 1 })">
                                <template #control="{ id }"><select :id="id" class="select" v-model="s.kind"><option v-for="k in kinds" :key="k.id" :value="k.id">{{ t(`c_personal.vrt_kind_${k.id}`) }}</option></select></template>
                            </Field>
                            <Field v-if="needsWords(s.kind)" :label="t(`c_personal.vrt_words_${s.kind}`)">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="s.text" required maxlength="300"></template>
                            </Field>
                            <p v-if="s.kind === 'scene' && !home_assistant" class="muted">{{ t('c_personal.vrt_scene_needs') }} <Link href="/connections/services">{{ t('c_personal.vrt_scene_connect') }}</Link></p>
                            <div class="cluster">
                                <Btn variant="secondary" :disabled="i === 0" @click="moveStep(i, -1)">{{ t('c_personal.vrt_up') }}</Btn>
                                <Btn variant="secondary" :disabled="i === form.steps.length - 1" @click="moveStep(i, 1)">{{ t('c_personal.vrt_down') }}</Btn>
                                <Btn variant="secondary" :disabled="form.steps.length === 1" @click="dropStep(i)">{{ t('c_personal.vrt_step_remove') }}</Btn>
                            </div>
                        </li>
                    </ol>
                    <Btn variant="secondary" :disabled="form.steps.length >= max_steps" @click="addStep">{{ t('c_personal.vrt_step_add') }}</Btn>
                </fieldset>

                <fieldset>
                    <legend>{{ t('c_personal.vrt_time_title') }}</legend>
                    <Field :label="t('c_personal.vrt_time')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.run_at" type="time"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.vrt_time_hint', { zone: timezone }) }}</p>
                    <div v-if="form.run_at" class="cluster">
                        <CheckboxField v-for="d in DAYS" :key="d" :model-value="form.days.includes(d)" @update:model-value="on => { form.days = on ? [...form.days, d] : form.days.filter(x => x !== d); }">{{ t(`c_personal.vrt_day_${d}`) }}</CheckboxField>
                    </div>
                    <p v-if="form.run_at" class="muted">{{ t('c_personal.vrt_days_hint') }}</p>
                </fieldset>

                <CheckboxField v-model="form.enabled">{{ t('c_personal.vrt_enabled') }}</CheckboxField>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.vrt_save') }}</Btn>
                    <Btn v-if="form.id" variant="secondary" :disabled="busy" @click="reset">{{ t('c_personal.vrt_cancel') }}</Btn>
                </div>
            </form>
        </section>
    </PageScaffold>
</template>

<style scoped>
.vrt-list, .vrt-steps { padding: 0; list-style: none; }
.vrt-list > li, .vrt-steps > li { margin-block: 1rem; padding-block-end: 1rem; border-block-end: 1px solid var(--gov-border); overflow-wrap: anywhere; }
.vrt-list > li:last-child, .vrt-steps > li:last-child { border-block-end: 0; }
</style>
