<script setup>
/* The listening of this box: the owner turns it on, and the box then listens for its wake word.
 * `box` is useBoxControl(). Used by the page /settings/box-sound. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'

const props = defineProps({ box: { type: Object, required: true } })
const { t } = useI18n()
const state = computed(() => props.box.state.value)
const voice = computed(() => props.box.voice.value)
const off = computed(() => state.value.helper !== 'on' || !voice.value.available || (!voice.value.mic && !voice.value.on) || props.box.busy.value)
</script>

<template>
    <div class="bxc" data-box-voice>
        <p v-if="box.error.value" role="alert" class="fs-error">{{ box.error.value }}</p>
        <p v-if="!voice.available" role="status">{{ t('c_personal.bxc_voice_missing') }}</p>
        <p v-else-if="!voice.mic" role="status">{{ t('c_personal.bxc_voice_no_mic') }}</p>
        <FsSwitch icon="speaker" :on="voice.on === true" :disabled="off" :title="t('c_personal.bxc_voice_on')" :desc="t('c_personal.bxc_voice_desc', { word: voice.word || 'Hey Jarvis' })" @flip="off || box.ask('voice', { on: !voice.on })" />
        <p v-if="voice.mic">{{ t('c_personal.bxc_voice_mic', { name: voice.mic }) }}</p>
        <p v-if="voice.on && voice.mic && voice.mic_silent" role="status" class="fs-error" data-mic-silent>{{ t('c_personal.bxc_voice_silent') }}</p>
        <p v-if="state.asked && state.wanted?.voice" role="status">{{ t('c_personal.bxc_waiting') }}</p>
    </div>
</template>

<style src="./boxControls.css"></style>
