<script setup>
/**
 * Work row W-0921: "Mark this on your own phone". On a shared display (a TV kiosk session) a ballot,
 * a referendum question and a chamber vote show this card instead of their controls. The QR code holds
 * the address of the same page at the address a phone reaches (the shared prop ownPhone, made by
 * App\Support\OwnPhone). The person scans it on their own signed-in phone and marks it there. The
 * server refuses a ballot or a vote sent from a shared display in any case.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';

const props = defineProps({
    // The ownPhone prop of the page: { url, note }.
    card: { type: Object, default: null },
});

const { t } = useI18n();
const own = computed(() => (props.card && typeof props.card.url === 'string' && props.card.url !== '' ? props.card : null));
</script>

<template>
    <FrameCard v-if="own" :title="t('c_frame.own_phone_title')" data-own-phone-card>
        <p>{{ t('c_frame.own_phone_body') }}</p>
        <QrCode :value="own.url" :show-text="true" :label="t('c_frame.own_phone_qr_label')" />
        <p v-if="own.note === 'localhost_only'" class="civ-note">{{ t('c_boxaddress.note_localhost_only') }}</p>
        <p v-else-if="own.note === 'lan'" class="civ-note">{{ t('c_boxaddress.note_lan') }}</p>
    </FrameCard>
</template>
