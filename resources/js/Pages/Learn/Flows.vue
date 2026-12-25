<script setup>
/**
 * Learn/Flows — Learn by doing (lane GF4, GET /learn/flows): every guided flow, grouped by role,
 * with its practice state. The catalogue of the interactive lessons.
 *
 * The list is read from the flow files (resources/flows/<id>.json through
 * App\Services\Flows\FlowLaunch::all): a new flow file shows here with no code change. Its group
 * is the file's `group`; a group this page does not order yet comes after the known ones.
 * Reading is open to everyone; the card says when the act itself is not open to the person.
 *
 * Lane GF8: the guides offered to the person now lead the page (FlowOffers), then the person's own
 * progress: each group is a short path ("Legislators: 1 of 3") with its next guide, the groups of the
 * person's roles first. Each card shows practised, done for real and right the first time. Every
 * value is the signed-in person's own (App\Services\Flows\Offers\FlowProgress).
 *
 * Lane GF13: "Find a guide" leads the page (FlowFinder: the same matcher as the spoken path). Two
 * filters: a group, and "For my roles" (the card's audience against the person's roles). A guide
 * shows the lessons that name it as their practice (education_modules.practice_flow). A person with
 * no role work and no open guide sees the starter guides first: the flow files marked
 * `starter: true`, never a list in code.
 *
 * Lane P1: each guide is drawn as one card. A starter guide shown under "Start here" leaves its group,
 * and a guide the server lists twice is drawn once. Each filter has a visible label bound to its
 * control. A list of the groups leads to each group heading, so a keyboard and a TV remote reach every
 * group with a few presses; the heading takes the focus.
 */
import { computed, nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowCard from '@/Components/Flows/FlowCard.vue';
import FlowOffers from '@/Components/Flows/FlowOffers.vue';
import FlowFinder from '@/Components/Flows/FlowFinder.vue';
import { groupFlows } from '@/flows/launch.js';
import { filterCards, isIdle, starters } from '@/flows/find.js';
import { pathCount } from '@/flows/offers.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, default: null },
    flows: { type: Array, default: () => [] },
    signed_in: { type: Boolean, default: false },
    /** Lane GF8: the offers of the person now (FlowOffers::for), most relevant first. */
    offers: { type: Array, default: () => [] },
    /** Lane GF8: { flows: {id: {practised, passed, real_done, first_right, first_of}}, paths: [...] }. */
    progress: { type: Object, default: null },
    /** Lane GF13: the lessons that name a guide as their practice, by flow id (Find\FlowLessons). */
    lessons: { type: [Object, Array], default: () => ({}) },
    /** Lane GF13: the person's own roles (the "For my roles" filter). */
    roles: { type: Array, default: () => [] },
    /** Lane GF13: milliseconds the finder waits after a key (a test sets 0). */
    findDelay: { type: Number, default: 250 },
});

const { t, te } = useI18n({ useScope: 'global' });
/* Lane GF13: the filters, and the guides the finder found (null: no words typed). */
const group = ref('');
const mine = ref(false);
const found = ref(null);
/* Lane P1: one card per guide. The first card of an id wins. */
const flowsOnce = computed(() => {
    const seen = new Set();
    return (Array.isArray(props.flows) ? props.flows : []).filter((c) => c && c.id && !seen.has(c.id) && seen.add(c.id));
});
const allGroups = computed(() => groupFlows(flowsOnce.value).map((g) => g.group));
const shown = computed(() => filterCards(flowsOnce.value, { group: group.value, mine: mine.value, roles: props.roles }));
const foundCards = computed(() => {
    if (!found.value) return null;
    const keep = new Set(shown.value.map((c) => c.id));
    const by = Object.fromEntries(flowsOnce.value.map((c) => [c.id, c]));
    return found.value.map((g) => by[g.id]).filter((c) => c && keep.has(c.id));
});
const startList = computed(() => (isIdle({ offers: props.offers, cards: flowsOnce.value, roles: props.roles }) ? starters(flowsOnce.value) : []));
/* A guide under "Start here" is not drawn again in its group. */
const groups = computed(() => {
    const started = new Set(found.value ? [] : startList.value.map((c) => c.id));
    return groupFlows(shown.value.filter((c) => !started.has(c.id)));
});
/* The group list: a link moves the focus to the group heading (keyboard, TV remote, screen reader). */
async function jump(g) {
    await nextTick();
    const h = typeof document !== 'undefined' ? document.getElementById('flow-group-' + g) : null;
    h?.focus?.();
    h?.scrollIntoView?.({ block: 'start' });
}
const lessonsOf = (id) => (props.lessons && Array.isArray(props.lessons[id]) ? props.lessons[id] : []);
const groupName = (g) => (te('c_flow_launch.group_' + g.replace(/-/g, '_')) ? t('c_flow_launch.group_' + g.replace(/-/g, '_')) : g);
const byId = computed(() => Object.fromEntries(flowsOnce.value.map((c) => [c.id, c])));
/* The paths of the person's own roles first, then the rest in the order of the groups. */
const paths = computed(() => {
    const list = (props.signed_in && props.progress && Array.isArray(props.progress.paths)) ? props.progress.paths : [];
    const rank = new Map(groups.value.map((g, i) => [g.group, i]));
    return list.filter((p) => pathCount(p))
        .slice().sort((a, b) => (b.mine ? 1 : 0) - (a.mine ? 1 : 0) || (rank.get(a.group) ?? 99) - (rank.get(b.group) ?? 99));
});
const nextTitle = (p) => {
    const c = p.next ? byId.value[p.next] : null;
    return c ? t(c.catalogue + '.' + c.title) : '';
};
const progressOf = (id) => (props.progress && props.progress.flows ? props.progress.flows[id] || null : null);
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_flow_launch.title')" :area="t('c_civic_frame.area_learning')">
        <template #intro>{{ t('c_flow_launch.intro') }}</template>
        <template #about><p>{{ t('c_flow_launch.about') }}</p></template>
        <!-- Lane T1: the grand tour plays every guide one after another, with a voice (Pages/Tour/Flows.vue). -->
        <template #actions><a class="btn btn--ghost" href="/tour/flows">{{ t('c_flow_tour.title') }}</a></template>

        <section class="frame-card flow-find-card">
            <FlowFinder field-id="learn-page-find" :list="false" :places="[]" :delay="findDelay" @found="(list) => { found = list; }" />
            <div class="flow-filters">
                <div class="flow-filter">
                    <label for="learn-page-group" class="flow-filter-label">{{ t('c_flow_launch.filter_group') }}</label>
                    <select id="learn-page-group" class="field-input flow-filter-group" :value="group" @change="(ev) => { group = ev.target.value; }">
                        <option value="">{{ t('c_flow_launch.filter_all') }}</option>
                        <option v-for="g in allGroups" :key="g" :value="g" :selected="g === group">{{ groupName(g) }}</option>
                    </select>
                </div>
                <label v-if="signed_in" for="learn-page-mine" class="flow-filter flow-filter-mine">
                    <input id="learn-page-mine" class="flow-filter-mine-box" type="checkbox" :checked="mine" @change="(ev) => { mine = Boolean(ev.target.checked); }">
                    <span class="flow-filter-label">{{ t('c_flow_launch.filter_mine') }}</span>
                </label>
            </div>
        </section>

        <section v-if="foundCards" class="flow-group flow-found" aria-labelledby="flow-found-h">
            <h2 id="flow-found-h" class="frame-card-head flow-group-h">{{ t('c_flow_launch.find_results') }}</h2>
            <EmptyState v-if="!foundCards.length" icon="search" :title="t('c_flow_launch.find_none')" />
            <div v-else class="flow-group-cards">
                <FlowCard v-for="c in foundCards" :key="c.id" :card="c" :level="3" :progress="progressOf(c.id)" :lessons="lessonsOf(c.id)" />
            </div>
        </section>

        <section v-if="!foundCards && startList.length" class="flow-group flow-starters" aria-labelledby="flow-starters-h">
            <h2 id="flow-starters-h" class="frame-card-head flow-group-h">{{ t('c_flow_launch.starters_title') }}</h2>
            <p class="flow-paths-intro">{{ t('c_flow_launch.starters_intro') }}</p>
            <div class="flow-group-cards">
                <FlowCard v-for="c in startList" :key="c.id" :card="c" :level="3" :progress="progressOf(c.id)" :lessons="lessonsOf(c.id)" />
            </div>
        </section>

        <FlowOffers v-if="signed_in && offers.length" :seed="offers" :max="10" :more-link="false" heading-id="flow-offers-learn" />

        <section v-if="paths.length" class="frame-card flow-paths" aria-labelledby="flow-paths-h">
            <h2 id="flow-paths-h" class="frame-card-head">{{ t('c_flow_launch.progress_title') }}</h2>
            <p class="flow-paths-intro">{{ t('c_flow_launch.progress_intro') }}</p>
            <ul class="flow-paths-list">
                <li v-for="p in paths" :key="p.group" class="flow-path" :data-group="p.group" :class="{ 'is-mine': p.mine }">
                    <span class="flow-path-line">{{ t('c_flow_launch.path_line', { group: groupName(p.group), done: pathCount(p).done, of: pathCount(p).of }) }}</span>
                    <span v-if="p.mine" class="frame-chip frame-chip--info">{{ t('c_flow_launch.path_mine') }}</span>
                    <progress class="flow-path-bar" :value="pathCount(p).done" :max="pathCount(p).of" :aria-label="groupName(p.group)" />
                    <a v-if="p.next" :href="'/flows/' + p.next + '?mode=practice'" class="flow-path-next">{{ t('c_flow_launch.path_next', { title: nextTitle(p) }) }}</a>
                    <span v-else class="flow-path-next">{{ t('c_flow_launch.path_done') }}</span>
                </li>
            </ul>
        </section>

        <nav v-if="!foundCards && groups.length > 1" class="frame-card flow-group-nav" :aria-label="t('c_flow_launch.groups_nav')">
            <p class="flow-group-nav-h">{{ t('c_flow_launch.groups_nav') }}</p>
            <ul class="flow-group-nav-list">
                <li v-for="g in groups" :key="g.group">
                    <a :href="'#flow-group-' + g.group" class="btn btn--secondary btn--sm flow-group-jump" @click="jump(g.group)">{{ groupName(g.group) }}</a>
                </li>
            </ul>
        </nav>

        <EmptyState v-if="!foundCards && !groups.length && mine" icon="graduation-cap" :title="t('c_flow_launch.filter_mine_none')" />
        <EmptyState v-else-if="!foundCards && !groups.length" icon="graduation-cap" :title="t('c_flow_launch.empty')" />
        <section v-for="g in (foundCards ? [] : groups)" :key="g.group" class="flow-group" :aria-labelledby="'flow-group-' + g.group">
            <h2 :id="'flow-group-' + g.group" class="frame-card-head flow-group-h" tabindex="-1">{{ groupName(g.group) }}</h2>
            <div class="flow-group-cards">
                <FlowCard v-for="c in g.flows" :key="c.id" :card="c" :level="3" :progress="progressOf(c.id)" :lessons="lessonsOf(c.id)" />
            </div>
        </section>
    </CivicPage>
</template>

<style scoped>
.flow-group { margin-block-start: var(--space-4); }
.flow-group-h { margin: 0 0 var(--space-2); font-size: var(--text-xl); }
.flow-paths { margin-block-start: var(--space-4); }
.flow-paths-intro { margin: 0 0 var(--space-2); }
.flow-paths-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-2); }
.flow-path { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); min-width: 0; }
.flow-path-line { font-weight: 600; }
.flow-path-bar { flex: 1 1 8rem; max-inline-size: 16rem; block-size: .6rem; }
.flow-path-next { overflow-wrap: anywhere; }
.flow-find-card { margin-block-start: var(--space-3); display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-2); }
.flow-filters { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: center; }
.flow-filter { display: inline-flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); min-block-size: 2.75rem; min-width: 0; max-inline-size: 100%; }
.flow-filter-label { font-weight: 600; min-width: 0; overflow-wrap: anywhere; }
.flow-filter select { min-inline-size: 0; min-block-size: 2.75rem; inline-size: auto; max-inline-size: 100%; }
.flow-filter-mine-box { inline-size: 1.5rem; block-size: 1.5rem; }
.flow-group-nav { margin-block-start: var(--space-4); }
.flow-group-nav-h { margin: 0 0 var(--space-2); font-weight: 600; }
.flow-group-nav-list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
.flow-group-jump { min-block-size: var(--frame-target, 2.75rem); }
.flow-group-h:focus-visible { outline: 3px solid var(--gov-focus, var(--gov-primary)); outline-offset: 2px; }
.flow-group-cards { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); }
</style>
