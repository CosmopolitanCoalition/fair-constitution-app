<script setup>
/**
 * Lane sites (W-0748): the editor of one site, with no code. The owner sets the title, the short
 * description and the look; adds pages and orders the menu; adds, moves, edits and removes the
 * blocks of a page; adds pictures; previews; publishes and unpublishes. A draft is never public:
 * visitors read the version made at the last publish. The owner can also serve the site at a host
 * name of their own and connect their own analytics.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import BlockForm from '@/Components/Sites/BlockForm.vue';
import { BLOCK_KINDS, kindLabelKey, newBlock } from '@/Components/Sites/blockKinds.js';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ site: Object });
const { t } = useI18n();
const state = ref(props.site);
const busy = ref(false), error = ref(''), notice = ref('');
const base = computed(() => `/settings/sites/${state.value.id}`);
const copy = (v) => JSON.parse(JSON.stringify(v));

async function call(path, method, data, done, isForm = false) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const headers = isForm ? {} : { 'Content-Type': 'application/json' };
        const r = await csrfFetch(`${base.value}${path}`, { method, headers, body: isForm ? data : (data ? JSON.stringify(data) : undefined) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

/* Settings */
const settings = ref({ title: state.value.title, description: state.value.description, slug: state.value.slug, theme: state.value.theme, accent: state.value.accent });
const saveSettings = () => call('', 'PUT', settings.value, t('c_personal.sit_saved'));

/* Publishing */
const publish = () => call('/publish', 'POST', null, t('c_personal.sit_published_note'));
const unpublish = () => { if (window.confirm(t('c_personal.sit_unpublish_confirm'))) call('/unpublish', 'POST', null, t('c_personal.sit_unpublished_note')); };
const previewHref = computed(() => `${base.value}/preview`);

/* Pages and menu */
const menu = ref(copy(state.value.menu));
const front = ref(state.value.front_page_id);
const pagesById = computed(() => Object.fromEntries(state.value.pages.map((p) => [p.id, p])));
const offMenu = computed(() => state.value.pages.filter((p) => !menu.value.includes(p.id)));
function moveInMenu(i, by) {
    const j = i + by;
    if (j < 0 || j >= menu.value.length) return;
    const m = [...menu.value];
    [m[i], m[j]] = [m[j], m[i]];
    menu.value = m;
}
const removeFromMenu = (id) => { menu.value = menu.value.filter((x) => x !== id); };
const addToMenu = (id) => { menu.value = [...menu.value, id]; };
const saveMenu = () => call('/menu', 'PUT', { menu: menu.value, front_page_id: front.value }, t('c_personal.sit_menu_saved'));

const newPage = ref({ title: '' });
async function addPage() {
    const j = await call('/pages', 'POST', { title: newPage.value.title }, t('c_personal.sit_page_added'));
    if (j) {
        newPage.value.title = '';
        menu.value = copy(j.menu);
        pick(j.page_id);
    }
}

/* The page being edited: a copy, saved with "Save page". */
const editing = ref(null);
function pick(id) {
    const p = state.value.pages.find((x) => x.id === id);
    editing.value = p ? copy(p) : null;
}
pick(state.value.front_page_id);
const addKind = ref('text');
const addBlock = () => { editing.value.blocks.push(newBlock(addKind.value)); };
function moveBlock(i, by) {
    const b = editing.value.blocks;
    const j = i + by;
    if (j < 0 || j >= b.length) return;
    [b[i], b[j]] = [b[j], b[i]];
}
const removeBlock = (i) => { if (window.confirm(t('c_personal.sit_block_remove_confirm'))) editing.value.blocks.splice(i, 1); };
async function savePage() {
    const p = editing.value;
    const j = await call(`/pages/${p.id}`, 'PUT', { title: p.title, slug: p.slug, blocks: p.blocks }, t('c_personal.sit_page_saved'));
    if (j) pick(p.id);
}
async function removePage() {
    const p = editing.value;
    if (!p || !window.confirm(t('c_personal.sit_page_remove_confirm', { title: p.title }))) return;
    const j = await call(`/pages/${p.id}`, 'DELETE', null, t('c_personal.sit_page_removed'));
    if (j) { menu.value = copy(j.menu); front.value = j.front_page_id; pick(j.front_page_id); }
}

/* Pictures */
const upload = ref(null), uploadInMedia = ref(true);
async function addPicture() {
    const file = upload.value?.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    body.append('in_media', uploadInMedia.value ? '1' : '0');
    const j = await call('/files', 'POST', body, t('c_personal.sit_picture_added'), true);
    if (j && upload.value) upload.value.value = '';
}
const setInMedia = (f, on) => call(`/files/${f.id}`, 'PUT', { in_media: on }, t('c_personal.sit_saved'));
const removePicture = (f) => { if (window.confirm(t('c_personal.sit_picture_remove_confirm', { name: f.name }))) call(`/files/${f.id}`, 'DELETE', null, t('c_personal.sit_picture_removed')); };

/* Own host names */
const host = ref({ host: '', share: 'private' });
async function addHost() {
    const j = await call('/hosts', 'POST', host.value, t('c_personal.sit_host_added'));
    if (j) host.value.host = '';
}
const checked = ref({});
async function checkHost(h) {
    const j = await call(`/hosts/${h.id}/check`, 'POST', null, null);
    if (j && j.checked) checked.value = { ...checked.value, [h.id]: j.checked.message };
}
const setShare = (h, share) => call(`/hosts/${h.id}`, 'PUT', { share }, t('c_personal.sit_saved'));
const removeHost = (h) => { if (window.confirm(t('c_personal.sit_host_remove_confirm', { host: h.host }))) call(`/hosts/${h.id}`, 'DELETE', null, t('c_personal.sit_host_removed')); };

/* Analytics */
const analyticsChoice = ref(state.value.analytics?.current || '');
const saveAnalytics = () => call('/analytics', 'PUT', { integration_id: analyticsChoice.value || null }, t('c_personal.sit_saved'));

/* The whole site */
async function removeSite() {
    if (!window.confirm(t('c_personal.sit_remove_confirm', { title: state.value.title }))) return;
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(base.value, { method: 'DELETE' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        window.location.href = '/settings/sites';
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <SettingsShell current="sites" :title="t('c_personal.sit_editor_title', { title: state.title })">
        <template #intro>{{ t('c_personal.sit_editor_intro', { owner: state.owner.label }) }}</template>
        <p><Link href="/settings/sites">{{ t('c_personal.sit_back') }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="sit-publish">
            <h3 id="sit-publish">
                {{ t('c_personal.sit_publish_title') }}
                <span class="settings-pill">{{ t(state.published ? 'c_personal.sit_state_published' : 'c_personal.sit_state_draft') }}</span>
            </h3>
            <p class="muted">{{ t('c_personal.sit_publish_note') }}</p>
            <p v-if="state.changed" class="muted">{{ t('c_personal.sit_changed_note') }}</p>
            <p v-if="state.published">{{ t('c_personal.sit_public_at') }} <a :href="state.address" target="_blank" rel="noopener">{{ state.address }}</a></p>
            <div class="cluster">
                <Btn as="a" :href="previewHref" target="_blank" rel="noopener" variant="secondary">{{ t('c_personal.sit_preview') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="publish">{{ t(state.published ? 'c_personal.sit_publish_again' : 'c_personal.sit_publish') }}</Btn>
                <Btn v-if="state.published" variant="secondary" @click="unpublish">{{ t('c_personal.sit_unpublish') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-settings">
            <h3 id="sit-settings">{{ t('c_personal.sit_settings_title') }}</h3>
            <form @submit.prevent="saveSettings">
                <Field id="sit-s-title" :label="t('c_personal.sit_f_site_title')"><template #control="{ id }"><input :id="id" v-model="settings.title" type="text" maxlength="120" required class="field-input"></template></Field>
                <Field id="sit-s-desc" :label="t('c_personal.sit_f_description')" :hint="t('c_personal.sit_description_hint')"><template #control="{ id }"><textarea :id="id" v-model="settings.description" rows="2" maxlength="300" class="field-input"></textarea></template></Field>
                <Field id="sit-s-slug" :label="t('c_personal.sit_f_slug')" :hint="t('c_personal.sit_slug_hint')"><template #control="{ id }"><input :id="id" v-model="settings.slug" type="text" maxlength="40" autocomplete="off" spellcheck="false" required class="field-input"></template></Field>
                <Field id="sit-s-theme" :label="t('c_personal.sit_f_theme')"><template #control="{ id }"><select :id="id" v-model="settings.theme" class="select">
                    <option v-for="th in state.themes" :key="th" :value="th">{{ t(`c_personal.sit_theme_${th}`) }}</option>
                </select></template></Field>
                <Field id="sit-s-accent" :label="t('c_personal.sit_f_accent')"><template #control="{ id }"><select :id="id" v-model="settings.accent" class="select">
                    <option v-for="a in state.accents" :key="a" :value="a">{{ t(`c_personal.sit_accent_${a}`) }}</option>
                </select></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_save') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-menu">
            <h3 id="sit-menu">{{ t('c_personal.sit_menu_title') }}</h3>
            <p class="muted">{{ t('c_personal.sit_menu_note') }}</p>
            <ol class="settings-list">
                <li v-for="(id, i) in menu" :key="id" class="cluster" style="justify-content: space-between">
                    <span>{{ pagesById[id]?.title }}</span>
                    <span class="cluster">
                        <Btn size="sm" variant="ghost" :disabled="i === 0" @click="moveInMenu(i, -1)">{{ t('c_personal.sit_move_up') }}</Btn>
                        <Btn size="sm" variant="ghost" :disabled="i === menu.length - 1" @click="moveInMenu(i, 1)">{{ t('c_personal.sit_move_down') }}</Btn>
                        <Btn size="sm" variant="secondary" @click="removeFromMenu(id)">{{ t('c_personal.sit_menu_hide') }}</Btn>
                    </span>
                </li>
            </ol>
            <ul v-if="offMenu.length" class="settings-list">
                <li v-for="p in offMenu" :key="p.id" class="cluster" style="justify-content: space-between">
                    <span class="muted">{{ t('c_personal.sit_not_in_menu', { title: p.title }) }}</span>
                    <Btn size="sm" variant="secondary" @click="addToMenu(p.id)">{{ t('c_personal.sit_menu_show') }}</Btn>
                </li>
            </ul>
            <Field id="sit-front" :label="t('c_personal.sit_f_front')"><template #control="{ id }"><select :id="id" v-model="front" class="select">
                <option v-for="p in state.pages" :key="p.id" :value="p.id">{{ p.title }}</option>
            </select></template></Field>
            <Btn variant="primary" :disabled="busy" @click="saveMenu">{{ t('c_personal.sit_menu_save') }}</Btn>

            <form class="cluster" @submit.prevent="addPage">
                <Field id="sit-new-page" :label="t('c_personal.sit_f_new_page')"><template #control="{ id }"><input :id="id" v-model="newPage.title" type="text" maxlength="120" required class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy || state.pages.length >= state.limits.pages">{{ t('c_personal.sit_page_add') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-page">
            <h3 id="sit-page">{{ t('c_personal.sit_page_title') }}</h3>
            <Field id="sit-pick" :label="t('c_personal.sit_f_pick_page')"><template #control="{ id }"><select :id="id" :value="editing?.id" class="select" @change="pick($event.target.value)">
                <option v-for="p in state.pages" :key="p.id" :value="p.id">{{ p.title }}</option>
            </select></template></Field>
            <template v-if="editing">
                <Field id="sit-p-title" :label="t('c_personal.sit_f_page_title')"><template #control="{ id }"><input :id="id" v-model="editing.title" type="text" maxlength="120" required class="field-input"></template></Field>
                <Field id="sit-p-slug" :label="t('c_personal.sit_f_page_slug')" :hint="t('c_personal.sit_page_slug_hint')"><template #control="{ id }"><input :id="id" v-model="editing.slug" type="text" maxlength="40" autocomplete="off" spellcheck="false" required class="field-input"></template></Field>

                <p v-if="editing.blocks.length === 0" class="muted">{{ t('c_personal.sit_no_blocks') }}</p>
                <article v-for="(b, i) in editing.blocks" :key="b.id || `new-${i}`" class="app-setting-card" :aria-label="t(kindLabelKey(b.kind))">
                    <h4 class="cluster" style="justify-content: space-between">
                        <span>{{ i + 1 }}. {{ t(kindLabelKey(b.kind)) }}</span>
                        <span class="cluster">
                            <Btn size="sm" variant="ghost" :disabled="i === 0" @click="moveBlock(i, -1)">{{ t('c_personal.sit_move_up') }}</Btn>
                            <Btn size="sm" variant="ghost" :disabled="i === editing.blocks.length - 1" @click="moveBlock(i, 1)">{{ t('c_personal.sit_move_down') }}</Btn>
                            <Btn size="sm" variant="secondary" @click="removeBlock(i)">{{ t('c_personal.sit_block_remove') }}</Btn>
                        </span>
                    </h4>
                    <BlockForm v-model:block="editing.blocks[i]" :files="state.files" :pages="state.pages" :uid="`${editing.id}-${i}`" />
                </article>

                <div class="cluster">
                    <Field id="sit-add-kind" :label="t('c_personal.sit_f_add_block')"><template #control="{ id }"><select :id="id" v-model="addKind" class="select">
                        <option v-for="k in state.kinds.filter((x) => x in BLOCK_KINDS)" :key="k" :value="k">{{ t(kindLabelKey(k)) }}</option>
                    </select></template></Field>
                    <Btn variant="secondary" :disabled="editing.blocks.length >= state.limits.blocks" @click="addBlock">{{ t('c_personal.sit_block_add') }}</Btn>
                </div>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy" @click="savePage">{{ t('c_personal.sit_page_save') }}</Btn>
                    <Btn variant="secondary" :disabled="busy || state.pages.length <= 1" @click="removePage">{{ t('c_personal.sit_page_remove') }}</Btn>
                </div>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-pictures">
            <h3 id="sit-pictures">{{ t('c_personal.sit_pictures_title') }}</h3>
            <p class="muted">{{ t('c_personal.sit_pictures_note', { mb: state.limits.picture_max_mb }) }}</p>
            <form @submit.prevent="addPicture">
                <Field id="sit-upload" :label="t('c_personal.sit_f_upload')"><template #control="{ id }"><input :id="id" ref="upload" type="file" accept="image/jpeg,image/png,image/gif,image/webp" class="field-input"></template></Field>
                <CheckboxField v-model="uploadInMedia">{{ t('c_personal.sit_in_media') }}</CheckboxField>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.sit_picture_add') }}</Btn>
            </form>
            <p v-if="state.files.length === 0" class="muted">{{ t('c_personal.sit_no_pictures_yet') }}</p>
            <ul class="settings-list">
                <li v-for="f in state.files" :key="f.id" class="cluster" style="justify-content: space-between">
                    <span class="cluster">
                        <img :src="f.url" alt="" width="48" height="48" style="object-fit: cover; border-radius: 4px">
                        <span>{{ f.name }}</span>
                    </span>
                    <span class="cluster">
                        <CheckboxField :model-value="f.in_media" @update:model-value="setInMedia(f, $event)">{{ t('c_personal.sit_in_media') }}</CheckboxField>
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="removePicture(f)">{{ t('c_personal.sit_picture_remove') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-hosts">
            <h3 id="sit-hosts">{{ t('c_personal.sit_hosts_title') }}</h3>
            <p class="muted">{{ t('c_personal.sit_hosts_note') }}</p>
            <p v-if="!state.host_target" class="muted">{{ t('c_personal.sit_hosts_no_address') }}</p>
            <form @submit.prevent="addHost">
                <Field id="sit-host" :label="t('c_personal.sit_f_host')"><template #control="{ id }"><input :id="id" v-model="host.host" type="text" maxlength="253" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.sit_host_sample')" class="field-input"></template></Field>
                <fieldset>
                    <legend>{{ t('c_personal.sit_f_share') }}</legend>
                    <label class="checkbox"><input v-model="host.share" type="radio" value="private"> <span>{{ t('c_personal.sit_share_private') }}</span></label>
                    <label class="checkbox"><input v-model="host.share" type="radio" value="tree"> <span>{{ t('c_personal.sit_share_tree') }}</span></label>
                </fieldset>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.sit_host_add') }}</Btn>
            </form>
            <article v-for="h in state.hosts" :key="h.id" class="app-setting-card" :aria-label="h.host">
                <h4>
                    {{ h.host }}
                    <span class="settings-pill">{{ t(h.state === 'verified' ? 'c_personal.sit_host_verified' : 'c_personal.sit_host_pending') }}</span>
                </h4>
                <p v-if="h.state === 'verified'">{{ t('c_personal.sit_host_opens') }} <a :href="h.address" target="_blank" rel="noopener">{{ h.address }}</a></p>
                <p v-if="h.note" class="muted">{{ h.note }}</p>
                <p v-if="checked[h.id]" role="status">{{ checked[h.id] }}</p>
                <div v-if="h.pointing">
                    <p>{{ t('c_personal.sit_record_point') }}</p>
                    <Field :id="`sit-pt-${h.id}`" :label="t('c_personal.sit_record_type')"><template #control="{ id }"><input :id="id" type="text" readonly :value="h.pointing.type" class="field-input"></template></Field>
                    <Field :id="`sit-ph-${h.id}`" :label="t('c_personal.sit_record_host')"><template #control="{ id }"><input :id="id" type="text" readonly :value="h.pointing.host" class="field-input"></template></Field>
                    <Field :id="`sit-pv-${h.id}`" :label="t('c_personal.sit_record_value')"><template #control="{ id }"><input :id="id" type="text" readonly :value="h.pointing.value" class="field-input"></template></Field>
                </div>
                <div v-if="h.proof">
                    <p>{{ t('c_personal.sit_record_proof') }}</p>
                    <Field :id="`sit-xh-${h.id}`" :label="t('c_personal.sit_record_host')"><template #control="{ id }"><input :id="id" type="text" readonly :value="h.proof.host" class="field-input"></template></Field>
                    <Field :id="`sit-xv-${h.id}`" :label="t('c_personal.sit_record_value')"><template #control="{ id }"><input :id="id" type="text" readonly :value="h.proof.value" class="field-input"></template></Field>
                </div>
                <p v-else class="muted">{{ t('c_personal.sit_record_owned') }}</p>
                <Field :id="`sit-share-${h.id}`" :label="t('c_personal.sit_f_share')"><template #control="{ id }"><select :id="id" :value="h.share" class="select" @change="setShare(h, $event.target.value)">
                    <option value="private">{{ t('c_personal.sit_share_private') }}</option>
                    <option value="tree">{{ t('c_personal.sit_share_tree') }}</option>
                </select></template></Field>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy" @click="checkHost(h)">{{ t('c_personal.sit_host_check') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="removeHost(h)">{{ t('c_personal.sit_host_remove') }}</Btn>
                </div>
            </article>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-analytics">
            <h3 id="sit-analytics">{{ t('c_personal.sit_analytics_title') }}</h3>
            <p class="muted">{{ t('c_personal.sit_analytics_note') }}</p>
            <p v-if="state.analytics.choices.length === 0" class="muted">
                {{ t('c_personal.sit_analytics_none') }} <Link href="/connections/services/site_analytics/setup">{{ t('c_personal.sit_analytics_connect') }}</Link>
            </p>
            <form v-else @submit.prevent="saveAnalytics">
                <Field id="sit-analytics-pick" :label="t('c_personal.sit_f_analytics')"><template #control="{ id }"><select :id="id" v-model="analyticsChoice" class="select">
                    <option value="">{{ t('c_personal.sit_analytics_off') }}</option>
                    <option v-for="c in state.analytics.choices" :key="c.id" :value="c.id" :disabled="!c.valid">{{ c.valid ? c.label : t('c_personal.sit_analytics_invalid', { label: c.label }) }}</option>
                </select></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_save') }}</Btn>
            </form>
            <p v-if="state.analytics.active" class="muted">{{ t('c_personal.sit_analytics_active') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="sit-remove">
            <h3 id="sit-remove">{{ t('c_personal.sit_remove_title') }}</h3>
            <p class="muted">{{ t('c_personal.sit_remove_note') }}</p>
            <Btn variant="danger" :disabled="busy" @click="removeSite">{{ t('c_personal.sit_remove') }}</Btn>
        </section>
    </SettingsShell>
</template>
