<script setup>
/**
 * The cover page of the box, for a person who is not signed in.
 * Lane people (W-0778, S9.1 and S9.8): the cover names the community and the box, says whether it
 * runs a real community or a simulation (read only), and says how this box takes new accounts.
 * 'Join' goes through /setup/people/join, so a sign-up that starts here goes to 'Find your home'
 * first when that page exists. The values come from GET /api/setup/people/cover.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ArrivalHub from '@/Components/Arrival/ArrivalHub.vue';
import Btn from '@/Components/Ui/Btn.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();
const cover = ref(null);

onMounted(async () => {
    try {
        const r = await fetch('/api/setup/people/cover', { headers: { Accept: 'application/json' } });
        cover.value = r.ok ? await r.json() : null;
    } catch {
        cover.value = null;
    }
});
</script>

<template>
    <section v-if="cover" class="app-setting-card cover-card" aria-labelledby="cover-name">
        <h2 id="cover-name">{{ cover.name }}</h2>
        <p v-if="cover.place">{{ t('c_setuppeople.cover_place', { place: cover.place }) }}</p>
        <p v-if="cover.mode === 'real'">{{ t('c_setuppeople.cover_mode_real') }}</p>
        <p v-else-if="cover.mode === 'simulation'">{{ t('c_setuppeople.cover_mode_simulation') }}</p>
        <p>{{ t(`c_setuppeople.cover_reg_${cover.registration}`) }}</p>
        <div class="cluster">
            <Btn v-if="cover.registration !== 'closed'" as="a" variant="primary" :href="cover.join_url">{{ t('c_setuppeople.cover_join') }}</Btn>
            <Btn as="a" variant="secondary" href="/login">{{ t('c_setuppeople.cover_sign_in') }}</Btn>
        </div>
    </section>
    <ArrivalHub />
</template>

<style scoped>
.cover-card {
    margin-block-end: var(--space-4);
}
</style>
