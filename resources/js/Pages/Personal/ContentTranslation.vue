<script setup>
/**
 * Lane text-translation (W-0637). One translation beside its source, line by line.
 *
 * The owner corrects lines and saves them. The times and every other line of the file stay as
 * they were. A line that holds a glossary term and lacks its required translation is flagged
 * here. It is never changed for the owner. The translation is marked machine translated until the
 * owner marks it reviewed. Anyone who sees the project reads this page. Only the owner changes it.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ page: Object });
const { t } = useI18n();
const pg = ref({ ...props.page });
const edits = ref({}); // line number -> new text
const busy = ref(false), error = ref(''), notice = ref('');
const onlyFlagged = ref(false);

const base = computed(() => `/workspace/content/${pg.value.project.id}/translations/${pg.value.item.id}`);
const rows = computed(() => (pg.value.rows || []).filter(r => !onlyFlagged.value || r.flags.length));
const changed = computed(() => Object.keys(edits.value).length);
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
        <p><Link :href="`/workspace/content/${pg.project.id}`">{{ t('c_personal.ttr_back', { name: pg.project.name }) }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="pg.problem" role="status" class="settings-notice">{{ pg.problem }}</p>
        <p v-if="!pg.can_manage" class="muted">{{ t('c_personal.ttr_read_only') }}</p>

        <section class="app-setting-card" aria-labelledby="ttr-state">
            <h3 id="ttr-state">{{ t('c_personal.ttr_state_title') }}</h3>
            <p>
                <span class="settings-pill">{{ pg.review === 'reviewed' ? t('c_personal.ttr_reviewed') : t('c_personal.ttr_machine') }}</span>
                <span v-if="pg.from"> {{ t('c_personal.ttr_from_to', { from: pg.from, to: pg.to }) }}</span>
                <span v-else> {{ t('c_personal.ttr_into', { to: pg.to }) }}</span>
            </p>
            <p v-if="pg.source" class="muted">{{ t('c_personal.ttr_source_is', { name: pg.source.name }) }}</p>
            <p>{{ pg.flags ? t('c_personal.ttr_flag_count', { n: pg.flags }) : t('c_personal.ttr_no_flags') }}</p>
            <div v-if="pg.can_manage" class="cluster">
                <Btn v-if="pg.review !== 'reviewed'" variant="primary" :disabled="busy || changed > 0" @click="review(true)">{{ t('c_personal.ttr_mark_reviewed') }}</Btn>
                <Btn v-else variant="ghost" :disabled="busy" @click="review(false)">{{ t('c_personal.ttr_mark_machine') }}</Btn>
                <Link href="/workspace/content/glossary">{{ t('c_personal.ttr_glossary_link') }}</Link>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="ttr-lines">
            <h3 id="ttr-lines">{{ t('c_personal.ttr_lines_title') }}</h3>
            <div class="cluster">
                <label><input v-model="onlyFlagged" type="checkbox"> {{ t('c_personal.ttr_only_flagged') }}</label>
                <Btn v-if="pg.can_manage" variant="primary" :disabled="busy || !changed" @click="save">{{ t('c_personal.ttr_save', { n: changed }) }}</Btn>
            </div>
            <table class="ttr-table me-table">
                <thead>
                    <tr>
                        <th scope="col">{{ t('c_personal.ttr_col_n') }}</th>
                        <th scope="col">{{ t('c_personal.ttr_col_source') }}</th>
                        <th scope="col">{{ t('c_personal.ttr_col_text') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.n" :class="{ 'ttr-flagged': r.flags.length }">
                        <td :data-label="t('c_personal.ttr_col_n')">{{ r.n + 1 }}</td>
                        <td :data-label="t('c_personal.ttr_col_source')">{{ r.source ?? '' }}</td>
                        <td :data-label="t('c_personal.ttr_col_text')">
                            <textarea v-if="pg.can_manage" class="field-input" rows="2" maxlength="2000" :aria-label="t('c_personal.ttr_line_label', { n: r.n + 1 })"
                                :value="valueOf(r)" @input="edit(r, $event.target.value)" />
                            <span v-else>{{ r.text }}</span>
                            <p v-for="f in r.flags" :key="f.term" class="frame-chip frame-chip--warn ttr-flag"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.ttr_flag', { term: f.term, required: f.required }) }}</p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </MePage>
</template>

<style scoped>
.ttr-table { width: 100%; border-collapse: collapse; }
.ttr-table th, .ttr-table td { text-align: start; vertical-align: top; padding: var(--space-2, 0.5rem); border-block-end: 1px solid var(--gov-border); }
.ttr-table td:first-child { inline-size: 3rem; }
.ttr-flag { white-space: normal; margin-block-start: var(--space-1); }
@media (min-width: 40.01rem) { .ttr-table td:nth-child(2), .ttr-table td:nth-child(3) { inline-size: 48%; } }
.ttr-table textarea { width: 100%; }
.ttr-flagged td { background: color-mix(in oklch, var(--status-warning) 12%, var(--gov-surface)); }
</style>
