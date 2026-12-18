<script setup>
/* Lane S1, "Tap to begin": the screen before the first step. The touch or key here lets the browser
 * start sound (chime, music, voice). It shows on every load, so a reload resumes with sound too. */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const btn = ref(null)
onMounted(() => btn.value?.focus())
</script>

<template>
    <div class="fs-tap" role="dialog" aria-modal="true" aria-labelledby="fs-tap-word" @click.self="props.flow.begin()">
        <StatecraftLogo :ring="2" />
        <p id="fs-tap-word" class="word">{{ t('c_firststart.brand') }}</p>
        <button ref="btn" type="button" class="fs-btn fs-btn--primary" @click="props.flow.begin()">{{ t('c_firststart.tap_begin') }}</button>
        <p class="small">{{ props.flow.sound.all ? t('c_firststart.tap_note') : t('c_firststart.tap_note_silent') }}</p>
    </div>
</template>
