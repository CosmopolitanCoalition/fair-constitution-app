<script setup>
/**
 * W-1114: the groups and the rooms of an organization. A member sees their groups and the rooms that
 * are for them, and enters a room. An officer makes groups and rooms and says who each room is for.
 */
import { computed, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import OrgPage from '@/Components/Social/OrgPage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import RoomForm from '@/Components/Social/RoomForm.vue';
import GroupMembers from '@/Components/Social/GroupMembers.vue';
import { ask } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';

const props = defineProps({ organization: { type: Object, required: true } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const base = `/organizations/${props.organization.id}`;
const view = ref(null), group = ref({ id: '', name: '', about: '' }), people = ref(''), room = ref(''), ending = ref(''), made = ref(0);
/** The rooms by section, in the order of the box. */
const sections = computed(() => {
    const out = new Map();
    for (const r of view.value?.rooms || []) out.set(r.section || '', [...(out.get(r.section || '') || []), r]);
    return [...out.entries()].map(([name, rooms]) => ({ name, rooms }));
});
const set = (j) => { view.value = { ...view.value, ...j }; ending.value = ''; };
onMounted(() => run(async () => set(await ask(`${base}/groups`))));

const saveGroup = () => run(async () => {
    const g = group.value;
    set(await ask(g.id ? `${base}/groups/${g.id}` : `${base}/groups`, g.id ? 'PUT' : 'POST', { name: g.name, about: g.about || null }));
    group.value = { id: '', name: '', about: '' };
}, t('c_outsocial.saved'));
const dropGroup = (g) => run(async () => set(await ask(`${base}/groups/${g.id}`, 'DELETE')), t('c_outsocial.gr_removed'));
const saveRoom = (r, body) => run(async () => { set(await ask(r ? `${base}/rooms/${r.id}` : `${base}/rooms`, r ? 'PUT' : 'POST', body)); room.value = ''; made.value++; }, r ? t('c_outsocial.saved') : t('c_outsocial.rm_made'));
const closeRoom = (r) => run(async () => set(await ask(`${base}/rooms/${r.id}`, 'DELETE')), t('c_outsocial.rm_closed'));
const enter = (r) => run(async () => { if (!r.in) await ask(`${base}/rooms/${r.id}/enter`, 'POST'); router.visit(r.href); });
const forWhom = (a) => (a.members ? t('c_outsocial.rm_members') : a.officers ? t('c_outsocial.rm_officers') : listText([...a.levels, ...a.groups].map((x) => x.name)));
</script>

<template>
    <OrgPage :organization="organization" :title="t('c_outsocial.gr_title')" :intro="t('c_outsocial.gr_intro', { name: organization.name })">
        <template #actions>
            <Link v-if="view?.manage" :href="`${base}/discord`" class="btn btn--secondary btn--sm">{{ t('c_outsocial.ds_title') }}</Link>
        </template>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="!view && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <p v-if="view && !view.ready">{{ t('c_outsocial.not_ready') }}</p>
        <template v-if="view?.ready">
            <FlowLaunchCards v-if="view.manage" surface="organization.groups-rooms" :subject="`organization:${organization.id}`" :level="2" />
            <section class="frame-card" aria-labelledby="so-rooms">
                <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="message-circle" size="sm" /></span><h2 id="so-rooms">{{ t('c_outsocial.rm_title') }}</h2></div>
                <EmptyState v-if="!view.rooms.length" icon="message-circle" :title="t('c_outsocial.rm_none')" :body="view.manage ? t('c_outsocial.rm_none_officer') : t('c_outsocial.rm_none_member')" />
                <section v-for="s in sections" :key="s.name" :aria-label="s.name || t('c_outsocial.rm_title')">
                    <h3 v-if="s.name">{{ s.name }}</h3>
                    <ul class="frame-list">
                        <li v-for="r in s.rooms" :key="r.id" class="so-room">
                            <div class="frame-row so-wrap"><span class="frame-row-main"><span class="frame-row-t">{{ r.name }}</span><span v-if="r.about" class="frame-row-s">{{ r.about }}</span>
                                <span v-if="r.audience" class="frame-row-s">{{ t('c_outsocial.rm_for', { who: forWhom(r.audience), n: fmt.number(r.members) }) }}</span></span>
                                <span class="frame-row-end">
                                    <Btn variant="primary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.rm_enter_one', { name: r.name })" @click="enter(r)">{{ t('c_outsocial.rm_enter') }}</Btn>
                                    <template v-if="view.manage"><Btn variant="ghost" size="sm" :aria-expanded="room === r.id" :aria-label="t('c_outsocial.change_one', { name: r.name })" @click="room = room === r.id ? '' : r.id">{{ t('c_outsocial.change') }}</Btn>
                                        <Btn v-if="ending !== r.id" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.rm_close_one', { name: r.name })" @click="ending = r.id">{{ t('c_outsocial.rm_close') }}</Btn>
                                        <Btn v-else variant="danger" size="sm" :disabled="busy" @click="closeRoom(r)">{{ t('c_outsocial.rm_close_do') }}</Btn></template>
                                </span></div>
                            <RoomForm v-if="room === r.id" :room="r" :levels="view.levels" :groups="view.groups" :busy="busy" @save="saveRoom(r, $event)" @close="room = ''" />
                        </li>
                    </ul>
                </section>
                <details v-if="view.manage"><summary>{{ t('c_outsocial.rm_new') }}</summary><RoomForm :key="made" :levels="view.levels" :groups="view.groups" :busy="busy" @save="saveRoom(null, $event)" /></details>
            </section>

            <section class="frame-card" aria-labelledby="so-groups">
                <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="so-groups">{{ view.manage ? t('c_outsocial.gr_all') : t('c_outsocial.gr_mine') }}</h2></div>
                <p v-if="!view.groups.length" class="muted">{{ view.manage ? t('c_outsocial.gr_none_officer') : t('c_outsocial.gr_none_member') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="g in view.groups" :key="g.id" class="so-room">
                        <div class="frame-row so-wrap"><span class="frame-row-main"><span class="frame-row-t">{{ g.name }}</span><span v-if="g.about" class="frame-row-s">{{ g.about }}</span></span>
                            <span class="frame-row-end"><span v-if="g.mine" class="frame-chip frame-chip--ok">{{ t('c_outsocial.gr_you') }}</span>
                                <template v-if="view.manage"><span class="frame-chip frame-chip--muted">{{ t('c_outsocial.gr_count', { n: fmt.number(g.members) }) }}</span>
                                    <Btn variant="secondary" size="sm" :aria-expanded="people === g.id" :aria-label="t('c_outsocial.gr_people', { name: g.name })" @click="people = people === g.id ? '' : g.id">{{ t('c_outsocial.gr_who') }}</Btn>
                                    <Btn variant="ghost" size="sm" :aria-label="t('c_outsocial.change_one', { name: g.name })" @click="group = { id: g.id, name: g.name, about: g.about || '' }">{{ t('c_outsocial.change') }}</Btn>
                                    <Btn v-if="ending !== g.id" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.gr_drop_one', { name: g.name })" @click="ending = g.id">{{ t('c_outsocial.remove') }}</Btn>
                                    <Btn v-else variant="danger" size="sm" :disabled="busy" @click="dropGroup(g)">{{ t('c_outsocial.gr_drop_do') }}</Btn></template></span></div>
                        <GroupMembers v-if="people === g.id" :organization="organization.id" :group="g" @changed="set" />
                    </li>
                </ul>
                <form v-if="view.manage" class="me-form" @submit.prevent="saveGroup">
                    <h3>{{ group.id ? t('c_outsocial.gr_change') : t('c_outsocial.gr_new') }}</h3>
                    <Field :label="t('c_outsocial.gr_name')"><template #control="{ id }"><input :id="id" v-model="group.name" class="field-input" required maxlength="60"></template></Field>
                    <Field :label="t('c_outsocial.gr_about')"><template #control="{ id }"><input :id="id" v-model="group.about" class="field-input" maxlength="300"></template></Field>
                    <div class="frame-card-foot"><Btn type="submit" variant="secondary" :disabled="busy">{{ group.id ? t('c_outsocial.save') : t('c_outsocial.gr_make') }}</Btn>
                        <Btn v-if="group.id" variant="ghost" @click="group = { id: '', name: '', about: '' }">{{ t('c_outsocial.close') }}</Btn></div>
                </form>
            </section>
        </template>
    </OrgPage>
</template>

<style scoped>
.so-wrap { flex-wrap: wrap; }
.so-wrap .frame-row-main { flex: 1 1 14rem; }
.so-room { display: grid; gap: var(--space-2); min-inline-size: 0; }
h3 { font-size: var(--text-base); margin: var(--space-3) 0 0; }
summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; }
</style>
