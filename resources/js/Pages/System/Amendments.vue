<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * System/Amendments — mockups-v3-wiring Phase 2 (design contract:
 * mockups/v3/system/amendments.html).
 *
 * READ-ONLY BY DESIGN — the two doors the constitution changes through:
 * door one is the LIVE F-LEG-031 setting_changes ledger (append-only,
 * newest first); door two is the hardened layer (changes only by a public
 * release passing every constitutional check).
 *
 * "Try a proposed value" is a client-side pre-vote hint against the shipped
 * bounds; the authoritative check runs server-side when the bill is filed.
 */
import { tail } from '@/lib/joinText.js';
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { settingLabel } from '@/lib/referenceLabels.js';
import { listText } from '@/lib/listText.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** Current resolved amendable values at the instance root: {key, value, bounds, basis, enacted_by}. */
    settings: { type: Array, default: () => [] },
    /** The latest 50 setting_changes rows, newest first. */
    changes: { type: Array, default: () => [] },
});

const HARDENED_RULES = computed(() => [
    t('c_system.amendments.rule_voting', 'Proportional voting with the Droop quota, never first-past-the-post or plurality'),
    t('c_system.amendments.rule_quorum', 'Quorum & supermajority counted against all serving members'),
    t('c_system.amendments.rule_districts', 'Districts of 5 to 9 seats. A chamber above 9 subdivides into districts; the chamber total itself has no ceiling'),
    t('c_system.amendments.rule_secrecy', 'Ballot secrecy: identity cryptographically separated'),
    t('c_system.amendments.rule_residency', 'Voting & candidacy: residency only, no other requirements'),
    t('c_system.amendments.rule_cgc_ip', 'Common-good-corporation intellectual property perpetually public domain'),
]);

const RATIFICATION_ROWS = computed(() => [
    {
        change: t('c_system.amendments.ratify_within_change', 'Amendable setting within bounds'),
        threshold: t('c_system.amendments.ratify_within_threshold', 'Valid legislative act (majority or supermajority per the setting)'),
        basis: t('c_system.amendments.ratify_within_basis', 'Amendable setting change'),
    },
    {
        change: t('c_system.amendments.ratify_article_change', 'Amend additional constitutional articles'),
        threshold: t('c_system.amendments.ratify_article_threshold', 'Supermajority of constituent jurisdictions, or supermajority of the legislature where no constituents exist'),
        basis: t('c_system.amendments.ratify_article_basis', 'Constitutional amendment'),
    },
    {
        change: t('c_system.amendments.ratify_hardened_change', 'Hardened-layer change'),
        threshold: t('c_system.amendments.ratify_hardened_threshold', 'A public software release with every constitutional check passing'),
        basis: t('c_system.amendments.ratify_hardened_basis', 'Hardened-layer release'),
    },
]);

/* A setting reads as its plain name, never its storage key. */
const settingName = (key) => settingLabel(key, { translate: (k, fallback) => t(k, fallback) });

function dateOf(iso) {
    return iso ? localeFmt.date(new Date(iso)) : noneWord();
}

function valueOf(value) {
    if (value === null || value === undefined) return noneWord();
    if (typeof value === 'boolean') return value ? t('c_civic_frame.rc_am_yes') : t('c_civic_frame.rc_am_no');
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

/** A human range label for a bounds object: an allowed set, or a min–max span. */
function rangeLabel(bounds) {
    if (!bounds) return t('c_system.amendments.range_none', 'no bounded range');
    if (Array.isArray(bounds.allowed)) {
        return t('c_system.amendments.range_one_of', 'one of {list}', {
            list: listText(bounds.allowed.map((v) => valueOf(v))),
        });
    }
    if (bounds.min !== undefined && bounds.max !== undefined) {
        return `${bounds.min} – ${bounds.max}`;
    }
    return noneWord();
}

// ── "Try a proposed value" — a CLIENT-SIDE pre-vote hint against the shipped
// bounds. The authoritative check runs server-side in the PROTECTED validator
// when the F-LEG-031 bill is filed; this never enacts anything.
const checkable = computed(() => props.settings.filter((s) => s.bounds));
const selectedKey = ref(checkable.value[0]?.key ?? '');
const proposed = ref('');

const selectedSetting = computed(
    () => props.settings.find((s) => s.key === selectedKey.value) ?? null,
);

const checkResult = computed(() => {
    const s = selectedSetting.value;
    const raw = proposed.value.trim();
    if (!s || !s.bounds || raw === '') return null;

    const b = s.bounds;
    if (Array.isArray(b.allowed)) {
        const ok = b.allowed.some((v) => String(v) === raw);
        return {
            ok,
            message: ok
                ? t('c_system.amendments.check_allowed', '“{value}” is an allowed value.', { named: { value: raw } })
                : t('c_system.amendments.check_not_allowed', '“{value}” is not in the allowed set ({set}).', { named: {
                    value: raw,
                    set: listText(b.allowed.map((v) => valueOf(v))),
                } }),
        };
    }

    const n = Number(raw);
    if (Number.isNaN(n)) {
        return {
            ok: false,
            message: t('c_system.amendments.check_not_number', '“{value}” is not a number. This setting takes {range}.', { named: {
                value: raw,
                range: rangeLabel(b),
            } }),
        };
    }
    const ok = n >= b.min && n <= b.max;
    return {
        ok,
        message: ok
            ? t('c_system.amendments.check_in_range', '{value} is within the hardened range ({min} to {max}).', { named: {
                value: n,
                min: b.min,
                max: b.max,
            } })
            : t('c_system.amendments.check_out_range', '{value} is out of range. The engine would refuse it pre-vote (allowed {min} to {max}).', { named: {
                value: n,
                min: b.min,
                max: b.max,
            } }),
    };
});
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>
            {{ t('c_system.amendments.intro', 'The constitution changes through exactly two doors. The settings it leaves open move by ordinary legislative acts, inside locked bounds. The locked core itself (the hardened layer) moves only by a new release of the software, made in the open with every constitutional check passing publicly. Nothing changes silently, and nothing changes any other way.') }}
        </template>
        <template #actions>
            <a href="https://cosmopolitancoalition.org/cosmopolitan-template/" class="btn btn--ghost" rel="noopener">{{ t('c_civic_frame.rc_am_template') }}</a>
            <Link href="/legislature/settings" class="btn btn--ghost">{{ t('c_system.amendments.settings_register_link', 'settings register') }}</Link>
        </template>
        <template #about>
            <p>
                {{ t('c_system.amendments.about', 'This screen shows the two ways the constitution can change. The settings door runs through the amendable setting change and the ordinary bill flow, and every change is sealed in the audit chain. Amendable settings are scoped per jurisdiction; ratification climbs the nesting chain through constituent supermajorities. In engineering terms, the hardened layer is a set of protected files guarded by the constitutional test suite. A release deploys only when the full suite passes.') }}
            </p>
            <p>
                {{ t('c_system.amendments.floor_gloss', 'Supermajority, glossed: the share of every seated member (vacant seats still count in the denominator until refilled), so absence can never lower the bar.') }}
            </p>
        </template>

        <!-- ============================ current values =================== -->
        <FrameCard :title="t('c_system.amendments.current_title', 'Current amendable values')">
            <p class="civ-note">{{ t('c_civic_frame.rc_am_current_note') }}</p>

            <ul v-if="settings.length" class="frame-list frame-card-foot">
                <li v-for="s in settings" :key="s.key">
                    <div class="frame-row am-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ settingName(s.key) }}</span>
                            <span class="frame-row-s">{{ t('c_civic_frame.rc_am_range', { range: rangeLabel(s.bounds) }) }}<template v-if="s.basis"> · <span data-no-i18n>{{ s.basis }}</span></template></span>
                            <span class="frame-row-s">
                                <template v-if="s.enacted_by">
                                    <Link v-if="s.enacted_by.href" :href="s.enacted_by.href" class="prose-link">{{ s.enacted_by.act_number ?? t('c_civic_frame.rc_am_act') }}</Link>
                                    <span v-else>{{ s.enacted_by.act_number ?? t('c_civic_frame.rc_am_act') }}</span>
                                    · <span data-no-i18n>{{ dateOf(s.enacted_by.effective_at) }}</span>
                                </template>
                                <template v-else>{{ t('c_system.amendments.founding_value', 'founding value, unamended') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end am-value" data-no-i18n>{{ valueOf(s.value) }}</span>
                    </div>
                </li>
            </ul>
            <EmptyState v-else icon="sliders" :title="t('c_system.amendments.no_settings', 'No amendable settings resolved yet.')" />

            <!-- ==================== try a proposed value ================= -->
            <div v-if="checkable.length" class="civ-form frame-card-foot">
                <h3 class="am-sub">{{ t('c_system.amendments.try_title', 'Try a proposed value') }}</h3>
                <p class="civ-note">{{ t('c_system.amendments.try_body', 'A pre-vote hint only. The engine runs the same bounds check server-side when the amendment bill is filed. This screen enacts nothing.') }}</p>
                <div class="am-check">
                    <div class="field">
                        <label class="field-label" for="am-setting">{{ t('c_system.amendments.field_setting', 'Setting') }}</label>
                        <select id="am-setting" v-model="selectedKey" class="select">
                            <option v-for="s in checkable" :key="s.key" :value="s.key">{{ settingName(s.key) }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label class="field-label" for="am-proposed">{{ t('c_system.amendments.field_proposed', 'Proposed value') }}</label>
                        <input id="am-proposed" v-model="proposed" class="field-input" type="text" :placeholder="rangeLabel(selectedSetting?.bounds)" />
                    </div>
                </div>
                <p v-if="checkResult" role="status">
                    <CivicChip :tone="checkResult.ok ? 'ok' : 'bad'">{{ checkResult.ok ? t('c_civic_frame.rc_am_check_ok') : t('c_civic_frame.rc_am_check_bad') }}</CivicChip>
                    {{ checkResult.message }}
                </p>
            </div>
        </FrameCard>

        <div class="civ-split">
            <!-- ================================ door one ================== -->
            <FrameCard :title="t('c_system.amendments.door_one_title', 'Door one: amendable variables')">
                <p class="civ-note">
                    {{ t('c_system.amendments.door_one_body', 'Settings the constitution leaves to each jurisdiction, changed by a valid legislative act (an amendable setting change) through the ordinary bill flow. The engine blocks out-of-range values before the vote is even scheduled. Every applied change lands here, on the live ledger, appended, never edited.') }}
                </p>
                <h3 class="am-sub frame-card-foot">{{ t('c_system.amendments.ledger_caption', 'Applied amendable-setting changes, newest first') }}</h3>
                <ul v-if="changes.length" class="frame-list">
                    <li v-for="row in changes" :key="row.id">
                        <div class="frame-row am-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ settingName(row.setting_key) }}</span>
                                <span class="frame-row-s"><span data-no-i18n>{{ valueOf(row.old_value) }} → {{ valueOf(row.new_value) }}</span> · {{ row.where }} · <span data-no-i18n>{{ dateOf(row.applied_at) }}</span></span>
                            </span>
                            <span class="frame-row-end">
                                <Link v-if="row.bill_href" :href="row.bill_href" class="btn btn--ghost btn--sm">{{ row.act_number ?? t('c_civic_frame.rc_am_act') }}</Link>
                                <span v-else-if="row.act_number" class="civ-note" data-no-i18n>{{ row.act_number }}</span>
                            </span>
                        </div>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_system.amendments.no_amendments', 'No amendments yet. Every change will appear here, appended, never edited.')" />
            </FrameCard>

            <!-- ================================ door two ================== -->
            <FrameCard :title="t('c_system.amendments.door_two_title', 'Door two: the hardened layer')">
                <p class="civ-note">
                    {{ t('c_system.amendments.door_two_body_a', 'Mechanics no act, admin panel, or office can touch. A change here is a new release of the software that must pass every automated constitutional check before it ships:') }} <strong>{{ t('c_system.amendments.door_two_body_strong', 'softening exists only through this door') }}</strong>{{ t('c_system.amendments.door_two_body_b', ', in the open, with the change and its checks on the public record.') }}
                </p>
                <ul class="frame-list frame-card-foot">
                    <li v-for="(rule, ri) in HARDENED_RULES" :key="ri">
                        <div class="frame-row">
                            <span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                            <span class="frame-row-main"><span class="frame-row-t">{{ rule }}</span></span>
                        </div>
                    </li>
                </ul>
                <p class="civ-note frame-card-foot">
                    <Link href="/system/audit-chain" class="prose-link">{{ t('c_system.amendments.releases_sealed', 'Releases are sealed in the audit chain') }}</Link>
                </p>
            </FrameCard>
        </div>

        <!-- ==================================== the floor ================ -->
        <FrameCard :title="t('c_system.amendments.floor_title', 'The supermajority floor')">
            <p>
                {{ t('c_system.amendments.floor_body_a', 'The supermajority fraction is amendable, but its definition has a hardened floor: no redefinition may produce a threshold below') }} <strong>{{ t('c_system.amendments.floor_majority_plus', 'majority + 1') }}</strong>{{ tail(t('c_system.amendments.floor_body_b', 'of all serving members. The default is two thirds, computed as')) }}
                <code data-no-i18n>ceil(serving_members × 2/3)</code>{{ t('c_system.amendments.floor_body_c', ', against members') }}
                <em>{{ t('c_system.amendments.floor_serving', 'serving') }}</em>{{ t('c_system.amendments.floor_body_d', ', never members present.') }}
            </p>
        </FrameCard>

        <!-- ==================================== ratification ============= -->
        <FrameCard :title="t('c_system.amendments.ratify_title', 'Ratification thresholds')">
            <ul class="frame-list">
                <li v-for="(row, ri) in RATIFICATION_ROWS" :key="ri">
                    <div class="frame-row am-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.change }}</span>
                            <span class="frame-row-s">{{ row.threshold }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip tone="muted" icon="scale">{{ row.basis }}</CivicChip></span>
                    </div>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.am-row { flex-wrap: wrap; align-items: flex-start; }
.am-row .frame-row-main { flex: 1 1 16rem; min-inline-size: 0; overflow-wrap: anywhere; }
.am-value { font-size: var(--text-xl); font-weight: 700; overflow-wrap: anywhere; }
.am-sub { margin: 0; font-size: var(--text-base); }
.am-check { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
</style>
