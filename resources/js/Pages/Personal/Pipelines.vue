<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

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
// Lane R1: a run of a workflow that is gone reads in words, never as its id.
const name = id => flows.value.find(f => String(f.id) === String(id))?.name || t('c_me.pl_gone');
/* Lane R1: the state of a run in words, with a mark; an unknown state reads "not known", never the code. */
const RUN_LOOK = { success: ['ok', 'check'], error: ['warn', 'alert-triangle'], crashed: ['warn', 'alert-triangle'], running: ['info', 'refresh-cw'], waiting: ['info', 'clock'], new: ['info', 'clock'], canceled: ['muted', 'x'] };
const runLook = st => { const k = Object.prototype.hasOwnProperty.call(RUN_LOOK, st) ? st : 'unknown'; const [tone, icon] = RUN_LOOK[k] || ['muted', 'info']; return { tone, icon, word: t('c_me.pl_run_' + k) }; };
const loaded = ref(false);
onMounted(async () => { await load(); loaded.value = true; });
</script>

<template>
    <MePage page="workspace-pipelines">
        <template #intro>{{ t('c_personal.pl_intro') }}</template>
        <template #actions>
            <Btn variant="ghost" size="sm" :disabled="busy" @click="load"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.svc_refresh') }}</Btn>
        </template>
        <EmptyState v-if="error" icon="alert-triangle" :title="error" :body="t('c_me.pl_error_body')">
            <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
        </EmptyState>
        <EmptyState v-else-if="loaded && !flows.length" icon="list-checks" :title="t('c_me.pl_none')" :body="t('c_me.pl_none_body')">
            <a href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.svc_goto') }}</a>
        </EmptyState>
        <div v-if="flows.length || runs.length" class="frame-grid">
            <section v-if="flows.length" class="frame-card" aria-labelledby="pl-list">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="pl-list">{{ t('c_personal.pl_flows') }}</h2></div>
                <ul class="frame-list">
                    <li v-for="f in flows" :key="f.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ f.name }}</span>
                            <span class="frame-row-s">{{ t('c_personal.pl_nodes', { n: f.nodes }) }}<template v-if="f.last"> · {{ runLook(f.last.status).word }} {{ when(f.last.at) }}</template></span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="f.active ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="f.active ? 'check' : 'minus'" size="sm" />{{ f.active ? t('c_personal.pl_active') : t('c_personal.pl_inactive') }}</span>
                            <Btn variant="secondary" size="sm" @click="showGraph(f.id)">{{ t('c_personal.pl_show') }}</Btn>
                        </span>
                    </li>
                </ul>
            </section>
            <section v-if="runs.length" class="frame-card" aria-labelledby="pl-runs">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="pl-runs">{{ t('c_personal.pl_runs') }}</h2></div>
                <ul class="frame-list">
                    <li v-for="r in runs" :key="r.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ name(r.workflow) }}</span><span class="frame-row-s">{{ when(r.started) }}</span></span>
                        <span class="frame-chip" :class="'frame-chip--' + runLook(r.status).tone"><Icon :name="runLook(r.status).icon" size="sm" />{{ runLook(r.status).word }}</span>
                    </li>
                </ul>
            </section>
        </div>
        <section v-if="graph" class="frame-card" aria-labelledby="pg">
            <div class="frame-card-head"><h2 id="pg">{{ graph.name }}</h2></div>
            <svg :viewBox="graph.box" class="pg" role="img" :aria-label="graph.name">
                <line v-for="(l, k) in graph.links" :key="k" :x1="l.x1" :y1="l.y1" :x2="l.x2" :y2="l.y2" stroke="currentColor" stroke-width="2" />
                <g v-for="n in graph.nodes" :key="n.name" :opacity="n.off ? 0.45 : 1">
                    <rect :x="n.x" :y="n.y" width="170" height="60" rx="10" fill="none" stroke="currentColor" stroke-width="2" :stroke-dasharray="n.off ? '6 4' : null" />
                    <text :x="n.x + 85" :y="n.y + 26" text-anchor="middle" fill="currentColor" font-size="14">{{ n.name.slice(0, 22) }}</text>
                    <text :x="n.x + 85" :y="n.y + 46" text-anchor="middle" fill="currentColor" font-size="12" opacity="0.7">{{ n.kind }}</text>
                </g>
            </svg>
        </section>
    </MePage>
</template>

<style scoped>
.pg { inline-size: 100%; block-size: auto; max-block-size: 60vh; color: var(--gov-fg); }
</style>
