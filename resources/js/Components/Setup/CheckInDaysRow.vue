<script setup>
/**
 * Setup flow S8.4 (W-0788): the row of the Finish card that tracks the check-in days until a home
 * is confirmed. It takes the answer of GET /api/setup/checkin (ResidencyService::checkIn) as the
 * prop `data`; without it the row fetches that address. The row shows only while a home is
 * declared and not yet confirmed, and with `always` in every state (the S8.4 page).
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { checkInView } from '@/lib/checkInDays.js';

const props = defineProps({
    /** The answer of GET /api/setup/checkin. Null: the row fetches it. */
    data: { type: Object, default: null },
    /** Show every state, not only a home that waits. */
    always: { type: Boolean, default: false },
    url: { type: String, default: '/api/setup/checkin' },
    residency_href: { type: String, default: '/civic/residency' },
});

const { t } = useI18n();
const answer = ref(props.data);
watch(() => props.data, (value) => { if (value) answer.value = value; });

onMounted(async () => {
    if (props.data) return;
    try {
        const res = await fetch(props.url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (res.ok) answer.value = await res.json();
    } catch {
        answer.value = null;
    }
});

const view = computed(() => checkInView(answer.value));
const shown = computed(() => view.value !== null && (props.always || view.value.waiting));
</script>

<template>
    <section v-if="shown" class="checkin-row" :aria-label="t('c_setupstage8.checkin_title')">
        <h3 class="checkin-title">{{ t('c_setupstage8.checkin_title') }}</h3>
        <p v-if="view.place">{{ t('c_setupstage8.checkin_place', { place: view.place }) }}</p>
        <template v-if="view.state === 'waiting'">
            <div class="checkin-bar" role="progressbar" :aria-label="t('c_setupstage8.checkin_title')" :aria-valuenow="view.days" aria-valuemin="0" :aria-valuemax="view.window">
                <i :style="{ inlineSize: view.percent + '%' }"></i>
            </div>
            <p>{{ t('c_setupstage8.checkin_days', { days: view.days, window: view.window }) }}. {{ t('c_setupstage8.checkin_left', { left: view.left }) }}</p>
        </template>
        <p v-else-if="view.state === 'ready'">
            {{ t('c_setupstage8.checkin_ready') }}
            <a :href="residency_href">{{ t('c_setupstage8.home_page') }}</a>
        </p>
        <p v-else-if="view.state === 'confirmed'">{{ t('c_setupstage8.checkin_confirmed') }}</p>
        <p v-else>{{ t('c_setupstage8.checkin_none') }}</p>
    </section>
</template>

<style scoped>
.checkin-row { display: grid; gap: .35rem; }
.checkin-title { font-weight: 600; }
.checkin-bar { block-size: .5rem; border-radius: .25rem; background: var(--gov-border); overflow: hidden; }
.checkin-bar i { display: block; block-size: 100%; background: var(--status-success); }
</style>
