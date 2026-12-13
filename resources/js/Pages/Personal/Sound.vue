<script setup>
/**
 * Sound settings. A person chooses where sound plays: this screen, or one of their speakers
 * and speaker groups. The speakers come from the services the person connected. With none
 * connected, the page says what to connect. The person also sets the language of the sound
 * track and of the captions that the player uses when a video has them.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { SCREEN, loadSound, player, saveChoices, setOutput } from '@/lib/player';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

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
const stateWord = s => (s.state ? t(`c_personal.mdp_state_${s.state}`) : '');
onMounted(async () => { await loadSound(true); ready.value = true; });
</script>

<template>
    <SettingsShell current="sound" :title="t('c_personal.mdp_title')">
        <template #intro>{{ t('c_personal.mdp_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="ready && !sound.canChange" role="status" class="settings-notice">{{ t('c_personal.mdp_guest') }}</p>

        <section class="app-setting-card" aria-labelledby="mdp-out">
            <h2 id="mdp-out">{{ t('c_personal.mdp_out_title') }}</h2>
            <p>{{ t('c_personal.mdp_out_body') }}</p>
            <fieldset :disabled="busy || !sound.canChange">
                <legend>{{ t('c_personal.mdp_output') }}</legend>
                <label class="mdp-row">
                    <input type="radio" name="mdp-output" :value="SCREEN" :checked="sound.output === SCREEN" @change="choose(SCREEN)">
                    <span><strong>{{ t('c_personal.mdp_this_screen') }}</strong><br><span class="muted">{{ t('c_personal.mdp_this_screen_note') }}</span></span>
                </label>
                <div v-for="s in sound.speakers" :key="s.id" class="mdp-row">
                    <label>
                        <input type="radio" name="mdp-output" :value="s.id" :checked="sound.output === s.id" @change="choose(s.id)">
                        <span>
                            <strong>{{ s.name }}</strong>
                            <span v-if="s.group" class="settings-pill">{{ t('c_personal.mdp_group', { n: s.members }) }}</span>
                            <br><span class="muted">{{ s.source }}<template v-if="s.state"> · {{ stateWord(s) }}</template><template v-if="s.title"> · {{ s.title }}</template></span>
                        </span>
                    </label>
                    <span class="cluster">
                        <Btn variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_personal.mdp_play_on', { name: s.name })" @click="act(s, 'play')">{{ t('c_personal.mdp_play') }}</Btn>
                        <Btn variant="secondary" :disabled="busy || !sound.canChange" :aria-label="t('c_personal.mdp_pause_on', { name: s.name })" @click="act(s, 'pause')">{{ t('c_personal.mdp_pause') }}</Btn>
                    </span>
                </div>
            </fieldset>
            <!-- With no service connected, the page says what to connect. -->
            <div v-if="ready && !sound.connected" class="mdp-none">
                <p><strong>{{ t('c_personal.mdp_none_title') }}</strong></p>
                <p>{{ t('c_personal.mdp_none_body') }}</p>
                <ul>
                    <li>{{ t('c_personal.mdp_none_ha') }}</li>
                    <li>{{ t('c_personal.mdp_none_direct') }}</li>
                </ul>
                <p><Link class="btn btn--primary" href="/connections/services">{{ t('c_personal.svc_goto') }}</Link></p>
            </div>
            <p v-else-if="ready && !sound.speakers.length" class="muted">{{ t('c_personal.mdp_none_found') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="mdp-tracks">
            <h2 id="mdp-tracks">{{ t('c_personal.mdp_tracks_title') }}</h2>
            <p>{{ t('c_personal.mdp_tracks_body') }}</p>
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
            <p class="muted">{{ t('c_personal.mdp_tracks_note') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="mdp-voice">
            <h2 id="mdp-voice">{{ t('c_personal.mdp_voice_title') }}</h2>
            <p>{{ t('c_personal.mdp_voice_body') }}</p>
            <ul>
                <li v-for="n in 4" :key="n">{{ t(`c_personal.mdp_voice_${n}`) }}</li>
            </ul>
            <p><Link href="/settings/tools">{{ t('c_personal.mdp_voice_tools') }}</Link></p>
        </section>
    </SettingsShell>
</template>

<style scoped>
.mdp-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding-block: 0.5rem; }
.mdp-row label, label.mdp-row { display: flex; align-items: flex-start; gap: 0.6rem; justify-content: flex-start; }
.mdp-row input[type="radio"] { margin-top: 0.3rem; inline-size: 1.25rem; block-size: 1.25rem; }
.mdp-none { margin-top: 0.75rem; padding: 0.75rem 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border-strong, currentColor); }
</style>
