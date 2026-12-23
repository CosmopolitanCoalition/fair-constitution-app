<script setup>
/**
 * Wave W (W-1099): the levels of an organization as a person who wants to join reads them: the
 * name, the badge, the cost in the words of the organization, and a mark on a level that is
 * locked (W-1098). Shown beside the button to apply for membership. Nothing shows when the
 * organization has no levels.
 *
 * W-1104: a level with a price shows it, as this person pays it. `choose` lets the person pick the
 * level they ask for (v-model). A member pays their dues here.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

import LevelDues from '@/Components/Organizations/LevelDues.vue';
import { levelPrice } from '@/lib/levelPrice';

const props = defineProps({ organizationId: { type: String, required: true }, choose: { type: Boolean, default: false }, member: { type: Boolean, default: false }, modelValue: { type: String, default: '' } });
const emit = defineEmits(['update:modelValue']);
const prices = ref({});
const { t } = useI18n();
const levels = ref([]);

onMounted(async () => {
    try {
        const r = await csrfFetch(`/organizations/${props.organizationId}/join-levels`, { headers: { Accept: 'application/json' } });
        levels.value = r.ok ? (await r.json()).levels : [];
    } catch { levels.value = []; }
    if (!levels.value.length) return;
    try {
        const r = await csrfFetch(`/organizations/${props.organizationId}/level-dues`, { headers: { Accept: 'application/json' } });
        prices.value = r.ok ? (await r.json()).prices : {};
    } catch { prices.value = {}; }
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
                    <span v-if="prices[l.id]" class="frame-row-s">{{ levelPrice(t, prices[l.id]) }}</span>
                    <span v-if="l.cost_text" class="frame-row-s">{{ l.cost_text }}</span>
                </span>
                <span v-if="l.locked" class="frame-chip"><Icon name="lock" size="sm" />{{ t('c_orgspace.mem_level_locked') }}</span>
            </li>
        </ul>
        <Field v-if="choose" :label="t('c_orgspace.mem_join_level')" :hint="t('c_orgspace.mem_join_level_hint')">
            <template #control="{ id }"><select :id="id" :value="modelValue" class="select" @change="emit('update:modelValue', $event.target.value)">
                <option value="">{{ t('c_orgspace.mem_join_no_level') }}</option>
                <option v-for="l in levels.filter((x) => !x.locked)" :key="l.id" :value="l.id">{{ l.name }}</option>
            </select></template>
        </Field>
        <LevelDues v-if="member" :organization-id="organizationId" />
    </div>
</template>

<style scoped>
.join-levels { margin-block: var(--space-3, 0.75rem); }
.join-levels-h { font-size: 1rem; margin: 0 0 var(--space-2, 0.5rem); }
.frame-row-s { overflow-wrap: anywhere; }
</style>
