<script setup>
/**
 * Lane raw-recording (W-0635). The products of each raw recording of a content project.
 *
 * "Prepare this recording" queues the jobs in order: a transcript, the repeated lines, a trimmed
 * master, an audio file, a caption file and thumbnails. The plan stops at the repeated lines: the
 * owner reads the lines the app proposes to remove, changes them if needed, and accepts. Then the
 * rest runs. Each stage can also run alone. Each job shows on the project page with its steps.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { languageName } from '@/lib/messageLanguage.js';
import { csrfFetch } from '@/lib/csrf';
import { rrcRecordings, rrcStamp, rrcToggle } from '@/lib/rawRecording';

const props = defineProps({ project: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const { t, locale } = useI18n();

const statuses = ref({}); // recording id -> status
const review = ref(null); // the open list of repeated lines
const removals = ref([]);
// The start of each line of the open list, by its number, so a repeat finds its later take at once.
const startOf = computed(() => new Map((review.value?.lines || []).map(l => [l.i, l.start])));
const busy = ref(false), error = ref(''), notice = ref('');
let timer = null;

const base = () => `/workspace/content/${props.project.id}`;
const OPEN = ['queued', 'running', 'paused'];

async function load() {
    const next = {};
    for (const r of rrcRecordings(props.project.items)) {
        try {
            const res = await fetch(`${base()}/recording/${r.id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (res.ok) next[r.id] = await res.json();
        } catch { /* the next read tries again */ }
    }
    statuses.value = next;
}

async function send(path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = done;
        if (j.project) emit('changed', j.project);
        await load();
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

const prepare = rec => send(`${base()}/recording/${rec.id}/prepare`, {}, t('c_personal.rrc_prepare_done'));
const runStage = (rec, stage) => send(`${base()}/recording/${rec.id}/run/${stage}`, {}, t('c_personal.rrc_run_done'));

async function openReview(takesId) {
    error.value = '';
    try {
        const r = await fetch(`${base()}/takes/${takesId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        review.value = j;
        removals.value = [...(j.removals || [])];
    } catch (e) { error.value = e.message; }
}

async function accept() {
    const j = await send(`${base()}/takes/${review.value.item_id}`, { remove: removals.value }, t('c_personal.rrc_accept_done'));
    if (j && j.review) { review.value = j.review; removals.value = [...(j.review.removals || [])]; }
}

const busyStatus = () => Object.values(statuses.value).some(s => (s.stages || []).some(g => OPEN.includes(g.state)));

watch(() => props.project.jobs, load, { deep: true });
watch(() => (props.project.items || []).length, load);
onMounted(() => { load(); timer = setInterval(() => { if (busyStatus()) load(); }, 5000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <section v-if="rrcRecordings(project.items).length" class="frame-card" aria-labelledby="rrc-title">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mic" size="sm" /></span><h2 id="rrc-title">{{ t('c_personal.rrc_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.rrc_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <div v-for="rec in rrcRecordings(project.items)" :key="rec.id" class="stack">
            <h3>{{ rec.name }}</h3>
            <template v-if="statuses[rec.id]">
                <div v-if="statuses[rec.id].can_manage && project.status === 'active'" class="cluster">
                    <Btn variant="primary" :disabled="busy || statuses[rec.id].preparing" @click="prepare(rec)">{{ t('c_personal.rrc_prepare') }}</Btn>
                    <span v-if="statuses[rec.id].preparing" class="muted">{{ t('c_personal.rrc_preparing') }}</span>
                </div>
                <ol>
                    <li v-for="s in statuses[rec.id].stages" :key="s.stage">
                        <strong>{{ t(`c_personal.rrc_stage_${s.stage}`) }}</strong>
                        <span class="settings-pill">{{ t(`c_personal.rrc_state_${s.state}`) }}</span>
                        <span v-if="s.job && OPEN.includes(s.job.state)"> {{ t('c_personal.rrc_steps', { done: s.job.progress.steps_done, total: s.job.progress.steps_total }) }}</span>
                        <span v-if="s.needs && s.state === 'waiting'" class="muted"> {{ s.needs }}</span>
                        <p v-if="s.job && s.job.error && s.state === 'failed'" class="settings-notice settings-notice--error">{{ s.job.error }}</p>
                        <ul v-if="s.items.length">
                            <li v-for="i in s.items" :key="i.id" class="muted">{{ i.name }}<span v-if="i.lang"> ({{ languageName(i.lang, locale) }})</span></li>
                        </ul>
                        <div class="cluster">
                            <Btn v-if="s.stage === 'takes' && statuses[rec.id].takes_item_id" variant="secondary" size="sm" :disabled="busy" @click="openReview(statuses[rec.id].takes_item_id)">{{ t('c_personal.rrc_read_takes') }}</Btn>
                            <Btn v-if="s.can_run && !OPEN.includes(s.state)" variant="ghost" size="sm" :disabled="busy" @click="runStage(rec, s.stage)">{{ s.items.length ? t('c_personal.rrc_run_again') : t('c_personal.rrc_run_alone') }}</Btn>
                        </div>
                    </li>
                </ol>
            </template>
            <p v-else class="muted">{{ t('c_personal.rrc_loading') }}</p>
        </div>

        <div v-if="review" class="stack" role="group" aria-labelledby="rrc-review">
            <h3 id="rrc-review">{{ t('c_personal.rrc_review_title') }}</h3>
            <p class="muted">{{ review.accepted ? t('c_personal.rrc_review_accepted') : t('c_personal.rrc_review_intro') }}</p>
            <p v-if="!review.lines.length" class="muted">{{ t('c_personal.rrc_review_empty') }}</p>
            <ul v-else>
                <li v-for="line in review.lines" :key="line.i">
                    <label>
                        <input type="checkbox" :checked="removals.includes(line.i)" :disabled="!review.can_manage || busy" @change="removals = rrcToggle(removals, line.i, $event.target.checked)">
                        <span class="muted">{{ rrcStamp(line.start) }}</span>
                        {{ line.text }}
                    </label>
                    <span v-if="line.repeat_of !== null" class="settings-pill">{{ t('c_personal.rrc_said_again', { time: rrcStamp(startOf.get(line.repeat_of)) }) }}</span>
                </li>
            </ul>
            <p v-if="review.more" class="muted">{{ t('c_personal.rrc_review_more', { n: review.more }) }}</p>
            <p class="muted">{{ t('c_personal.rrc_review_count', { n: removals.length }) }}</p>
            <div class="cluster">
                <Btn v-if="review.can_manage" variant="primary" :disabled="busy" @click="accept">{{ review.accepted ? t('c_personal.rrc_save_changes') : t('c_personal.rrc_accept') }}</Btn>
                <Btn variant="ghost" @click="review = null">{{ t('c_personal.rrc_close') }}</Btn>
            </div>
        </div>
    </section>
</template>
