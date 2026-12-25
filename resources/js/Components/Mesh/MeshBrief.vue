<script setup>
/** Mesh/MeshBrief - W-1116. The short form of the mesh status page, for the Box health page. It reads once a minute. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import AttentionList from '@/Components/Mesh/AttentionList.vue';
import { PAGE } from '@/lib/meshStatus.js';

const { t } = useI18n();
const mesh = ref(null);
let timer = null;
async function load() {
    try {
        const r = await fetch('/settings/mesh-health/brief', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) mesh.value = await r.json();
    } catch { /* The next read tries again. What was read before stays. */ }
}
onMounted(() => { load(); timer = setInterval(load, 60000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <section v-if="mesh?.ready" class="app-setting-card" aria-labelledby="hmesh">
        <h2 id="hmesh">{{ t('c_personal.mst_brief_title') }}</h2>
        <p>{{ mesh.linked ? t('c_personal.mst_brief_count', { answer: mesh.answer, linked: mesh.linked }, mesh.linked) : t('c_personal.mhl_no_nodes') }}</p>
        <AttentionList :attention="mesh.attention" />
        <Link :href="PAGE">{{ t('c_personal.mst_open_page') }}</Link>
    </section>
</template>
