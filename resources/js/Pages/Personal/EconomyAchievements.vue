<script setup>
/**
 * Personal/EconomyAchievements — lane milestones (W-0706).
 *
 * A person's own economy achievements. Only the person sees them. Each one can be shown on the
 * person's profile, or kept private, which is the default. Showing one grants nothing.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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
    <MePage settings :title="t('c_personal.mls_eco_title')">
        <template #intro>{{ t('c_personal.mls_eco_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="mls-eco-earned">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="award" size="sm" /></span><h2 id="mls-eco-earned">{{ t('c_personal.mls_eco_earned') }}</h2></div>
            <EmptyState v-if="!state.earned.length" icon="award" :title="t('c_personal.mls_eco_none')" :body="t('c_me.eca_none_body')">
                <a class="btn btn--ghost btn--sm" href="/economy/market"><Icon name="briefcase" size="sm" />{{ t('c_me.eca_open_market') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="row in state.earned" :key="row.award_key" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ title(row.title_key) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.mls_eco_earned_on', { date: when(row.earned_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="row.shown" class="frame-chip frame-chip--info"><Icon name="user" size="sm" />{{ t('c_personal.mls_eco_shown_note') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.mls_eco_private_note') }}</span>
                        <CheckboxField v-model="row.shown" :disabled="busy" @update:model-value="v => setShown(row, v)">{{ t('c_personal.mls_eco_show') }}</CheckboxField>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="mls-eco-all">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="mls-eco-all">{{ t('c_personal.mls_eco_all') }}</h2></div>
            <EmptyState v-if="!state.catalog.length" icon="list-checks" :title="t('c_me.eca_catalog_none')" />
            <ul v-else class="frame-list">
                <li v-for="c in state.catalog" :key="c.key" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ title(c.title_key) }}</span></span>
                    <span class="frame-row-end">
                        <span v-if="earnedKeys.has(c.key)" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.eca_earned') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.mls_eco_not_yet') }}</span>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>
