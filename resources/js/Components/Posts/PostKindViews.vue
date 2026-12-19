<script setup>
/**
 * Lane post-kinds (W-0751): the views of the posts page. One post store, several views.
 *
 * All        the home feed as before. The page shows it; this part shows only the switch.
 * Short      one short video at a time, full height. Swipe up or down on a touch screen, use the
 *            arrow keys, Page Up and Page Down, or the remote. Sound is off until the person turns it
 *            on. Only the current video loads, and the next one is loaded ahead.
 * Pictures   a grid. A picture opens its set.
 * Text       posts with no file.
 * Long       long videos, and videos whose length is not known yet.
 * Live       the room broadcasts live now in rooms the person may enter.
 *
 * Each view reads the server with the same sight rules as the home feed.
 */
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { trapFocus } from '@/lib/focusTrap.js'; // lane F29-W3: Tab stays in the open layer
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import PostFiles from '@/Components/Posts/PostFiles.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { POST_VIEWS, fileOf, picturesOf, shortKeyIntent, stepIndex, swipeIntent } from '@/lib/postKinds';

// Lane feed-sources (W-0752): `sources` is the comma list of chosen feed sources. Empty reads every source.
const props = defineProps({ modelValue: { type: String, default: 'all' }, sources: { type: String, default: '' } });
const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const lists = ref({}); // view -> { data, next }
const busy = ref(false), error = ref('');
const index = ref(0); // the short video on screen
const soundOn = ref(false);
const stageOpen = ref(false);
const stage = ref(null);
const shown = ref(null); // the picture set that is open: { post, i }
const setBox = ref(null);
let touchStart = null;

const view = computed(() => props.modelValue);
const items = computed(() => lists.value[view.value]?.data || []);
const nextPage = computed(() => lists.value[view.value]?.next || null);
const current = computed(() => (view.value === 'short' ? items.value[index.value] || null : null));
const coming = computed(() => (view.value === 'short' ? items.value[index.value + 1] || null : null));
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };

async function load(name, more = false) {
    if (name === 'all') return;
    busy.value = true; error.value = '';
    try {
        const after = more && lists.value[name]?.next ? `&after=${encodeURIComponent(lists.value[name].next)}` : '';
        const from = props.sources ? `&source=${encodeURIComponent(props.sources)}` : ''; // Lane feed-sources.
        const url = name === 'live' ? '/posts/live' : `/posts/feed?kind=${encodeURIComponent(name)}&limit=20${after}${from}`;
        const r = await csrfFetch(url, { headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        const old = more ? lists.value[name]?.data || [] : [];
        lists.value[name] = { data: [...old, ...(j.data || [])], next: j.next || null };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

function choose(name) {
    emit('update:modelValue', name);
}

watch(view, async name => {
    stageOpen.value = false; shown.value = null; index.value = 0;
    if (name !== 'all') await load(name);
});
// Lane feed-sources: a new choice of sources reads the open view again and forgets the other views.
watch(() => props.sources, async () => {
    lists.value = {}; stageOpen.value = false; shown.value = null; index.value = 0;
    if (view.value !== 'all') await load(view.value);
});

// The short video view.
async function openStage(at = 0) {
    index.value = stepIndex(at, null, items.value.length);
    stageOpen.value = true;
    await nextTick();
    stage.value?.focus();
}
function closeStage() { stageOpen.value = false; }
function move(intent) {
    if (intent === 'close') { closeStage(); return; }
    if (intent === 'sound') { soundOn.value = !soundOn.value; return; }
    index.value = stepIndex(index.value, intent, items.value.length);
}
// Near the end of what is loaded, the next page is read.
watch(index, i => { if (view.value === 'short' && nextPage.value && !busy.value && i >= items.value.length - 3) load('short', true); });

function onTouchStart(e) { const p = e.changedTouches?.[0]; touchStart = p ? { x: p.clientX, y: p.clientY } : null; }
function onTouchEnd(e) {
    const p = e.changedTouches?.[0];
    const intent = p ? swipeIntent(touchStart, { x: p.clientX, y: p.clientY }) : null;
    touchStart = null;
    if (intent) move(intent);
}

// The picture set.
async function openSet(post) {
    shown.value = { post, i: 0 };
    await nextTick();
    setBox.value?.focus();
}
const setPictures = computed(() => (shown.value ? picturesOf(shown.value.post) : []));
function moveSet(intent) {
    if (!shown.value) return;
    if (intent === 'close') { shown.value = null; return; }
    shown.value.i = stepIndex(shown.value.i, intent, setPictures.value.length);
}

// Keys. This listens on the document, so it is heard before the TV input of the shell, which listens on
// the window. A key it uses is marked as handled, and the TV input then leaves it alone.
function onKey(e) {
    if (stageOpen.value) {
        const intent = shortKeyIntent(e);
        if (intent) { e.preventDefault(); move(intent); }
        return;
    }
    if (shown.value) {
        // In a picture set, left and right also move. The event is copied field by field: its fields are not own properties.
        const key = e.key === 'ArrowRight' ? 'ArrowDown' : e.key === 'ArrowLeft' ? 'ArrowUp' : e.key;
        const intent = shortKeyIntent({ key, keyCode: e.keyCode, target: e.target, defaultPrevented: e.defaultPrevented,
            ctrlKey: e.ctrlKey, altKey: e.altKey, metaKey: e.metaKey, isComposing: e.isComposing });
        if (intent && intent !== 'sound') { e.preventDefault(); moveSet(intent); }
    }
}
let listening = false;
watch(() => stageOpen.value || !!shown.value, on => {
    if (typeof document === 'undefined' || on === listening) return;
    listening = on;
    if (on) document.addEventListener('keydown', onKey); else document.removeEventListener('keydown', onKey);
});
onBeforeUnmount(() => { if (listening && typeof document !== 'undefined') document.removeEventListener('keydown', onKey); });
</script>

<template>
    <section class="frame-card" aria-labelledby="pkd-views">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="pkd-views">{{ t('c_personal.pkd_views') }}</h2></div>
        <div class="cluster" role="group" :aria-label="t('c_personal.pkd_views')">
            <Btn v-for="name in POST_VIEWS" :key="name" :variant="view === name ? 'primary' : 'secondary'" :pressed="view === name" @click="choose(name)">
                {{ t(`c_personal.pkd_view_${name}`) }}
            </Btn>
        </div>
        <p v-if="error" role="alert"><span class="frame-chip frame-chip--danger"><Icon name="alert-triangle" size="sm" />{{ error }}</span></p>
        <p v-if="view !== 'all' && busy && !items.length" role="status" class="muted">{{ t('c_personal.pkd_loading') }}</p>
        <p v-else-if="view !== 'all' && !items.length" class="muted">{{ t(`c_personal.pkd_empty_${view}`) }}</p>

        <!-- Short videos: a start list, then one video at a time on the whole screen. -->
        <template v-if="view === 'short' && items.length">
            <p class="muted">{{ t('c_personal.pkd_short_hint') }}</p>
            <Btn variant="primary" @click="openStage(0)">{{ t('c_personal.pkd_short_start', { n: items.length }) }}</Btn>
            <div v-if="stageOpen && current" ref="stage" class="pkd-stage" tabindex="-1" role="dialog" aria-modal="true"
                :aria-label="t('c_personal.pkd_short_label', { name: current.author, n: index + 1, total: items.length })" @keydown="trapFocus($event, $event.currentTarget)"
                @touchstart.passive="onTouchStart" @touchend.passive="onTouchEnd">
                <video :key="current.id" class="pkd-video" :src="fileOf(current, 'video')?.url" :muted="!soundOn" autoplay loop playsinline preload="auto"
                    :aria-label="t('c_personal.pkd_video_by', { name: current.author })"></video>
                <!-- The next video loads ahead. It is not shown and not heard. -->
                <video v-if="coming" :key="`next-${coming.id}`" class="pkd-preload" :src="fileOf(coming, 'video')?.url" muted preload="auto" tabindex="-1" aria-hidden="true"
                    :aria-label="t('c_personal.pkd_video_by', { name: coming.author })"></video>
                <div tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="pkd-caption">
                    <p><strong>{{ current.author }}</strong> <span>{{ when(current.at) }}</span></p>
                    <p class="pkd-body">{{ current.body }}</p>
                </div>
                <div class="pkd-controls cluster">
                    <Btn variant="secondary" :disabled="index === 0" @click="move('prev')">{{ t('c_personal.pkd_prev') }}</Btn>
                    <Btn variant="secondary" :disabled="index >= items.length - 1" @click="move('next')">{{ t('c_personal.pkd_next') }}</Btn>
                    <Btn variant="secondary" :pressed="soundOn" @click="move('sound')">{{ soundOn ? t('c_personal.pkd_sound_off') : t('c_personal.pkd_sound_on') }}</Btn>
                    <Btn variant="secondary" @click="closeStage">{{ t('c_personal.pkd_close') }}</Btn>
                </div>
            </div>
        </template>

        <!-- Pictures: a grid. A picture opens its set. -->
        <template v-if="view === 'pictures' && items.length">
            <ul class="pkd-grid">
                <li v-for="p in items" :key="p.id">
                    <button type="button" class="pkd-tile" :aria-label="t('c_personal.pkd_open_set', { name: p.author, n: picturesOf(p).length })" @click="openSet(p)">
                        <img v-if="picturesOf(p)[0]" :src="picturesOf(p)[0].url" :alt="t('c_personal.pkd_picture_by', { name: p.author })" loading="lazy">
                        <span v-if="picturesOf(p).length > 1" class="pkd-count">{{ picturesOf(p).length }}</span>
                    </button>
                </li>
            </ul>
            <div v-if="shown && setPictures.length" ref="setBox" class="pkd-stage" tabindex="-1" role="dialog" aria-modal="true"
                :aria-label="t('c_personal.pkd_set_label', { name: shown.post.author, n: shown.i + 1, total: setPictures.length })" @keydown="trapFocus($event, $event.currentTarget)">
                <img class="pkd-picture" :src="setPictures[shown.i].url" :alt="t('c_personal.pkd_picture_n', { name: shown.post.author, n: shown.i + 1, total: setPictures.length })">
                <div tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="pkd-caption">
                    <p><strong>{{ shown.post.author }}</strong> <span>{{ when(shown.post.at) }}</span></p>
                    <p class="pkd-body">{{ shown.post.body }}</p>
                </div>
                <div class="pkd-controls cluster">
                    <Btn variant="secondary" :disabled="shown.i === 0" @click="moveSet('prev')">{{ t('c_personal.pkd_prev_picture') }}</Btn>
                    <Btn variant="secondary" :disabled="shown.i >= setPictures.length - 1" @click="moveSet('next')">{{ t('c_personal.pkd_next_picture') }}</Btn>
                    <Btn variant="secondary" @click="moveSet('close')">{{ t('c_personal.pkd_close') }}</Btn>
                </div>
            </div>
        </template>

        <!-- Text and long videos: a list. -->
        <template v-if="(view === 'text' || view === 'long') && items.length">
            <ul class="frame-list">
                <li v-for="p in items" :key="p.id" class="frame-row pkd-row">
                    <article class="frame-row-main" :aria-label="t('c_personal.cpo_post_by', { name: p.author })">
                        <span class="frame-row-t">{{ p.author }}</span>
                        <span class="frame-row-s">{{ when(p.at) }}</span>
                        <p class="pkd-body">{{ p.body }}</p>
                        <PostFiles :files="p.files || []" :post-id="p.id" :mine="false" />
                    </article>
                </li>
            </ul>
        </template>

        <!-- Live: rooms live now. -->
        <ul v-if="view === 'live' && items.length" class="frame-list">
            <li v-for="b in items" :key="b.id" class="frame-row">
                <span class="frame-row-main"><span class="frame-row-t">{{ b.title }}</span><span class="frame-row-s">{{ t('c_personal.pkd_live_by', { name: b.by }) }}</span></span>
                <span class="frame-row-end">
                    <a v-if="b.watch_url" :href="b.watch_url" class="btn btn--secondary">{{ t('c_personal.pkd_live_watch', { title: b.title }) }}</a>
                    <span v-else class="frame-row-s">{{ t('c_personal.pkd_live_elsewhere') }}</span>
                </span>
            </li>
        </ul>

        <Btn v-if="view !== 'all' && view !== 'live' && nextPage" variant="secondary" :disabled="busy" @click="load(view, true)">{{ t('c_personal.cpo_more') }}</Btn>
        <Btn v-if="view === 'live'" variant="ghost" :disabled="busy" @click="load('live')">{{ t('c_personal.pkd_live_refresh') }}</Btn>
    </section>
</template>

<style>
/* Lane post-kinds: every class here starts with pkd-, so the rules reach this part only. */
.pkd-body { white-space: pre-wrap; overflow-wrap: anywhere; margin: var(--space-1) 0 0; }
.pkd-row { align-items: flex-start; }
.pkd-stage {
    position: fixed;
    inset: 0;
    z-index: 60;
    background: #000;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    touch-action: pan-x;
}
.pkd-video, .pkd-picture {
    height: 100%;
    max-height: 100dvh;
    width: 100%;
    object-fit: contain;
}
.pkd-preload { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.pkd-caption {
    position: absolute;
    left: 1rem;
    right: 1rem;
    bottom: 5rem;
    text-shadow: 0 1px 3px #000;
    max-height: 30vh;
    overflow: auto;
}
.pkd-controls { position: absolute; left: 1rem; right: 1rem; bottom: 1rem; justify-content: center; }
.pkd-grid {
    list-style: none;
    padding: 0;
    margin: 0;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 0.5rem;
}
.pkd-tile {
    position: relative;
    display: block;
    width: 100%;
    aspect-ratio: 1;
    padding: 0;
    border: 0;
    border-radius: 6px;
    overflow: hidden;
    cursor: pointer;
    background: var(--gov-surface-2);
}
.pkd-tile img { width: 100%; height: 100%; object-fit: cover; }
.pkd-count {
    position: absolute;
    right: 0.4rem;
    top: 0.4rem;
    background: rgba(0, 0, 0, 0.7);
    color: #fff;
    border-radius: 999px;
    padding: 0 0.5rem;
}
/* A television is read from across the room: bigger tiles and controls. */
html[data-device="tv"] .pkd-grid { grid-template-columns: repeat(auto-fill, minmax(min(100%, 16.25rem), 1fr)); gap: 1rem; }
html[data-device="tv"] .pkd-controls { font-size: 1.4rem; }
/* On a phone the controls sit in a row that fits the width. */
@media (max-width: 600px) {
    .pkd-controls { flex-wrap: wrap; gap: 0.25rem; }
    .pkd-caption { bottom: 7rem; }
}
</style>
