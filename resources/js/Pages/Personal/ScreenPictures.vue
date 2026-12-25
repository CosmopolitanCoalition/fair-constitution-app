<script setup>
/**
 * Kept screen pictures (W-0566). When a person shares a picture of their screen with the assistant
 * and ticks "keep", the picture is stored in their private files and listed here. Only that person
 * sees this list. They download or delete each picture.
 */
import { sizeIn } from '@/lib/fileSize.js';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

const props = defineProps({ pictures: Array, max: Number });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const list = ref(props.pictures || []);
const busy = ref(false), error = ref(''), notice = ref('');
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const size = bytes => sizeIn(Math.max(1, Math.round(bytes / 1024)), 'KB');

async function remove(p) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/workspace/screen-pictures/${p.id}`, { method: 'DELETE', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        list.value = j.pictures;
        notice.value = t('c_personal.shr_page_deleted');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <MePage settings :title="t('c_personal.shr_page_title')">
        <template #intro>{{ t('c_personal.shr_page_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="shr-list">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="image" size="sm" /></span>
                <h2 id="shr-list">{{ t('c_personal.shr_page_title') }}</h2>
                <span v-if="list.length" class="frame-chip"><Icon name="image" size="sm" />{{ t('c_personal.shr_page_count', { n: list.length, max, count: max }) }}</span>
            </div>
            <EmptyState v-if="!list.length" icon="image" :title="t('c_me.scp_none_title')" :body="t('c_personal.shr_page_empty')">
                <a class="btn btn--ghost btn--sm" href="/workspace/jarvis"><Icon name="sparkles" size="sm" />{{ t('c_me.scp_open_assistant') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="p in list" :key="p.id" class="frame-row shr-row">
                    <img class="me-thumb shr-thumb" :src="p.url" :alt="t('c_personal.shr_page_alt', { when: when(p.kept_at) })" loading="lazy">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ when(p.kept_at) }} · {{ size(p.bytes) }}</span>
                        <span v-if="p.page" class="frame-row-s">{{ t('c_personal.shr_page_from', { page: p.page }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <a class="btn btn--secondary btn--sm" :href="p.url" :download="p.name"><Icon name="arrow-down" size="sm" />{{ t('c_personal.shr_page_download') }}</a>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(p)"><Icon name="x" size="sm" />{{ t('c_personal.shr_page_delete') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.shr-thumb { inline-size: clamp(5rem, 22vw, 10rem); block-size: auto; aspect-ratio: 16 / 10; border: 1px solid var(--gov-border); }
@media (max-width: 40rem) { .shr-thumb { inline-size: 100%; } }
</style>
