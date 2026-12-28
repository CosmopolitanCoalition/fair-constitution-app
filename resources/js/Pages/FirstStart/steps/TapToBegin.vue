<script setup>
/* Lane S1, "Tap to begin": the screen before the first step. The touch or key here lets the browser
 * start sound (chime, music, voice). It shows on every load, so a reload resumes with sound too. */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxSetupHelp from '@/Components/FirstStart/BoxSetupHelp.vue'
import PhoneHere from '@/Components/FirstStart/PhoneHere.vue'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const btn = ref(null)
onMounted(() => btn.value?.focus())
</script>

<template>
    <!-- Lane F29-W5: the first screen of the flow, not a dialog. The flow page makes the rest of the page inert
         while it shows (Run.vue), so Tab and the arrows of a remote reach only this button, the box controls (BoxSetupHelp) and the sound buttons. -->
    <section class="fs-tap" aria-labelledby="fs-tap-word" @click.self="props.flow.begin()">
        <StatecraftLogo />
        <p id="fs-tap-word" class="word">{{ t('c_firststart.brand') }}</p>
        <button ref="btn" type="button" class="fs-btn fs-btn--primary" @click="props.flow.begin()">{{ t('c_firststart.tap_begin') }}</button>
        <p class="small">{{ props.flow.sound.all ? t('c_firststart.tap_note') : t('c_firststart.tap_note_silent') }}</p>
        <BoxSetupHelp :flow="props.flow" />
        <PhoneHere :flow="props.flow" />
    </section>
</template>
