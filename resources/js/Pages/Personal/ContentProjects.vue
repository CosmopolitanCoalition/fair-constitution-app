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
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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

function showList(archived) {
    if (showArchived.value === archived) return;
    showArchived.value = archived;
    load();
}
</script>

<template>
    <MePage page="workspace-content" :title="t('c_personal.mwk_projects_title')">
        <template #intro>{{ t('c_personal.mwk_projects_intro') }}</template>
        <template #actions>
            <a href="#mwk-new" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_me_content.projects_new') }}</a>
            <!-- Lane content-board (W-0639): the projects by stage, on every device. -->
            <Link href="/workspace/content/board" class="btn btn--ghost btn--sm"><Icon name="list-checks" size="sm" />{{ t('c_personal.cbd_open_board') }}</Link>
            <Link href="/workspace/content/glossary" class="btn btn--ghost btn--sm"><Icon name="languages" size="sm" />{{ t('c_personal.ttr_glossary_title') }}</Link>
        </template>
        <template #tabs>
            <div class="me-seg" role="group" :aria-label="t('c_me_content.projects_show')">
                <Btn :variant="!showArchived ? 'primary' : 'secondary'" :pressed="!showArchived" @click="showList(false)"><Icon v-if="!showArchived" name="check" size="sm" />{{ t('c_personal.mwk_show_active') }}</Btn>
                <Btn :variant="showArchived ? 'primary' : 'secondary'" :pressed="showArchived" @click="showList(true)"><Icon v-if="showArchived" name="check" size="sm" />{{ t('c_personal.mwk_show_archived') }}</Btn>
            </div>
        </template>

        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!ready" role="status" class="frame-notice"><Icon name="info" size="sm" />{{ t('c_personal.mwk_not_ready') }}</p>

        <section class="frame-card" aria-labelledby="mwk-list">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="mwk-list">{{ showArchived ? t('c_personal.mwk_archived_title') : t('c_personal.mwk_list_title') }}</h2></div>
            <EmptyState v-if="!st.projects.length" icon="film" :title="t('c_personal.mwk_no_projects')" :body="showArchived ? t('c_me_content.projects_none_archived') : t('c_me_content.projects_none_body')">
                <a v-if="!showArchived && ready" href="#mwk-new" class="btn btn--ghost btn--sm">{{ t('c_me_content.projects_new') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="p in st.projects" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="`/workspace/content/${p.id}`" class="frame-row-t">{{ p.name }}</Link>
                        <span v-if="!p.organization" class="frame-row-s">{{ t('c_personal.mwk_owned_by', { name: ownerName(p) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="p.organization" class="frame-owner"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span>{{ t('c_personal.mwk_owned_by', { name: ownerName(p) }) }}</span>
                        <span v-if="!p.can_manage" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.mwk_read_only') }}</span>
                        <Link :href="`/workspace/content/${p.id}`" class="btn btn--ghost btn--sm" :aria-label="t('c_me_content.open_named', { name: p.name })">{{ t('c_me_content.open') }}</Link>
                    </span>
                </li>
            </ul>
        </section>

        <section id="mwk-new" class="frame-card" aria-labelledby="mwk-new-h" tabindex="-1">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="mwk-new-h">{{ t('c_personal.mwk_new_title') }}</h2></div>
            <form class="me-form" @submit.prevent="create">
                <Field :label="t('c_personal.mwk_name')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.name" class="field-input" type="text" maxlength="160" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field v-if="owners.length > 1" :label="t('c_personal.mwk_owner')" :hint="t('c_personal.mwk_owner_hint')">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="form.owner" class="select" :aria-describedby="describedBy">
                            <option v-for="o in owners" :key="o.value" :value="o.value">{{ o.label }}</option>
                        </select>
                    </template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy || !ready">{{ t('c_personal.mwk_make') }}</Btn></div>
            </form>
        </section>
    </MePage>
</template>
