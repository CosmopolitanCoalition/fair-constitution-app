<script setup>
/**
 * Frame/BoxSetup — the setup checklist (lane F1, GET /spaces/box/setup). The stages of setup as
 * cards with progress, from the existing setup steps (Setup/FinishCard, overview form). The
 * server decides which rows a person sees: the owner gets the box rows, any other person their own.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FinishCard from '@/Components/Setup/FinishCard.vue';

defineProps({ is_owner: { type: Boolean, default: false } });
const { t } = useI18n({ useScope: 'global' });
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="box" :title="t('c_frame.pg_box_setup')" :intro="is_owner ? t('c_frame.setup_intro_owner') : t('c_frame.setup_intro_person')">
            <Link href="/setup/stage/all" class="btn btn--ghost btn--sm">{{ t('c_frame.setup_all') }}</Link>
        </SpaceHead>
        <FinishCard all />
    </div>
</template>
