<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { noneWord } from '@/lib/emptyValue.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { percentText } from '@/lib/numberText.js';

const { t } = useI18n()

const props = defineProps({
    category:       { type: String, required: true },
    jurisdictionId: { type: String, required: true },
})

const emit = defineEmits(['saved'])

const ADM_LABELS = computed(() => ({
    0: t('c_setup_components.row_detail_panel.adm_0', 'Planet'),
    1: t('c_setup_components.row_detail_panel.adm_1', 'Country'),
    2: t('c_setup_components.row_detail_panel.adm_2', 'State / Province'),
    3: t('c_setup_components.row_detail_panel.adm_3', 'County'),
    4: t('c_setup_components.row_detail_panel.adm_4', 'Municipality'),
    5: t('c_setup_components.row_detail_panel.adm_5', 'Township'),
    6: t('c_setup_components.row_detail_panel.adm_6', 'Neighborhood'),
}))

const DECISION_VALUES = computed(() => ({
    population_gaps: {
        confirmed_zero:    t('c_setup_components.row_detail_panel.pg_confirmed_zero', 'Confirmed zero (genuinely uninhabited)'),
        will_fix_manually: t('c_setup_components.row_detail_panel.pg_will_fix_manually', 'Will fix manually (re-run ETL or edit DB)'),
        unknown:           t('c_setup_components.row_detail_panel.pg_unknown', 'Unknown — leave for later'),
    },
    aggregation_discrepancies: {
        trust_national:   t('c_setup_components.row_detail_panel.ad_trust_national', 'Trust national value (children sum is wrong)'),
        trust_children:   t('c_setup_components.row_detail_panel.ad_trust_children', 'Trust children sum (national value is wrong)'),
        polygon_artifact: t('c_setup_components.row_detail_panel.ad_polygon_artifact', 'Polygon-precision artifact — accept as-is'),
        investigate:      t('c_setup_components.row_detail_panel.ad_investigate', 'Investigate further (not decided yet)'),
    },
    orphans: {
        true_orphan:  t('c_setup_components.row_detail_panel.or_true_orphan', 'Genuinely top-level (no parent expected)'),
        pick_parent:  t('c_setup_components.row_detail_panel.or_pick_parent', 'Chain to a candidate parent (note which one)'),
        delete:       t('c_setup_components.row_detail_panel.or_delete', 'Delete this row'),
        unknown:      t('c_setup_components.row_detail_panel.or_unknown', 'Unknown — leave for later'),
    },
    sovereign_territories: {
        will_load_raster:  t('c_setup_components.row_detail_panel.st_will_load_raster', 'Will load this territory\'s WorldPop raster'),
        treat_as_zero:     t('c_setup_components.row_detail_panel.st_treat_as_zero', 'Treat population as zero (intentional)'),
        flag_for_phase_j:  t('c_setup_components.row_detail_panel.st_flag_for_phase_j', 'Flag for the Phase J auto-loader'),
        unknown:           t('c_setup_components.row_detail_panel.st_unknown', 'Unknown — leave for later'),
    },
}))

const DETAIL_URL = (cat, id) =>
    `/api/setup/wizard/step2/review/${cat}/${id}/detail`
const DECISION_URL = (cat, id) =>
    `/api/setup/wizard/step2/review/${cat}/${id}/decision`

const detail   = ref(null)
const loading  = ref(false)
const error    = ref('')
const decision = ref('')
const note     = ref('')
const saving   = ref(false)
const savedOk  = ref(false)

function fmtInt(n) {
    if (n == null) return noneWord()
    return localeFmt.number(Number(n))
}
function admLabel(lvl) {
    return ADM_LABELS.value[lvl] ?? t('c_setup_components.row_detail_panel.adm_level_n', { lvl })
}
function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? ''
}

const decisionOptions = computed(
    () => DECISION_VALUES.value[props.category] ?? {},
)

async function loadDetail() {
    loading.value = true
    error.value   = ''
    try {
        const res = await fetch(DETAIL_URL(props.category, props.jurisdictionId), {
            credentials: 'same-origin',
            headers:     { 'Accept': 'application/json' },
        })
        if (!res.ok) throw new Error(`HTTP ${res.status}`)
        detail.value = await res.json()
        // Pre-fill decision form from existing decision if any.
        if (detail.value.decision) {
            decision.value = detail.value.decision.decision || ''
            note.value     = detail.value.decision.note || ''
        } else {
            decision.value = ''
            note.value     = ''
        }
    } catch (e) {
        error.value = String(e.message || e)
    } finally {
        loading.value = false
    }
}

async function saveDecision() {
    if (!decision.value) {
        error.value = t('c_setup_components.row_detail_panel.pick_decision', 'Pick a decision before saving.')
        return
    }
    saving.value  = true
    savedOk.value = false
    error.value   = ''
    try {
        const res = await fetch(DECISION_URL(props.category, props.jurisdictionId), {
            method:      'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept':       'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({
                decision: decision.value,
                note:     note.value || null,
            }),
        })
        if (!res.ok) {
            const data = await res.json().catch(() => ({}))
            throw new Error(data.message || `HTTP ${res.status}`)
        }
        const payload = await res.json()
        // Reflect saved state inline
        if (detail.value) detail.value.decision = payload
        savedOk.value = true
        emit('saved', { category: props.category, jurisdictionId: props.jurisdictionId, payload })
    } catch (e) {
        error.value = String(e.message || e)
    } finally {
        saving.value = false
        // Hide the "Saved" tick after a moment so re-saves are obvious
        if (savedOk.value) {
            setTimeout(() => { savedOk.value = false }, 1800)
        }
    }
}

watch(
    () => [props.category, props.jurisdictionId],
    () => loadDetail(),
    { immediate: true },
)
</script>

<template>
    <div class="bg-gov-surface border-s-2 border-blue-500/60 rounded p-3 space-y-3">
        <div v-if="loading" class="text-gov-fg-muted text-xs italic">{{ t('c_setup_components.row_detail_panel.loading_detail', 'Loading detail…') }}</div>
        <div v-if="error && !loading" class="text-status-danger text-xs">{{ error }}</div>

        <template v-if="detail && !loading">
            <!-- ── Population gaps ─────────────────────────────────────────── -->
            <template v-if="category === 'population_gaps'">
                <div class="grid grid-cols-2 gap-2 text-xs font-mono">
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_name', 'Name') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.name }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_iso_level', 'ISO / Level') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.iso_code }} · {{ admLabel(detail.row.adm_level) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_parent', 'Parent') }}</div>
                    <div class="text-gov-fg-strong">
                        {{ detail.row.parent_name || noneWord() }}
                        <span v-if="detail.row.parent_iso" class="text-gov-fg-muted">({{ detail.row.parent_iso }} · {{ admLabel(detail.row.parent_adm_level) }})</span>
                    </div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.row.area_km2) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_source', 'Source') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.source }}</div>
                </div>

                <div v-if="detail.siblings?.length">
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.siblings_at_level', 'Siblings at this level') }}</div>
                    <SortedRows :rows="detail.siblings" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs font-mono">
                        <thead class="text-gov-fg-subtle text-[10px] uppercase">
                            <tr>
                                <SortTh :sort="tableSort" col="name" class="text-start py-1">{{ t('c_setup_components.row_detail_panel.label_name', 'Name') }}</SortTh>
                                <SortTh :sort="tableSort" col="population" class="text-end py-1">{{ t('c_setup_components.row_detail_panel.label_population', 'Population') }}</SortTh>
                                <SortTh :sort="tableSort" col="area_km2" class="text-end py-1">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</SortTh>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in sortedRows" :key="s.id" class="border-t border-gov-border">
                                <td class="py-1 text-gov-fg-strong truncate max-w-[220px]">{{ s.name }}</td>
                                <td class="py-1 text-end" :class="s.population > 0 ? 'text-status-success' : 'text-gov-fg-muted'">{{ fmtInt(s.population) }}</td>
                                <td class="py-1 text-end text-gov-fg-muted">{{ fmtInt(s.area_km2) }}</td>
                            </tr>
                        </tbody>
                    </table></SortedRows>
                </div>
            </template>

            <!-- ── Aggregation discrepancies ─────────────────────────────── -->
            <template v-else-if="category === 'aggregation_discrepancies'">
                <div class="grid grid-cols-2 gap-2 text-xs font-mono">
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_country', 'Country') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.parent.name }} ({{ detail.parent.iso_code }})</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.national_population', 'National population') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.rollup.parent_pop) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.children_sum', 'Children sum') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.rollup.children_sum) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.delta', 'Delta') }}</div>
                    <div :class="(detail.rollup.delta_pct ?? 0) < 0 ? 'text-status-danger' : 'text-status-warning'">
                        {{ fmtInt(detail.rollup.delta) }}
                        <span class="text-gov-fg-subtle">·</span>
                        {{ percentText(detail.rollup.delta_pct) }}
                    </div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.children', 'Children') }}</div>
                    <div class="text-gov-fg-strong">{{ t('c_setup_components.row_detail_panel.children_have_pop', { withPop: detail.rollup.children_with_pop, total: detail.rollup.child_count }) }}</div>
                </div>

                <div>
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.children_largest_first', 'Children (largest first)') }}</div>
                    <div class="bg-gov-surface-2 rounded max-h-60 overflow-y-auto">
                        <SortedRows :rows="detail.children" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs font-mono">
                            <thead class="text-gov-fg-subtle text-[10px] uppercase sticky top-0 bg-gov-surface-2">
                                <tr>
                                    <SortTh :sort="tableSort" col="name" class="text-start py-1 px-2">{{ t('c_setup_components.row_detail_panel.label_name', 'Name') }}</SortTh>
                                    <SortTh :sort="tableSort" col="population" class="text-end py-1 px-2">{{ t('c_setup_components.row_detail_panel.label_population', 'Population') }}</SortTh>
                                    <SortTh :sort="tableSort" col="area_km2" class="text-end py-1 px-2">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</SortTh>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="c in sortedRows" :key="c.id" class="border-t border-gov-border">
                                    <td class="py-1 px-2 text-gov-fg-strong truncate max-w-[220px]">{{ c.name }}</td>
                                    <td class="py-1 px-2 text-end" :class="c.population > 0 ? 'text-status-success' : 'text-status-danger'">{{ fmtInt(c.population) }}</td>
                                    <td class="py-1 px-2 text-end text-gov-fg-muted">{{ fmtInt(c.area_km2) }}</td>
                                </tr>
                            </tbody>
                        </table></SortedRows>
                    </div>
                </div>
            </template>

            <!-- ── Orphans ─────────────────────────────────────────────────── -->
            <template v-else-if="category === 'orphans'">
                <div class="grid grid-cols-2 gap-2 text-xs font-mono">
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_name', 'Name') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.name }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_iso_level', 'ISO / Level') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.iso_code }} · {{ admLabel(detail.row.adm_level) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_population', 'Population') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.row.population) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.row.area_km2) }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_source', 'Source') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.source }}</div>
                </div>

                <div v-if="detail.spatial_candidates?.length">
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.spatial_candidates', 'Spatial overlap candidates (largest overlap first)') }}</div>
                    <div class="space-y-1">
                        <div
                            v-for="c in detail.spatial_candidates"
                            :key="'sp-' + c.id"
                            class="bg-gov-surface-2 border border-gov-border rounded px-2 py-1 text-xs font-mono flex items-center justify-between"
                        >
                            <div class="text-gov-fg-strong truncate">
                                {{ c.name }}
                                <span class="text-gov-fg-muted">· {{ c.iso_code }} · {{ admLabel(c.adm_level) }}</span>
                            </div>
                            <div class="text-status-success/80 whitespace-nowrap">
                                {{ fmtInt(c.overlap_km2) }} {{ t('c_setup_components.row_detail_panel.km2_overlap', 'km² overlap') }}
                            </div>
                        </div>
                    </div>
                </div>
                <div v-else class="text-status-warning/70 text-xs italic">
                    {{ t('c_setup_components.row_detail_panel.no_spatial_candidates', 'No spatial overlap candidates found at lower levels with a matching ISO or sovereign.') }}
                </div>

                <div v-if="detail.centroid_candidates?.length">
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.centroid_candidates', 'Nearest-centroid candidates') }}</div>
                    <div class="space-y-1">
                        <div
                            v-for="c in detail.centroid_candidates"
                            :key="'cn-' + c.id"
                            class="bg-gov-surface-2 border border-gov-border rounded px-2 py-1 text-xs font-mono flex items-center justify-between"
                        >
                            <div class="text-gov-fg-strong truncate">
                                {{ c.name }}
                                <span class="text-gov-fg-muted">· {{ c.iso_code }} · {{ admLabel(c.adm_level) }}</span>
                            </div>
                            <div class="text-status-info/80 whitespace-nowrap">
                                {{ fmtInt(c.distance_km) }} {{ t('c_setup_components.row_detail_panel.km', 'km') }}
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- ── Sovereign-territory candidates ──────────────────────── -->
            <template v-else-if="category === 'sovereign_territories'">
                <div class="grid grid-cols-2 gap-2 text-xs font-mono">
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.territory_name', 'Territory name') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.row.name }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.tagged_under_sovereign', 'Tagged under sovereign') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.sovereign }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.inferred_territory_iso', 'Inferred territory ISO') }}</div>
                    <div class="text-gov-fg-strong">{{ detail.territory_iso }}</div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.children_at_row', 'Children at this row') }}</div>
                    <div class="text-gov-fg-strong">
                        {{ fmtInt(detail.row.child_count) }}
                        <span class="text-gov-fg-muted" v-if="detail.row.children_at_zero != null">
                            {{ t('c_setup_components.row_detail_panel.incl_at_zero', { n: fmtInt(detail.row.children_at_zero) }) }}
                        </span>
                    </div>
                    <div class="text-gov-fg-muted">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</div>
                    <div class="text-gov-fg-strong">{{ fmtInt(detail.row.area_km2) }}</div>
                </div>

                <div class="bg-gov-surface-2 border border-gov-border rounded p-2 text-xs font-mono">
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.worldpop_availability', 'WorldPop raster availability') }}</div>
                    <div v-if="detail.raster_available === true" class="text-status-success">
                        ✓ {{ t('c_setup_components.row_detail_panel.found_at', 'Found at') }} <span class="text-gov-fg-strong">{{ detail.raster_path_hint }}</span>
                    </div>
                    <div v-else-if="detail.raster_available === false" class="text-status-danger">
                        ✗ {{ t('c_setup_components.row_detail_panel.not_found_at', 'Not found at') }} <span class="text-gov-fg-strong">{{ detail.raster_path_hint }}</span>
                    </div>
                    <div v-else class="text-gov-fg-muted italic">
                        {{ t('c_setup_components.row_detail_panel.archive_not_visible', 'Archive not visible from PHP — check manually inside the etl container.') }}
                    </div>
                </div>

                <div v-if="detail.siblings?.length">
                    <div class="text-gov-fg-muted text-[10px] uppercase tracking-wider mb-1">{{ t('c_setup_components.row_detail_panel.siblings_under_sovereign', { sovereign: detail.sovereign }) }}</div>
                    <SortedRows :rows="detail.siblings" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs font-mono">
                        <thead class="text-gov-fg-subtle text-[10px] uppercase">
                            <tr>
                                <SortTh :sort="tableSort" col="name" class="text-start py-1">{{ t('c_setup_components.row_detail_panel.label_name', 'Name') }}</SortTh>
                                <SortTh :sort="tableSort" col="population" class="text-end py-1">{{ t('c_setup_components.row_detail_panel.label_population', 'Population') }}</SortTh>
                                <SortTh :sort="tableSort" col="area_km2" class="text-end py-1">{{ t('c_setup_components.row_detail_panel.label_area_km2', 'Area km²') }}</SortTh>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in sortedRows" :key="s.id" class="border-t border-gov-border">
                                <td class="py-1 text-gov-fg-strong truncate max-w-[220px]">{{ s.name }}</td>
                                <td class="py-1 text-end text-status-success">{{ fmtInt(s.population) }}</td>
                                <td class="py-1 text-end text-gov-fg-muted">{{ fmtInt(s.area_km2) }}</td>
                            </tr>
                        </tbody>
                    </table></SortedRows>
                </div>
            </template>

            <!-- ── Decision form (shared across categories) ────────────── -->
            <div class="border-t border-gov-border pt-3 mt-3 space-y-2">
                <div class="text-gov-fg-strong text-xs font-semibold flex items-center justify-between">
                    <span>{{ t('c_setup_components.row_detail_panel.your_decision', 'Your decision') }}</span>
                    <span
                        v-if="detail.decision"
                        class="text-[10px] font-mono text-gov-fg-muted"
                    >
                        {{ t('c_setup_components.row_detail_panel.last_saved', 'Last saved:') }} {{ localeFmt.dateTime(new Date(detail.decision.updated_at)) }}
                    </span>
                </div>

                <div class="space-y-1">
                    <label
                        v-for="(label, value) in decisionOptions"
                        :key="value"
                        class="flex items-start gap-2 text-xs cursor-pointer hover:bg-gov-surface-2 rounded px-1 py-0.5"
                    >
                        <input
                            type="radio"
                            :value="value"
                            v-model="decision"
                            class="mt-0.5"
                        />
                        <span class="text-gov-fg-strong">{{ label }}</span>
                    </label>
                </div>

                <textarea
                    v-model="note"
                    rows="2"
                    :aria-label="t('c_setup_components.row_detail_panel.note_aria', 'Decision note')"
                    :placeholder="t('c_setup_components.row_detail_panel.note_placeholder', 'Optional note — what did you decide and why?')"
                    class="w-full bg-gov-surface-2 border border-gov-border rounded px-2 py-1 text-xs font-mono text-gov-fg-strong placeholder-gray-600 focus:border-blue-700 focus:outline-none"
                />

                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-mono text-gov-fg-muted">
                        {{ t('c_setup_components.row_detail_panel.no_autofix', 'No autofix — saving records your decision for later review or remediation.') }}
                    </span>
                    <button
                        type="button"
                        @click="saveDecision"
                        :disabled="saving || !decision"
                        class="text-xs px-3 py-1 rounded bg-blue-700 hover:bg-blue-600 disabled:bg-gray-700 disabled:cursor-not-allowed text-white font-semibold"
                    >
                        {{ saving ? t('c_setup_components.row_detail_panel.saving', 'Saving…') : (savedOk ? t('c_setup_components.row_detail_panel.saved', '✓ Saved') : t('c_setup_components.row_detail_panel.save_decision', 'Save decision')) }}
                    </button>
                </div>
            </div>
        </template>
    </div>
</template>
