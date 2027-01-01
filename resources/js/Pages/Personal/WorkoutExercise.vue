<script setup>
/**
 * Lane workout-mode (W-0630). The progress of the signed-in person on one exercise.
 *
 * A list and two small charts show the heaviest weight and the total repetitions by date, from
 * the person's own sets. The read covers the newest sessions only. "Show older sessions" widens
 * the window step by step. The charts are drawn here as plain SVG. The list holds every number
 * the charts show, so a screen reader reads the same facts.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { chartPoints } from '@/lib/workoutMode.js';
import { isImperial, weightShown } from '@/lib/units.js';

const props = defineProps({ exercise_id: { type: String, required: true } });
const { t, locale } = useI18n();
const data = ref(null), error = ref(''), busy = ref(false);
const W = 320, H = 120;

async function load(sessions = null) {
    busy.value = true; error.value = '';
    try {
        const q = sessions ? `?sessions=${encodeURIComponent(sessions)}` : '';
        const r = await fetch(`/workspace/workouts/exercises/${encodeURIComponent(props.exercise_id)}/progress${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.wkt_failed'));
        data.value = j;
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
onMounted(() => load());

const points = computed(() => data.value?.points || []);
const newestFirst = computed(() => [...points.value].reverse());
const when = s => {
    // The node gives "2026-12-28 10:00:00" with or without a short zone. The date part is read when the rest does not parse.
    const text = String(s || '').replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00');
    const v = Date.parse(text);
    return Number.isFinite(v) ? new Date(v).toLocaleDateString(locale.value || undefined) : String(s || '').slice(0, 10);
};
const charts = computed(() => [
    { key: 'weight', title: t('c_personal.wkt_chart_weight'), unit: isImperial() ? t('c_personal.wkt_unit_lb') : t('c_personal.wkt_unit_kg'), ...chartPoints(points.value.map(p => weightShown(p.top_weight_kg)), W, H) },
    { key: 'reps', title: t('c_personal.wkt_chart_reps'), unit: t('c_personal.wkt_unit_reps'), ...chartPoints(points.value.map(p => p.total_reps), W, H) },
]);
const line = c => c.points.map(p => `${p.x},${p.y}`).join(' ');
const kgText = kg => (isImperial() ? t('c_personal.wkt_lb_n', { n: weightShown(kg) }) : t('c_personal.wkt_kg_n', { n: kg }));
const topText = kg => (isImperial() ? t('c_personal.wkt_top_weight_lb', { n: weightShown(kg) }) : t('c_personal.wkt_top_weight', { n: kg }));
const setLine = s => [s.reps !== null ? t('c_personal.wkt_reps_n', { n: s.reps }) : '', s.weight_kg !== null ? kgText(s.weight_kg) : '',
    s.seconds !== null ? t('c_personal.wkt_seconds_n', { n: s.seconds }) : ''].filter(Boolean).join(' · ');
</script>

<template>
    <MePage :title="data?.exercise?.name || t('c_personal.wkt_progress_title')">
        <template #intro>{{ data ? t('c_personal.wkt_progress_window', { n: data.window }) + ' ' + t('c_personal.wkt_private') : t('c_me_workouts.progress_intro') }}</template>
        <template #actions>
            <a href="/workspace/workouts" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.wkt_to_workouts') }}</a>
            <a href="/workspace/workouts/live" class="btn btn--secondary btn--sm"><Icon name="play" size="sm" />{{ t('c_personal.wkt_open_mode') }}</a>
        </template>

        <p v-if="error" class="field-error" role="alert"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!data && busy" class="muted" role="status">{{ t('c_me_workouts.loading') }}</p>

        <template v-if="data">
            <EmptyState v-if="!points.length" icon="bar-chart" :title="t('c_me_workouts.progress_none_title')" :body="t('c_personal.wkt_progress_none')">
                <a href="/workspace/workouts/live" class="btn btn--ghost btn--sm">{{ t('c_personal.wkt_open_mode') }}</a>
            </EmptyState>
            <div v-else class="frame-grid">
                <section v-for="c in charts" :key="c.key" class="frame-card" :aria-labelledby="'wx-chart-' + c.key">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bar-chart" size="sm" /></span><h2 :id="'wx-chart-' + c.key">{{ c.title }}</h2></div>
                    <EmptyState v-if="!c.points.length" icon="bar-chart" :title="t('c_personal.wkt_chart_empty')" />
                    <template v-else>
                        <svg class="wx-chart" :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="t('c_personal.wkt_chart_label', { what: c.title, min: c.min, max: c.max, unit: c.unit })">
                            <line :x1="0" :y1="H - 1" :x2="W" :y2="H - 1" class="wx-axis" />
                            <polyline v-if="c.points.length > 1" :points="line(c)" class="wx-line" fill="none" />
                            <circle v-for="p in c.points" :key="p.i" :cx="p.x" :cy="p.y" r="4" class="wx-dot">
                                <title>{{ when(points[p.i].date) }}: {{ p.v }} {{ c.unit }}</title>
                            </circle>
                        </svg>
                        <p class="frame-row-s">{{ t('c_personal.wkt_chart_range', { min: c.min, max: c.max, unit: c.unit }) }}</p>
                    </template>
                </section>
            </div>

            <section v-if="points.length" class="frame-card" aria-labelledby="wx-by-date">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="wx-by-date">{{ t('c_personal.wkt_by_date') }}</h2></div>
                <ul class="frame-list">
                    <li v-for="p in newestFirst" :key="p.session_id" class="frame-row wx-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ when(p.date) }} · {{ p.day_name }}</span>
                            <span class="frame-row-s"><template v-if="p.top_weight_kg !== null">{{ topText(p.top_weight_kg) }} · </template>{{ t('c_personal.wkt_total_reps', { n: p.total_reps }) }}</span>
                            <ol class="wx-sets">
                                <li v-for="(s, i) in p.sets" :key="i">{{ t('c_personal.wkt_set_n', { n: s.set_number }) }}<template v-if="setLine(s)"> · {{ setLine(s) }}</template></li>
                            </ol>
                        </span>
                    </li>
                </ul>
                <div v-if="data.more" class="frame-card-foot">
                    <Btn variant="secondary" :disabled="busy" @click="load(data.next_window)"><Icon name="clock" size="sm" />{{ t('c_personal.wkt_more') }}</Btn>
                </div>
            </section>
        </template>
    </MePage>
</template>

<style scoped>
.wx-chart { inline-size: 100%; block-size: auto; max-block-size: 14rem; }
.wx-axis { stroke: var(--gov-border); stroke-width: 1; }
.wx-line { stroke: var(--gov-gold); stroke-width: 2.5; }
.wx-dot { fill: var(--gov-gold); }
.wx-row { align-items: flex-start; }
.wx-sets { margin: var(--space-1) 0 0; padding-inline-start: var(--space-5); color: var(--gov-fg-muted); font-size: var(--text-sm); }
</style>
