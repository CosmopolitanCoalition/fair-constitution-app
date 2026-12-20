<script setup>
/**
 * Legislature/SessionArchive: every session of one legislature, newest first, read-only.
 * W-0833: the page sits in the community page kit (CivicPage head, FrameCard, frame rows).
 */
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import { areaWord } from '@/lib/areaWords.js';
import LegislatureWorkspaceNav from '@/Components/Legislature/LegislatureWorkspaceNav.vue';
import ArchivePager from '@/Components/Legislature/ArchivePager.vue';
defineOptions({ layout: AppShellV2 });
defineProps({ legislature: Object, workspace: Object, sessions: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const date = value => value ? localeFmt.dateTime(new Date(value)) : t('c_legislature_workspace.session_archive.not_scheduled', 'Not scheduled');
</script>

<template>
    <CivicPage :title="t('c_legislature_workspace.session_archive.title', 'Session archive')" :area="areaWord('legislature', t)">
        <template #intro>{{ legislature.name }} · {{ t('c_legislature_workspace.session_archive.summary', 'agendas, attendance, motions and published records.') }}</template>
        <template #actions>
            <Link :href="workspace.session" class="btn btn--ghost btn--sm">{{ t('c_legislature_workspace.session_archive.current_workspace', 'Current session workspace') }}</Link>
        </template>

        <LegislatureWorkspaceNav :workspace="workspace" active="session" />
        <FrameCard :title="t('c_legislature_workspace.session_archive.sessions_label', 'Sessions')">
            <p v-if="!sessions.data.length" class="civ-note">{{ t('c_legislature_workspace.session_archive.none', 'No sessions have been recorded for this legislature.') }}</p>
            <ul v-else class="frame-list">
                <li v-for="session in sessions.data" :key="session.id">
                    <Link :href="session.href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_legislature_workspace.session_archive.session', 'Session') }} {{ session.number }}</span>
                            <span class="frame-row-s">{{ date(session.date) }} · {{ session.status.replaceAll('_', ' ') }}</span>
                        </span>
                    </Link>
                </li>
            </ul>
            <ArchivePager :page="sessions" :label="t('c_legislature_workspace.session_archive.pager_label', 'Session archive pages')" />
        </FrameCard>
    </CivicPage>
</template>
