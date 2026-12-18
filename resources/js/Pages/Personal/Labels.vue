<script setup>
/**
 * The page of a person's labels, tags and projects (W-0604). All three are one thing: a label
 * with a kind. A project also holds a description and two dates. A label belongs to the person,
 * or to an organization the person is the agent of.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { LABEL_KINDS, changeLabel, labelState, loadLabels, makeLabel, removeLabel } from '@/lib/labels';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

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
// Lane R1b: the mark of each kind, and the empty-state button that starts a new one of that kind.
const KIND_ICON = { label: 'flag', tag: 'list-checks', project: 'briefcase' };
const startKind = kind => { form.value = { ...form.value, kind }; document.getElementById('lbl-add')?.scrollIntoView({ block: 'start' }); };
const remove = l => { if (window.confirm(t('c_personal.lbl_remove_ask', { name: l.name }))) run(() => removeLabel(l.id), t('c_personal.lbl_removed')); };
</script>

<template>
    <MePage :title="t('c_personal.lbl_title')">
        <template #intro>{{ t('c_personal.lbl_intro') }}</template>
        <template #actions>
            <a href="#lbl-add" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.lbl_add') }}</a>
        </template>

        <div class="frame-grid">
            <section v-for="g in groups" :key="g.kind" class="frame-card" :aria-labelledby="`lbl-list-${g.kind}`">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon :name="KIND_ICON[g.kind] || 'flag'" size="sm" /></span><h2 :id="`lbl-list-${g.kind}`">{{ t(`c_personal.lbl_kind_${g.kind}_many`) }}</h2></div>
                <EmptyState v-if="!g.rows.length" :icon="KIND_ICON[g.kind] || 'flag'" :title="t('c_personal.lbl_none')" :body="t('c_me.lab_none_body')">
                    <Btn variant="ghost" size="sm" @click="startKind(g.kind)"><Icon name="plus" size="sm" />{{ t('c_personal.lbl_add') }}</Btn>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="l in g.rows" :key="l.id" class="frame-row lbl-row">
                        <span class="lbl-dot" :style="l.color ? { background: l.color } : null" aria-hidden="true"></span>
                        <span class="frame-row-main">
                            <a class="frame-row-t" :href="`/labels/projects/${l.id}`">{{ l.name }}</a>
                            <span v-if="l.owner_label" class="frame-row-s">{{ l.owner_label }}</span>
                            <span v-if="l.description" class="frame-row-s me-prose">{{ l.description }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="l.status === 'archived'" class="frame-chip frame-chip--muted"><Icon name="folder" size="sm" />{{ t('c_personal.lbl_put_away') }}</span>
                            <template v-if="l.can_edit">
                                <Btn variant="ghost" size="sm" :disabled="busy" :pressed="!!(edit && edit.id === l.id)" @click="edit && edit.id === l.id ? (edit = null) : open(l)">{{ t('c_personal.lbl_change') }}</Btn>
                                <Btn v-if="l.status === 'active'" variant="ghost" size="sm" :disabled="busy" @click="setStatus(l, 'archived')">{{ t('c_personal.lbl_archive') }}</Btn>
                                <Btn v-else variant="ghost" size="sm" :disabled="busy" @click="setStatus(l, 'active')">{{ t('c_personal.lbl_restore') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(l)">{{ t('c_personal.ws_remove') }}</Btn>
                            </template>
                        </span>
                        <form v-if="edit && edit.id === l.id" class="me-form lbl-edit" @submit.prevent="save">
                            <div class="me-form-pair">
                                <Field :label="t('c_personal.lbl_name')">
                                    <template #control="{ id }"><input :id="id" v-model="edit.name" class="field-input" required maxlength="80"></template>
                                </Field>
                                <Field :label="t('c_personal.lbl_color')">
                                    <template #control="{ id }"><input :id="id" v-model="edit.color" type="color" class="lbl-color"></template>
                                </Field>
                            </div>
                            <template v-if="edit.kind === 'project'">
                                <Field :label="t('c_personal.lbl_description')">
                                    <template #control="{ id }"><textarea :id="id" v-model="edit.description" class="field-input" rows="3" maxlength="4000"></textarea></template>
                                </Field>
                                <div class="me-form-pair">
                                    <Field :label="t('c_personal.lbl_starts')">
                                        <template #control="{ id }"><input :id="id" v-model="edit.starts_on" type="date" class="field-input"></template>
                                    </Field>
                                    <Field :label="t('c_personal.lbl_ends')">
                                        <template #control="{ id }"><input :id="id" v-model="edit.ends_on" type="date" class="field-input"></template>
                                    </Field>
                                </div>
                            </template>
                            <div class="frame-card-foot">
                                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.lbl_save') }}</Btn>
                                <Btn variant="secondary" :disabled="busy" @click="edit = null">{{ t('c_personal.lbl_cancel') }}</Btn>
                            </div>
                        </form>
                    </li>
                </ul>
            </section>
        </div>

        <section class="frame-card" aria-labelledby="lbl-add">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="lbl-add">{{ t('c_personal.lbl_add') }}</h2></div>
            <form class="me-form" @submit.prevent="add">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.lbl_kind')">
                        <template #control="{ id }"><select :id="id" v-model="form.kind" class="select"><option v-for="k in LABEL_KINDS" :key="k" :value="k">{{ t(`c_personal.lbl_kind_${k}`) }}</option></select></template>
                    </Field>
                    <Field :label="t('c_personal.lbl_name')">
                        <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" required maxlength="80"></template>
                    </Field>
                </div>
                <Field v-if="orgOwners.length" :label="t('c_personal.lbl_owner')" :hint="t('c_personal.lbl_owner_hint')">
                    <template #control="{ id, describedBy }"><select :id="id" v-model="form.owner" class="select" :aria-describedby="describedBy">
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
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.lbl_starts')">
                            <template #control="{ id }"><input :id="id" v-model="form.starts_on" type="date" class="field-input"></template>
                        </Field>
                        <Field :label="t('c_personal.lbl_ends')">
                            <template #control="{ id }"><input :id="id" v-model="form.ends_on" type="date" class="field-input"></template>
                        </Field>
                    </div>
                </template>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.lbl_save') }}</Btn></div>
            </form>
        </section>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.lbl-row { flex-wrap: wrap; }
.lbl-dot { inline-size: 0.9rem; block-size: 0.9rem; border-radius: var(--radius-full); flex: none; border: 1px solid var(--gov-border-strong); }
.lbl-color { inline-size: 3rem; block-size: var(--frame-target, 2.75rem); padding: 0; }
.lbl-edit { flex-basis: 100%; max-inline-size: none; padding-block: var(--space-2); }
</style>
