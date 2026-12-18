<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import SetupStepper from '@/Components/SetupStepper.vue'
import ExportBackupPanel from '@/Components/Setup/ExportBackupPanel.vue'
import { csrfFetch } from '@/lib/csrf'

// STEP 6 — CONFIRM AND CLOSE (Wave 6). Finishing records the confirmation and
// stamps setup_completed_at; from then on /setup redirects home. Institutions
// were Step 4's (the engine); nothing is dispatched from here.
defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const { t } = useI18n()

const props = defineProps({
    step:     { type: Number, required: true },
    settings: { type: Object, required: true },
    summary:  { type: Object, required: true },
})

const finishing = ref(false)
const finished  = ref(false)
const error     = ref('')

async function finishSetup() {
    finishing.value = true
    error.value = ''
    try {
        const res = await csrfFetch('/api/setup/wizard/step6/complete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({}),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            error.value = data.error || t('c_setup.step6_confirm.err_finish', { status: res.status })
            return
        }
        finished.value = true
    } catch (e) {
        error.value = String(e)
    } finally {
        finishing.value = false
    }
}

function goHome() {
    router.visit('/')
}
</script>

<template>
    <div class="max-w-4xl mx-auto px-6 py-8 w-full">
        <Head :title="t('c_setup.step6_confirm.heading', 'Confirm & Close')" />
        <SetupStepper :current="6" :completed="settings.setup_step_completed" :steps="settings.ladder" />

        <header class="mt-8 mb-6">
            <h1 class="text-3xl font-bold text-gov-fg mb-2">{{ t('c_setup.step6_confirm.heading', 'Confirm & Close') }}</h1>
            <p class="text-gov-fg-strong leading-relaxed">
                {{ t('c_setup.step6_confirm.intro', 'Review the shape of the instance, then close setup. From this point the wizard is finished: the constants and the game mode lock, and the world opens.') }}
            </p>
        </header>

        <section v-if="!finished" class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
            <div class="bg-gov-surface border border-gov-border rounded-lg p-5">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step6_confirm.legislatures', 'Legislatures') }}</div>
                <div class="text-gov-fg text-3xl font-semibold mt-2">{{ localeFmt.number(summary.legislatures) }}</div>
                <div class="text-gov-fg-muted text-xs mt-2">{{ t('c_setup.step6_confirm.legislatures_note', 'One per jurisdiction, sized by the cube-root law.') }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-5">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step6_confirm.districts', 'Districts') }}</div>
                <div class="text-gov-fg text-3xl font-semibold mt-2">{{ localeFmt.number(summary.districts) }}</div>
                <div class="text-gov-fg-muted text-xs mt-2">{{ t('c_setup.step6_confirm.districts_note', 'Drawn in Step 3.') }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-5">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step6_confirm.executives', 'Executives') }}</div>
                <div class="text-gov-fg text-3xl font-semibold mt-2">{{ localeFmt.number(summary.existing_executives) }}</div>
                <div class="text-gov-fg-muted text-xs mt-2">{{ t('c_setup.step6_confirm.executives_note', 'Provisioned in Step 4, or by activation.') }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-5">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step6_confirm.courts', 'Courts') }}</div>
                <div class="text-gov-fg text-3xl font-semibold mt-2">{{ localeFmt.number(summary.existing_judiciaries) }}</div>
                <div class="text-gov-fg-muted text-xs mt-2">{{ t('c_setup.step6_confirm.courts_note', 'Benches sized by the bench law.') }}</div>
            </div>
        </section>

        <section v-if="!finished" class="bg-gov-surface border border-gov-border rounded-lg p-6 mb-6">
            <h2 class="text-gov-fg font-semibold mb-3">{{ t('c_setup.step6_confirm.finish_heading', 'What happens when you click Finish') }}</h2>
            <ul class="text-sm text-gov-fg-strong space-y-2 pl-4 list-disc">
                <li>{{ t('c_setup.step6_confirm.finish_point_1', 'The confirmation and the data-quality snapshot are recorded on the instance settings.') }}</li>
                <li v-html="t('c_setup.step6_confirm.finish_point_2', '<code>setup_completed_at</code> is stamped. <code>/setup</code> redirects home from then on.')"></li>
                <li>{{ t('c_setup.step6_confirm.finish_point_3', 'Nothing else runs. Institutions were Step 4\'s; the simulation is Step 5\'s.') }}</li>
            </ul>
        </section>

        <section v-if="finished" class="bg-status-success/15 border border-status-success/50 rounded-lg p-8 mb-6 text-center">
            <div class="text-5xl mb-4">🎉</div>
            <h2 class="text-2xl font-bold text-[var(--status-success-fg)] mb-2">{{ t('c_setup.step6_confirm.closed_heading', 'Setup closed') }}</h2>
            <p class="text-[var(--status-success-fg)] max-w-xl mx-auto leading-relaxed">
                {{ t('c_setup.step6_confirm.closed_body', 'The instance is set up. Legislatures are sized, districts are drawn, institutions stand. Welcome to your fair constitution.') }}
            </p>
        </section>

        <div v-if="error" class="bg-status-danger/15 border border-status-danger rounded p-4 text-sm text-[var(--status-danger-fg)] mb-6">{{ error }}</div>

        <ExportBackupPanel :title="t('c_setup.step6_confirm.export_title', 'Export this instance (backup / sync)')" />

        <div class="flex justify-between pt-4 border-t border-gov-border mt-4">
            <a v-if="!finished" href="/setup" class="text-gov-fg-muted hover:text-gov-fg-strong text-sm px-2 py-2">{{ t('c_setup.step6_confirm.back', '← Back') }}</a>
            <span v-else></span>

            <button
                v-if="!finished"
                type="button"
                :disabled="finishing"
                @click="finishSetup"
                class="bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 text-white px-5 py-2 rounded-md font-semibold transition-colors"
            >
                {{ finishing ? t('c_setup.step6_confirm.btn_closing', 'Closing…') : t('c_setup.step6_confirm.btn_finish', 'Finish Setup →') }}
            </button>
            <button
                v-else
                type="button"
                @click="goHome"
                class="bg-blue-600 hover:bg-blue-500 text-white px-5 py-2 rounded-md font-semibold transition-colors"
            >
                {{ t('c_setup.step6_confirm.btn_enter', 'Enter Instance →') }}
            </button>
        </div>
    </div>
</template>
