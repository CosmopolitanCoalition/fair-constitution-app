<script setup>
/* The opening screen: the greeting and the one button that begins. The touch or key here lets the browser
 * start sound (chime, music, voice). It shows on every load, so a reload resumes with sound too; the button
 * then says "Continue". The step "welcome" under it is the same greeting: beginning goes past it (Run.vue).
 * A language chosen in the installer (flow.boxLanguage) is not asked again: it shows here with "Change". */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BoxSetupHelp from '@/Components/FirstStart/BoxSetupHelp.vue'
import PhoneHere from '@/Components/FirstStart/PhoneHere.vue'
import StatecraftLogo from '@/Components/Brand/StatecraftLogo.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const btn = ref(null)
const first = computed(() => ['welcome', 'language'].includes(props.flow.step?.id))
const title = computed(() => t(props.flow.variant === 'box' ? 'c_firststart.welcome_title' : 'c_firststart.welcome_title_person'))
onMounted(() => btn.value?.focus())
</script>

<template>
    <!-- Lane F29-W5: the first screen of the flow, not a dialog. The flow page makes the rest of the page inert
         while it shows (Run.vue), so Tab and the arrows of a remote reach only the buttons here and the sound buttons. -->
    <section class="fs-tap" aria-labelledby="fs-tap-word" @click.self="props.flow.begin()">
        <StatecraftLogo />
        <h1 id="fs-tap-word" class="word">{{ title }}</h1>
        <p v-if="first" class="lede">{{ t('c_firststart.welcome_lede') }}</p>
        <button ref="btn" type="button" class="fs-btn fs-btn--primary" data-fs-begin :aria-busy="props.flow.holding ? 'true' : null" @click="props.flow.begin()">{{ props.flow.holding ? t('c_firststart.loading') : t(first ? 'c_firststart.btn_begin' : 'c_firststart.btn_continue') }}</button>
        <p v-if="first && props.flow.boxLanguage" class="fs-tap-lang" data-fs-own-keys data-box-language>
            <span>{{ t('c_me_content.lang_is', { name: props.flow.boxLanguage.name }) }}</span>
            <button type="button" class="fs-btn fs-btn--ghost" @click="props.flow.begin({ askLanguage: true })">{{ t('c_personal.vrt_change') }}</button>
        </p>
        <p class="small">{{ props.flow.sound.all ? t('c_firststart.tap_note') : t('c_firststart.tap_note_silent') }}</p>
        <PhoneHere :flow="props.flow" />
        <BoxSetupHelp :flow="props.flow" />
    </section>
</template>
