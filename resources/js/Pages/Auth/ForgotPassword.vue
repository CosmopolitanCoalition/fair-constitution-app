<script setup>
/**
 * Auth/ForgotPassword (lane node-mail, W-0683). A person enters their address. The page always
 * answers with the same sentence, so it says nothing about whether the address has an account.
 * When this node cannot send mail, the page says that the node operator can make a link instead.
 * Standalone, no shell.
 */
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: null });
const props = defineProps({ can_mail: { type: Boolean, default: false } });
const { t } = useI18n();
const status = computed(() => usePage().props.flash?.status ?? null);
const form = useForm({ email: '' });
const submit = () => form.post('/forgot', { onFinish: () => form.reset() });
</script>

<template>
    <Head :title="t('c_personal.nml_forgot_title')" />
    <main id="main" class="forgot-page ndp">
        <div class="stack">
            <header>
                <h1>{{ t('c_personal.nml_forgot_title') }}</h1>
                <p class="page-intro">{{ props.can_mail ? t('c_personal.nml_forgot_intro') : t('c_personal.nml_forgot_no_mail') }}</p>
            </header>

            <Banner v-if="status" tone="info">{{ status }}</Banner>

            <Card v-if="props.can_mail" as="section">
                <form novalidate @submit.prevent="submit">
                    <Field :label="t('c_personal.nml_forgot_field')" :error="form.errors.email" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="form.email" class="field-input" type="email" name="email" autocomplete="email" required autofocus
                                   :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="form.processing">{{ t('c_personal.nml_forgot_send') }}</Btn>
                </form>
            </Card>

            <p><Link href="/login">{{ t('c_personal.nml_forgot_back') }}</Link></p>
        </div>
    </main>
</template>

<style scoped>
.forgot-page { min-height: 100vh; max-inline-size: 30rem; margin-inline: auto; padding: var(--space-7) var(--space-4); }
.forgot-page h1 { overflow-wrap: anywhere; }
</style>
