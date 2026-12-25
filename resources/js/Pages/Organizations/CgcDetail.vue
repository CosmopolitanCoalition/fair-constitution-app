<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Organizations/CgcDetail — FE-D9 (PHASE_D_DESIGN_frontend.md §B.8; surface
 * organizations/cgc-detail).
 *
 * The Common Good Corporation detail: charter (legislature creates) +
 * oversight (executive oversees) with the identical-regulation HardenedChip,
 * the current board summary and roster, and the public-domain IP register — a
 * DataTable whose status column carries one value (public_domain) plus an
 * add-asset FormCard with NO status field at all (the absence of the
 * affordance is the UI statement of irreversibility; the engine enforces it
 * regardless · Art. III §5).
 *
 * CONSTITUTIONAL POSTURE — pure renderer: worker_seats / composition_valid
 * come from the boards row; the IP register status is always public_domain.
 * Nothing here is computed.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import Icon from '@/Components/Ui/Icon.vue';
import LifecycleTracker from '@/Components/Ui/LifecycleTracker.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import BoardStrip from '@/Components/Organizations/BoardStrip.vue';
import { tail } from '@/lib/joinText.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t, te } = useI18n();
/* A stored word in plain words: a catalogue word when one exists, else the word with spaces. Never a raw code. */
const plain = (group, v) => {
    if (v === null || v === undefined || v === '') return noneWord();
    const key = 'c_orgspace_gov.' + group + '_' + v;
    if (typeof te === 'function' && te(key)) return t(key);
    const s = String(v).replaceAll('_', ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
};
/* The form each act files under (the shared form card used to set it). */
const withForm = (id) => (data) => ({ ...data, form_id: id });

const props = defineProps({
    surface: { type: Object, required: true },
    organization: { type: Object, required: true },
    charter: { type: Object, default: null },
    oversight: { type: Object, default: null },
    codet: { type: Object, default: null },
    board: { type: Object, default: null },
    ipRegister: { type: Array, default: () => [] },
    actionsDeepLinks: { type: Object, default: () => ({}) },
    conversions: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ registerIp: false, requestRemoval: false }) },
    urls: { type: Object, default: () => ({}) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* The IP register form has NO status field — public_domain is the only
   representable value; the engine + DB triggers enforce it regardless. */
const ipForm = useForm({ asset: '', kind: '', description: '' });
const ipKinds = [
    'software', 'patentable_invention', 'copyrightable_work',
    'design', 'data', 'process', 'other',
];

/* The conversion lifecycle (org_conversions) — rendered when one exists. */
const conversionStages = [
    t('c_institutions.cgc_detail.stage_proposed', 'Proposed'),
    t('c_institutions.cgc_detail.stage_voted', 'Voted'),
    t('c_institutions.cgc_detail.stage_compensation', 'Compensation'),
    t('c_institutions.cgc_detail.stage_converting', 'Converting'),
    t('c_institutions.cgc_detail.stage_completed', 'Completed'),
];
/* The stage of a conversion by its position, so the match holds in every language. */
const STATUS_TO_STAGE = { proposed: 0, voted: 1, compensation_pending: 2, converting: 3, completed: 4, abandoned: 0 };
const conversionStage = (status) => conversionStages[STATUS_TO_STAGE[status] ?? 0];

function ipKindLabel(kind) {
    return plain('ip', kind);
}

function submitIp() {
    if (!props.urls.ipRegister) return;
    ipForm.transform(withForm('F-LEG-019')).post(props.urls.ipRegister, {
        preserveScroll: true,
        onSuccess: () => ipForm.reset(),
    });
}

/* F-EXE-003 — a CGC governor is removed through its overseeing executive and
   creating legislature (IO-7). Only a seated principal of the overseeing
   executive sees this form; the service is the real wall. */
const removal = useForm({ board_seat_id: '', grounds: '' });

/* Removal runs against a currently SEATED governor seat only. */
const removableSeats = computed(() =>
    (props.board?.seats ?? []).filter((s) => s.seat_class === 'governor' && s.status === 'seated'),
);

const removalDisabledReason = computed(() => {
    if (props.organization.status !== 'active') {
        return t('c_institutions.cgc_detail.removal_not_active', 'This corporation is not active. Its governors cannot be removed.');
    }
    if (!removableSeats.value.length) {
        return t('c_institutions.cgc_detail.removal_no_governor', 'There is no seated governor to file a removal against.');
    }
    return null;
});

function submitRemoval() {
    if (!props.urls.governorRemovals) return;
    removal.transform(withForm('F-EXE-003')).post(props.urls.governorRemovals, {
        preserveScroll: true,
        onSuccess: () => removal.reset(),
    });
}
</script>

<template>
    <div class="frame-page">
        <OrganizationNav :organization="{ ...organization, is_cgc: true }" current="overview" :intro="t('c_orgspace_gov.cgc_intro')" />

        <p v-if="flashStatus" class="og-note og-note--ok" role="status"><Icon name="check" size="sm" />{{ flashStatus }}</p>
        <p v-if="constitutionError" class="og-note og-note--warn" role="alert"><Icon name="alert-triangle" size="sm" />{{ constitutionError }}</p>

        <p class="og-chips">
            <span class="frame-chip frame-chip--info"><Icon name="landmark" size="sm" />{{ t('c_orgspace_gov.cgc_kind') }}</span>
            <span class="frame-chip" :class="organization.status === 'active' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="organization.status === 'active' ? 'check' : 'minus'" size="sm" />{{ plain('status', organization.status) }}</span>
            <span class="frame-chip frame-chip--muted"><Icon name="users" size="sm" />{{ t('c_orgspace_gov.workers_n', { n: localeFmt.number(organization.worker_count) }) }}</span>
        </p>

        <div class="frame-grid">
            <!-- ========================================= charter ======= -->
            <FrameCard :title="t('c_institutions.cgc_detail.charter_title', 'Charter')">
                <p v-if="charter?.purpose" class="og-text">{{ charter.purpose }}</p>
                <p v-else class="og-muted og-first">{{ t('c_institutions.cgc_detail.no_charter_purpose', 'No charter purpose recorded.') }}</p>
                <p class="og-muted">
                    <template v-if="charter?.act">{{ t('c_institutions.cgc_detail.chartered_by', 'chartered by') }} <Link :href="charter.act.href">{{ charter.act.act_number ?? t('c_institutions.cgc_detail.creation_act', 'creation act') }}</Link></template>
                    <template v-else>{{ t('c_orgspace_gov.chartered_by_act') }}</template>
                    <template v-if="charter?.effective_at"> {{ t('c_institutions.cgc_detail.effective', { date: charter.effective_at }) }}</template>
                </p>
                <p class="og-muted">{{ t('c_institutions.cgc_detail.charter_gloss', 'The legislature creates; the executive oversees · Art. III §5.') }}</p>
            </FrameCard>

            <!-- ========================================= oversight ===== -->
            <FrameCard :title="t('c_institutions.cgc_detail.oversight_title', 'Oversight')">
                <p v-if="oversight" class="og-text">
                    {{ t('c_institutions.cgc_detail.overseen_by', 'Overseen by') }}
                    <Link :href="oversight.executive.href">{{ oversight.executive.name }}</Link><template v-if="oversight.department">{{ t('c_institutions.cgc_detail.through_sep', ', through') }}
                    <Link :href="oversight.department.href">{{ oversight.department.name }}</Link></template>.
                    <template v-if="oversight.reporting_interval">{{ t('c_institutions.cgc_detail.reports_every', { n: oversight.reporting_interval }) }}</template>
                </p>
                <EmptyState v-else icon="landmark" :title="t('c_institutions.cgc_detail.no_oversight', 'No overseeing executive assigned yet.')" />
                <p class="og-chips"><span class="frame-chip frame-chip--info"><Icon name="scale" size="sm" />{{ t('c_institutions.cgc_detail.same_regulation_chip', 'Same regulation as private organizations') }}</span></p>
                <p class="og-muted">{{ t('c_orgspace_gov.same_regulation') }}</p>
            </FrameCard>
        </div>

        <!-- ============================================= board ======== -->
        <FrameCard :title="t('c_institutions.cgc_detail.board_title', 'Board')" :more="`/organizations/${organization.id}/board-elections`" :more-label="t('c_institution_components.organization_nav.board', 'Board & elections')">
            <dl v-if="codet" class="og-stats">
                <div><dt>{{ t('c_institutions.cgc_detail.appointed_seats', 'Appointed governor seats') }}</dt><dd class="frame-big">{{ codet.ownerSeats }}</dd></div>
                <div><dt>{{ t('c_institutions.cgc_detail.worker_seats_required', 'Worker seats required') }}</dt><dd class="frame-big">{{ codet.workerSeats }}</dd></div>
            </dl>
            <div v-if="board" class="og-scroll">
                <BoardStrip :seats="board.seats" :composition-valid="board.compositionValid" :required-worker-seats="board.requiredWorkerSeats" />
            </div>
            <EmptyState v-else icon="users" :title="t('c_institutions.cgc_detail.no_board', 'No board constituted yet.')" />
            <div class="frame-card-foot">
                <Link :href="`/organizations/co-determination?org=${organization.id}`" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.how_worker_rep') }}</Link>
            </div>
        </FrameCard>

        <!-- ================================ remove a governor ========= -->
        <FrameCard v-if="can.requestRemoval" :title="t('c_institutions.cgc_detail.remove_governor_title', 'Remove a governor')">
            <p class="og-text">
                {{ t('c_institutions.cgc_detail.removal_gloss_before', "A governor is removed through this corporation's overseeing executive: the creating legislature decides by an") }} <strong>{{ t('c_institutions.cgc_detail.removal_gloss_strong', 'ordinary majority of all serving members') }}</strong>{{ t('c_institutions.cgc_detail.removal_gloss_after', ': hiring and firing, never the supermajority machinery.') }}
            </p>
            <form class="og-form" novalidate @submit.prevent="submitRemoval">
                <input type="hidden" name="form_id" value="F-EXE-003" />
                <label for="cgc-governor">{{ t('c_institutions.cgc_detail.governor_label', 'Governor') }}</label>
                <select id="cgc-governor" v-model="removal.board_seat_id" class="select" aria-describedby="cgc-governor-hint" :aria-invalid="removal.errors.board_seat_id ? 'true' : undefined">
                    <option value="" disabled>{{ t('c_institutions.cgc_detail.select_governor', 'Select a seated governor…') }}</option>
                    <option v-for="seat in removableSeats" :key="seat.id" :value="seat.id">
                        {{ seat.holder?.name ?? t('c_institutions.cgc_detail.seat_fallback', 'Seat') }}{{ tail(t('c_institutions.cgc_detail.appointed_governor_suffix', '(appointed governor)')) }}
                    </option>
                </select>
                <p id="cgc-governor-hint" class="og-muted">{{ t('c_institutions.cgc_detail.governor_hint', 'Removal runs against a currently seated governor of this corporation.') }}</p>
                <p v-if="removal.errors.board_seat_id" class="og-err" role="alert">{{ removal.errors.board_seat_id }}</p>
                <label for="cgc-grounds">{{ t('c_institutions.cgc_detail.grounds_label', 'Grounds') }}</label>
                <textarea id="cgc-grounds" v-model="removal.grounds" class="input" rows="4" maxlength="20000" aria-describedby="cgc-grounds-hint" :aria-invalid="removal.errors.grounds ? 'true' : undefined"></textarea>
                <p id="cgc-grounds-hint" class="og-muted">{{ t('c_institutions.cgc_detail.grounds_hint', 'A good-faith statement about competence or ethics. It is published when you file it.') }}</p>
                <p v-if="removal.errors.grounds" class="og-err" role="alert">{{ removal.errors.grounds }}</p>
                <p class="og-muted">{{ t('c_institutions.cgc_detail.removal_cite', 'Opens a vote in the creating legislature requiring an ordinary majority of all serving members · Art. III §5.') }}</p>
                <p v-if="removalDisabledReason" class="og-note og-note--info" role="status"><Icon name="info" size="sm" /><span><strong>{{ t('c_institutions.cgc_detail.removal_unavailable_title', 'Removal is not available.') }}</strong> {{ removalDisabledReason }}</span></p>
                <div><button type="submit" class="btn btn--primary" :disabled="!!removalDisabledReason || removal.processing">{{ removal.processing ? t('c_institutions.cgc_detail.filing', 'Filing…') : t('c_institutions.cgc_detail.request_removal', 'Request removal') }}</button></div>
            </form>
        </FrameCard>

        <!-- ================================ public-domain works ======= -->
        <FrameCard :title="t('c_institutions.cgc_detail.ip_title', 'Public-domain intellectual property register')">
            <p class="og-chips"><span class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_institutions.cgc_detail.ip_chip', 'Every work is public domain from the moment of creation') }}</span></p>
            <p class="og-muted">{{ t('c_orgspace_gov.ip_cite') }}</p>
            <ul v-if="ipRegister.length" class="frame-list">
                <li v-for="(row, i) in ipRegister" :key="row.id ?? i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.asset }}</span>
                        <span class="frame-row-s">{{ ipKindLabel(row.kind) }}<template v-if="row.published_at"> · {{ t('c_orgspace_gov.published_on', { at: row.published_at }) }}</template></span>
                    </span>
                    <span class="frame-row-end"><span class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_orgspace_gov.public_domain') }}</span></span>
                </li>
            </ul>
            <EmptyState v-else icon="globe" :title="t('c_institutions.cgc_detail.no_works_title', 'No works registered yet.')" :body="t('c_orgspace_gov.no_works_body')" />

            <!-- Dedicate a work. There is no status field: public domain is the only value. -->
            <form v-if="can.registerIp" class="og-form" novalidate @submit.prevent="submitIp">
                <h3>{{ t('c_institutions.cgc_detail.dedicate_submit', 'Dedicate to the public domain') }}</h3>
                <input type="hidden" name="form_id" value="F-LEG-019" />
                <label for="cgc-asset">{{ t('c_institutions.cgc_detail.asset_label', 'Asset') }}</label>
                <input id="cgc-asset" v-model="ipForm.asset" class="input" type="text" required :aria-invalid="ipForm.errors.asset ? 'true' : undefined" />
                <p v-if="ipForm.errors.asset" class="og-err" role="alert">{{ ipForm.errors.asset }}</p>
                <label for="cgc-kind">{{ t('c_institutions.cgc_detail.kind_label', 'Kind') }}</label>
                <select id="cgc-kind" v-model="ipForm.kind" class="select" required :aria-invalid="ipForm.errors.kind ? 'true' : undefined">
                    <option value="" disabled>{{ t('c_institutions.cgc_detail.select_kind', 'Select a kind…') }}</option>
                    <option v-for="k in ipKinds" :key="k" :value="k">{{ ipKindLabel(k) }}</option>
                </select>
                <p v-if="ipForm.errors.kind" class="og-err" role="alert">{{ ipForm.errors.kind }}</p>
                <label for="cgc-description">{{ t('c_institutions.cgc_detail.description_label', 'Description') }}</label>
                <textarea id="cgc-description" v-model="ipForm.description" class="input" rows="3" aria-describedby="cgc-description-hint"></textarea>
                <p id="cgc-description-hint" class="og-muted">{{ t('c_institutions.cgc_detail.description_hint', 'Describe the work being dedicated. A public-domain dedication cannot be revoked.') }}</p>
                <p v-if="ipForm.errors.description" class="og-err" role="alert">{{ ipForm.errors.description }}</p>
                <div><button type="submit" class="btn btn--primary" :disabled="ipForm.processing">{{ ipForm.processing ? t('c_institutions.cgc_detail.dedicating', 'Dedicating…') : t('c_institutions.cgc_detail.dedicate_submit', 'Dedicate to the public domain') }}</button></div>
            </form>
        </FrameCard>

        <!-- ================== reorganization / sale / dissolution ======= -->
        <FrameCard :title="t('c_institutions.cgc_detail.reorg_title', 'Reorganization, sale, and dissolution')">
            <p class="og-text">{{ t('c_institutions.cgc_detail.reorg_body', 'Only the legislature may reorganize, sell, or dissolve this public corporation. Its existing works remain public domain after a sale.') }}</p>
            <div v-if="actionsDeepLinks.reorganize" class="frame-card-foot">
                <Link :href="actionsDeepLinks.reorganize" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.intro_cgc_bill') }}</Link>
            </div>
            <template v-if="conversions.length">
                <h3>{{ t('c_orgspace_gov.conversion_history') }}</h3>
                <div v-for="(conversion, i) in conversions" :key="i" class="og-inset">
                    <p class="og-text">{{ plain('direction', conversion.direction) }} · {{ plain('via', conversion.via) }}</p>
                    <div class="og-scroll"><LifecycleTracker :stages="conversionStages" :current="conversionStage(conversion.status)" /></div>
                </div>
            </template>
        </FrameCard>

        <p class="og-muted og-about">{{ t('c_orgspace_gov.cgc_about') }}</p>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="organization" :item-id="organization.id" :item-title="organization.name" />
    </div>
</template>

<style scoped>
.og-first { margin-block-start: 0; }
.og-text { margin: 0 0 var(--space-2); overflow-wrap: anywhere; }
.og-muted { margin: var(--space-2) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-about { max-inline-size: 46rem; }
.og-err { margin: var(--space-1) 0 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--gov-border-strong); overflow-wrap: anywhere; }
.og-note--ok { border-color: var(--status-success); background: color-mix(in oklch, var(--status-success) 14%, var(--gov-surface)); color: var(--status-success-fg, var(--gov-fg)); }
.og-note--warn { border-color: var(--status-warning); background: color-mix(in oklch, var(--status-warning) 14%, var(--gov-surface)); color: var(--status-warning-fg, var(--gov-fg)); }
.og-note--info { border-color: var(--status-info); background: color-mix(in oklch, var(--status-info) 12%, var(--gov-surface)); color: var(--status-info-fg, var(--gov-fg)); }
.og-chips { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin: 0; }
.og-stats { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-6, 2rem); margin: 0 0 var(--space-2); }
.og-stats > div { min-inline-size: 7rem; }
.og-stats dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.og-stats dd { margin: 0; }
.og-scroll { overflow-x: auto; max-inline-size: 100%; }
.og-inset { margin-block-start: var(--space-2); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); min-inline-size: 0; }
h3 { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-base); }
.og-form { display: grid; gap: var(--space-2); margin-block-start: var(--space-3); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); max-inline-size: 36rem; }
.og-form h3 { margin: 0; }
.og-form .input, .og-form .select { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-chip { white-space: normal; }
</style>
