<script setup>
/* Lane S1, step "size": the text size. Through useAppearance; everything grows with it. */
import { useI18n } from 'vue-i18n'
import { useAppearance } from '@/composables/useAppearance.js'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const look = useAppearance()
// Next with no change keeps what the screen shows (the summary lists it).
props.flow.confirm?.(() => ({ text: look.textSize.value }))
const SIZES = [['normal', 1], ['large', 1.33], ['largest', 1.66]]

async function choose(id) {
    props.flow.blip()
    await look.set({ textSize: id }, t)
    try { await props.flow.answer({ text: id }) } catch { /* the error line shows */ }
}
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_seeing')" :title="t('c_firststart.size_title')" :lede="t('c_firststart.size_lede')" />
    <div class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
        <FsOption v-for="[id, em] in SIZES" :key="id" :checked="look.textSize.value === id" :title="t('c_firststart.size_' + id)" @pick="choose(id)">
            <template #lead><span class="fs-aa" aria-hidden="true" :style="{ fontSize: em + 'em' }">{{ t('c_firststart.size_sample') }}</span></template>
        </FsOption>
    </div>
</template>
