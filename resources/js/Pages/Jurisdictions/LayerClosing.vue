<script setup>
/**
 * Jurisdictions/LayerClosing — the closing of one dissolved middle layer (lane middle-layer, W-0710).
 *
 * After a dissolution passes, a job closes the layer's legislature, executive and court, ends its
 * judges' appointments, gives each former child a copy of the layer's records, and lists the open
 * cases. This page shows each step with its count and state, and what waits for a person. A
 * justice of the closed court moves each waiting case to the court of one former child here
 * (the justices' venue order). Anyone may read the page.
 */
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { plainState } from '@/lib/plain.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const { t, te } = useI18n();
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
/* A code word becomes its plain word; a word the catalogue does not hold reads "unknown", never the raw key. */
const word = (key) => (te(key) ? t(key) : t('c_civic_frame.stage_unknown'));
const stateLabel = (state) => word(`c_personal.mdl_state_${state}`);
const stateTone = (state) => (state === 'done' ? 'ok' : state === 'waiting' ? 'warn' : state === 'running' ? 'info' : 'muted');
const stateIcon = (state) => (state === 'done' ? 'check' : state === 'waiting' ? 'alert-triangle' : 'clock');
const typeLabel = (type) => word(`c_personal.mdl_type_${type}`);
const closureLabel = (status) => word(`c_personal.mdl_closure_${status}`);
const caseLabel = (state) => word(`c_personal.mdl_case_${state}`);

/* The closing job's steps as one step line: the first step not done is the current one. */
const lineSteps = computed(() => props.steps.map((s) => ({ key: String(s.key), label: stepLabel(s) })));
const lineCurrent = computed(() => {
    const open = props.steps.find((s) => s.state !== 'done');
    return open ? String(open.key) : null;
});
const lineFinished = computed(() => props.steps.length > 0 && props.steps.every((s) => s.state === 'done'));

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
    <CivicPage :surface="surface" :title="t('c_personal.mdl_title', { place: process.intermediary })" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_personal.mdl_intro', { place: process.intermediary, above: process.encompassing }) }}
        </template>
        <template #actions>
            <Link href="/jurisdictions/disintermediation" class="btn btn--ghost btn--sm">{{ t('c_personal.mdl_back') }}</Link>
        </template>

        <EmptyState v-if="!closure" icon="clock" :title="t('c_personal.mdl_not_started')" />

        <template v-else>
            <FrameCard :title="t('c_personal.mdl_state_title')">
                <div class="civ-actions">
                    <CivicChip :tone="stateTone(closure.status)" :icon="stateIcon(closure.status)">{{ closureLabel(closure.status) }}</CivicChip>
                    <span>{{ t('c_personal.mdl_closed_on', { date: day(closure.closed_on) }) }}</span>
                </div>
                <p v-if="closure.status === 'waiting'">{{ t('c_personal.mdl_waits_for_justices', { count: cases.waiting }) }}</p>
                <div v-if="signedIn && closure.status === 'running'" class="civ-actions">
                    <button type="button" class="btn btn--primary btn--sm" :disabled="busy === 'resume'" @click="resume">{{ t('c_personal.mdl_continue') }}</button>
                    <span class="civ-note">{{ t('c_personal.mdl_continue_hint') }}</span>
                </div>
                <p v-if="error" class="civ-note" role="alert">{{ error }}</p>
                <p v-if="notice" class="civ-note" role="status">{{ notice }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.mdl_steps_title')">
                <CivicSteps v-if="lineSteps.length" :steps="lineSteps" :current="lineCurrent" :finished="lineFinished" :label="t('c_personal.mdl_steps_title')" />
                <ul class="frame-list">
                    <li v-for="row in steps" :key="row.key" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ stepLabel(row) }}</span>
                            <span class="frame-row-s">{{ t('c_personal.mdl_count', { done: row.done, total: row.total }) }}</span>
                            <span v-if="row.state === 'waiting'" class="frame-row-s">{{ t('c_personal.mdl_waits_person') }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip :tone="stateTone(row.state)" :icon="stateIcon(row.state)">{{ stateLabel(row.state) }}</CivicChip></span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.mdl_closed_title')">
                <p>{{ t('c_personal.mdl_closed_body') }}</p>
                <ul class="frame-list">
                    <li v-for="c in closed" :key="c.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.mdl_closed_row', { what: typeLabel(c.type), date: day(c.closed_on) }) }}</span></span>
                        <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ stateLabel('done') }}</CivicChip></span>
                    </li>
                </ul>
                <p>{{ t('c_personal.mdl_judges_ended', { count: judges_ended }) }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.mdl_cases_title')">
                <p>{{ t('c_personal.mdl_cases_body') }}</p>
                <EmptyState v-if="cases.total === 0" icon="check" :title="t('c_personal.mdl_no_cases')" />
                <ul v-else class="frame-list">
                    <li v-for="row in cases.rows" :key="row.case_id" class="frame-row lc-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.docket }} {{ row.title }}</span>
                            <span v-if="row.state === 'moved'" class="frame-row-s">{{ t('c_personal.mdl_case_moved_to', { place: row.to, docket: row.new_docket }) }}</span>
                            <span v-else-if="row.state === 'waiting' && !viewer_may_order" class="civ-note">{{ t('c_personal.mdl_only_justices') }}</span>
                            <div v-if="row.state === 'waiting' && viewer_may_order" class="civ-form lc-move">
                                <label class="field" :for="`mdl-to-${row.case_id}`">
                                    <span class="field-label">{{ t('c_personal.mdl_move_to') }}</span>
                                    <select :id="`mdl-to-${row.case_id}`" v-model="choice[row.case_id]" class="field-input">
                                        <option value="">{{ t('c_personal.mdl_pick_place') }}</option>
                                        <option v-for="c in courtChildren" :key="c.id" :value="c.id">{{ c.name }}</option>
                                    </select>
                                </label>
                                <label class="field" :for="`mdl-why-${row.case_id}`">
                                    <span class="field-label">{{ t('c_personal.mdl_reason') }}</span>
                                    <input :id="`mdl-why-${row.case_id}`" v-model="reason[row.case_id]" class="field-input" type="text" maxlength="2000">
                                </label>
                                <div class="civ-actions">
                                    <button type="button" class="btn btn--primary btn--sm" :disabled="busy === row.case_id" @click="move(row)">{{ t('c_personal.mdl_move') }}</button>
                                </div>
                            </div>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="row.state === 'moved' ? 'ok' : 'warn'" :icon="row.state === 'moved' ? 'check' : 'alert-triangle'">{{ caseLabel(row.state) }}</CivicChip>
                        </span>
                    </li>
                </ul>
                <p v-if="viewer_may_order && courtChildren.length === 0" class="civ-note">{{ t('c_personal.mdl_no_working_court') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.mdl_copies_title')">
                <p>{{ t('c_personal.mdl_copies_body', { place: process.intermediary }) }}</p>
                <ul class="frame-list">
                    <li v-for="row in children" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><Link :href="`${base}?child=${row.id}`" preserve-scroll>{{ row.name }}</Link></span>
                            <span class="frame-row-s">
                                {{ t('c_personal.mdl_col_laws') }}: {{ row.laws }} · {{ t('c_personal.mdl_col_committees') }}: {{ row.committees }} · {{ t('c_personal.mdl_col_orders') }}: {{ row.orders }} · {{ t('c_personal.mdl_col_court') }}: {{ row.court_records }}
                            </span>
                        </span>
                    </li>
                </ul>

                <template v-if="copies">
                    <h3 class="civ-section-title">{{ t('c_personal.mdl_copies_of', { place: copies.child }) }}</h3>
                    <p v-if="copies.rows.length === 0" class="civ-note">{{ t('c_personal.mdl_no_copies') }}</p>
                    <ul v-else class="frame-list">
                        <li v-for="c in copies.rows" :key="c.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t"><Link :href="`${base}?child=${copies.child_id}&copy=${c.id}`" preserve-scroll>{{ typeLabel(c.type) }}: {{ c.title }}</Link></span></span>
                        </li>
                    </ul>
                </template>

                <template v-if="copy">
                    <h3 class="civ-section-title">{{ copy.title }}</h3>
                    <p class="civ-note">{{ t('c_personal.mdl_copy_mark', { from: copy.from, holder: copy.held_by, date: day(copy.copied_at) }) }}</p>
                    <ul class="frame-list">
                        <li v-for="(h, i) in copy.history" :key="i" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ day(h.at) }} {{ plainState(h.event) }}<template v-if="h.title">: {{ h.title }}</template></span>
                            </span>
                            <span v-if="h.status" class="frame-row-end"><CivicChip tone="muted">{{ plainState(h.status) }}</CivicChip></span>
                        </li>
                    </ul>
                </template>
            </FrameCard>
        </template>

        <template #about>
            <p>{{ t('c_personal.mdl_about') }}</p>
        </template>
    </CivicPage>
</template>

<style scoped>
.lc-row { flex-wrap: wrap; align-items: flex-start; }
.lc-move { margin-block-start: var(--space-2); max-inline-size: 30rem; }
</style>
