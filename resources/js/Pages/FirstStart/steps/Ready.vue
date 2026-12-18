<script setup>
/* Lane S5, step "ready": your box is ready. ReadyStep (lane S4) shows the summary
 * (POST /first-start/summary). Going on ends the box setup on the server (Steps\ReadyStep, through
 * FirstRun::finish, as setup step S1.4 does). A missing part is named, and the flow stays here. */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ReadyStep from '@/Components/FirstStart/ReadyStep.vue'

const props = defineProps({ flow: { type: Object, required: true } })
const { t } = useI18n()
const missing = ref('')

async function done() {
    missing.value = ''
    try {
        const a = await props.flow.answer({})
        if (a?.setup === 'missing') {
            missing.value = t('c_firststart.ready_missing_' + a.missing, t('c_firststart.ready_missing'))
            return
        }
        props.flow.next()
    } catch { /* the error line shows */ }
}
</script>

<template>
    <ReadyStep @done="done" />
    <p v-if="missing" class="fs-error" role="alert">{{ missing }}</p>
</template>
