<script setup>
/**
 * W-0827. On the posts page: a person brings their own posts in from the export file of another
 * platform. Each post takes its original date. The person chooses who reads them. A large file
 * comes in over several sends of the same file; the posts that came in before are skipped.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

const emit = defineEmits(['imported']);
const { t } = useI18n();
const file = ref(null), audience = ref('me'), busy = ref(false), error = ref(''), result = ref(null);

async function send() {
    if (!file.value) return;
    busy.value = true; error.value = ''; result.value = null;
    try {
        const form = new FormData();
        form.append('file', file.value);
        form.append('audience', audience.value);
        const r = await csrfFetch('/posts/import', { method: 'POST', headers: { Accept: 'application/json' }, body: form });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.state === 'not_ready' ? t('c_personal.pim_not_ready') : t('c_personal.pim_bad_file'));
        result.value = j;
        if (j.written > 0) emit('imported');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <section class="frame-card" aria-labelledby="pim-title">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="download" size="sm" /></span><h2 id="pim-title">{{ t('c_personal.pim_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.pim_hint') }}</p>
        <form class="pim-form" @submit.prevent="send">
            <Field :label="t('c_personal.pim_file')" :hint="t('c_personal.pim_file_hint')">
                <template #control="{ id, describedBy }"><input :id="id" type="file" class="field-input" accept=".json,application/json" required :aria-describedby="describedBy" @change="file = ($event.target.files || [])[0] || null"></template>
            </Field>
            <Field :label="t('c_personal.cpo_who')">
                <template #control="{ id }"><select :id="id" v-model="audience" class="select">
                    <option value="me">{{ t('c_personal.cpo_scope_me') }}</option>
                    <option value="public">{{ t('c_personal.cpo_scope_public') }}</option>
                </select></template>
            </Field>
            <div><Btn type="submit" variant="secondary" :disabled="busy || !file">{{ t('c_personal.pim_send') }}</Btn></div>
        </form>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <div v-if="result" role="status">
            <p>{{ t('c_personal.pim_done', { written: result.written, count: result.written, skipped: result.skipped, refused: result.refused, left_out: result.left_out }) }}</p>
            <p v-if="result.more">{{ t('c_personal.pim_more') }}</p>
        </div>
    </section>
</template>

<style scoped>
.pim-form { display: grid; gap: var(--space-3); max-inline-size: 36rem; }
</style>
