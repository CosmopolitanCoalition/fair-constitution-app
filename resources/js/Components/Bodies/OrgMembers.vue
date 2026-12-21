<script setup>
/**
 * Lane body-homes (W-0624): the members of one organization, on its home page. Only a person who
 * belongs to the organization sees the names. Anybody else sees nothing here.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const view = ref(null);

onMounted(async () => {
    try {
        const r = await csrfFetch(`/organizations/${props.organizationId}/members`, { headers: { Accept: 'application/json' } });
        view.value = r.ok ? await r.json() : null;
    } catch { view.value = null; }
});
</script>

<template>
    <FrameCard v-if="view" :title="t('c_personal.bhm_members')" data-section="org-members">
        <p v-if="!view.members.length" class="muted">{{ t('c_personal.bhm_no_members') }}</p>
        <ul v-else class="settings-list">
            <li v-for="m in view.members" :key="m.user_id">
                <img v-if="m.picture" :src="m.picture" alt="" class="org-member-face" width="32" height="32" loading="lazy">
                <strong>{{ m.name }}</strong>
                <span v-if="m.me" class="muted"> · {{ t('c_personal.bhm_you') }}</span>
                <span v-if="m.agent" class="muted"> · {{ t('c_personal.bhm_agent') }}</span>
                <span v-else-if="m.kind" class="muted"> · {{ t('c_personal.bhm_kind_' + m.kind) }}</span>
            </li>
        </ul>
        <p v-if="view.more" class="muted">{{ t('c_personal.bhm_members_more') }}</p>
    </FrameCard>
</template>

<style scoped>
/* Lane R3: rows put the name first and the action at the row end; long words wrap; a wide table scrolls inside itself. */
.org-member-face { inline-size: 2rem; block-size: 2rem; border-radius: 50%; object-fit: cover; vertical-align: middle; margin-inline-end: 0.5rem; }
.org-split { justify-content: space-between; flex-wrap: wrap; }
.org-split > :first-child { min-inline-size: 0; overflow-wrap: anywhere; }
.org-pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.org-scroll { overflow-x: auto; max-inline-size: 100%; }
:deep(.btn), :deep(input:not([type=checkbox]):not([type=radio])), :deep(select) { min-block-size: var(--frame-target, 2.75rem); }
</style>
