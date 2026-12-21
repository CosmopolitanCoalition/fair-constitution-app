<script setup>
/**
 * Work row W-0936: the photo or the file an advocate attached to evidence or a brief, on the
 * docket of a case. A picture shows small and opens whole by a press; every file is a plain link
 * with its name and its size, so a finger, the keys and a remote reach it.
 */
import { useI18n } from 'vue-i18n';
import { sizeParts } from '@/lib/filingFiles.js';

defineProps({
    /** [{ id, name, mime, bytes, image, href }] */
    files: { type: Array, default: () => [] },
});
const { t } = useI18n();
const size = (bytes) => { const p = sizeParts(bytes); return t('c_civic_courts.ff_' + p.key, { n: p.n }); };
</script>

<template>
    <ul v-if="files.length" class="filing-files" :aria-label="t('c_civic_courts.ff_list')">
        <li v-for="file in files" :key="file.id" class="filing-files__row">
            <a v-if="file.image" :href="file.href" target="_blank" rel="noopener" class="filing-files__thumb" :aria-label="t('c_civic_courts.ff_picture', { name: file.name })">
                <img :src="file.href" :alt="t('c_civic_courts.ff_picture', { name: file.name })" loading="lazy" />
            </a>
            <a :href="file.href" target="_blank" rel="noopener" class="filing-files__link">{{ file.name }}</a>
            <span class="filing-files__size">{{ size(file.bytes) }}</span>
        </li>
    </ul>
</template>

<style scoped>
.filing-files { list-style: none; margin: var(--space-2, .5rem) 0 0; padding: 0; display: grid; gap: var(--space-2, .5rem); }
.filing-files__row { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, .5rem); }
.filing-files__thumb img { display: block; inline-size: 6rem; block-size: 4.5rem; object-fit: cover; border-radius: var(--radius-md, .4rem); border: 1px solid var(--gov-border); }
.filing-files__link { min-block-size: var(--target-min, 2.75rem); display: inline-flex; align-items: center; overflow-wrap: anywhere; }
.filing-files__size { color: var(--gov-fg-muted); font-size: var(--text-sm, .875rem); }
</style>
