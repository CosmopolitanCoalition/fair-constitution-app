<script setup>
/**
 * Kept screen pictures (W-0566). When a person shares a picture of their screen with the assistant
 * and ticks "keep", the picture is stored in their private files and listed here. Only that person
 * sees this list. They download or delete each picture.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ pictures: Array, max: Number });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const list = ref(props.pictures || []);
const busy = ref(false), error = ref(''), notice = ref('');
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const size = bytes => `${Math.max(1, Math.round(bytes / 1024))} KB`;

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
    <SettingsShell :title="t('c_personal.shr_page_title')">
        <template #intro>{{ t('c_personal.shr_page_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!list.length" class="muted">{{ t('c_personal.shr_page_empty') }}</p>
        <template v-else>
            <p class="muted">{{ t('c_personal.shr_page_count', { n: list.length, max }) }}</p>
            <ul class="shr-list">
                <li v-for="p in list" :key="p.id" class="shr-item">
                    <img :src="p.url" :alt="t('c_personal.shr_page_alt', { when: when(p.kept_at) })" loading="lazy">
                    <div class="shr-meta">
                        <strong>{{ p.name }}</strong>
                        <span class="muted">{{ when(p.kept_at) }} · {{ size(p.bytes) }}</span>
                        <span v-if="p.page" class="muted">{{ t('c_personal.shr_page_from', { page: p.page }) }}</span>
                        <div class="shr-actions">
                            <a class="btn btn--secondary btn--sm" :href="p.url" :download="p.name">{{ t('c_personal.shr_page_download') }}</a>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(p)">{{ t('c_personal.shr_page_delete') }}</Btn>
                        </div>
                    </div>
                </li>
            </ul>
        </template>
    </SettingsShell>
</template>

<style scoped>
.shr-list { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-4); }
.shr-item { display: flex; flex-wrap: wrap; gap: var(--space-4); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-sm); background: var(--gov-surface); }
.shr-item img { inline-size: min(16rem, 100%); block-size: auto; border: 1px solid var(--gov-border); border-radius: var(--radius-sm); }
.shr-meta { display: flex; flex-direction: column; gap: .3rem; min-inline-size: 12rem; }
.shr-actions { display: flex; gap: .4rem; margin-block-start: .4rem; }
</style>
