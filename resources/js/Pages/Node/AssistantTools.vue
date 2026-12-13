<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import NodeNav from '@/Components/Node/NodeNav.vue';
import PreviewBanner from '@/Components/Node/PreviewBanner.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { useNodeChoices } from '@/lib/nodeChoices.js';

const props = defineProps({
    tools: Array, classes: Array, levels: Array, inventory: Array,
    // What the permission check says right now for the signed-in person, by tool id.
    access: { type: Object, default: () => ({}) },
    toolkits: { type: Array, default: () => [] },
    refusals: { type: Array, default: () => [] },
});
const { t } = useI18n();
const choices = useNodeChoices('tools', { off: {} });
const tone = s => ({ built: 'success', partial: 'warning', planned: 'neutral' })[s] || 'neutral';
const classTone = c => ({ R: 'success', W: 'info', A: 'warning' })[c] || 'neutral';
// The server gives a refusal as a reason code. The sentence shown is the translated one.
const REASONS = ['switched-off', 'kit-off', 'role-not-held', 'not-a-member', 'guest-read-only', 'guest-not-shared', 'owner-policy-not-set', 'community-read-only', 'vault-is-never-read', 'not-built'];
const why = reason => {
    if ((reason || '').startsWith('missing-right')) return t('c_personal.apm_why_missing_right');
    return t('c_personal.apm_why_' + (REASONS.includes(reason) ? reason : 'not-built').replaceAll('-', '_'));
};
const toolName = id => props.tools.find(x => x.id === id)?.name || id || t('c_personal.apm_no_tool');
const when = at => { const d = new Date(at); return isNaN(d) ? at : d.toLocaleString(); };
const enabled = computed(() => props.tools.filter(x => !choices.value.off[x.id]).length);
</script>

<template>
    <PageScaffold :title="t('c_node.tools.title', 'Assistant tools')">
        <template #intro>{{ t('c_node.tools.intro', 'Every capability is one tool in a catalog. A voice, a phone call and the app all use the same tool. Each tool has a safety class and a lowest surface level.') }}</template>
        <NodeNav current="tools" />
        <PreviewBanner />

        <section class="app-setting-card" aria-labelledby="t-key">
            <h2 id="t-key">{{ t('c_node.tools.key', 'Safety classes and surface levels') }}</h2>
            <ul>
                <li v-for="c in classes" :key="c.id"><StatusBadge :tone="classTone(c.id)">{{ c.id }}</StatusBadge> <strong>{{ c.label }}</strong> <span class="muted">{{ c.note }}</span></li>
            </ul>
            <ul>
                <li v-for="l in levels" :key="l.id"><strong>{{ l.id }}</strong> {{ l.label }} <span class="muted">{{ l.note }}</span></li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="t-cat">
            <h2 id="t-cat">{{ t('c_node.tools.catalog', 'Tool catalog') }} <small class="muted">{{ enabled }} / {{ tools.length }} {{ t('c_node.tools.enabled', 'enabled') }}</small></h2>
            <table>
                <thead><tr>
                    <th>{{ t('c_node.tools.on', 'On') }}</th><th>{{ t('c_node.tools.name', 'Tool') }}</th><th>{{ t('c_node.tools.class', 'Class') }}</th>
                    <th>{{ t('c_node.tools.min', 'Lowest surface') }}</th><th>{{ t('c_node.tools.phrases', 'Example phrases') }}</th><th>{{ t('c_node.tools.status', 'Status') }}</th><th>{{ t('c_personal.apm_now') }}</th>
                </tr></thead>
                <tbody>
                    <tr v-for="x in tools" :key="x.id">
                        <td><input type="checkbox" :checked="!choices.off[x.id]" :aria-label="x.name" @change="choices.off[x.id] = !$event.target.checked"></td>
                        <td><strong>{{ x.name }}</strong><br><span class="muted">{{ x.does }}</span></td>
                        <td><StatusBadge :tone="classTone(x.class)">{{ x.class }}</StatusBadge></td>
                        <td>{{ x.min_surface }}</td>
                        <td>{{ x.phrases.join('; ') || '-' }}</td>
                        <td><StatusBadge :tone="tone(x.status)">{{ x.status }}</StatusBadge></td>
                        <td>
                            <template v-if="access[x.id]">
                                <StatusBadge :tone="access[x.id].allowed ? 'success' : 'neutral'">{{ access[x.id].allowed ? t('c_personal.apm_allowed') : t('c_personal.apm_refused') }}</StatusBadge>
                                <span v-if="!access[x.id].allowed" class="muted"><br>{{ why(access[x.id].reason) }}</span>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="muted">{{ t('c_node.tools.draft', 'If no tool fits, the assistant does not improvise. It drafts a new tool, inactive, tests it in dry mode, and waits for your approval to publish.') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="t-apm">
            <h2 id="t-apm">{{ t('c_personal.apm_title') }}</h2>
            <p class="muted">{{ t('c_personal.apm_intro') }}</p>
            <p><strong>{{ t('c_personal.apm_toolkits') }}</strong>
                <StatusBadge v-for="k in toolkits" :key="k" tone="success">{{ t('c_personal.apm_kit_' + k) }}</StatusBadge>
            </p>
            <h3>{{ t('c_personal.apm_refusals') }}</h3>
            <p v-if="!refusals.length" class="muted">{{ t('c_personal.apm_refusals_none') }}</p>
            <table v-else>
                <thead><tr><th>{{ t('c_personal.apm_col_when') }}</th><th>{{ t('c_personal.apm_col_what') }}</th><th>{{ t('c_personal.apm_col_why') }}</th></tr></thead>
                <tbody>
                    <tr v-for="(r, i) in refusals" :key="i">
                        <td>{{ when(r.at) }}</td>
                        <td>{{ r.tool ? toolName(r.tool) : (r.store || t('c_personal.apm_no_tool')) }}</td>
                        <td>{{ why(r.reason) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section class="app-setting-card" aria-labelledby="t-inv">
            <h2 id="t-inv">{{ t('c_node.tools.inventory', 'From the standalone assistant app to this app') }}</h2>
            <table>
                <thead><tr><th>{{ t('c_node.tools.tab', 'Tab') }}</th><th>{{ t('c_node.tools.there', 'There') }}</th><th>{{ t('c_node.tools.here', 'Here') }}</th><th>{{ t('c_node.tools.status', 'Status') }}</th><th>{{ t('c_node.tools.item', 'Work item') }}</th></tr></thead>
                <tbody>
                    <tr v-for="i in inventory" :key="i.id">
                        <td><strong>{{ i.name }}</strong></td><td>{{ i.jarvis }}</td><td>{{ i.here }}</td>
                        <td><StatusBadge :tone="tone(i.status)">{{ i.status }}</StatusBadge></td><td>{{ i.item }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </PageScaffold>
</template>
