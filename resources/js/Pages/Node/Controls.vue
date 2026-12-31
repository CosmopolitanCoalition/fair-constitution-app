<script setup>
/**
 * Remote login (/node/controls), and the sound of this box (/settings/box-sound), each on its own page
 * (BoxControlController). The first start has the same controls.
 * Only the node operator uses them. The helper on the box applies a choice some seconds later.
 */
import { onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import BoxRemoteLogin from '@/Components/Box/BoxRemoteLogin.vue';
import BoxSound from '@/Components/Box/BoxSound.vue';
import BoxVoice from '@/Components/Box/BoxVoice.vue';
import { forgetPassword, useBoxControl } from '@/composables/useBoxControl.js';

const props = defineProps({ can_manage: Boolean, state: { type: Object, default: null }, part: { type: String, default: 'login' } });
const { t } = useI18n();
const box = props.can_manage && props.state ? useBoxControl({ initial: props.state, failed: () => t('c_personal.failed') }) : null;
onBeforeUnmount(forgetPassword);
</script>

<template>
    <NodeFrame :page="part === 'sound' ? 'settings-box-sound' : 'node-controls'" :title="t(part === 'sound' ? 'c_personal.bxc_sound_title' : 'c_personal.bxc_login_title')">
        <template #intro>{{ t(part === 'sound' ? 'c_personal.bxc_sound_intro' : 'c_personal.bxc_login_intro') }}</template>
        <template v-if="box">
            <section v-if="part !== 'sound'" class="app-setting-card" aria-labelledby="bxc-login" data-first-screen>
                <h2 id="bxc-login">{{ t('c_personal.bxc_login_title') }}</h2>
                <BoxRemoteLogin :box="box" />
            </section>
            <section v-else class="app-setting-card" aria-labelledby="bxc-sound" data-first-screen>
                <h2 id="bxc-sound">{{ t('c_personal.bxc_sound_title') }}</h2>
                <BoxSound :box="box" />
            </section>
            <section v-if="part === 'sound'" class="app-setting-card" aria-labelledby="bxc-voice">
                <h2 id="bxc-voice">{{ t('c_personal.bxc_voice_title') }}</h2>
                <BoxVoice :box="box" />
            </section>
        </template>
        <section v-else class="app-setting-card" data-first-screen><p>{{ t('c_personal.bxc_operator_only') }}</p></section>
    </NodeFrame>
</template>
