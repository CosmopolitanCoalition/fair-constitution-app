<script setup>
/**
 * Frame/AccountsKeys — Accounts and keys (lane F1, GET /keys). One row for each outside account
 * and key, with its owner (me, household, organization, this box), its state and the link to
 * its own setup page. This page never shows a key or a password, and has no key field: a key is
 * typed on the setup page of its account. The rows come from App\Services\Frame\AccountsAndKeys.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { OWNERS, OWNER_ICON, OWNER_SPACE, STATE_LOOK, accountDetail, accountName, countRows, filterRows } from '@/lib/accountsKeys.js';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    filter: { type: String, default: 'all' },
    is_owner: { type: Boolean, default: false },
    addable: { type: Array, default: () => [] },
});
const { t } = useI18n({ useScope: 'global' });

const owner = ref(props.filter);
watch(() => props.filter, (f) => { owner.value = f; });
const owners = computed(() => ['all', ...OWNERS.filter((o) => o !== 'box' || props.is_owner)]);
const counts = computed(() => countRows(props.rows));
const shown = computed(() => filterRows(props.rows, owner.value));
const space = computed(() => (owner.value === 'all' ? 'me' : OWNER_SPACE[owner.value]));

function pick(o) {
    owner.value = o;
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        if (o === 'all') url.searchParams.delete('owner'); else url.searchParams.set('owner', o);
        window.history.replaceState(window.history.state, '', url);
    }
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead :space="space" :title="t('c_frame.pg_keys')" :intro="t('c_frame.keys_intro')" />

        <p v-if="counts.needs > 0" class="frame-notice" role="status">
            <Icon name="alert-triangle" size="sm" />
            <span>{{ t('c_frame.keys_needs', { n: counts.needs }) }}</span>
        </p>

        <div class="frame-filters" role="group" :aria-label="t('c_frame.keys_filter')">
            <button v-for="o in owners" :key="o" type="button" class="frame-fchip" :class="o === 'all' ? '' : 'sp-' + OWNER_SPACE[o]"
                    :aria-pressed="owner === o" @click="pick(o)">
                <span v-if="o !== 'all'" class="frame-mk" aria-hidden="true"><Icon :name="OWNER_ICON[o]" size="sm" /></span>
                <span>{{ t('c_frame.owner_' + o) }} ({{ counts[o] }})</span>
            </button>
        </div>

        <FrameCard :title="t('c_frame.keys_list')">
            <ul v-if="shown.length" class="frame-list">
                <li v-for="row in shown" :key="row.id">
                    <Link :href="row.href" class="frame-row">
                        <span class="frame-owner" :class="'sp-' + OWNER_SPACE[row.owner]">
                            <span class="frame-mk" aria-hidden="true"><Icon :name="OWNER_ICON[row.owner]" size="sm" /></span>
                        </span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ accountName(row, t) }}</span>
                            <span class="frame-row-s">
                                {{ row.owner === 'box' ? t('c_frame.owner_box') : row.owner_label }}<template v-if="accountDetail(row, t)"> · {{ accountDetail(row, t) }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + STATE_LOOK[row.state].tone">
                                <Icon :name="STATE_LOOK[row.state].icon" size="sm" />{{ t('c_frame.state_' + row.state) }}
                            </span>
                            <Icon name="chevron-right" size="sm" />
                        </span>
                    </Link>
                </li>
            </ul>
            <EmptyState v-else icon="key" :title="t('c_frame.keys_empty')" :body="t('c_frame.keys_empty_body')" />
        </FrameCard>

        <FrameCard :title="t('c_frame.keys_add')">
            <p class="frame-row-s">{{ t('c_frame.keys_add_body') }}</p>
            <ul class="frame-list">
                <li v-for="p in addable" :key="p.id">
                    <Link :href="p.href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ p.name }}</span>
                            <span v-if="p.does" class="frame-row-s">{{ p.does }}</span>
                        </span>
                        <Icon name="plus" size="sm" />
                    </Link>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>
