<script setup>
/**
 * Learn/Flows — Learn by doing (lane GF4, GET /learn/flows): every guided flow, grouped by role,
 * with its practice state. The catalogue of the interactive lessons.
 *
 * The list is read from the flow files (resources/flows/<id>.json through
 * App\Services\Flows\FlowLaunch::all): a new flow file shows here with no code change. Its group
 * is the file's `group`; a group this page does not order yet comes after the known ones.
 * Reading is open to everyone; the card says when the act itself is not open to the person.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowCard from '@/Components/Flows/FlowCard.vue';
import { groupFlows } from '@/flows/launch.js';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, default: null },
    flows: { type: Array, default: () => [] },
    signed_in: { type: Boolean, default: false },
});

const { t, te } = useI18n({ useScope: 'global' });
const groups = computed(() => groupFlows(props.flows));
const groupName = (g) => (te('c_flow_launch.group_' + g.replace(/-/g, '_')) ? t('c_flow_launch.group_' + g.replace(/-/g, '_')) : g);
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_flow_launch.title')" :area="t('c_civic_frame.area_learning')">
        <template #intro>{{ t('c_flow_launch.intro') }}</template>
        <template #about><p>{{ t('c_flow_launch.about') }}</p></template>

        <EmptyState v-if="!groups.length" icon="graduation-cap" :title="t('c_flow_launch.empty')" />
        <section v-for="g in groups" :key="g.group" class="flow-group" :aria-labelledby="'flow-group-' + g.group">
            <h2 :id="'flow-group-' + g.group" class="frame-card-head flow-group-h">{{ groupName(g.group) }}</h2>
            <div class="flow-group-cards">
                <FlowCard v-for="c in g.flows" :key="c.id" :card="c" :level="3" />
            </div>
        </section>
    </CivicPage>
</template>

<style scoped>
.flow-group { margin-block-start: var(--space-4); }
.flow-group-h { margin: 0 0 var(--space-2); font-size: var(--text-xl); }
.flow-group-cards { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); }
</style>
