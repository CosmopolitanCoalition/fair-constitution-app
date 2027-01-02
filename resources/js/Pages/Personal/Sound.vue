<script setup>
import { listText } from '@/lib/listText.js';
/**
 * Sound settings. A person chooses where sound plays: this screen, or one of their speakers
 * and speaker groups. The speakers come from the services the person connected. With none
 * connected, the page says what to connect. The person also sets the language of the sound
 * track and of the captions that the player uses when a video has them.
 *
 * Lane R2: the page sits in the one frame (Household space). Each place sound can go is one row:
 * the choice on the left, the speaker's own controls at the row end, its state in a word and a mark.
 * The phrases for the assistant use the person's own speaker names, never an invented room.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import '../../../css/cga/household.css';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { SCREEN, loadSound, player, saveChoices, setOutput } from '@/lib/player';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { apart } from '@/lib/bidi.js';

const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const ready = ref(false);
const sound = computed(() => player.sound);
// Language marks a caption file or a sound file can carry, with each name in its own language.
const LANGUAGES = [['en', 'English'], ['es', 'Español'], ['fr', 'Français'], ['de', 'Deutsch'], ['it', 'Italiano'], ['pt', 'Português'], ['nl', 'Nederlands'], ['pl', 'Polski'],
    ['sv', 'Svenska'], ['da', 'Dansk'], ['fi', 'Suomi'], ['el', 'Ελληνικά'], ['tr', 'Türkçe'], ['uk', 'Українська'], ['ar', 'العربية'], ['he', 'עברית'], ['hi', 'हिन्दी'],
    ['zh', '中文'], ['ja', '日本語'], ['ko', '한국어']];
const fail = msg => { error.value = msg === 'failed' ? t('c_personal.failed') : (msg || ''); };

async function choose(id) {
    busy.value = true; error.value = ''; notice.value = '';
    fail(await setOutput(id));
    if (!error.value) notice.value = id === SCREEN ? t('c_personal.mdp_saved_screen') : t('c_personal.mdp_saved_speaker', { name: sound.value.outputName || '' });
    busy.value = false;
}
async function keep(patch) {
    error.value = '';
    if ('captionsOn' in patch) player.subs = patch.captionsOn;
    await saveChoices(patch);
    notice.value = t('c_personal.saved');
}
async function act(speaker, action) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/sound/act', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ action, speaker: speaker.id }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) fail(j.message || 'failed');
        else await loadSound(true);
    } catch (e) { fail(e.message); } finally { busy.value = false; }
}
/* The owner asks the box to look for speakers at home one time. */
const finding = ref(false);
async function find() {
    finding.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/sound/find', { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) fail(j.message || 'failed');
        else { await loadSound(true); notice.value = j.found.found ? t('c_hhpages.snd_found', { names: listText(j.found.names) }) : t('c_hhpages.snd_found_none'); }
    } catch (e) { fail(e.message); } finally { finding.value = false; }
}
const STATE_MARK = { playing: 'play', paused: 'pause', idle: 'check', off: 'power' };
const stateWord = s => (s.state ? t(`c_personal.mdp_state_${s.state}`) : '');
const playing = s => s.state === 'playing';
// The first real speaker name gives the example phrases. With none, the phrase names the speaker in words.
const sayName = computed(() => sound.value.speakers?.[0]?.name || t('c_hhpages.snd_say_your_speaker'));
const SAY = ['play', 'pause', 'next', 'volume'];
onMounted(async () => { await loadSound(true); ready.value = true; });
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_personal.mdp_title')" :intro="t('c_personal.mdp_intro')" />
        <HhStatus :notice="notice" :error="error" :info="ready && !sound.canChange ? t('c_personal.mdp_guest') : ''" />

        <FrameCard :title="t('c_personal.mdp_out_title')">
            <p class="hh-note">{{ t('c_personal.mdp_out_body') }}</p>
            <fieldset class="hh-fieldset" :disabled="busy || !sound.canChange">
                <legend class="hh-sr">{{ t('c_personal.mdp_output') }}</legend>
                <ul class="hh-choice-list">
                    <li>
                        <label class="hh-choice">
                            <input type="radio" name="mdp-output" :value="SCREEN" :checked="sound.output === SCREEN" @change="choose(SCREEN)">
                            <span class="hh-lead" aria-hidden="true"><Icon name="monitor" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t('c_personal.mdp_this_screen') }}</span>
                                <span class="frame-row-s">{{ t('c_personal.mdp_this_screen_note') }}</span>
                            </span>
                            <span v-if="sound.output === SCREEN" class="frame-chip frame-chip--ok"><Icon name="audio" />{{ t('c_hhpages.snd_plays_here') }}</span>
                        </label>
                    </li>
                    <li v-for="s in sound.speakers" :key="s.id" class="hh-speaker">
                        <label class="hh-choice">
                            <input type="radio" name="mdp-output" :value="s.id" :checked="sound.output === s.id" @change="choose(s.id)">
                            <span class="hh-lead" aria-hidden="true"><Icon name="speaker" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ s.name }}</span>
                                <span class="frame-row-s">{{ s.source }}<template v-if="s.group"> · {{ t('c_personal.mdp_group', { n: s.members }) }}</template><template v-if="s.title"> · {{ s.title }}</template></span>
                            </span>
                            <span v-if="s.state" class="frame-chip" :class="playing(s) ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="STATE_MARK[s.state] || 'info'" />{{ stateWord(s) }}</span>
                            <span v-if="sound.output === s.id" class="frame-chip frame-chip--ok"><Icon name="audio" />{{ t('c_hhpages.snd_plays_here') }}</span>
                        </label>
                        <div class="hh-transport" role="group" :aria-label="t('c_hhpages.snd_controls_of', { name: s.name })">
                            <Btn v-if="playing(s)" variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_personal.mdp_pause_on', { name: s.name })" @click="act(s, 'pause')"><Icon name="pause" /><span>{{ t('c_personal.mdp_pause') }}</span></Btn>
                            <Btn v-else variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_personal.mdp_play_on', { name: s.name })" @click="act(s, 'play')"><Icon name="play" /><span>{{ t('c_personal.mdp_play') }}</span></Btn>
                            <!-- Lane F29-W3: the words show on the button, as on Play, so a finger and a remote read them too. -->
                            <Btn variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_hhpages.snd_next_on', { name: s.name })" @click="act(s, 'next')"><Icon name="next" /><span>{{ t('c_personal.ws_next') }}</span></Btn>
                            <Btn variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_hhpages.snd_quieter_on', { name: s.name })" @click="act(s, 'volume_down')"><Icon name="volume-down" /><span>{{ t('c_personal.mdp_quieter') }}</span></Btn>
                            <Btn variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_hhpages.snd_louder_on', { name: s.name })" @click="act(s, 'volume_up')"><Icon name="volume-up" /><span>{{ t('c_personal.mdp_louder') }}</span></Btn>
                        </div>
                    </li>
                </ul>
            </fieldset>
            <div v-if="ready && sound.canFind" class="hh-stack">
                <p class="hh-note">{{ t('c_hhpages.snd_find_note') }}</p>
                <Btn :variant="sound.speakers.length ? 'secondary' : 'primary'" :disabled="finding" @click="find"><Icon name="speaker" /><span>{{ finding ? t('c_hhpages.snd_finding') : t('c_hhpages.snd_find') }}</span></Btn>
            </div>
            <!-- With no service connected, the page says what to connect. -->
            <EmptyState v-if="ready && !sound.connected" icon="info" :title="t('c_personal.mdp_none_title')" :body="t('c_personal.mdp_none_body')">
                <ul class="hh-bullets">
                    <li>{{ t('c_personal.mdp_none_ha') }}</li>
                    <li>{{ t('c_personal.mdp_none_direct') }}</li>
                </ul>
                <Link class="btn btn--primary btn--sm" href="/connections/services">{{ t('c_personal.svc_goto') }}</Link>
            </EmptyState>
            <EmptyState v-else-if="ready && !sound.speakers.length" icon="alert-triangle" :title="t('c_personal.mdp_none_found')" />
            <p v-if="!ready" class="hh-note" role="status">{{ t('c_hhpages.loading') }}</p>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.mdp_tracks_title')">
                <p class="hh-note">{{ t('c_personal.mdp_tracks_body') }}</p>
                <div class="hh-stack">
                    <Field :label="t('c_personal.mdp_audio')">
                        <template #control="{ id }"><select :id="id" class="select" :value="sound.audio || ''" :disabled="!sound.canChange" @change="keep({ audio: $event.target.value || null })">
                                <option value="">{{ t('c_personal.mdp_audio_main') }}</option>
                                <option v-for="[code, name] in LANGUAGES" :key="code" :value="code">{{ name }}</option>
                            </select></template>
                    </Field>
                    <Field :label="t('c_personal.mdp_captions')">
                        <template #control="{ id }"><select :id="id" class="select" :value="sound.cap || ''" :disabled="!sound.canChange" @change="keep({ cap: $event.target.value || null })">
                                <option value="">{{ t('c_personal.mdp_cap_first') }}</option>
                                <option v-for="[code, name] in LANGUAGES" :key="code" :value="code">{{ name }}</option>
                            </select></template>
                    </Field>
                    <CheckboxField :model-value="!!player.subs" :disabled="!sound.canChange" @update:model-value="on => keep({ captionsOn: on })">{{ t('c_personal.mdp_cap_on') }}</CheckboxField>
                </div>
                <p class="hh-note">{{ t('c_personal.mdp_tracks_note') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.mdp_voice_title')" more="/settings/tools" :more-label="t('c_personal.mdp_voice_tools')">
                <p class="hh-note">{{ t('c_personal.mdp_voice_body') }}</p>
                <ul class="frame-list">
                    <li v-for="k in SAY" :key="k" class="frame-row">
                        <span class="hh-lead" aria-hidden="true"><Icon name="mic" /></span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ t(`c_hhpages.snd_say_${k}`, { name: apart(sayName) }) }}</span></span>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </div>
</template>
