<script setup>
/**
 * Social/PlaceMilestones — lane milestones (W-0706).
 *
 * The public milestone wall of a place: its own milestones, then the milestones of the places
 * inside it. Both lists are paged and read from the milestone table only. A milestone names a
 * place and a date, never a person. The page has no action.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    place: { type: Object, required: true },
    parent: { type: Object, default: null },
    own: { type: Object, default: () => ({ items: [], next: null }) },
    children: { type: Object, default: () => ({ items: [], next: null }) },
    catalog: { type: Array, default: () => [] },
});

const { t } = useI18n({ useScope: 'global' });
const localeFmt = useLocaleFormat();
const lists = ref({
    own: { items: [...(props.own.items || [])], next: props.own.next },
    children: { items: [...(props.children.items || [])], next: props.children.next },
});
const busy = ref(''), error = ref('');
const when = (iso) => (iso ? localeFmt.date(new Date(iso)) : '');

async function more(list) {
    const cur = lists.value[list];
    if (!cur.next || busy.value) return;
    busy.value = list; error.value = '';
    try {
        const q = new URLSearchParams({ list, cursor: cur.next });
        const r = await fetch(`/jurisdictions/${encodeURIComponent(props.place.slug)}/milestones/data?${q}`, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error();
        const j = await r.json();
        cur.items.push(...(j.items || []));
        cur.next = j.next || null;
    } catch {
        error.value = t('c_personal.mls_load_failed');
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <PageScaffold :title="t('c_personal.mls_wall_title', { place: place.name })">
        <template #intro>
            <p>{{ t('c_personal.mls_wall_intro') }}</p>
            <p v-if="parent"><Link :href="`/jurisdictions/${parent.slug}/milestones`">{{ t('c_personal.mls_up', { place: parent.name }) }}</Link></p>
        </template>

        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="mls-own">
            <h2 id="mls-own">{{ t('c_personal.mls_own_title') }}</h2>
            <p v-if="!lists.own.items.length" class="muted">{{ t('c_personal.mls_own_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="m in lists.own.items" :key="m.id">
                    <strong>{{ m.name_key ? t(m.name_key) : m.id }}</strong>
                    <span class="muted"> {{ t('c_personal.mls_reached_on', { date: when(m.earned_at) }) }}</span>
                    <p v-if="m.description_key" class="muted">{{ t(m.description_key) }}</p>
                </li>
            </ul>
            <Btn v-if="lists.own.next" size="sm" :disabled="busy === 'own'" @click="more('own')">{{ t('c_personal.mls_more') }}</Btn>
        </section>

        <section class="app-setting-card" aria-labelledby="mls-children">
            <h2 id="mls-children">{{ t('c_personal.mls_children_title', { place: place.name }) }}</h2>
            <p v-if="!lists.children.items.length" class="muted">{{ t('c_personal.mls_children_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="m in lists.children.items" :key="`${m.place.id}-${m.id}`">
                    <Link v-if="m.place.slug" :href="`/jurisdictions/${m.place.slug}/milestones`">{{ m.place.name }}</Link>
                    <strong> {{ m.name_key ? t(m.name_key) : m.id }}</strong>
                    <span class="muted"> {{ t('c_personal.mls_reached_on', { date: when(m.earned_at) }) }}</span>
                </li>
            </ul>
            <Btn v-if="lists.children.next" size="sm" :disabled="busy === 'children'" @click="more('children')">{{ t('c_personal.mls_more') }}</Btn>
        </section>

        <section class="app-setting-card" aria-labelledby="mls-catalog">
            <h2 id="mls-catalog">{{ t('c_personal.mls_catalog_title') }}</h2>
            <p class="muted">{{ t('c_personal.mls_catalog_intro') }}</p>
            <ul class="settings-list">
                <li v-for="c in catalog" :key="c.id">
                    <strong>{{ t(c.name_key) }}</strong>
                    <p class="muted">{{ t(c.description_key) }}</p>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>
