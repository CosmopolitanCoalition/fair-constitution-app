<script setup>
/**
 * Jurisdictions/LayerClosing — the closing of one dissolved middle layer (lane middle-layer, W-0710).
 *
 * After a dissolution passes, a job closes the layer's legislature, executive and court, ends its
 * judges' appointments, gives each former child a copy of the layer's records, and lists the open
 * cases. This page shows each step with its count and state, and what waits for a person. A
 * justice of the closed court moves each waiting case to the court of one former child here
 * (F-JDG-021). Anyone may read the page.
 */
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Card from '@/Components/Ui/Card.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();
const localeFmt = useLocaleFormat();
const page = usePage();

const props = defineProps({
    surface: { type: Object, required: true },
    process: { type: Object, required: true },
    closure: { type: Object, default: null },
    steps: { type: Array, default: () => [] },
    closed: { type: Array, default: () => [] },
    judges_ended: { type: Number, default: 0 },
    cases: { type: Object, default: () => ({ rows: [], total: 0, waiting: 0 }) },
    children: { type: Array, default: () => [] },
    viewer_may_order: { type: Boolean, default: false },
    copies: { type: Object, default: null },
    copy: { type: Object, default: null },
});

const base = computed(() => `/jurisdictions/disintermediation/${props.process.id}/closing`);
const signedIn = computed(() => Boolean(page.props.auth && page.props.auth.user));
const courtChildren = computed(() => props.children.filter((c) => c.has_court));

const busy = ref('');
const error = ref('');
const notice = ref('');
const choice = ref({});
const reason = ref({});

const day = (v) => (v ? localeFmt.date(new Date(v)) : '');

const stepLabel = (s) => {
    const name = t(`c_personal.mdl_step_${s.kind}`);
    return s.target ? t('c_personal.mdl_step_for', { step: name, place: s.target }) : name;
};
const stateLabel = (state) => t(`c_personal.mdl_state_${state}`);
const stateTone = (state) => (state === 'done' ? 'success' : state === 'waiting' ? 'warning' : state === 'running' ? 'info' : 'neutral');
const typeLabel = (type) => t(`c_personal.mdl_type_${type}`);

function post(id, url, data, done) {
    if (busy.value) return;
    router.post(url, data || {}, {
        preserveScroll: true,
        onStart: () => { busy.value = id; error.value = ''; notice.value = ''; },
        onFinish: () => { busy.value = ''; },
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_personal.mdl_failed'); },
        onSuccess: () => { notice.value = done; },
    });
}

const resume = () => post('resume', `${base.value}/continue`, {}, t('c_personal.mdl_continued'));
const move = (row) => {
    const to = choice.value[row.case_id];
    if (!to) { error.value = t('c_personal.mdl_pick_place'); return; }
    post(row.case_id, `/jurisdictions/disintermediation/closing-cases/${row.case_id}/venue`, { to_jurisdiction_id: to, reason: reason.value[row.case_id] || null }, t('c_personal.mdl_moved'));
};
</script>

<template>
    <PageScaffold :surface="surface" :title="t('c_personal.mdl_title', { place: process.intermediary })">
        <template #intro>
            {{ t('c_personal.mdl_intro', { place: process.intermediary, above: process.encompassing }) }}
        </template>

        <p><Link href="/jurisdictions/disintermediation">{{ t('c_personal.mdl_back') }}</Link></p>

        <Banner v-if="!closure" tone="info" role="status">{{ t('c_personal.mdl_not_started') }}</Banner>

        <template v-else>
            <Card as="section">
                <template #title>{{ t('c_personal.mdl_state_title') }}</template>
                <p>
                    <StatusBadge :tone="closure.status === 'done' ? 'success' : closure.status === 'waiting' ? 'warning' : 'info'">{{ t(`c_personal.mdl_closure_${closure.status}`) }}</StatusBadge>
                    {{ t('c_personal.mdl_closed_on', { date: day(closure.closed_on) }) }}
                </p>
                <p v-if="closure.status === 'waiting'">{{ t('c_personal.mdl_waits_for_justices', { count: cases.waiting }) }}</p>
                <p v-if="signedIn && closure.status === 'running'">
                    <button type="button" :disabled="busy === 'resume'" @click="resume">{{ t('c_personal.mdl_continue') }}</button>
                    <span class="hint">{{ t('c_personal.mdl_continue_hint') }}</span>
                </p>
                <p v-if="error" role="alert">{{ error }}</p>
                <p v-if="notice" role="status">{{ notice }}</p>
            </Card>

            <Card as="section">
                <template #title>{{ t('c_personal.mdl_steps_title') }}</template>
                <DataTable
                    :columns="[
                        { key: 'step', label: t('c_personal.mdl_col_step') },
                        { key: 'count', label: t('c_personal.mdl_col_count') },
                        { key: 'state', label: t('c_personal.mdl_col_state') },
                    ]"
                    :rows="steps"
                    row-key="key"
                >
                    <template #cell-step="{ row }">{{ stepLabel(row) }}</template>
                    <template #cell-count="{ row }">{{ t('c_personal.mdl_count', { done: row.done, total: row.total }) }}</template>
                    <template #cell-state="{ row }">
                        <StatusBadge :tone="stateTone(row.state)">{{ stateLabel(row.state) }}</StatusBadge>
                        <span v-if="row.state === 'waiting'" class="hint"> {{ t('c_personal.mdl_waits_person') }}</span>
                    </template>
                </DataTable>
            </Card>

            <Card as="section">
                <template #title>{{ t('c_personal.mdl_closed_title') }}</template>
                <p>{{ t('c_personal.mdl_closed_body') }}</p>
                <ul>
                    <li v-for="c in closed" :key="c.id">{{ t('c_personal.mdl_closed_row', { what: typeLabel(c.type), date: day(c.closed_on) }) }}</li>
                </ul>
                <p>{{ t('c_personal.mdl_judges_ended', { count: judges_ended }) }}</p>
            </Card>

            <Card as="section">
                <template #title>{{ t('c_personal.mdl_cases_title') }}</template>
                <p>{{ t('c_personal.mdl_cases_body') }}</p>
                <p v-if="cases.total === 0">{{ t('c_personal.mdl_no_cases') }}</p>
                <DataTable
                    v-else
                    :columns="[
                        { key: 'docket', label: t('c_personal.mdl_col_case') },
                        { key: 'state', label: t('c_personal.mdl_col_state') },
                        { key: 'action', label: t('c_personal.mdl_col_action') },
                    ]"
                    :rows="cases.rows"
                    row-key="case_id"
                >
                    <template #cell-docket="{ row }">{{ row.docket }} {{ row.title }}</template>
                    <template #cell-state="{ row }">
                        <StatusBadge :tone="row.state === 'moved' ? 'success' : 'warning'">{{ t(`c_personal.mdl_case_${row.state}`) }}</StatusBadge>
                        <span v-if="row.state === 'moved'"> {{ t('c_personal.mdl_case_moved_to', { place: row.to, docket: row.new_docket }) }}</span>
                    </template>
                    <template #cell-action="{ row }">
                        <template v-if="row.state === 'waiting' && viewer_may_order">
                            <label :for="`mdl-to-${row.case_id}`">{{ t('c_personal.mdl_move_to') }}</label>
                            <select :id="`mdl-to-${row.case_id}`" v-model="choice[row.case_id]">
                                <option value="">{{ t('c_personal.mdl_pick_place') }}</option>
                                <option v-for="c in courtChildren" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <label :for="`mdl-why-${row.case_id}`">{{ t('c_personal.mdl_reason') }}</label>
                            <input :id="`mdl-why-${row.case_id}`" v-model="reason[row.case_id]" type="text" maxlength="2000">
                            <button type="button" :disabled="busy === row.case_id" @click="move(row)">{{ t('c_personal.mdl_move') }}</button>
                        </template>
                        <span v-else-if="row.state === 'waiting'" class="hint">{{ t('c_personal.mdl_only_justices') }}</span>
                    </template>
                </DataTable>
                <p v-if="viewer_may_order && courtChildren.length === 0" class="hint">{{ t('c_personal.mdl_no_working_court') }}</p>
            </Card>

            <Card as="section">
                <template #title>{{ t('c_personal.mdl_copies_title') }}</template>
                <p>{{ t('c_personal.mdl_copies_body', { place: process.intermediary }) }}</p>
                <DataTable
                    :columns="[
                        { key: 'name', label: t('c_personal.mdl_col_place') },
                        { key: 'laws', label: t('c_personal.mdl_col_laws') },
                        { key: 'committees', label: t('c_personal.mdl_col_committees') },
                        { key: 'orders', label: t('c_personal.mdl_col_orders') },
                        { key: 'court_records', label: t('c_personal.mdl_col_court') },
                    ]"
                    :rows="children"
                    row-key="id"
                >
                    <template #cell-name="{ row }"><Link :href="`${base}?child=${row.id}`" preserve-scroll>{{ row.name }}</Link></template>
                </DataTable>

                <template v-if="copies">
                    <h4>{{ t('c_personal.mdl_copies_of', { place: copies.child }) }}</h4>
                    <p v-if="copies.rows.length === 0">{{ t('c_personal.mdl_no_copies') }}</p>
                    <ul>
                        <li v-for="c in copies.rows" :key="c.id">
                            <Link :href="`${base}?child=${copies.child_id}&copy=${c.id}`" preserve-scroll>{{ typeLabel(c.type) }}: {{ c.title }}</Link>
                        </li>
                    </ul>
                </template>

                <template v-if="copy">
                    <h4>{{ copy.title }}</h4>
                    <p class="mark">{{ t('c_personal.mdl_copy_mark', { from: copy.from, holder: copy.held_by, date: day(copy.copied_at) }) }}</p>
                    <ul>
                        <li v-for="(h, i) in copy.history" :key="i">{{ day(h.at) }} {{ h.event }}<template v-if="h.title">: {{ h.title }}</template><template v-if="h.status"> ({{ h.status }})</template></li>
                    </ul>
                </template>
            </Card>
        </template>

        <template #about>
            <p>{{ t('c_personal.mdl_about') }}</p>
        </template>
    </PageScaffold>
</template>

<style scoped>
.hint { color: var(--gov-muted); }
.mark { font-style: italic; }
button, select, input { min-block-size: 44px; font: inherit; }
label { display: block; margin-block-start: .35rem; }
</style>
