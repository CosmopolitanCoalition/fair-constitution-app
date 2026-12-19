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
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowCard from '@/Components/Flows/FlowCard.vue';
import FlowOffers from '@/Components/Flows/FlowOffers.vue';
import { groupFlows } from '@/flows/launch.js';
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
});

const { t, te } = useI18n({ useScope: 'global' });
const groups = computed(() => groupFlows(props.flows));
const groupName = (g) => (te('c_flow_launch.group_' + g.replace(/-/g, '_')) ? t('c_flow_launch.group_' + g.replace(/-/g, '_')) : g);
const byId = computed(() => Object.fromEntries(props.flows.map((c) => [c.id, c])));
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

        <EmptyState v-if="!groups.length" icon="graduation-cap" :title="t('c_flow_launch.empty')" />
        <section v-for="g in groups" :key="g.group" class="flow-group" :aria-labelledby="'flow-group-' + g.group">
            <h2 :id="'flow-group-' + g.group" class="frame-card-head flow-group-h">{{ groupName(g.group) }}</h2>
            <div class="flow-group-cards">
                <FlowCard v-for="c in g.flows" :key="c.id" :card="c" :level="3" :progress="progressOf(c.id)" />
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
.flow-group-cards { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); }
</style>
