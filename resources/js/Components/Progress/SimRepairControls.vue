<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
const { t } = useI18n()
const props = defineProps({ run: Object, allowed: Boolean })
const report = ref(null), busy = ref(false), error = ref(''), scopes = ref('')
async function load(after = null) {
    if (!props.allowed || !props.run?.id) return
    busy.value = true; error.value = ''
    try {
        const response = await csrfFetch(`/api/simworld/repair/${props.run.id}${after ? `?after=${encodeURIComponent(after)}` : ''}`)
        if (!response.ok) throw new Error(t('c_pagewords.world_repair.err_read'))
        report.value = await response.json()
    } catch (e) { error.value = e.message } finally { busy.value = false }
}
async function submit(apply = false) {
    busy.value = true; error.value = ''
    try {
        const response = await csrfFetch('/api/simworld/repair', { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(apply ? { apply: props.run.id } : { source: report.value?.source_run_id || props.run.id, scopes: scopes.value.split(/[\s,]+/).filter(Boolean) }) })
        const result = await response.json()
        if (!response.ok || !result.ok) throw new Error(result.reason || result.message || t('c_pagewords.world_repair.err_request'))
        if (apply) await load()
    } catch (e) { error.value = e.message } finally { busy.value = false }
}
watch(() => [props.run?.id, props.run?.phase, props.run?.status, props.allowed], () => load(), { immediate: true })
</script>

<template>
    <section v-if="allowed && run && (run.status === 'done' || report?.source_run_id)" class="rounded-lg border border-amber-700/50 bg-gray-900 p-4 space-y-3">
        <h2 class="font-semibold text-white">{{ t('c_pagewords.world_repair.title') }}</h2>
        <p class="text-sm text-gray-300">{{ t('c_pagewords.world_repair.body') }}</p>
        <p v-if="report?.pilot" class="text-sm text-amber-200">{{ t('c_pagewords.world_repair.pilot') }}</p>
        <SortedRows v-if="report?.summary?.complete" :rows="Object.entries(report.summary.categories).map(([category, count]) => ({ category, count }))" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="text-sm w-full text-start">
            <caption class="text-start pb-2">{{ t('c_pagewords.world_repair.inspected', { n: report.summary.scopes }) }}</caption>
            <thead><tr><SortTh :sort="tableSort" col="category" scope="col">{{ t('c_pagewords.world_repair.col_category') }}</SortTh><SortTh :sort="tableSort" col="count" scope="col">{{ t('c_pagewords.world_repair.col_scopes') }}</SortTh></tr></thead>
            <tbody><tr v-for="row in sortedRows" :key="row.category"><th scope="row" class="font-normal">{{ row.category.replaceAll('_', ' ') }}</th><td>{{ row.count }}</td></tr></tbody>
        </table></SortedRows>
        <div v-if="run.status === 'done'" class="space-y-2">
            <label class="block text-sm text-gray-300">{{ t('c_pagewords.world_repair.pilot_ids') }}
                <textarea v-model="scopes" rows="2" class="mt-1 block w-full bg-gray-950 rounded border border-gray-600 p-2" />
            </label>
            <p class="text-xs text-gray-400">{{ t('c_pagewords.world_repair.pilot_ids_hint') }}</p>
            <button :disabled="busy" class="rounded bg-amber-700 px-3 py-2 disabled:opacity-50" @click="submit(false)">{{ t('c_pagewords.world_repair.create') }}</button>
        </div>
        <div v-if="report?.source_run_id" class="flex flex-wrap gap-2">
            <button :disabled="busy" class="rounded border border-gray-500 px-3 py-2" @click="load()">{{ t('c_pagewords.world_repair.refresh') }}</button>
            <button v-if="report.plan_complete && !report.authorized" :disabled="busy" class="rounded bg-emerald-700 px-3 py-2" @click="submit(true)">{{ t('c_pagewords.world_repair.apply') }}</button>
        </div>
        <p v-if="busy" role="status" class="text-sm text-gray-300">{{ t('c_loading.loading') }}</p>
        <p v-if="error" role="alert" class="text-sm text-red-300">{{ error }}</p>
        <details v-for="item in report?.items || []" :key="item.unit_key" class="border-t border-gray-700 pt-2 text-sm">
            <summary class="cursor-pointer">{{ item.jurisdiction_id }} · {{ item.status }} <span v-if="item.reason">· {{ item.reason }}</span></summary>
            <pre class="mt-2 overflow-auto whitespace-pre-wrap text-xs text-gray-300">{{ JSON.stringify(item.metrics, null, 2) }}</pre>
        </details>
        <button v-if="report?.next" :disabled="busy" class="rounded border border-gray-500 px-3 py-2" @click="load(report.next)">{{ t('c_pagewords.world_repair.next') }}</button>
    </section>
</template>
