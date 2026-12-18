<script setup>
/**
 * Personal/VoiceSounds — lane voice-sounds (W-0731, W-0743).
 *
 * Short sounds confirm a spoken request in place of a sentence. A person turns sentences back on, or
 * turns the sounds off, for themselves. The head or an adult of a household does the same for a room.
 * The page plays each sound, and says which wake words work on each room box.
 * Lane voice-quality: the page also sets the speed, the speech volume and the voice of the assistant,
 * for the person and for each room, and "Hear it" says one sentence with the chosen voice and speed.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { playSound } from '@/lib/voiceSounds.js';

const props = defineProps({ mine: Object, rooms: Array, boxes: Array, sounds: Array, speech: Object });
const { t } = useI18n();
// Lane voice-quality: how the assistant's speech sounds (speed, speech volume, voice).
const speechOf = (s) => ({ speeds: [], voices: [], volume: { min: 50, max: 150, default: 100 }, box_voice: '', rooms_ready: false, ...(s || {}), mine: { speed: null, volume: null, voice: null, ...((s || {}).mine || {}) } });
const state = ref({ mine: { ...props.mine }, rooms: (props.rooms || []).map(r => ({ ...r })), boxes: props.boxes || [], sounds: props.sounds || [], speech: speechOf(props.speech) });
const busy = ref(false), error = ref(''), notice = ref('');
const hearing = ref(false);

async function call(method, path, body) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = { ...j, mine: { ...j.mine }, rooms: (j.rooms || []).map(x => ({ ...x })), speech: speechOf(j.speech) };
        if (method !== 'GET') notice.value = t('c_personal.vsn_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const saveMine = () => call('PUT', '/settings/voice-sounds', { sounds: !!state.value.mine.sounds, speak_confirmations: !!state.value.mine.speak_confirmations });
const saveRoom = (r) => call('PUT', `/settings/voice-sounds/rooms/${r.id}`, { sounds: !!r.sounds, speak_confirmations: !!r.speak_confirmations,
    ...(state.value.speech.rooms_ready ? { speed: r.speed ?? null, volume: r.volume ?? null } : {}) });
const saveSpeech = () => { const m = state.value.speech.mine; return call('PUT', '/settings/voice-sounds/speech', { speed: m.speed ?? null, volume: m.volume ?? null, voice: m.voice ?? null }); };
const volumeSteps = () => { const v = state.value.speech.volume, out = []; for (let n = v.min; n <= v.max; n += 10) out.push(n); return out; };
const voiceLabel = (v) => t('c_personal.vsn_voice_option', { about: t('c_personal.vsn_voice_' + v.about), quality: t('c_personal.vsn_quality_' + v.quality), mb: v.mb });
const boxVoice = () => state.value.speech.box_voice ? t('c_personal.vsn_voice_box', { name: state.value.speech.box_voice }) : t('c_personal.vsn_voice_box_plain');
/** Plays one sentence in the chosen voice. The speed is played as a tempo that keeps the pitch. */
async function hear() {
    const m = state.value.speech.mine;
    hearing.value = true; error.value = ''; notice.value = t('c_personal.vsn_hear_busy');
    try {
        const r = await csrfFetch('/settings/voice-sounds/hear', { method: 'POST', headers: { Accept: 'audio/wav', 'Content-Type': 'application/json' }, body: JSON.stringify({ voice: m.voice ?? null }) });
        if (!r.ok) throw new Error(t('c_personal.vsn_hear_failed'));
        const url = URL.createObjectURL(await r.blob());
        const a = new Audio(url);
        const sp = state.value.speech.speeds.find(x => x.key === (m.speed || 'normal'));
        a.preservesPitch = true;
        a.playbackRate = sp ? sp.tempo : 1;
        a.volume = Math.min(1, (m.volume || 100) / 100);
        a.addEventListener('ended', () => URL.revokeObjectURL(url));
        notice.value = '';
        await a.play();
    } catch (e) { notice.value = ''; error.value = e.message || t('c_personal.vsn_hear_failed'); } finally { hearing.value = false; }
}
const refresh = () => call('GET', '/settings/voice-sounds/data');
const when = (s) => { try { return new Date(s * 1000).toLocaleString(); } catch { return ''; } };
</script>

<template>
    <SettingsShell current="voice-sounds" :title="t('c_personal.vsn_title')">
        <template #intro>{{ t('c_personal.vsn_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="vsn-mine">
            <h3 id="vsn-mine">{{ t('c_personal.vsn_mine') }}</h3>
            <CheckboxField v-model="state.mine.sounds">{{ t('c_personal.vsn_sounds_on') }}</CheckboxField>
            <CheckboxField v-model="state.mine.speak_confirmations">{{ t('c_personal.vsn_speak_on') }}</CheckboxField>
            <p class="muted">{{ t('c_personal.vsn_speak_note') }}</p>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy" @click="saveMine">{{ t('c_personal.vsn_save') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-speech">
            <h3 id="vsn-speech">{{ t('c_personal.vsn_speech') }}</h3>
            <p class="muted">{{ t('c_personal.vsn_speech_intro') }}</p>
            <Field id="vsn-speed" :label="t('c_personal.vsn_speed')"><template #control="{ id }">
                <select :id="id" v-model="state.speech.mine.speed" class="select">
                    <option :value="null">{{ t('c_personal.vsn_speed_follow') }}</option>
                    <option v-for="sp in state.speech.speeds" :key="sp.key" :value="sp.key">{{ t('c_personal.vsn_speed_' + sp.key) }}</option>
                </select>
            </template></Field>
            <Field id="vsn-volume" :label="t('c_personal.vsn_volume')" :hint="t('c_personal.vsn_volume_note')"><template #control="{ id, describedBy }">
                <select :id="id" v-model="state.speech.mine.volume" class="select" :aria-describedby="describedBy">
                    <option :value="null">{{ t('c_personal.vsn_volume_follow') }}</option>
                    <option v-for="n in volumeSteps()" :key="n" :value="n">{{ t('c_personal.vsn_volume_pct', { n }) }}</option>
                </select>
            </template></Field>
            <Field id="vsn-voice" :label="t('c_personal.vsn_voice')" :hint="t('c_personal.vsn_voice_note')"><template #control="{ id, describedBy }">
                <select :id="id" v-model="state.speech.mine.voice" class="select" :aria-describedby="describedBy">
                    <option :value="null">{{ boxVoice() }}</option>
                    <option v-for="v in state.speech.voices" :key="v.name" :value="v.name">{{ voiceLabel(v) }}</option>
                </select>
            </template></Field>
            <div class="cluster">
                <Btn variant="ghost" :disabled="hearing" :aria-label="t('c_personal.vsn_hear_label')" @click="hear">{{ t('c_personal.vsn_hear_it') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="saveSpeech">{{ t('c_personal.vsn_save_speech') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-rooms">
            <h3 id="vsn-rooms">{{ t('c_personal.vsn_rooms') }}</h3>
            <p class="muted">{{ t('c_personal.vsn_rooms_note') }}</p>
            <p v-if="!state.rooms.length">{{ t('c_personal.vsn_rooms_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="r in state.rooms" :key="r.id">
                    <strong>{{ r.name }}</strong> <span v-if="r.household" class="muted">{{ r.household }}</span>
                    <CheckboxField v-model="r.sounds" :disabled="!r.may_edit || busy">{{ t('c_personal.vsn_sounds_on') }}</CheckboxField>
                    <CheckboxField v-model="r.speak_confirmations" :disabled="!r.may_edit || busy">{{ t('c_personal.vsn_speak_on') }}</CheckboxField>
                    <template v-if="state.speech.rooms_ready">
                        <Field :id="'vsn-room-speed-' + r.id" :label="t('c_personal.vsn_room_speed')"><template #control="{ id }">
                            <select :id="id" v-model="r.speed" class="select" :disabled="!r.may_edit || busy">
                                <option :value="null">{{ t('c_personal.vsn_room_follow') }}</option>
                                <option v-for="sp in state.speech.speeds" :key="sp.key" :value="sp.key">{{ t('c_personal.vsn_speed_' + sp.key) }}</option>
                            </select>
                        </template></Field>
                        <Field :id="'vsn-room-volume-' + r.id" :label="t('c_personal.vsn_room_volume')"><template #control="{ id }">
                            <select :id="id" v-model="r.volume" class="select" :disabled="!r.may_edit || busy">
                                <option :value="null">{{ t('c_personal.vsn_room_follow') }}</option>
                                <option v-for="n in volumeSteps()" :key="n" :value="n">{{ t('c_personal.vsn_volume_pct', { n }) }}</option>
                            </select>
                        </template></Field>
                    </template>
                    <Btn v-if="r.may_edit" size="sm" :disabled="busy" @click="saveRoom(r)">{{ t('c_personal.vsn_save_room') }}</Btn>
                    <p v-else class="muted">{{ t('c_personal.vsn_room_read_only') }}</p>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-hear">
            <h3 id="vsn-hear">{{ t('c_personal.vsn_hear') }}</h3>
            <ul class="settings-list">
                <li v-for="s in state.sounds" :key="s">
                    <Btn size="sm" variant="ghost" :aria-label="t('c_personal.vsn_play', { name: t('c_personal.vsn_sound_' + s) })" @click="playSound(s)">{{ t('c_personal.vsn_play_short') }}</Btn>
                    {{ t('c_personal.vsn_sound_' + s) }}
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="vsn-wake">
            <h3 id="vsn-wake">{{ t('c_personal.vsn_wake') }}</h3>
            <p class="muted">{{ t('c_personal.vsn_wake_note') }}</p>
            <p v-if="!state.boxes.length">{{ t('c_personal.vsn_wake_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="(b, i) in state.boxes" :key="i">
                    <strong>{{ b.box || t('c_personal.vsn_box_unnamed') }}</strong>
                    <span class="muted"> {{ t('c_personal.vsn_reported', { when: when(b.at) }) }}</span>
                    <p v-if="b.active.length">{{ t('c_personal.vsn_wake_active', { words: b.active.join(', ') }) }}</p>
                    <p v-else role="alert">{{ t('c_personal.vsn_wake_no_word') }}</p>
                    <p v-for="m in b.missing" :key="m.name" class="muted">{{ m.text }}</p>
                </li>
            </ul>
            <div class="cluster">
                <Btn variant="ghost" :disabled="busy" @click="refresh">{{ t('c_personal.vsn_refresh') }}</Btn>
            </div>
        </section>
    </SettingsShell>
</template>
