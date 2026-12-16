<script setup>
/**
 * Setup flow 20 (W-0785, step G10): the account form inside the call. The call keeps running: the
 * call lives in lib/callSession.js, not in this page, so the page change after sign-up does not end
 * it. The typed guest name is filled in. The server keeps the seat (App\Listeners\KeepGuestCallSeat).
 *
 * The registration mode of the box still applies. On a box that takes new accounts by invite or not
 * at all, the panel says how to ask and shows no form.
 *
 * Props: name (the typed guest name), register ({ mode: open|invite|closed, form: bool }).
 */
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AccountFields from '@/Components/Setup/AccountFields.vue';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({
    name: { type: String, default: '' },
    register: { type: Object, default: () => ({ mode: 'open', form: true }) },
});
const emit = defineEmits(['close']);
const { t } = useI18n();

const form = useForm({ name: props.name, email: '', password: '', password_confirmation: '', timezone: '', terms: false });
const KEYS = ['name', 'email', 'password', 'password_confirmation', 'timezone'];
const account = computed({
    get: () => Object.fromEntries(KEYS.map((k) => [k, form[k]])),
    set: (value) => { for (const k of KEYS) form[k] = value[k] ?? ''; },
});
const askLine = computed(() => (props.register?.mode === 'invite'
    ? t('c_guestcall.register_invite_only')
    : t('c_guestcall.register_closed')));

function submit() {
    if (form.processing) return;
    // The server sends the new person back to the call page (url.intended is /guest-call).
    form.post('/register', { preserveScroll: true, onFinish: () => form.reset('password', 'password_confirmation') });
}
</script>

<template>
    <section class="guest-register" role="dialog" aria-modal="false" :aria-label="t('c_guestcall.register_title')">
        <h2>{{ t('c_guestcall.register_title') }}</h2>
        <p>{{ t('c_guestcall.register_keep') }}</p>
        <form v-if="register?.form" class="guest-register__form" @submit.prevent="submit">
            <AccountFields v-model="account" :errors="form.errors" :name-label="t('c_guestcall.register_name_label')" />
            <label class="guest-register__terms">
                <input v-model="form.terms" type="checkbox" name="terms" />
                <span>{{ t('c_guestcall.register_terms') }}</span>
            </label>
            <p v-if="form.errors.terms" role="alert">{{ form.errors.terms }}</p>
            <div class="guest-register__actions">
                <Btn type="submit" variant="primary" :disabled="form.processing || !form.terms">{{ t('c_guestcall.register_submit') }}</Btn>
                <Btn type="button" variant="ghost" @click="emit('close')">{{ t('c_guestcall.register_later') }}</Btn>
            </div>
        </form>
        <template v-else>
            <p role="status">{{ askLine }}</p>
            <Btn type="button" variant="ghost" @click="emit('close')">{{ t('c_guestcall.close') }}</Btn>
        </template>
    </section>
</template>

<style scoped>
.guest-register { border: 1px solid var(--gov-border); border-radius: .75rem; padding: 1rem; background: var(--gov-surface, #fff); display: grid; gap: .75rem; max-width: 36rem; }
.guest-register h2 { margin: 0; font-size: var(--text-lg, 1.125rem); }
.guest-register__form { display: grid; gap: .75rem; }
.guest-register__terms { display: flex; gap: .5rem; align-items: flex-start; }
.guest-register__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
</style>
