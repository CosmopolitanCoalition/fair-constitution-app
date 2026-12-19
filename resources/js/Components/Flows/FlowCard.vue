<script setup>
/**
 * Flows/FlowCard — the launch card of one guided flow (lane GF4), in the card style of the frame
 * (Frame/FrameCard: frame-card, its head and its foot).
 *
 * The card shows the flow's name, one line on what the person learns, the minutes it takes and
 * the practice state. Two buttons: "Start" (the real flow) only while the person may do the act
 * now, else one plain line on why not; and "Practice first" (always, for a flow with practice).
 * The buttons are links: touch, a mouse, the keyboard (Tab, Enter) and a TV remote (arrows, OK)
 * reach them the same way.
 *
 * `card` is one entry of GET /api/flows (App\Services\Flows\FlowLaunch). Every word comes from the
 * flow's own catalogue (title, learn, label) or from c_flow_launch.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    card: { type: Object, required: true },
    /** The heading level of the card's name: 2 on a list page, 3 inside a page card. */
    level: { type: Number, default: 3 },
    /** Lane GF8: the person's own progress of this flow (FlowProgress), or null. */
    progress: { type: Object, default: null },
    /** Lane GF13: the lessons that name this guide as their practice (Find\FlowLessons): { title, href }. */
    lessons: { type: Array, default: () => [] },
});

const { t, te } = useI18n({ useScope: 'global' });
const own = (key) => (key ? t(props.card.catalogue + '.' + key) : '');
const w = (key, args) => t('c_flow_launch.' + key, args || {});

const name = computed(() => own(props.card.title));
const learn = computed(() => own(props.card.learn));
const label = computed(() => own(props.card.label));
// Lane F29-W5: an open real run shows Continue in the place of Start.
const startShown = computed(() => Boolean(props.card.real && props.card.may_act && props.card.open?.mode !== 'real'));

/* Why the real flow does not start now: the flow's own words first (why_<flow>_<why>), then the
 * general words of the reason, then the general line. */
const why = computed(() => {
    const c = props.card;
    if (!c.real) return c.practice ? w('practice_only') : '';
    if (c.may_act) return '';
    const code = String(c.why || 'not_now');
    const mine = 'c_flow_launch.why_' + String(c.id).replace(/-/g, '_') + '_' + code;
    if (te(mine)) return t(mine);
    return te('c_flow_launch.why_' + code) ? w('why_' + code) : w('why_not_now');
});

const done = computed(() => props.card.practice_done || null);
const practiceState = computed(() => {
    if (!props.card.practice) return '';
    if (!done.value) return w('practice_not_yet');
    return done.value.passed ? w('practice_passed') : w('practice_done');
});
/* A finished practice opens again from its first step. */
/* Lane GF8: done for real, and the check answers right the first time (two counts, never the answers). */
const realDone = computed(() => Boolean(props.progress && props.progress.real_done));
const firstTry = computed(() => {
    const p = props.progress;
    return p && Number.isInteger(p.first_of) && p.first_of > 0 ? w('progress_first', { right: p.first_right, of: p.first_of }) : '';
});
const practiceHref = computed(() => props.card.practice_href + (done.value ? '&again=1' : ''));
/* Lane F29-W5: a run left open (FlowLaunch `open`) continues where it stopped: "Continue: <chapter>".
 * A real run open takes the place of Start; a practice run open takes the place of the practice button. */
const open = computed(() => props.card.open || null);
const continueText = computed(() => {
    const o = open.value;
    if (!o) return '';
    const key = o.chapter ? (te(props.card.catalogue + '.' + o.chapter) ? props.card.catalogue + '.' + o.chapter : 'c_flow.' + o.chapter) : null;
    const step = key && te(key) ? t(key) : '';
    if (!step) return w('continue');
    return w(o.mode === 'practice' ? 'continue_practice_at' : 'continue_at', { step });
});
const headingTag = computed(() => 'h' + Math.min(6, Math.max(2, props.level)));
const headingId = computed(() => 'flow-card-' + props.card.id + (props.card.subject ? '-' + props.card.subject.replace(/[^a-z0-9]/gi, '') : ''));
</script>

<template>
    <section class="frame-card flow-card" :aria-labelledby="headingId" :data-flow="card.id">
        <p v-if="label" class="flow-card-label">{{ label }}</p>
        <component :is="headingTag" :id="headingId" class="flow-card-name">{{ name }}</component>
        <p v-if="learn" class="flow-card-learn">{{ learn }}</p>
        <p class="flow-card-meta">
            <span v-if="card.minutes">{{ w('minutes', { n: card.minutes }) }}</span>
            <span v-if="practiceState" class="flow-card-state" :class="{ 'is-done': done }">{{ practiceState }}</span>
            <span v-if="realDone" class="flow-card-state is-done flow-card-real">{{ w('progress_real') }}</span>
            <span v-if="firstTry" class="flow-card-first">{{ firstTry }}</span>
        </p>
        <p v-if="why" class="flow-card-why" role="note">{{ why }}</p>
        <p v-if="lessons.length" class="flow-card-lessons">
            <a v-for="l in lessons" :key="l.href" :href="l.href" class="flow-card-lesson">{{ w('lesson_with', { title: t(l.title) }) }}</a>
        </p>
        <div class="frame-card-foot flow-card-foot">
            <a v-if="open" :href="open.href" class="btn btn--primary btn--sm flow-card-continue">{{ continueText }}</a>
            <a v-if="startShown" :href="card.href" class="btn btn--sm flow-card-start" :class="open ? 'btn--secondary' : 'btn--primary'">{{ w('start') }}</a>
            <a v-if="card.practice && open?.mode !== 'practice'" :href="practiceHref" class="btn btn--secondary btn--sm flow-card-practice">{{ done ? w('practice_again') : w('practice_first') }}</a>
        </div>
    </section>
</template>

<style scoped>
.flow-card { display: flex; flex-direction: column; gap: var(--space-1); }
.flow-card-label { margin: 0; font-size: var(--text-sm, .875rem); font-weight: 600; color: var(--gov-fg-muted, inherit); }
.flow-card-name { margin: 0; font-size: var(--text-lg, 1.125rem); }
.flow-card-learn, .flow-card-why { margin: 0; }
.flow-card-meta { margin: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); font-size: var(--text-sm, .875rem); color: var(--gov-fg-muted, inherit); }
.flow-card-state.is-done { font-weight: 600; color: var(--gov-fg); }
.flow-card-why { font-size: var(--text-sm, .875rem); }
.flow-card-lessons { margin: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
.flow-card-lesson { min-block-size: 2.75rem; display: inline-flex; align-items: center; overflow-wrap: anywhere; }
/* Touch and TV: the buttons keep a large target. A long label ("Continue: Cast your vote") wraps. */
.flow-card-foot .btn { white-space: normal; text-align: center; }
.flow-card-foot .btn { min-block-size: 2.75rem; }
:root[data-screen='tv'] .flow-card-foot .btn { min-block-size: 3.5rem; font-size: 1.25rem; }
</style>
