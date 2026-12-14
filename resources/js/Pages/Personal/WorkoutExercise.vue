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
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { chartPoints } from '@/lib/workoutMode.js';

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
    { key: 'weight', title: t('c_personal.wkt_chart_weight'), unit: t('c_personal.wkt_unit_kg'), ...chartPoints(points.value.map(p => p.top_weight_kg), W, H) },
    { key: 'reps', title: t('c_personal.wkt_chart_reps'), unit: t('c_personal.wkt_unit_reps'), ...chartPoints(points.value.map(p => p.total_reps), W, H) },
]);
const line = c => c.points.map(p => `${p.x},${p.y}`).join(' ');
const setLine = s => [s.reps !== null ? t('c_personal.wkt_reps_n', { n: s.reps }) : '', s.weight_kg !== null ? t('c_personal.wkt_kg_n', { n: s.weight_kg }) : '',
    s.seconds !== null ? t('c_personal.wkt_seconds_n', { n: s.seconds }) : ''].filter(Boolean).join(' · ');
</script>

<template>
    <PageScaffold :title="data?.exercise?.name || t('c_personal.wkt_progress_title')">
        <p v-if="error" class="wkt-error" role="alert">{{ error }}</p>
        <p><a href="/workspace/workouts">{{ t('c_personal.wkt_to_workouts') }}</a></p>
        <template v-if="data">
            <p class="muted">{{ t('c_personal.wkt_progress_window', { n: data.window }) }} {{ t('c_personal.wkt_private') }}</p>
            <p v-if="!points.length" class="muted">{{ t('c_personal.wkt_progress_none') }}</p>
            <div v-else class="wkt-charts">
                <figure v-for="c in charts" :key="c.key" class="app-setting-card wkt-chart">
                    <figcaption><strong>{{ c.title }}</strong></figcaption>
                    <p v-if="!c.points.length" class="muted">{{ t('c_personal.wkt_chart_empty') }}</p>
                    <svg v-else :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="t('c_personal.wkt_chart_label', { what: c.title, min: c.min, max: c.max, unit: c.unit })">
                        <line :x1="0" :y1="H - 1" :x2="W" :y2="H - 1" class="wkt-axis" />
                        <polyline v-if="c.points.length > 1" :points="line(c)" class="wkt-line" fill="none" />
                        <circle v-for="p in c.points" :key="p.i" :cx="p.x" :cy="p.y" r="4" class="wkt-dot">
                            <title>{{ when(points[p.i].date) }}: {{ p.v }} {{ c.unit }}</title>
                        </circle>
                    </svg>
                    <p v-if="c.points.length" class="muted">{{ t('c_personal.wkt_chart_range', { min: c.min, max: c.max, unit: c.unit }) }}</p>
                </figure>
            </div>
            <section v-if="points.length" class="app-setting-card" aria-labelledby="wkt-by-date">
                <h2 id="wkt-by-date">{{ t('c_personal.wkt_by_date') }}</h2>
                <ul class="ws-list">
                    <li v-for="p in newestFirst" :key="p.session_id">
                        <strong>{{ when(p.date) }}</strong> · {{ p.day_name }}
                        <span v-if="p.top_weight_kg !== null"> · {{ t('c_personal.wkt_top_weight', { n: p.top_weight_kg }) }}</span>
                        · {{ t('c_personal.wkt_total_reps', { n: p.total_reps }) }}
                        <ol class="wkt-sets">
                            <li v-for="(s, i) in p.sets" :key="i">{{ t('c_personal.wkt_set_n', { n: s.set_number }) }}<span v-if="setLine(s)"> · {{ setLine(s) }}</span></li>
                        </ol>
                    </li>
                </ul>
            </section>
            <button v-if="data.more" type="button" class="btn btn--secondary" :disabled="busy" @click="load(data.next_window)">{{ t('c_personal.wkt_more') }}</button>
        </template>
    </PageScaffold>
</template>

<style scoped>
.wkt-charts { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); }
.wkt-chart { margin: 0; }
.wkt-chart svg { width: 100%; height: auto; max-height: 14rem; }
.wkt-axis { stroke: var(--gov-border-strong, currentColor); stroke-width: 1; }
.wkt-line { stroke: var(--gov-primary, currentColor); stroke-width: 2.5; }
.wkt-dot { fill: var(--gov-primary, currentColor); }
.wkt-sets { margin: 0.25rem 0 0.5rem 1.25rem; }
.wkt-error { font-weight: 700; }
</style>
