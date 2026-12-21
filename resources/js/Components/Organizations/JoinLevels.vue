<script setup>
/**
 * Wave W (W-1099): the levels of an organization as a person who wants to join reads them: the
 * name, the badge, the cost in the words of the organization, and a mark on a level that is
 * locked (W-1098). Shown beside the button to apply for membership. Nothing shows when the
 * organization has no levels.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const levels = ref([]);

onMounted(async () => {
    try {
        const r = await csrfFetch(`/organizations/${props.organizationId}/join-levels`, { headers: { Accept: 'application/json' } });
        levels.value = r.ok ? (await r.json()).levels : [];
    } catch { levels.value = []; }
});
</script>

<template>
    <div v-if="levels.length" class="join-levels" data-section="join-levels">
        <h3 class="join-levels-h">{{ t('c_orgspace.mem_levels_title') }}</h3>
        <ul class="frame-list">
            <li v-for="l in levels" :key="l.id" class="frame-row">
                <Icon v-if="l.badge" :name="l.badge" size="sm" />
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ l.name }}</span>
                    <span v-if="l.cost_text" class="frame-row-s">{{ l.cost_text }}</span>
                </span>
                <span v-if="l.locked" class="frame-chip"><Icon name="lock" size="sm" />{{ t('c_orgspace.mem_level_locked') }}</span>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.join-levels { margin-block: var(--space-3, 0.75rem); }
.join-levels-h { font-size: 1rem; margin: 0 0 var(--space-2, 0.5rem); }
.frame-row-s { overflow-wrap: anywhere; }
</style>
