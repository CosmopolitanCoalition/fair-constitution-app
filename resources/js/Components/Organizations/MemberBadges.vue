<script setup>
/**
 * Wave W (W-1097, W-1103): on the profile of a person, the picture of the account and the badges
 * of the membership levels the person holds. The node gives a reader only the badges of the
 * organizations the reader belongs to, and the picture only to a reader who is signed in.
 */
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ personId: { type: String, required: true }, name: { type: String, default: '' } });
const { t } = useI18n();
const picture = ref(null);
const badges = ref([]);

async function load() {
    try {
        const r = await csrfFetch(`/people/card?who=${encodeURIComponent(props.personId)}`, { headers: { Accept: 'application/json' } });
        const j = r.ok ? await r.json() : {};
        picture.value = j.picture || null;
        badges.value = Array.isArray(j.badges) ? j.badges : [];
    } catch { picture.value = null; badges.value = []; }
}
onMounted(load);
watch(() => props.personId, load);
</script>

<template>
    <div v-if="picture || badges.length" class="member-badges" data-section="member-badges">
        <img v-if="picture" :src="picture" :alt="t('c_orgspace.acp_alt', { name })" class="member-face" width="96" height="96" loading="lazy">
        <ul v-if="badges.length" class="member-badge-list" :aria-label="t('c_orgspace.mem_badges')">
            <li v-for="b in badges" :key="b.organization_id" class="frame-chip frame-chip--info">
                <Icon :name="b.badge" size="sm" />{{ t('c_orgspace.mem_badge_of', { level: b.level, name: b.organization }) }}
            </li>
        </ul>
    </div>
</template>

<style scoped>
.member-badges { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3, 0.75rem); margin-block: var(--space-3, 0.75rem); }
.member-face { inline-size: 6rem; block-size: 6rem; border-radius: 50%; object-fit: cover; }
.member-badge-list { display: flex; flex-wrap: wrap; gap: var(--space-2, 0.5rem); list-style: none; margin: 0; padding: 0; }
</style>
