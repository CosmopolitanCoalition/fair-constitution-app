<script setup>
/**
 * Lane media-worker (W-0634). Content projects.
 *
 * A content project holds the recordings of one piece of work and what is made from them:
 * masters, cuts, caption files and translated caption files. You own a project, or an
 * organization you belong to owns it. The files stay in the media folder of the owner.
 * The members of an organization see its projects. Only its officers change them.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ ready: Boolean, projects: Array, organizations: Array });
const { t } = useI18n();
const st = ref({ projects: props.projects || [], organizations: props.organizations || [] });
const busy = ref(false), error = ref(''), notice = ref('');
const showArchived = ref(false);
const form = ref({ name: '', owner: '' });

// You can make a project for yourself, or for an organization where you are an officer.
const owners = computed(() => [
    { value: '', label: t('c_personal.mwk_owner_me') },
    ...st.value.organizations.filter(o => o.can_manage).map(o => ({ value: o.id, label: o.name })),
]);
const ownerName = p => (p.organization ? (p.organization.name || t('c_personal.mwk_owner_org')) : t('c_personal.mwk_owner_me'));

async function load() {
    try {
        const r = await fetch(`/workspace/content/list?archived=${showArchived.value ? 1 : 0}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        st.value = { projects: j.projects || [], organizations: j.organizations || [] };
    } catch (e) { error.value = e.message; }
}

async function create() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/workspace/content', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ name: form.value.name, organization_id: form.value.owner || null }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        form.value.name = '';
        showArchived.value = false;
        st.value = { projects: j.projects || [], organizations: j.organizations || st.value.organizations };
        notice.value = t('c_personal.mwk_project_made');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

function toggleArchived() { showArchived.value = !showArchived.value; load(); }
</script>

<template>
    <PageScaffold :title="t('c_personal.mwk_projects_title')">
        <template #intro>{{ t('c_personal.mwk_projects_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!ready" role="status" class="settings-notice">{{ t('c_personal.mwk_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="mwk-new">
            <h3 id="mwk-new">{{ t('c_personal.mwk_new_title') }}</h3>
            <form class="stack" @submit.prevent="create">
                <Field :label="t('c_personal.mwk_name')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.name" class="field-input" type="text" maxlength="160" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field v-if="owners.length > 1" :label="t('c_personal.mwk_owner')" :hint="t('c_personal.mwk_owner_hint')">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="form.owner" class="field-input" :aria-describedby="describedBy">
                            <option v-for="o in owners" :key="o.value" :value="o.value">{{ o.label }}</option>
                        </select>
                    </template>
                </Field>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy || !ready">{{ t('c_personal.mwk_make') }}</Btn>
                </div>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="mwk-list">
            <h3 id="mwk-list">{{ showArchived ? t('c_personal.mwk_archived_title') : t('c_personal.mwk_list_title') }}</h3>
            <div class="cluster">
                <!-- Lane content-board (W-0639): the projects by stage, on every device. -->
                <Link href="/workspace/content/board">{{ t('c_personal.cbd_open_board') }}</Link>
                <Btn variant="ghost" @click="toggleArchived">{{ showArchived ? t('c_personal.mwk_show_active') : t('c_personal.mwk_show_archived') }}</Btn>
            </div>
            <p v-if="!st.projects.length" class="muted">{{ t('c_personal.mwk_no_projects') }}</p>
            <ul v-else>
                <li v-for="p in st.projects" :key="p.id">
                    <Link :href="`/workspace/content/${p.id}`">{{ p.name }}</Link>
                    <span class="muted"> {{ t('c_personal.mwk_owned_by', { name: ownerName(p) }) }}</span>
                    <span v-if="!p.can_manage" class="settings-pill">{{ t('c_personal.mwk_read_only') }}</span>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>
