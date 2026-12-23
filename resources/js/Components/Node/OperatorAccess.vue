<script setup>
/**
 * W-0666 (one sign-in): what an operator page shows to a viewer who is no operator of this box.
 * There is one sign-in, at /login. A guest gets the Sign in button. A signed-in person without the
 * node operator permission reads who gives it. The server decides (the operator guard); this card
 * only says so.
 */
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Card from '@/Components/Ui/Card.vue';

const { t } = useI18n();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
</script>

<template>
    <Card as="section" :title="t('c_boxpages.opx_title')">
        <p>{{ t('c_boxpages.opx_what') }}</p>
        <p v-if="signedIn">{{ t('c_boxpages.opx_member') }}</p>
        <template v-else>
            <p>{{ t('c_boxpages.opx_guest') }}</p>
            <p><Btn as="a" href="/login" variant="primary" icon="arrow-right">{{ t('c_boxpages.opx_signin') }}</Btn></p>
        </template>
    </Card>
</template>
