<script setup>
/**
 * Work row W-0967: the page of one transcript, under the record of its body.
 *
 * A person searches the lines, sees the name of each speaker and downloads the text. The speaker
 * of a line, the presiding role or the owner of the room corrects a line: the correction is a new
 * marked line and the first line stays on the page. A judge of the panel puts the lines of a
 * hearing on the docket of the case. A signed-in reader asks their own model for a summary. The
 * owner of a private room deletes its transcript. Every rule is on the server
 * (App\Services\Transcripts\MeetingTranscripts).
 */
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { inForce } from '@/lib/meetingTranscript.js';
import { languageName } from '@/lib/messageLanguage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';

const props = defineProps({
    transcript: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    me: { type: String, default: null },
    captionLanguage: { type: String, default: 'auto' },
    languages: { type: Array, default: () => [] },
    first: { type: Object, default: () => ({ lines: [], next: null, total: 0, note: null }) },
});
const { t, locale } = useI18n();
const lf = useLocaleFormat(); // dates in the app language
const w = (key, values) => t('c_transcript.' + key, values);
const base = '/transcripts/' + props.transcript.id;

const lines = ref(props.first.lines || []);
const next = ref(props.first.next ?? null);
const total = ref(props.first.total ?? 0);
const note = ref(props.first.note || null);
const search = ref('');
const searched = ref('');
const language = ref(props.captionLanguage || 'auto');
const busy = ref(false);
const error = ref('');
const notice = ref('');
const editing = ref(null);
const draft = ref('');
const summary = ref('');
const docketLeft = ref(props.transcript.docket_left || 0);
const confirmDelete = ref(false);

const when = (iso) => (iso ? lf.dateTime(iso) : '');
const clock = (iso) => (iso ? lf.time(iso) : '');
const mayCorrect = (line) => !!props.me && (props.can.correct_all || line.speaker_id === props.me);
const downloadHref = (format) => base + '/download?format=' + format;
const empty = computed(() => !lines.value.length);

async function call(url, { method = 'GET', body = null } = {}) {
    const response = await csrfFetch(url, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: method === 'GET' ? undefined : JSON.stringify(body ?? {}),
    }, t);
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.error || json.message || w('error'));
    return json;
}

async function act(fn) {
    if (busy.value) return;
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function read(after = 0) {
    const data = await call(base + '/lines?after=' + after + '&language=' + encodeURIComponent(language.value) + (searched.value ? '&q=' + encodeURIComponent(searched.value) : ''));
    lines.value = after ? lines.value.concat(data.lines) : data.lines;
    next.value = data.next ?? null;
    total.value = data.total ?? 0;
    note.value = data.note || null;
}
const runSearch = () => act(async () => { searched.value = search.value.trim(); await read(0); });
const clearSearch = () => act(async () => { search.value = ''; searched.value = ''; await read(0); });
const more = () => act(() => read(next.value));
const pickLanguage = () => act(() => read(0));

function startEdit(line) {
    editing.value = line.id;
    draft.value = (inForce(line) || line).original || (inForce(line) || line).text;
}
const saveEdit = (line) => act(async () => {
    await call(base + '/lines/' + line.id + '/correct', { method: 'POST', body: { text: draft.value } });
    editing.value = null;
    await read(0);
});
const askSummary = () => act(async () => { summary.value = (await call(base + '/summary', { method: 'POST' })).summary || ''; });
const toDocket = () => act(async () => {
    const data = await call(base + '/docket', { method: 'POST' });
    docketLeft.value = data.left ?? 0;
    notice.value = w('docket_done', { count: Number(data.entries) || 0 });
});
const remove = () => act(async () => {
    await call(base, { method: 'DELETE' });
    notice.value = w('deleted');
    router.visit(props.transcript.room || '/rooms');
});
</script>

<template>
    <PageScaffold :title="transcript.title">
        <template #intro>{{ w('page_intro') }}</template>

        <p class="tr-privacy" :class="{ 'tr-privacy--private': transcript.private }">{{ transcript.private ? w('page_private') : w('page_public') }}</p>
        <p class="muted">
            {{ w('page_started', { when: when(transcript.started_at) }) }}
            <span v-if="transcript.on" role="status"> · {{ w('page_on') }}</span>
        </p>
        <p class="tr-actions">
            <a v-if="transcript.room" :href="transcript.room">{{ w('page_room') }}</a>
            <a v-if="transcript.case" :href="transcript.case">{{ w('page_case') }}</a>
            <a :href="downloadHref('txt')" download>{{ w('download_text') }}</a>
            <a :href="downloadHref('vtt')" download>{{ w('download_vtt') }}</a>
        </p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <form class="tr-search" role="search" @submit.prevent="runSearch">
            <Field :label="w('search_label')">
                <template #control="{ id }"><input :id="id" v-model="search" type="search" class="field-input" maxlength="120" /></template>
            </Field>
            <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ w('search_button') }}</Btn>
            <Btn v-if="searched" variant="ghost" size="sm" :disabled="busy" @click="clearSearch">{{ w('search_clear') }}</Btn>
            <Field v-if="transcript.translate" :label="t('c_transcript.caption_language')">
                <template #control="{ id }">
                    <select :id="id" v-model="language" class="field-input" @change="pickLanguage">
                        <option value="auto">{{ w('caption_spoken') }}</option>
                        <option v-for="item in languages" :key="item.code" :value="item.code">{{ item.name }}</option>
                    </select>
                </template>
            </Field>
        </form>
        <p v-if="note" class="muted" role="status">{{ note }}</p>
        <p class="muted" role="status">{{ empty ? (searched ? w('lines_none') : w('lines_empty')) : w('lines_count', { count: total }) }}</p>

        <ol class="tr-lines">
            <li v-for="line in lines" :key="line.id" class="tr-line">
                <p class="tr-line__head">
                    <strong>{{ line.speaker || w('unknown_speaker') }}</strong>
                    <span v-if="line.by_voice" class="muted">({{ w('named_by_voice') }})</span>
                    <time :datetime="line.starts_at" class="muted">{{ clock(line.starts_at) }}</time>
                    <span v-if="line.translated && !inForce(line)" class="muted">({{ w('translated') }})</span>
                </p>
                <template v-if="inForce(line)">
                    <p class="tr-line__text">{{ inForce(line).text }}</p>
                    <p class="tr-line__mark">{{ inForce(line).by ? w('corrected_by', { name: inForce(line).by }) : w('corrected_plain') }}</p>
                    <p class="tr-line__first"><span class="muted">{{ w('first_line') }}:</span> <del>{{ line.original }}</del></p>
                </template>
                <p v-else class="tr-line__text">{{ line.text }}</p>
                <!-- Work row W-1020: a translated line names its first language, and its first text opens by a press. -->
                <details v-if="line.translated || (inForce(line) && inForce(line).translated)" class="tr-line__first">
                    <summary>{{ w('line_original_language', { language: line.language ? languageName(line.language, locale) : w('caption_spoken') }) }} · {{ w('line_show_original') }}</summary>
                    <p :lang="line.language || undefined">{{ inForce(line) ? inForce(line).original : line.original }}</p>
                </details>
                <template v-if="mayCorrect(line)">
                    <form v-if="editing === line.id" class="tr-edit" @submit.prevent="saveEdit(line)">
                        <Field :label="w('correct_label')" :hint="w('correct_note')">
                            <template #control="{ id, describedBy }"><textarea :id="id" v-model="draft" class="field-input" rows="3" maxlength="4000" :aria-describedby="describedBy" required></textarea></template>
                        </Field>
                        <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ w('correct_save') }}</Btn>
                        <Btn variant="ghost" size="sm" @click="editing = null">{{ w('correct_cancel') }}</Btn>
                    </form>
                    <Btn v-else variant="ghost" size="sm" @click="startEdit(line)">{{ w('correct') }}</Btn>
                </template>
            </li>
        </ol>
        <p v-if="next"><Btn variant="secondary" :disabled="busy" @click="more">{{ w('load_more') }}</Btn></p>

        <section v-if="can.summary && !empty" class="app-setting-card" aria-labelledby="tr-summary">
            <h3 id="tr-summary">{{ w('summary_title') }}</h3>
            <p class="muted">{{ w('summary_note') }}</p>
            <p v-if="summary" class="tr-summary">{{ summary }}</p>
            <Btn variant="secondary" :disabled="busy" @click="askSummary">{{ busy ? w('busy') : w('summary_button') }}</Btn>
        </section>

        <section v-if="can.docket && transcript.case" class="app-setting-card" aria-labelledby="tr-docket">
            <h3 id="tr-docket">{{ w('page_case') }}</h3>
            <p class="muted">{{ w('docket_note', { count: docketLeft }) }}</p>
            <Btn variant="secondary" :disabled="busy || docketLeft === 0" @click="toDocket">{{ w('docket_button') }}</Btn>
        </section>

        <section v-if="can.delete" class="app-setting-card" aria-labelledby="tr-delete">
            <h3 id="tr-delete">{{ w('delete_button') }}</h3>
            <template v-if="confirmDelete">
                <p role="alert">{{ w('delete_confirm') }}</p>
                <Btn variant="danger" :disabled="busy" @click="remove">{{ w('delete_yes') }}</Btn>
                <Btn variant="ghost" @click="confirmDelete = false">{{ w('correct_cancel') }}</Btn>
            </template>
            <Btn v-else variant="secondary" @click="confirmDelete = true">{{ w('delete_button') }}</Btn>
        </section>
        <FlowLaunchCards v-if="me" surface="rooms.transcript" />
    </PageScaffold>
</template>

<style scoped>
.tr-privacy { border-inline-start: .25rem solid var(--gov-border); padding: .5rem .75rem; margin: 0 0 .5rem; }
.tr-privacy--private { border-inline-start-color: var(--status-warning); }
.tr-actions { display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; }
.tr-search { display: flex; flex-wrap: wrap; gap: .75rem; align-items: end; margin: 1rem 0 .5rem; }
.tr-lines { list-style: none; margin: 1rem 0; padding: 0; display: grid; gap: .9rem; }
.tr-line { border-bottom: 1px solid var(--gov-border); padding-bottom: .75rem; }
.tr-line__head { display: flex; flex-wrap: wrap; gap: .6rem; align-items: baseline; margin: 0 0 .2rem; }
.tr-line__text { margin: 0; overflow-wrap: anywhere; font-size: 1.05rem; line-height: 1.5; }
.tr-line__mark { margin: .2rem 0 0; font-weight: 600; }
.tr-line__first { margin: .2rem 0 0; }
.tr-edit { display: grid; gap: .5rem; margin-top: .5rem; justify-items: start; }
.tr-summary { white-space: pre-wrap; }
:global([data-screen="tv"] .tr-line__text) { font-size: 1.6rem; }
</style>
