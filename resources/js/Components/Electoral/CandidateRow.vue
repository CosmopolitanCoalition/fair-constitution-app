<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Electoral/CandidateRow — one standings row on the open ballot
 * (.candidate-row family). PHASE_B_DESIGN_frontend.md §A.2; markup derived
 * from rowHtml() in mockups/electoral/open-ballot.html (lines 167–190).
 *
 * Deliberate delta from the mockup: the mockup adds the viewer's own
 * approval (+1) to the displayed aggregate. Production must NOT — a
 * single-voter live delta on a daily aggregate de-anonymizes the approval
 * (ballot secrecy · Art. II §2). The switch flips; the aggregate holds.
 *
 * `rank` is ALWAYS the full-race rank, never a filtered rank.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ApproveSwitch from '@/Components/Electoral/ApproveSwitch.vue';
import OrgChip from '@/Components/Ui/OrgChip.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import TagChip from '@/Components/Ui/TagChip.vue';

const { t } = useI18n();

const props = defineProps({
    /**
     * { id, name, statement, position_tags: [], incumbent: bool,
     *   profile_href, endorsements: { orgs: [{id,name,type}],
     *   individual_count: int } }
     */
    candidacy: { type: Object, required: true },
    /** Full-race rank (the FinalistLine positions by this). */
    rank: { type: Number, default: null },
    /** Aggregate, daily (approval_standings.approvals_count). */
    approvals: { type: Number, required: true },
    /** approval_standings.delta (signed). */
    delta: { type: Number, default: 0 },
    /** Viewer's own approval (owner-only read of the approvals table). */
    approved: { type: Boolean, default: false },
    /** phase === 'approval' && viewer R-04 in the race. */
    approvable: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
    /**
     * Omission knob (not in the §A.2 prop list, which the grid spec still
     * requires): false = the viewer lacks association in the race
     * jurisdiction → the switch is OMITTED entirely, not just disabled
     * (browsing another county's race). `approvable=false` with the switch
     * shown = phase closed → disabled with the title reason.
     */
    showSwitch: { type: Boolean, default: true },
});

const emit = defineEmits(['toggle-approve']);

const orgs = computed(() => props.candidacy.endorsements?.orgs ?? []);
const individualCount = computed(() => props.candidacy.endorsements?.individual_count ?? 0);
const noEndorsements = computed(() => orgs.value.length === 0 && individualCount.value === 0);
const tags = computed(() => props.candidacy.position_tags ?? []);

const linkTitle = computed(() =>
    t('c_institution_components.candidate_row.link_title', '{name}: open public profile · {standing} · {approvals} approval | {name}: open public profile · {standing} · {approvals} approvals', { named: {
        name: props.candidacy.name,
        standing:
            props.rank === null
                ? t('c_institution_components.candidate_row.awaiting_ranking_low', 'awaiting daily ranking')
                : t('c_institution_components.candidate_row.rank_n', 'rank {rank}', { named: { rank: props.rank } }),
        approvals: localeFmt.number(props.approvals), count: localeFmt.number(props.approvals),
    } }),
);
</script>

<template>
    <div class="candidate-row" :data-rank="rank">
        <ApproveSwitch
            v-if="showSwitch"
            :pressed="approved"
            :candidate-name="candidacy.name + (candidacy.profile_reference ? t('c_institution_components.candidate_row.public_profile_suffix', ', public profile {handle}', { named: { handle: candidacy.public_handle || candidacy.profile_reference } }) : '')"
            :disabled="!approvable"
            :busy="busy"
            @update:pressed="(next) => emit('toggle-approve', candidacy.id, next)"
        />
        <!-- keep .candidate-main in grid column 2 when the switch is omitted -->
        <span v-else aria-hidden="true"></span>

        <div class="candidate-main">
            <span class="citation cr-rank">{{ rank === null ? t('c_institution_components.candidate_row.awaiting_ranking', 'Awaiting daily ranking') : `#${rank}` }}</span>
            <Link class="candidate-name" :href="candidacy.profile_href" :title="linkTitle">{{
                candidacy.name
            }}</Link>
            {{ ' ' }}
            <Link v-if="candidacy.profile_reference" class="citation cr-ref" :href="candidacy.profile_href"
                :title="t('c_institution_components.candidate_row.reference_title', 'Public candidacy reference: {reference}', { named: { reference: candidacy.profile_reference } })"
                :aria-label="t('c_institution_components.candidate_row.profile_aria', 'Open {name}’s candidate profile, reference {reference}', { named: { name: candidacy.name, reference: candidacy.profile_reference } })">
                {{ candidacy.public_handle || t('c_plainwords.profile_short', { ref: candidacy.profile_reference.slice(-12) }) }}
            </Link>
            <StatusBadge v-if="candidacy.incumbent" tone="neutral">{{ t('c_institution_components.candidate_row.incumbent', 'incumbent') }}</StatusBadge>
            <span
                v-if="candidacy.statement"
                class="cc-small cr-statement"
            >{{ candidacy.statement }}</span>
            <span class="candidate-meta">
                <OrgChip
                    v-for="org in orgs"
                    :key="org.id"
                    :name="org.name"
                    :org-type="org.type"
                    class="cr-org"
                />
                <TagChip v-if="individualCount">{{ t('c_institution_components.candidate_row.individual_endorsements', '{n} individual endorsement | {n} individual endorsements', { named: { n: individualCount } }) }}</TagChip>
                <!-- zero-endorsement candidates are first-class -->
                <TagChip v-if="noEndorsements">{{ t('c_institution_components.candidate_row.no_endorsements', 'no endorsements') }}</TagChip>
                <TagChip v-for="tag in tags" :key="tag">{{ tag }}</TagChip>
                <slot name="meta" />
            </span>
        </div>

        <div class="standing">
            <span class="standing-approvals">{{ rank === null ? '' : localeFmt.number(approvals) }}</span>
            <span v-if="rank === null" class="standing-delta">{{ t('c_institution_components.candidate_row.first_count_pending', 'First daily count pending') }}</span>
            <span v-else-if="delta > 0" class="standing-delta standing-delta--up">{{ t('c_institution_components.candidate_row.delta_up', '▲ {n} since yesterday', { named: { n: delta } }) }}</span>
            <span v-else-if="delta < 0" class="standing-delta standing-delta--down">{{ t('c_institution_components.candidate_row.delta_down', '▼ {n} since yesterday', { named: { n: Math.abs(delta) } }) }}</span>
            <span v-else class="standing-delta standing-delta--flat">{{ t('c_institution_components.candidate_row.delta_steady', '= steady') }}<span class="visually-hidden">{{ t('c_institution_components.candidate_row.delta_steady_sr', ' since yesterday') }}</span></span>
        </div>
    </div>
</template>

<style scoped>
.cr-rank { margin-inline-end: var(--space-2); }
.cr-ref { margin-inline: var(--space-2); }
.cr-statement { display: block; color: var(--gov-fg-muted); }
.cr-org { padding-block: 0; font-size: var(--text-xs); }
</style>
