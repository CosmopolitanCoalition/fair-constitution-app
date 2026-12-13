<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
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
        <section v-if="snap?.backup_problems?.length" class="app-setting-card" aria-labelledby="hb" role="alert">
            <h2 id="hb">{{ t('c_personal.bkd_health_title') }}</h2>
            <p v-for="(p, i) in snap.backup_problems" :key="i" class="field-error">
                {{ t(p.what === 'delivery' ? 'c_personal.bkd_health_delivery_failed' : 'c_personal.bkd_health_check_failed', { kind: t(`c_personal.bkd_kind_${p.kind}`) }) }}
                <span v-if="p.detail" class="muted"> {{ p.detail }}</span>
            </p>
            <Link href="/node/backups">{{ t('c_personal.bkd_health_open') }}</Link>
        </section>
        <template v-if="snap?.system">
            <section class="app-setting-card" aria-labelledby="hp">
                <h2 id="hp">{{ t('c_personal.health_programs') }}</h2>
                <table class="ht">
                    <thead><tr><th scope="col">{{ t('c_personal.health_name') }}</th><th scope="col">{{ t('c_personal.health_cpu') }}</th><th scope="col">{{ t('c_personal.health_memory') }}</th></tr></thead>
                    <tbody><tr v-for="(p, i) in snap.system.processes" :key="i"><td>{{ p.name }}</td><td>{{ p.cpu }}%</td><td>{{ p.mem }}%</td></tr></tbody>
                </table>
            </section>
            <section class="app-setting-card" aria-labelledby="hc">
                <h2 id="hc">{{ t('c_personal.health_containers') }}</h2>
                <table class="ht"><tbody>
                    <tr v-for="c in snap.system.containers" :key="c.name"><td>{{ c.name }}</td><td>{{ c.status }}</td></tr>
                    <tr v-for="s in snap.system.services" :key="s.name"><td>{{ s.name }}</td><td>{{ s.state }}</td></tr>
                </tbody></table>
            </section>
        </template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.hb { display: grid; gap: 0.25rem; margin-block: 0.75rem; }
.hb progress { width: 100%; }
.ht { width: 100%; border-collapse: collapse; } .ht th, .ht td { text-align: start; padding: 0.25rem 0.75rem 0.25rem 0; overflow-wrap: anywhere; }
</style>
