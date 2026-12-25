<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * Lane parity-page (W-0632, W-0536). The parity page of the home assistant's features.
 *
 * Each row is one feature name of the home assistant, grouped. "Built" is read by the server at run
 * time: the Statecraft page is in the page registry, or the tool is built in the tool catalogue.
 * "Seen" is a different column. Only the node operator sets it, by hand, after a real look.
 * The page never sets a mark by itself.
 *
 * The second part shows, for each group, whether its service, tab, voice words and routine steps
 * exist in Statecraft now (the data-free feature package, W-0536).
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    ready: Boolean, can_mark: Boolean, groups: Array, rows: Array, package: Array, export: String, today: String,
    // Lane routine-pack (W-0677): the flows of a feature package the person brought in.
    flows: { type: Array, default: () => [] },
});
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const onlyNotSeen = ref(false), onlyNoPage = ref(false);
// The row whose mark is open for change, and the values in its form.
const editing = ref(null);
const form = ref({ state: 'seen', looked_on: '', note: '' });

const stateOptions = computed(() => [
    { value: 'seen', label: t('c_personal.pty_mark_seen') },
    { value: 'not_seen', label: t('c_personal.pty_mark_not_seen') },
]);
const isSeen = r => r.mark?.state === 'seen';
const noPage = r => r.link.kind === 'none' || !r.built;
const shown = computed(() => state.value.rows.filter(r => (!onlyNotSeen.value || !isSeen(r)) && (!onlyNoPage.value || noPage(r))));
const byGroup = computed(() => (state.value.groups || []).map(g => ({ group: g, rows: shown.value.filter(r => r.group === g) })).filter(g => g.rows.length));
const counts = computed(() => ({
    total: state.value.rows.length,
    seen: state.value.rows.filter(isSeen).length,
    built: state.value.rows.filter(r => r.built).length,
}));

const groupName = g => t(`c_personal.pty_group_${g}`);
const linkText = r => (r.link.kind === 'none' ? t('c_personal.pty_link_none')
    : t(r.link.kind === 'page' ? 'c_personal.pty_link_page' : 'c_personal.pty_link_tool', { name: r.link.name || r.link.id }));
const markText = r => (!r.mark ? t('c_personal.pty_mark_none')
    : t(r.mark.state === 'seen' ? 'c_personal.pty_mark_seen' : 'c_personal.pty_mark_not_seen'));
const when = v => (v ? lf.dateTime(v) : '');

function open(r) {
    editing.value = r.id;
    form.value = { state: r.mark?.state || 'seen', looked_on: r.mark?.looked_on || state.value.today, note: r.mark?.note || '' };
    error.value = ''; notice.value = '';
}

async function save(r) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const res = await csrfFetch('/node/parity/mark', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ feature: r.id, ...form.value }),
        });
        const j = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...state.value, ...j };
        editing.value = null;
        notice.value = t('c_personal.pty_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// The export is the plain text the server wrote for every row.
function download() {
    const blob = new Blob([state.value.export || ''], { type: 'text/plain;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `parity-${state.value.today}.txt`;
    a.click();
    URL.revokeObjectURL(a.href);
}
async function copy() {
    try { await navigator.clipboard.writeText(state.value.export || ''); notice.value = t('c_personal.pty_copied'); } catch { error.value = t('c_personal.pty_copy_failed'); }
}
</script>

<template>
    <NodeFrame page="node-parity" :title="t('c_personal.pty_title')">
        <template #intro>{{ t('c_personal.pty_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.pty_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="pty-how">
            <h2 id="pty-how">{{ t('c_personal.pty_how_title') }}</h2>
            <p class="muted">{{ t('c_personal.pty_how_built') }}</p>
            <p class="muted">{{ t('c_personal.pty_how_seen') }}</p>
            <p class="muted">{{ t('c_personal.pty_how_source') }}</p>
            <p>{{ t('c_personal.pty_counts', { ...counts, count: counts.total }) }}</p>
            <p v-if="!state.can_mark" class="muted">{{ t('c_personal.pty_operator_only') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="pty-list">
            <h2 id="pty-list">{{ t('c_personal.pty_list_title') }}</h2>
            <div class="cluster pty-filters">
                <CheckboxField v-model="onlyNotSeen" name="only_not_seen">{{ t('c_personal.pty_filter_not_seen') }}</CheckboxField>
                <CheckboxField v-model="onlyNoPage" name="only_no_page">{{ t('c_personal.pty_filter_no_page') }}</CheckboxField>
                <Btn variant="secondary" @click="download">{{ t('c_personal.pty_export') }}</Btn>
                <Btn variant="ghost" @click="copy">{{ t('c_personal.pty_copy') }}</Btn>
            </div>
            <p v-if="!byGroup.length" class="muted">{{ t('c_personal.pty_empty') }}</p>

            <div v-for="g in byGroup" :key="g.group" class="pty-group">
                <h3>{{ groupName(g.group) }}</h3>
                <div class="pty-scroll">
                    <SortedRows :rows="g.rows" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="pty-table">
                        <thead>
                            <tr>
                                <SortTh :sort="tableSort" col="name" scope="col">{{ t('c_personal.pty_col_feature') }}</SortTh>
                                <SortTh :sort="tableSort" col="rows" :value="(r) => r.rows.join(', ')" scope="col">{{ t('c_personal.pty_col_rows') }}</SortTh>
                                <SortTh :sort="tableSort" col="link" :value="(r) => linkText(r)" scope="col">{{ t('c_personal.pty_col_statecraft') }}</SortTh>
                                <SortTh :sort="tableSort" col="built" scope="col">{{ t('c_personal.pty_col_built') }}</SortTh>
                                <SortTh :sort="tableSort" col="mark" :value="(r) => markText(r)" scope="col">{{ t('c_personal.pty_col_mark') }}</SortTh>
                                <SortTh :sort="tableSort" col="work_row" scope="col">{{ t('c_personal.pty_col_work') }}</SortTh>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="r in sortedRows" :key="r.id">
                                <tr>
                                    <th scope="row">{{ r.name }}</th>
                                    <td>{{ listText(r.rows) }}</td>
                                    <td>{{ linkText(r) }}</td>
                                    <td><span class="settings-pill">{{ r.built ? t('c_personal.pty_built_yes') : t('c_personal.pty_built_no') }}</span></td>
                                    <td>
                                        <span class="settings-pill">{{ markText(r) }}</span>
                                        <span v-if="r.mark?.looked_on"> {{ r.mark.looked_on }}</span>
                                        <p v-if="r.mark?.note" class="muted pty-note">{{ r.mark.note }}</p>
                                        <p v-if="r.mark" class="muted pty-note">{{ t('c_personal.pty_marked_by', { name: r.mark.by_name || t('c_personal.pty_someone'), when: when(r.mark.at) }) }}</p>
                                        <Btn v-if="state.can_mark && state.ready && editing !== r.id" variant="ghost" @click="open(r)">{{ t('c_personal.pty_set_mark') }}</Btn>
                                    </td>
                                    <td>{{ r.work_row }}</td>
                                </tr>
                                <tr v-if="editing === r.id">
                                    <td colspan="6">
                                        <form class="pty-form" @submit.prevent="save(r)">
                                            <RadioGroup v-model="form.state" :name="`pty-state-${r.id}`" :label="t('c_personal.pty_form_legend', { name: r.name })" :options="stateOptions" />
                                            <Field :label="t('c_personal.pty_form_day')" :required="form.state === 'seen'">
                                                <template #control="{ id, describedBy }">
                                                    <input :id="id" class="field-input" type="date" v-model="form.looked_on" :max="state.today" :required="form.state === 'seen'" :aria-describedby="describedBy">
                                                </template>
                                            </Field>
                                            <Field :label="t('c_personal.pty_form_note')" :hint="t('c_personal.pty_form_hint')">
                                                <template #control="{ id, describedBy }">
                                                    <input :id="id" class="field-input" type="text" v-model="form.note" maxlength="300" autocomplete="off" :aria-describedby="describedBy">
                                                </template>
                                            </Field>
                                            <div class="cluster">
                                                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pty_save') }}</Btn>
                                                <Btn variant="ghost" :disabled="busy" @click="editing = null">{{ t('c_personal.pty_cancel') }}</Btn>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table></SortedRows>
                </div>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="pty-package">
            <h2 id="pty-package">{{ t('c_personal.pty_package_title') }}</h2>
            <p class="muted">{{ t('c_personal.pty_package_note') }}</p>
            <div tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="pty-scroll">
                <SortedRows :rows="state.package" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="pty-table">
                    <thead>
                        <tr>
                            <SortTh :sort="tableSort" col="group" :value="(p) => groupName(p.group)" scope="col">{{ t('c_personal.pty_col_group') }}</SortTh>
                            <SortTh :sort="tableSort" col="service" :value="(p) => p.service.exists" scope="col">{{ t('c_personal.pty_col_service') }}</SortTh>
                            <SortTh :sort="tableSort" col="tab" :value="(p) => p.tab.exists" scope="col">{{ t('c_personal.pty_col_tab') }}</SortTh>
                            <SortTh :sort="tableSort" col="voice" :value="(p) => p.voice.exists" scope="col">{{ t('c_personal.pty_col_voice') }}</SortTh>
                            <SortTh :sort="tableSort" col="routine" :value="(p) => p.routine.exists" scope="col">{{ t('c_personal.pty_col_routine') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in sortedRows" :key="p.group">
                            <th scope="row">{{ groupName(p.group) }}</th>
                            <td v-for="part in ['service', 'tab', 'voice', 'routine']" :key="part">
                                <span class="settings-pill">{{ p[part].exists ? t('c_personal.pty_exists_yes') : t('c_personal.pty_exists_no') }}</span>
                                <p v-if="p[part].names.length" class="muted pty-note">{{ listText(p[part].names) }}</p>
                            </td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </section>

        <!-- Lane routine-pack (W-0677): each flow of a feature package, its routine, and whether it is covered. -->
        <section class="app-setting-card" aria-labelledby="rpk-flows">
            <h2 id="rpk-flows">{{ t('c_personal.rpk_parity_title') }}</h2>
            <p class="muted">{{ t('c_personal.rpk_parity_note') }}</p>
            <p v-if="!(state.flows || []).length" class="muted">{{ t('c_personal.rpk_parity_none') }}</p>
            <div v-else class="pty-scroll">
                <SortedRows :rows="state.flows" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="pty-table">
                    <thead>
                        <tr>
                            <SortTh :sort="tableSort" col="name" scope="col">{{ t('c_personal.rpk_parity_col_flow') }}</SortTh>
                            <SortTh :sort="tableSort" col="group" scope="col">{{ t('c_personal.rpk_parity_col_group') }}</SortTh>
                            <SortTh :sort="tableSort" col="exists" scope="col">{{ t('c_personal.rpk_parity_col_routine') }}</SortTh>
                            <SortTh :sort="tableSort" col="covered" scope="col">{{ t('c_personal.rpk_parity_col_covered') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="f in sortedRows" :key="f.routine_id">
                            <th scope="row">{{ f.name }}</th>
                            <td>{{ f.group ? t(`c_personal.rpk_group_${f.group}`) : '' }}</td>
                            <td>
                                <a v-if="f.exists" :href="`/workspace/routines/editor?id=${f.routine_id}`">{{ t('c_personal.rpk_parity_open') }}</a>
                                <span v-else>{{ t('c_personal.rpk_parity_gone') }}</span>
                            </td>
                            <td>
                                <span class="settings-pill">{{ f.covered ? t('c_personal.rpk_parity_yes') : t('c_personal.rpk_parity_no') }}</span>
                                <p v-if="f.exists && !f.covered" class="muted pty-note">{{ t('c_personal.rpk_parity_left', { open: f.open, marked: f.marked }) }}<template v-if="!f.ran"> {{ t('c_personal.rpk_parity_not_run') }}</template></p>
                            </td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </div>
        </section>
    </NodeFrame>
</template>

<style scoped>
.pty-filters { align-items: center; gap: 0.75rem; flex-wrap: wrap; margin-block: 0.5rem; }
.pty-group { margin-block-start: 1rem; }
.pty-scroll { overflow-x: auto; }
.pty-table { width: 100%; border-collapse: collapse; }
.pty-table th, .pty-table td { text-align: start; vertical-align: top; padding: 0.4rem 0.5rem; border-block-end: 1px solid var(--border, currentColor); }
.pty-table thead th { font-weight: 600; }
.pty-note { margin: 0.25rem 0 0; overflow-wrap: anywhere; }
.pty-form { display: grid; gap: 0.6rem; }
.pty-form label { display: grid; gap: 0.25rem; }
.pty-form fieldset label { display: inline-flex; gap: 0.35rem; margin-inline-end: 1rem; }
</style>
