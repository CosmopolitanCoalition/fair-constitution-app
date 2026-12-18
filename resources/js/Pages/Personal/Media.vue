<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { sayToPage, useSpoken } from '@/lib/spokenAct';
import { mediaSrc, playItem, player } from '@/lib/player';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// folders-books lane (W-0605): the library the list shows, and the person's libraries.
import GroupingBar from '@/Components/Personal/GroupingBar.vue';
import GroupingMove from '@/Components/Personal/GroupingMove.vue';
// Lane main-media: on a helper box, the owner's own library on the main box is a second source.
import { csrfFetch } from '@/lib/csrf';
import { HERE, MAIN, mainFault, mainPlayItem, parentPath, sourceChoices } from '@/lib/mainMedia';
const library = ref('all'), libraries = ref([]);
const props = defineProps({ main_box: { type: Object, default: null } });
const sources = computed(() => sourceChoices(props.main_box));
const source = ref(HERE);
const onMain = computed(() => source.value === MAIN && !!props.main_box);
const busy = ref(false);

const { t } = useI18n();
const error = ref('');
const path = ref('');
const items = ref([]);
const labelId = ref('');
watch(labelId, () => load(''));
async function load(p = '') {
    if (onMain.value) return loadMain(p);
    try {
        // Lane labels-projects (W-0604): with a label chosen, the server lists the files under that label.
        // folders-books lane (W-0605): the same request carries the library the list shows.
        const lib = `&library=${encodeURIComponent(library.value)}`;
        const r = await fetch((labelId.value ? `/workspace/media/browse?label_id=${encodeURIComponent(labelId.value)}` : `/workspace/media/browse?path=${encodeURIComponent(p)}`) + lib, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || `Request failed (${r.status})`);
        const out = await r.json();
        path.value = out.path; items.value = out.items; error.value = '';
    } catch (e) { error.value = e.message; }
}
/* Lane main-media: one folder of the main box. One request, no retry. */
async function loadMain(p = '') {
    busy.value = true;
    try {
        const r = await fetch(`/workspace/media/main/browse?path=${encodeURIComponent(p)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const out = await r.json().catch(() => null);
        if (!onMain.value) return;
        if (!r.ok || !out) { error.value = mainFault(t, out); return; }
        path.value = out.path || ''; items.value = out.items || []; error.value = '';
    } catch { if (onMain.value) error.value = mainFault(t, null); } finally { busy.value = false; }
}
/* Lane main-media: the main box gives a short-lived address for one file. The player opens it there. */
async function playMain(it) {
    busy.value = true;
    try {
        const r = await csrfFetch('/workspace/media/main/play', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ path: it.path }) });
        const out = await r.json().catch(() => null);
        const item = r.ok ? mainPlayItem(it, out) : null;
        if (!item) { error.value = mainFault(t, out); return; }
        error.value = '';
        playItem(item, [item]);
    } catch { error.value = mainFault(t, null); } finally { busy.value = false; }
}
function pickSource(id) {
    if (source.value === id) return;
    source.value = id; path.value = ''; items.value = []; error.value = '';
    load('');
}
const tiles = ref(localStorage.getItem('jv_media_view') === 'tiles');
const setTiles = on => { tiles.value = on; localStorage.setItem('jv_media_view', on ? 'tiles' : 'list'); };
const crumbs = computed(() => path.value ? path.value.split('/') : []);
const up = () => load(parentPath(path.value));
const pick = it => { if (it.dir) load(it.path); else if (onMain.value) playMain(it); else playItem(it, items.value); };
useSpoken('list', cmd => {
    const [verb, n] = cmd.split(':');
    if (verb === 'open' && items.value[Number(n) - 1]) pick(items.value[Number(n) - 1]);
});
useSpoken('media', a => {
    if (a === 'resume' && !player.item) {
        const first = items.value.find(i => !i.dir && i.kind !== 'image');
        if (first) pick(first);
    } else sayToPage('player', a);
});
onMounted(() => load());
watch(library, () => load(path.value)); // folders-books lane
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.md_intro') }}</template>
        <!-- Lane main-media: the source choice, shown only on a helper box with an active own-box link. -->
        <div v-if="sources.length" role="group" :aria-label="t('c_personal.mmb_source')" class="flex flex-wrap items-center gap-2">
            <span class="text-gov-fg-muted">{{ t('c_personal.mmb_source') }}</span>
            <Btn v-for="c in sources" :key="c.id" variant="secondary" :pressed="source === c.id" @click="pickSource(c.id)">{{ t(c.key) }}</Btn>
        </div>
        <p v-if="onMain" class="text-gov-fg-muted">{{ t('c_personal.mmb_main_intro', { name: main_box.name }) }}</p>
        <p v-if="onMain && busy" role="status" class="text-gov-fg-muted">{{ t('c_personal.mmb_loading') }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a v-if="!onMain" href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <!-- Lane media-details (W-0727): posters, plots and people from an online catalogue. -->
        <p v-if="!onMain"><a href="/workspace/media/details">{{ t('c_personal.mdt_open') }}</a></p>

        <section class="app-setting-card" aria-labelledby="md-list">
            <h2 id="md-list">/{{ crumbs.join('/') }}</h2>
            <!-- folders-books lane (W-0605) -->
            <GroupingBar v-if="!onMain" kind="media_library" v-model="library" v-model:groupings="libraries" />
            <Btn v-if="path" variant="secondary" @click="up">{{ t('c_personal.md_up') }}</Btn>
            <template v-if="!onMain"><LabelFilter v-model="labelId" /></template>
            <p v-if="!items.length && !error" class="muted">{{ t('c_personal.notes_none') }}</p>
            <Btn variant="secondary" :pressed="tiles" @click="setTiles(!tiles)">{{ t('c_personal.md_tiles') }}</Btn>
            <ul :class="tiles ? 'md-tiles' : 'ws-list'">
                <li v-for="it in items" :key="it.path">
                    <Btn variant="secondary" @click="pick(it)">
                        <img v-if="tiles && !onMain && (it.art || it.kind === 'image')" :src="mediaSrc(it.art ? { path: it.art } : it)" alt="" loading="lazy">
                        <span v-else :class="{ 'md-big': tiles }" aria-hidden="true">{{ it.dir ? '▣' : it.kind === 'audio' ? '♪' : it.kind === 'image' ? '▧' : '▶' }}</span>
                        <span>{{ it.name }}</span>
                        <!-- Lane player-gaps (W-0745): the browser cannot decode this file. It plays from a copy the media worker makes. -->
                        <span v-if="it.play === 'convert'" class="muted">{{ t('c_personal.plg_copy_mark') }}</span>
                    </Btn>
                    <ItemLabels v-if="!it.dir && !onMain" kind="media" :item-key="it.path" @changed="labelId && load('')" />
                    <GroupingMove v-if="!onMain" kind="media_library" :item="it.path" :current="it.library" :groupings="libraries" :label="it.name" @moved="load(path)" />
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>
.md-tiles { list-style: none; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); gap: 0.75rem; }
.md-tiles .btn { width: 100%; min-height: 9rem; flex-direction: column; overflow-wrap: anywhere; }
.md-tiles img { width: 100%; height: 6.5rem; object-fit: cover; border-radius: 0.5rem; }
.md-big { font-size: 2.5rem; }
</style>
