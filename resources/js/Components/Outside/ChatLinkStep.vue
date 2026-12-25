<script setup>
/**
 * W-1118 - one open sign-in of an outside chat account: the QR code or the code to type, a question
 * (phone number, code, password, token of a bot), or the wait for the bridge. The page Outside chats
 * shows it. The step comes from BridgeAccounts and holds no address and no name of the sign-in.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import QrCode from '@/Components/Sharing/QrCode.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

const props = defineProps({
    service: { type: Object, required: true }, // { id, name }
    step: { type: Object, required: true }, // { state: qr|code|ask|wait, data, ask, again }
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['answer', 'cancel']);
const { t } = useI18n({ useScope: 'global' });
const DISCORD_PAGE = 'https://discord.com/developers/applications';

const value = ref('');
const box = ref(null);
const how = computed(() => t(props.service.id === 'whatsapp' ? 'c_personal.clk_how_whatsapp_code' : 'c_personal.clk_how_code'));
const secret = computed(() => ['password', 'token'].includes(props.step.ask));
const asked = computed(() => (['phone', 'code', 'password', 'token'].includes(props.step.ask) ? props.step.ask : 'text'));
const label = computed(() => t(`c_personal.clk_ask_${asked.value}`));
const note = computed(() => (asked.value === 'text' ? null : t(`c_personal.clk_ask_${asked.value}_note`)));
const wrong = computed(() => (props.step.again ? t('c_personal.clk_ask_again') : null));

// What was typed never stays for the next question. A new kind of step takes the focus, so a keyboard and a screen reader follow.
watch(() => props.step, () => { value.value = ''; });
watch(() => props.step.state + (props.step.ask || ''), () => nextTick(() => box.value?.focus?.()), { immediate: true });
function send() { const v = value.value; value.value = ''; emit('answer', v); }
</script>

<template>
    <section ref="box" class="clk-step" tabindex="-1" :aria-label="t('c_personal.clk_link', { name: service.name })">
        <template v-if="step.state === 'qr'">
            <p>{{ t(`c_personal.clk_how_${service.id}_qr`) }}</p>
            <QrCode secret :show-text="false" :value="step.data" :label="t('c_personal.clk_qr_label', { name: service.name })" size="min(18rem, 100%)" />
            <p class="muted">{{ t('c_personal.clk_qr_wait') }}</p>
        </template>
        <template v-else-if="step.state === 'code'">
            <p>{{ how }}</p>
            <p class="clk-code-line"><span class="muted">{{ t('c_personal.clk_code_label') }}</span> <strong class="clk-code" dir="ltr">{{ step.data }}</strong></p>
            <p class="muted" role="status">{{ t('c_personal.clk_waiting') }}</p>
        </template>
        <form v-else-if="step.state === 'ask'" class="me-form" @submit.prevent="send">
            <p v-if="asked === 'token'">{{ t(service.id === 'discord' ? 'c_personal.clk_how_bot_discord' : 'c_personal.clk_how_bot_telegram') }}</p>
            <p v-if="asked === 'token' && service.id === 'discord'"><a class="btn btn--ghost btn--sm" :href="DISCORD_PAGE" target="_blank" rel="noopener noreferrer">{{ t('c_personal.clk_bot_page') }}<Icon name="external-link" size="sm" /></a></p>
            <SecretInput v-if="secret" v-model="value" :label="label" :hint="note" :error="wrong" required />
            <Field v-else :label="label" :hint="note" :error="wrong">
                <template #control="{ id, describedBy }"><input :id="id" v-model="value" class="field-input" required maxlength="60" dir="ltr" autocapitalize="none" spellcheck="false"
                    :type="asked === 'phone' ? 'tel' : 'text'" :autocomplete="asked === 'phone' ? 'tel' : 'one-time-code'" :inputmode="asked === 'phone' ? 'tel' : undefined" :aria-describedby="describedBy"></template>
            </Field>
            <div><Btn type="submit" variant="primary" :disabled="busy || !value.trim()">{{ t('c_personal.clk_send') }}</Btn></div>
        </form>
        <p v-else role="status"><Icon name="clock" size="sm" /> {{ t('c_personal.clk_waiting') }}</p>
        <div><Btn variant="ghost" size="sm" @click="emit('cancel')">{{ t('c_personal.clk_cancel') }}</Btn></div>
    </section>
</template>

<style scoped>
.clk-step { display: grid; gap: var(--space-3); min-inline-size: 0; padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); }
.clk-step p { margin: 0; }
.clk-code-line { display: flex; flex-wrap: wrap; align-items: baseline; gap: var(--space-2); }
.clk-code { font-family: var(--font-mono, monospace); font-size: var(--text-2xl); letter-spacing: 0.12em; user-select: all; overflow-wrap: anywhere; }
</style>
