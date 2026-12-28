<script setup>
/* Lane S1, step "welcome": the greeting. Nothing to choose.
 * The greeting cycles through a few languages, as in the approved design. One word shows at a time:
 * the word on screen fades out fully before the next fades in (Transition mode out-in), so two words
 * never overlap and each word is at full strength while it shows. With less motion asked for, the
 * first word stays. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxSetupHelp from '@/Components/FirstStart/BoxSetupHelp.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const HELLO_WORDS = ['Welcome', 'Bienvenidos', 'Bienvenue', 'Karibu', 'Willkommen', 'Witamy']
/** How long one word stays on screen, in ms, fade in and fade out included. */
const HELLO_MS = 2800
const at = ref(0)
let timer = null
const title = computed(() => (props.flow.variant === 'box' ? t('c_firststart.welcome_title') : t('c_firststart.welcome_title_person')))

onMounted(() => {
    const calm = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    if (!calm) timer = setInterval(() => { at.value = (at.value + 1) % HELLO_WORDS.length }, HELLO_MS)
})
onBeforeUnmount(() => { if (timer) clearInterval(timer) })
</script>

<template>
    <p class="fs-hello" aria-hidden="true">
        <Transition name="fs-hello" mode="out-in">
            <span :key="at">{{ HELLO_WORDS[at] }}</span>
        </Transition>
    </p>
    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ title }}</h1>
    <p class="fs-lede">{{ t('c_firststart.welcome_lede') }}</p>
    <BoxSetupHelp :flow="props.flow" />
</template>
