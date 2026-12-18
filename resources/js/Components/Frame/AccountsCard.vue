<script setup>
/**
 * Frame/AccountsCard — the Accounts and keys card of the Me home (lane F1). It reads the
 * notices of the frame (lib/frameNotices.js): how many accounts need the person. It links to
 * Accounts and keys (/keys), where every account and key is listed with its owner and state.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { useFrameNotices } from '@/lib/frameNotices.js';

const { t } = useI18n({ useScope: 'global' });
const { needs } = useFrameNotices();
</script>

<template>
    <section class="app-setting-card frame-accounts-card" aria-labelledby="frame-accounts-card">
        <h2 id="frame-accounts-card"><Icon name="key" size="sm" /> {{ t('c_frame.pg_keys') }}</h2>
        <p v-if="needs > 0" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_frame.keys_needs', { n: needs }) }}</p>
        <p v-else>{{ t('c_frame.keys_card_body') }}</p>
        <p><Link href="/keys" class="btn btn--secondary">{{ t('c_frame.keys_open') }}</Link></p>
    </section>
</template>
