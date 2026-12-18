<script setup>
/**
 * Organizations/Mine — every organization the person belongs to (lane body-homes W-0624; frame lane R3).
 * Each row opens the home of that organization. A person with none sees how to start one or join one.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { bodyHref, pageHref } from '@/registry/surfaces.js';

defineProps({ organizations: { type: Array, default: () => [] } });
const { t } = useI18n();
const registryHref = pageHref('org-registry');
const JOIN_HREF = '/setup/walk/S2.7';
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_personal.bhm_org_mine')" :intro="t('c_personal.bhm_org_mine_intro')">
            <Link :href="registryHref" class="btn btn--ghost btn--sm">{{ t('c_personal.bhm_org_find') }}</Link>
        </SpaceHead>

        <EmptyState v-if="!organizations.length" icon="building" :title="t('c_personal.bhm_org_none')" :body="t('c_orgspace.mine_none_body')">
            <Link :href="registryHref + '?start=1'" class="btn btn--primary btn--sm">{{ t('c_orgspace.start_org') }}</Link>
            <Link :href="JOIN_HREF" class="btn btn--ghost btn--sm">{{ t('c_orgspace.join_org') }}</Link>
        </EmptyState>

        <FrameCard v-else :title="t('c_personal.bhm_org_mine')">
            <ul class="frame-list">
                <li v-for="o in organizations" :key="o.id">
                    <Link :href="bodyHref('organization', o.id)" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span></span>
                        <span v-if="o.officer" class="frame-chip frame-chip--info"><Icon name="key" size="sm" />{{ t('c_personal.bhm_agent') }}</span>
                        <Icon name="chevron-right" size="sm" />
                    </Link>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>

<style scoped>
.frame-row:focus-visible, .btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
</style>
