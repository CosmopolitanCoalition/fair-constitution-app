<script setup>
/**
 * Civic/CivicEndorsements — lane civic-endorse (W-0700, ruling policy-endorse = A).
 *
 * The public endorsements of one bill, law, referendum question, petition or chamber vote, newest
 * first, 20 to a page, with the Endorse and Withdraw controls. A person endorses when they are a
 * resident of the place. An organization endorses through its agent. The server decides every act
 * (F-IND-025 and F-IND-026); the controls only show what it said the viewer may do.
 *
 * An endorsement is public speech. It is not a vote and changes no count.
 * With `collapsed` the list sits in a closed section and loads when the person opens it.
 */
import { ref, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    // bill | law | referendum | petition | chamber_vote
    kind: { type: String, required: true },
    subjectId: { type: String, required: true },
    collapsed: { type: Boolean, default: false },
});

const { t } = useI18n();
const loaded = ref(false);
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const done = ref('');
const subject = ref(null);
const list = ref({ rows: [], next: null, previous: null });
const viewer = ref(null);
const statement = ref('');
const cursor = ref(null);

const base = () => `/civic-endorsements/${props.kind}/${props.subjectId}`;

async function load(at = cursor.value) {
    loading.value = true;
    error.value = '';
    try {
        const { data } = await window.axios.get(base(), { params: at ? { cursor: at } : {} });
        subject.value = data.subject;
        list.value = data.list;
        viewer.value = data.viewer;
        cursor.value = at;
        loaded.value = true;
    } catch (e) {
        error.value = e?.response?.data?.message || t('c_personal.cen_load_failed');
    } finally {
        loading.value = false;
    }
}

function onToggle(event) {
    if (event.target.open && !loaded.value) load(null);
}

async function act(path, body, okText) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    done.value = '';
    try {
        await window.axios.post(path, body);
        done.value = okText;
        statement.value = '';
        await load(null);
    } catch (e) {
        error.value = e?.response?.data?.message || t('c_personal.cen_act_failed');
    } finally {
        busy.value = false;
    }
}

function endorse(organizationId = null) {
    const body = {};
    if (organizationId) body.organization_id = organizationId;
    if (statement.value.trim()) body.statement = statement.value.trim();
    act(base(), body, t('c_personal.cen_done_endorse'));
}

// A withdrawal goes to the subject that holds the endorsement: on a law page that can be its bill.
function withdraw(activeOn, organizationId = null) {
    const on = activeOn || { kind: props.kind, id: props.subjectId };
    act(`/civic-endorsements/${on.kind}/${on.id}/withdraw`, organizationId ? { organization_id: organizationId } : {}, t('c_personal.cen_done_withdraw'));
}

function fmt(at) {
    if (!at) return '';
    const d = new Date(String(at).replace(' ', 'T'));
    return Number.isNaN(d.getTime()) ? String(at) : lf.date(d);
}

onMounted(() => {
    if (!props.collapsed) load(null);
});
</script>

<template>
    <component :is="collapsed ? 'details' : 'section'" class="civic-endorsements" :aria-label="t('c_personal.cen_title')" @toggle="collapsed ? onToggle($event) : null">
        <summary v-if="collapsed" class="civic-endorsements__summary">{{ t('c_personal.cen_title') }}</summary>
        <h3 v-else class="civic-endorsements__heading">{{ t('c_personal.cen_title') }}</h3>
        <p class="gloss">{{ t('c_personal.cen_gloss') }}</p>

        <p v-if="loading" role="status">{{ t('c_personal.cen_loading') }}</p>
        <p v-if="error" role="alert" class="civic-endorsements__error">{{ error }}</p>
        <p v-if="done" role="status">{{ done }}</p>

        <template v-if="loaded">
            <!-- The controls. Shown only as the server allows. -->
            <div v-if="viewer && viewer.signed_in" class="civic-endorsements__controls stack" style="gap: var(--space-2)">
                <Field v-if="viewer.person.can_endorse || viewer.organizations.some(o => o.can_endorse)" :label="t('c_personal.cen_statement_label')" :hint="t('c_personal.cen_statement_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="statement" type="text" class="field-input" maxlength="2000" :aria-describedby="describedBy">
                    </template>
                </Field>
                <div class="cluster" style="gap: var(--space-2)">
                    <Btn v-if="viewer.person.can_endorse" variant="primary" size="sm" :disabled="busy" @click="endorse()">{{ t('c_personal.cen_endorse') }}</Btn>
                    <Btn v-if="viewer.person.can_withdraw" variant="secondary" size="sm" :disabled="busy" @click="withdraw(viewer.person.active_on)">{{ t('c_personal.cen_withdraw') }}</Btn>
                </div>
                <p v-if="!viewer.person.resident && !viewer.person.can_withdraw" class="gloss">{{ t('c_personal.cen_not_resident') }}</p>
                <p v-else-if="subject && !subject.open && !viewer.person.can_withdraw" class="gloss">{{ t('c_personal.cen_closed') }}</p>
                <div v-for="org in viewer.organizations" :key="org.id" class="cluster" style="gap: var(--space-2)">
                    <span>{{ org.name }}</span>
                    <Btn v-if="org.can_endorse" variant="secondary" size="sm" :disabled="busy" @click="endorse(org.id)">{{ t('c_personal.cen_endorse_for', { name: org.name }) }}</Btn>
                    <Btn v-if="org.can_withdraw" variant="ghost" size="sm" :disabled="busy" @click="withdraw(org.active_on, org.id)">{{ t('c_personal.cen_withdraw_for', { name: org.name }) }}</Btn>
                </div>
            </div>
            <p v-else-if="viewer" class="gloss">{{ t('c_personal.cen_sign_in') }}</p>

            <!-- The public list, newest first. -->
            <ul v-if="list.rows.length" class="civic-endorsements__list">
                <li v-for="row in list.rows" :key="row.id">
                    <a :href="row.href">{{ row.name || t('c_personal.cen_unnamed') }}</a>
                    <span class="citation">
                        {{ row.endorser_type === 'organization' ? t('c_personal.cen_kind_org') : t('c_personal.cen_kind_person') }}
                        · {{ fmt(row.endorsed_at) }}
                        <template v-if="row.given_to === 'bill'"> · {{ t('c_personal.cen_given_to_bill') }}</template>
                    </span>
                    <p v-if="row.statement" class="civic-endorsements__statement">{{ row.statement }}</p>
                </li>
            </ul>
            <p v-else class="gloss">{{ t('c_personal.cen_none') }}</p>
            <div v-if="list.previous || list.next" class="cluster" style="gap: var(--space-2)">
                <Btn v-if="list.previous" variant="ghost" size="sm" :disabled="loading" @click="load(list.previous)">{{ t('c_personal.cen_newer') }}</Btn>
                <Btn v-if="list.next" variant="ghost" size="sm" :disabled="loading" @click="load(list.next)">{{ t('c_personal.cen_older') }}</Btn>
            </div>

            <!-- A bill that became a law: the law keeps the bill's endorsements, shown as given to the bill. -->
            <div v-if="subject && subject.became_law" class="civic-endorsements__law">
                <p class="gloss">{{ t('c_personal.cen_became_law', { title: subject.became_law.title }) }}</p>
                <CivicEndorsements kind="law" :subject-id="subject.became_law.id" />
            </div>
        </template>
    </component>
</template>

<style scoped>
.civic-endorsements { margin-block: var(--space-3); }
.civic-endorsements__summary { cursor: pointer; font-weight: var(--weight-semibold); }
.civic-endorsements__heading { margin-block-end: var(--space-1); }
.civic-endorsements__error { color: var(--gov-danger); }
.civic-endorsements__list { padding-inline-start: 1.25rem; }
.civic-endorsements__list li { margin-block: var(--space-2); }
.civic-endorsements__statement { margin: var(--space-1) 0 0; }
.civic-endorsements__law { margin-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-2); }
</style>
