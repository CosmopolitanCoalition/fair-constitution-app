<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';

const { t } = useI18n();
const snap = ref(null), error = ref('');
let timer = null;

async function load() {
    try {
        const r = await fetch('/node/health/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(`Request failed (${r.status})`);
        snap.value = await r.json(); error.value = '';
    } catch (e) { error.value = e.message; }
}
onMounted(() => { load(); timer = setInterval(load, 10000); });
onBeforeUnmount(() => clearInterval(timer));

const gb = n => (n / 1073741824).toFixed(1);
const uptime = computed(() => {
    const s = snap.value?.uptime_seconds || 0;
    return t('c_personal.health_up_fmt', { d: Math.floor(s / 86400), h: Math.floor((s % 86400) / 3600) });
});
const bars = computed(() => {
    if (!snap.value) return [];
    const s = snap.value;
    return [
        { key: 'mem', label: t('c_personal.health_memory'), pct: s.memory.pct, detail: `${gb(s.memory.used)} / ${gb(s.memory.total)} GB` },
        { key: 'swap', label: t('c_personal.health_swap'), pct: s.swap.pct, detail: `${gb(s.swap.used)} / ${gb(s.swap.total)} GB` },
        ...s.disks.map((d, i) => ({ key: `d${i}`, label: d.label, pct: d.pct, detail: `${gb(d.used)} / ${gb(d.total)} GB` })),
    ];
});
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.health_intro') }}</template>
        <section v-if="snap" class="app-setting-card" aria-labelledby="hh">
            <h2 id="hh">{{ t('c_personal.health_title') }}</h2>
            <p>{{ t('c_personal.health_load') }}: {{ snap.load.join(' · ') }} ({{ t('c_personal.health_cores', { n: snap.cores }) }})</p>
            <p>{{ t('c_personal.health_uptime') }}: {{ uptime }}</p>
            <div v-for="b in bars" :key="b.key" class="hb">
                <span>{{ b.label }}: {{ b.pct }}% <span class="muted">{{ b.detail }}</span></span>
                <progress max="100" :value="b.pct" :aria-label="b.label"></progress>
            </div>
        </section>
        <p v-else class="muted">{{ t('c_loading.loading') }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.hb { display: grid; gap: 0.25rem; margin-block: 0.75rem; }
.hb progress { width: 100%; }
</style>
