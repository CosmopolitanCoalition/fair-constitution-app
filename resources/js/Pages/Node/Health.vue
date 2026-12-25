<script setup>
import { sizeIn } from '@/lib/fileSize.js';
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import MeshBrief from '@/Components/Mesh/MeshBrief.vue'; // Work row W-1116
import VoiceAccuracyCard from '@/Components/Node/VoiceAccuracyCard.vue'; // Lane voice-loop (W-0551)
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
import { fixedText, percentText } from '@/lib/numberText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const { t } = useI18n();
const snap = ref(null), error = ref('');
let timer = null;

async function load() {
    try {
        const r = await fetch('/node/health/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(t('c_pagewords.request_failed', { status: r.status }));
        snap.value = await r.json(); error.value = '';
    } catch (e) { error.value = e.message; }
}
// W-0514: the last stored measurement of the node's services. It changes about once an hour, so it is read once.
const measure = ref(null), measureRead = ref(false);
async function loadMeasure() {
    try {
        const r = await fetch('/node/health/measure', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) measure.value = (await r.json()).measure;
    } catch { /* The section then shows that there is no measurement. */ }
    measureRead.value = true;
}
onMounted(() => { load(); loadMeasure(); timer = setInterval(load, 10000); });
onBeforeUnmount(() => clearInterval(timer));

const gb = n => fixedText(n / 1073741824, 1);
// A size in the unit a person reads most easily.
const size = n => (n == null ? t('c_personal.nms_unknown') : n >= 1073741824 ? sizeIn(gb(n), 'GB') : sizeIn(n > 0 ? Math.max(1, Math.round(n / 1048576)) : 0, 'MB'));
const when = iso => lf.dateTime(iso);
const uptime = computed(() => {
    const s = snap.value?.uptime_seconds || 0;
    return t('c_personal.health_up_fmt', { d: Math.floor(s / 86400), count: Math.floor(s / 86400), h: Math.floor((s % 86400) / 3600) });
});
const bars = computed(() => {
    if (!snap.value) return [];
    const s = snap.value;
    return [
        { key: 'mem', label: t('c_personal.health_memory'), pct: s.memory.pct, detail: sizeIn(`${gb(s.memory.used)} / ${gb(s.memory.total)}`, 'GB') },
        { key: 'swap', label: t('c_personal.health_swap'), pct: s.swap.pct, detail: sizeIn(`${gb(s.swap.used)} / ${gb(s.swap.total)}`, 'GB') },
        ...s.disks.map((d, i) => ({ key: `d${i}`, label: d.label, pct: d.pct, detail: sizeIn(`${gb(d.used)} / ${gb(d.total)}`, 'GB') })),
    ];
});
</script>

<template>
    <NodeFrame page="node-health">
        <template #intro>{{ t('c_personal.health_intro') }}</template>
        <section v-if="snap" class="app-setting-card" aria-labelledby="hh">
            <h2 id="hh">{{ t('c_personal.health_title') }}</h2>
            <p>{{ t('c_personal.health_load') }}: {{ snap.load.join(' · ') }} ({{ t('c_personal.health_cores', { n: snap.cores }) }})</p>
            <p>{{ t('c_personal.health_uptime') }}: {{ uptime }}</p>
            <div v-for="b in bars" :key="b.key" class="hb">
                <span>{{ b.label }}: {{ percentText(b.pct) }} <span class="muted">{{ b.detail }}</span></span>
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
        <!-- Work row W-1116: the linked boxes in short, and the way to their page. -->
        <MeshBrief />
        <section v-if="measureRead" class="app-setting-card" aria-labelledby="hm">
            <h2 id="hm">{{ t('c_personal.nms_title') }}</h2>
            <p v-if="!measure" class="muted">{{ t('c_personal.nms_none') }}</p>
            <template v-else>
                <p>{{ t('c_personal.nms_intro', { when: when(measure.measured_at) }) }}</p>
                <p v-for="w in measure.warnings" :key="w.service" class="field-error" role="alert">
                    {{ t('c_personal.nms_process_warning', { service: w.service, n: w.processes, before: w.before }) }}
                </p>
                <h3>{{ t('c_personal.nms_kits_title') }}</h3>
                <p class="muted">{{ t('c_personal.nms_host_has', { size: size(measure.host.memory_bytes || null) }) }}</p>
                <SortedRows :rows="measure.kits" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="ht">
                    <thead><tr>
                        <SortTh :sort="tableSort" col="id" :value="(k) => t(`c_personal.nms_kit_${k.id}`)" scope="col">{{ t('c_personal.nms_kit') }}</SortTh>
                        <SortTh :sort="tableSort" col="memory_bytes" scope="col">{{ t('c_personal.nms_memory_need') }}</SortTh>
                        <SortTh :sort="tableSort" col="disk_bytes" scope="col">{{ t('c_personal.nms_disk_need') }}</SortTh>
                        <SortTh :sort="tableSort" col="fits" scope="col">{{ t('c_personal.nms_result') }}</SortTh>
                    </tr></thead>
                    <tbody><tr v-for="k in sortedRows" :key="k.id">
                        <td>{{ t(`c_personal.nms_kit_${k.id}`) }} <span class="muted">{{ k.on ? t('c_personal.nms_on') : t('c_personal.nms_off') }}</span></td>
                        <td>{{ size(k.memory_bytes) }}<span v-if="k.host_pct != null" class="muted"> {{ t('c_personal.nms_of_host', { pct: k.host_pct }) }}</span></td>
                        <td>{{ size(k.disk_bytes) }}</td>
                        <td>
                            {{ k.fits == null ? t('c_personal.nms_fit_unknown') : k.fits ? t('c_personal.nms_fits') : t('c_personal.nms_too_big') }}
                            <span v-if="k.not_measured.length" class="muted"> {{ t('c_personal.nms_not_measured', { list: listText(k.not_measured) }) }}</span>
                        </td>
                    </tr></tbody>
                </table></SortedRows>
                <p v-if="measure.kits.some(k => k.has_configured)" class="muted">{{ t('c_personal.nms_configured_note') }}</p>
                <h3>{{ t('c_personal.nms_services_title') }}</h3>
                <SortedRows :rows="measure.services" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="ht">
                    <thead><tr>
                        <SortTh :sort="tableSort" col="id" scope="col">{{ t('c_personal.nms_service') }}</SortTh>
                        <SortTh :sort="tableSort" col="memory_bytes" scope="col">{{ t('c_personal.health_memory') }}</SortTh>
                        <SortTh :sort="tableSort" col="processes" scope="col">{{ t('c_personal.nms_processes') }}</SortTh>
                        <SortTh :sort="tableSort" col="disk_bytes" scope="col">{{ t('c_personal.nms_disk') }}</SortTh>
                    </tr></thead>
                    <tbody><tr v-for="s in sortedRows" :key="s.id">
                        <td>{{ s.id }}</td>
                        <td>{{ size(s.memory_bytes) }}<span v-if="s.memory_limit_bytes" class="muted"> {{ t('c_personal.nms_limit', { size: size(s.memory_limit_bytes) }) }}</span></td>
                        <td>{{ s.processes ?? t('c_personal.nms_unknown') }}</td>
                        <td>{{ size(s.disk_bytes) }}</td>
                    </tr></tbody>
                </table></SortedRows>
                <template v-if="measure.host.disks.length">
                    <h3>{{ t('c_personal.nms_disks_title') }}</h3>
                    <p v-for="(d, i) in measure.host.disks" :key="i">
                        {{ listText(d.uses.map(u => t(`c_personal.nms_use_${u}`))) }}:
                        {{ t('c_personal.nms_disk_line', { free: size(d.free), total: size(d.total), pct: d.pct }) }}
                    </p>
                </template>
                <p class="muted">{{ t('c_personal.nms_how') }}</p>
            </template>
        </section>
        <VoiceAccuracyCard />
        <template v-if="snap?.system">
            <section class="app-setting-card" aria-labelledby="hp">
                <h2 id="hp">{{ t('c_personal.health_programs') }}</h2>
                <SortedRows :rows="snap.system.processes" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="ht">
                    <thead><tr><SortTh :sort="tableSort" col="name" scope="col">{{ t('c_personal.health_name') }}</SortTh><SortTh :sort="tableSort" col="cpu" scope="col">{{ t('c_personal.health_cpu') }}</SortTh><SortTh :sort="tableSort" col="mem" scope="col">{{ t('c_personal.health_memory') }}</SortTh></tr></thead>
                    <tbody><tr v-for="(p, i) in sortedRows" :key="i"><td>{{ p.name }}</td><td>{{ percentText(p.cpu) }}</td><td>{{ percentText(p.mem) }}</td></tr></tbody>
                </table></SortedRows>
            </section>
            <section class="app-setting-card" aria-labelledby="hc">
                <h2 id="hc">{{ t('c_personal.health_containers') }}</h2>
                <table v-stack-table class="ht"><tbody>
                    <tr v-for="c in snap.system.containers" :key="c.name"><td>{{ c.name }}</td><td>{{ c.status }}</td></tr>
                    <tr v-for="s in snap.system.services" :key="s.name"><td>{{ s.name }}</td><td>{{ s.state }}</td></tr>
                </tbody></table>
            </section>
        </template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </NodeFrame>
</template>

<style scoped>
.hb { display: grid; gap: 0.25rem; margin-block: 0.75rem; }
.hb progress { width: 100%; }
.ht { width: 100%; border-collapse: collapse; } .ht th, .ht td { text-align: start; padding: 0.25rem 0.75rem 0.25rem 0; overflow-wrap: anywhere; }
</style>
