<script setup>
/**
 * Frame/OrganizationsHome — the Organizations space home (lane F1, GET /spaces/organizations).
 * The organizations the person belongs to, the requests they sent, and their organization roles.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
import { referenceLabel } from '@/lib/referenceLabels.js';
import { STATE_LOOK, accountName } from '@/lib/accountsKeys.js';

defineProps({
    organizations: { type: Array, default: () => [] },
    requests: { type: Array, default: () => [] },
    roles: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
});
const { t } = useI18n({ useScope: 'global' });
/* A role in plain words (c_references.role.*); never the code. */
const roleWord = (id) => referenceLabel(id, { translate: (key, fallback) => t(key, fallback) });
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_frame.org_title')" :intro="t('c_frame.org_intro')">
            <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_frame.org_find') }}</Link>
        </SpaceHead>

        <EmptyState v-if="!organizations.length && !requests.length" icon="building" :title="t('c_frame.org_none')" :body="t('c_frame.org_none_body')">
            <Link href="/organizations" class="btn btn--primary btn--sm">{{ t('c_frame.org_find') }}</Link>
        </EmptyState>

        <div v-else class="frame-grid">
            <FrameCard v-if="organizations.length" :title="t('c_frame.org_mine')">
                <ul class="frame-list">
                    <li v-for="o in organizations" :key="o.id">
                        <Link :href="'/organizations/' + o.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ o.name }}</span>
                                <span class="frame-row-s">{{ t('c_frame.org_members', { n: o.members }) }}</span>
                            </span>
                            <span v-if="o.manages" class="frame-chip frame-chip--info">{{ t('c_frame.org_manages') }}</span>
                            <Icon name="chevron-right" size="sm" />
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard v-if="requests.length" :title="t('c_frame.org_requests')">
                <ul class="frame-list">
                    <li v-for="o in requests" :key="o.id">
                        <Link :href="'/organizations/' + o.id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span><span class="frame-row-s">{{ t('c_frame.org_waiting') }}</span></span>
                        </Link>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard v-if="roles.length" :title="t('c_frame.org_roles')">
                <ul class="frame-list">
                    <li v-for="r in roles" :key="r" class="frame-row"><span class="frame-row-t">{{ roleWord(r) }}</span></li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_frame.pg_keys')" more="/keys?owner=organization" :more-label="t('c_frame.open')">
                <ul v-if="accounts.length" class="frame-list">
                    <li v-for="row in accounts" :key="row.id">
                        <Link :href="row.href" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ accountName(row, t) }}</span><span class="frame-row-s">{{ row.owner_label }}</span></span>
                            <span class="frame-chip" :class="'frame-chip--' + STATE_LOOK[row.state].tone"><Icon :name="STATE_LOOK[row.state].icon" size="sm" />{{ t('c_frame.state_' + row.state) }}</span>
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="key" :title="t('c_frame.keys_none_owner')" :body="t('c_frame.keys_none_org')" />
            </FrameCard>
        </div>

        <SpacePages space="organizations" />
    </div>
</template>
