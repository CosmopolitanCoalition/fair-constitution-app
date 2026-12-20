<script setup>
/**
 * Ui/ConfirmedByMark: how a record was confirmed, as a small labelled mark.
 *
 * Ruling voice-mark-public (2026-12-19): each record of an act shows the level of authentication
 * used at the time of the record. The server gives one value per record
 * (App\Domain\Engine\ConfirmedBy::of): screen, voice, voice_print, biometric or unknown.
 * A record made before the value was kept reads as unknown.
 *
 * The server gives null for a ballot and for a record of the system. This part then renders
 * nothing: how a ballot was confirmed is never kept and never shown.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    /** 'screen' | 'voice' | 'voice_print' | 'biometric' | 'unknown' | null */
    level: { type: String, default: null },
});

const word = computed(() => ({
    screen: t('c_ui_a.confirmed_by.screen', 'on a screen'),
    voice: t('c_ui_a.confirmed_by.voice', 'by a spoken yes'),
    voice_print: t('c_ui_a.confirmed_by.voice_print', 'by voice print'),
    biometric: t('c_ui_a.confirmed_by.biometric', 'by another biometric'),
    unknown: t('c_ui_a.confirmed_by.unknown', 'unknown'),
})[props.level] ?? null);
</script>

<template>
    <span v-if="word" class="confirmed-by-mark" :data-confirmed-by="level">
        <span class="confirmed-by-mark__label">{{ t('c_ui_a.confirmed_by.label', 'Confirmed') }}</span>
        <span class="confirmed-by-mark__value">{{ word }}</span>
    </span>
</template>

<style scoped>
.confirmed-by-mark {
    display: inline-flex;
    gap: 0.35em;
    align-items: baseline;
    padding: 0.05em 0.5em;
    border: 1px solid var(--line, currentColor);
    border-radius: 999px;
    font-size: 0.8125rem;
    line-height: 1.5;
    white-space: nowrap;
}
.confirmed-by-mark__label {
    opacity: 0.8;
}
.confirmed-by-mark__label::after {
    content: ':';
}
.confirmed-by-mark__value {
    font-weight: 600;
}
</style>
