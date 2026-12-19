<script setup>
/* Lane S1, step "colours": the colour scheme (three are safe for colour blindness). Through useAppearance. */
import { useI18n } from 'vue-i18n'
import { useAppearance } from '@/composables/useAppearance.js'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const look = useAppearance()
// Next with no change keeps what the screen shows (the summary lists it).
props.flow.confirm?.(() => ({ scheme: look.scheme.value }))
// The swatches show each set's own colours, so they are fixed here (from the approved design).
const SCHEMES = [
    { id: 'standard', sw: ['#643264', '#d69d36', '#3fb27f'] },
    { id: 'blue-orange', sw: ['#0072b2', '#e69f00', '#56b4e9'] },
    { id: 'magenta-teal', sw: ['#9a3492', '#4fd1b8', '#ff7aa8'] },
    { id: 'shades', sw: ['#1c1c20', '#8a8a94', '#e9e9ec'] },
]

async function choose(id) {
    props.flow.blip()
    await look.set({ scheme: id }, t)
    props.flow.say(t('c_firststart.scheme_' + id.replace('-', '_')))
    try { await props.flow.answer({ scheme: id }) } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_seeing')" :title="t('c_firststart.colours_title')" :lede="t('c_firststart.colours_lede')" />
    <div class="fs-opts" role="radiogroup" aria-labelledby="fs-h">
        <FsOption v-for="s in SCHEMES" :key="s.id" :checked="look.scheme.value === s.id"
                  :title="t('c_firststart.scheme_' + s.id.replace('-', '_'))" :desc="t('c_firststart.scheme_' + s.id.replace('-', '_') + '_d')" @pick="choose(s.id)">
            <template #lead>
                <span class="fs-sws" aria-hidden="true"><i v-for="c in s.sw" :key="c" :style="{ background: c }" /></span>
            </template>
        </FsOption>
    </div>
</template>
