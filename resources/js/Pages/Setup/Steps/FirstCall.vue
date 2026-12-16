<script setup>
/**
 * Setup flow S7.4a (W-0784): your first call, and a guest link. 'Calls work now. Try one.' One
 * button opens the person's call room with the 'Invite a guest' panel open. Skip.
 *
 * Prop contract of a setup step page (useSetupSubmit): all data comes in props, with `setup`; every
 * save goes through the helper, so the rehearsal shows this page with sample props and saves nothing.
 * Handler: App\Services\Setup\Steps\S7_4a.
 */
import { useI18n } from 'vue-i18n';
import { useSetupSubmit } from '@/composables/useSetupSubmit';
import Btn from '@/Components/Ui/Btn.vue';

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
    <main class="first-call">
        <h1>{{ t('c_guestcall.first_call_title') }}</h1>
        <template v-if="calls_ready">
            <p class="first-call__big">{{ t('c_guestcall.first_call_ready') }}</p>
            <p>{{ t('c_guestcall.host_no_account') }}</p>
            <p v-if="!secure" class="first-call__note">{{ t('c_guestcall.host_plain_address') }}</p>
        </template>
        <p v-else role="status">{{ t('c_guestcall.first_call_not_ready') }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <div class="first-call__row">
            <Btn variant="primary" :disabled="busy || !calls_ready" @click="send({ choice: 'open' })">{{ t('c_guestcall.first_call_open') }}</Btn>
            <Btn variant="ghost" :disabled="busy" @click="send({ choice: 'skip' })">{{ t('c_guestcall.skip') }}</Btn>
        </div>
    </main>
</template>

<style scoped>
.first-call { max-width: 40rem; margin: 0 auto; padding: 2rem 1rem; display: grid; gap: 1rem; }
.first-call__big { font-size: var(--text-xl, 1.25rem); font-weight: 600; margin: 0; }
.first-call__note { color: var(--gov-text-muted); margin: 0; }
.first-call__row { display: flex; flex-wrap: wrap; gap: .75rem; }
</style>
