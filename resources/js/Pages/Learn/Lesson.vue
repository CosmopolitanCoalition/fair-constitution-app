<script setup>
/**
 * Learn/Lesson — a module's lesson + comprehension check (K-2, ruling A5), in the one frame.
 *
 * ⚠ THE DELIBERATE BREAK FROM THE MOCKUP: lesson.html ships the answer
 * index to the browser (`lesson.check.answer`) — that shortcut is pinned
 * OUT (EducationAnswerKeySecrecyTest). Here the browser holds prompts and
 * choices only; grading is a POST, a wrong answer gets the explain text,
 * and the correct choice is never revealed by a fail. Retakes unlimited.
 *
 * The page reads as an interactive walk: where this lesson sits in its track
 * (a step line when every earlier lesson is done, so "done" is never claimed
 * for a skipped lesson), the film, the numbered steps, then the check.
 */
import { computed, reactive, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
// Lane GF4: the guided flows of this track, practice only (launch entries learn.<track>).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import MultiTrackVideoPlayer from '@/Components/Media/MultiTrackVideoPlayer.vue';
import { lessonContentFor } from '@/composables/lessonContent.js';
import { percentText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    track: { type: Object, required: true },
    modules: { type: Array, default: () => [] },
    module: { type: Object, required: true },
    questions: { type: Array, default: () => [] },
    // LE-3: the enriched MediaMeta record for the lesson's film, or null. The
    // base URL is null in demo mode -> the player renders its own poster.
    video: { type: Object, default: null },
    videoBaseUrl: { type: String, default: null },
    // LE-3 / W-0449 — where the film came from: 'assigned' (operator
    // assignment) | 'surface' | 'default' | null. 'assigned' hides the demo
    // note; null falls back to the authored registry's own label.
    videoSource: { type: String, default: null },
    // W-0432: the signed-in viewer's saved player prefs + the PUT endpoint.
    // Null for a guest (the player uses localStorage only).
    videoPrefs: { type: Object, default: null },
    prefsEndpoint: { type: String, default: null },
    required: { type: Boolean, default: false },
    quiz: { type: Object, default: null },
    auth: { type: Object, default: () => ({}) },
    // The shared facts of the box (HandleInertiaRequests): `demo` and `sandbox` name a demo class box.
    instance: { type: Object, default: () => ({}) },
});

const { t, locale } = useI18n({ useScope: 'global' });

const chosen = reactive({});
const lesson = computed(() => lessonContentFor(props.module.surface_id));
// The film's source label. An operator assignment ('assigned') is a real film,
// never the demo note. Otherwise it rides the same authored registry entry the
// lesson text does: 'default' means the demo fallback stands in for a
// not-yet-recorded film.
const videoIsDefault = computed(() =>
    props.videoSource
        ? props.videoSource === 'default'
        : lesson.value?.video?.source === 'default');
/* Work row W-1023 (the demo data boundary): the general demo recording stands in for a lesson
   film on a demo class box only. A live box shows the lesson with no film until one is made. */
const demoBox = computed(() => props.instance?.demo === true || props.instance?.sandbox === true);
const showFilm = computed(() => Boolean(props.video) && (!videoIsDefault.value || demoBox.value));
watch(() => props.module.key, () => {
    for (const key of Object.keys(chosen)) delete chosen[key];
});
const signedIn = computed(() => Boolean(props.auth?.user));
const result = computed(() =>
    props.quiz && props.quiz.module_key === props.module.key ? props.quiz : null);

const allAnswered = computed(() =>
    props.questions.length > 0 && props.questions.every((q) => chosen[q.key]));

const submit = () => {
    router.post(`/learn/${props.track.key}/${props.module.key}/check`, {
        answers: { ...chosen },
    }, { preserveScroll: true });
};

const index = computed(() => props.modules.findIndex((m) => m.key === props.module.key));
const next = computed(() => (index.value >= 0 ? props.modules[index.value + 1] ?? null : null));
const doneCount = computed(() => props.modules.filter((m) => m.completed).length);

/* The step line shows only when it is true: every lesson before this one is done, and the
   track is short enough to read as one line. Otherwise the rows below carry each state. */
const trackSteps = computed(() => props.modules.map((m) => ({ key: m.key, label: t(m.title) })));
const stepsHonest = computed(() =>
    props.modules.length >= 2 && props.modules.length <= 7 && index.value >= 0
    && props.modules.slice(0, index.value).every((m) => m.completed));
const trackFinished = computed(() => props.modules.length > 0 && doneCount.value === props.modules.length);
</script>

<template>
    <CivicPage :surface="surface" :title="t(module.title)" :area="t('c_civic_frame.area_learning')">
        <template #intro>
            <span class="citation">{{ t(track.title) }}</span>
            <template v-if="index >= 0 && modules.length"> · {{ t('c_learn.ui.step_of', { step: index + 1, total: modules.length }) }}</template>
            <template v-if="module.minutes"> · {{ module.minutes }} {{ t('c_learn.ui.minutes') }}</template>
        </template>

        <p v-if="required || module.completed" class="civ-actions" role="status">
            <CivicChip v-if="required" tone="warn" icon="alert-triangle">{{ t('c_civic_frame.rb_lesson_required') }}</CivicChip>
            <CivicChip v-if="module.completed" tone="ok" icon="check">{{ t('c_learn.ui.completed') }}</CivicChip>
        </p>
        <p v-if="required" class="civ-note">{{ t('c_learn.ui.required_banner') }}</p>

        <FrameCard v-if="modules.length > 1" :title="t('c_civic_frame.rb_lesson_track')">
            <p>
                <CivicChip v-if="trackFinished" tone="ok" icon="check">{{ t('c_civic_frame.rb_learn_track_done') }}</CivicChip>
                <CivicChip v-else tone="info" icon="list-checks">{{ t('c_civic_frame.rb_learn_progress', { done: doneCount, total: modules.length }) }}</CivicChip>
            </p>
            <div v-if="stepsHonest" class="civ-scroll lesson-steps">
                <CivicSteps :steps="trackSteps" :current="module.key" :finished="trackFinished" :label="t(track.title)" />
            </div>
            <ul class="frame-list">
                <li v-for="(m, i) in modules" :key="m.key">
                    <Link :href="`/learn/${track.key}/${m.key}`" class="frame-row" :aria-current="m.key === module.key ? 'page' : undefined">
                        <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t(m.title) }}</span>
                            <span v-if="m.minutes" class="frame-row-s">{{ m.minutes }} {{ t('c_learn.ui.minutes') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="m.key === module.key" tone="info" icon="arrow-right">{{ t('c_civic_frame.rb_lesson_here') }}</CivicChip>
                            <CivicChip v-if="m.completed" tone="ok" icon="check">{{ t('c_learn.ui.completed') }}</CivicChip>
                        </span>
                    </Link>
                </li>
            </ul>
        </FrameCard>

        <!-- LE-3: the lesson's library film, above the authored steps. The
             player carries its own poster and caption/error repairs. The note
             appears only when the demo fallback stands in for this surface. -->
        <FrameCard v-if="showFilm" :title="t('c_civic_frame.rb_lesson_film')">
            <MultiTrackVideoPlayer
                :key="video.id"
                :video="video"
                :base-url="video.available ? videoBaseUrl : null"
                :initial-locale="locale"
                :server-prefs="videoPrefs"
                :prefs-endpoint="prefsEndpoint"
            />
            <p v-if="videoIsDefault" class="civ-note frame-card-foot">{{ t('c_learn.ui.lesson_video_demo_note', 'This lesson shows the general demo recording, not a video made for this lesson.') }}</p>
        </FrameCard>

        <FrameCard v-if="lesson" :title="t('c_learn.ui.lesson_heading', 'Before you begin')">
            <p>{{ t(lesson.learn) }}</p>
            <ol class="frame-list lesson-walk">
                <li v-for="(step, i) in lesson.steps" :key="step.do" class="frame-row">
                    <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(step.do) }}</span>
                        <span class="lesson-detail">{{ t(step.detail) }}</span>
                        <small v-if="step.cite" class="frame-row-s citation">{{ step.cite }}</small>
                    </span>
                </li>
            </ol>
            <p v-if="lesson.why" class="frame-card-foot">{{ t(lesson.why) }}</p>
        </FrameCard>

        <FrameCard :title="t('c_learn.ui.check_heading')">
            <p class="civ-note">{{ t('c_learn.ui.check_intro') }}</p>

            <p v-if="result" class="civ-actions" role="status">
                <CivicChip :tone="result.passed ? 'ok' : 'warn'">{{ result.passed ? t('c_learn.ui.passed') : t('c_learn.ui.failed') }}</CivicChip>
                <span>{{ t('c_learn.ui.score') }}: {{ percentText(result.score_pct) }}</span>
            </p>
            <!-- Lane GF8: the lesson names a guided flow as its practice part, not done right yet. -->
            <p v-if="result && result.practice_needed && result.practice_flow" class="civ-note lesson-practice" role="note">
                {{ t('c_flow_launch.lesson_practice_needed') }}
                <a :href="'/flows/' + result.practice_flow + '?mode=practice'">{{ t('c_flow_launch.lesson_practice_link') }}</a>
            </p>

            <fieldset v-for="(q, qi) in questions" :key="q.key" class="lesson-q">
                <legend><span class="civ-note">{{ qi + 1 }} / {{ questions.length }}</span> <strong>{{ t(q.prompt) }}</strong></legend>
                <div class="civ-form" role="radiogroup" :aria-label="t(q.prompt)">
                    <label v-for="(choiceKey, opt) in q.choices" :key="opt" class="lesson-choice">
                        <input
                            v-model="chosen[q.key]"
                            type="radio"
                            :name="`q-${q.key}`"
                            :value="opt"
                        >
                        <span>{{ t(choiceKey) }}</span>
                    </label>
                </div>
                <!-- Explain-on-fail: teaching prose for a missed question.
                     The correct choice is never marked — that would be the
                     answer key by another door. -->
                <p v-if="result && result.explain[q.key]" class="civ-actions lesson-explain">
                    <CivicChip tone="info">{{ t('c_civic_frame.rb_lesson_explain') }}</CivicChip>
                    <span>{{ t(result.explain[q.key]) }}</span>
                </p>
            </fieldset>

            <div class="civ-actions frame-card-foot">
                <template v-if="!signedIn">
                    <Link href="/login" class="btn btn--secondary">{{ t('c_civic_frame.rb_lesson_sign_in') }}</Link>
                    <p class="civ-note">{{ t('c_learn.ui.sign_in_to_complete') }}</p>
                </template>
                <template v-else>
                    <button type="button" class="btn btn--primary" :disabled="!allAnswered" @click="submit">
                        {{ result && !result.passed ? t('c_learn.ui.retake') : t('c_learn.ui.submit_answers') }}
                    </button>
                    <p v-if="!allAnswered && questions.length" class="civ-note">{{ t('c_civic_frame.rb_lesson_answer_all') }}</p>
                </template>
            </div>
        </FrameCard>

        <FlowLaunchCards :surface="'learn.' + String(track.key).replace(/_/g, '-')" :level="2" />

        <FrameCard v-if="next" :title="t('c_learn.ui.up_next', 'Up next')">
            <ul class="frame-list">
                <li>
                    <Link :href="`/learn/${track.key}/${next.key}`" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">{{ index + 2 }}</span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ t(next.title) }}</span></span>
                        <Icon name="arrow-right" size="sm" class="civ-row-chev" />
                    </Link>
                </li>
            </ul>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.lesson-steps { margin-block-end: var(--space-3); }
.lesson-walk > li.frame-row { align-items: flex-start; }
.lesson-detail { overflow-wrap: anywhere; }
.lesson-q { border: 0; border-block-start: 1px solid var(--gov-border); margin: 0; padding: var(--space-3) 0 0; min-inline-size: 0; }
.lesson-q + .lesson-q { margin-block-start: var(--space-3); }
.lesson-q legend { padding: 0; margin-block-end: var(--space-2); overflow-wrap: anywhere; }
.lesson-choice { display: flex; align-items: center; gap: var(--space-3); min-block-size: var(--frame-target, 2.75rem);
    padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-md); cursor: pointer; overflow-wrap: anywhere; }
.lesson-choice:has(input:checked) { border-color: var(--gov-gold); }
.lesson-choice input { flex: none; inline-size: 1.25rem; block-size: 1.25rem; }
.lesson-explain { margin-block-start: var(--space-2); }
</style>
