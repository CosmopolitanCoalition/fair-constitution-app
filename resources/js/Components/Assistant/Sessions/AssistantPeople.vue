<script setup>
/**
 * W-1113: who can use a shared assistant now, and the people of a sensitive matter. The person in
 * charge of the matter adds and removes people and hands it on. What a person may see follows the
 * membership: the list is read again each time the panel opens.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { parseTs, wapi } from '@/lib/workspaceApi';

const props = defineProps({ thread: { type: Object, required: true } });
const emit = defineEmits(['changed', 'open']);
const { t } = useI18n();
const people = ref([]), loaded = ref(false), busy = ref(false), error = ref('');
const matter = ref({ charged: '', involved: [] });
const next = ref(''), hand = ref('');
/* Sensitive matters whose person in charge no longer manages the assistant. A manager names the next one. */
const vacant = ref([]), heir = ref({});
const fmt = useLocaleFormat();
const a = computed(() => props.thread.assistant);
const c = computed(() => props.thread.conversation);
const community = computed(() => a.value.public_record);
const managers = computed(() => people.value.filter((p) => p.can_manage));
const charged = computed(() => c.value?.part === 'charged');
const outside = computed(() => people.value.filter((p) => !(c.value?.people || []).some((x) => x.id === p.id)));
/* A community declares a matter before the first message. Another owner can also declare the open conversation. */
const canDeclareHere = computed(() => !!c.value && !c.value.sensitive && c.value.can_talk && !(community.value && props.thread.messages.length));
const relation = { head: 'c_assistants.rel_head', adult: 'c_assistants.rel_adult', child: 'c_assistants.rel_child', guest: 'c_assistants.rel_guest', officer: 'c_assistants.rel_officer', member: 'c_assistants.rel_member' };

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function findVacant() { vacant.value = a.value.can_manage ? (await wapi(`/assistants/${a.value.id}/conversations`)).data.filter((x) => x.charge_open) : []; }
const nameNext = (x) => run(async () => { await wapi(`/assistants/${a.value.id}/conversations/${x.id}/charge`, 'POST', { person: heir.value[x.id] }); await findVacant(); emit('changed'); });
onMounted(() => run(async () => { people.value = (await wapi(`/assistants/${a.value.id}/people`)).data; loaded.value = true; await findVacant(); }));
const pick = (id, on) => { matter.value.involved = on ? [...matter.value.involved, id] : matter.value.involved.filter((x) => x !== id); };
const body = () => ({ ...(matter.value.charged ? { charged: matter.value.charged } : {}), involved: matter.value.involved.filter((id) => id !== matter.value.charged) });
const clear = () => { matter.value = { charged: '', involved: [] }; };
const start = () => run(async () => {
    const out = await wapi(`/assistants/${a.value.id}/conversations`, 'POST', { sensitive: true, ...body() });
    clear(); emit('open', out.data.id);
});
const declare = () => run(async () => { await wapi(`/assistant-conversations/${c.value.id}/sensitive`, 'POST', body()); clear(); emit('changed'); });
const add = () => run(async () => { await wapi(`/assistant-conversations/${c.value.id}/people`, 'POST', { person: next.value }); next.value = ''; emit('changed'); });
const drop = (p) => run(async () => { await wapi(`/assistant-conversations/${c.value.id}/people/${p.id}`, 'DELETE'); emit('changed'); });
const handOn = () => run(async () => { await wapi(`/assistants/${a.value.id}/conversations/${c.value.id}/charge`, 'POST', { person: hand.value }); hand.value = ''; emit('changed'); });
</script>

<template>
    <div class="ast-people">
        <p class="muted">{{ t('c_assistants.people_intro', { owner: a.owner.name || '' }) }}</p>
        <p v-if="loaded && !people.length" class="muted">{{ t('c_assistants.people_none') }}</p>
        <ul v-if="people.length" class="frame-list">
            <li v-for="p in people" :key="p.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ relation[p.relation] ? t(relation[p.relation]) : '' }}</span></span></li>
        </ul>

        <section v-if="c && c.sensitive" aria-labelledby="ast-mp">
            <h3 id="ast-mp">{{ t('c_assistants.matter_people') }}</h3>
            <ul class="frame-list">
                <li v-for="p in c.people || []" :key="p.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ t(p.part === 'charged' ? 'c_assistants.part_charged' : 'c_assistants.part_involved') }}</span></span>
                    <Btn v-if="charged && p.part !== 'charged'" variant="ghost" size="sm" :disabled="busy" @click="drop(p)"><Icon name="x" size="sm" /><span class="visually-hidden">{{ t('c_assistants.matter_remove', { name: p.name }) }}</span></Btn>
                </li>
            </ul>
            <template v-if="charged">
                <form v-if="outside.length" class="me-form" @submit.prevent="add">
                    <Field :label="t('c_assistants.matter_add')"><template #control="{ id }"><select :id="id" v-model="next" required class="select"><option value="">{{ t('c_assistants.matter_choose') }}</option><option v-for="p in outside" :key="p.id" :value="p.id">{{ p.name }}</option></select></template></Field>
                    <div><Btn variant="secondary" size="sm" type="submit" :disabled="busy || !next">{{ t('c_assistants.matter_add_do') }}</Btn></div>
                </form>
                <form v-if="managers.length > 1" class="me-form" @submit.prevent="handOn">
                    <Field :label="t('c_assistants.matter_hand')"><template #control="{ id }"><select :id="id" v-model="hand" required class="select"><option value="">{{ t('c_assistants.matter_choose') }}</option><option v-for="p in managers" :key="p.id" :value="p.id">{{ p.name }}</option></select></template></Field>
                    <div><Btn variant="secondary" size="sm" type="submit" :disabled="busy || !hand">{{ t('c_assistants.matter_hand_do') }}</Btn></div>
                </form>
            </template>
        </section>

        <section v-if="vacant.length && managers.length" aria-labelledby="ast-mv">
            <h3 id="ast-mv">{{ t('c_assistants.matter_vacant') }}</h3>
            <p class="muted">{{ t('c_assistants.matter_vacant_note') }}</p>
            <form v-for="x in vacant" :key="x.id" class="me-form" @submit.prevent="nameNext(x)">
                <Field :label="t('c_assistants.matter_vacant_one', { when: fmt.date(parseTs(x.since), { dateStyle: 'medium' }) })"><template #control="{ id }"><select :id="id" v-model="heir[x.id]" required class="select"><option :value="undefined">{{ t('c_assistants.matter_choose') }}</option><option v-for="p in managers" :key="p.id" :value="p.id">{{ p.name }}</option></select></template></Field>
                <div><Btn variant="secondary" size="sm" type="submit" :disabled="busy || !heir[x.id]">{{ t('c_assistants.matter_vacant_do') }}</Btn></div>
            </form>
        </section>

        <details v-if="a.can_talk && people.length">
            <summary>{{ t('c_assistants.matter') }}</summary>
            <p class="muted">{{ t('c_assistants.matter_explain') }}</p>
            <p v-if="community" class="muted">{{ t('c_assistants.matter_community') }}</p>
            <form class="me-form" @submit.prevent="start">
                <Field :label="t('c_assistants.matter_charged')"><template #control="{ id }"><select :id="id" v-model="matter.charged" required class="select"><option value="">{{ t('c_assistants.matter_choose') }}</option><option v-for="p in managers" :key="p.id" :value="p.id">{{ p.name }}</option></select></template></Field>
                <fieldset class="ast-who-list"><legend class="field-label">{{ t('c_assistants.matter_involved') }}</legend>
                    <CheckboxField v-for="p in people.filter((x) => x.id !== matter.charged)" :key="p.id" :model-value="matter.involved.includes(p.id)" @update:model-value="pick(p.id, $event)">{{ p.name }}</CheckboxField>
                </fieldset>
                <div class="me-seg">
                    <Btn variant="primary" size="sm" type="submit" :disabled="busy || !matter.charged">{{ t('c_assistants.matter_start') }}</Btn>
                    <Btn v-if="canDeclareHere" variant="secondary" size="sm" :disabled="busy || !matter.charged" @click="declare">{{ t('c_assistants.matter_declare') }}</Btn>
                </div>
            </form>
        </details>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>

<style scoped>
.ast-people { display: grid; gap: var(--space-3); }
.ast-people h3 { font-size: var(--text-base); margin: 0 0 var(--space-2); }
.ast-people summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; font-weight: 600; }
.ast-who-list { border: 0; margin: 0; padding: 0; display: grid; gap: var(--space-1); }
</style>
