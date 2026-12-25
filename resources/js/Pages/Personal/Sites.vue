<script setup>
/**
 * Lane sites (W-0748): the list of sites a person edits. A site extends the profile of its owner:
 * the person, a household they head, an organization they act for, or the community of this node
 * for the node operator. An owner with no site gets a short form to make one.
 *
 * Lane R1 (redesign): one card per owner, the site as a row with its state in a chip and the
 * action at the row end. One column on a phone.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SiteImport from '@/Components/Sites/SiteImport.vue';
import SiteMoveIn from '@/Components/Sites/SiteMoveIn.vue';

const props = defineProps({ view: Object });
const { t } = useI18n();
const state = ref(props.view);
const busy = ref(false), error = ref('');
const forms = ref({}); // owner key -> { slug, title }
// W-1037: the newest move that brought a site to this owner. Its report stays until the owner closes it.
const moveOf = (o) => (state.value.moves || []).find((m) => key(m.owner) === key(o) && m.state !== 'removed') || null;
const key = (o) => `${o.type}:${o.id}`;
// The import of this owner that works, stopped or ended a short time ago: the card shows it again.
const importOf = (o, kind) => (state.value.imports || []).find((i) => i.kind === kind && key(i.owner) === key(o)) || null;
const form = (o) => (forms.value[key(o)] ??= { slug: '', title: o.label || '' });
// The mark of each kind of owner.
const OWNER_ICON = { user: 'user', household: 'home', organization: 'building', community: 'users' };
const ownerIcon = (o) => OWNER_ICON[o.type] || 'globe';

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
    <MePage page="settings-sites" :title="t('c_personal.sit_title')">
        <template #intro>{{ t('c_personal.sit_intro') }}</template>
        <template #actions>
            <Link href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>

        <FlowStart v-if="state.move_ready" surface="settings.sites" flow="move-site" variant="secondary" :label="t('c_flow_keys.ms_launch')" />
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <EmptyState v-if="!state.ready" icon="globe" :title="t('c_me_posts.sites_not_ready_t')" :body="t('c_personal.sit_not_ready')" />
        <EmptyState v-else-if="!(state.owners || []).length" icon="globe" :title="t('c_me_posts.sites_no_owner_t')" :body="t('c_me_posts.sites_no_owner_b')" />

        <div class="frame-grid">
            <section v-for="row in state.owners" :key="key(row.owner)" class="frame-card" :aria-labelledby="`sit-o-${key(row.owner)}`">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="ownerIcon(row.owner)" size="sm" /></span>
                    <h2 :id="`sit-o-${key(row.owner)}`">{{ row.owner.label }}</h2>
                    <span class="frame-chip frame-chip--muted"><Icon :name="ownerIcon(row.owner)" size="sm" />{{ t(`c_personal.sit_owner_${row.owner.type}`) }}</span>
                </div>
                <ul v-if="row.site" class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.site.title }}</span>
                            <span v-if="row.site.published" class="frame-row-s">{{ t('c_personal.sit_public_at') }} <a :href="row.site.address" target="_blank" rel="noopener">{{ row.site.address }}</a></span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="row.site.published" class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_personal.sit_state_published') }}</span>
                            <span v-else class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_personal.sit_state_draft') }}</span>
                            <Btn :as="Link" variant="primary" size="sm" :href="`/settings/sites/${row.site.id}`">{{ t('c_personal.sit_edit') }}</Btn>
                        </span>
                    </li>
                </ul>
                <form v-else-if="state.ready" class="me-form" @submit.prevent="make(row.owner)">
                    <p class="muted">{{ t('c_personal.sit_none_yet') }}</p>
                    <Field :id="`sit-title-${key(row.owner)}`" :label="t('c_personal.sit_f_site_title')"><template #control="{ id }"><input :id="id" v-model="form(row.owner).title" class="field-input" type="text" maxlength="120" required></template></Field>
                    <Field :id="`sit-slug-${key(row.owner)}`" :label="t('c_personal.sit_f_slug')" :hint="t('c_personal.sit_slug_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form(row.owner).slug" class="field-input" type="text" maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" autocomplete="off" spellcheck="false" required :aria-describedby="describedBy"></template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_make') }}</Btn></div>
                </form>
                <!-- W-1037: a site from another box. Only an owner with no site can take one. -->
                <details v-if="state.move_ready && (!row.site || moveOf(row.owner))" class="sit-import" :open="!!moveOf(row.owner)">
                    <summary>{{ t('c_zo_sites.mv_in_open') }}</summary>
                    <SiteMoveIn :owner="row.owner" :last="moveOf(row.owner)" />
                </details>
                <!-- W-1034: bring a WordPress site in as a draft of this owner's site. -->
                <details v-if="state.ready" class="sit-import" :open="!!importOf(row.owner, 'wordpress')">
                    <summary>{{ t('c_personal.imp_open_wp') }}</summary>
                    <SiteImport :owner="row.owner" kind="wordpress" :with-slug="!row.site" :last="importOf(row.owner, 'wordpress')" />
                </details>
                <!-- W-1047: bring a LifterLMS course in as a draft learning track of this owner. -->
                <details v-if="state.ready" class="sit-import" :open="!!importOf(row.owner, 'lifterlms')">
                    <summary>{{ t('c_personal.imp_open_course') }}</summary>
                    <SiteImport :owner="row.owner" kind="lifterlms" :last="importOf(row.owner, 'lifterlms')" />
                </details>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
</style>
