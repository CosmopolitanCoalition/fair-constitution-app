<script setup>
/* Lane S1, step "look": light, dark or follow the device, and high contrast.
 * Applied at once through useAppearance; kept by AppearanceStep (the person, or the box default). */
import { useI18n } from 'vue-i18n'
import { useAppearance } from '@/composables/useAppearance.js'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'
import FsSwitch from '@/Components/FirstStart/FsSwitch.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const look = useAppearance()
// Next with no change keeps what the screen shows (the summary lists it).
props.flow.confirm?.(() => ({ theme: look.theme.value, contrast: look.contrast.value }))

async function choose(change) {
    props.flow.blip()
    await look.set(change, t)
    if (change.theme) props.flow.say(t('c_firststart.react_theme_' + change.theme))
    try {
        await props.flow.answer({ theme: look.theme.value, contrast: look.contrast.value })
    } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_seeing')" :title="t('c_firststart.look_title')" :lede="t('c_firststart.look_lede')" />
    <div class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
        <FsOption icon="moon" :checked="look.theme.value === 'dark'" :title="t('c_firststart.theme_dark')" :desc="t('c_firststart.theme_dark_d')" @pick="choose({ theme: 'dark' })" />
        <FsOption icon="sun" :checked="look.theme.value === 'light'" :title="t('c_firststart.theme_light')" :desc="t('c_firststart.theme_light_d')" @pick="choose({ theme: 'light' })" />
        <FsOption icon="device" :checked="look.theme.value === 'device'" :title="t('c_firststart.theme_device')" :desc="t('c_firststart.theme_device_d')" @pick="choose({ theme: 'device' })" />
    </div>
    <FsSwitch icon="contrast" :on="look.contrast.value === 'high'" :title="t('c_firststart.contrast')" :desc="t('c_firststart.contrast_d')"
              @flip="choose({ contrast: look.contrast.value === 'high' ? 'normal' : 'high' })" />
</template>
