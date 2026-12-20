<script setup>
/**
 * Work row W-0922: "Continue on my phone", a frame control on a TV and a tablet. It opens a panel with a
 * QR code of the page in front. The person scans it on their own signed-in phone: the same page opens
 * there, with the drafts of the page (they are saved before the address is asked for). See
 * lib/phoneHandoff.js. A phone, a computer and a car do not show the control.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Ui/Icon.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import { useDeviceMode } from '@/lib/deviceMode.js';
import { askHandoff, handoffShown } from '@/lib/phoneHandoff.js';

const { t } = useI18n();
const page = usePage();
const { mode } = useDeviceMode();
const shown = computed(() => handoffShown(mode.value, !!page.props?.auth?.user));
const link = ref(null);
const failed = ref(false);
const asking = ref(false);

async function onToggle(event) {
    if (!event.target.open) return;
    asking.value = true;
    failed.value = false;
    link.value = await askHandoff(String(page.url || ''));
    failed.value = link.value === null;
    asking.value = false;
}
</script>

<template>
    <details v-if="shown" class="popover frame-handoff" data-phone-handoff @toggle="onToggle">
        <summary class="frame-icon-btn" :aria-label="t('c_frame.handoff_button')">
            <Icon name="phone" size="sm" />
        </summary>
        <div class="popover-panel frame-handoff-panel" aria-live="polite">
            <p class="eyebrow">{{ t('c_frame.handoff_title') }}</p>
            <p>{{ t('c_frame.handoff_body') }}</p>
            <QrCode v-if="link" :value="link.url" :show-text="true" :label="t('c_frame.handoff_qr_label')" />
            <p v-if="link && link.note === 'localhost_only'" class="citation">{{ t('c_boxaddress.note_localhost_only') }}</p>
            <p v-else-if="link && link.note === 'lan'" class="citation">{{ t('c_boxaddress.note_lan') }}</p>
            <p v-if="failed && !asking" class="citation">{{ t('c_frame.handoff_none') }}</p>
        </div>
    </details>
</template>
