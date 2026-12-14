<script setup>
/**
 * Lane sites (W-0748): the list of sites a person edits. A site extends the profile of its owner:
 * the person, a household they head, an organization they act for, or the community of this node
 * for the node operator. An owner with no site gets a short form to make one.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ view: Object });
const { t } = useI18n();
const state = ref(props.view);
const busy = ref(false), error = ref('');
const forms = ref({}); // owner key -> { slug, title }
const key = (o) => `${o.type}:${o.id}`;
const form = (o) => (forms.value[key(o)] ??= { slug: '', title: o.label || '' });

async function make(o) {
    busy.value = true; error.value = '';
    try {
        const f = form(o);
        const r = await csrfFetch('/settings/sites', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ owner_type: o.type, owner_id: o.id, slug: f.slug, title: f.title }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        window.location.href = `/settings/sites/${j.id}`;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <SettingsShell current="sites" :title="t('c_personal.sit_title')">
        <template #intro>{{ t('c_personal.sit_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.sit_not_ready') }}</p>

        <section v-for="row in state.owners" :key="key(row.owner)" class="app-setting-card" :aria-label="row.owner.label">
            <h3>{{ row.owner.label }} <span class="settings-pill">{{ t(`c_personal.sit_owner_${row.owner.type}`) }}</span></h3>
            <template v-if="row.site">
                <p>
                    <strong>{{ row.site.title }}</strong>
                    <span class="settings-pill">{{ t(row.site.published ? 'c_personal.sit_state_published' : 'c_personal.sit_state_draft') }}</span>
                </p>
                <p v-if="row.site.published" class="muted">{{ t('c_personal.sit_public_at') }} <a :href="row.site.address" target="_blank" rel="noopener">{{ row.site.address }}</a></p>
                <Btn :as="Link" variant="primary" :href="`/settings/sites/${row.site.id}`">{{ t('c_personal.sit_edit') }}</Btn>
            </template>
            <form v-else-if="state.ready" @submit.prevent="make(row.owner)">
                <p class="muted">{{ t('c_personal.sit_none_yet') }}</p>
                <Field :id="`sit-title-${key(row.owner)}`" :label="t('c_personal.sit_f_site_title')"><template #control="{ id }"><input :id="id" v-model="form(row.owner).title" type="text" maxlength="120" required class="field-input"></template></Field>
                <Field :id="`sit-slug-${key(row.owner)}`" :label="t('c_personal.sit_f_slug')" :hint="t('c_personal.sit_slug_hint')"><template #control="{ id }"><input :id="id" v-model="form(row.owner).slug" type="text" maxlength="40" pattern="[a-z0-9][a-z0-9-]{1,38}[a-z0-9]" autocomplete="off" spellcheck="false" required class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_make') }}</Btn>
            </form>
        </section>
    </SettingsShell>
</template>
