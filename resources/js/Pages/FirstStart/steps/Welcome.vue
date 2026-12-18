<script setup>
/* Lane S1, step "welcome": the greeting. Nothing to choose. */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
// The greeting cycles through a few languages, as in the approved design.
const WORDS = ['Welcome', 'Bienvenidos', 'Bienvenue', 'Karibu', 'Willkommen', 'Witamy']
const title = computed(() => (props.flow.mode === 'box' ? t('c_firststart.welcome_title') : t('c_firststart.welcome_title_person')))
</script>

<template>
    <p class="fs-hello" aria-hidden="true">
        <span v-for="(w, i) in WORDS" :key="w" :style="{ '--i': i }">{{ w }}</span>
    </p>
    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ title }}</h1>
    <p class="fs-lede">{{ t('c_firststart.welcome_lede') }}</p>
</template>
