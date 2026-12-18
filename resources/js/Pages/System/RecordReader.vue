<script setup>
/**
 * Lane record-translation (W-0705). One public record in the reader's language.
 *
 * Each segment (the title and each paragraph) shows its translation with a mark: machine translated
 * or reviewed. A segment with no translation shows in the original. "Show original" puts the original
 * beside a segment, or beside every segment. The original is always the legal text.
 * A reader of the language can correct a segment and mark it reviewed. Each change is kept.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ page: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.page);
const busy = ref(false), error = ref(''), notice = ref('');
const showAll = ref(false);
const shown = ref({}); // segment index -> true when its original is shown
const editing = ref({}); // segment index -> draft text
const history = ref({}); // segment index -> list of changes

const translatedView = computed(() => state.value.language !== state.value.source_language);
const title = computed(() => {
    const first = (state.value.segments || [])[0];
    return first && first.part === 'title' ? first.text : t('c_personal.rtr_title');
});
const body = computed(() => (state.value.segments || []).filter(s => s.part !== 'title'));
const titleSegment = computed(() => {
    const first = (state.value.segments || [])[0];
    return first && first.part === 'title' ? first : null;
});
const languageChoices = computed(() => [state.value.source_language, ...(state.value.languages || [])]);

function markOf(s) {
    if (!translatedView.value) return null;
    if (s.state === 'reviewed') return { tone: 'ok', icon: 'check', label: t('c_personal.rtr_mark_reviewed') };
    if (s.state === 'machine') return { tone: 'info', icon: 'languages', label: t('c_personal.rtr_mark_machine') };
    return { tone: 'muted', icon: 'file-text', label: t('c_personal.rtr_mark_original') };
}
const originalShown = s => showAll.value || !!shown.value[s.index];

async function load(lang) {
    busy.value = true; error.value = '';
    try {
        const r = await fetch(`/records/${state.value.record.seq}/read?lang=${encodeURIComponent(lang)}`, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error(t('c_personal.failed'));
        state.value = await r.json();
        editing.value = {}; history.value = {};
        window.history.replaceState(window.history.state, '', `/records/${state.value.record.seq}?lang=${encodeURIComponent(lang)}`);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function save(s, accept) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const text = accept ? null : (editing.value[s.index] ?? '');
        const r = await csrfFetch(`/records/translations/${s.memory_id}/review`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ text }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = t('c_personal.rtr_saved');
        await load(state.value.language);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

function cancel(s) {
    const next = { ...editing.value };
    delete next[s.index];
    editing.value = next;
}

async function showHistory(s) {
    error.value = '';
    try {
        const r = await fetch(`/records/translations/${s.memory_id}/history`, { headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        history.value = { ...history.value, [s.index]: j.history || [] };
    } catch (e) { error.value = e.message; }
}
</script>

<template>
    <CivicPage :title="title" :area="t('c_civic_frame.area_records')">
        <template #intro>{{ t('c_personal.rtr_legal_note') }}</template>
        <template #actions>
            <Link href="/system/public-records" class="btn btn--ghost">{{ t('c_personal.rtr_back') }}</Link>
        </template>

        <Banner v-if="state.record.ballot && translatedView" tone="warning" :title="t('c_personal.rtr_ballot_title')">{{ t('c_personal.rtr_ballot_note') }}</Banner>
        <Banner v-if="translatedView && !state.complete" tone="info">{{ t('c_personal.rtr_partial', { done: state.translated, total: state.total }) }}</Banner>
        <Banner v-if="!state.promise.active" tone="info">{{ t('c_personal.rtr_promise_none') }}</Banner>
        <p v-if="error" class="civ-note" role="alert">{{ error }}</p>
        <p v-if="notice" class="civ-note" role="status">{{ notice }}</p>

        <FrameCard v-if="languageChoices.length > 1 || translatedView" :title="t('c_personal.rtr_language')">
            <div class="civ-actions rr-lang">
                <div v-if="languageChoices.length > 1" class="field">
                    <label class="field-label" for="rr-language">{{ t('c_personal.rtr_language') }}</label>
                    <select id="rr-language" class="select" :value="state.language" :disabled="busy" @change="load($event.target.value)">
                        <option v-for="code in languageChoices" :key="code" :value="code">{{ code === state.source_language ? t('c_personal.rtr_original_language', { code }) : code }}</option>
                    </select>
                </div>
                <Btn v-if="translatedView" variant="secondary" size="sm" @click="showAll = !showAll">{{ showAll ? t('c_personal.rtr_hide_original_all') : t('c_personal.rtr_show_original_all') }}</Btn>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_civic_frame.rc_rr_text')">
            <ol class="rr-segments">
                <li v-for="s in (titleSegment ? [titleSegment, ...body] : body)" :key="s.index" class="rr-segment">
                    <div v-if="markOf(s) || (translatedView && s.state !== 'original')" class="civ-actions">
                        <CivicChip v-if="markOf(s)" :tone="markOf(s).tone" :icon="markOf(s).icon">{{ markOf(s).label }}</CivicChip>
                        <Btn v-if="translatedView && s.state !== 'original'" variant="ghost" size="sm" @click="shown[s.index] = !shown[s.index]">{{ originalShown(s) ? t('c_personal.rtr_hide_original') : t('c_personal.rtr_show_original') }}</Btn>
                    </div>
                    <p :lang="s.state === 'original' ? state.source_language : state.language" class="rr-text" :class="{ 'rr-title': s.part === 'title' }">{{ s.text }}</p>
                    <blockquote v-if="translatedView && s.state !== 'original' && originalShown(s)" :lang="state.source_language" class="rr-original">
                        <strong>{{ t('c_personal.rtr_original_label') }}</strong> {{ s.original }}
                    </blockquote>

                    <div v-if="state.can_review && s.memory_id" class="civ-form">
                        <template v-if="editing[s.index] !== undefined">
                            <div class="field">
                                <label class="field-label" :for="`rr-edit-${s.index}`">{{ t('c_personal.rtr_correct_label') }}</label>
                                <textarea :id="`rr-edit-${s.index}`" v-model="editing[s.index]" class="field-input" rows="4" :lang="state.language" />
                            </div>
                            <div class="civ-actions">
                                <Btn variant="primary" size="sm" :disabled="busy" @click="save(s, false)">{{ t('c_personal.rtr_save_reviewed') }}</Btn>
                                <Btn variant="ghost" size="sm" @click="cancel(s)">{{ t('c_personal.rtr_cancel') }}</Btn>
                            </div>
                        </template>
                        <div v-else class="civ-actions">
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="editing[s.index] = s.state === 'original' ? '' : s.text">{{ s.state === 'original' ? t('c_personal.rtr_write') : t('c_personal.rtr_correct') }}</Btn>
                            <Btn v-if="s.state === 'machine'" variant="ghost" size="sm" :disabled="busy" @click="save(s, true)">{{ t('c_personal.rtr_accept') }}</Btn>
                            <Btn v-if="s.state !== 'original'" variant="ghost" size="sm" @click="showHistory(s)">{{ t('c_personal.rtr_changes') }}</Btn>
                        </div>
                        <ul v-if="history[s.index]" class="civ-note">
                            <li v-if="!history[s.index].length">{{ t('c_personal.rtr_no_changes') }}</li>
                            <li v-for="(h, i) in history[s.index]" :key="i">{{ t('c_personal.rtr_change_line', { at: h.at, by: h.by || t('c_personal.rtr_someone') }) }}</li>
                        </ul>
                    </div>
                </li>
            </ol>
            <p v-if="translatedView && !state.can_review" class="civ-note frame-card-foot">{{ t('c_civic_frame.rc_rr_who_reviews') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.rr-lang { align-items: end; }
.rr-segments { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: var(--space-4); }
.rr-segment { display: flex; flex-direction: column; gap: var(--space-2); min-inline-size: 0; }
.rr-text { margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
.rr-title { font-weight: 600; font-size: var(--text-lg); }
.rr-original { margin: 0; white-space: pre-line; overflow-wrap: anywhere; color: var(--gov-fg-muted); font-size: var(--text-sm); border-inline-start: 3px solid var(--gov-border); padding-inline-start: var(--space-2); }
</style>
