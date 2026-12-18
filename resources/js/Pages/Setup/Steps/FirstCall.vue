<script setup>
/**
 * Setup flow S7.4a (W-0784): your first call, and a guest link. 'Calls work now. Try one.' One
 * button opens the person's call room with the 'Invite a guest' panel open. Skip.
 *
 * Prop contract of a setup step page (useSetupSubmit): all data comes in props, with `setup`; every
 * save goes through the helper, so the rehearsal shows this page with sample props and saves nothing.
 * Handler: App\Services\Setup\Steps\S7_4a.
 *
 * Lane R5b: one act in the first-start pattern (Setup/StepFrame): Back and the setup list at the
 * start of the row, Skip and Open a call at its end.
 */
import { useI18n } from 'vue-i18n';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import StepFrame from '@/Components/Setup/StepFrame.vue';

const props = defineProps({
    setup: { type: Object, default: null },
    step: { type: String, default: 'first_call' },
    calls_ready: { type: Boolean, default: false },
    room: { type: Object, default: null },
    secure: { type: Boolean, default: false },
});
const { t } = useI18n();
const { busy, error, send } = useSetupSubmit(() => props.setup, t);
</script>

<template>
    <StepFrame :title="t('c_guestcall.first_call_title')" :setup="setup" :error="error || ''">
        <template v-if="calls_ready">
            <p class="st-lede">{{ t('c_guestcall.first_call_ready') }}</p>
            <p>{{ t('c_guestcall.host_no_account') }}</p>
            <div v-if="!secure" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_guestcall.host_plain_address') }}</p></div>
        </template>
        <div v-else role="status" class="wz-msg"><Icon name="clock" size="sm" /><p>{{ t('c_guestcall.first_call_not_ready') }}</p></div>
        <template #next>
            <Btn variant="ghost" :disabled="busy" @click="send({ choice: 'skip' })">{{ t('c_guestcall.skip') }}</Btn>
            <Btn variant="primary" :disabled="busy || !calls_ready" @click="send({ choice: 'open' })">{{ t('c_guestcall.first_call_open') }}</Btn>
        </template>
    </StepFrame>
</template>
