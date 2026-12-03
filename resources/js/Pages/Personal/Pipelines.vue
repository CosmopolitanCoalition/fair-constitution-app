<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';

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
                    <span class="muted"> · {{ f.active ? t('c_personal.pl_active') : t('c_personal.pl_inactive') }} · {{ t('c_personal.pl_nodes', { n: f.nodes }) }}</span>
                    <span v-if="f.last"> · {{ f.last.status }} {{ when(f.last.at) }}</span>
                </li>
            </ul>
        </section>
        <section v-if="runs.length" class="app-setting-card" aria-labelledby="pl-runs">
            <h2 id="pl-runs">{{ t('c_personal.pl_runs') }}</h2>
            <ul class="ws-list"><li v-for="r in runs" :key="r.id">{{ name(r.workflow) }} · {{ r.status }} · {{ when(r.started) }}</li></ul>
        </section>
        <button class="btn btn--secondary" :disabled="busy" @click="load">{{ t('c_personal.svc_refresh') }}</button>
    </PageScaffold>
</template>

<style scoped>.ws-list { list-style: none; padding: 0; } .ws-list li { margin-block: 0.4rem; overflow-wrap: anywhere; }</style>
