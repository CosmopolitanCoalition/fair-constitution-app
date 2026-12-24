<script setup>
/**
 * The task lists of a person, of the household and of the organizations (W-1109). One list opens
 * on its own page. A list with letters before its numbers gives each task a number.
 */
import { computed, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { wapi } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';

const props = defineProps({
    /** The households and organizations the person can make a list for: [{ type, id, name }]. */
    owners: { type: Array, default: () => [] },
});
const { t } = useI18n();
const lists = ref([]), loaded = ref(false), busy = ref(false), error = ref('');
const form = ref({ name: '', owner: '', prefix: '' });

const load = async () => { lists.value = (await wapi('/projects')).data; loaded.value = true; };
async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
onMounted(() => run(load));
useChangeFeed(['task'], () => { if (!busy.value) load().catch(() => {}); });

const ofOwner = l => (l.organization_id ? 'organization' : l.household_id ? 'household' : 'mine');
const groups = computed(() => [['mine', 'user', 'sp-me'], ['household', 'home', 'sp-household'], ['organization', 'building', 'sp-organizations']]
    .map(([key, icon, space]) => ({ key, icon, space, rows: lists.value.filter(l => ofOwner(l) === key) }))
    .filter(g => g.key === 'mine' || g.rows.length));
const ownerName = l => props.owners.find(o => o.id === (l.organization_id || l.household_id))?.name || '';

const make = () => run(async () => {
    const [type, id] = form.value.owner.split(':');
    const made = (await wapi('/projects', 'POST', {
        name: form.value.name, ...(form.value.prefix.trim() ? { number_prefix: form.value.prefix.trim() } : {}), ...(type ? { [`${type}_id`]: id } : {}),
    })).data;
    router.visit(`/workspace/tasks/lists/${made.id}`);
});
</script>

<template>
    <MePage page="workspace-task-lists">
        <template #intro>{{ t('c_worklist.intro') }}</template>
        <template #actions>
            <a href="#wl-make" class="btn btn--primary btn--sm car-hide"><Icon name="plus" size="sm" />{{ t('c_worklist.make') }}</a>
            <Link href="/workspace/tasks/import" class="btn btn--ghost btn--sm car-hide"><Icon name="folder" size="sm" />{{ t('c_worklist.import') }}</Link>
            <Link href="/workspace/tasks" class="btn btn--ghost btn--sm">{{ t('c_worklist.back_tasks') }}</Link>
        </template>

        <p v-if="!loaded && !error" class="muted" role="status">{{ t('c_worklist.loading') }}</p>
        <div v-if="loaded" class="frame-grid">
            <section v-for="g in groups" :key="g.key" class="frame-card" :aria-labelledby="`wl-${g.key}`">
                <div class="frame-card-head"><span class="frame-mk" :class="g.space" aria-hidden="true"><Icon :name="g.icon" size="sm" /></span><h2 :id="`wl-${g.key}`">{{ t(`c_worklist.${g.key}`) }}</h2></div>
                <EmptyState v-if="!g.rows.length" icon="list-checks" :title="t('c_worklist.none')" :body="t('c_worklist.none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="l in g.rows" :key="l.id">
                        <Link :href="`/workspace/tasks/lists/${l.id}`" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ l.name }}</span><span v-if="ownerName(l)" class="frame-row-s">{{ ownerName(l) }}</span></span>
                            <span class="frame-row-end">
                                <span v-if="l.number_prefix" class="frame-chip"><Icon name="list-checks" size="sm" />{{ t('c_worklist.numbered') }}</span>
                                <span v-if="l.can_change === false" class="frame-chip frame-chip--muted">{{ t('c_worklist.read_only') }}</span>
                                <Icon name="chevron-right" size="sm" class="wl-turn" aria-hidden="true" />
                            </span>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
        <FlowLaunchCards v-if="loaded && !lists.length" surface="me.worklists.empty" />

        <section class="frame-card car-hide" aria-labelledby="wl-make">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="wl-make">{{ t('c_worklist.make') }}</h2></div>
            <form class="me-form" @submit.prevent="make">
                <Field :label="t('c_worklist.name')">
                    <template #control="{ id }"><input :id="id" v-model="form.name" class="field-input" required maxlength="120"></template>
                </Field>
                <div class="me-form-pair">
                    <Field v-if="owners.length" :label="t('c_worklist.owner')">
                        <template #control="{ id }"><select :id="id" v-model="form.owner" class="select">
                            <option value="">{{ t('c_worklist.owner_me') }}</option>
                            <option v-for="o in owners" :key="o.id" :value="`${o.type}:${o.id}`">{{ o.name }}</option>
                        </select></template>
                    </Field>
                    <Field :label="t('c_worklist.prefix')" :hint="t('c_worklist.prefix_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="form.prefix" class="field-input" maxlength="16" :aria-describedby="describedBy"></template>
                    </Field>
                </div>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_worklist.make_do') }}</Btn></div>
            </form>
        </section>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
[dir='rtl'] .wl-turn { transform: scaleX(-1); }
</style>
