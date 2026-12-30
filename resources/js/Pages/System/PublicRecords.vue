<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * System/PublicRecords — FE-C11 (PHASE_C_DESIGN_frontend.md §B.15/§D).
 *
 * The CURATED, citizen-readable register — distinct from the raw audit
 * chain. LogRow reuse (seq, NO hash — hashes live on the audit page;
 * instead the trailing "sealed · audit #N" chip links the chain at that
 * seq) · FilterBar (the per-legislature filter is the citizen's view
 * into any chamber) · cursor pagination · F-LEG-006 statement composer
 * (R-09 — hidden entirely otherwise) · corrections render both entries
 * ("corrections append, never edit").
 */
import { tail } from '@/lib/joinText.js';
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import ChipToggle from '@/Components/Ui/ChipToggle.vue';
import Field from '@/Components/Ui/Field.vue';
import { referenceLabel } from '@/lib/referenceLabels.js';
// Lane which-box (W-0550): the notice and the box indicator for a box that does not keep the community record.
import NodeSourceNotice from '@/Components/Node/NodeSourceNotice.vue';

/* Phase-1 pilot (MASTER_PLAN): this page rides the v3 player chrome —
   floating header, tour-as-a-mode, bottom command bar (Menu + Learn). */
defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    records: { type: Object, required: true },
    filters: { type: Object, required: true },
    stats: { type: Object, required: true },
    composer: { type: Object, default: () => ({ legislatures: [], subjects: [] }) },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
    // Lane which-box (W-0550): set when this box does not keep the community record. Null otherwise.
    node_source: { type: Object, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

const KIND_LABELS = computed(() => ({
    registration: t('c_system.public_records.kind_registration', 'Registration'),
    residency: t('c_system.public_records.kind_residency', 'Residency'),
    participation: t('c_system.public_records.kind_participation', 'Participation'),
    statement: t('c_system.public_records.kind_statement', 'Statement'),
    vote: t('c_system.public_records.kind_vote', 'Vote'),
    bill: t('c_system.public_records.kind_bill', 'Bill'),
    act: t('c_system.public_records.kind_act', 'Act'),
    minutes: t('c_system.public_records.kind_minutes', 'Minutes'),
    opinion: t('c_system.public_records.kind_opinion', 'Opinion'),
    certification: t('c_system.public_records.kind_certification', 'Certification'),
    testimony: t('c_system.public_records.kind_testimony', 'Testimony'),
    violation: t('c_system.public_records.kind_violation', 'Violation'),
    correction: t('c_system.public_records.kind_correction', 'Correction'),
    other: t('c_system.public_records.kind_other', 'Record'),
}));

/* ------------------------------------------------------------- filters -- */
const q = ref(props.filters.active.q ?? '');
const activeKinds = ref([...(props.filters.active.kinds ?? [])]);
const legislature = ref(props.filters.active.legislature ?? '');

function applyFilters() {
    router.get('/system/public-records', {
        q: q.value || undefined,
        kinds: activeKinds.value.length ? activeKinds.value : undefined,
        legislature: legislature.value || undefined,
    }, { preserveState: true, preserveScroll: true });
}

function toggleKind(kind) {
    activeKinds.value = activeKinds.value.includes(kind)
        ? activeKinds.value.filter((k) => k !== kind)
        : [...activeKinds.value, kind];
    applyFilters();
}

function clearFilters() {
    q.value = '';
    activeKinds.value = [];
    legislature.value = '';
    applyFilters();
}

const hasFilters = computed(() => q.value !== '' || activeKinds.value.length > 0 || legislature.value !== '');

/* W-0440: typed legislature search. The server never lists every chamber on
   the box; it answers a name prefix with at most 20 matches, and the page
   keeps the active legislature's name in filters.legislatures (one row). */
const legislatureOptions = ref([]);
const legislatureQuery = ref('');
const activeLegislatureName = computed(() => props.filters.legislatures.find((l) => l.id === legislature.value)?.name ?? '');
let searchTimer = null;
function searchLegislatures() {
    const term = legislatureQuery.value.trim();
    clearTimeout(searchTimer);
    if (term.length < 2) { legislatureOptions.value = []; return; }
    searchTimer = setTimeout(async () => {
        try {
            const res = await fetch('/api/public-records/legislatures?q=' + encodeURIComponent(term), { headers: { Accept: 'application/json' } });
            legislatureOptions.value = res.ok ? (await res.json()).options ?? [] : [];
        } catch { legislatureOptions.value = []; }
    }, 250);
}
function pickLegislature() {
    const hit = legislatureOptions.value.find((l) => l.name === legislatureQuery.value.trim());
    if (!hit) return;
    legislature.value = hit.id;
    legislatureQuery.value = '';
    applyFilters();
}
function clearLegislature() {
    legislature.value = '';
    legislatureQuery.value = '';
    applyFilters();
}

function loadOlder() {
    router.get('/system/public-records', {
        q: q.value || undefined,
        kinds: activeKinds.value.length ? activeKinds.value : undefined,
        legislature: legislature.value || undefined,
        cursor: props.records.next_cursor,
    }, { preserveState: true, preserveScroll: true });
}

/* ---------------------------------------------- composer (F-LEG-006) ---- */
const statement = useForm({
    legislature_id: props.composer.legislatures[0]?.id ?? null,
    body: '',
    subject: 'general', // 'general' | '{type}:{id}'
});

function submitStatement() {
    statement
        .transform((data) => {
            const [type, id] = data.subject === 'general' ? [null, null] : data.subject.split(':');
            return {
                form_id: 'F-LEG-006',
                legislature_id: data.legislature_id,
                body: data.body,
                subject_type: type,
                subject_id: id,
            };
        })
        .post(props.urls.statement, {
            preserveScroll: true,
            onSuccess: () => statement.reset('body', 'subject'),
        });
}

/* The record names the action, process or clock that made it; people read the plain name, never the code. */
function viaChip(via) {
    const code = via.form ?? via.workflow ?? via.clock ?? null;
    return code ? referenceLabel(code, { translate: (key, fallback) => t(key, fallback) }) : null;
}

/* Translation progress in words, never colour alone. */
function translationChip(tr) {
    const done = tr.done >= tr.total;
    return {
        tone: done ? 'ok' : 'warn',
        icon: done ? 'check' : 'clock',
        label: t('c_system.public_records.languages_count', '{done}/{total} language | {done}/{total} languages', { named: { done: tr.done, total: tr.total, count: tr.total } }),
    };
}

function dateOf(iso) {
    return iso ? localeFmt.date(new Date(iso)) : noneWord();
}
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>
            {{ t('c_civic_frame.rc_pr_intro') }}
        </template>
        <template #actions>
            <Link href="/system/audit-chain" class="btn btn--ghost">{{ t('c_system.public_records.audit_chain_link', 'The audit chain') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_system.public_records.intro', 'Every statement, bill, vote, and explanation made in your jurisdictions, published the moment it is recorded, readable by anyone, and never changed later. This is the surface the constitution calls "public and readily available records".') }}</p>
            <p>{{ t('c_system.public_records.this_page', 'This page') }}{{ tail(t('c_system.public_records.vs_body_a', 'is the curated register citizens read: statements, votes with explanations, acts, certifications; corrections append superseding entries.')) }}
                {{ t('c_system.public_records.audit_chain_link', 'The audit chain') }}{{ tail(t('c_system.public_records.vs_body_b', 'is the raw hash-linked log auditors verify: every state transition including rejections, payload hashes, and chain verification; nothing ever supersedes there.')) }}</p>
            <p>{{ t('c_civic_frame.rc_pr_never_suspended') }} <span class="citation" data-no-i18n>Art. II §2</span></p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- Lane which-box (W-0550): the records below come from a linked node, or the notice names what is missing. -->
        <NodeSourceNotice v-if="node_source" :source="node_source" />

        <FrameCard v-if="!node_source" :title="t('c_civic_frame.rc_pr_counts')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_system.public_records.stat_entries', 'entries on the record') }}</dt><dd>{{ localeFmt.number(stats.total) }}</dd></div>
                <div><dt>{{ t('c_system.public_records.stat_acts', 'acts') }}</dt><dd>{{ localeFmt.number(stats.acts) }}</dd></div>
                <div><dt>{{ t('c_system.public_records.stat_votes', 'votes (with explanations)') }}</dt><dd>{{ localeFmt.number(stats.votes) }}</dd></div>
                <div><dt>{{ t('c_system.public_records.stat_statements', 'statements') }}</dt><dd>{{ localeFmt.number(stats.statements) }}</dd></div>
            </dl>
            <p class="civ-note frame-card-foot">
                <CivicChip tone="info" icon="lock">{{ t('c_system.public_records.append_only_title', 'This record is append-only.') }}</CivicChip>
                {{ t('c_system.public_records.append_only_a', 'Corrections append a superseding entry; nothing is deleted or rewritten. Every entry is sealed into the') }} <Link href="/system/audit-chain" class="prose-link">{{ t('c_system.public_records.chained_log_link', 'cryptographically chained audit log') }}</Link>{{ tail(t('c_system.public_records.append_only_b', 'at commit time.')) }}
            </p>
        </FrameCard>

        <!-- ==================================== filters ================== -->
        <FrameCard :title="t('c_system.public_records.filter_label', 'Filter the public record')">
            <form class="pr-filters" role="search" @submit.prevent="applyFilters">
                <div class="field">
                    <label class="field-label" for="pr-search">{{ t('c_system.public_records.search_record', 'Search the record') }}</label>
                    <input
                        id="pr-search"
                        v-model="q"
                        class="field-input"
                        type="search"
                        :placeholder="t('c_system.public_records.search_placeholder', 'Search title or author')"
                        @change="applyFilters"
                    />
                </div>
                <!-- W-0440: a typed legislature search (prefix, at most 20 matches) replaces the
                     planet-wide dropdown; the active legislature keeps its name from the server. -->
                <div class="field">
                    <label class="field-label" for="pr-legislature">{{ t('c_system.public_records.legislature_label', 'Legislature') }}</label>
                    <input
                        id="pr-legislature"
                        v-model="legislatureQuery"
                        class="field-input"
                        type="search"
                        list="public-records-legislatures"
                        :placeholder="t('c_system.public_records.legislature_placeholder', 'Legislature name')"
                        autocomplete="off"
                        @input="searchLegislatures"
                        @change="pickLegislature"
                    />
                    <datalist id="public-records-legislatures">
                        <option v-for="l in legislatureOptions" :key="l.id" :value="l.name" />
                    </datalist>
                </div>
            </form>
            <div v-if="activeLegislatureName" class="civ-actions frame-card-foot">
                <CivicChip tone="info" icon="search">{{ activeLegislatureName }}</CivicChip>
                <Btn variant="ghost" size="sm" @click="clearLegislature">{{ t('c_system.public_records.clear', 'clear') }}</Btn>
            </div>
            <fieldset class="pr-kinds frame-card-foot">
                <legend class="civ-note">{{ t('c_system.public_records.kind_eyebrow', 'Kind') }}</legend>
                <div class="civ-actions">
                    <ChipToggle
                        v-for="kind in filters.kinds"
                        :key="kind"
                        :pressed="activeKinds.includes(kind)"
                        @update:pressed="toggleKind(kind)"
                    >{{ KIND_LABELS[kind] ?? KIND_LABELS.other }}</ChipToggle>
                </div>
            </fieldset>
            <div class="civ-actions frame-card-foot">
                <Btn variant="secondary" size="sm" @click="applyFilters">{{ t('c_civic_frame.rc_pr_apply') }}</Btn>
                <Btn variant="ghost" size="sm" :disabled="!hasFilters" @click="clearFilters">{{ t('c_system.public_records.clear_filters', 'Clear filters') }}</Btn>
            </div>
        </FrameCard>

        <!-- ==================================== the feed ================= -->
        <FrameCard :title="t('c_system.public_records.record_title', 'The record')">
            <p class="civ-note">{{ t('c_system.public_records.stored_utc', 'stored as UTC · shown in your timezone') }}</p>

            <ul v-if="records.data.length" class="frame-list" aria-live="polite">
                <li v-for="(record, i) in records.data" :key="record.seq ?? `linked-${i}`">
                    <div class="frame-row pr-row">
                        <span class="frame-row-main">
                            <span class="pr-kind"><CivicChip tone="muted" icon="file-text">{{ KIND_LABELS[record.kind] ?? KIND_LABELS.other }}</CivicChip>
                                <span v-if="record.seq !== null" class="civ-note" data-no-i18n>#{{ localeFmt.number(record.seq) }}</span></span>
                            <Link v-if="record.seq !== null" :href="`/records/${record.seq}`" class="frame-row-t">{{ record.title }}</Link>
                            <span v-else class="frame-row-t">{{ record.title }}</span>
                            <span class="frame-row-s">
                                {{ record.actor_display }}
                                <template v-if="record.jurisdiction?.name"> · {{ record.jurisdiction.name }}</template>
                                <template v-if="viaChip(record.via)"> {{ t('c_system.public_records.via_label', '· via {chip}', { named: { chip: viaChip(record.via) } }) }}</template>
                                · {{ dateOf(record.published_at) }}
                                <template v-if="record.source"> · {{ t('c_personal.wbx_from_node', { node: record.source.name }) }}</template>
                                <template v-if="record.subject?.href"> · <Link :href="record.subject.href" class="prose-link">{{ record.subject.label }}</Link></template>
                                <template v-else-if="record.subject"> · {{ record.subject.label }}</template>
                            </span>
                            <span v-if="record.supersedes" class="frame-row-s">
                                {{ t('c_system.public_records.supersedes', 'supersedes') }} <span data-no-i18n>#{{ localeFmt.number(record.supersedes.seq) }}</span>{{ t('c_system.public_records.supersedes_note', '. Corrections append, never edit; both entries stay visible.') }}
                            </span>
                        </span>
                        <span class="frame-row-end civ-actions">
                            <CivicChip v-if="record.translations.total > 0" :tone="translationChip(record.translations).tone" :icon="translationChip(record.translations).icon">
                                {{ translationChip(record.translations).label }}
                            </CivicChip>
                            <!-- Lane record-translation (W-0705): the full record, in the reader's language where this node translates it. -->
                            <Link v-if="record.seq !== null" class="btn btn--secondary btn--sm" :href="`/records/${record.seq}`">{{ t('c_personal.rtr_read_link') }}</Link>
                            <Link
                                v-if="record.audit_seq !== null"
                                class="btn btn--ghost btn--sm"
                                :href="`/system/audit-chain?seq=${record.audit_seq}`"
                                :title="t('c_system.public_records.sealed_title', 'sealed into the audit chain at commit')"
                            >{{ t('c_system.public_records.sealed_audit', 'sealed · audit') }} <span data-no-i18n>#{{ record.audit_seq }}</span></Link>
                        </span>
                    </div>
                </li>
            </ul>
            <EmptyState v-else icon="file-text"
                :title="t('c_system.public_records.no_records', 'No records match')"
                :body="hasFilters ? t('c_civic_frame.rc_pr_empty_filtered') : t('c_civic_frame.rc_pr_empty')">
                <Btn v-if="hasFilters" variant="secondary" size="sm" @click="clearFilters">{{ t('c_system.public_records.clear_filters', 'Clear filters') }}</Btn>
            </EmptyState>

            <div v-if="records.next_cursor" class="civ-actions frame-card-foot">
                <Btn variant="secondary" size="sm" @click="loadOlder">{{ t('c_system.public_records.older_entries', 'Older entries →') }}</Btn>
                <span class="civ-note">{{ t('c_civic_frame.rc_pr_cursor') }}</span>
            </div>
        </FrameCard>

        <!-- ==================================== composer ================= -->
        <FormCard
            v-if="can.statement && formMeta('F-LEG-006')"
            :form="formMeta('F-LEG-006')"
            :inertia-form="statement"
            :submit-label="t('c_system.public_records.submit_label', 'Submit to the public record')"
            @submit="submitStatement"
        >
            <Field v-if="composer.legislatures.length > 1" :label="t('c_system.public_records.field_chamber', 'Chamber')" :error="statement.errors.legislature_id">
                <template #control="{ id }">
                    <select :id="id" v-model="statement.legislature_id" class="select">
                        <option v-for="l in composer.legislatures" :key="l.id" :value="l.id">{{ l.name }}</option>
                    </select>
                </template>
            </Field>
            <Field
                :label="t('c_system.public_records.field_attach', 'Attach to')"
                :hint="t('c_system.public_records.field_attach_hint', 'Statements attach to the bill, session, or vote they explain. Readers see them in context.')"
                :error="statement.errors.subject_type"
            >
                <template #control="{ id }">
                    <select :id="id" v-model="statement.subject" class="select">
                        <option value="general">{{ t('c_system.public_records.subject_general', 'General record (no attachment)') }}</option>
                        <option v-for="s in composer.subjects" :key="`${s.type}:${s.id}`" :value="`${s.type}:${s.id}`">
                            {{ s.label }}
                        </option>
                    </select>
                </template>
            </Field>
            <Field
                :label="t('c_system.public_records.field_statement', 'Statement')"
                :hint="t('c_system.public_records.field_statement_hint', 'Once submitted, a statement can be superseded but never edited or withdrawn.')"
                :error="statement.errors.body ?? statement.errors.constitution"
                required
            >
                <template #control="{ id, invalid, describedBy }">
                    <textarea
                        :id="id"
                        v-model="statement.body"
                        class="field-input"
                        rows="4"
                        :placeholder="t('c_system.public_records.statement_placeholder', 'Your statement, explanation, or position, published verbatim and permanently.')"
                        :aria-invalid="invalid ? 'true' : undefined"
                        :aria-describedby="describedBy"
                    ></textarea>
                </template>
            </Field>
            <p class="civ-note">{{ t('c_civic_frame.rc_pr_composer_note') }}</p>
        </FormCard>
        <FrameCard v-else :title="t('c_civic_frame.rc_pr_statement_title')">
            <p class="civ-note">{{ t('c_civic_frame.rc_pr_statement_who') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.pr-filters { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); }
.pr-filters .field-input { inline-size: 100%; }
.pr-kinds { border: 0; margin-inline: 0; padding: 0; min-inline-size: 0; }
.pr-kind { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.pr-row { flex-wrap: wrap; align-items: flex-start; }
.pr-row .frame-row-main { flex: 1 1 18rem; min-inline-size: 0; overflow-wrap: anywhere; }
.pr-row .frame-row-end { flex-wrap: wrap; }
</style>
