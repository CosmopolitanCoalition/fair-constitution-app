<script setup>
/**
 * Tour/Flows — the door of the grand tour (lane T1, GET /tour/flows; FlowTourController::index).
 *
 * The grand tour plays every built guide one after another, each in practice mode on its sample
 * world, with the look and the voice of the first start (the flow page, Pages/Flows/Run.vue). This
 * page starts it, continues it where the viewer stopped, and lists the chapters in order with every
 * guide: a guide the tour plays is a link that starts the tour there; a guide it cannot play today
 * says why.
 *
 * THE BOUNDARY OF SAMPLE DATA. This page states it: the tour is the one place where sample people
 * and sample places appear; each is made for a step and removed after it; nothing is saved.
 *
 * "Start" and every guide link are the touch a browser needs before it plays sound, so the voice
 * starts with the first step. The chapters and their order come from resources/flows/tour/tour.json.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { unlockAudio } from '@/firstStart/sound.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    /** [{ id, title, flows: [{ id, catalogue, title, minutes, plays, why, seen, open, walks: [{ walk, label }], walks_seen }] }] */
    chapters: { type: Array, default: () => [] },
    /** How many guides the tour plays. */
    count: { type: Number, default: 0 },
    /** How many stops the tour has: every branch of every guide (work row W-1029). */
    stops: { type: Number, default: 0 },
    /** The branch of the guide where this viewer stopped, when it is not the first one. */
    resume_walk: { type: String, default: null },
    first: { type: String, default: null },
    /** The guide where this viewer stopped, or null. */
    resume: { type: String, default: null },
    started: { type: Boolean, default: false },
    signed_in: { type: Boolean, default: false },
});

const { t } = useI18n({ useScope: 'global' });
const w = (key, args) => t('c_flow_tour.' + key, args || {});
const page = usePage();
const titleOf = (f) => t(f.catalogue + '.' + f.title);
const byId = computed(() => Object.fromEntries(props.chapters.flatMap((c) => c.flows).map((f) => [f.id, f])));
const resumeFlow = computed(() => (props.resume ? byId.value[props.resume] || null : null));
const ended = computed(() => /[?&]end=1\b/.test(String(page.url || '')) || (props.started && !props.resume));
const href = (id, walk) => '/tour/flows/' + id + (walk ? '?walk=' + encodeURIComponent(walk) : '');
// Work row W-1029: the branches of a guide, when it has more than one.
const branchesOf = (f) => ((f.walks || []).length > 1 ? f.walks : []);
</script>

<template>
    <CivicPage :title="w('title')" :area="t('c_civic_frame.area_learning')">
        <template #intro>{{ w('intro') }} {{ w('count', { flows: count, chapters: chapters.length, count }) }} {{ w('branches_count', { n: stops }) }}</template>
        <template #actions>
            <template v-if="signed_in">
                <Link v-if="resumeFlow" class="btn btn--primary" :href="href(resumeFlow.id, resume_walk)" @click="unlockAudio">
                    {{ w('resume', { title: titleOf(resumeFlow) }) }} <Icon name="arrow-right" size="sm" />
                </Link>
                <Link v-if="first" class="btn" :class="resumeFlow ? 'btn--ghost' : 'btn--primary'" :href="href(first)" @click="unlockAudio">
                    {{ resumeFlow || started ? w('restart') : t('c_flow_tour.start', 'Start the tour') }}
                </Link>
            </template>
            <a v-else class="btn btn--primary" href="/login">{{ w('sign_in') }}</a>
        </template>
        <template #about>
            <p>{{ w('moves') }}</p>
            <p>{{ w('voice') }}</p>
        </template>

        <p v-if="!signed_in" class="civ-note">{{ w('sign_in_note') }}</p>
        <FrameCard v-if="ended" :title="w('end_h')">
            <p class="civ-note" role="status">{{ w('end') }}</p>
        </FrameCard>

        <!-- The boundary of sample data: stated here, on the door of the one place where samples appear. -->
        <FrameCard :title="w('boundary_h')">
            <p class="civ-note ft-boundary">{{ w('boundary') }}</p>
        </FrameCard>

        <h2 class="civ-section-title ft-chapters">{{ t('c_flow_tour.chapters_h', 'The chapters') }}</h2>
        <FrameCard v-for="(c, n) in chapters" :key="c.id" :title="(n + 1) + '. ' + w(c.title)">
            <ol class="frame-list">
                <li v-for="f in c.flows" :key="f.id">
                    <component :is="f.plays && signed_in ? Link : 'div'" class="frame-row" :href="f.plays && signed_in ? href(f.id) : undefined"
                               :aria-label="f.plays && signed_in ? w('play_from', { title: titleOf(f) }) : undefined" @click="f.plays && unlockAudio()">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ titleOf(f) }}</span>
                            <span v-if="!f.plays" class="frame-row-s">{{ w('not_played') }}: {{ w(f.why) }}</span>
                            <span v-else class="frame-row-s">
                                {{ w('minutes', { n: f.minutes }) }}<template v-if="f.open"> · {{ w('open') }}</template><template v-else-if="f.seen"> · {{ w('seen') }}</template>
                            </span>
                        </span>
                        <Icon v-if="f.plays && signed_in" name="chevron-right" size="sm" class="civ-row-chev" />
                    </component>
                    <!-- Work row W-1029: each branch of the guide, in plain words. The tour plays them one after another. -->
                    <ul v-if="f.plays && branchesOf(f).length" class="ft-branches" :aria-label="w('branches_h', { title: titleOf(f) })">
                        <li v-for="(b, i) in branchesOf(f)" :key="b.walk">
                            <component :is="signed_in ? Link : 'span'" class="ft-branch" :href="signed_in ? href(f.id, i ? b.walk : null) : undefined" @click="signed_in && unlockAudio()">
                                {{ w('branch_place', { n: i + 1, of: branchesOf(f).length }) }}: {{ w(b.label) }}<template v-if="(f.walks_seen || []).includes(b.walk)"> · {{ w('seen') }}</template>
                            </component>
                        </li>
                    </ul>
                </li>
            </ol>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ft-chapters { margin-block-start: var(--space-6); }
.ft-boundary { font-weight: 600; }
.frame-list { margin: 0; padding: 0; }
.frame-row-main { min-inline-size: 0; overflow-wrap: anywhere; }
.ft-branches { margin: 0 0 var(--space-2); padding-inline-start: var(--space-6); list-style: disc; }
.ft-branch { display: inline-block; padding-block: var(--space-1); min-block-size: 1.75rem; overflow-wrap: anywhere; }
</style>
