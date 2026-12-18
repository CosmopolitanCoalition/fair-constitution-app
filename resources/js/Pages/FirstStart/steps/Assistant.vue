<script setup>
/* Lane S1, step "assistant": talk with me, or show words only. Kept by AssistantStep (read_aloud).
 * "Use my own assistant" is planned and cannot be picked. */
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import FsHead from '@/Components/FirstStart/FsHead.vue'
import FsOption from '@/Components/FirstStart/FsOption.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const mode = () => props.flow.mine?.mode || null

async function choose(m) {
    props.flow.blip()
    try { await props.flow.answer({ mode: m }) } catch { /* the error line shows */ }
    props.flow.say(t(m === 'voice' ? 'c_firststart.react_voice' : 'c_firststart.react_quiet'))
}

// A person who already chose keeps the choice; with sound off the flow starts on words only.
onMounted(() => {
    if (!mode()) choose(props.flow.sound.all ? 'voice' : 'quiet')
})
</script>

<template>
    <FsHead :eyebrow="t('c_firststart.ch_your_way')" :title="t('c_firststart.assistant_title')" :lede="t('c_firststart.assistant_lede')" />
    <div class="fs-opts fs-opts--one" role="radiogroup" aria-labelledby="fs-h">
        <FsOption icon="speaker" :checked="mode() === 'voice'" :title="t('c_firststart.assistant_voice')" :desc="t('c_firststart.assistant_voice_d')" @pick="choose('voice')" />
        <FsOption icon="captions" :checked="mode() === 'quiet'" :title="t('c_firststart.assistant_quiet')" :desc="t('c_firststart.assistant_quiet_d')" @pick="choose('quiet')" />
        <FsOption icon="link" disabled :title="t('c_firststart.assistant_own')" :tag="t('c_firststart.planned')" :desc="t('c_firststart.assistant_own_d')" />
    </div>
</template>
