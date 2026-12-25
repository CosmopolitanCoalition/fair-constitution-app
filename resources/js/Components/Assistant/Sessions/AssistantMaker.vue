<script setup>
/** W-1113: the form that makes an assistant. A template fills the form. Every line can still be changed. */
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import ToolPicker from '@/Components/Assistant/Sessions/ToolPicker.vue';

const props = defineProps({
    /** The answer of GET /assistants/shelf: owners, templates, toolkits, ready. */
    shelf: { type: Object, required: true },
    busy: { type: Boolean, default: false },
    /** An owner chosen before the form opened: "organization:<id>". */
    owner: { type: String, default: '' },
});
const emit = defineEmits(['make', 'cancel']);
const { t } = useI18n();
const form = ref({ owner: props.owner, template: '', name: '', subject: '', directive: '', every: true, tools: [], keep: 'kept' });
const kind = computed(() => form.value.owner.split(':')[0] || 'person');
const templates = computed(() => props.shelf.templates.filter((x) => x.owners.includes(kind.value)));
const ownerNames = { household: 'c_assistants.owner_household', organization: 'c_assistants.owner_organization', community: 'c_assistants.owner_community' };
const head = ref(null);
onMounted(() => nextTick(() => head.value?.focus?.()));

function start(id) {
    const x = props.shelf.templates.find((y) => y.id === id);
    form.value = { ...form.value, template: id,
        ...(x ? { name: t(`c_assistants.tpl_${x.id}_name`), subject: t(`c_assistants.tpl_${x.id}_subject`), directive: t(`c_assistants.tpl_${x.id}_directive`), every: false, tools: [...x.tools] }
            : { name: '', subject: '', directive: '', every: true, tools: [] }) };
}
function make() {
    const f = form.value;
    const [owner_kind, owner_id] = f.owner.split(':');
    emit('make', { name: f.name.trim(), subject: f.subject.trim() || null, directive: f.directive.trim() || null, tool_groups: f.every ? null : f.tools,
        keep: kind.value === 'community' ? 'kept' : f.keep, ...(f.template ? { template: f.template } : {}), ...(owner_id ? { owner_kind, owner_id } : {}) });
}
</script>

<template>
    <section class="frame-card ast-maker" aria-labelledby="ast-make-h">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="ast-make-h" ref="head" tabindex="-1">{{ t('c_assistants.make_h') }}</h2></div>
        <p v-if="!shelf.ready" class="field-error" role="alert">{{ t('c_assistants.not_ready') }}</p>
        <form v-else class="me-form ast-make-form" @submit.prevent="make">
            <Field v-if="shelf.owners.length" :label="t('c_assistants.make_owner')"><template #control="{ id }">
                <select :id="id" v-model="form.owner" class="select">
                    <option value="">{{ t('c_assistants.make_owner_me') }}</option>
                    <option v-for="o in shelf.owners" :key="o.id" :value="`${o.kind}:${o.id}`">{{ t(ownerNames[o.kind], { name: o.name }) }}</option>
                </select>
            </template></Field>
            <p v-if="kind === 'community'" class="field-hint">{{ t('c_assistants.make_community_note') }}</p>
            <div role="group" aria-labelledby="ast-make-start">
                <p id="ast-make-start" class="field-label">{{ t('c_assistants.make_start') }}</p>
                <div class="ast-starts">
                    <Btn v-for="x in templates" :key="x.id" variant="secondary" class="ast-start" :pressed="form.template === x.id" @click="start(x.id)">
                        <Icon :name="x.icon" size="sm" /><span><strong>{{ t(`c_assistants.tpl_${x.id}_name`) }}</strong><small>{{ t(`c_assistants.tpl_${x.id}_about`) }}</small></span>
                    </Btn>
                    <Btn variant="secondary" class="ast-start" :pressed="!form.template" @click="start('')"><Icon name="pencil" size="sm" /><span><strong>{{ t('c_assistants.make_blank') }}</strong></span></Btn>
                </div>
            </div>
            <Field :label="t('c_assistants.name')" required><template #control="{ id }"><input :id="id" v-model="form.name" required maxlength="120" class="field-input" autocomplete="off"></template></Field>
            <Field :label="t('c_assistants.subject')" :hint="t('c_assistants.subject_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.subject" maxlength="200" class="field-input" :aria-describedby="describedBy" autocomplete="off"></template></Field>
            <Field :label="t('c_assistants.directive')" :hint="t('c_assistants.directive_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="form.directive" rows="5" maxlength="2000" class="field-input" :aria-describedby="describedBy"></textarea></template></Field>
            <ToolPicker v-model:every="form.every" v-model:tools="form.tools" :toolkits="shelf.toolkits" :shared="kind !== 'person'" />
            <div v-if="kind !== 'community'" role="group" aria-labelledby="ast-make-keep">
                <p id="ast-make-keep" class="field-label">{{ t('c_assistants.make_keep') }}</p>
                <RadioGroup v-model="form.keep" :label="t('c_assistants.make_keep')" :options="[{ value: 'kept', label: t('c_assistants.make_keep_kept') }, { value: 'throwaway', label: t('c_assistants.make_keep_throwaway') }]" />
            </div>
            <div class="me-seg">
                <Btn variant="primary" type="submit" :disabled="busy || !form.name.trim()">{{ t('c_assistants.make_do') }}</Btn>
                <Btn variant="ghost" @click="emit('cancel')">{{ t('c_assistants.make_cancel') }}</Btn>
            </div>
        </form>
    </section>
</template>

<style scoped>
.ast-make-form { max-inline-size: 48rem; }
.ast-starts { display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
.ast-start { justify-content: flex-start; text-align: start; block-size: auto; white-space: normal; align-items: flex-start; }
.ast-start span { display: grid; gap: var(--space-1); }
.ast-start small { font-weight: 400; color: var(--gov-fg-muted); }
</style>
