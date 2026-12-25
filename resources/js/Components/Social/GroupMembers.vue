<script setup>
/** W-1114: the people of one group of an organization, for an officer: who is in it, and who comes in. */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';

const props = defineProps({ organization: { type: String, required: true }, group: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const { busy, error, notice, problems, run } = useSocialPage();
const base = `/organizations/${props.organization}`;
const list = ref(null), q = ref(''), found = ref(null);
const inside = computed(() => new Set((list.value?.members || []).map((m) => m.user_id)));
const load = async () => { list.value = await ask(`${base}/groups/${props.group.id}/members`); };
onMounted(() => run(load));
const find = () => run(async () => { found.value = await ask(withQuery(`${base}/level-members`, { q: q.value })); });
const put = (m, method) => run(async () => { emit('changed', await ask(`${base}/groups/${props.group.id}/members/${m.user_id}`, method)); await load(); });
</script>

<template>
    <div class="so-members">
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="list && !list.members.length" class="muted">{{ t('c_outsocial.gr_empty') }}</p>
        <ul v-if="list" class="frame-list" :aria-label="t('c_outsocial.gr_people', { name: group.name })">
            <li v-for="m in list.members" :key="m.user_id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ m.name }}</span><span v-if="m.by === 'discord'" class="frame-row-s">{{ t('c_outsocial.gr_by_discord') }}</span></span>
                <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.gr_take_one', { name: m.name })" @click="put(m, 'DELETE')">{{ t('c_outsocial.remove') }}</Btn></span></li>
        </ul>
        <p v-if="list?.more" class="muted">{{ t('c_outsocial.gr_more') }}</p>
        <form class="me-form" @submit.prevent="find">
            <Field :label="t('c_outsocial.gr_find')"><template #control="{ id }"><input :id="id" v-model="q" type="search" class="field-input" maxlength="80"></template></Field>
            <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_outsocial.find') }}</Btn></div>
        </form>
        <ul v-if="found" class="frame-list" :aria-label="t('c_outsocial.gr_found')">
            <li v-for="m in found.members" :key="m.user_id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ m.name }}</span></span>
                <span class="frame-row-end"><span v-if="inside.has(m.user_id)" class="frame-chip frame-chip--muted">{{ t('c_outsocial.gr_in') }}</span>
                    <Btn v-else variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.gr_add_one', { name: m.name })" @click="put(m, 'PUT')">{{ t('c_outsocial.gr_add') }}</Btn></span></li>
            <li v-if="!found.members.length" class="muted">{{ t('c_outsocial.gr_none_found') }}</li>
        </ul>
    </div>
</template>

<style scoped>
.so-members { display: grid; gap: var(--space-3); padding-inline-start: var(--space-3); border-inline-start: 3px solid var(--gov-border); min-inline-size: 0; }
</style>
