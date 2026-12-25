<script setup>
/**
 * Civic/Journey — one guided walk of a civic procedure in the one frame (lane R4).
 *
 * The step line (CivicSteps) shows where the walk is. Each step then says what
 * happens in the world, the person's part in it, and links to the page where it
 * happens (config/cga/journeys.php carries the content; the controller turns legacy
 * string steps into {label}). Work row W-0850: the arc opens its guided flow
 * (journey.flow), and a step is marked from the person's filed record, never by
 * hand. "Check my record" (POST /journeys/{id}/steps, no step) brings the saved
 * progress up to the record; finishing the walk adds the medal and freezes the
 * steps. A medal never changes a vote, a seat, or what a person may do.
 */
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useAnnounce } from '@/composables/useAnnounce';
import { JOURNEYS_BY_ID } from '@/registry/journeys.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const props = defineProps({
    surface: { type: Object, required: true },
    /** From config/cga/journeys.php: {id, title, steps: [{label, what, you, href, form}], status, cls, flow: {id, href, practice}|null}. */
    journey: { type: Object, required: true },
    /** The viewer's saved progress: {stepsDone: int[], completedAt}. */
    progress: { type: Object, default: () => ({ stepsDone: [], completedAt: null }) },
    /** The earned medal, when the walk is complete: {id, title, earned_at}. */
    achievement: { type: Object, default: null },
    /** "Understand it first": {track: string|null, href: string}. */
    learn: { type: Object, default: () => ({ track: null, href: '/learn' }) },
});

const { announce } = useAnnounce();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);

const journeyTitle = computed(() => t('c_journeys.' + props.journey.id + '.title', props.journey.title));

/* Client display data (class label, flagship, your part, earn copy) by id. Journey
   strings resolve through the c_journeys catalog by journey id; the registry value is the fallback. */
const display = computed(() => JOURNEYS_BY_ID[props.journey.id] ?? null);
const clsLabel = computed(() => {
    const clsId = display.value?.cls ?? props.journey.cls;
    return t('c_journeys.class.' + clsId, display.value?.clsLabel ?? props.journey.cls);
});
const yourPart = computed(() => {
    const d = display.value;
    if (d?.yourPart) return t('c_journeys.' + props.journey.id + '.your_part', d.yourPart);
    return (d?.rooms || []).length
        ? t('c_journeys.generic.arc_rooms', 'follow the arc below — watch from the gallery, or take the floor where you’re a resident')
        : t('c_journeys.generic.arc', 'follow the arc below');
});
const earnLine = computed(
    () => (display.value?.earn
        ? t('c_journeys.' + props.journey.id + '.earn', display.value.earn)
        : t('c_civic.journey.earn_default', 'the places this journey touches will greet you as someone who knows how things work here')),
);

/* Steps arrive as objects; a legacy string step still renders as a label. */
const steps = computed(() =>
    (props.journey.steps ?? []).map((s) => (typeof s === 'string' ? { label: s, what: null, you: null, href: null, form: null } : s)),
);

const live = computed(() => props.journey.status === 'live');
const retired = computed(() => props.journey.status === 'retired');
const flow = computed(() => props.journey.flow ?? null);
/* 'awarded': the server gives the medal and no step is marked by hand; its steps are read only. */
const awarded = computed(() => props.journey.status === 'awarded');
const stepsDone = computed(() => props.progress?.stepsDone ?? []);
const doneCount = computed(() => stepsDone.value.length);
const total = computed(() => steps.value.length);
const complete = computed(() => props.progress?.completedAt != null);
const pct = computed(() => (total.value ? Math.round((doneCount.value / total.value) * 100) : 0));
const isDone = (index) => stepsDone.value.includes(index);
const nextIndex = computed(() => steps.value.findIndex((_, i) => !isDone(i)));

/* The step line: the current step is the first one not yet done. */
const stepLabel = (step, index) => t('c_journeys.' + props.journey.id + '.step.' + index + '.label', step.label);
const lineSteps = computed(() => steps.value.map((step, index) => ({ key: 's' + index, label: stepLabel(step, index) })));
const lineCurrent = computed(() => (nextIndex.value >= 0 ? 's' + nextIndex.value : null));

/* Work row W-0850: the steps follow the filed record. This asks the server to save what the record holds now. */
function checkRecord() {
    if (!live.value || !signedIn.value) return;
    router.post(`/journeys/${props.journey.id}/steps`, {}, {
        preserveScroll: true,
        onSuccess: () => announce(t('c_civic.journey.checked')),
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_journeys.' + journey.id + '.title', journey.title)" :area="t('c_civic_frame.area_learning')">
        <template #intro>
            {{ t('c_civic.journey.intro_flow') }}
        </template>
        <template #actions>
            <Link v-if="flow" :href="flow.href" class="btn btn--primary" data-journey="open-flow"><Icon name="play" size="sm" /> {{ t('c_civic.journey.open_flow') }}</Link>
            <Link v-if="flow?.practice" :href="flow.practice" class="btn btn--secondary" data-journey="practice-flow">{{ t('c_civic.journey.practice_flow') }}</Link>
            <Link :href="learn.href" class="btn btn--secondary"><Icon name="book-open" size="sm" /> {{ t('c_civic_frame.ra_jy_lesson') }}</Link>
            <Link href="/journeys" class="btn btn--ghost">{{ t('c_civic.journey.all_journeys', 'All journeys') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_frame.ra_jy_about') }}</p>
        </template>

        <Banner v-if="retired" tone="info">
            {{ t('c_civic.journey.retired') }}
        </Banner>
        <Banner v-else-if="!live && !awarded" tone="info">
            {{ t('c_civic.journey.not_live', 'This journey is not live in this world yet. Its steps are shown for reading and cannot be marked.') }}
        </Banner>

        <!-- Where the walk is -->
        <FrameCard :title="t('c_civic_frame.ra_jy_progress')">
            <p class="civ-actions">
                <CivicChip tone="info" icon="list-checks">{{ clsLabel }}</CivicChip>
                <CivicChip v-if="display?.flagship" tone="info" icon="award">{{ t('c_civic.journey.flagship', 'Flagship') }}</CivicChip>
                <CivicChip v-if="complete" tone="ok" icon="award">{{ t('c_civic.journey.complete', 'Journey complete') }}</CivicChip>
                <CivicChip v-else-if="live || awarded" tone="info" icon="clock">{{ t('c_civic.journey.steps_done', { done: doneCount, total }) }}</CivicChip>
                <CivicChip v-else tone="muted" icon="search">{{ t('c_civic_frame.ra_jy_read_only') }}</CivicChip>
            </p>
            <div v-if="signedIn" class="meter ra-gap" role="meter" aria-valuemin="0" :aria-valuemax="total" :aria-valuenow="doneCount" :aria-label="t('c_civic.journey.progress_aria', { done: doneCount, total })">
                <span class="meter-fill" :class="{ 'meter-fill--met': complete }" :style="{ 'inline-size': `${pct}%` }"></span>
            </div>
            <div v-if="lineSteps.length" class="civ-scroll ra-gap" tabindex="0" role="region" :aria-label="t('c_civic_frame.ra_jy_progress')">
                <CivicSteps :steps="lineSteps" :current="lineCurrent" :finished="complete || nextIndex < 0" :label="journeyTitle" class="ra-line" :style="{ '--ra-n': lineSteps.length }" />
            </div>
            <p class="ra-gap"><strong>{{ t('c_civic.journey.your_part_label', 'Your part:') }}</strong> {{ yourPart }}.</p>
            <p class="civ-note ra-gap">{{ t('c_civic_frame.ra_jy_reading_never_gates') }}</p>
            <p v-if="live" class="civ-note ra-gap">{{ t('c_civic.journey.from_record') }}</p>
            <p v-if="live && signedIn && !complete" class="civ-actions ra-gap">
                <Btn variant="ghost" size="sm" icon="refresh-cw" data-journey="check-record" @click="checkRecord">{{ t('c_civic.journey.check_record') }}</Btn>
            </p>
            <p v-if="!signedIn" class="civ-note ra-gap">
                {{ t('c_civic.journey.read_without_account', 'You can read every step without an account.') }}
                <Link :href="`/continue?to=${encodeURIComponent('/journeys/' + journey.id)}`">{{ t('c_civic.journey.sign_in_save', 'Sign in to save your progress.') }}</Link>
            </p>
        </FrameCard>

        <!-- The steps -->
        <FrameCard :title="t('c_civic_frame.ra_jy_steps')">
            <ol class="frame-list ra-steps">
                <li v-for="(step, index) in steps" :key="index" :aria-current="live && !complete && index === nextIndex ? 'step' : undefined">
                    <div class="frame-row ra-row" :class="{ 'ra-next': live && !complete && index === nextIndex }">
                        <span class="civ-row-mark" aria-hidden="true">
                            <Icon v-if="isDone(index)" name="check" size="sm" />
                            <template v-else>{{ index + 1 }}</template>
                        </span>
                        <span class="frame-row-main">
                            <h3 class="frame-row-t ra-step-t">{{ t('c_journeys.' + journey.id + '.step.' + index + '.label', step.label) }}</h3>
                            <span v-if="step.what" class="ra-what">{{ t('c_journeys.' + journey.id + '.step.' + index + '.what', step.what) }}</span>
                            <span v-if="step.you" class="frame-row-s"><strong>{{ t('c_civic.journey.your_part_label', 'Your part:') }}</strong> {{ t('c_journeys.' + journey.id + '.step.' + index + '.you', step.you) }}</span>
                            <span class="civ-actions ra-gap-s">
                                <Link v-if="step.href" :href="step.href" class="btn btn--secondary btn--sm">{{ t('c_civic.journey.go_there', 'Go there') }} <Icon name="arrow-right" size="sm" /></Link>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="isDone(index)" tone="ok" icon="check">{{ t('c_civic.journey.done', 'Done') }}</CivicChip>
                            <CivicChip v-else-if="live && !complete && index === nextIndex" tone="info" icon="arrow-right">{{ t('c_civic_frame.step_now') }}</CivicChip>
                        </span>
                    </div>
                </li>
            </ol>
            <p class="civ-note ra-gap">
                <template v-if="complete">
                    {{ t('c_civic.journey.on_profile', 'This journey is on your profile:') }}
                    <Link href="/civic/record?tab=achievements">{{ t('c_civic.journey.see_achievements', 'see your achievements') }}</Link>{{ t('c_civic.journey.steps_frozen', '. Its steps are frozen.') }}
                </template>
                <template v-else>
                    {{ t('c_civic.journey.progress_yours', 'Your progress is yours alone. It is saved for you and does not change what the world does.') }}
                </template>
            </p>
        </FrameCard>

        <!-- What finishing this earns -->
        <FrameCard :title="t('c_civic.journey.earns_title', 'What finishing this earns')">
            <dl class="civ-facts">
                <dt>{{ t('c_civic_frame.ra_jy_medal') }}</dt>
                <dd>
                    {{ t('c_civic.journey.medal_joins', { title: journeyTitle }) }}
                    <Link href="/civic/record?tab=achievements">{{ t('c_civic.journey.your_achievements', 'your achievements') }}</Link>.
                </dd>
                <dt>{{ t('c_civic_frame.ra_jy_head_start') }}</dt>
                <dd>{{ earnLine }}.</dd>
            </dl>
            <p class="civ-note ra-gap">{{ t('c_civic.journey.medal_never', 'A medal never changes a vote, a seat, or what you are allowed to do.') }}</p>
            <p v-if="achievement" class="ra-gap"><CivicChip tone="ok" icon="award">{{ t('c_civic.journey.earned', { date: localeFmt.day(achievement.earned_at) }) }}</CivicChip></p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ra-gap { margin-block-start: var(--space-3); }
.ra-gap-s { margin-block-start: var(--space-2); }
.ra-row { flex-wrap: wrap; align-items: flex-start; }
.ra-next .civ-row-mark { outline: 2px solid var(--gov-gold); outline-offset: 2px; }
.ra-step-t { margin: 0; font-size: var(--text-base); }
.ra-what { display: block; margin-block-start: var(--space-1); }
.ra-steps { margin: 0; padding: 0; }
/* On a narrow screen the steps stand below each other (.civ-steps), so the line needs no room to the side. */
@media (min-width: 40.01rem) { .ra-line { min-inline-size: max(100%, calc(var(--ra-n, 6) * 7rem)); } }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; flex: 1 1 16rem; }
.civ-row-mark { font-variant-numeric: tabular-nums; font-weight: 600; }
</style>
