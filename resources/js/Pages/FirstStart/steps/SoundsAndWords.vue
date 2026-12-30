<script setup>
/* Lane S1, step "hearing": soft sounds (the same value as the corner sound button), the assistant's
 * words on screen, and the speech volume. Kept by HearingStep. */
import { reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxSetupHelp from '@/Components/FirstStart/BoxSetupHelp.vue'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const VOLUMES = [['quieter', 75], ['normal', 100], ['louder', 130]]
const v = reactive({
    captions: props.flow.mine?.captions !== false,
    volume: Number(props.flow.mine?.volume) || 100,
})
// Next with no change keeps what the screen shows (the summary lists it).
props.flow.confirm?.(() => ({ sounds: props.flow.sound.all, captions: v.captions, volume: v.volume }))

async function save() {
    props.flow.blip()
    try { await props.flow.answer({ sounds: props.flow.sound.all, captions: v.captions, volume: v.volume }) } catch { /* the error line shows */ }
}
async function flipSounds() {
    await props.flow.setSound({ all: !props.flow.sound.all })
    if (!props.flow.mine) await save()
}
function flipCaptions() { v.captions = !v.captions; save() }
// The person hears the volume at once: a volume with no sound says nothing.
async function volume(n) { v.volume = n; await save(); props.flow.hear?.() }
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_seeing')" :title="t('c_firststart.hearing_title')" :lede="t('c_firststart.hearing_lede')" />
    <FsSwitch icon="music" :on="props.flow.sound.all" :title="t('c_firststart.sounds')" :desc="t('c_firststart.sounds_d')" @flip="flipSounds" />
    <BoxSetupHelp :flow="props.flow" only="sound" />
    <FsSwitch icon="captions" :on="v.captions" :title="t('c_firststart.captions')" :desc="t('c_firststart.captions_d')" @flip="flipCaptions" />
    <h2 id="fs-vol" class="fs-h2">{{ t('c_firststart.volume') }}</h2>
    <div class="fs-opts fs-opts--compact" role="radiogroup" aria-labelledby="fs-vol" style="margin-top:0">
        <FsOption v-for="[id, n] in VOLUMES" :key="id" compact icon="volume" :checked="v.volume === n" :title="t('c_firststart.volume_' + id)" @pick="volume(n)" />
    </div>
</template>
