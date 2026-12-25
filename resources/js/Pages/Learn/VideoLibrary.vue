<script setup>
/**
 * Learn/VideoLibrary — the app surface for the multi-track video library
 * (design contract: mockups/v3/shared/video-player.html). A short film for
 * every guide, tool, and workflow, narrated and captioned in many languages
 * from ONE silent master — the operator's Coalition player, app-ported.
 *
 * The catalog comes from MediaMeta (config/cga/media.php, generated from lane
 * 11's subjects.json + languages.json). No media ships in the repo: when no
 * media host is configured the player shows the labelled poster placeholder,
 * and lights up with real playback the moment CGA_MEDIA_BASE_URL is set.
 *
 * The registered surface connects playback guidance to the Learn flyout.
 *
 * Lane R1 redesign: a lean-back page for a TV as well as a phone. One head; the player card; the
 * films as large rows with a clear Play at the row end. The arrow keys of a TV reach every row
 * (lib/tvFocus.js). A film's state is a chip with a mark and a word.
 */
import { ref, computed, reactive, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import MultiTrackVideoPlayer from '@/Components/Media/MultiTrackVideoPlayer.vue';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    // One page of the film list. A row holds what the list shows and the track counts.
    videos: { type: Array, default: () => [] },
    // The film the page opens on, with its audio and caption language tables.
    current: { type: Object, default: null },
    // Where this page sits in the whole list: { page, pages, total, per_page }.
    pager: { type: Object, default: () => ({ page: 1, pages: 1, total: 0, per_page: 24 }) },
    baseUrl: { type: String, default: null },
    // LE-3: a catalog id to open on (from ?v=), validated server-side. Null
    // opens the first film.
    preselect: { type: String, default: null },
    // W-0432: the signed-in viewer's saved player prefs + the PUT endpoint.
    // Null for a guest (the player uses localStorage only).
    videoPrefs: { type: Object, default: null },
    prefsEndpoint: { type: String, default: null },
});

const { t } = useI18n();

const page = usePage();
const locale = computed(() => page.props.locale || 'en');

const initialId = props.preselect && props.videos.some((v) => v.id === props.preselect)
    ? props.preselect
    : (props.videos[0]?.id ?? null);
const currentId = ref(initialId);

// The language tables of a film are loaded when the film is chosen, and kept for this visit.
const details = reactive({});
if (props.current?.id) details[props.current.id] = props.current;
const asked = new Set();
async function loadDetails(id) {
    if (!id || details[id] || asked.has(id) || typeof fetch !== 'function') return;
    asked.add(id);
    try {
        const response = await fetch(`/videos/${encodeURIComponent(id)}/details`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error(String(response.status));
        const data = await response.json();
        if (data?.video?.id === id) details[id] = data.video;
    } catch {
        asked.delete(id); // the next choice of this film asks again
    }
}
// The player list: a film with loaded tables replaces its list row.
const playlist = computed(() => props.videos.map((v) => details[v.id] ?? v));
const current = computed(() => playlist.value.find((v) => v.id === currentId.value) ?? null);
// Load the chosen film, and the film after it so the automatic advance starts with sound.
watch(currentId, (id) => {
    void loadDetails(id);
    const at = props.videos.findIndex((v) => v.id === id);
    if (at >= 0 && props.videos[at + 1]) void loadDetails(props.videos[at + 1].id);
}, { immediate: true });

const pageHref = (n) => `/videos?page=${n}`;
const hasPages = computed(() => props.pager.pages > 1);
const hasPrevPage = computed(() => props.pager.page > 1);
const hasNextPage = computed(() => props.pager.page < props.pager.pages);

function fmt(s) {
    if (!s) return '';
    s = Math.round(s);
    const m = Math.floor(s / 60);
    const r = s % 60;
    return `${m}:${r < 10 ? '0' : ''}${r}`;
}

// W-0430: keep the ?v= query on the current film without a full reload, so a
// deep link and the browser back/forward stay in step with the playlist.
function syncUrl(id) {
    if (typeof window === 'undefined' || !id) return;
    const url = new URL(window.location.href);
    url.searchParams.set('v', id);
    window.history.replaceState(window.history.state, '', url);
}

// The player advanced itself (next button or auto-advance on ended).
function onPlayerChange(id) {
    currentId.value = id;
    syncUrl(id);
}

// A library row selected a film — drive the player through the video prop.
function pick(id) {
    currentId.value = id;
    syncUrl(id);
    document.getElementById('featured')?.scrollIntoView({ block: 'nearest' });
}
const titleOf = (v) => t(v.title_key, v.title);
</script>

<template>
    <MePage page="videos" :surface="surface">
        <template #intro>
            {{ t('c_front.video_library.intro', 'Choose a film and the audio and subtitle languages you prefer.') }}
        </template>

        <template #about>
            <p>{{ t('c_front.video_library.about_1', 'Audio and subtitles can use the same language or different languages. Your choices are remembered in this browser.') }}</p>
            <p>{{ t('c_front.video_library.about_2_before', 'To review language coverage, open the') }} <Link href="/system/translations">{{ t('c_front.video_library.translation_workspace', 'translation workspace') }}</Link>{{ t('c_front.video_library.about_2_after', '.') }}</p>
        </template>

        <!-- The sample-library note (operator, 2026-09-16): these films come from the Coalition
             website; the page says so on every visit. -->
        <p class="vl-note"><Icon name="info" size="sm" /><span>{{ t('c_me_routines.vl_sample') }}</span></p>

        <section id="featured" class="frame-card" aria-labelledby="vl-now">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="play" size="sm" /></span>
                <h2 id="vl-now">{{ current ? titleOf(current) : t('c_me_routines.vl_now') }}</h2>
            </div>
            <MultiTrackVideoPlayer
                v-if="current"
                :video="current"
                :playlist="playlist"
                :base-url="current.available ? baseUrl : null"
                :initial-locale="locale"
                :server-prefs="videoPrefs"
                :prefs-endpoint="prefsEndpoint"
                @change="onPlayerChange"
            />
            <EmptyState v-else icon="film" :title="t('c_front.video_library.empty', 'The video catalog is empty.')" :body="t('c_me_routines.vl_empty_body')">
                <Link href="/learn" class="btn btn--ghost btn--sm"><Icon name="graduation-cap" size="sm" />{{ t('c_me_routines.vl_to_learn') }}</Link>
            </EmptyState>
        </section>

        <section v-if="videos.length" class="frame-card" aria-labelledby="lib-h">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span>
                <h2 id="lib-h">{{ t('c_front.video_library.films_h', 'Films') }}</h2>
                <span class="frame-row-s">{{ t('c_me_routines.vl_count', { n: pager.total || videos.length }) }}</span>
            </div>
            <ul class="frame-list vl-list">
                <li v-for="v in videos" :key="v.id" class="frame-row vl-row" :class="{ 'is-now': v.id === currentId }" :aria-current="v.id === currentId ? 'true' : undefined">
                    <span class="frame-mk sp-me vl-mark" aria-hidden="true"><Icon :name="v.id === currentId ? 'play' : 'film'" size="sm" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ titleOf(v) }}</span>
                        <span class="frame-row-s">
                            <template v-if="v.seconds">{{ fmt(v.seconds) }} · </template>{{ t('c_front.video_library.track_meta', { audio: v.audio_count ?? 0, captions: v.captions_count ?? 0, count: v.captions_count ?? 0 }) }}
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="v.id === currentId" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me_routines.vl_playing') }}</span>
                        <!-- W-0449: an honest tag when a media host is configured but this film's master is
                             not on the server yet. Hidden in poster mode (no baseUrl). -->
                        <span v-if="baseUrl && v.available === false" class="frame-chip frame-chip--warn" :title="t('c_front.video_library.unavailable_hint', 'This film is not on this server yet.')"><Icon name="alert-triangle" size="sm" />{{ t('c_me_routines.vl_unavailable') }}</span>
                        <Btn :variant="v.id === currentId ? 'secondary' : 'primary'" :aria-label="t('c_me_routines.vl_play_one', { name: titleOf(v) })" @click="pick(v.id)"><Icon name="play" size="sm" />{{ t('c_me_routines.vl_play') }}</Btn>
                    </span>
                </li>
            </ul>
            <nav v-if="hasPages" class="frame-card-foot vl-pager" :aria-label="t('c_personal.rqp_videos_pages', 'Pages of the film list')">
                <Link v-if="hasPrevPage" class="btn btn--secondary" :href="pageHref(pager.page - 1)"><Icon name="chevron-left" size="sm" />{{ t('c_personal.rqp_videos_prev', 'Previous page') }}</Link>
                <span class="vl-page">{{ t('c_personal.rqp_videos_page', { page: pager.page, pages: pager.pages }, 'Page {page} of {pages}') }}</span>
                <Link v-if="hasNextPage" class="btn btn--secondary" :href="pageHref(pager.page + 1)">{{ t('c_personal.rqp_videos_next', 'Next page') }}<Icon name="chevron-right" size="sm" /></Link>
            </nav>
        </section>
    </MePage>
</template>

<style scoped>
/* A whole sentence, so it is a line of text that wraps, not a chip on one line. */
.vl-note { margin: 0; display: flex; align-items: flex-start; gap: var(--space-2); font-size: var(--text-sm); color: var(--gov-fg-muted); }
.vl-note .icon { flex: none; margin-block-start: .2em; color: var(--status-info-fg); }
.vl-note > span { min-inline-size: 0; overflow-wrap: anywhere; }
/* Lean-back rows: a large target on a TV, the play action at the row end. */
.vl-row { flex-wrap: wrap; min-block-size: calc(var(--frame-target, 2.75rem) * 1.3); }
.vl-row .frame-row-main { flex: 1 1 14rem; }
.vl-row.is-now { box-shadow: inset 4px 0 0 var(--gov-focus); padding-inline-start: var(--space-3); }
.vl-mark { flex: none; }
.vl-pager { align-items: center; justify-content: space-between; }
.vl-page { font-weight: 600; }
:global([data-screen="tv"] .vl-row) { min-block-size: calc(var(--frame-target, 2.75rem) * 1.6); }
</style>
