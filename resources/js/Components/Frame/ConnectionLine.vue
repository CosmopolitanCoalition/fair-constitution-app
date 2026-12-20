<script setup>
/**
 * Frame/ConnectionLine — connection state and failed sends in the frame (work row W-0928).
 *
 * While the device has no connection the frame shows one plain line: "No connection."
 * A send that did not reach the node is not lost: the page stays, the form keeps what the person
 * typed, and this line offers Try again, which sends the same values again.
 * The facts are kept by lib/connection.js. This component binds them to the browser and the router.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { createConnection } from '@/lib/connection.js';

const { t } = useI18n({ useScope: 'global' });
const state = ref({ online: true, failed: null });
const connection = createConnection(value => { state.value = value; }, { online: typeof navigator === 'undefined' || navigator.onLine !== false });
state.value = connection.state();
const cleanup = [];
const goOnline = () => connection.setOnline(true);
const goOffline = () => connection.setOnline(false);

onMounted(() => {
    cleanup.push(router.on('start', event => connection.startVisit(event.detail.visit)));
    cleanup.push(router.on('finish', event => connection.finishVisit(event.detail.visit)));
    cleanup.push(router.on('exception', event => {
        // A send that got no answer is shown here. The error is taken, so no error window covers the form.
        if (connection.failRequest(event.detail.exception)) event.preventDefault();
    }));
    window.addEventListener('online', goOnline);
    window.addEventListener('offline', goOffline);
});
onBeforeUnmount(() => {
    cleanup.forEach(stop => stop());
    window.removeEventListener('online', goOnline);
    window.removeEventListener('offline', goOffline);
});
</script>

<template>
    <div v-if="!state.online || state.failed" class="frame-connection" role="status" aria-live="polite" data-connection>
        <p v-if="!state.online" class="frame-connection-line" data-connection-offline>{{ t('c_frame.conn_offline') }}</p>
        <p v-if="state.failed" class="frame-connection-line" data-connection-failed>{{ t('c_frame.conn_failed') }}</p>
        <template v-if="state.failed">
            <Btn variant="primary" size="sm" @click="connection.retry(router)">{{ t('c_frame.conn_retry') }}</Btn>
            <Btn variant="ghost" size="sm" @click="connection.dismiss()">{{ t('c_frame.conn_dismiss') }}</Btn>
        </template>
    </div>
</template>
