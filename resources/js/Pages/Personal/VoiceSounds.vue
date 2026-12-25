<script setup>
/**
 * Personal/VoiceSounds — lane voice-sounds (W-0731, W-0743).
 *
 * Short sounds confirm a spoken request in place of a sentence. A person turns sentences back on, or
 * turns the sounds off, for themselves. The head or an adult of a household does the same for a room.
 * The page plays each sound, and says which wake words work on each room box.
 * Lane voice-quality: the page also sets the speed, the speech volume and the voice of the assistant,
 * for the person and for each room, and "Hear it" says one sentence with the chosen voice and speed.
 * Lane R2: the page sits in the one frame (Household space). Dates follow the reader's locale.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import '../../../css/cga/household.css';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { playSound } from '@/lib/voiceSounds.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({ mine: Object, rooms: Array, boxes: Array, sounds: Array, speech: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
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
/* W-0743: the word of a room box is a setting of the box. A person chooses one of the words the box holds;
   the box takes it at its next report and the row then shows it. */
const wordOf = (b) => b.asked ?? b.model ?? '';
const saveWord = (b, word) => call('PUT', `/settings/voice-sounds/boxes/${b.id}/wake-word`, { word });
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
const when = (s) => { const d = new Date(Number(s) * 1000); return Number.isNaN(d.getTime()) ? '' : localeFmt.dateTime(d); };
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.vsn_title')" :intro="t('c_personal.vsn_intro')" />
        <HhStatus :notice="notice" :error="error" />

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.vsn_mine')">
                <CheckboxField v-model="state.mine.sounds">{{ t('c_personal.vsn_sounds_on') }}</CheckboxField>
                <CheckboxField v-model="state.mine.speak_confirmations">{{ t('c_personal.vsn_speak_on') }}</CheckboxField>
                <p class="hh-note">{{ t('c_personal.vsn_speak_note') }}</p>
                <div class="hh-actions">
                    <Btn variant="primary" :disabled="busy" @click="saveMine">{{ t('c_personal.vsn_save') }}</Btn>
                </div>
            </FrameCard>

            <FrameCard :title="t('c_personal.vsn_speech')">
                <p class="hh-note">{{ t('c_personal.vsn_speech_intro') }}</p>
                <div class="hh-form">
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
                    <Field id="vsn-voice" class="hh-wide" :label="t('c_personal.vsn_voice')" :hint="t('c_personal.vsn_voice_note')"><template #control="{ id, describedBy }">
                        <select :id="id" v-model="state.speech.mine.voice" class="select" :aria-describedby="describedBy">
                            <option :value="null">{{ boxVoice() }}</option>
                            <option v-for="v in state.speech.voices" :key="v.name" :value="v.name">{{ voiceLabel(v) }}</option>
                        </select>
                    </template></Field>
                </div>
                <div class="hh-actions">
                    <Btn variant="secondary" :disabled="hearing" :aria-label="t('c_personal.vsn_hear_label')" @click="hear"><Icon name="play" />{{ t('c_personal.vsn_hear_it') }}</Btn>
                    <Btn variant="primary" :disabled="busy" @click="saveSpeech">{{ t('c_personal.vsn_save_speech') }}</Btn>
                </div>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.vsn_rooms')">
            <p class="hh-note">{{ t('c_personal.vsn_rooms_note') }}</p>
            <EmptyState v-if="!state.rooms.length" icon="home" :title="t('c_personal.vsn_rooms_none')">
                <a class="btn btn--secondary" href="/household#rooms">{{ t('c_hhpages.rm_add_title') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="r in state.rooms" :key="r.id" class="frame-row">
                    <span class="hh-lead" aria-hidden="true"><Icon name="house" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.name }}</span>
                        <span v-if="r.household" class="frame-row-s">{{ r.household }}</span>
                    </span>
                    <span v-if="!r.may_edit" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.vsn_room_read_only') }}</span>
                    <div class="hh-full hh-form">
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
                        <Btn v-if="r.may_edit" variant="secondary" :disabled="busy" @click="saveRoom(r)">{{ t('c_personal.vsn_save_room') }}</Btn>
                    </div>
                </li>
            </ul>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.vsn_hear')">
                <ul class="frame-list">
                    <li v-for="s in state.sounds" :key="s" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.vsn_sound_' + s) }}</span></span>
                        <span class="frame-row-end">
                            <Btn variant="secondary" :aria-label="t('c_personal.vsn_play', { name: t('c_personal.vsn_sound_' + s) })" @click="playSound(s)"><Icon name="play" />{{ t('c_personal.vsn_play_short') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.vsn_wake')">
                <p class="hh-note">{{ t('c_personal.vsn_wake_note') }}</p>
                <p><Btn variant="secondary" :disabled="busy" @click="refresh"><Icon name="refresh-cw" />{{ t('c_personal.vsn_refresh') }}</Btn></p>
                <EmptyState v-if="!state.boxes.length" icon="box" :title="t('c_personal.vsn_wake_none')" />
                <ul v-else class="frame-list">
                    <li v-for="(b, i) in state.boxes" :key="i" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon :name="b.active.length ? 'mic' : 'mic-off'" /></span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ b.box || t('c_personal.vsn_box_unnamed') }}</span>
                            <span class="frame-row-s">{{ t('c_personal.vsn_reported', { when: when(b.at) }) }}</span>
                            <span v-if="b.active.length" class="frame-row-s">{{ t('c_personal.vsn_wake_active', { words: listText(b.active) }) }}</span>
                            <span v-for="m in b.missing" :key="m.name" class="frame-row-s">{{ m.text }}</span>
                            <Field v-if="b.model !== null && b.model !== undefined" class="frame-row-s vsn-word" :label="t('c_personal.vsn_word_label')">
                                <template #control="{ id }"><select :id="id" class="field-input" :value="wordOf(b)" :disabled="busy" @change="saveWord(b, $event.target.value)">
                                    <option value="">{{ t('c_personal.vsn_word_none') }}</option>
                                    <option v-if="b.model && !b.available.some(a => a.name === b.model)" :value="b.model" disabled>{{ t('c_personal.vsn_word_absent', { name: b.model }) }}</option>
                                    <option v-for="a in b.available" :key="a.name" :value="a.name">{{ a.word }}</option>
                                </select></template>
                            </Field>
                            <span v-if="b.asked !== null && b.asked !== undefined" class="frame-row-s" role="status">{{ t('c_personal.vsn_word_waits') }}</span>
                        </span>
                        <span v-if="!b.active.length" role="alert" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.vsn_wake_no_word') }}</span>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.vsn-word { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2, .5rem); }
.vsn-word select { min-block-size: var(--target-min, 2.75rem); max-inline-size: 100%; }
</style>
