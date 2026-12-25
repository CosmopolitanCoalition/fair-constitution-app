<script setup>
/**
 * The steps that bring one phone or computer onto the private network (W-1112): install the app, give it the
 * address of the meeting point, give it the code. The page "My phones and computers" and the guide "own-device"
 * show it. The code is in the memory of this page only. It works once and ends by itself.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    /** android, iphone, windows, mac or linux. */
    kind: { type: String, required: true },
    /** { server, key, ends_at } */
    code: { type: Object, required: true },
});
const { t } = useI18n({ useScope: 'global' });
const fmt = useLocaleFormat();

/* The app of each system, from its own store or page. */
const APPS = {
    android: 'https://play.google.com/store/apps/details?id=com.tailscale.ipn',
    iphone: 'https://apps.apple.com/app/tailscale/id1470499037',
    windows: 'https://tailscale.com/download/windows',
    mac: 'https://tailscale.com/download/mac',
    linux: 'https://tailscale.com/download/linux',
};
const MAC = '/Applications/Tailscale.app/Contents/MacOS/Tailscale';
const phone = computed(() => props.kind === 'android' || props.kind === 'iphone');
const command = computed(() => `${props.kind === 'linux' ? 'sudo ' : ''}${props.kind === 'mac' ? MAC : 'tailscale'} up --login-server=${props.code.server} --auth-key=${props.code.key}`);
</script>

<template>
    <div class="join-steps" data-join-steps>
        <p v-if="code.ends_at" class="muted">{{ t('c_personal.pdv_code_ends', { when: fmt.dateTime(code.ends_at) }) }}</p>
        <ol>
            <li>
                <p>{{ t(phone ? 'c_personal.pdv_step_app_phone' : 'c_personal.pdv_step_app') }}</p>
                <p><a :href="APPS[kind]" target="_blank" rel="noopener noreferrer">{{ t(`c_personal.pdv_app_${kind}`) }}</a></p>
                <p>{{ t('c_personal.pdv_step_no_account') }}</p>
            </li>
            <template v-if="phone">
                <li>
                    <p>{{ t(`c_personal.pdv_step_server_${kind}`) }}</p>
                    <CopyValue :label="t('c_personal.pdv_server')" :value="code.server" />
                </li>
                <li>
                    <p>{{ t(`c_personal.pdv_step_key_${kind}`) }}</p>
                    <CopyValue :label="t('c_personal.pdv_code')" :value="code.key" />
                </li>
            </template>
            <li v-else>
                <p>{{ t(`c_personal.pdv_step_command_${kind}`) }}</p>
                <CopyValue :label="t('c_personal.pdv_command')" :value="command" />
            </li>
            <li><p>{{ t('c_personal.pdv_step_wait') }}</p></li>
        </ol>
        <details v-if="phone">
            <summary>{{ t('c_personal.pdv_pictures') }}</summary>
            <p>{{ t('c_personal.pdv_pictures_note') }}</p>
            <div class="join-pictures">
                <figure v-for="[name, value] in [['pdv_app', APPS[kind]], ['pdv_server', code.server], ['pdv_code', code.key]]" :key="name">
                    <figcaption>{{ t('c_personal.' + name) }}</figcaption>
                    <QrCode :value="value" :label="t('c_personal.' + name)" :show-text="false" size="10rem" />
                </figure>
            </div>
        </details>
    </div>
</template>

<style scoped>
.join-steps ol { display: grid; gap: var(--space-4); margin-block: var(--space-3); padding-inline-start: 1.5rem; }
.join-steps li > p { margin-block: 0 var(--space-2); }
.join-steps, .join-steps li { min-inline-size: 0; overflow-wrap: anywhere; }
.join-steps a, .join-steps summary { display: inline-flex; align-items: center; min-block-size: 2.75rem; }
.join-steps summary { cursor: pointer; }
.join-pictures { display: flex; flex-wrap: wrap; gap: var(--space-5); }
.join-pictures figure { margin: 0; }
</style>
