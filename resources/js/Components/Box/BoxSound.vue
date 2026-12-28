<script setup>
/* The sound of the screen of this box: the output, the volume, mute, and a test sound. The screen of the
 * box is a browser, so the test sound of this page comes out of the box when the page is on that screen.
 * `box` is useBoxControl(). Used by the first start and by the page /node/controls. */
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxHelperNote from '@/Components/Box/BoxHelperNote.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'
import { useLocaleFormat } from '@/composables/useLocaleFormat'
import * as sounds from '@/firstStart/sound.js'

const props = defineProps({ box: { type: Object, required: true } })
const { t } = useI18n()
const lf = useLocaleFormat()
const id = `bxc-${useId()}`
const state = computed(() => props.box.state.value)
const sound = computed(() => props.box.sound.value)
const off = computed(() => state.value.helper !== 'on' || !sound.value.available || props.box.busy.value)

const set = (change) => { if (!off.value) props.box.ask('sound', change) }
const step = (by) => set({ volume: Math.max(0, Math.min(100, (sound.value.volume ?? 50) + by)) })
function test() {
    sounds.unlockAudio()
    sounds.chime()
}
</script>

<template>
    <div class="bxc">
        <BoxHelperNote v-if="state.helper !== 'on'" :helper="state.helper" />
        <p v-else-if="!sound.available" role="status">{{ t('c_personal.bxc_sound_missing') }}</p>
        <p v-if="box.error.value" role="alert" class="fs-error">{{ box.error.value }}</p>

        <button type="button" class="fs-btn fs-btn--ghost" data-test-sound @click="test">{{ t('c_personal.bxc_test') }}</button>
        <p>{{ t('c_personal.bxc_test_note') }}</p>

        <template v-if="sound.sinks.length">
            <p :id="id + '-out'" class="bxc-label">{{ t('c_personal.bxc_output') }}</p>
            <div class="fs-opts fs-opts--compact" role="radiogroup" :aria-labelledby="id + '-out'">
                <FsOption v-for="s in sound.sinks" :key="s.name" compact icon="speaker" :checked="s.name === sound.sink" :disabled="off" :title="s.label" @pick="set({ sink: s.name })" />
            </div>
        </template>

        <div role="group" :aria-labelledby="id + '-vol'">
            <p :id="id + '-vol'" class="bxc-label">{{ t('c_personal.bxc_volume') }}</p>
            <div class="bxc-volume">
                <button type="button" class="fs-btn fs-btn--ghost" :aria-disabled="off ? 'true' : null" :aria-label="t('c_personal.bxc_quieter')" @click="step(-10)">−</button>
                <span class="bxc-big" role="status" data-volume>{{ sound.volume === null ? t('c_personal.bxc_volume_unknown') : lf.number(sound.volume) }}</span>
                <button type="button" class="fs-btn fs-btn--ghost" :aria-disabled="off ? 'true' : null" :aria-label="t('c_personal.bxc_louder')" @click="step(10)">+</button>
            </div>
        </div>
        <FsSwitch icon="mute" :on="sound.mute === true" :disabled="off" :title="t('c_personal.bxc_mute')" :desc="t('c_personal.bxc_mute_desc')" @flip="set({ mute: !sound.mute })" />
    </div>
</template>

<style src="./boxControls.css"></style>
