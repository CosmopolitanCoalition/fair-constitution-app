<script setup>
/**
 * Frame/HouseholdHome — the Household space home (lane F1, GET /spaces/household).
 * The person's household: its people, its rooms and its accounts, read from the household
 * tables. No room, person or place is made up: an empty household shows the step that fills it.
 * W-0831: the home also shows what the household shares (the coming events of its calendars, the
 * open tasks of its lists and its notes, read by Bodies/BodyAgenda) and links its files.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
import BodyAgenda from '@/Components/Bodies/BodyAgenda.vue';
import { STATE_LOOK, accountName } from '@/lib/accountsKeys.js';

defineProps({
    households: { type: Array, default: () => [] },
    current: { type: Object, default: null },
    people: { type: Array, default: () => [] },
    rooms: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
});
const { t } = useI18n({ useScope: 'global' });
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="household" :title="current ? current.name : t('c_frame.hh_title')"
                   :intro="current ? t('c_frame.hh_intro', { role: t('c_frame.hh_role_' + current.role) }) : t('c_frame.hh_intro_none')">
            <Link v-if="households.length > 1" href="/household" class="btn btn--ghost btn--sm">{{ t('c_frame.hh_switch') }}</Link>
        </SpaceHead>

        <EmptyState v-if="!current" icon="home" :title="t('c_frame.hh_none')" :body="t('c_frame.hh_none_body')">
            <Link href="/household" class="btn btn--primary btn--sm">{{ t('c_frame.hh_make') }}</Link>
        </EmptyState>

        <div v-else class="frame-grid">
            <FrameCard :title="t('c_frame.hh_people')" more="/household" :more-label="t('c_frame.open')">
                <ul v-if="people.length" class="frame-list">
                    <li v-for="p in people" :key="p.id" class="frame-row">
                        <span class="avatar" aria-hidden="true">{{ p.name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ p.name }}</span>
                            <span class="frame-row-s">{{ t('c_frame.hh_role_' + p.role) }}</span>
                        </span>
                        <span v-if="p.status === 'invited'" class="frame-chip frame-chip--info">{{ t('c_frame.hh_invited') }}</span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_frame.hh_rooms')" more="/household#rooms" :more-label="t('c_frame.open')">
                <ul v-if="rooms.length" class="frame-list">
                    <li v-for="r in rooms" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.name }}</span>
                            <span class="frame-row-s">{{ t('c_frame.hh_room_devices', { n: r.devices }) }}<template v-if="r.quiet"> · {{ t('c_frame.hh_quiet', { hours: r.quiet }) }}</template></span>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="home" :title="t('c_frame.hh_rooms_none')" :body="t('c_frame.hh_rooms_none_body')">
                    <Link href="/household#rooms" class="btn btn--ghost btn--sm">{{ t('c_frame.hh_rooms_add') }}</Link>
                </EmptyState>
            </FrameCard>

            <FrameCard :title="t('c_frame.hh_shared')" more="/household#shared" :more-label="t('c_frame.open')" data-section="household-shared">
                <BodyAgenda :key="current.id" :src="`/household/${current.id}/home`" />
                <Link href="/household#shared" class="frame-row" data-row="household-files">
                    <Icon name="folder" size="sm" />
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_frame.hh_files') }}</span>
                        <span class="frame-row-s">{{ t('c_frame.hh_files_note') }}</span>
                    </span>
                </Link>
            </FrameCard>

            <FrameCard :title="t('c_frame.pg_keys')" more="/keys?owner=household" :more-label="t('c_frame.open')">
                <ul v-if="accounts.length" class="frame-list">
                    <li v-for="row in accounts" :key="row.id">
                        <Link :href="row.href" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ accountName(row, t) }}</span></span>
                            <span class="frame-chip" :class="'frame-chip--' + STATE_LOOK[row.state].tone"><Icon :name="STATE_LOOK[row.state].icon" size="sm" />{{ t('c_frame.state_' + row.state) }}</span>
                        </Link>
                    </li>
                </ul>
                <EmptyState v-else icon="key" :title="t('c_frame.keys_none_owner')" :body="t('c_frame.keys_none_household')" />
            </FrameCard>
        </div>

        <SpacePages space="household" />
    </div>
</template>
