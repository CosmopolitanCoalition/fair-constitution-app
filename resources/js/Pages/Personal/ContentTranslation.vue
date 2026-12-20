<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
/**
 * Lane text-translation (W-0637). One translation beside its source, line by line.
 *
 * The owner corrects lines and saves them. The times and every other line of the file stay as
 * they were. A line that holds a glossary term and lacks its required translation is flagged
 * here. It is never changed for the owner. The translation is marked machine translated until the
 * owner marks it reviewed. Anyone who sees the project reads this page. Only the owner changes it.
 *
 * Two zones: the lines (the thing being edited) and the controls (state, review, save, glossary).
 * One column on a narrow screen. The table stacks into labelled rows on a phone.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { languageName } from '@/lib/messageLanguage.js';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ page: Object });
const { t, locale } = useI18n();
const pg = ref({ ...props.page });
const edits = ref({}); // line number -> new text
const busy = ref(false), error = ref(''), notice = ref('');
const onlyFlagged = ref(false);

const base = computed(() => `/workspace/content/${pg.value.project.id}/translations/${pg.value.item.id}`);
const rows = computed(() => (pg.value.rows || []).filter(r => !onlyFlagged.value || r.flags.length));
const changed = computed(() => Object.keys(edits.value).length);
// A language is shown by its name in the reader's language, never by its code.
const langName = code => (code ? languageName(code, locale.value) : '');
const valueOf = r => (r.n in edits.value ? edits.value[r.n] : r.text);

function edit(r, value) {
    if (value === r.text) { const next = { ...edits.value }; delete next[r.n]; edits.value = next; return; }
    edits.value = { ...edits.value, [r.n]: value };
}

async function send(path, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.page) pg.value = j.page;
        notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function save() {
    const j = await send(`${base.value}/lines`, 'PATCH', { lines: edits.value }, t('c_personal.ttr_lines_saved'));
    if (j) edits.value = {};
}
const review = reviewed => send(`${base.value}/review`, 'POST', { reviewed }, reviewed ? t('c_personal.ttr_review_done') : t('c_personal.ttr_review_undone'));
</script>

<template>
    <MePage :title="pg.item.name">
        <template #intro>{{ t('c_personal.ttr_page_intro') }}</template>
        <template #actions>
            <Link :href="`/workspace/content/${pg.project.id}`" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.ttr_back', { name: pg.project.name }) }}</Link>
            <Link href="/workspace/content/glossary" class="btn btn--ghost btn--sm"><Icon name="languages" size="sm" />{{ t('c_personal.ttr_glossary_link') }}</Link>
        </template>
        <template #tabs>
            <CheckboxField v-model="onlyFlagged">{{ t('c_personal.ttr_only_flagged') }}</CheckboxField>
        </template>

        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="pg.problem" role="status" class="frame-notice"><Icon name="alert-triangle" size="sm" />{{ pg.problem }}</p>

        <div class="tr-zones">
            <section class="frame-card tr-zone-main" aria-labelledby="ttr-lines">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="ttr-lines">{{ t('c_personal.ttr_lines_title') }}</h2></div>
                <EmptyState v-if="!rows.length" icon="file-text" :title="onlyFlagged ? t('c_personal.ttr_no_flags') : t('c_me_content.tr_no_lines_title')" :body="onlyFlagged ? t('c_me_content.tr_no_flagged_body') : t('c_me_content.tr_no_lines_body')">
                    <Btn v-if="onlyFlagged" variant="ghost" size="sm" @click="onlyFlagged = false">{{ t('c_me_content.tr_show_all') }}</Btn>
                </EmptyState>
                <SortedRows v-else :rows="rows" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="ttr-table me-table">
                    <thead>
                        <tr>
                            <SortTh :sort="tableSort" col="n" scope="col">{{ t('c_personal.ttr_col_n') }}</SortTh>
                            <SortTh :sort="tableSort" col="source" scope="col">{{ t('c_personal.ttr_col_source') }}</SortTh>
                            <SortTh :sort="tableSort" col="text" scope="col">{{ t('c_personal.ttr_col_text') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in sortedRows" :key="r.n" :class="{ 'ttr-flagged': r.flags.length }">
                            <td :data-label="t('c_personal.ttr_col_n')">{{ r.n + 1 }}</td>
                            <td :data-label="t('c_personal.ttr_col_source')">{{ r.source ?? '' }}</td>
                            <td :data-label="t('c_personal.ttr_col_text')">
                                <textarea v-if="pg.can_manage" class="field-input" rows="2" maxlength="2000" :aria-label="t('c_personal.ttr_line_label', { n: r.n + 1 })"
                                    :value="valueOf(r)" @input="edit(r, $event.target.value)" />
                                <span v-else>{{ r.text }}</span>
                                <span v-if="r.n in edits" class="frame-chip frame-chip--info ttr-flag"><Icon name="sparkles" size="sm" />{{ t('c_me_content.tr_changed') }}</span>
                                <p v-for="f in r.flags" :key="f.term" class="frame-chip frame-chip--warn ttr-flag"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.ttr_flag', { term: f.term, required: f.required }) }}</p>
                            </td>
                        </tr>
                    </tbody>
                </table></SortedRows>
            </section>

            <aside class="tr-zone-side" :aria-label="t('c_me_content.tr_controls')">
                <section class="frame-card" aria-labelledby="ttr-state">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="languages" size="sm" /></span><h2 id="ttr-state">{{ t('c_personal.ttr_state_title') }}</h2></div>
                    <div class="tr-chips">
                        <span v-if="pg.review === 'reviewed'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.ttr_reviewed') }}</span>
                        <span v-else class="frame-chip frame-chip--info"><Icon name="sparkles" size="sm" />{{ t('c_personal.ttr_machine') }}</span>
                        <span v-if="pg.flags" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.ttr_flag_count', { n: pg.flags }) }}</span>
                        <span v-else class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.ttr_no_flags') }}</span>
                        <span v-if="!pg.can_manage" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_me_content.read_only') }}</span>
                    </div>
                    <p class="tr-line">{{ pg.from ? t('c_personal.ttr_from_to', { from: langName(pg.from), to: langName(pg.to) }) : t('c_personal.ttr_into', { to: langName(pg.to) }) }}</p>
                    <p v-if="pg.source" class="frame-row-s">{{ t('c_personal.ttr_source_is', { name: pg.source.name }) }}</p>
                    <p v-if="!pg.can_manage" class="frame-row-s">{{ t('c_personal.ttr_read_only') }}</p>
                    <div v-if="pg.can_manage" class="tr-actions">
                        <Btn variant="primary" :disabled="busy || !changed" @click="save"><Icon name="check" size="sm" />{{ t('c_personal.ttr_save', { n: changed }) }}</Btn>
                        <Btn v-if="pg.review !== 'reviewed'" variant="secondary" :disabled="busy || changed > 0" @click="review(true)">{{ t('c_personal.ttr_mark_reviewed') }}</Btn>
                        <Btn v-else variant="ghost" :disabled="busy" @click="review(false)">{{ t('c_personal.ttr_mark_machine') }}</Btn>
                        <p v-if="pg.review !== 'reviewed' && changed > 0" class="frame-row-s">{{ t('c_me_content.tr_save_first') }}</p>
                    </div>
                </section>
            </aside>
        </div>
    </MePage>
</template>

<style scoped>
/* Two zones: the lines and the controls. One column when the screen is narrow. */
.tr-zones { display: flex; flex-wrap: wrap; gap: var(--space-4); align-items: flex-start; }
.tr-zone-main { flex: 3 1 min(100%, 34rem); min-inline-size: 0; }
.tr-zone-side { flex: 1 1 min(100%, 17rem); min-inline-size: 0; position: sticky; inset-block-start: var(--space-3); }
.tr-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.tr-line { margin-block: var(--space-3) var(--space-1); }
.tr-actions { display: grid; gap: var(--space-2); justify-items: start; margin-block-start: var(--space-3); }
.ttr-table td:first-child { inline-size: 3rem; }
.ttr-flag { white-space: normal; margin-block-start: var(--space-1); }
@media (min-width: 40.01rem) { .ttr-table td:nth-child(2), .ttr-table td:nth-child(3) { inline-size: 48%; } }
.ttr-table textarea { inline-size: 100%; }
.ttr-flagged td { background: color-mix(in oklch, var(--status-warning) 12%, var(--gov-surface)); }
@media (max-width: 40rem) { .tr-zone-side { position: static; } }
</style>
