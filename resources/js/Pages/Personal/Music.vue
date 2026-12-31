<script setup>
/**
 * Lane music-library (W-0621, W-0554): the music page.
 *
 * The library is the sound files of the person's media folder, described by the tags read from
 * each file. The person searches their own music and the music their household shares with them,
 * keeps playlists and shares one with a household, names rooms and the speaker in each, and plays
 * a list in a room. A room with no speaker plays on this screen, in the one player of the app.
 *
 * Lane R1 redesign: a lean-back page for a TV as well as a phone. One head; the player and the
 * controls first; then search, playlists, rooms and the library, each a card of rows with a large
 * Play at the row end. The arrow keys of a TV reach every button (lib/tvFocus.js).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import MusicPlayer from '@/Components/Music/MusicPlayer.vue';
import { csrfFetch } from '@/lib/csrf';
import { apart } from '@/lib/bidi.js';

const { t } = useI18n();
const st = ref({ library: { state: 'none', tracks: 0, files_seen: 0, folder: false }, shared_with: [], households: [], playlists: [], rooms: [], speakers: [], can_change: true });
const error = ref(''), notice = ref(''), busy = ref(false);
const q = ref(''), found = ref([]), searched = ref(false);
const open = ref(null), newList = ref('');
const roomForm = ref({ id: null, name: '', speaker_id: '', household_id: '' });
const where = ref('');
const screen = ref({ tracks: [], position: 0, state: 'stopped', volume: null, version: 0 });
const player = ref(null), ready = ref(false);
const canChange = computed(() => st.value.can_change !== false);
const places = computed(() => [{ value: '', label: t('c_personal.mus_this_screen') }, ...st.value.rooms.map(r => ({ value: r.name, label: r.name }))]);

const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };
async function api(path, method = 'GET', body = null) {
    const r = method === 'GET'
        ? await fetch(path, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        : await csrfFetch(path, { method, headers: JSON_HEAD, body: body ? JSON.stringify(body) : null });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function run(fn, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const load = () => run(async () => { st.value = await api('/workspace/music/state'); });
const scan = () => run(async () => { st.value.library = (await api('/workspace/music/scan', 'POST')).library; }, t('c_personal.mus_scan_started'));
const share = (h, on) => run(async () => { st.value.shared_with = (await api('/workspace/music/share', 'PUT', { household_id: h, on })).shared_with; }, t('c_personal.saved'));
const search = () => run(async () => { found.value = q.value.trim() ? (await api(`/workspace/music/search?q=${encodeURIComponent(q.value.trim())}`)).tracks : []; searched.value = true; });

const openList = id => run(async () => { open.value = await api(`/workspace/music/playlists/${id}`); });
const makeList = (tracks = []) => run(async () => {
    open.value = await api('/workspace/music/playlists', 'POST', { name: newList.value, tracks });
    newList.value = '';
    st.value.playlists = (await api('/workspace/music/state')).playlists;
}, t('c_personal.saved'));
const addTo = (id, tracks) => run(async () => { open.value = await api(`/workspace/music/playlists/${id}/tracks`, 'POST', { tracks }); }, t('c_personal.mus_added'));
const removeItem = item => run(async () => { open.value = await api(`/workspace/music/playlists/${open.value.id}/tracks/${item}`, 'DELETE'); });
const shareList = h => run(async () => { open.value = await api(`/workspace/music/playlists/${open.value.id}`, 'PATCH', { household_id: h || null }); }, t('c_personal.saved'));
const dropList = () => run(async () => {
    await api(`/workspace/music/playlists/${open.value.id}`, 'DELETE');
    open.value = null;
    st.value.playlists = (await api('/workspace/music/state')).playlists;
});

const saveRoom = () => run(async () => {
    const f = roomForm.value;
    st.value.rooms = (await api('/workspace/music/rooms', 'POST', { id: f.id, name: f.name, speaker_id: f.speaker_id || null, household_id: f.household_id || null })).rooms;
    roomForm.value = { id: null, name: '', speaker_id: '', household_id: '' };
}, t('c_personal.saved'));
const editRoom = r => { roomForm.value = { id: r.id, name: r.name, speaker_id: r.speaker_id || '', household_id: r.household_id || '' }; document.getElementById('mus-room-form')?.querySelector('input')?.focus(); };
const dropRoom = r => run(async () => { st.value.rooms = (await api(`/workspace/music/rooms/${r.id}`, 'DELETE')).rooms; });

/* Play a list in the chosen place, and control what plays there. */
const play = body => run(async () => { notice.value = (await api('/workspace/music/play', 'POST', { ...body, where: where.value })).message; await readScreen(); });
const control = (action, level = null) => run(async () => {
    notice.value = (await api('/workspace/music/control', 'POST', level === null ? { action, where: where.value } : { action, where: where.value, level })).message;
    await readScreen();
});
const CONTROLS = [
    { action: 'play', icon: 'play', word: 'mus_play' },
    { action: 'pause', icon: 'pause', word: 'mus_pause' },
    { action: 'previous', icon: 'previous', word: 'mus_prev' },
    { action: 'next', icon: 'next', word: 'mus_next' },
    { action: 'volume_down', icon: 'volume-down', word: 'mus_quieter' },
    { action: 'volume_up', icon: 'volume-up', word: 'mus_louder' },
];

/* The queue of this screen. Read again every few seconds, so a spoken command reaches the player. */
let timer = null;
async function readScreen() {
    try {
        const j = await api('/workspace/music/queue?room=screen');
        if (j.version !== screen.value.version) screen.value = j;
    } catch { /* keep what plays */ }
}
async function report({ position, state, volume = null }) {
    try { await csrfFetch('/workspace/music/queue/report', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ position, state, ...(volume === null ? {} : { volume }) }) }); } catch { /* the next read puts it right */ }
}
const fmt = s => (s ? `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}` : '');
const scanWord = s => t(`c_personal.mus_scan_${s}`);
const scanChip = s => (s === 'done' ? { tone: 'ok', icon: 'check' } : s === 'failed' ? { tone: 'warn', icon: 'alert-triangle' } : { tone: 'info', icon: 'clock' });

/* The spoken examples use the person's own rooms and playlists; no room name is made up. */
const firstRoom = computed(() => apart(st.value.rooms[0]?.name || ''));
const firstList = computed(() => apart(st.value.playlists[0]?.name || ''));
const voiceLines = computed(() => {
    const room = firstRoom.value, list = firstList.value;
    return [
        t('c_me_routines.mus_say_find'),
        list && room ? t('c_me_routines.mus_say_list_room', { list, room }) : list ? t('c_me_routines.mus_say_list', { list }) : t('c_me_routines.mus_say_list_any'),
        room ? t('c_me_routines.mus_say_here', { room }) : t('c_me_routines.mus_say_here_any'),
        room ? t('c_me_routines.mus_say_pause', { room }) : t('c_me_routines.mus_say_pause_any'),
        room ? t('c_me_routines.mus_say_volume', { room }) : t('c_me_routines.mus_say_volume_any'),
    ];
});

onMounted(async () => {
    await load();
    await readScreen();
    await nextTick();
    ready.value = true;
    timer = setInterval(readScreen, 3000);
    // Sent here by a spoken "play it" for a room with no speaker: the player opens in full screen.
    if (new URLSearchParams(window.location.search).get('play') === 'screen' && screen.value.tracks.length) player.value?.setFull(true);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <MePage page="workspace-music" :title="t('c_personal.mus_title')">
        <template #intro>{{ t('c_personal.mus_intro') }}</template>
        <template #actions>
            <a href="#mus-search" class="btn btn--primary btn--sm"><Icon name="search" size="sm" />{{ t('c_personal.mus_search_title') }}</a>
            <Link href="/settings/sound" class="btn btn--ghost btn--sm"><Icon name="speaker" size="sm" />{{ t('c_personal.mus_sound_settings') }}</Link>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok mus-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!canChange" role="status" class="frame-chip frame-chip--info mus-note"><Icon name="lock" size="sm" />{{ t('c_personal.mus_guest') }}</p>

        <section class="frame-card" aria-labelledby="mus-now">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="music" size="sm" /></span><h2 id="mus-now">{{ t('c_personal.mus_now_title') }}</h2></div>
            <MusicPlayer ref="player" :tracks="screen.tracks" :position="screen.position" :state="screen.state" :volume="screen.volume" :version="screen.version" :ready="ready" :can-change="canChange" @report="report" />
        </section>

        <section class="frame-card" aria-labelledby="mus-where">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="speaker" size="sm" /></span><h2 id="mus-where">{{ t('c_personal.mus_where_title') }}</h2></div>
            <div class="mus-where">
                <Field :label="t('c_personal.mus_where')">
                    <template #control="{ id }"><select :id="id" v-model="where" class="select">
                            <option v-for="p in places" :key="p.value" :value="p.value">{{ p.label }}</option>
                        </select></template>
                </Field>
            </div>
            <div class="mus-controls" role="group" :aria-label="t('c_personal.mus_player')">
                <Btn v-for="c in CONTROLS" :key="c.action" variant="secondary" :disabled="busy || !canChange" @click="control(c.action)"><Icon :name="c.icon" size="sm" />{{ t(`c_personal.${c.word}`) }}</Btn>
            </div>
        </section>

        <section id="mus-search" class="frame-card" aria-labelledby="mus-search-h">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="search" size="sm" /></span><h2 id="mus-search-h">{{ t('c_personal.mus_search_title') }}</h2></div>
            <form class="mus-form" role="search" @submit.prevent="search">
                <Field :label="t('c_personal.mus_search')">
                    <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="120"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy"><Icon name="search" size="sm" />{{ t('c_personal.mus_search_go') }}</Btn>
            </form>
            <EmptyState v-if="searched && !found.length" icon="music" :title="t('c_me_routines.mus_found_none_t')" :body="t('c_personal.mus_found_none')">
                <Btn v-if="canChange && st.library.folder" variant="ghost" size="sm" :disabled="busy" @click="scan"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.mus_scan') }}</Btn>
            </EmptyState>
            <template v-if="found.length">
                <div class="mus-form">
                    <Btn variant="primary" :disabled="busy || !canChange" @click="play({ tracks: found.map(x => x.id) })"><Icon name="play" size="sm" />{{ t('c_personal.mus_play_all') }}</Btn>
                    <template v-if="canChange">
                        <Field :label="t('c_personal.mus_new_list')">
                            <template #control="{ id }"><input :id="id" v-model="newList" class="field-input" maxlength="80"></template>
                        </Field>
                        <Btn variant="secondary" :disabled="busy || !newList.trim()" @click="makeList(found.map(x => x.id))"><Icon name="plus" size="sm" />{{ t('c_personal.mus_save_as_list') }}</Btn>
                    </template>
                </div>
                <ul class="frame-list">
                    <li v-for="tr in found" :key="tr.id" class="frame-row mus-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ tr.title }}</span>
                            <span class="frame-row-s">{{ [tr.artist, tr.album, fmt(tr.duration)].filter(Boolean).join(' · ') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="tr.owner" class="frame-chip frame-chip--info"><Icon name="user" size="sm" />{{ t('c_personal.mus_from', { name: tr.owner }) }}</span>
                            <span v-if="tr.audio_streams > 1" class="frame-chip frame-chip--muted"><Icon name="audio" size="sm" />{{ t('c_personal.mus_sound_tracks', { n: tr.audio_streams }) }}</span>
                            <Btn v-if="open && open.mine" variant="secondary" :disabled="busy" :aria-label="t('c_personal.mus_add_to', { name: open.name })" @click="addTo(open.id, [tr.id])"><Icon name="plus" size="sm" />{{ t('c_personal.mus_add') }}</Btn>
                            <Btn variant="primary" :disabled="busy || !canChange" :aria-label="t('c_personal.mus_play_one', { name: tr.title })" @click="play({ tracks: [tr.id] })"><Icon name="play" size="sm" />{{ t('c_personal.mus_play') }}</Btn>
                        </span>
                    </li>
                </ul>
            </template>
        </section>

        <section class="frame-card" aria-labelledby="mus-lists">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="mus-lists">{{ t('c_personal.mus_lists_title') }}</h2></div>
            <EmptyState v-if="!st.playlists.length" icon="list-checks" :title="t('c_personal.mus_lists_none')" :body="t('c_me_routines.mus_lists_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="pl in st.playlists" :key="pl.id" class="frame-row mus-row" :class="{ 'is-open': open?.id === pl.id }">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ pl.name }}</span>
                        <span class="frame-row-s">{{ t('c_me_routines.mus_tracks_n', { n: pl.count }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="!pl.mine" class="frame-chip frame-chip--info"><Icon name="users" size="sm" />{{ t('c_personal.mus_shared_list') }}</span>
                        <Btn :variant="open?.id === pl.id ? 'primary' : 'secondary'" :pressed="open?.id === pl.id" :disabled="busy" :aria-label="t('c_me_routines.mus_open_list', { name: pl.name })" @click="openList(pl.id)"><Icon :name="open?.id === pl.id ? 'check' : 'chevron-down'" size="sm" />{{ open?.id === pl.id ? t('c_me_routines.mus_list_opened') : t('c_me_routines.mus_list_open') }}</Btn>
                        <Btn variant="primary" :disabled="busy || !canChange || !pl.count" :aria-label="t('c_me_routines.mus_play_list_one', { name: pl.name })" @click="play({ playlist_id: pl.id })"><Icon name="play" size="sm" />{{ t('c_personal.mus_play') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="canChange && !found.length" class="mus-form" @submit.prevent="makeList([])">
                <Field :label="t('c_personal.mus_new_list')">
                    <template #control="{ id }"><input :id="id" v-model="newList" class="field-input" maxlength="80"></template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy || !newList.trim()"><Icon name="plus" size="sm" />{{ t('c_personal.mus_make_list') }}</Btn>
            </form>

            <div v-if="open" class="mus-open" role="region" :aria-label="open.name">
                <h3>{{ open.name }}</h3>
                <div class="mus-form">
                    <Btn variant="primary" :disabled="busy || !canChange || !open.tracks.length" @click="play({ playlist_id: open.id })"><Icon name="play" size="sm" />{{ t('c_personal.mus_play_list') }}</Btn>
                    <Field v-if="open.mine && st.households.length" :label="t('c_personal.mus_list_share')">
                        <template #control="{ id }"><select :id="id" class="select" :value="open.household_id || ''" :disabled="busy || !canChange" @change="shareList($event.target.value)">
                                <option value="">{{ t('c_personal.mus_only_me') }}</option>
                                <option v-for="h in st.households" :key="h.id" :value="h.id">{{ h.name }}</option>
                            </select></template>
                    </Field>
                    <Btn v-if="open.mine" variant="danger" :disabled="busy || !canChange" @click="dropList"><Icon name="trash" size="sm" />{{ t('c_personal.mus_list_delete') }}</Btn>
                </div>
                <EmptyState v-if="!open.tracks.length" icon="music" :title="t('c_me_routines.mus_list_empty_t')" :body="t('c_personal.mus_list_empty')">
                    <a href="#mus-search" class="btn btn--ghost btn--sm"><Icon name="search" size="sm" />{{ t('c_personal.mus_search_title') }}</a>
                </EmptyState>
                <ol v-else class="frame-list">
                    <li v-for="tr in open.tracks" :key="tr.item_id" class="frame-row mus-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ tr.title }}</span>
                            <span v-if="tr.artist" class="frame-row-s">{{ tr.artist }}</span>
                        </span>
                        <span class="frame-row-end">
                            <Btn v-if="open.mine" variant="ghost" :disabled="busy || !canChange" :aria-label="t('c_personal.mus_remove_one', { name: tr.title })" @click="removeItem(tr.item_id)"><Icon name="trash" size="sm" />{{ t('c_personal.mus_remove') }}</Btn>
                        </span>
                    </li>
                </ol>
            </div>
        </section>

        <section class="frame-card" aria-labelledby="mus-rooms">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="door" size="sm" /></span><h2 id="mus-rooms">{{ t('c_personal.mus_rooms_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_me_routines.mus_rooms_body') }}</p>
            <EmptyState v-if="!st.rooms.length" icon="door" :title="t('c_me_routines.mus_rooms_none')" :body="canChange ? t('c_me_routines.mus_rooms_none_body') : ''" />
            <ul v-else class="frame-list">
                <li v-for="r in st.rooms" :key="r.id" class="frame-row mus-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.name }}</span>
                        <span class="frame-row-s">{{ r.speaker_name || t('c_personal.mus_no_speaker') }}</span>
                    </span>
                    <span v-if="r.mine && canChange" class="frame-row-end">
                        <Btn variant="secondary" :aria-label="t('c_personal.mus_room_edit', { name: r.name })" @click="editRoom(r)"><Icon name="pencil" size="sm" />{{ t('c_personal.mus_edit') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" :aria-label="t('c_personal.mus_room_delete', { name: r.name })" @click="dropRoom(r)"><Icon name="trash" size="sm" />{{ t('c_personal.mus_remove') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="canChange" id="mus-room-form" class="mus-form" @submit.prevent="saveRoom">
                <Field :label="t('c_personal.mus_room_name')">
                    <template #control="{ id }"><input :id="id" v-model="roomForm.name" class="field-input" maxlength="60" required></template>
                </Field>
                <Field :label="t('c_personal.mus_room_speaker')">
                    <template #control="{ id }"><select :id="id" v-model="roomForm.speaker_id" class="select">
                            <option value="">{{ t('c_personal.mus_no_speaker') }}</option>
                            <option v-for="s in st.speakers" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select></template>
                </Field>
                <Field v-if="st.households.length" :label="t('c_personal.mus_room_household')">
                    <template #control="{ id }"><select :id="id" v-model="roomForm.household_id" class="select">
                            <option value="">{{ t('c_personal.mus_only_me') }}</option>
                            <option v-for="h in st.households" :key="h.id" :value="h.id">{{ h.name }}</option>
                        </select></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || !roomForm.name.trim()"><Icon name="check" size="sm" />{{ roomForm.id ? t('c_personal.mus_room_save') : t('c_personal.mus_room_add') }}</Btn>
            </form>
            <p v-if="!st.speakers.length" class="frame-row-s">{{ t('c_personal.mus_no_speakers') }} <Link href="/settings/sound">{{ t('c_personal.mus_sound_settings') }}</Link></p>
        </section>

        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="mus-lib">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="mus-lib">{{ t('c_personal.mus_lib_title') }}</h2></div>
                <EmptyState v-if="!st.library.folder" icon="folder" :title="t('c_personal.mus_no_folder')" :body="t('c_me_routines.mus_no_folder_body')">
                    <Link href="/connections/services" class="btn btn--ghost btn--sm"><Icon name="plug" size="sm" />{{ t('c_personal.svc_goto') }}</Link>
                </EmptyState>
                <template v-else>
                    <p>{{ t('c_personal.mus_lib_count', { n: st.library.tracks }) }}</p>
                    <p class="frame-chip" :class="`frame-chip--${scanChip(st.library.state).tone}`"><Icon :name="scanChip(st.library.state).icon" size="sm" />{{ scanWord(st.library.state) }}</p>
                    <div v-if="canChange" class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="scan"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.mus_scan') }}</Btn></div>
                </template>
                <fieldset v-if="st.households.length" class="mus-share" :disabled="busy || !canChange">
                    <legend>{{ t('c_personal.mus_share_title') }}</legend>
                    <CheckboxField v-for="h in st.households" :key="h.id" :model-value="st.shared_with.includes(h.id)" @update:model-value="on => share(h.id, on)">{{ t('c_personal.mus_share_with', { name: h.name }) }}</CheckboxField>
                </fieldset>
            </section>

            <section class="frame-card" aria-labelledby="mus-voice">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mic" size="sm" /></span><h2 id="mus-voice">{{ t('c_personal.mus_voice_title') }}</h2></div>
                <ul class="frame-list">
                    <li v-for="(line, n) in voiceLines" :key="n" class="frame-row"><span class="frame-row-main"><span>{{ line }}</span></span></li>
                </ul>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.mus-note { margin: 0; }
.mus-where { max-inline-size: 24rem; }
/* The controls: large targets in a grid, one row on a TV, two columns on a phone. */
.mus-controls { display: grid; gap: var(--space-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 9rem), 1fr)); margin-block-start: var(--space-3); }
.mus-controls .btn { justify-content: center; min-block-size: calc(var(--frame-target, 2.75rem) * 1.2); }
.mus-form { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: flex-end; margin-block: var(--space-3); }
.mus-form .field { flex: 1 1 14rem; margin: 0; }
.mus-row { flex-wrap: wrap; }
.mus-row .frame-row-main { flex: 1 1 14rem; }
.mus-row.is-open { box-shadow: inset 4px 0 0 var(--gov-focus); padding-inline-start: var(--space-3); }
.mus-open { margin-block-start: var(--space-4); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); }
.mus-open h3 { margin: 0; font-size: var(--text-lg); }
.mus-share { border: 0; padding: 0; margin: var(--space-3) 0 0; display: grid; gap: var(--space-2); }
.mus-share legend { font-weight: 600; padding: 0; margin-block-end: var(--space-2); }
:global([data-screen="tv"] .mus-row) { min-block-size: calc(var(--frame-target, 2.75rem) * 1.4); }
@media (max-width: 40rem) { .mus-controls { grid-template-columns: 1fr 1fr; } }
</style>
