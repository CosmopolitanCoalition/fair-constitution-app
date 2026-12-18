<script setup>
/**
 * Frame/SpacePages — every page of one space, by area (lane F1). It reads the page registry
 * (registry/surfaces.js) and the one owner of the spaces (lib/spaces.js), so a page added to
 * the registry shows on its space home without a change here. Closed by default.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { AREAS, PAGES } from '@/registry/surfaces.js';
import { registryPagesOf } from '@/lib/spaces.js';

const props = defineProps({ space: { type: String, required: true } });
const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const off = computed(() => new Set(page.props.nodeKits?.off_paths ?? []));
const groups = computed(() => registryPagesOf(props.space, PAGES, AREAS)
    .map((g) => ({ ...g, items: g.items.filter((p) => !off.value.has(p.href.split('?')[0])) }))
    .filter((g) => g.items.length));
</script>

<template>
    <details class="frame-allpages">
        <summary>{{ t('c_frame.all_pages') }}</summary>
        <div class="frame-allpages-groups">
            <section v-for="g in groups" :key="g.key">
                <h3>{{ t(g.titleKey, g.title) }}</h3>
                <ul>
                    <li v-for="p in g.items" :key="p.id"><Link :href="p.href">{{ t(p.labelKey, p.label) }}</Link></li>
                </ul>
            </section>
        </div>
    </details>
</template>
