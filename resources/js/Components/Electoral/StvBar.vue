<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Electoral/StvBar — one candidate bar of an STV tally (.stv-cand family).
 * PHASE_B_DESIGN_frontend.md §A.4. The unit StvRound composes; also used
 * standalone by the RankedBallot live aggregate, the VacancyCountback
 * re-run panel, and the Results RCV variant.
 *
 * The .stv-track is aria-hidden — the NUMBER is the accessible datum; the
 * one-per-list visually-hidden "Droop quota {quota}" sibling is
 * parent-rendered, not per bar.
 *
 * Deviations from the §A.4 prop table (both required for mockup-faithful
 * DOM): `quota` is nullable — transfer-breakdown rows in the mockup carry
 * no quota mark; `arrow` prefixes "→ " on transfer rows (the mockup bakes
 * the arrow into the name cell).
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import TagChip from '@/Components/Ui/TagChip.vue';
import Hint from '@/Components/Ui/Hint.vue'; // lane F29-W3: the one hint, shown on hover, focus and tap

const { t } = useI18n();

const props = defineProps({
    name: { type: String, required: true },
    /** null → renders "not counted" (struck countback member). */
    votes: { type: Number, default: null },
    /** null → no quota mark (transfer-breakdown rows). */
    quota: { type: Number, default: null },
    /** Bar max; convention quota × 1.35 (mockup SCALE). */
    scale: { type: Number, required: true },
    /** → .stv-cand--elected + .stv-fill--elected. */
    elected: { type: Boolean, default: false },
    /** → .stv-cand--eliminated (line-through). */
    eliminated: { type: Boolean, default: false },
    /** → .stv-fill--transfer (gold; breakdown rows). */
    transferFill: { type: Boolean, default: false },
    /** Appends TagChip 'write-in'. */
    writeIn: { type: Boolean, default: false },
    /** Candidate profile link (ellipsis rule .stv-cand-name a). */
    href: { type: String, default: null },
    /** e.g. 'r16' elected-round chip (StatusBadge success). */
    badge: { type: String, default: null },
    /** Countback chips: 'removed from the count' | 'reaches quota' | … */
    chips: { type: Array, default: () => [] },
    /** e.g. 'Droop quota 41,239'. */
    quotaTitle: { type: String, default: null },
    /** "→ " name prefix (transfer-breakdown rows). */
    arrow: { type: Boolean, default: false },
});

const fillPct = computed(() => {
    if (props.votes === null || props.scale <= 0) return null;
    const pct = (props.votes / props.scale) * 100;
    /* Mockup transfer rows floor at 2% so tiny Gregory values stay visible. */
    return Math.min(100, props.transferFill ? Math.max(2, pct) : pct);
});
const quotaPct = computed(() =>
    props.quota === null || props.scale <= 0
        ? null
        : Math.min(100, (props.quota / props.scale) * 100),
);

const displayVotes = computed(() =>
    props.votes === null ? t('c_plainwords.not_counted') : localeFmt.number(Math.round(props.votes)),
);
/* Display rounds; the exact (≤ 3dp Gregory) value rides in the title. */
const votesTitle = computed(() =>
    props.votes !== null && props.votes !== Math.round(props.votes)
        ? String(props.votes)
        : null,
);

/* A round badge code ('r16') reads "Round 16"; any other badge shows as given. */
const badgeText = computed(() => {
    const m = props.badge ? props.badge.match(/^r(\d+)$/) : null;
    return m ? t('c_institution_components.stv_round.round_n', 'Round {n}', { named: { n: m[1] } }) : props.badge;
});

const linkTitle = computed(() => {
    const electedRound = props.elected && props.badge ? props.badge.match(/^r(\d+)$/) : null;
    const tip = electedRound
        ? t('c_institution_components.stv_bar.elected_in_round', 'elected in round {n}', { named: { n: electedRound[1] } })
        : props.votes !== null
          ? t('c_institution_components.stv_bar.votes', '{n} vote | {n} votes', { named: { n: localeFmt.number(Math.round(props.votes)) } })
          : null;
    return tip
        ? t('c_institution_components.stv_bar.link_title_tip', '{name}: open public profile · {tip}', { named: { name: props.name, tip } })
        : t('c_institution_components.stv_bar.link_title', '{name}: open public profile', { named: { name: props.name } });
});
</script>

<template>
    <div
        class="stv-cand"
        :class="{ 'stv-cand--elected': elected, 'stv-cand--eliminated': eliminated }"
    >
        <span class="stv-cand-name">
            <template v-if="arrow">→ </template>
            <Link v-if="href" :href="href" :title="linkTitle">{{ name }}</Link>
            <template v-else>{{ name }}</template>
            {{ ' ' }}
            <TagChip v-if="writeIn">{{ t('c_institution_components.stv_bar.write_in', 'write-in') }}</TagChip>
            <StatusBadge
                v-if="badge"
                tone="success"
                icon="check"
                class="sb-badge"
            >{{ badgeText }}</StatusBadge>
            <TagChip v-for="chip in chips" :key="chip">{{ chip }}</TagChip>
        </span>
        <span class="stv-track" aria-hidden="true">
            <span
                v-if="fillPct !== null"
                class="stv-fill"
                :class="{ 'stv-fill--elected': elected, 'stv-fill--transfer': transferFill }"
                :style="{ 'inline-size': `${fillPct.toFixed(1)}%` }"
            ></span>
            <span
                v-if="quotaPct !== null"
                class="stv-quota-mark"
                :style="{ 'inset-inline-start': `${quotaPct.toFixed(1)}%` }"
                :title="quotaTitle || undefined"
                :aria-label="quotaTitle || undefined"
            ></span>
        </span>
        <span class="stv-votes"><Hint v-if="votesTitle || quotaTitle" :text="[votesTitle, quotaTitle].filter(Boolean).join('. ')">{{ displayVotes }}</Hint><template v-else>{{ displayVotes }}</template></span>
    </div>
</template>

<style scoped>
.sb-badge { margin-inline-start: var(--space-1); }
</style>
