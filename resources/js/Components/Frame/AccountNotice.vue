<script setup>
/**
 * Frame/AccountNotice — the notice of the frame for an account that needs the person (lane F1):
 * a service whose check failed or whose sign-in ran out. It links to the setup page of that
 * account. It sits in the notice slot of the frame, which shows one notice at a time.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { useFrameNotices } from '@/lib/frameNotices.js';
import { accountName } from '@/lib/accountsKeys.js';

const { t } = useI18n({ useScope: 'global' });
const { notice, needs, closed, close } = useFrameNotices();
const shown = computed(() => (notice.value && !closed.value.has(notice.value.id) ? notice.value : null));
const name = computed(() => (shown.value ? accountName(shown.value, t) : ''));
</script>

<template>
    <div v-if="shown" class="frame-notice" role="status">
        <Icon name="alert-triangle" size="sm" />
        <p>
            <strong>{{ t('c_frame.notice_needs_title', { name }) }}</strong>
            {{ needs > 1 ? t('c_frame.notice_needs_more_n', { n: needs - 1 }, needs - 1) : t('c_frame.notice_needs_body') }}
        </p>
        <Link :href="shown.href" class="btn btn--primary btn--sm">{{ t('c_frame.notice_fix') }}</Link>
        <Link v-if="needs > 1" href="/keys" class="btn btn--ghost btn--sm">{{ t('c_frame.notice_all') }}</Link>
        <button type="button" class="btn btn--ghost btn--sm" @click="close">{{ t('c_frame.notice_later') }}</button>
    </div>
</template>
