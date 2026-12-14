<script setup>
/**
 * Lane music-library (W-0621, W-0554): the music page.
 *
 * The library is the sound files of the person's media folder, described by the tags read from
 * each file. The person searches their own music and the music their household shares with them,
 * keeps playlists and shares one with a household, names rooms and the speaker in each, and plays
 * a list in a room. A room with no speaker plays on this screen. The player of this screen has a
 * full-screen view and a choice of sound track when a file holds several.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import MusicPlayer from '@/Components/Music/MusicPlayer.vue';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const st = ref({ library: { state: 'none', tracks: 0, files_seen: 0, folder: false }, shared_with: [], households: [], playlists: [], rooms: [], speakers: [], can_change: true });
const error = ref(''), notice = ref(''), busy = ref(false);
const q = ref(''), found = ref([]), searched = ref(false);
const open = ref(null), newList = ref('');
const roomForm = ref({ id: null, name: '', speaker_id: '', household_id: '' });
const where = ref('');
const screen = ref({ tracks: [], position: 0, state: 'stopped', volume: null, version: 0 });
const player = ref(null);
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
const editRoom = r => { roomForm.value = { id: r.id, name: r.name, speaker_id: r.speaker_id || '', household_id: r.household_id || '' }; };
const dropRoom = r => run(async () => { st.value.rooms = (await api(`/workspace/music/rooms/${r.id}`, 'DELETE')).rooms; });

/* Play a list in the chosen place, and control what plays there. */
const play = body => run(async () => { notice.value = (await api('/workspace/music/play', 'POST', { ...body, where: where.value })).message; await readScreen(); });
const control = (action, level = null) => run(async () => {
    notice.value = (await api('/workspace/music/control', 'POST', level === null ? { action, where: where.value } : { action, where: where.value, level })).message;
    await readScreen();
});

/* The queue of this screen. Read again every few seconds, so a spoken command reaches the player. */
let timer = null;
async function readScreen() {
    try {
        const j = await api('/workspace/music/queue?room=screen');
        if (j.version !== screen.value.version) screen.value = j;
    } catch { /* keep what plays */ }
}
async function report({ position, state }) {
    try { await csrfFetch('/workspace/music/queue/report', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ position, state }) }); } catch { /* the next read puts it right */ }
}
const fmt = s => (s ? `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}` : '');
const scanWord = s => t(`c_personal.mus_scan_${s}`);

onMounted(async () => {
    await load();
    await readScreen();
    timer = setInterval(readScreen, 3000);
    // Sent here by a spoken "play it" for a room with no speaker: the player opens in full screen.
    if (new URLSearchParams(window.location.search).get('play') === 'screen' && screen.value.tracks.length) player.value?.setFull(true);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <PageScaffold :title="t('c_personal.mus_title')">
        <template #intro>{{ t('c_personal.mus_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!canChange" role="status" class="settings-notice">{{ t('c_personal.mus_guest') }}</p>

        <section class="app-setting-card" aria-labelledby="mus-now">
            <h2 id="mus-now">{{ t('c_personal.mus_now_title') }}</h2>
            <MusicPlayer ref="player" :tracks="screen.tracks" :position="screen.position" :state="screen.state" :volume="screen.volume" :version="screen.version" :can-change="canChange" @report="report" />
        </section>

        <section class="app-setting-card" aria-labelledby="mus-where">
            <h2 id="mus-where">{{ t('c_personal.mus_where_title') }}</h2>
            <Field :label="t('c_personal.mus_where')">
                <template #control="{ id }"><select :id="id" v-model="where" class="select">
                        <option v-for="p in places" :key="p.value" :value="p.value">{{ p.label }}</option>
                    </select></template>
            </Field>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('play')">{{ t('c_personal.mus_play') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('pause')">{{ t('c_personal.mus_pause') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('previous')">{{ t('c_personal.mus_prev') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('next')">{{ t('c_personal.mus_next') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('volume_down')">{{ t('c_personal.mus_quieter') }}</Btn>
                <Btn variant="secondary" :disabled="busy || !canChange" @click="control('volume_up')">{{ t('c_personal.mus_louder') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="mus-search">
            <h2 id="mus-search">{{ t('c_personal.mus_search_title') }}</h2>
            <form class="cluster" role="search" @submit.prevent="search">
                <Field :label="t('c_personal.mus_search')">
                    <template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="120"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mus_search_go') }}</Btn>
            </form>
            <p v-if="searched && !found.length" class="muted">{{ t('c_personal.mus_found_none') }}</p>
            <template v-if="found.length">
                <div class="cluster">
                    <Btn variant="secondary" :disabled="busy || !canChange" @click="play({ tracks: found.map(x => x.id) })">{{ t('c_personal.mus_play_all') }}</Btn>
                    <Field v-if="canChange" :label="t('c_personal.mus_new_list')">
                        <template #control="{ id }"><input :id="id" v-model="newList" class="field-input" maxlength="80"></template>
                    </Field>
                    <Btn v-if="canChange" variant="secondary" :disabled="busy || !newList.trim()" @click="makeList(found.map(x => x.id))">{{ t('c_personal.mus_save_as_list') }}</Btn>
                </div>
                <ul class="ws-list">
                    <li v-for="tr in found" :key="tr.id" class="mus-row">
                        <span><strong>{{ tr.title }}</strong><span v-if="tr.artist"> · {{ tr.artist }}</span><span v-if="tr.album" class="muted"> · {{ tr.album }}</span>
                            <span v-if="tr.duration" class="muted"> · {{ fmt(tr.duration) }}</span>
                            <span v-if="tr.owner" class="settings-pill">{{ t('c_personal.mus_from', { name: tr.owner }) }}</span>
                            <span v-if="tr.audio_streams > 1" class="settings-pill">{{ t('c_personal.mus_sound_tracks', { n: tr.audio_streams }) }}</span></span>
                        <span class="cluster">
                            <Btn variant="secondary" size="sm" :disabled="busy || !canChange" :aria-label="t('c_personal.mus_play_one', { name: tr.title })" @click="play({ tracks: [tr.id] })">{{ t('c_personal.mus_play') }}</Btn>
                            <Btn v-if="open && open.mine" variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_personal.mus_add_to', { name: open.name })" @click="addTo(open.id, [tr.id])">{{ t('c_personal.mus_add') }}</Btn>
                        </span>
                    </li>
                </ul>
            </template>
        </section>

        <section class="app-setting-card" aria-labelledby="mus-lists">
            <h2 id="mus-lists">{{ t('c_personal.mus_lists_title') }}</h2>
            <p v-if="!st.playlists.length" class="muted">{{ t('c_personal.mus_lists_none') }}</p>
            <ul class="ws-list">
                <li v-for="pl in st.playlists" :key="pl.id">
                    <Btn variant="secondary" :pressed="open?.id === pl.id" @click="openList(pl.id)">{{ pl.name }} ({{ pl.count }})</Btn>
                    <span v-if="!pl.mine" class="settings-pill">{{ t('c_personal.mus_shared_list') }}</span>
                </li>
            </ul>
            <form v-if="canChange && !found.length" class="cluster" @submit.prevent="makeList([])">
                <Field :label="t('c_personal.mus_new_list')">
                    <template #control="{ id }"><input :id="id" v-model="newList" class="field-input" maxlength="80"></template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy || !newList.trim()">{{ t('c_personal.mus_make_list') }}</Btn>
            </form>
            <div v-if="open" class="mus-open">
                <h3>{{ open.name }}</h3>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy || !canChange || !open.tracks.length" @click="play({ playlist_id: open.id })">{{ t('c_personal.mus_play_list') }}</Btn>
                    <Field v-if="open.mine && st.households.length" :label="t('c_personal.mus_list_share')">
                        <template #control="{ id }"><select :id="id" class="select" :value="open.household_id || ''" :disabled="busy || !canChange" @change="shareList($event.target.value)">
                                <option value="">{{ t('c_personal.mus_only_me') }}</option>
                                <option v-for="h in st.households" :key="h.id" :value="h.id">{{ h.name }}</option>
                            </select></template>
                    </Field>
                    <Btn v-if="open.mine" variant="danger" :disabled="busy || !canChange" @click="dropList">{{ t('c_personal.mus_list_delete') }}</Btn>
                </div>
                <p v-if="!open.tracks.length" class="muted">{{ t('c_personal.mus_list_empty') }}</p>
                <ol>
                    <li v-for="tr in open.tracks" :key="tr.item_id" class="mus-row">
                        <span>{{ tr.title }}<span v-if="tr.artist" class="muted"> · {{ tr.artist }}</span></span>
                        <Btn v-if="open.mine" variant="ghost" size="sm" :disabled="busy || !canChange" :aria-label="t('c_personal.mus_remove_one', { name: tr.title })" @click="removeItem(tr.item_id)">{{ t('c_personal.mus_remove') }}</Btn>
                    </li>
                </ol>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="mus-rooms">
            <h2 id="mus-rooms">{{ t('c_personal.mus_rooms_title') }}</h2>
            <p>{{ t('c_personal.mus_rooms_body') }}</p>
            <ul class="ws-list">
                <li v-for="r in st.rooms" :key="r.id" class="mus-row">
                    <span><strong>{{ r.name }}</strong> · {{ r.speaker_name || t('c_personal.mus_no_speaker') }}</span>
                    <span v-if="r.mine && canChange" class="cluster">
                        <Btn variant="secondary" size="sm" :aria-label="t('c_personal.mus_room_edit', { name: r.name })" @click="editRoom(r)">{{ t('c_personal.mus_edit') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_personal.mus_room_delete', { name: r.name })" @click="dropRoom(r)">{{ t('c_personal.mus_remove') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="canChange" class="mus-form" @submit.prevent="saveRoom">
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
                <Btn type="submit" variant="primary" :disabled="busy || !roomForm.name.trim()">{{ roomForm.id ? t('c_personal.mus_room_save') : t('c_personal.mus_room_add') }}</Btn>
            </form>
            <p v-if="!st.speakers.length" class="muted">{{ t('c_personal.mus_no_speakers') }} <Link href="/settings/sound">{{ t('c_personal.mus_sound_settings') }}</Link></p>
        </section>

        <section class="app-setting-card" aria-labelledby="mus-lib">
            <h2 id="mus-lib">{{ t('c_personal.mus_lib_title') }}</h2>
            <p v-if="!st.library.folder">{{ t('c_personal.mus_no_folder') }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
            <p v-else>{{ t('c_personal.mus_lib_count', { n: st.library.tracks }) }} {{ scanWord(st.library.state) }}</p>
            <Btn v-if="canChange" variant="secondary" :disabled="busy || !st.library.folder" @click="scan">{{ t('c_personal.mus_scan') }}</Btn>
            <fieldset v-if="st.households.length" :disabled="busy || !canChange">
                <legend>{{ t('c_personal.mus_share_title') }}</legend>
                <CheckboxField v-for="h in st.households" :key="h.id" :model-value="st.shared_with.includes(h.id)" @update:model-value="on => share(h.id, on)">{{ t('c_personal.mus_share_with', { name: h.name }) }}</CheckboxField>
            </fieldset>
        </section>

        <section class="app-setting-card" aria-labelledby="mus-voice">
            <h2 id="mus-voice">{{ t('c_personal.mus_voice_title') }}</h2>
            <ul>
                <li v-for="n in 5" :key="n">{{ t(`c_personal.mus_voice_${n}`) }}</li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>
.mus-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; padding-block: 0.35rem; }
.mus-form { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: flex-end; margin-top: 0.75rem; }
.mus-open { margin-top: 1rem; }
</style>
