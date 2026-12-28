<script setup>
/**
 * Remote login and sound of this box (BoxControlController). The same controls are in the first start.
 * Only the node operator uses them. The helper on the box applies a choice some seconds later.
 */
import { onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import BoxRemoteLogin from '@/Components/Box/BoxRemoteLogin.vue';
import BoxSound from '@/Components/Box/BoxSound.vue';
import { forgetPassword, useBoxControl } from '@/composables/useBoxControl.js';

const props = defineProps({ can_manage: Boolean, state: { type: Object, default: null } });
const { t } = useI18n();
const box = props.can_manage && props.state ? useBoxControl({ initial: props.state, failed: () => t('c_personal.failed') }) : null;
onBeforeUnmount(forgetPassword);
</script>

<template>
    <NodeFrame page="node-controls" :title="t('c_personal.bxc_title')">
        <template #intro>{{ t('c_personal.bxc_intro') }}</template>
        <template v-if="box">
            <section class="app-setting-card" aria-labelledby="bxc-login" data-first-screen>
                <h2 id="bxc-login">{{ t('c_personal.bxc_login_title') }}</h2>
                <BoxRemoteLogin :box="box" />
            </section>
            <section class="app-setting-card" aria-labelledby="bxc-sound">
                <h2 id="bxc-sound">{{ t('c_personal.bxc_sound_title') }}</h2>
                <BoxSound :box="box" />
            </section>
        </template>
        <section v-else class="app-setting-card" data-first-screen><p>{{ t('c_personal.bxc_operator_only') }}</p></section>
    </NodeFrame>
</template>
