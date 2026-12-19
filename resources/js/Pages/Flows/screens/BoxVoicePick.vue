<script setup>
/* Lane GF11: the voice step of the voice-setup guide. The voices the box offers (voice.voices, the
 * list of the Voice sounds page), each with its plain words and a Hear it button that plays the
 * sample sentence through the same call as that page (/settings/voice-sounds/hear). The run keeps
 * { voice }. The person may keep the voice of the box: then Next goes on with no choice. */
import { onMounted, ref } from 'vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import { csrfFetch } from '@/lib/csrf.js'

const props = defineProps({ flow: { type: Object, required: true } })
const w = (k, a) => props.flow.t(k, a)
const voices = ref(null)
const failed = ref(false)
const playing = ref('')
const problem = ref('')

onMounted(async () => {
    const got = await props.flow.read()
    if (!got) { failed.value = true; return }
    voices.value = got.items || []
    try { props.flow.say(w('vs_voice_say')) } catch { /* the words are on screen */ }
})

async function pick(v) {
    props.flow.blip?.()
    await props.flow.answer({ voice: v.id })
}

async function hear(v) {
    playing.value = v.id
    problem.value = ''
    try {
        const r = await csrfFetch('/settings/voice-sounds/hear', { method: 'POST', headers: { Accept: 'audio/wav', 'Content-Type': 'application/json' }, body: JSON.stringify({ voice: v.id }) })
        if (!r.ok) throw new Error('no sound')
        const url = URL.createObjectURL(await r.blob())
        const a = new Audio(url)
        a.addEventListener('ended', () => URL.revokeObjectURL(url))
        await a.play()
    } catch {
        problem.value = w('vs_voice_hear_failed')
    } finally {
        playing.value = ''
    }
}
</script>

<template>
    <FsHead :eyebrow="flow.chapterText" :title="w('vs_voice_h')" :lede="w('vs_voice_lede')" />
    <p v-if="failed" class="fs-note" role="alert">{{ w('read_failed') }}</p>
    <p v-else-if="!voices" class="fs-note" role="status">{{ w('bx_loading') }}</p>
    <template v-else>
        <p v-if="problem" class="fs-note" role="alert">{{ problem }}</p>
        <div class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
            <div v-for="v in voices" :key="v.id" class="fs-row">
                <FsOption role="radio" :checked="flow.mine?.voice === v.id" :title="v.name" :desc="v.mine ? w('vs_voice_mine') : null" @pick="pick(v)" />
                <button type="button" class="fs-btn" :disabled="playing !== ''" @click="hear(v)">{{ w('vs_voice_hear') }}</button>
            </div>
        </div>
        <p class="fs-note">{{ w('vs_voice_box') }}</p>
    </template>
</template>
