<script setup>
/** Auth/ResetPassword — set a new password through the operator's one-use link. Standalone, no shell. */
import { Head, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: null });
const props = defineProps({ token: { type: String, required: true } });
const { t } = useI18n();
const form = useForm({ password: '', password_confirmation: '' });
const submit = () => form.post(`/reset/${props.token}`, { onFinish: () => form.reset() });
</script>

<template>
    <Head :title="t('c_front.reset.title', 'Set a new password')" />
    <main id="main" class="reset-page ndp">
        <div class="stack">
            <header>
                <h1>{{ t('c_front.reset.title', 'Set a new password') }}</h1>
                <p class="page-intro">{{ t('c_front.reset.intro', 'This link works once. Choose a new password, then sign in.') }}</p>
            </header>
            <Card as="section">
                <form novalidate @submit.prevent="submit">
                    <Field :label="t('c_front.reset.field_new', 'New password')" :error="form.errors.password" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="form.password" class="field-input" type="password" name="password" autocomplete="new-password" required autofocus
                                   :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <Field :label="t('c_front.reset.field_again', 'New password again')" required>
                        <template #control="{ id }">
                            <input :id="id" v-model="form.password_confirmation" class="field-input" type="password" name="password_confirmation" autocomplete="new-password" required />
                        </template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="form.processing">{{ t('c_front.reset.submit', 'Change password') }}</Btn>
                </form>
            </Card>
        </div>
    </main>
</template>

<style scoped>
.reset-page { min-height: 100vh; max-inline-size: 30rem; margin-inline: auto; padding: var(--space-7) var(--space-4); }
</style>
