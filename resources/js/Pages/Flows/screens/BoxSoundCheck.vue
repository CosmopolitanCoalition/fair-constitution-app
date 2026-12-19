<script setup>
/* Lane GF11: the sound step of the voice-setup guide. Two checks of this device, done here:
 *   the speaker  plays the sample sentence in the person's voice (/settings/voice-sounds/hear, the
 *                call of the Voice sounds page). The person hears it or not.
 *   the mic      asks the browser for the microphone (as the guest check of a call does), shows a
 *                level bar for a few seconds, then stops every track. Nothing is recorded or sent.
 * The run keeps { speaker, mic }: heard, quiet or none. */
import { onBeforeUnmount, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import { csrfFetch } from '@/lib/csrf.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const speaker = ref('')
const mic = ref('')
const level = ref(0)
let stop = null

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

async function testMic() {
    if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) { mic.value = 'none'; keep(); return }
    mic.value = 'busy'
    let stream = null
    try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: true })
        const Ctx = globalThis.AudioContext || globalThis.webkitAudioContext
        let loudest = 0
        if (Ctx) {
            const ctx = new Ctx()
            const an = ctx.createAnalyser()
            ctx.createMediaStreamSource(stream).connect(an)
            const buf = new Uint8Array(an.fftSize)
            const until = Date.now() + 4000
            await new Promise((done) => {
                const tick = () => {
                    an.getByteTimeDomainData(buf)
                    let peak = 0
                    for (const b of buf) peak = Math.max(peak, Math.abs(b - 128))
                    level.value = Math.min(100, Math.round(peak / 1.28))
                    loudest = Math.max(loudest, level.value)
                    if (Date.now() < until && stop) requestAnimationFrame(tick); else done()
                }
                stop = done
                tick()
            })
            ctx.close?.()
        } else {
            loudest = 100
        }
        mic.value = loudest > 4 ? 'heard' : 'quiet'
    } catch {
        mic.value = 'none'
    } finally {
        stream?.getTracks().forEach((t) => t.stop())
        stop = null
        level.value = 0
    }
    keep()
}

function keep() {
    const s = speaker.value === 'busy' ? '' : speaker.value
    const m = mic.value === 'busy' ? '' : mic.value
    props.flow.answer({ speaker: s || null, mic: m || null })
}

onBeforeUnmount(() => { if (stop) { const s = stop; stop = null; s() } })
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('vs_sound_h')" :lede="w('vs_sound_say')" />
    <div class="fs-row">
        <button type="button" class="fs-btn" :disabled="speaker === 'busy'" @click="testSpeaker">{{ w('vs_sound_speaker') }}</button>
    </div>
    <p v-if="speaker === 'heard'" class="fs-note" role="status">{{ w('vs_sound_speaker_ok') }}</p>
    <p v-else-if="speaker === 'none'" class="fs-note" role="alert">{{ w('vs_voice_hear_failed') }}</p>
    <div class="fs-row">
        <button type="button" class="fs-btn" :disabled="mic === 'busy'" @click="testMic">{{ w('vs_sound_mic') }}</button>
    </div>
    <template v-if="mic === 'busy'">
        <p class="fs-note" role="status">{{ w('vs_sound_mic_level') }}</p>
        <meter class="bx-level" min="0" max="100" :value="level" :aria-label="w('vs_sound_mic')" />
    </template>
    <p v-else-if="mic === 'heard'" class="fs-note" role="status">{{ w('vs_sound_mic_ok') }}</p>
    <p v-else-if="mic === 'quiet'" class="fs-note" role="alert">{{ w('vs_sound_mic_quiet') }}</p>
    <p v-else-if="mic === 'none'" class="fs-note" role="alert">{{ w('vs_sound_mic_none') }}</p>
</template>

<style scoped>
.bx-level { inline-size: 100%; block-size: 1rem; }
</style>
