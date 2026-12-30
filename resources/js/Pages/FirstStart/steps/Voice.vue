<script setup>
/* Lane S1, step "voice": the box's voices and speeds (SpeechStyle, through VoiceStep), and "Hear it".
 * Shown only after "talk with me". */
import { onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import FsIcon from '@/Components/FirstStart/FsIcon.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t, te } = useI18n()
const voices = ref([])
const speeds = ref([])
const boxVoice = ref('')
const getting = ref(0) // the voice samples under way: a new voice downloads first
const v = reactive({ voice: props.flow.mine?.voice ?? null, speed: props.flow.mine?.speed || 'normal' })
// Next with no change keeps what the screen shows (the summary lists it).
props.flow.confirm?.(() => ({ voice: v.voice, speed: v.speed }))

onMounted(async () => {
    try {
        const d = await props.flow.data()
        voices.value = d.voices || []
        speeds.value = d.speeds || []
        boxVoice.value = d.box_voice || ''
        if (!props.flow.mine && d.mine) Object.assign(v, { voice: d.mine.voice ?? null, speed: d.mine.speed || 'normal' })
    } catch { /* the error line shows */ }
})

const tempoOf = (key) => speeds.value.find((s) => s.key === key)?.tempo || 1
const about = (x) => (te('c_personal.vsn_voice_' + x.about) ? t('c_personal.vsn_voice_' + x.about) : x.name)

async function hear(name, speed) {
    getting.value++
    try { await props.flow.hear(name, tempoOf(speed)) } finally { getting.value-- }
}
async function save() {
    try { await props.flow.answer({ voice: v.voice, speed: v.speed }) } catch { /* the error line shows */ }
}
function pickVoice(name) {
    v.voice = name
    props.flow.blip()
    save()
    hear(name, v.speed)
}
function pickSpeed(key) {
    v.speed = key
    props.flow.blip()
    save()
    hear(v.voice, key)
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_your_way')" :title="t('c_firststart.voice_title')" :lede="t('c_firststart.voice_lede')" />
    <div class="fs-opts" role="radiogroup" aria-labelledby="fs-h">
        <FsOption icon="wave" :checked="v.voice === null" :title="t('c_firststart.voice_box')" :desc="boxVoice || null" @pick="pickVoice(null)" />
        <FsOption v-for="x in voices" :key="x.name" icon="wave" :checked="v.voice === x.name" :title="about(x)"
                  :desc="t(x.quality === 'high' ? 'c_firststart.voice_high' : 'c_firststart.voice_medium', { mb: x.mb })" @pick="pickVoice(x.name)" />
    </div>
    <h2 id="fs-spd" class="fs-h2">{{ t('c_firststart.speed') }}</h2>
    <div class="fs-opts fs-opts--compact" role="radiogroup" aria-labelledby="fs-spd" style="margin-top:0">
        <FsOption v-for="s in speeds" :key="s.key" compact :checked="v.speed === s.key" :title="t('c_firststart.speed_' + s.key)" @pick="pickSpeed(s.key)" />
    </div>
    <div class="fs-row">
        <button type="button" class="fs-btn fs-btn--ghost" :disabled="!props.flow.sound.all" @click="hear(v.voice, v.speed)">
            <FsIcon name="speaker" /><span>{{ t('c_firststart.hear_it') }}</span>
        </button>
    </div>
    <p v-if="getting" class="fs-note" role="status" data-voice-getting>{{ t('c_firststart.voice_getting') }}</p>
    <p class="fs-note">{{ t('c_firststart.voice_note') }}</p>
</template>
