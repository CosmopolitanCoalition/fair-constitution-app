<script setup>
/**
 * Frame/Search — the search page of the frame (work row W-0930, GET /search?q=).
 * It shows the pages and the items that fit the words: bills, cases, organizations and places.
 * The search field of the frame, the shortcut "/" and a spoken "search for ..." all lead here.
 */
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import SearchResults from '@/Components/Frame/SearchResults.vue';
import { canSearch, resultRows, searchHref } from '@/lib/frameSearch.js';

const props = defineProps({ results: { type: Object, default: () => ({ q: '', short: true, pages: [], items: [] }) }, min: { type: Number, default: 2 }, max: { type: Number, default: 80 } });
const { t } = useI18n({ useScope: 'global' });
const q = ref(props.results.q || '');
watch(() => props.results.q, value => { q.value = value || ''; });
const count = computed(() => resultRows(props.results).length);
function go() { if (canSearch(q.value)) router.visit(searchHref(q.value), { preserveState: true }); }
</script>

<template>
    <Head :title="t('c_frame.search_title')" />
    <div class="frame-page frame-search-page">
        <h1>{{ t('c_frame.search_title') }}</h1>
        <form role="search" class="frame-search-form" @submit.prevent="go">
            <Field :label="t('c_frame.search_label')" :hint="t('c_frame.search_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="q" type="search" class="field-input" autocomplete="off" enterkeyhint="search" :maxlength="max" :aria-describedby="describedBy">
                </template>
            </Field>
            <Btn type="submit" variant="primary" :disabled="!canSearch(q)">{{ t('c_frame.search_go') }}</Btn>
        </form>
        <p class="frame-search-status" role="status" aria-live="polite">
            <template v-if="results.short">{{ t('c_frame.search_hint') }}</template>
            <template v-else-if="!count">{{ t('c_frame.search_none', { q: results.q }) }}</template>
            <template v-else>{{ t('c_frame.search_count', { n: count, q: results.q }) }}</template>
        </p>
        <SearchResults :results="results" />
    </div>
</template>
