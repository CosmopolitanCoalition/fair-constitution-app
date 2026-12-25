<script setup>
/**
 * Jurisdictions/AssistantRecord (W-1113): the public record of the assistants of one community.
 * Anyone reads it, with or without an account. Nothing is written here: a person who may talk goes on
 * to the page of the assistants. A sensitive matter shows that it exists and nothing else.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n({ useScope: 'global' });
const fmt = useLocaleFormat();
const props = defineProps({
    place: { type: Object, required: true },
    /** [{ id, name, subject, directive }] */
    assistants: { type: Array, default: () => [] },
    /** The chosen assistant with its conversations: [{ id, readable, title, updated_at }]. */
    open: { type: Object, default: null },
    /** The chosen conversation: { id, title, older, newest, messages: [{ id, role, text, speaker, at }] }. */
    conversation: { type: Object, default: null },
});
const to = (query = {}) => {
    const q = new URLSearchParams(query).toString();
    return `/jurisdictions/${encodeURIComponent(props.place.slug)}/assistants${q ? `?${q}` : ''}`;
};
const when = (v, options) => fmt.dateTime(parseTs(v), options);
</script>

<template>
    <CivicPage :title="t('c_assistants.record_title', { name: place.name })" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_assistants.record_intro') }}</template>
        <template #actions>
            <Link :href="`/workspace/jarvis?owner_kind=community&owner_id=${place.id}`" class="btn btn--secondary"><Icon name="sparkles" size="sm" />{{ t('c_assistants.record_talk') }}</Link>
        </template>

        <FrameCard :title="t('c_assistants.title')">
            <EmptyState v-if="!assistants.length" icon="info" :title="t('c_assistants.none_owner')" />
            <ul v-else class="frame-list">
                <li v-for="a in assistants" :key="a.id" class="frame-row">
                    <Link :href="to({ assistant: a.id })" class="frame-row-main" :aria-current="open && open.id === a.id ? 'true' : undefined">
                        <span class="frame-row-t">{{ a.name }}</span><span class="frame-row-s">{{ a.subject || '' }}</span>
                    </Link>
                </li>
            </ul>
        </FrameCard>

        <FrameCard v-if="open" :title="open.name">
            <p v-if="open.directive" class="rec-text"><strong>{{ t('c_assistants.directive') }}:</strong> {{ open.directive }}</p>
            <EmptyState v-if="!open.conversations.length" icon="info" :title="t('c_assistants.record_none')" />
            <ul v-else class="frame-list" :aria-label="t('c_assistants.record_conversations')">
                <li v-for="c in open.conversations" :key="c.id" class="frame-row">
                    <Link v-if="c.readable" :href="to({ assistant: open.id, conversation: c.id })" class="frame-row-main" :aria-current="conversation && conversation.id === c.id ? 'true' : undefined">
                        <span class="frame-row-t">{{ c.title }}</span><span class="frame-row-s">{{ when(c.updated_at, { dateStyle: 'medium' }) }}</span>
                    </Link>
                    <span v-else class="frame-row-main"><span class="frame-row-t"><Icon name="lock" size="sm" /> {{ t('c_assistants.tag_sensitive') }}</span><span class="frame-row-s">{{ t('c_assistants.record_hidden') }}</span></span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard v-if="conversation" :title="conversation.title">
            <p v-if="conversation.older"><Link :href="to({ assistant: open.id, conversation: conversation.id, before: conversation.messages[0].id })" class="btn btn--secondary">{{ t('c_assistants.older') }}</Link></p>
            <p v-if="!conversation.messages.length">{{ t('c_assistants.record_empty') }}</p>
            <ol class="rec-log">
                <li v-for="m in conversation.messages" :key="m.id">
                    <p class="civ-note">{{ m.role === 'user' ? m.speaker || t('c_assistants.record_person') : open.name }} · {{ when(m.at, { dateStyle: 'medium', timeStyle: 'short' }) }}</p>
                    <p class="rec-text">{{ m.text }}</p>
                </li>
            </ol>
            <p v-if="!conversation.newest"><Link :href="to({ assistant: open.id, conversation: conversation.id })" class="btn btn--secondary">{{ t('c_assistants.record_newest') }}</Link></p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.rec-log { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); max-inline-size: 60rem; }
.rec-log li { border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-2); }
.rec-log p { margin: 0; }
.rec-text { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
