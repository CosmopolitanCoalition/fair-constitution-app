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
const library = ref('all'), libraries = ref([]);

const { t } = useI18n();
const error = ref('');
const path = ref('');
const items = ref([]);
const labelId = ref('');
watch(labelId, () => load(''));
async function load(p = '') {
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
const tiles = ref(localStorage.getItem('jv_media_view') === 'tiles');
const setTiles = on => { tiles.value = on; localStorage.setItem('jv_media_view', on ? 'tiles' : 'list'); };
const crumbs = computed(() => path.value ? path.value.split('/') : []);
const up = () => load(path.value.split('/').slice(0, -1).join('/'));
const pick = it => { if (it.dir) load(it.path); else playItem(it, items.value); };
useSpoken('list', cmd => {
    const [verb, n] = cmd.split(':');
    if (verb === 'open' && items.value[Number(n) - 1]) pick(items.value[Number(n) - 1]);
});
useSpoken('media', a => {
    if (a === 'resume' && !player.item) {
        const first = items.value.find(i => !i.dir && i.kind !== 'image');
        if (first) playItem(first, items.value);
    } else sayToPage('player', a);
});
onMounted(() => load());
watch(library, () => load(path.value)); // folders-books lane
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.md_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <!-- Lane media-details (W-0727): posters, plots and people from an online catalogue. -->
        <p><a href="/workspace/media/details">{{ t('c_personal.mdt_open') }}</a></p>

        <section class="app-setting-card" aria-labelledby="md-list">
            <h2 id="md-list">/{{ crumbs.join('/') }}</h2>
            <!-- folders-books lane (W-0605) -->
            <GroupingBar kind="media_library" v-model="library" v-model:groupings="libraries" />
            <Btn v-if="path" variant="secondary" @click="up">{{ t('c_personal.md_up') }}</Btn>
            <LabelFilter v-model="labelId" />
            <p v-if="!items.length && !error" class="muted">{{ t('c_personal.notes_none') }}</p>
            <Btn variant="secondary" :pressed="tiles" @click="setTiles(!tiles)">{{ t('c_personal.md_tiles') }}</Btn>
            <ul :class="tiles ? 'md-tiles' : 'ws-list'">
                <li v-for="it in items" :key="it.path">
                    <Btn variant="secondary" @click="pick(it)">
                        <img v-if="tiles && (it.art || it.kind === 'image')" :src="mediaSrc(it.art ? { path: it.art } : it)" alt="" loading="lazy">
                        <span v-else :class="{ 'md-big': tiles }" aria-hidden="true">{{ it.dir ? '▣' : it.kind === 'audio' ? '♪' : it.kind === 'image' ? '▧' : '▶' }}</span>
                        <span>{{ it.name }}</span>
                        <!-- Lane player-gaps (W-0745): the browser cannot decode this file. It plays from a copy the media worker makes. -->
                        <span v-if="it.play === 'convert'" class="muted">{{ t('c_personal.plg_copy_mark') }}</span>
                    </Btn>
                    <ItemLabels v-if="!it.dir" kind="media" :item-key="it.path" @changed="labelId && load('')" />
                    <GroupingMove kind="media_library" :item="it.path" :current="it.library" :groupings="libraries" :label="it.name" @moved="load(path)" />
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
