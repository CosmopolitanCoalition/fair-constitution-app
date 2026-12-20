<script setup>
/**
 * Frame/SearchResults — the result list of the search of the frame (work row W-0930), used by the
 * search field of the frame and by the search page. Each result is a link, so the keyboard, a
 * finger and the arrows of a TV remote reach it.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { pageById } from '@/registry/surfaces.js';
import { resultGroups, resultRows } from '@/lib/frameSearch.js';

const props = defineProps({ results: { type: Object, default: null } });
const emit = defineEmits(['picked']);
const { t } = useI18n({ useScope: 'global' });
/* The name of a page in the language of the screens, from the page registry. */
const pageName = (id, name) => { const p = pageById(id); return p ? t(p.labelKey || '', p.label || name) || name : name; };
const groups = computed(() => resultGroups(resultRows(props.results, pageName)));
</script>

<template>
    <div class="frame-search-results">
        <section v-for="g in groups" :key="g.group" class="frame-search-group">
            <h3>{{ t(g.titleKey) }}</h3>
            <ul>
                <li v-for="row in g.items" :key="row.key"><Link :href="row.href" class="frame-search-hit" @click="emit('picked', row)">{{ row.name }}</Link></li>
            </ul>
        </section>
    </div>
</template>
