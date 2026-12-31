<script setup>
/** Private media is asked for and does not show yet: the PIN, or the way to the page where the person unlocks. */
import { nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { openPrivate, privateMedia } from '@/lib/privateMedia';

const { t } = useI18n();
const pin = ref(''), busy = ref(false), error = ref(''), form = ref(null);
const digits = e => { pin.value = e.target.value = e.target.value.replace(/\D/g, '').slice(0, 12); };
async function show() {
    busy.value = true; error.value = '';
    try { await openPrivate(pin.value); } catch (e) { error.value = e.message; } finally { pin.value = ''; busy.value = false; }
}
onMounted(() => nextTick(() => form.value?.querySelector('input')?.focus()));
</script>

<template>
    <form v-if="privateMedia.need === 'pin'" ref="form" class="me-form pg-form" @submit.prevent="show">
        <Field :label="t('c_personal.pvm_pin')">
            <template #control="{ id }"><input :id="id" :value="pin" class="field-input pg-pin" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="12" @input="digits"></template>
        </Field>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <div><Btn type="submit" variant="primary" :disabled="busy || pin.length < 6">{{ t('c_personal.pvm_show') }}</Btn></div>
    </form>
    <p v-else class="pg-form">{{ t('c_personal.pvm_other') }} <a href="/settings/locked-area">{{ t('c_personal.lck_title') }}</a></p>
</template>

<style scoped>
.pg-form { max-inline-size: 24rem; padding-block: var(--space-4); }
.pg-pin { letter-spacing: 0.3em; -webkit-text-security: disc; }
</style>
