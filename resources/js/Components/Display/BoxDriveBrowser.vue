<script setup>
/**
 * The folders of an open USB drive of the display box (W-0741, lane box-files).
 *
 * The list comes in pages from the box. A folder opens. A picture, a video or a sound file opens in the
 * player of the display, read from the drive through the box's stream. Every other file shows its name
 * as text only: nothing on the drive is run. "Copy to my media folder" copies a file or this folder.
 * The copies show how far they are, and can be stopped and resumed.
 *
 * Touch, a keyboard and a TV remote all work: each control is a button, the arrow keys move between
 * rows, Page Down and Page Up turn the page, and Backspace goes up one folder.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { playItem } from '@/lib/player';
import { tvFocusOn } from '@/lib/tvFocus.js';
import Btn from '@/Components/Ui/Btn.vue';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({
    drive: { type: Object, required: true }, // { id, label, read_only }
});
const { t } = useI18n();

const path = ref('');
const list = ref({ entries: [], offset: 0, size: 50, total: 0, more: false, cut: false });
const busy = ref(false), error = ref(''), notice = ref('');
const copies = ref([]);
const listEl = ref(null);
let timer = null;

const sizeText = n => (n >= 1e9 ? t('c_personal.dbx_size_gb', { n: fixedText(n / 1e9, 1) }) : t('c_personal.dbx_size_mb', { n: Math.max(1, Math.round(n / 1e6)) }));
const join = name => (path.value ? `${path.value}/${name}` : name);
const pageSize = computed(() => Math.max(1, Number(list.value.size) || 50));
const pageNo = computed(() => Math.floor(list.value.offset / pageSize.value) + 1);
const playable = e => ['image', 'video', 'audio'].includes(e.kind);
const running = computed(() => copies.value.some(c => c.status === 'running'));

async function call(url, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        : await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body ?? {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

async function load(to = path.value, offset = 0) {
    busy.value = true; error.value = '';
    try {
        const j = await call(`/display/box/drives/page?id=${encodeURIComponent(props.drive.id)}&path=${encodeURIComponent(to)}&offset=${offset}`);
        path.value = j.path || '';
        list.value = { entries: j.entries || [], offset: j.offset || 0, size: j.size || 50, total: j.total || 0, more: !!j.more, cut: !!j.cut };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const up = () => load(path.value.split('/').slice(0, -1).join('/'));
const nextPage = () => { if (list.value.more) load(path.value, list.value.offset + pageSize.value); };
const prevPage = () => { if (list.value.offset > 0) load(path.value, Math.max(0, list.value.offset - pageSize.value)); };

/* A file from the drive in the player. The item carries its own address, the box's stream. */
function asItem(e) {
    const p = join(e.name);
    return { path: `box:${props.drive.id}:${p}`, src: `/display/box/drives/stream?id=${encodeURIComponent(props.drive.id)}&path=${encodeURIComponent(p)}`, kind: e.kind, name: e.name, dir: false, play: 'direct' };
}
function open(e) {
    if (e.folder) { load(join(e.name)); return; }
    if (!playable(e)) return;
    const siblings = list.value.entries.filter(x => !x.folder && playable(x)).map(asItem);
    playItem(asItem(e), siblings);
}

/* Copies into the person's media folder. */
async function loadCopies() {
    try { copies.value = (await call('/display/box/copies')).copies || []; } catch { /* the list stays as it was */ }
    clearTimeout(timer);
    if (running.value) timer = setTimeout(loadCopies, 2000);
}
async function copy(e = null) {
    error.value = ''; notice.value = '';
    try {
        await call('/display/box/copies', 'POST', { id: props.drive.id, path: e ? join(e.name) : path.value });
        notice.value = t('c_personal.bxf_copy_started');
    } catch (err) { error.value = err.message; }
    loadCopies();
}
async function copyAct(c, act) {
    error.value = '';
    try { await call(`/display/box/copies/${c.id}/${act}`, 'POST'); } catch (err) { error.value = err.message; }
    loadCopies();
}
const timeText = s => (s >= 3600 ? t('c_personal.bxf_hours', { n: Math.floor(s / 3600), m: Math.floor(s / 60) % 60 }) : s >= 60 ? t('c_personal.bxf_minutes', { n: Math.ceil(s / 60) }) : t('c_personal.bxf_seconds', { n: s }));

/* Keys of a keyboard and of a remote. */
function onKey(ev) {
    if (ev.altKey || ev.ctrlKey || ev.metaKey) return;
    const rows = [...(listEl.value?.querySelectorAll('[data-bxf-row]') || [])];
    const at = rows.indexOf(document.activeElement);
    // On a television the remote engine moves between the rows and out of the list (lib/tvInput.js).
    if (tvFocusOn() && ev.key.startsWith('Arrow')) return;
    const go = n => { const r = rows[Math.max(0, Math.min(rows.length - 1, at + n))]; r?.focus(); };
    const keys = { ArrowDown: () => go(1), ArrowUp: () => go(at < 0 ? 0 : -1), PageDown: nextPage, PageUp: prevPage, Backspace: () => { if (path.value) up(); else return false; } };
    const run = keys[ev.key];
    if (run && run() !== false) ev.preventDefault();
}

watch(() => props.drive.id, () => { path.value = ''; load(''); });
onMounted(() => { load(''); loadCopies(); });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="bxf" aria-live="polite" @keydown="onKey">
        <h3>{{ t('c_personal.dbx_files_title', { name: drive.label }) }}</h3>
        <p class="muted">{{ path ? '/' + path : '/' }} <span v-if="drive.read_only">· {{ t('c_personal.dbx_drive_is_ro') }}</span></p>
        <div class="bxf-line">
            <Btn v-if="path" variant="secondary" :disabled="busy" @click="up">{{ t('c_personal.dbx_files_up') }}</Btn>
            <Btn variant="secondary" :disabled="busy || !list.total" @click="copy()">{{ t('c_personal.bxf_copy_folder') }}</Btn>
        </div>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!busy && !list.entries.length" class="muted">{{ t('c_personal.dbx_files_empty') }}</p>
        <ul ref="listEl" class="bxf-list">
            <li v-for="e in list.entries" :key="e.name" class="bxf-row">
                <!-- The name is shown as text. A file of another kind does nothing when chosen. -->
                <button v-if="e.folder || playable(e)" type="button" class="bxf-open" data-bxf-row :disabled="busy" @click="open(e)">
                    <span class="bxf-kind">{{ t(`c_personal.bxf_kind_${e.kind}`) }}</span>
                    <span class="bxf-name">{{ e.name }}</span>
                    <span v-if="!e.folder" class="muted">{{ sizeText(e.size) }}</span>
                </button>
                <span v-else class="bxf-open bxf-other" tabindex="0" data-bxf-row>
                    <span class="bxf-kind">{{ t('c_personal.bxf_kind_other') }}</span>
                    <span class="bxf-name">{{ e.name }}</span>
                    <span class="muted">{{ sizeText(e.size) }}</span>
                </span>
                <Btn v-if="e.folder || playable(e)" variant="ghost" :disabled="busy" :aria-label="t('c_personal.bxf_copy_one', { name: e.name })" @click="copy(e)">{{ t('c_personal.bxf_copy') }}</Btn>
            </li>
        </ul>
        <div v-if="list.offset > 0 || list.more" class="bxf-line">
            <Btn variant="secondary" :disabled="busy || list.offset === 0" @click="prevPage">{{ t('c_personal.bxf_prev') }}</Btn>
            <span class="muted">{{ t('c_personal.bxf_page', { n: pageNo, from: list.offset + 1, to: list.offset + list.entries.length, total: list.total }) }}</span>
            <Btn variant="secondary" :disabled="busy || !list.more" @click="nextPage">{{ t('c_personal.bxf_next') }}</Btn>
        </div>
        <p v-if="list.cut" class="muted">{{ t('c_personal.dbx_files_more') }}</p>
        <p class="muted">{{ t('c_personal.bxf_other_note') }}</p>

        <section v-if="copies.length" class="bxf-copies" :aria-label="t('c_personal.bxf_copies_title')">
            <h4>{{ t('c_personal.bxf_copies_title') }}</h4>
            <ul class="bxf-list">
                <li v-for="c in copies" :key="c.id" class="bxf-copy">
                    <span><strong>{{ c.target }}</strong></span>
                    <progress :value="c.bytes_done" :max="Math.max(1, c.bytes_total)" :aria-label="t('c_personal.bxf_percent', { n: c.percent })" />
                    <span class="muted">
                        {{ t(`c_personal.bxf_state_${c.status}`) }} · {{ t('c_personal.bxf_counts', { count: c.files_total, done: c.files_done, total: c.files_total, part: sizeText(c.bytes_done), whole: sizeText(c.bytes_total), n: c.percent }) }}
                        <template v-if="c.status === 'running' && c.current"> · {{ c.current }}</template>
                        <template v-if="c.left_seconds"> · {{ t('c_personal.bxf_left', { time: timeText(c.left_seconds) }) }}</template>
                    </span>
                    <span v-if="c.message" class="muted">{{ c.message }}</span>
                    <span class="bxf-line">
                        <Btn v-if="c.status === 'running'" variant="secondary" @click="copyAct(c, 'stop')">{{ t('c_personal.bxf_stop') }}</Btn>
                        <Btn v-if="c.status === 'stopped' || c.status === 'failed'" variant="primary" @click="copyAct(c, 'resume')">{{ t('c_personal.bxf_resume') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>

<style scoped>
.bxf { margin-top: 1rem; }
.bxf-line { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; margin-block: 0.5rem; }
.bxf-list { list-style: none; padding: 0; margin: 0.5rem 0; }
.bxf-row { display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; border-top: 1px solid var(--gov-border, currentColor); }
.bxf-open { display: flex; flex: 1; align-items: center; gap: 0.6rem; min-block-size: 3rem; padding: 0.4rem 0.5rem; background: transparent; border: 0; color: inherit; font: inherit; text-align: start; cursor: pointer; overflow-wrap: anywhere; }
.bxf-other { cursor: default; }
.bxf-open:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: -3px; }
.bxf-kind { min-inline-size: 5.5rem; font-size: 0.85em; opacity: 0.8; }
.bxf-name { flex: 1; }
.bxf-copy { display: grid; gap: 0.3rem; padding-block: 0.6rem; border-top: 1px solid var(--gov-border, currentColor); }
.bxf-copy progress { inline-size: 100%; block-size: 0.9rem; }
</style>
