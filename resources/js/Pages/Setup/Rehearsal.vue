<script setup>
/*
 * Setup flow wave V1 (W-0767): the rehearsal of the setup flow. This is the placeholder of the
 * foundation. The rehearsal lane replaces it with the step picker, the variant picker and the
 * real step pages with sample answers. Nothing is saved on this page.
 */
import { Link } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'

const { t } = useI18n()

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

defineProps({
    rehearsal: { type: Object, required: true },
})
</script>

<template>
    <div class="max-w-3xl mx-auto px-6 py-12 w-full">
        <h1 class="text-2xl font-semibold text-white mb-2">{{ t('c_personal.srh_title') }}</h1>
        <p class="text-amber-300 mb-6" role="status">{{ t('c_personal.srh_note') }}</p>
        <Link href="/settings" class="text-emerald-300 underline">{{ t('c_personal.srh_exit') }}</Link>
    </div>
</template>
