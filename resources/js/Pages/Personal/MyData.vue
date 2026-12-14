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
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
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
    for (const [u, b] of [['GB', 2 ** 30], ['MB', 2 ** 20], ['KB', 2 ** 10]]) if (n >= b) return `${(n / b).toFixed(1)} ${u}`;
    return `${n} B`;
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
const statusText = e => t(`c_personal.ace_status_${e.status}`);
const outcomeText = h => h.outcome === 'leaves' ? t('c_personal.ace_hh_leaves', { name: h.name })
    : h.outcome === 'closes' ? t('c_personal.ace_hh_closes', { name: h.name, days: c.value.wait_days })
        : h.successor ? t('c_personal.ace_hh_passes_to', { name: h.name, person: h.successor }) : t('c_personal.ace_hh_passes_first', { name: h.name });
</script>

<template>
    <SettingsShell current="my-data" :title="t('c_personal.ace_title')">
        <template #intro>{{ t('c_personal.ace_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section id="ace-export" class="app-setting-card" aria-labelledby="ace-export-h">
            <h3 id="ace-export-h">{{ t('c_personal.ace_export_title') }}</h3>
            <p>{{ t('c_personal.ace_export_body') }}</p>
            <p class="muted">{{ t('c_personal.ace_export_not', { days: state.keep_days }) }}</p>
            <CheckboxField v-model="includeMedia" :disabled="busy">{{ t('c_personal.ace_include_media') }}</CheckboxField>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="checkSize">{{ t('c_personal.ace_check_size') }}</Btn>
                <Btn variant="primary" :disabled="busy || working" @click="startExport">{{ t('c_personal.ace_start') }}</Btn>
            </div>
            <p v-if="estimate" role="status">
                {{ t('c_personal.ace_size', { files: estimate.files, size: estimate.size }) }}
                <span v-if="estimate.free_size"> {{ t('c_personal.ace_free', { size: estimate.free_size }) }}</span>
                <strong v-if="!estimate.fits"> {{ t('c_personal.ace_no_room') }}</strong>
            </p>

            <h4>{{ t('c_personal.ace_your_exports') }}</h4>
            <p v-if="!(state.exports || []).length" class="muted">{{ t('c_personal.ace_none') }}</p>
            <ul class="settings-list">
                <li v-for="e in state.exports" :key="e.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span>
                            <strong>{{ when(e.created_at) }}</strong>
                            <span class="settings-pill">{{ statusText(e) }}</span>
                            <span v-if="!e.include_media" class="muted"> · {{ t('c_personal.ace_no_media') }}</span>
                        </span>
                        <span class="cluster">
                            <Btn v-if="e.status === 'ready'" size="sm" variant="primary" :disabled="busy" @click="askFor = e.id">{{ t('c_personal.ace_get_link') }}</Btn>
                            <Btn v-if="e.status === 'ready' || e.status === 'failed'" size="sm" variant="ghost" :disabled="busy" @click="removeExport(e)">{{ t('c_personal.ace_remove') }}</Btn>
                        </span>
                    </div>
                    <template v-if="e.status === 'queued' || e.status === 'running'">
                        <progress :value="e.percent" max="100" :aria-label="t('c_personal.ace_progress')" style="width: 100%" />
                        <p class="muted">{{ t('c_personal.ace_progress_line', { percent: e.percent, done: e.units_done, total: e.units_total, bytes: size(e.bytes_done), all: size(e.bytes_total) }) }}</p>
                    </template>
                    <p v-if="e.status === 'ready'" class="muted">{{ t('c_personal.ace_ready_line', { size: size(e.archive_bytes), date: when(e.delete_after) }) }}</p>
                    <p v-if="e.status === 'failed'" class="settings-notice settings-notice--error">{{ e.error }}</p>
                    <div v-if="askFor === e.id" class="stack">
                        <p>{{ t('c_personal.ace_link_ask', { minutes: state.link_minutes }) }}</p>
                        <Field :label="t('c_personal.ace_password')">
                            <template #control="{ id }">
                                <input :id="id" v-model="proof.password" class="field-input" :type="proof.show ? 'text' : 'password'" autocomplete="current-password" />
                            </template>
                        </Field>
                        <CheckboxField v-model="proof.show">{{ t('c_personal.ace_show_password') }}</CheckboxField>
                        <Field v-if="state.has_code" :label="t('c_personal.ace_code')" :hint="t('c_personal.ace_code_hint')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="proof.code" class="field-input" inputmode="numeric" autocomplete="one-time-code" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div class="cluster">
                            <Btn variant="primary" :disabled="busy || (!proof.password && !proof.code)" @click="getLink(e)">{{ t('c_personal.ace_make_link') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="askFor = null">{{ t('c_personal.ace_cancel') }}</Btn>
                        </div>
                    </div>
                    <p v-if="links[e.id]">
                        <a :href="links[e.id].url" download>{{ t('c_personal.ace_download') }}</a>
                        <span class="muted"> · {{ t('c_personal.ace_link_ends', { time: when(links[e.id].expires_at) }) }}</span>
                    </p>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="ace-close-h">
            <h3 id="ace-close-h">{{ t('c_personal.ace_close_title') }}</h3>
            <p>{{ t('c_personal.ace_close_intro') }}</p>
            <p><a href="#ace-export">{{ t('c_personal.ace_export_first') }}</a></p>
            <h4>{{ t('c_personal.ace_what_happens') }}</h4>
            <ul class="settings-list">
                <li>{{ t('c_personal.ace_happens_signin') }}</li>
                <li>{{ t('c_personal.ace_happens_keys') }}</li>
                <li v-for="h in c.households || []" :key="h.id">{{ outcomeText(h) }}</li>
                <li v-if="c.credentials && c.credentials.grants">{{ t('c_personal.ace_happens_shared', { count: c.credentials.grants }) }}</li>
                <li v-if="roles.board_seats || roles.staff_tasks || roles.memberships || roles.legislature_seats">
                    {{ t('c_personal.ace_happens_roles', { seats: roles.board_seats || 0, tasks: roles.staff_tasks || 0, memberships: roles.memberships || 0, offices: roles.legislature_seats || 0 }) }}
                </li>
                <li v-if="c.copies">{{ t('c_personal.ace_happens_copies', { count: c.copies }) }}</li>
                <li>{{ t('c_personal.ace_happens_kept', { days: c.wait_days }) }}</li>
                <li>{{ t('c_personal.ace_happens_public') }}</li>
            </ul>

            <div v-if="(c.holds || []).length || holds.length" class="settings-notice settings-notice--error" role="alert">
                <p>{{ t('c_personal.ace_held') }}</p>
                <ul>
                    <li v-for="o in (holds.length ? holds : c.holds)" :key="o.id"><a :href="`/organizations/${o.id}`">{{ o.name }}</a></li>
                </ul>
                <p>{{ t('c_personal.ace_held_what') }}</p>
            </div>

            <div class="stack">
                <Field :label="t('c_personal.ace_password')">
                    <template #control="{ id }">
                        <input :id="id" v-model="closeForm.password" class="field-input" :type="closeForm.show ? 'text' : 'password'" autocomplete="current-password" />
                    </template>
                </Field>
                <CheckboxField v-model="closeForm.show">{{ t('c_personal.ace_show_password') }}</CheckboxField>
                <Field v-if="state.has_code" :label="t('c_personal.ace_code')" :hint="t('c_personal.ace_code_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="closeForm.code" class="field-input" inputmode="numeric" autocomplete="one-time-code" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_personal.ace_type_email', { email: state.email })">
                    <template #control="{ id }">
                        <input :id="id" v-model="closeForm.confirm" class="field-input" autocomplete="off" spellcheck="false" />
                    </template>
                </Field>
                <div class="cluster">
                    <Btn variant="danger" :disabled="busy || !confirmOk || (c.holds || []).length > 0" @click="closeAccount">{{ t('c_personal.ace_close_button') }}</Btn>
                </div>
            </div>
        </section>

        <section v-if="state.operator" class="app-setting-card" aria-labelledby="ace-waiting-h">
            <h3 id="ace-waiting-h">{{ t('c_personal.ace_waiting_title') }}</h3>
            <p>{{ t('c_personal.ace_waiting_body') }}</p>
            <p v-if="!(state.waiting || []).length" class="muted">{{ t('c_personal.ace_waiting_none') }}</p>
            <ul class="settings-list">
                <li v-for="w in state.waiting" :key="w.user_id" class="stack">
                    <span><strong>{{ w.name }}</strong> <span class="muted">{{ w.email }}</span></span>
                    <span class="muted">{{ t('c_personal.ace_waiting_line', { closed: when(w.closed_at), until: when(w.purge_after) }) }}</span>
                    <Field :label="t('c_personal.ace_reason')" :hint="t('c_personal.ace_reason_hint')">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="reasons[w.user_id]" class="field-input" maxlength="300" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <div class="cluster">
                        <Btn variant="secondary" :disabled="busy || !(reasons[w.user_id] || '').trim()" @click="reopen(w)">{{ t('c_personal.ace_reopen') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
