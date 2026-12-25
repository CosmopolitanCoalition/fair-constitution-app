<script setup>
/**
 * Lane account-close-export (W-0651): My data.
 *
 * Export: the person checks the size, chooses whether their media goes in, and asks for an export.
 * The page shows the progress while the node writes the archive. A ready archive is downloaded
 * through a short link that the person gets after they enter their password or a code again.
 *
 * Close my account: the page says in plain words what happens, offers the export first, and asks
 * for the password or a code and the email address typed out. An organization the person is the
 * agent of holds the close; the page names it and says what to do first.
 *
 * The node operator also sees closed accounts in their waiting period and can reopen one.
 */
import { sizeIn } from '@/lib/fileSize.js';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    email: String, exports: Array, closing: Object, has_code: Boolean, keep_days: Number,
    link_minutes: Number, operator: Boolean, waiting: Array,
});
const { t } = useI18n();
const fmt = useLocaleFormat();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const includeMedia = ref(false);
const estimate = ref(null);
const proof = ref({ password: '', code: '', show: false }); // the password or code entered for a link
const askFor = ref(null); // the export a download link is asked for
const links = ref({}); // export id -> { url, expires_at }
const closeForm = ref({ password: '', code: '', confirm: '', show: false });
const holds = ref([]);
const reasons = ref({}); // user id -> reason the operator wrote

const when = iso => { if (!iso) return ''; const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : fmt.dateTime(d); };
const size = n => {
    if (n === null || n === undefined) return '';
    for (const [u, b] of [['GB', 2 ** 30], ['MB', 2 ** 20], ['KB', 2 ** 10]]) if (n >= b) return sizeIn((n / b).toFixed(1), u);
    return sizeIn(n, 'B');
};
const working = computed(() => (state.value.exports || []).some(e => e.status === 'queued' || e.status === 'running'));
const c = computed(() => state.value.closing || {});
const roles = computed(() => c.value.roles || {});
const confirmOk = computed(() => closeForm.value.confirm.trim().toLowerCase() === String(state.value.email || '').toLowerCase()
    && (closeForm.value.password !== '' || closeForm.value.code !== ''));

async function call(url, method, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.holds) holds.value = j.holds; throw new Error(j.message || t('c_personal.failed')); }
        if (j.exports) state.value = { ...state.value, ...j };
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function refresh() {
    try {
        const r = await fetch('/settings/my-data/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = { ...state.value, ...(await r.json()) };
    } catch { /* The next tick tries again. */ }
}
let timer = null;
watch(working, on => {
    clearInterval(timer);
    timer = on ? setInterval(refresh, 3000) : null;
}, { immediate: true });
onBeforeUnmount(() => clearInterval(timer));

async function checkSize() {
    const j = await call('/settings/my-data/estimate', 'POST', { include_media: includeMedia.value });
    if (j) estimate.value = j;
}
async function startExport() {
    const j = await call('/settings/my-data/exports', 'POST', { include_media: includeMedia.value });
    if (j) notice.value = t('c_personal.ace_started');
}
async function getLink(e) {
    const j = await call(`/settings/my-data/exports/${e.id}/link`, 'POST', { password: proof.value.password, code: proof.value.code });
    if (j && j.url) { links.value = { ...links.value, [e.id]: j }; askFor.value = null; proof.value = { password: '', code: '', show: false }; }
}
async function removeExport(e) {
    if (!window.confirm(t('c_personal.ace_remove_confirm'))) return;
    const j = await call(`/settings/my-data/exports/${e.id}`, 'DELETE');
    if (j) notice.value = t('c_personal.ace_removed');
}
async function closeAccount() {
    if (!window.confirm(t('c_personal.ace_close_last_check'))) return;
    holds.value = [];
    const j = await call('/settings/my-data/close', 'POST', { password: closeForm.value.password, code: closeForm.value.code, confirm: closeForm.value.confirm });
    if (j && j.closed) window.location.href = j.redirect || '/';
}
async function reopen(w) {
    const j = await call('/settings/my-data/reopen', 'POST', { user_id: w.user_id, reason: reasons.value[w.user_id] || '' });
    if (j) notice.value = t('c_personal.ace_reopened', { name: w.name });
}
const STATUSES = { queued: ['frame-chip--info', 'clock'], running: ['frame-chip--info', 'refresh-cw'], ready: ['frame-chip--ok', 'check'], failed: ['frame-chip--warn', 'alert-triangle'], removed: ['frame-chip--muted', 'trash'] };
const statusText = e => (STATUSES[e.status] ? t(`c_personal.ace_status_${e.status}`) : t('c_personal.cns_svc_unknown'));
// Lane R1b: the state of an export is a chip with a mark and a word.
const statusChip = e => STATUSES[e.status] || ['frame-chip--muted', 'minus'];
const outcomeText = h => h.outcome === 'leaves' ? t('c_personal.ace_hh_leaves', { name: h.name })
    : h.outcome === 'closes' ? t('c_personal.ace_hh_closes', { name: h.name, days: c.value.wait_days, count: c.value.wait_days })
        : h.successor ? t('c_personal.ace_hh_passes_to', { name: h.name, person: h.successor }) : t('c_personal.ace_hh_passes_first', { name: h.name });
</script>

<template>
    <MePage settings :title="t('c_personal.ace_title')">
        <template #intro>{{ t('c_personal.ace_intro') }}</template>
        <template #actions>
            <a href="#ace-export-h" class="btn btn--primary btn--sm"><Icon name="arrow-down" size="sm" />{{ t('c_personal.ace_export_title') }}</a>
        </template>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section id="ace-export" class="frame-card" aria-labelledby="ace-export-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="arrow-down" size="sm" /></span><h2 id="ace-export-h">{{ t('c_personal.ace_export_title') }}</h2></div>
            <p>{{ t('c_personal.ace_export_body') }}</p>
            <p class="frame-row-s">{{ t('c_personal.ace_export_not', { days: state.keep_days }) }}</p>
            <div class="me-form">
                <CheckboxField v-model="includeMedia" :disabled="busy">{{ t('c_personal.ace_include_media') }}</CheckboxField>
                <div class="frame-card-foot">
                    <Btn variant="secondary" :disabled="busy" @click="checkSize">{{ t('c_personal.ace_check_size') }}</Btn>
                    <Btn variant="primary" :disabled="busy || working" @click="startExport">{{ t('c_personal.ace_start') }}</Btn>
                </div>
                <p v-if="estimate" role="status">
                    {{ t('c_personal.ace_size', { files: estimate.files, count: estimate.files, size: estimate.size }) }}
                    <span v-if="estimate.free_size"> {{ t('c_personal.ace_free', { size: estimate.free_size }) }}</span>
                    <span v-if="!estimate.fits" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.ace_no_room') }}</span>
                </p>
            </div>
        </section>

        <section class="frame-card" aria-labelledby="ace-list-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="ace-list-h">{{ t('c_personal.ace_your_exports') }}</h2></div>
            <EmptyState v-if="!(state.exports || []).length" icon="folder" :title="t('c_personal.ace_none')" :body="t('c_me.md_none_body')">
                <Btn variant="ghost" size="sm" :disabled="busy || working" @click="startExport">{{ t('c_personal.ace_start') }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="e in state.exports" :key="e.id" class="frame-row md-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ when(e.created_at) }}</span>
                        <span v-if="!e.include_media" class="frame-row-s">{{ t('c_personal.ace_no_media') }}</span>
                        <span v-if="e.status === 'ready'" class="frame-row-s">{{ t('c_personal.ace_ready_line', { size: size(e.archive_bytes), date: when(e.delete_after) }) }}</span>
                        <span v-if="e.status === 'failed' && e.error" class="field-error">{{ e.error }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="statusChip(e)[0]"><Icon :name="statusChip(e)[1]" size="sm" />{{ statusText(e) }}</span>
                        <Btn v-if="e.status === 'ready'" size="sm" variant="primary" :disabled="busy" @click="askFor = e.id">{{ t('c_personal.ace_get_link') }}</Btn>
                        <Btn v-if="e.status === 'ready' || e.status === 'failed'" size="sm" variant="ghost" :disabled="busy" @click="removeExport(e)">{{ t('c_personal.ace_remove') }}</Btn>
                    </span>
                    <div v-if="e.status === 'queued' || e.status === 'running'" class="md-wide">
                        <progress :value="e.percent" max="100" :aria-label="t('c_personal.ace_progress')" class="md-progress" />
                        <p class="frame-row-s">{{ t('c_personal.ace_progress_line', { percent: e.percent, done: e.units_done, total: e.units_total, bytes: size(e.bytes_done), all: size(e.bytes_total) }) }}</p>
                    </div>
                    <form v-if="askFor === e.id" class="me-form md-wide" @submit.prevent="getLink(e)">
                        <p>{{ t('c_personal.ace_link_ask', { minutes: state.link_minutes }) }}</p>
                        <div class="me-form-pair">
                            <Field :label="t('c_personal.ace_password')">
                                <template #control="{ id }">
                                    <input :id="id" v-model="proof.password" class="field-input" :type="proof.show ? 'text' : 'password'" autocomplete="current-password" />
                                </template>
                            </Field>
                            <Field v-if="state.has_code" :label="t('c_personal.ace_code')" :hint="t('c_personal.ace_code_hint')">
                                <template #control="{ id, describedBy }">
                                    <input :id="id" v-model="proof.code" class="field-input" inputmode="numeric" autocomplete="one-time-code" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                        </div>
                        <CheckboxField v-model="proof.show">{{ t('c_personal.ace_show_password') }}</CheckboxField>
                        <div class="frame-card-foot">
                            <Btn type="submit" variant="primary" :disabled="busy || (!proof.password && !proof.code)">{{ t('c_personal.ace_make_link') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="askFor = null">{{ t('c_personal.ace_cancel') }}</Btn>
                        </div>
                    </form>
                    <p v-if="links[e.id]" class="md-wide">
                        <a :href="links[e.id].url" class="btn btn--primary btn--sm" download><Icon name="arrow-down" size="sm" />{{ t('c_personal.ace_download') }}</a>
                        <span class="frame-row-s"> {{ t('c_personal.ace_link_ends', { time: when(links[e.id].expires_at) }) }}</span>
                    </p>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="ace-close-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="log-out" size="sm" /></span><h2 id="ace-close-h">{{ t('c_personal.ace_close_title') }}</h2></div>
            <p>{{ t('c_personal.ace_close_intro') }}</p>
            <p><a href="#ace-export-h">{{ t('c_personal.ace_export_first') }}</a></p>
            <h3>{{ t('c_personal.ace_what_happens') }}</h3>
            <ul class="frame-list">
                <li class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_signin') }}</span></span></li>
                <li class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_keys') }}</span></span></li>
                <li v-for="h in c.households || []" :key="h.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ outcomeText(h) }}</span></span></li>
                <li v-if="c.credentials && c.credentials.grants" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_shared', { count: c.credentials.grants }) }}</span></span></li>
                <li v-if="roles.board_seats || roles.staff_tasks || roles.memberships || roles.legislature_seats" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_roles', { seats: roles.board_seats || 0, count: roles.board_seats || 0, tasks: roles.staff_tasks || 0, memberships: roles.memberships || 0, offices: roles.legislature_seats || 0 }) }}</span></span>
                </li>
                <li v-if="c.copies" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_copies', { count: c.copies }) }}</span></span></li>
                <li class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_kept', { days: c.wait_days }) }}</span></span></li>
                <li class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.ace_happens_public') }}</span></span></li>
            </ul>

            <div v-if="(c.holds || []).length || holds.length" class="settings-notice settings-notice--error" role="alert">
                <p><Icon name="alert-triangle" size="sm" /> {{ t('c_personal.ace_held') }}</p>
                <ul class="frame-list">
                    <li v-for="o in (holds.length ? holds : c.holds)" :key="o.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span></span>
                        <span class="frame-row-end"><a :href="`/organizations/${o.id}`" class="btn btn--ghost btn--sm"><Icon name="building" size="sm" />{{ t('c_me.md_open_org') }}</a></span>
                    </li>
                </ul>
                <p>{{ t('c_personal.ace_held_what') }}</p>
            </div>

            <form class="me-form" @submit.prevent="closeAccount">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.ace_password')">
                        <template #control="{ id }">
                            <input :id="id" v-model="closeForm.password" class="field-input" :type="closeForm.show ? 'text' : 'password'" autocomplete="current-password" />
                        </template>
                    </Field>
                    <Field v-if="state.has_code" :label="t('c_personal.ace_code')" :hint="t('c_personal.ace_code_hint')">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="closeForm.code" class="field-input" inputmode="numeric" autocomplete="one-time-code" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>
                <CheckboxField v-model="closeForm.show">{{ t('c_personal.ace_show_password') }}</CheckboxField>
                <Field :label="t('c_personal.ace_type_email', { email: state.email })">
                    <template #control="{ id }">
                        <input :id="id" v-model="closeForm.confirm" class="field-input" autocomplete="off" spellcheck="false" />
                    </template>
                </Field>
                <div><Btn type="submit" variant="danger" :disabled="busy || !confirmOk || (c.holds || []).length > 0">{{ t('c_personal.ace_close_button') }}</Btn></div>
            </form>
        </section>

        <section v-if="state.operator" class="frame-card" aria-labelledby="ace-waiting-h">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="ace-waiting-h">{{ t('c_personal.ace_waiting_title') }}</h2></div>
            <p>{{ t('c_personal.ace_waiting_body') }}</p>
            <EmptyState v-if="!(state.waiting || []).length" icon="users" :title="t('c_personal.ace_waiting_none')" />
            <ul v-else class="frame-list">
                <li v-for="w in state.waiting" :key="w.user_id" class="frame-row md-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ w.name }}</span>
                        <span class="frame-row-s">{{ w.email }}</span>
                        <span class="frame-row-s">{{ t('c_personal.ace_waiting_line', { closed: when(w.closed_at), until: when(w.purge_after) }) }}</span>
                    </span>
                    <form class="me-form md-wide" @submit.prevent="reopen(w)">
                        <Field :label="t('c_personal.ace_reason')" :hint="t('c_personal.ace_reason_hint')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="reasons[w.user_id]" class="field-input" maxlength="300" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div><Btn type="submit" variant="secondary" :disabled="busy || !(reasons[w.user_id] || '').trim()">{{ t('c_personal.ace_reopen') }}</Btn></div>
                    </form>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
/* A row of an export: its progress, the link form and the download take the whole width under the row. */
.md-row { flex-wrap: wrap; }
.md-wide { flex-basis: 100%; }
.md-progress { inline-size: 100%; accent-color: var(--gov-gold); }
</style>
