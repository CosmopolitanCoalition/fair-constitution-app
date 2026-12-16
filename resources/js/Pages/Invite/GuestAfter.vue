<script setup>
/**
 * Setup flow 19 (W-0784, step G7): after a guest call. 'Thanks for joining. Want an account?'
 * Yes opens the account form; No thanks goes to the front page. A person who made an account
 * during the call gets the 'Finish getting started' path from the home page instead.
 */
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineOptions({ layout: null });
defineProps({
    name: { type: String, default: null },
    has_account: { type: Boolean, default: false },
    register: { type: Object, default: () => ({ mode: 'open', form: true }) },
});
const { t } = useI18n();
</script>

<template>
    <Head :title="t('c_guestcall.after_title')" />
    <main class="guest-after">
        <h1>{{ name ? t('c_guestcall.after_thanks_name', { name }) : t('c_guestcall.after_thanks') }}</h1>
        <template v-if="has_account">
            <p>{{ t('c_guestcall.after_has_account') }}</p>
            <Link href="/" class="btn btn--primary">{{ t('c_guestcall.after_continue') }}</Link>
        </template>
        <template v-else>
            <p class="guest-after__big">{{ t('c_guestcall.after_want_account') }}</p>
            <p>{{ t('c_guestcall.after_why') }}</p>
            <div v-if="register?.form" class="guest-after__row">
                <Link href="/register" class="btn btn--primary">{{ t('c_guestcall.after_yes') }}</Link>
                <Link href="/" class="btn btn--ghost">{{ t('c_guestcall.after_no') }}</Link>
            </div>
            <template v-else>
                <p role="status">{{ register?.mode === 'invite' ? t('c_guestcall.register_invite_only') : t('c_guestcall.register_closed') }}</p>
                <Link href="/" class="btn btn--ghost">{{ t('c_guestcall.after_no') }}</Link>
            </template>
        </template>
    </main>
</template>

<style scoped>
.guest-after { max-width: 36rem; margin: 0 auto; padding: 3rem 1rem; display: grid; gap: 1rem; text-align: center; }
.guest-after__big { font-size: var(--text-xl, 1.25rem); font-weight: 600; margin: 0; }
.guest-after__row { display: flex; gap: .75rem; justify-content: center; flex-wrap: wrap; }
</style>
