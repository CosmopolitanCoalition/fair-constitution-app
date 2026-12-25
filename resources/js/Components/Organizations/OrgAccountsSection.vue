<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
/**
 * Lane org-accounts (W-0641): outside accounts connected in the name of one organization.
 * A person who belongs to the organization sees the list. An officer connects an account, changes its
 * settings, sets what it may be used for, removes it and reads its use log. An officer or a staff member runs a test.
 * Lane guide-core: connecting and changing the settings happen in the one guided setup of the service
 * (/connections/services/<service>/setup?owner=organization), the same one a person has.
 * Anybody else sees one line that says members see this. No secret is ever sent to this page.
 */
import { computed, onMounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import FollowerLine from '@/Components/Followers/FollowerLine.vue'; // lane follower-counts
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { serviceGroups } from '@/lib/connectGuide.js';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ organizationId: { type: String, required: true } });
const emit = defineEmits(['changed', 'ready']); // changed: an account came, went or changed. ready: the list has its place on the page
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const base = `/organizations/${props.organizationId}/accounts`;
const view = ref(null), loaded = ref(false), closed = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const adding = ref(false), words = ref(''); // the list of services
const results = reactive({}); // the last test of each account
const edits = reactive({}); // the uses being changed, by account id
const logs = reactive({}); // the open use logs, by account id

const groups = computed(() => serviceGroups(view.value?.services || [], view.value?.groups || {}, words.value));
const guideOf = s => `/connections/services/${s.id}/setup?owner=organization&id=${props.organizationId}`;
const offered = a => (view.value?.uses || []).filter(u => a.uses_offered.includes(u.key));
// The plain settings an officer sees at the account: the chosen Page, the server. The app id is in the guide.
const settingsOf = a => Object.entries(a.settings || {}).filter(([k, v]) => !['client_id', 'post_as'].includes(k) && v).map(([k, v]) => a.names?.[k] || v)
    .filter(v => !(a.goes_to || '').includes(v)); // the sentence of the destination names it already
const useLabel = key => t(`c_personal.oac_use_${key}`);
const when = v => (v ? localeFmt.dateTime(parseTs(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
const json = (method, data) => ({ method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });

function take(j) {
    if (!j || !Array.isArray(j.accounts)) return;
    view.value = j;
    j.accounts.forEach(a => { edits[a.id] = [...a.uses]; });
}

async function call(path, options, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, options);
        const j = await r.json().catch(() => ({}));
        if (!r.ok && path === '' && options.method === 'GET') { closed.value = true; return null; }
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        take(j);
        if (options.method !== 'GET') emit('changed');
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally {
        busy.value = false;
        if (!loaded.value) { loaded.value = true; emit('ready'); }
    }
}

function signIn(a) { window.location.assign(`${base}/${a.id}/connect`); }
function saveUses(a) { call(`/${a.id}`, json('PATCH', { uses: edits[a.id] || [] }), t('c_personal.oac_saved')); }
function remove(a) {
    if (window.confirm(t('c_personal.oac_remove_sure', { name: a.name }))) call(`/${a.id}`, json('DELETE'), t('c_personal.oac_removed'));
}
async function check(a) {
    delete results[a.id];
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`${base}/${a.id}/check`, json('POST', {}));
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        results[a.id] = j;
        // The test can read the name of the account, so the place of a post is read again.
        if (j.ok) {
            const again = await csrfFetch(base, { method: 'GET', headers: { Accept: 'application/json' } });
            if (again.ok) take(await again.json().catch(() => null));
        }
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function toggleLog(a) {
    if (logs[a.id]) { delete logs[a.id]; return; }
    try {
        const r = await csrfFetch(`${base}/${a.id}/log`, { method: 'GET', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        logs[a.id] = j.entries || [];
    } catch (e) { error.value = e.message; }
}
onMounted(() => call('', { method: 'GET', headers: { Accept: 'application/json' } }));
</script>

<template>
    <FrameCard id="org-accounts" :title="t('c_personal.oac_title')">
        <p v-if="!loaded" class="muted">{{ t('c_personal.oac_loading') }}</p>
        <p v-else-if="closed || !view" class="muted">{{ t('c_personal.oac_members_only') }}</p>
        <div v-else>
            <p class="muted">{{ view.can_manage ? t('c_personal.oac_note_officer') : (view.can_use ? t('c_personal.oac_note_staff') : t('c_personal.oac_note_member')) }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

            <ul class="settings-list oac-list">
                <li v-for="a in view.accounts" :key="a.id" class="oac-account">
                    <div class="cluster org-split">
                        <span><strong>{{ a.name }}</strong> <span class="muted">· {{ a.service_name }}</span></span>
                        <span class="oac-state" :class="a.connected ? 'oac-state--on' : 'oac-state--off'">
                            <template v-if="a.connected">{{ t('c_personal.oac_connected_by', { who: a.connected_by || '', when: when(a.connected_at) }) }}</template>
                            <template v-else>{{ t('c_personal.oac_not_signed_in') }}</template>
                        </span>
                    </div>
                    <p class="muted">{{ t('c_personal.oac_allowed') }}
                        <template v-if="a.uses.length">{{ listText(a.uses.map(useLabel)) }}</template>
                        <template v-else>{{ t('c_personal.oac_nothing_allowed') }}</template>
                    </p>
                    <p v-if="settingsOf(a).length" class="muted">{{ t('c_connectguide.org_chosen', { what: listText(settingsOf(a)) }) }}</p>
                    <p v-if="a.goes_to">{{ a.goes_to }}</p>
                    <FollowerLine v-if="a.followers" :row="a.followers" />
                    <p v-if="a.note" class="muted">{{ a.note }}</p>
                    <div v-if="results[a.id]" role="status" class="settings-notice" :class="{ 'settings-notice--error': !results[a.id].ok }">
                        <p>{{ results[a.id].ok ? t('c_personal.oac_check_ok', { name: a.name }) : t('c_personal.oac_check_failed', { name: a.name, why: results[a.id].message || '' }) }}</p>
                        <p v-if="results[a.id].said">{{ t('c_connectguide.said', { name: a.service_name, said: results[a.id].said }) }}</p>
                        <p v-if="results[a.id].fix"><strong>{{ t('c_connectguide.fix') }}</strong> {{ results[a.id].fix }}</p>
                    </div>
                    <div class="cluster">
                        <button v-if="view.can_use && a.connected && a.testable" type="button" class="btn btn--secondary" :disabled="busy" @click="check(a)">{{ t('c_personal.oac_check') }}</button>
                        <button v-if="view.can_manage && a.kind !== 'key'" type="button" class="btn btn--secondary" :disabled="busy" @click="signIn(a)">{{ a.connected ? t('c_personal.oac_sign_in_again') : t('c_personal.oac_sign_in') }}</button>
                        <Link v-if="view.can_manage && a.guide" class="btn btn--secondary" :href="`${a.guide}&at=${a.connected ? 'choose' : 'values'}`">{{ t('c_connectguide.org_settings') }}</Link>
                        <Link v-if="view.can_manage && a.connected && a.service_id === 'discord_bot'" class="btn btn--secondary" :href="`/organizations/mine#discord-roles-${organizationId}`">{{ t('c_connectguide.org_discord_roles') }}</Link>
                        <span v-if="a.kind === 'key'" class="muted">{{ t('c_personal.poj_key_kept') }}</span>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="toggleLog(a)">{{ logs[a.id] ? t('c_personal.oac_hide_log') : t('c_personal.oac_show_log') }}</button>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove(a)">{{ t('c_personal.oac_remove') }}</button>
                    </div>
                    <details v-if="view.can_manage" class="oac-uses">
                        <summary>{{ t('c_personal.oac_uses_legend') }}</summary>
                        <form class="cluster" @submit.prevent="saveUses(a)">
                            <fieldset class="cluster">
                                <legend class="visually-hidden">{{ t('c_personal.oac_uses_legend') }}</legend>
                                <label v-for="u in offered(a)" :key="u.key"><input v-model="edits[a.id]" type="checkbox" :value="u.key"> {{ useLabel(u.key) }}</label>
                            </fieldset>
                            <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oac_save_uses') }}</button>
                        </form>
                    </details>
                    <div v-if="logs[a.id]">
                        <h5>{{ t('c_personal.oac_log_title') }}</h5>
                        <div v-if="logs[a.id].length" class="org-scroll" tabindex="0" role="region" :aria-label="t('c_personal.oac_log_title')"><SortedRows :rows="logs[a.id]" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="table table--stack">
                            <thead><tr><SortTh :sort="tableSort" col="at">{{ t('c_personal.oac_log_when') }}</SortTh><SortTh :sort="tableSort" col="who">{{ t('c_personal.oac_log_who') }}</SortTh><SortTh :sort="tableSort" col="use_label">{{ t('c_personal.oac_log_use') }}</SortTh><SortTh :sort="tableSort" col="outcome">{{ t('c_personal.oac_log_outcome') }}</SortTh></tr></thead>
                            <tbody>
                                <tr v-for="(e, i) in sortedRows" :key="i">
                                    <td :data-label="t('c_personal.oac_log_when')">{{ when(e.at) }}</td>
                                    <td :data-label="t('c_personal.oac_log_who')">{{ e.who }}</td>
                                    <td :data-label="t('c_personal.oac_log_use')">{{ e.use_label }}</td>
                                    <td :data-label="t('c_personal.oac_log_outcome')"><span>{{ e.outcome === 'ok' ? t('c_personal.oac_log_ok') : t('c_personal.oac_log_refused') }}<span v-if="e.detail" class="muted"> · {{ e.detail }}</span></span></td>
                                </tr>
                            </tbody>
                        </table></SortedRows></div>
                        <p v-else class="muted">{{ t('c_personal.oac_log_empty') }}</p>
                    </div>
                </li>
                <li v-if="!view.accounts.length" class="muted">{{ t('c_personal.oac_none') }}</li>
            </ul>

            <!-- One button opens the list of services. Each service opens its guide with the organization as the owner. -->
            <section v-if="view.can_manage" class="oac-add" aria-labelledby="oac-add-h">
                <h4 id="oac-add-h">{{ t('c_personal.oac_add_title') }}</h4>
                <p class="muted">{{ t('c_connectguide.org_help') }}</p>
                <div><button type="button" class="btn" :class="adding ? 'btn--ghost' : 'btn--primary'" :aria-expanded="adding" aria-controls="oac-services" @click="adding = !adding"><Icon v-if="!adding" name="plus" size="sm" />{{ adding ? t('c_connectguide.org_close') : t('c_connectguide.org_connect') }}</button></div>
                <div v-if="adding" id="oac-services" class="oac-services">
                    <p>{{ t('c_connectguide.org_connect_b') }}</p>
                    <Field :label="t('c_connectguide.org_find')"><template #control="{ id }"><input :id="id" v-model="words" type="search" class="field-input" autocomplete="off"></template></Field>
                    <div v-for="g in groups" :key="g.id">
                        <h5>{{ g.label }}</h5>
                        <ul class="oac-service-list" role="list">
                            <li v-for="s in g.services" :key="s.id"><Link :href="guideOf(s)" class="oac-service">
                                <span class="oac-service-text"><strong>{{ s.name }}</strong><span class="muted">{{ s.does }}</span><span v-if="s.note" class="muted">{{ s.note }}</span></span>
                                <Icon name="arrow-right" size="sm" />
                            </Link></li>
                        </ul>
                    </div>
                    <p v-if="!groups.length" role="status">{{ t('c_connectguide.org_none_found') }}</p>
                    <p class="muted">{{ t('c_connectguide.org_whatsapp') }} <Link href="/connections/services/whatsapp/setup">{{ t('c_connectguide.org_whatsapp_do') }}</Link></p>
                </div>
            </section>
            <p v-if="view.payments_href" class="oac-pay">{{ t('c_connectguide.org_payments_any') }} <Link :href="view.payments_href">{{ t('c_connectguide.org_payments') }}</Link></p>
        </div>
    </FrameCard>
</template>

<style scoped>
/* Lane R3: rows put the name first and the action at the row end; long words wrap; a wide table scrolls inside itself. */
.org-split { justify-content: space-between; flex-wrap: wrap; }
.org-split > :first-child { min-inline-size: 0; overflow-wrap: anywhere; }
.org-pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.org-scroll { overflow-x: auto; max-inline-size: 100%; }
/* Each account is one box; the form that adds an account is a separate, marked box below the list. */
/* minmax(0, 1fr): a column gets the width of the card, not the width of its longest line. Without it one long name or
   address made the box wider than a phone, and the page moved sideways. */
.oac-list { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-3, 0.75rem); padding: 0; list-style: none; }
.oac-account { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3, 0.75rem); background: var(--gov-surface); display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-2, 0.5rem); overflow-wrap: anywhere; }
.oac-account p { margin: 0; }
.oac-state { font-size: 0.875em; }
.oac-state--on::before, .oac-state--off::before { content: ''; display: inline-block; inline-size: 0.6em; block-size: 0.6em; border-radius: 50%; margin-inline-end: 0.4em; border: 2px solid currentColor; }
.oac-state--on::before { background: currentColor; }
.oac-state--off { font-weight: 600; }
.oac-uses > summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.oac-add { margin-block-start: var(--space-5, 1.5rem); border: 2px dashed var(--gov-border); border-radius: var(--radius-md); padding: var(--space-4, 1rem); background: var(--gov-surface-2); display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-2, 0.5rem); }
.oac-add h4 { margin: 0; }
.oac-services, .oac-service-list { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-2, 0.5rem); min-inline-size: 0; }
.oac-services h5 { margin: var(--space-2, 0.5rem) 0; }
.oac-service-list { list-style: none; margin: 0; padding: 0; }
.oac-service { display: flex; gap: var(--space-3, 0.75rem); align-items: center; min-block-size: var(--frame-target, 2.75rem); padding: var(--space-3, 0.75rem); border: 1px solid var(--gov-border); border-radius: var(--radius-md); background: var(--gov-surface); color: inherit; text-decoration: none; }
.oac-service:hover { border-color: var(--gov-fg-muted); }
.oac-service-text { display: grid; flex: 1; min-inline-size: 0; overflow-wrap: anywhere; }
.oac-pay { margin-block-start: var(--space-4, 1rem); }
:deep(.btn), :deep(input:not([type=checkbox]):not([type=radio])), :deep(select) { min-block-size: var(--frame-target, 2.75rem); }
</style>
