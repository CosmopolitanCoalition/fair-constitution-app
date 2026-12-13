<script setup>
/**
 * The page of a person's labels, tags and projects (W-0604). All three are one thing: a label
 * with a kind. A project also holds a description and two dates. A label belongs to the person,
 * or to an organization the person is the agent of.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { LABEL_KINDS, changeLabel, labelState, loadLabels, makeLabel, removeLabel } from '@/lib/labels';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ kind: 'label', name: '', color: '', description: '', starts_on: '', ends_on: '', owner: '' });
const form = ref(blank());
const edit = ref(null); // the label that is being changed, as a copy

async function run(action, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(() => run(() => loadLabels(true)));

// The organizations the person can make a label for. The person is always a choice.
const orgOwners = computed(() => labelState.owners.filter(o => o.type === 'organization'));
const groups = computed(() => LABEL_KINDS.map(kind => ({ kind, rows: labelState.list.filter(l => l.kind === kind) })));

const body = f => ({
    name: f.name, color: f.color || null,
    description: f.description || null, starts_on: f.starts_on || null, ends_on: f.ends_on || null,
});
const add = () => run(async () => {
    const f = form.value;
    await makeLabel({ ...body(f), kind: f.kind, owner_type: f.owner ? 'organization' : 'user', owner_id: f.owner || null });
    form.value = { ...blank(), kind: f.kind, owner: f.owner };
}, t('c_personal.lbl_saved'));
const open = l => { edit.value = { id: l.id, kind: l.kind, name: l.name, color: l.color || '', description: l.description || '', starts_on: l.starts_on || '', ends_on: l.ends_on || '' }; };
const save = () => run(async () => { await changeLabel(edit.value.id, body(edit.value)); edit.value = null; }, t('c_personal.lbl_saved'));
const setStatus = (l, status) => run(() => changeLabel(l.id, { status }), t('c_personal.lbl_saved'));
const remove = l => { if (window.confirm(t('c_personal.lbl_remove_ask', { name: l.name }))) run(() => removeLabel(l.id), t('c_personal.lbl_removed')); };
</script>

<template>
    <PageScaffold :title="t('c_personal.lbl_title')">
        <template #intro>{{ t('c_personal.lbl_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="lbl-add">
            <h2 id="lbl-add">{{ t('c_personal.lbl_add') }}</h2>
            <form @submit.prevent="add">
                <Field :label="t('c_personal.lbl_kind')">
                    <template #control="{ id }"><select :id="id" v-model="form.kind" class="select"><option v-for="k in LABEL_KINDS" :key="k" :value="k">{{ t(`c_personal.lbl_kind_${k}`) }}</option></select></template>
                </Field>
                <Field :label="t('c_personal.lbl_name')">
                    <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" required maxlength="80"></template>
                </Field>
                <Field v-if="orgOwners.length" :label="t('c_personal.lbl_owner')" :hint="t('c_personal.lbl_owner_hint')">
                    <template #control="{ id }"><select :id="id" v-model="form.owner" class="select">
                        <option value="">{{ t('c_personal.lbl_owner_me') }}</option>
                        <option v-for="o in orgOwners" :key="o.id" :value="o.id">{{ o.label }}</option>
                    </select></template>
                </Field>
                <Field :label="t('c_personal.lbl_color')">
                    <template #control="{ id }"><input :id="id" v-model="form.color" type="color" class="lbl-color"></template>
                </Field>
                <template v-if="form.kind === 'project'">
                    <Field :label="t('c_personal.lbl_description')">
                        <template #control="{ id }"><textarea :id="id" v-model="form.description" class="field-input" rows="3" maxlength="4000"></textarea></template>
                    </Field>
                    <Field :label="t('c_personal.lbl_starts')">
                        <template #control="{ id }"><input :id="id" v-model="form.starts_on" type="date" class="field-input"></template>
                    </Field>
                    <Field :label="t('c_personal.lbl_ends')">
                        <template #control="{ id }"><input :id="id" v-model="form.ends_on" type="date" class="field-input"></template>
                    </Field>
                </template>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.lbl_save') }}</Btn>
            </form>
        </section>

        <section v-for="g in groups" :key="g.kind" class="app-setting-card" :aria-labelledby="`lbl-list-${g.kind}`">
            <h2 :id="`lbl-list-${g.kind}`">{{ t(`c_personal.lbl_kind_${g.kind}_many`) }}</h2>
            <p v-if="!g.rows.length" class="muted">{{ t('c_personal.lbl_none') }}</p>
            <ul class="ws-list">
                <li v-for="l in g.rows" :key="l.id">
                    <span v-if="l.color" class="lbl-dot" :style="{ background: l.color }" aria-hidden="true"></span>
                    <a :href="`/labels/projects/${l.id}`"><strong>{{ l.name }}</strong></a>
                    <span v-if="l.owner_label" class="muted"> · {{ l.owner_label }}</span>
                    <span v-if="l.status === 'archived'" class="settings-pill">{{ t('c_personal.lbl_put_away') }}</span>
                    <p v-if="l.description" class="muted">{{ l.description }}</p>
                    <div v-if="l.can_edit" class="app-setting-actions">
                        <Btn variant="secondary" :disabled="busy" @click="open(l)">{{ t('c_personal.lbl_change') }}</Btn>
                        <Btn v-if="l.status === 'active'" variant="secondary" :disabled="busy" @click="setStatus(l, 'archived')">{{ t('c_personal.lbl_archive') }}</Btn>
                        <Btn v-else variant="secondary" :disabled="busy" @click="setStatus(l, 'active')">{{ t('c_personal.lbl_restore') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="remove(l)">{{ t('c_personal.ws_remove') }}</Btn>
                    </div>
                    <form v-if="edit && edit.id === l.id" @submit.prevent="save">
                        <Field :label="t('c_personal.lbl_name')">
                            <template #control="{ id }"><input :id="id" v-model="edit.name" class="field-input" required maxlength="80"></template>
                        </Field>
                        <Field :label="t('c_personal.lbl_color')">
                            <template #control="{ id }"><input :id="id" v-model="edit.color" type="color" class="lbl-color"></template>
                        </Field>
                        <template v-if="edit.kind === 'project'">
                            <Field :label="t('c_personal.lbl_description')">
                                <template #control="{ id }"><textarea :id="id" v-model="edit.description" class="field-input" rows="3" maxlength="4000"></textarea></template>
                            </Field>
                            <Field :label="t('c_personal.lbl_starts')">
                                <template #control="{ id }"><input :id="id" v-model="edit.starts_on" type="date" class="field-input"></template>
                            </Field>
                            <Field :label="t('c_personal.lbl_ends')">
                                <template #control="{ id }"><input :id="id" v-model="edit.ends_on" type="date" class="field-input"></template>
                            </Field>
                        </template>
                        <div class="app-setting-actions">
                            <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.lbl_save') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="edit = null">{{ t('c_personal.lbl_cancel') }}</Btn>
                        </div>
                    </form>
                </li>
            </ul>
        </section>

        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.lbl-dot { display: inline-block; width: 0.8rem; height: 0.8rem; border-radius: 50%; margin-inline-end: 0.4rem; }
.lbl-color { width: 3rem; height: 2.5rem; padding: 0; }
</style>
