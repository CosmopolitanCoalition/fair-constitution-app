<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';

const { t, locale } = useI18n();
const busy = ref(false), error = ref('');
const flows = ref([]), runs = ref([]);
async function load() {
    busy.value = true; error.value = '';
    try {
        flows.value = (await wapi('/svc/workflows')).data;
        runs.value = (await wapi('/svc/executions')).data;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(load);
const graph = ref(null);
async function showGraph(id) {
    try {
        const g = (await wapi(`/svc/workflows/${id}`)).data;
        const minX = Math.min(...g.nodes.map(n => n.x)), minY = Math.min(...g.nodes.map(n => n.y));
        g.nodes = g.nodes.map(n => ({ ...n, x: n.x - minX + 10, y: n.y - minY + 10 }));
        const at = Object.fromEntries(g.nodes.map(n => [n.name, n]));
        g.links = g.links.filter(l => at[l.from] && at[l.to]).map(l => ({ x1: at[l.from].x + 170, y1: at[l.from].y + 30, x2: at[l.to].x, y2: at[l.to].y + 30 }));
        g.box = `0 0 ${Math.max(...g.nodes.map(n => n.x)) + 190} ${Math.max(...g.nodes.map(n => n.y)) + 80}`;
        graph.value = g;
    } catch (e) { error.value = e.message; }
}
useSpoken('list', cmd => {
    const [verb, n] = cmd.split(':');
    if (verb === 'open' && flows.value[Number(n) - 1]) showGraph(flows.value[Number(n) - 1].id);
});
const when = v => v ? parseTs(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : '';
const name = id => flows.value.find(f => String(f.id) === String(id))?.name || id;
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.pl_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <section v-if="flows.length" class="app-setting-card" aria-labelledby="pl-list">
            <h2 id="pl-list">{{ t('c_personal.pl_flows') }}</h2>
            <ul class="ws-list">
                <li v-for="f in flows" :key="f.id">
                    <strong>{{ f.name }}</strong>
                    <Btn variant="secondary" @click="showGraph(f.id)">{{ t('c_personal.pl_show') }}</Btn>
                    <span class="muted"> · {{ f.active ? t('c_personal.pl_active') : t('c_personal.pl_inactive') }} · {{ t('c_personal.pl_nodes', { n: f.nodes }) }}</span>
                    <span v-if="f.last"> · {{ f.last.status }} {{ when(f.last.at) }}</span>
                </li>
            </ul>
        </section>
        <section v-if="runs.length" class="app-setting-card" aria-labelledby="pl-runs">
            <h2 id="pl-runs">{{ t('c_personal.pl_runs') }}</h2>
            <ul class="ws-list"><li v-for="r in runs" :key="r.id">{{ name(r.workflow) }} · {{ r.status }} · {{ when(r.started) }}</li></ul>
        </section>
        <Btn variant="secondary" class="pl-refresh" :disabled="busy" @click="load">{{ t('c_personal.svc_refresh') }}</Btn>
        <section v-if="graph" class="app-setting-card" aria-labelledby="pg">
            <h2 id="pg">{{ graph.name }}</h2>
            <svg :viewBox="graph.box" class="pg" role="img" :aria-label="graph.name">
                <line v-for="(l, k) in graph.links" :key="k" :x1="l.x1" :y1="l.y1" :x2="l.x2" :y2="l.y2" stroke="currentColor" stroke-width="2" />
                <g v-for="n in graph.nodes" :key="n.name" :opacity="n.off ? 0.45 : 1">
                    <rect :x="n.x" :y="n.y" width="170" height="60" rx="10" fill="none" stroke="currentColor" stroke-width="2" />
                    <text :x="n.x + 85" :y="n.y + 26" text-anchor="middle" fill="currentColor" font-size="14">{{ n.name.slice(0, 22) }}</text>
                    <text :x="n.x + 85" :y="n.y + 46" text-anchor="middle" fill="currentColor" font-size="12" opacity="0.7">{{ n.kind }}</text>
                </g>
            </svg>
        </section>
    </PageScaffold>
</template>

<style scoped>
.pg { width: 100%; height: auto; max-height: 60vh; }
/* This button sits between two cards, so it sets its own tap height. */
.pl-refresh { min-block-size: var(--target-min); justify-self: start; }
</style>
