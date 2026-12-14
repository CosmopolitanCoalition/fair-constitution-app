<script setup>
/**
 * Lane body-homes (W-0624): every organization the person belongs to. The menu shows a few and
 * links here for the rest. Each name opens the home page of that organization.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { bodyHref, pageHref } from '@/registry/surfaces.js';

defineProps({ organizations: { type: Array, default: () => [] } });
const { t } = useI18n();
const registryHref = pageHref('org-registry');
</script>

<template>
    <PageScaffold :title="t('c_personal.bhm_org_mine')">
        <template #intro>{{ t('c_personal.bhm_org_mine_intro') }}</template>
        <section class="app-setting-card" aria-labelledby="bhm-orgs">
            <h2 id="bhm-orgs">{{ t('c_personal.bhm_org_mine') }}</h2>
            <p v-if="!organizations.length" class="muted">{{ t('c_personal.bhm_org_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="o in organizations" :key="o.id">
                    <Link :href="bodyHref('organization', o.id)">{{ o.name }}</Link>
                    <span v-if="o.officer" class="muted"> · {{ t('c_personal.bhm_agent') }}</span>
                </li>
            </ul>
            <p><Link :href="registryHref">{{ t('c_personal.bhm_org_find') }}</Link></p>
        </section>
    </PageScaffold>
</template>
