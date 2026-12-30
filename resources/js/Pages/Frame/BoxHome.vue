<script setup>
/**
 * Frame/BoxHome — the This box space home (lane F1, GET /spaces/box).
 * The box: its name, its setup, its parts, the people on it, the boxes linked to it, its
 * storage and its backups. Every person reads this page. Only the owner of the box changes
 * it, on the pages it links to; for any other person the page says so.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SpacePages from '@/Components/Frame/SpacePages.vue';
import { backupWhen, initialsOf, peerState } from '@/lib/spaces.js';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({
    is_owner: { type: Boolean, default: false },
    box: { type: Object, default: () => ({ name: '' }) },
    /** Lane F2: the box setup count ({ closed, total, done }) from the one owner, SetupProgress. Null for a person who is not the owner. */
    setup: { type: Object, default: null },
    storage: { type: Object, default: null },
    people: { type: Object, default: () => ({ count: 0, list: [] }) },
    peers: { type: Array, default: () => [] },
    parts: { type: Array, default: () => [] },
    backups: { type: Object, default: null },
});
const { t } = useI18n({ useScope: 'global' });
const gb = (n) => fixedText(n / 1e9, n >= 1e11 ? 0 : 1);
const usedPct = computed(() => (props.storage ? Math.round(((props.storage.total - props.storage.free) / props.storage.total) * 100) : 0));
const backupLine = computed(() => {
    const b = props.backups;
    if (!b) return '';
    if (!b.people && !b.files) return t('c_frame.box_backup_none');
    // One sentence for each kind of copy, each made with named arguments.
    const part = (kind) => {
        if (!b[kind]) return t('c_frame.box_backup_' + kind + '_off');
        const [key, args] = backupWhen(b[kind]);
        return t('c_frame.box_backup_' + kind, { when: t(key, args) });
    };
    return part('people') + ' ' + part('files');
});
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="box" :title="box.name || t('c_frame.space_box')" :intro="is_owner ? t('c_frame.box_intro_owner') : t('c_frame.box_intro_reader')">
            <Link v-if="is_owner" href="/node/controls" class="btn btn--ghost btn--sm">{{ t('c_personal.bxc_login_title') }}</Link>
            <Link v-if="is_owner" href="/settings?group=box" class="btn btn--ghost btn--sm">{{ t('c_frame.pg_box_settings') }}</Link>
        </SpaceHead>

        <div class="frame-grid">
            <FrameCard :title="t('c_frame.pg_box_setup')" more="/spaces/box/setup" :more-label="t('c_frame.open')">
                <template v-if="setup">
                    <p class="frame-row-t">
                        <span class="frame-chip" :class="setup.done ? 'frame-chip--ok' : 'frame-chip--warn'">
                            <Icon :name="setup.done ? 'check' : 'list-checks'" size="sm" />{{ setup.done ? t('c_frame.setup_box_done') : t('c_frame.setup_box_open') }}
                        </span>
                    </p>
                    <div class="frame-bar" :class="{ 'frame-bar--ok': setup.done }" role="progressbar" aria-valuemin="0" :aria-valuemax="setup.total" :aria-valuenow="setup.closed"
                         :aria-label="t('c_frame.setup_count', { done: setup.closed, total: setup.total })">
                        <span :style="{ inlineSize: (setup.total ? Math.round((setup.closed / setup.total) * 100) : 0) + '%' }"></span>
                    </div>
                    <p class="frame-row-s">{{ t('c_frame.setup_count', { done: setup.closed, total: setup.total }) }}</p>
                </template>
                <p v-else class="frame-row-s">{{ t('c_frame.setup_box_owner_only') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_frame.box_storage')">
                <template v-if="storage">
                    <p class="frame-big" data-no-i18n>{{ gb(storage.free) }} GB</p>
                    <p class="frame-row-s">{{ t('c_frame.box_storage_free', { total: gb(storage.total) }) }}</p>
                    <div class="frame-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="usedPct" :aria-label="t('c_frame.box_storage_used', { pct: usedPct })">
                        <span :style="{ inlineSize: usedPct + '%' }"></span>
                    </div>
                </template>
                <EmptyState v-else icon="info" :title="t('c_frame.box_storage_unknown')" />
                <p v-if="backupLine" class="frame-row-s">{{ backupLine }}</p>
            </FrameCard>

            <FrameCard :title="t('c_frame.box_people', { n: people.count })" :more="is_owner ? '/node/people' : ''" :more-label="t('c_frame.open')">
                <ul v-if="people.list.length" class="frame-list">
                    <li v-for="p in people.list" :key="p.id" class="frame-row">
                        <span class="avatar" aria-hidden="true">{{ initialsOf(p.name) }}</span>
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span></span>
                        <span v-if="p.owner" class="frame-chip frame-chip--info">{{ t('c_frame.box_owner') }}</span>
                    </li>
                </ul>
                <p v-else class="frame-row-s">{{ is_owner ? t('c_frame.box_people_none') : t('c_frame.box_people_owner_only') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_frame.box_linked')" more="/settings/boxes" :more-label="t('c_frame.open')">
                <ul v-if="peers.length" class="frame-list">
                    <li v-for="p in peers" :key="p.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ p.name || t('c_frame.box_unnamed') }}</span></span>
                        <span class="frame-chip" :class="'frame-chip--' + peerState(p.status).tone">
                            <Icon :name="peerState(p.status).icon" size="sm" />{{ t(peerState(p.status).key) }}
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="globe" :title="t('c_frame.box_linked_none')" :body="t('c_frame.box_linked_none_body')" />
            </FrameCard>

            <FrameCard :title="t('c_frame.box_parts')" :more="is_owner ? '/settings/runs-where' : ''" :more-label="t('c_frame.open')">
                <ul class="frame-list">
                    <li v-for="k in parts" :key="k" class="frame-row"><span class="frame-row-t">{{ t('c_frame.box_part_' + k) }}</span><Icon name="check" size="sm" /></li>
                </ul>
            </FrameCard>
        </div>

        <SpacePages space="box" />
    </div>
</template>
