<script setup>
/**
 * Setup flow S2.7 and S8.4a (W-0787): the Finish card of an organization.
 *
 * It reads GET /api/setup/org/{organization}/money (App\Services\Economy\OrgMoneyTiles::card):
 * the money tiles the organization chose when it started ('What will this organization do with
 * money?') and the state of its community wallet. Each chosen tile opens the page where that work
 * is done. With no choice yet, every tile is offered. Only a person who manages the organization
 * gets an answer; for anyone else the card stays hidden.
 *
 * Mount it on the organization page: <OrgFinishCard :organization="organization.id" />.
 * A test may pass `data` to skip the request.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    organization: { type: String, required: true },
    data: { type: Object, default: null },
});
const { t } = useI18n();
const card = ref(props.data);

const shown = computed(() => card.value && !card.value.none_yet);
const tiles = computed(() => {
    const all = card.value?.tiles ?? [];
    return card.value?.chosen_any ? all.filter((tile) => tile.chosen) : all;
});

onMounted(async () => {
    if (card.value) return;
    try {
        const r = await fetch(`/api/setup/org/${encodeURIComponent(props.organization)}/money`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) card.value = await r.json();
    } catch {
        // The card stays hidden when the address does not answer.
    }
});
</script>

<template>
    <section v-if="shown" class="app-setting-card" aria-labelledby="org-finish-title">
        <h2 id="org-finish-title">{{ t('c_setuppersonal.org_title') }}</h2>
        <p>{{ card.chosen_any ? t('c_setuppersonal.org_intro_chosen') : t('c_setuppersonal.org_intro_none') }}</p>
        <ul class="stack">
            <li v-for="tile in tiles" :key="tile.id" :data-tile="tile.id">
                <Link :href="tile.href">{{ t(`c_setuppersonal.org_tile_${tile.id}`) }}</Link>
            </li>
        </ul>
        <p class="muted">{{ t(`c_setuppersonal.org_wallet_${card.wallet}`) }}</p>
        <p class="muted">{{ t('c_setuppersonal.org_no_money_taken') }}</p>
    </section>
</template>
