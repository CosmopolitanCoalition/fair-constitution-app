<script setup>
/**
 * W-1050: the toolkit requests of one site, in the site editor, for the officers of the site.
 *
 * The list shows each request with its place, its state and its answers. An officer changes the
 * state with one button, and writes the tracking code of the parcel when the toolkit is sent. The
 * tracking code and the answers are for the officers only: the public map block shows counts by
 * place and nothing else.
 *
 * Old requests come in from a CSV file: the owner matches the columns of the file to the fields,
 * and the file goes to the node in chunks. A stopped file is sent again: a row that is in already
 * is skipped.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { csrfFetch } from '@/lib/csrf';
import { TOOLKIT_COLUMNS, addResult, chunks, columnsReady, guessColumns, parseCsv } from '@/lib/toolkitRequests.js';

const props = defineProps({ siteId: { type: String, required: true }, view: { type: Object, required: true } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const base = computed(() => `/settings/sites/${props.siteId}/toolkit-requests`);
const info = ref(props.view);
const requests = ref(null), more = ref(false), filter = ref('');
const busy = ref(false), error = ref(''), notice = ref('');
const tracking = ref({});

async function ask(path, method = 'GET', body = null) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`${base.value}${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.view) info.value = j.view;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function load(after = null) {
    const q = new URLSearchParams();
    if (filter.value) q.set('state', filter.value);
    if (after) q.set('before', after);
    const j = await ask(q.size ? `?${q}` : '');
    if (!j) return;
    requests.value = after ? [...(requests.value || []), ...j.requests] : j.requests;
    more.value = j.more;
    for (const r of j.requests) tracking.value[r.id] = r.tracking || '';
}
const loadMore = () => load(requests.value[requests.value.length - 1]?.id);
async function setState(row, state) {
    const body = { state };
    if (state === 'sent' || state === 'received') body.tracking = tracking.value[row.id] || '';
    notice.value = '';
    if (await ask(`/${row.id}`, 'PUT', body)) { notice.value = t('c_zo_sites.tk_saved'); await load(); }
}
async function order(row) {
    notice.value = '';
    const j = await ask(`/${row.id}/send`, 'POST');
    if (j) { notice.value = t('c_zo_sites.tk_ordered'); await load(); }
}
const day = (s) => { const d = new Date(String(s).replace(' ', 'T')); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const columns = computed(() => [
    { key: 'asked_at', label: t('c_zo_sites.tk_col_asked') },
    { key: 'place', label: t('c_zo_sites.tk_col_place') },
    { key: 'state', label: t('c_zo_sites.tk_col_state') },
    { key: 'details', label: t('c_zo_sites.tk_col_details'), sortable: false },
    { key: 'next', label: t('c_zo_sites.tk_col_next'), sortable: false },
]);

/* The file of old requests. */
const file = ref(null), match = ref({}), sums = ref(null), sent = ref(0), importing = ref(false);
async function choose(event) {
    const f = event.target.files?.[0];
    sums.value = null; sent.value = 0; error.value = '';
    if (!f) { file.value = null; return; }
    const parsed = parseCsv(await f.text());
    if (!parsed.rows.length) { file.value = null; error.value = t('c_zo_sites.tk_file_empty'); return; }
    file.value = parsed;
    match.value = guessColumns(parsed.headings);
}
async function bringIn() {
    importing.value = true; notice.value = ''; sums.value = null; sent.value = 0;
    for (const part of chunks(file.value.rows, info.value.chunk)) {
        const j = await ask('/import', 'POST', { columns: match.value, rows: part });
        if (!j) { importing.value = false; return; } // the rows before this chunk are in; the same file goes on from here
        sums.value = addResult(sums.value, j.result);
        sent.value += part.length;
    }
    importing.value = false;
    notice.value = t('c_zo_sites.tk_import_done');
    await load();
}
</script>

<template>
    <section class="frame-card" aria-labelledby="sit-toolkit-requests">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="sit-toolkit-requests">{{ t('c_zo_sites.tk_title') }}</h2></div>
        <p class="muted">{{ t('c_zo_sites.tk_note', { min: info.min_shown }) }}</p>
        <p v-if="!info.places" class="muted">{{ t('c_zo_sites.tk_no_places') }}</p>
        <p class="tk-counts">
            <span v-for="s in info.states" :key="s" class="frame-chip" :class="info.counts[s] ? 'frame-chip--ok' : 'frame-chip--muted'">{{ t(`c_zo_sites.tk_state_${s}`) }}: {{ info.counts[s] }}</span>
        </p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok">{{ notice }}</p>

        <div class="tk-row">
            <Field id="sit-tk-filter" :label="t('c_zo_sites.tk_f_filter')"><template #control="{ id }">
                <select :id="id" v-model="filter" class="select" @change="requests !== null && load()">
                    <option value="">{{ t('c_zo_sites.tk_filter_all') }}</option>
                    <option v-for="s in info.states" :key="s" :value="s">{{ t(`c_zo_sites.tk_state_${s}`) }}</option>
                </select>
            </template></Field>
            <Btn variant="secondary" :disabled="busy" @click="load()">{{ requests === null ? t('c_zo_sites.tk_show') : t('c_zo_sites.tk_reload') }}</Btn>
        </div>

        <template v-if="requests !== null">
            <p v-if="!requests.length" class="muted">{{ t('c_zo_sites.tk_none') }}</p>
            <DataTable v-else :columns="columns" :rows="requests" row-key="id" :caption="t('c_zo_sites.tk_title')" :sortable="false">
                <template #cell-asked_at="{ row }">{{ day(row.asked_at) }}</template>
                <template #cell-place="{ row }">{{ row.place || t('c_zo_sites.tk_place_none') }} <span v-if="row.place && !row.place_known" class="muted">{{ t('c_zo_sites.tk_place_unknown') }}</span></template>
                <template #cell-state="{ row }">{{ t(`c_zo_sites.tk_state_${row.state}`) }}</template>
                <template #cell-details="{ row }">
                    <dl class="tk-details"><template v-for="(a, i) in row.details" :key="i"><dt>{{ a.label }}</dt><dd>{{ a.value }}</dd></template></dl>
                </template>
                <template #cell-next="{ row }">
                    <div class="tk-next">
                        <Field v-if="row.state === 'approved' || row.state === 'sent'" :id="`sit-tk-track-${row.id}`" :label="t('c_zo_sites.tk_f_tracking')"><template #control="{ id }">
                            <input :id="id" v-model="tracking[row.id]" class="field-input" type="text" maxlength="120" autocomplete="off" spellcheck="false">
                        </template></Field>
                        <p v-else-if="row.tracking" class="muted">{{ t('c_zo_sites.tk_tracking_is', { code: row.tracking }) }}</p>
                        <span class="tk-buttons">
                            <Btn v-if="row.state === 'approved' && info.service" variant="primary" size="sm" :disabled="busy" @click="order(row)">{{ t('c_zo_sites.tk_order', { service: info.service }) }}</Btn>
                            <Btn v-for="s in row.next" :key="s" :variant="s === row.next[0] ? 'secondary' : 'ghost'" size="sm" :disabled="busy" @click="setState(row, s)">{{ t(`c_zo_sites.tk_to_${s}`) }}</Btn>
                            <Btn v-if="row.state === 'sent'" variant="ghost" size="sm" :disabled="busy" @click="setState(row, 'sent')">{{ t('c_zo_sites.tk_save_tracking') }}</Btn>
                        </span>
                    </div>
                </template>
            </DataTable>
            <div v-if="more"><Btn variant="ghost" :disabled="busy" @click="loadMore">{{ t('c_zo_sites.tk_more') }}</Btn></div>
        </template>

        <h3>{{ t('c_zo_sites.tk_import_title') }}</h3>
        <p class="muted">{{ t('c_zo_sites.tk_import_note') }}</p>
        <Field id="sit-tk-file" :label="t('c_zo_sites.tk_f_file')"><template #control="{ id }">
            <input :id="id" class="field-input" type="file" accept=".csv,text/csv" :disabled="importing" @change="choose">
        </template></Field>
        <form v-if="file" class="me-form" @submit.prevent="bringIn">
            <p>{{ t('c_zo_sites.tk_file_rows', { n: file.rows.length }) }} <span v-if="file.cut">{{ t('c_zo_sites.tk_file_cut') }}</span></p>
            <Field v-for="k in TOOLKIT_COLUMNS" :key="k" :id="`sit-tk-col-${k}`" :label="t(`c_zo_sites.tk_c_${k}`)"><template #control="{ id }">
                <select :id="id" v-model="match[k]" class="select" :disabled="importing">
                    <option value="">{{ t('c_zo_sites.tk_c_none') }}</option>
                    <option v-for="h in file.headings" :key="h" :value="h">{{ h }}</option>
                </select>
            </template></Field>
            <p v-if="!columnsReady(match)" class="muted">{{ t('c_zo_sites.tk_match_need') }}</p>
            <div><Btn variant="primary" type="submit" :disabled="importing || busy || !columnsReady(match)">{{ t('c_zo_sites.tk_import') }}</Btn></div>
            <p v-if="importing || sent" role="status">{{ t('c_zo_sites.tk_import_progress', { sent, all: file.rows.length }) }}</p>
            <p v-if="sums" role="status">{{ t('c_zo_sites.tk_import_sums', sums) }}</p>
        </form>
    </section>
</template>

<style scoped>
.tk-counts, .tk-buttons { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.tk-row { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: end; }
.tk-details { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: var(--space-1) var(--space-3); margin: 0; }
.tk-details dt { font-weight: 600; }
.tk-details dd { margin: 0; overflow-wrap: anywhere; }
.tk-next { display: grid; gap: var(--space-2); }
</style>
