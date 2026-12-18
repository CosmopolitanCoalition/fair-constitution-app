<script setup>
/**
 * Setup/ModeFork (GET /setup/mode) — start a new community on this box, or copy one from a host.
 *
 * Lane R5b: one question in the first-start pattern (Setup/StepFrame, Setup/ChoiceCards). The page
 * opens only for a box that left the first run for the community wizard before the first run chose
 * the path itself (SetupController::index). A new box never reaches it: the first run sets the path.
 * The choice is kept once (/api/setup/mode).
 */
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import StepFrame from '@/Components/Setup/StepFrame.vue'
import ChoiceCards from '@/Components/Setup/ChoiceCards.vue'
import Btn from '@/Components/Ui/Btn.vue'
import Icon from '@/Components/Ui/Icon.vue'
import { csrfHeaders } from '@/lib/csrf'

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

defineProps({
    settings: { type: Object, required: true },
})

const mode = ref(null)
const submitting = ref(false)
const submitError = ref('')
const OPTIONS = [
    // The short names (Solo, Join) are the words the Learn guide of this page names.
    { value: 'solo', icon: 'landmark', label: 'c_setup.mode_fork.solo_title', lead: 'c_boxpages.mf_solo', note: 'c_boxpages.mf_solo_note' },
    { value: 'join', icon: 'copy', label: 'c_setup.mode_fork.join_title', lead: 'c_boxpages.mf_join', note: 'c_boxpages.mf_join_note' },
]

async function choose() {
    if (submitting.value || !mode.value) return
    submitting.value = true
    submitError.value = ''
    try {
        const res = await fetch('/api/setup/mode', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ setup_mode: mode.value }),
        })
        const data = await res.json()
        if (!res.ok) {
            submitError.value = data.error || data.message || t('c_setup.mode_fork.err_set_mode', 'Could not set the mode.')
            return
        }
        router.visit(data.next || '/setup')
    } catch (e) {
        submitError.value = e.message || t('c_setup.mode_fork.err_network', 'Network error')
    } finally {
        submitting.value = false
    }
}
</script>

<template>
    <StepFrame :title="t('c_boxpages.mf_title')" :error="submitError">
        <template #lede>{{ t('c_boxpages.mf_lede') }}</template>
        <ChoiceCards v-model="mode" one :label="t('c_boxpages.mf_title')"
                     :options="OPTIONS.map(o => ({ value: o.value, icon: o.icon, label: t(o.label), note: t(o.lead) + '. ' + t(o.note) }))" />
        <div class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_boxpages.mf_once') }}</p></div>
        <template #next>
            <Btn variant="primary" :disabled="submitting || !mode" @click="choose">{{ t('c_boxpages.st_continue') }}<Icon name="chevron-right" size="sm" /></Btn>
        </template>
    </StepFrame>
</template>
