<script setup>
/**
 * Personal/EconomyAchievements — lane milestones (W-0706).
 *
 * A person's own economy achievements. Only the person sees them. Each one can be shown on the
 * person's profile, or kept private, which is the default. Showing one grants nothing.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { achievementTitle } from '@/lib/achievementTitle';

const props = defineProps({ earned: { type: Array, default: () => [] }, catalog: { type: Array, default: () => [] } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ earned: props.earned.map(e => ({ ...e })), catalog: props.catalog });
const busy = ref(false), error = ref(''), notice = ref('');
const when = (iso) => (iso ? localeFmt.date(new Date(iso)) : '');
const title = (key) => achievementTitle(key, t);
const earnedKeys = computed(() => new Set(state.value.earned.map(e => e.award_key)));

async function setShown(row, value) {
    row.shown = !!value;
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/economy-achievements/${encodeURIComponent(row.award_key)}`, {
            method: 'PUT',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ shown: !!row.shown }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.mls_eco_failed'));
        state.value = { earned: (j.earned || []).map(e => ({ ...e })), catalog: j.catalog || state.value.catalog };
        notice.value = t('c_personal.mls_eco_saved');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <SettingsShell current="economy-achievements" :title="t('c_personal.mls_eco_title')">
        <template #intro>{{ t('c_personal.mls_eco_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="mls-eco-earned">
            <h3 id="mls-eco-earned">{{ t('c_personal.mls_eco_earned') }}</h3>
            <p v-if="!state.earned.length" class="muted">{{ t('c_personal.mls_eco_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="row in state.earned" :key="row.award_key">
                    <strong>{{ title(row.title_key) }}</strong>
                    <span class="muted"> {{ t('c_personal.mls_eco_earned_on', { date: when(row.earned_at) }) }}</span>
                    <CheckboxField v-model="row.shown" :disabled="busy" @update:model-value="v => setShown(row, v)">{{ t('c_personal.mls_eco_show') }}</CheckboxField>
                    <p class="muted">{{ row.shown ? t('c_personal.mls_eco_shown_note') : t('c_personal.mls_eco_private_note') }}</p>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="mls-eco-all">
            <h3 id="mls-eco-all">{{ t('c_personal.mls_eco_all') }}</h3>
            <ul class="settings-list">
                <li v-for="c in state.catalog" :key="c.key">
                    {{ title(c.title_key) }}
                    <span v-if="!earnedKeys.has(c.key)" class="muted"> {{ t('c_personal.mls_eco_not_yet') }}</span>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
