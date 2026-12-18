<script setup>
/**
 * Lane cuts-formats (W-0636). The cut page of one content project.
 *
 * Pick a master, play it, set the range by typing times or with the buttons "From here" and
 * "To here", pick the shape (a clip, a vertical or square variant, or a short of 60 seconds at
 * most) and the crop position, then queue the cut. The media worker makes it step by step.
 * Each cut plays here with its caption files, which were cut to the same range.
 *
 * Two zones: the master with its player and range (the thing), and the cut controls (shape, crop,
 * queue). One column on a narrow screen. Every control is a button or a field: no drag.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import ContentJobList from '@/Components/Media/ContentJobList.vue';
import { languageName } from '@/lib/messageLanguage.js';
import { csrfFetch } from '@/lib/csrf';
import { MWK_OPEN } from '@/lib/mediaWorker';
import { CROP_WORDS, CUT_SHAPES, SHORT_FRAMES, cutCropValue, cutFormatTime, cutKindFor, cutParseTime, cutRangeProblem } from '@/lib/cuts';

const props = defineProps({ project: Object, items: Array, kinds: Array, limits: Object });
const { t, locale } = useI18n();
const p = ref({ ...props.project });
const items = ref([...(props.items || [])]);
const busy = ref(false), error = ref(''), notice = ref('');
const player = ref(null);
let timer = null;

const base = computed(() => `/workspace/content/${p.value.id}`);
const masters = computed(() => items.value.filter(i => i.kind === 'master'));
const cuts = computed(() => items.value.filter(i => i.kind === 'cut').slice().reverse());
const captionsOf = id => items.value.filter(i => (i.kind === 'captions' || i.kind === 'translated_captions') && i.source_item_id === id);
const known = computed(() => new Set((props.kinds || []).map(k => k.kind)));
const shapes = computed(() => CUT_SHAPES.filter(s => known.value.has(s.kind)));
const limits = computed(() => props.limits || { short_max: 60, min: 0.5 });
const shapeOptions = computed(() => shapes.value.map(s => ({
    value: s.shape,
    label: `${t(`c_personal.cut_shape_${s.shape}`)}. ${t(`c_personal.cut_shape_${s.shape}_hint`, { max: limits.value.short_max })}`,
})));
const cutJobs = computed(() => (p.value.jobs || []).filter(j => String(j.kind).startsWith('cut_')));
const openJobs = computed(() => cutJobs.value.some(j => MWK_OPEN.includes(j.state)));

const masterId = ref(masters.value[0]?.id || '');
const master = computed(() => masters.value.find(m => m.id === masterId.value) || null);
const startText = ref('0:00'), endText = ref('');
const shape = ref('clip');
const frame = ref('vertical');
const cropWord = ref('centre');
const cropNumber = ref('50');

const start = computed(() => cutParseTime(startText.value));
const end = computed(() => cutParseTime(endText.value));
const length = computed(() => master.value?.facts?.seconds ?? null);
const crops = computed(() => {
    const s = CUT_SHAPES.find(x => x.shape === shape.value);
    return !!s?.crops && !(shape.value === 'short' && frame.value === 'original');
});
const problem = computed(() => cutRangeProblem(start.value, end.value, shape.value, length.value, limits.value));
const problemText = computed(() => problem.value === null ? '' : t(`c_personal.${problem.value}`, {
    length: cutFormatTime(length.value), max: limits.value.short_max,
}));
const span = computed(() => (start.value !== null && end.value !== null && end.value > start.value) ? end.value - start.value : null);
const crop = computed(() => cutCropValue(cropWord.value, cropNumber.value));

// A new master starts the range again: from the start to its end, when its length is known.
watch(masterId, () => {
    startText.value = '0:00';
    endText.value = length.value !== null ? cutFormatTime(length.value) : '';
}, { immediate: true });

const fileUrl = i => `${base.value}/items/${i.id}/file`;
const captionUrl = c => `${base.value}/items/${c.id}/captions.vtt`;
const shapeName = f => (f?.cut ? t(`c_personal.cut_shape_${String(f.cut).replace('cut_', '')}`) : '');
// A caption track is named by its language in words, never by its code.
const trackLabel = c => (c.lang ? languageName(c.lang, locale.value) : t('c_personal.cut_captions'));

function fromHere() { if (player.value) startText.value = cutFormatTime(player.value.currentTime); }
function toHere() { if (player.value) endText.value = cutFormatTime(player.value.currentTime); }
function playFrom() {
    if (player.value && start.value !== null) { player.value.currentTime = start.value; player.value.play?.(); }
}

async function reload() {
    try {
        const r = await fetch(`${base.value}/data`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        const fresh = (await r.json()).project;
        p.value = { ...p.value, jobs: fresh.jobs, worker_on: fresh.worker_on, has_folder: fresh.has_folder };
        // The cut page needs the facts of the items, which the project data does not carry. A new
        // finished item means the page is read again.
        const ids = new Set(items.value.map(i => i.id));
        if ((fresh.items || []).some(i => ['cut', 'captions', 'translated_captions', 'master'].includes(i.kind) && !ids.has(i.id))) {
            window.location.reload();
        }
    } catch { /* the next read tries again */ }
}

async function queue() {
    error.value = ''; notice.value = '';
    if (!master.value) { error.value = t('c_personal.cut_pick_master_first'); return; }
    if (problem.value !== null) { error.value = problemText.value; return; }
    if (crops.value && crop.value === null) { error.value = t('c_personal.cut_bad_crop'); return; }
    const input = { item_id: master.value.id, start: start.value, end: end.value };
    if (crops.value) input.crop = crop.value;
    if (shape.value === 'short') input.frame = frame.value;
    busy.value = true;
    try {
        const r = await csrfFetch(`${base.value}/jobs`, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ kind: cutKindFor(shape.value), input }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.project) p.value = { ...p.value, jobs: j.project.jobs, worker_on: j.project.worker_on };
        notice.value = t('c_personal.cut_queued');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const jobAction = async (j, action) => {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/content/jobs/${j.id}/${action}`, { method: 'POST', headers: { Accept: 'application/json' } });
        const body = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(body.message || t('c_personal.failed'));
        await reload();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};

// The page reads the jobs again every few seconds while a cut is not finished.
onMounted(() => { timer = setInterval(() => { if (openJobs.value) reload(); }, 5000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <MePage :title="t('c_personal.cut_title', { name: p.name })">
        <template #intro>{{ t('c_personal.cut_intro') }}</template>
        <template #actions><Link :href="base" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.cut_back_to_project') }}</Link></template>
        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!p.worker_on" role="status" class="frame-notice"><Icon name="power" size="sm" />{{ t('c_personal.cut_worker_off') }}</p>
        <p v-if="!p.can_manage" class="frame-row-s"><span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_me_content.read_only') }}</span> {{ t('c_personal.cut_read_only') }}</p>

        <section v-if="!masters.length" class="frame-card" aria-labelledby="cut-make">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="cut-make">{{ t('c_personal.cut_make_title') }}</h2></div>
            <EmptyState icon="film" :title="t('c_me_content.cuts_no_master_title')" :body="t('c_personal.cut_no_master')">
                <Link :href="base" class="btn btn--ghost btn--sm">{{ t('c_personal.cut_back_to_project') }}</Link>
            </EmptyState>
        </section>

        <div v-else class="cut-zones">
            <section class="frame-card cut-zone-main" aria-labelledby="cut-make">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="cut-make">{{ t('c_personal.cut_make_title') }}</h2></div>
                <div class="me-form cut-form">
                    <Field :label="t('c_personal.cut_master')">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="masterId" class="select" :aria-describedby="describedBy">
                                <option v-for="m in masters" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select>
                        </template>
                    </Field>
                </div>
                <video v-if="master" ref="player" :key="master.id" :aria-label="master.name" controls preload="metadata" playsinline class="cut-player" :src="fileUrl(master)">
                    <track v-for="c in captionsOf(master.id)" :key="c.id" kind="subtitles" :srclang="c.lang || 'und'" :label="trackLabel(c)" :src="captionUrl(c)">
                </video>
                <p v-if="length !== null" class="frame-row-s">{{ t('c_personal.cut_master_length', { length: cutFormatTime(length) }) }}</p>

                <template v-if="p.can_manage">
                    <h3 class="cut-sub">{{ t('c_me_content.cuts_range') }}</h3>
                    <div class="cut-range">
                        <div class="cut-time">
                            <Field :label="t('c_personal.cut_start')" :hint="t('c_personal.cut_time_hint')">
                                <template #control="{ id, describedBy }">
                                    <input :id="id" v-model="startText" class="field-input" type="text" inputmode="decimal" autocomplete="off" :aria-describedby="describedBy">
                                </template>
                            </Field>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="fromHere"><Icon name="flag" size="sm" />{{ t('c_personal.cut_from_here') }}</Btn>
                        </div>
                        <div class="cut-time">
                            <Field :label="t('c_personal.cut_end')" :hint="t('c_personal.cut_time_hint')">
                                <template #control="{ id, describedBy }">
                                    <input :id="id" v-model="endText" class="field-input" type="text" inputmode="decimal" autocomplete="off" :aria-describedby="describedBy">
                                </template>
                            </Field>
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="toHere"><Icon name="flag" size="sm" />{{ t('c_personal.cut_to_here') }}</Btn>
                        </div>
                    </div>
                    <div class="me-seg">
                        <Btn variant="ghost" size="sm" :disabled="start === null" @click="playFrom"><Icon name="play" size="sm" />{{ t('c_personal.cut_play_from_start') }}</Btn>
                    </div>
                    <p v-if="span !== null" class="frame-row-s">{{ t('c_personal.cut_span', { length: cutFormatTime(span) }) }}</p>
                    <p v-if="problemText" role="status" class="frame-notice"><Icon name="alert-triangle" size="sm" />{{ problemText }}</p>
                </template>
            </section>

            <section v-if="p.can_manage" class="frame-card cut-zone-side" aria-labelledby="cut-shape-h">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="cut-shape-h">{{ t('c_me_content.cuts_controls') }}</h2></div>
                <div class="me-form">
                    <fieldset class="cut-fieldset">
                        <legend>{{ t('c_personal.cut_shape') }}</legend>
                        <RadioGroup v-model="shape" name="cut-shape" :label="t('c_personal.cut_shape')" :options="shapeOptions" />
                    </fieldset>

                    <Field v-if="shape === 'short'" :label="t('c_personal.cut_frame')">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="frame" class="select" :aria-describedby="describedBy">
                                <option v-for="f in SHORT_FRAMES" :key="f" :value="f">{{ t(`c_personal.cut_frame_${f}`) }}</option>
                            </select>
                        </template>
                    </Field>

                    <template v-if="crops">
                        <Field :label="t('c_personal.cut_crop')" :hint="t('c_personal.cut_crop_hint')">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="cropWord" class="select" :aria-describedby="describedBy">
                                    <option v-for="w in CROP_WORDS" :key="w" :value="w">{{ t(`c_personal.cut_crop_${w}`) }}</option>
                                    <option value="number">{{ t('c_personal.cut_crop_number') }}</option>
                                </select>
                            </template>
                        </Field>
                        <Field v-if="cropWord === 'number'" :label="t('c_personal.cut_crop_number_label')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="cropNumber" class="field-input" type="number" min="0" max="100" step="1" :aria-describedby="describedBy">
                            </template>
                        </Field>
                    </template>

                    <div><Btn variant="primary" :disabled="busy || p.status !== 'active'" @click="queue"><Icon name="film" size="sm" />{{ t('c_personal.cut_queue') }}</Btn></div>
                    <p v-if="p.status !== 'active'" class="frame-row-s">{{ t('c_personal.cut_archived') }}</p>
                </div>
            </section>
        </div>

        <section class="frame-card" aria-labelledby="cut-jobs">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="cut-jobs">{{ t('c_personal.cut_jobs_title') }}</h2></div>
            <EmptyState v-if="!cutJobs.length" icon="refresh-cw" :title="t('c_personal.cut_no_jobs')" :body="t('c_me_content.cuts_jobs_none_body')" />
            <ContentJobList v-else :jobs="cutJobs" :can-manage="!!p.can_manage" :busy="busy" @action="jobAction" />
        </section>

        <section class="frame-card" aria-labelledby="cut-list">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="play" size="sm" /></span><h2 id="cut-list">{{ t('c_personal.cut_list_title') }}</h2></div>
            <EmptyState v-if="!cuts.length" icon="film" :title="t('c_personal.cut_none')" :body="t('c_me_content.cuts_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="c in cuts" :key="c.id" class="frame-row cut-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ c.name }}</span>
                        <span v-if="c.facts.start !== undefined" class="frame-row-s">{{ t('c_personal.cut_range', { from: cutFormatTime(c.facts.start), to: cutFormatTime(c.facts.end) }) }}</span>
                        <span class="frame-row-s">{{ captionsOf(c.id).length ? t('c_personal.cut_captions_count', { n: captionsOf(c.id).length }) : t('c_personal.cut_no_captions') }}</span>
                    </span>
                    <span v-if="c.facts.cut" class="frame-row-end"><span class="frame-chip"><Icon name="film" size="sm" />{{ shapeName(c.facts) }}</span></span>
                    <video controls preload="none" playsinline class="cut-player cut-wide" :src="fileUrl(c)" :aria-label="c.name">
                        <track v-for="cap in captionsOf(c.id)" :key="cap.id" kind="subtitles" :srclang="cap.lang || 'und'" :label="trackLabel(cap)" :src="captionUrl(cap)">
                    </video>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
/* Two zones: the master and its range (the thing), and the cut controls. One column when narrow. */
.cut-zones { display: flex; flex-wrap: wrap; gap: var(--space-4); align-items: flex-start; }
.cut-zone-main { flex: 3 1 min(100%, 30rem); min-inline-size: 0; display: grid; gap: var(--space-3); }
.cut-zone-side { flex: 1 1 min(100%, 18rem); min-inline-size: 0; }
.cut-form { max-inline-size: none; }
.cut-player { inline-size: 100%; max-block-size: 60vh; background: var(--surface-sunken, var(--gov-surface-2)); border-radius: var(--radius-lg); }
.cut-sub { margin: 0; font-size: var(--text-base); }
.cut-range { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr)); }
.cut-time { display: grid; gap: var(--space-2); align-content: start; }
.cut-time .btn { justify-self: start; }
.cut-fieldset { border: 0; margin: 0; padding: 0; min-inline-size: 0; }
.cut-fieldset legend { font-weight: 600; padding: 0; margin-block-end: var(--space-2); }
.cut-row { flex-wrap: wrap; }
.cut-wide { flex-basis: 100%; max-inline-size: 40rem; }
</style>
