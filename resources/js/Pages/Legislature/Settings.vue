<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Settings — the rules this legislature can change by law, in the one
 * frame (lane R4b).
 *
 * One row per setting: its name, value now, the limits no law can cross, where the
 * value comes from, and "Propose a change" at the row end for a seated member. The
 * civil and judicial terms move together and show as one row. The proposal panel
 * checks the value live (POST /legislatures/{l}/bills/validate) and files the
 * setting-change bill (POST /legislatures/{l}/settings/amend) or opens the full bill
 * form. Nothing changes here: a value changes only when the bill becomes law.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import { settingLabel } from '@/lib/referenceLabels.js';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    settings: { type: Array, required: true },
    lockstepKeys: { type: Array, default: () => [] },
    hardenedFloor: { type: Object, required: true },
    changes: { type: Array, default: () => [] },
    change_pages: { type: Object, default: () => ({ previous: null, next: null, first: '' }) },
    can: { type: Object, default: () => ({ propose: false }) },
});

const page = usePage();
const { t } = useI18n();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const name = (key) => settingLabel(key, { translate: (k, fallback) => t(k, fallback) });

function displayValue(setting) {
    if (setting.value === null || setting.value === undefined) return t('c_civic_leg.st_default');
    if (typeof setting.value === 'boolean') return setting.value ? t('c_civic_leg.st_yes') : t('c_civic_leg.st_no');
    return String(setting.value);
}

function boundsLine(setting) {
    if (!setting.bounds) return t('c_civic_leg.bl_bounds_engine');
    if (setting.bounds.allowed) return t('c_civic_leg.bl_bounds_allowed', { list: listText([].concat(setting.bounds.allowed)) });
    return t('c_civic_leg.bl_bounds_range', { min: setting.bounds.min, max: setting.bounds.max });
}

/* Where the value comes from, in words. */
function provenance(setting) {
    if (setting.enacted_by) {
        return t('c_civic_leg.st_set_by', { act: setting.enacted_by.act_number, date: localeFmt.date(new Date(setting.enacted_by.effective_at)) });
    }
    if (setting.source?.kind === 'inherited' || setting.inherited_from) {
        return t('c_civic_leg.st_from', { name: setting.source?.jurisdiction_name ?? setting.inherited_from?.jurisdiction_name ?? t('c_personal.str_source_parent', 'a parent place') });
    }
    if (setting.source?.kind === 'own') return t('c_personal.str_source_own', 'Own setting');
    return t('c_civic_leg.st_founding');
}

/* The civil and judicial terms show as one joined row. */
const rows = computed(() => {
    const out = [];
    let lockstepDone = false;
    for (const setting of props.settings) {
        if (props.lockstepKeys.includes(setting.key)) {
            if (lockstepDone) continue;
            lockstepDone = true;
            out.push({ key: 'lockstep', joined: props.settings.filter((s) => props.lockstepKeys.includes(s.key)) });
        } else {
            out.push({ key: setting.key, joined: null, setting });
        }
    }
    return out;
});

/* ----------------------------------------- the proposal panel ---------- */
const target = ref(null);
const proposedValue = ref('');
const preflight = ref(null);
let timer = null;
const targetSetting = computed(() => props.settings.find((s) => s.key === target.value) ?? null);

async function propose(key) {
    target.value = key;
    const setting = props.settings.find((s) => s.key === key);
    proposedValue.value = setting?.value ?? '';
    preflight.value = null;
    await nextTick();
    document.getElementById('propose-panel')?.scrollIntoView({ block: 'nearest' });
    document.getElementById('prop-value')?.focus();
}

watch(proposedValue, () => {
    preflight.value = null;
    if (!target.value || proposedValue.value === '') return;
    clearTimeout(timer);
    timer = setTimeout(async () => {
        try {
            const response = await fetch(`/legislatures/${props.legislature.id}/bills/validate`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({ setting_key: target.value, value: proposedValue.value }),
            });
            preflight.value = await response.json();
        } catch {
            preflight.value = null;
        }
    }, 350);
});

const deepLink = computed(() => (target.value ? `/legislatures/${props.legislature.id}/bills?intro=1&setting=${target.value}` : null));
const outOfRange = computed(() => preflight.value !== null && preflight.value.ok === false);

/* File the setting-change bill straight from this page. */
const amendForm = useForm({ setting_key: '', value: '' });
function submitAmendment() {
    if (!target.value || proposedValue.value === '') return;
    amendForm.setting_key = target.value;
    amendForm.value = proposedValue.value;
    amendForm.post(`/legislatures/${props.legislature.id}/settings/amend`, {
        preserveScroll: true,
        onSuccess: () => { preflight.value = null; },
    });
}

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic_leg.st_title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.st_intro') }}</template>
        <template #about>
            <p>{{ t('c_civic_leg.st_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- ============================================== the settings == -->
        <FrameCard :title="t('c_civic_leg.st_list_title')">
            <EmptyState v-if="!rows.length" icon="sliders" :title="t('c_civic_leg.st_empty')" />
            <ul v-else class="frame-list" :aria-label="t('c_legislature_workspace.settings_page.register_caption', 'Amendable constitutional settings')">
                <li v-for="row in rows" :key="row.key" class="frame-row st-row">
                    <!-- The civil and judicial terms: one joined row. -->
                    <template v-if="row.joined">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_civic_leg.st_terms_title') }}</span>
                            <span v-for="s in row.joined" :key="s.key" class="frame-row-s">
                                {{ name(s.key) }}: <strong class="st-value">{{ displayValue(s) }}</strong>
                            </span>
                            <span class="frame-row-s">{{ boundsLine(row.joined[0]) }} · {{ provenance(row.joined[0]) }}</span>
                            <span class="frame-row-s">{{ t('c_civic_leg.st_lockstep') }}</span>
                        </span>
                        <span v-if="can.propose" class="frame-row-end">
                            <Btn v-for="s in row.joined" :key="s.key" variant="secondary" size="sm" :aria-label="t('c_civic_leg.st_propose_aria', { name: name(s.key) })" @click="propose(s.key)">
                                {{ t('c_civic_leg.st_propose_one', { name: name(s.key) }) }}
                            </Btn>
                        </span>
                    </template>
                    <template v-else>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ name(row.setting.key) }}</span>
                            <span class="frame-row-s">{{ t('c_civic_leg.st_value_now') }} <strong class="st-value">{{ displayValue(row.setting) }}</strong></span>
                            <span class="frame-row-s">{{ boundsLine(row.setting) }} · {{ provenance(row.setting) }}</span>
                            <Link v-if="row.setting.enacted_by" :href="row.setting.enacted_by.href" class="frame-row-s st-link">{{ t('c_civic_leg.st_open_act', { act: row.setting.enacted_by.act_number }) }}</Link>
                        </span>
                        <span v-if="can.propose" class="frame-row-end">
                            <Btn variant="secondary" size="sm" :aria-label="t('c_civic_leg.st_propose_aria', { name: name(row.setting.key) })" @click="propose(row.setting.key)">{{ t('c_civic_leg.st_propose') }}</Btn>
                        </span>
                    </template>
                </li>
            </ul>
            <p v-if="!can.propose" class="civ-note frame-card-foot">{{ t('c_civic_leg.st_who_may') }}</p>
        </FrameCard>

        <!-- ======================================= proposal panel ======= -->
        <FrameCard v-if="can.propose" id="propose-panel" :title="t('c_civic_leg.st_propose_title')">
            <EmptyState v-if="!target" icon="sliders" :title="t('c_civic_leg.st_pick_title')" :body="t('c_civic_leg.st_pick_body')" />
            <template v-else>
                <p>
                    {{ t('c_civic_leg.st_changing', { name: name(target) }) }}
                    {{ t('c_civic_leg.st_value_now') }} <strong>{{ targetSetting ? displayValue(targetSetting) : noneWord() }}</strong>
                    <template v-if="targetSetting"> · {{ boundsLine(targetSetting) }}</template>
                </p>
                <div class="civ-form frame-card-foot">
                    <div class="field">
                        <label class="field-label" for="prop-value">{{ t('c_legislature_workspace.settings_page.proposed_value', 'Proposed value') }}</label>
                        <input id="prop-value" v-model="proposedValue" class="field-input st-input" />
                    </div>
                    <p v-if="preflight && preflight.ok" role="status"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.bl_in_range') }}</CivicChip></p>
                    <Banner v-else-if="outOfRange" tone="emergency" :title="t('c_civic_leg.bl_out_of_range')">
                        {{ preflight.message }} {{ t('c_civic_leg.bl_out_of_range_body') }}
                    </Banner>
                    <Banner v-if="constitutionError" tone="emergency" role="alert" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>
                    <div class="civ-actions">
                        <Btn variant="primary" :disabled="outOfRange || amendForm.processing || proposedValue === ''" @click="submitAmendment">
                            {{ t('c_civic_leg.st_file') }}
                        </Btn>
                        <Link v-if="!outOfRange" :href="`${deepLink}`" class="btn btn--secondary">{{ t('c_civic_leg.st_full_bill') }}</Link>
                    </div>
                    <p class="civ-note">{{ t('c_civic_leg.st_after') }}</p>
                </div>
            </template>
        </FrameCard>

        <!-- ======================================== what never changes == -->
        <FrameCard :title="t('c_civic_leg.st_floor_title')">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.st_floor_super') }}</span></span>
                </li>
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.st_floor_method') }}</span></span>
                </li>
                <li class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true"><Icon name="lock" size="sm" /></span>
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_civic_leg.st_floor_range') }}</span></span>
                </li>
            </ul>
        </FrameCard>

        <!-- ======================================= changes history ====== -->
        <FrameCard :title="t('c_civic_leg.st_history_title')">
            <EmptyState v-if="!changes.length" icon="clock" :title="t('c_civic_leg.st_history_empty')" :body="t('c_civic_leg.st_history_empty_body')" />
            <ul v-else class="frame-list" :aria-label="t('c_legislature_workspace.settings_page.history_caption', 'Setting changes: enacting acts')">
                <li v-for="row in changes" :key="row.id" class="frame-row st-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ name(row.setting_key) }}</span>
                        <span class="frame-row-s">{{ t('c_civic_leg.st_change', { from: row.old_value ?? noneWord(), to: row.new_value ?? noneWord() }) }} · {{ fmt(row.applied_at) }}</span>
                        <span class="frame-row-s">{{ t('c_civic_leg.st_clocks') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Link v-if="row.bill_href" :href="row.bill_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.st_open_act', { act: row.act_number ?? noneWord() }) }}</Link>
                        <Link :href="`/system/term-sync?legislature=${legislature.id}`" class="btn btn--ghost btn--sm">{{ t('c_term_sync.title') }}</Link>
                    </span>
                </li>
            </ul>
            <HistoryPager cursor-key="changes_cursor" :pages="change_pages" :only="['changes', 'change_pages']" :first="change_pages.first || `/legislatures/${legislature.id}/settings`" :label="t('c_legislature_workspace.settings_page.history_pages', 'Setting change history pages')" />
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.st-row { align-items: flex-start; }
.st-value { color: var(--gov-fg); font-variant-numeric: tabular-nums; }
.st-link { display: inline-flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); }
.st-input { inline-size: min(100%, 14rem); }
</style>
