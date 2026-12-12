<script setup>
/** Auth/TwoFactor — the code page between the password (or an outside provider) and the session. Standalone, no shell. */
import { Head, Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import Field from '@/Components/Ui/Field.vue';
import { ref } from 'vue';
import { passkeysSupported, signInWithPasskey } from '@/lib/passkeys';

defineOptions({ layout: null });
const { t } = useI18n();
const form = useForm({ code: '' });
const canPasskey = passkeysSupported();
const passkeyError = ref('');
async function usePasskey() {
    passkeyError.value = '';
    try { window.location.assign(await signInWithPasskey()); } catch { passkeyError.value = t('c_front.login.passkey_failed', 'The passkey was not accepted.'); }
}
const submit = () => form.post('/login/verify', { onFinish: () => form.reset('code') });
</script>

<template>
    <Head :title="t('c_front.twofactor.head_title', 'Enter your code')" />
    <main id="main" class="twofactor-page">
        <div class="stack">
            <header>
                <h1>{{ t('c_front.twofactor.title', 'Enter your code') }}</h1>
                <p class="page-intro">{{ t('c_front.twofactor.intro', 'Open your authenticator app and enter the six-digit code. You can use a recovery code instead.') }}</p>
            </header>
            <Card as="section">
                <form novalidate @submit.prevent="submit">
                    <Field :label="t('c_front.twofactor.field', 'Code')" :error="form.errors.code" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="form.code" class="field-input" name="code" inputmode="numeric" autocomplete="one-time-code"
                                   maxlength="20" required autofocus :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <div class="cluster">
                        <Btn type="submit" variant="primary" :disabled="form.processing">
                            {{ form.processing ? t('c_front.twofactor.checking', 'Checking…') : t('c_front.twofactor.submit', 'Continue') }}
                        </Btn>
                        <Link href="/login" class="prose-link">{{ t('c_front.twofactor.back', 'Start again') }}</Link>
                    </div>
                </form>
                <div v-if="canPasskey" class="stack" style="margin-block-start: var(--space-4)">
                    <div class="cluster"><button type="button" class="btn btn--secondary" @click="usePasskey">{{ t('c_front.twofactor.passkey', 'Use a passkey instead') }}</button></div>
                    <p v-if="passkeyError" role="alert" class="field-error">{{ passkeyError }}</p>
                </div>
            </Card>
        </div>
    </main>
</template>

<style scoped>
.twofactor-page { min-height: 100vh; max-inline-size: 30rem; margin-inline: auto; padding: var(--space-7) var(--space-4); }
</style>
