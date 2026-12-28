<script setup>
/* The line that shows in place of the box controls when the helper on the box does not run
 * (App\Services\Node\BoxControl: none on a development PC, silent when it stopped). */
import { useI18n } from 'vue-i18n'

defineProps({ helper: { type: String, required: true } })
const { t } = useI18n()
</script>

<template>
    <p role="status" data-no-helper>{{ t(helper === 'silent' ? 'c_personal.bxc_helper_silent' : 'c_personal.bxc_helper_none') }}</p>
</template>
