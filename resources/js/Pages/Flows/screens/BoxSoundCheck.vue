<script setup>
/* Lane GF11: the sound step of the voice-setup guide. Two checks of this device, done here:
 *   the speaker  plays the sample sentence in the person's voice (/settings/voice-sounds/hear, the
 *                call of the Voice sounds page). The person hears it or not.
 *   the mic      the shared microphone check (Ui/MicCheck, also on the guest join page of a call and
 *                the Voice page): a level bar for a few seconds, then every track stops. Nothing is
 *                recorded or sent.
 * The run keeps { speaker, mic }: heard, quiet or none. */
import { ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import MicCheck from '@/Components/Ui/MicCheck.vue'
import { csrfFetch } from '@/lib/csrf.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const speaker = ref('')
const mic = ref('')

async function testSpeaker() {
    speaker.value = 'busy'
    try {
        const r = await csrfFetch('/settings/voice-sounds/hear', { method: 'POST', headers: { Accept: 'audio/wav', 'Content-Type': 'application/json' }, body: JSON.stringify({ voice: props.flow.answers?.voice?.voice ?? null }) })
        if (!r.ok) throw new Error('no sound')
        const url = URL.createObjectURL(await r.blob())
        const a = new Audio(url)
        a.addEventListener('ended', () => URL.revokeObjectURL(url))
        await a.play()
        speaker.value = 'heard'
    } catch {
        speaker.value = 'none'
    }
    keep()
}

// The microphone check is the shared one (Ui/MicCheck, lane P1): the same as the guest join page and the Voice page.
function onMic(word) {
    mic.value = word
    keep()
}

function keep() {
    const s = speaker.value === 'busy' ? '' : speaker.value
    const m = mic.value === 'busy' ? '' : mic.value
    props.flow.answer({ speaker: s || null, mic: m || null })
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('vs_sound_h')" :lede="w('vs_sound_say')" />
    <div class="fs-row">
        <button type="button" class="fs-btn" :disabled="speaker === 'busy'" @click="testSpeaker">{{ w('vs_sound_speaker') }}</button>
    </div>
    <p v-if="speaker === 'heard'" class="fs-note" role="status">{{ w('vs_sound_speaker_ok') }}</p>
    <p v-else-if="speaker === 'none'" class="fs-note" role="alert">{{ w('vs_voice_hear_failed') }}</p>
    <div class="fs-row">
        <MicCheck :label="w('vs_sound_mic')" :listening="w('vs_sound_mic_level')" :heard="w('vs_sound_mic_ok')" :quiet="w('vs_sound_mic_quiet')"
                  :none="w('vs_sound_mic_none')" button-class="fs-btn" note-class="fs-note" @result="onMic" />
    </div>
</template>
