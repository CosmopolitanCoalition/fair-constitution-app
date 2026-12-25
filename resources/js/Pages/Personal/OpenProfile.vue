<script setup>
/**
 * W-1114: the open profile. A person, or an organization, can be followed from open social networks
 * such as Mastodon. It is off until the owner switches it on. Only public posts leave the box.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import OwnerSelect from '@/Components/Social/OwnerSelect.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import { ask, withQuery } from '@/lib/socialPages.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const BASE = '/settings/open-social';
const props = defineProps({ owners: { type: Array, default: () => [] }, owner: { type: String, default: 'me' } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const owner = ref(props.owner), view = ref(null), stopping = ref(false), block = ref('');
const form = ref({ handle: '', about: '', approve: true, choose: true, picture: false, earlier: false });
const people = ref({ asked: null, on: null }), page = ref({ asked: 1, on: 1 });
const name = computed(() => (view.value?.host && form.value.handle ? `${form.value.handle.trim()}@${view.value.host}` : ''));

function show(j) {
    view.value = j;
    stopping.value = false;
    if (j.on) form.value = { ...form.value, about: j.about || '', approve: j.approve, choose: j.choose, picture: j.picture };
    else form.value.handle = form.value.handle || j.suggestion || '';
}
const readPeople = async (state) => {
    if (!view.value?.on) { people.value = { asked: null, on: null }; return; }
    people.value[state] = await ask(withQuery(`${BASE}/followers`, { owner: owner.value, state, page: page.value[state] }));
};
const everybody = () => Promise.all([readPeople('asked'), readPeople('on')]);
const load = () => run(async () => { form.value.handle = ''; page.value = { asked: 1, on: 1 }; show(await ask(withQuery(`${BASE}/data`, { owner: owner.value }))); await everybody(); });
onMounted(load);

const settings = () => ({ owner: owner.value, about: form.value.about, approve: form.value.approve, choose: form.value.choose, picture: form.value.picture });
const start = () => run(async () => { show(await ask(`${BASE}/start`, 'POST', { ...settings(), handle: form.value.handle.trim(), earlier: form.value.earlier })); await everybody(); }, t('c_outsocial.op_started'));
const save = () => run(async () => show(await ask(`${BASE}/settings`, 'PUT', settings())), t('c_outsocial.saved'));
const stop = () => run(async () => { show(await ask(`${BASE}/stop`, 'POST', { owner: owner.value })); await everybody(); }, t('c_outsocial.op_stopped'));
const decide = (f, what) => run(async () => { show(await ask(`${BASE}/followers/${f.id}/${what}`, 'POST')); await everybody(); });
const addBlock = () => run(async () => { show(await ask(`${BASE}/blocks`, 'POST', { owner: owner.value, value: block.value })); block.value = ''; await everybody(); }, t('c_outsocial.op_blocked'));
const dropBlock = (b) => run(async () => show(await ask(withQuery(`${BASE}/blocks/${b.id}`, { owner: owner.value }), 'DELETE')));
const turn = (state, by) => { page.value[state] += by; run(() => readPeople(state)); };
async function copy() { try { await navigator.clipboard.writeText(view.value.name); notice.value = t('c_outsocial.copied'); } catch { /* the name is on the screen */ } }
const web = (u) => /^https:\/\//.test(u || '');
</script>

<template>
    <MePage page="settings-open-profile" settings>
        <template #intro>{{ t('c_outsocial.op_intro') }}</template>
        <template v-if="owners.length > 1" #tabs><OwnerSelect v-model="owner" :owners="owners" :disabled="busy" @change="load" /></template>

        <PageSays :notice="notice" :error="error" :problems="problems" />
        <FlowLaunchCards surface="me.open-profile" />
        <p v-if="!view && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>

        <section v-if="view" class="frame-card" aria-labelledby="so-op">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="so-op">{{ view.on ? view.name : t('c_outsocial.op_off') }}</h2>
                <span class="frame-chip" :class="view.on ? 'frame-chip--ok' : 'frame-chip--muted'">{{ view.on ? t('c_outsocial.is_on') : t('c_outsocial.is_off') }}</span></div>
            <template v-if="view.on">
                <p>{{ t('c_outsocial.op_tell') }}</p>
                <div class="frame-card-foot"><Btn variant="secondary" size="sm" icon="copy" @click="copy">{{ t('c_outsocial.op_copy') }}</Btn>
                    <a v-if="web(view.link)" class="btn btn--ghost btn--sm" :href="view.link" target="_blank" rel="noopener">{{ t('c_outsocial.op_see') }}</a></div>
                <p v-if="view.moved" role="alert" class="field-error">{{ t('c_outsocial.op_moved') }}</p>
                <p v-if="view.waiting" class="frame-row-s">{{ t('c_outsocial.op_waiting', { n: fmt.number(view.waiting) }) }}</p>
            </template>
            <p v-else-if="view.problem_now" role="alert">{{ view.problem_now }}</p>
            <form v-if="view.on || !view.problem_now" class="me-form" @submit.prevent="view.on ? save() : start()">
                <Field v-if="!view.on" :label="t('c_outsocial.op_handle')" :hint="name ? t('c_outsocial.op_handle_as', { name }) : t('c_outsocial.op_handle_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="form.handle" class="field-input" required maxlength="40" autocapitalize="none" autocomplete="off" spellcheck="false" :aria-describedby="describedBy"></template>
                </Field>
                <Field :label="t('c_outsocial.op_about')"><template #control="{ id }"><textarea :id="id" v-model="form.about" class="field-input" rows="3" maxlength="500"></textarea></template></Field>
                <label class="checkbox so-check"><input v-model="form.approve" type="checkbox"> <span>{{ t('c_outsocial.op_approve') }}</span></label>
                <label class="checkbox so-check"><input v-model="form.choose" type="checkbox"> <span>{{ t('c_outsocial.op_choose') }}</span></label>
                <label class="checkbox so-check"><input v-model="form.picture" type="checkbox"> <span>{{ t('c_outsocial.op_picture') }}</span></label>
                <label v-if="!view.on" class="checkbox so-check"><input v-model="form.earlier" type="checkbox"> <span>{{ t('c_outsocial.op_earlier') }}</span></label>
                <p v-if="!view.on" class="muted">{{ t('c_outsocial.op_note') }}</p>
                <div class="frame-card-foot"><Btn type="submit" variant="primary" :disabled="busy">{{ view.on ? t('c_outsocial.save') : t('c_outsocial.op_start') }}</Btn>
                    <Btn v-if="view.on && !stopping" variant="ghost" :disabled="busy" @click="stopping = true">{{ t('c_outsocial.op_stop') }}</Btn></div>
            </form>
            <div v-if="stopping" role="group" :aria-label="t('c_outsocial.op_stop')" class="so-ask"><p>{{ t('c_outsocial.op_stop_ask') }}</p>
                <div class="frame-card-foot"><Btn variant="danger" :disabled="busy" @click="stop">{{ t('c_outsocial.op_stop_do') }}</Btn><Btn variant="secondary" @click="stopping = false">{{ t('c_outsocial.keep') }}</Btn></div></div>
        </section>

        <template v-if="view?.on">
            <section v-for="state in ['asked', 'on']" v-show="state === 'on' || view.asked" :key="state" class="frame-card" :aria-labelledby="`so-op-${state}`">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 :id="`so-op-${state}`">{{ t(`c_outsocial.op_people_${state}`, { n: fmt.number(state === 'on' ? view.followers : view.asked) }) }}</h2></div>
                <EmptyState v-if="people[state] && !people[state].data.length" icon="users" :title="t('c_outsocial.op_nobody')" />
                <ul v-else-if="people[state]" class="frame-list">
                    <li v-for="f in people[state].data" :key="f.id" class="frame-row so-person">
                        <span class="frame-row-main"><span class="frame-row-t">{{ f.name || f.address }}</span><a v-if="web(f.link)" class="frame-row-s" :href="f.link" target="_blank" rel="noopener nofollow">{{ f.address || f.link }}</a></span>
                        <span class="frame-row-end">
                            <Btn v-if="state === 'asked'" variant="primary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.op_accept_one', { name: f.name || f.address })" @click="decide(f, 'accept')">{{ t('c_outsocial.op_accept') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.op_remove_one', { name: f.name || f.address })" @click="decide(f, 'remove')">{{ state === 'asked' ? t('c_outsocial.op_refuse') : t('c_outsocial.remove') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.op_block_one', { name: f.name || f.address })" @click="decide(f, 'block')">{{ t('c_outsocial.op_block') }}</Btn>
                        </span>
                    </li>
                </ul>
                <div v-if="people[state] && (people[state].more || page[state] > 1)" class="frame-card-foot">
                    <Btn variant="secondary" size="sm" :disabled="busy || page[state] < 2" @click="turn(state, -1)">{{ t('c_outsocial.newer') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy || !people[state].more" @click="turn(state, 1)">{{ t('c_outsocial.older') }}</Btn></div>
            </section>

            <section class="frame-card" aria-labelledby="so-op-blocks">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="shield" size="sm" /></span><h2 id="so-op-blocks">{{ t('c_outsocial.op_blocks') }}</h2></div>
                <ul v-if="view.blocks.length" class="frame-list">
                    <li v-for="b in view.blocks" :key="b.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ b.value }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.op_unblock_one', { name: b.value })" @click="dropBlock(b)">{{ t('c_outsocial.op_unblock') }}</Btn></span></li>
                </ul>
                <form class="me-form" @submit.prevent="addBlock">
                    <Field :label="t('c_outsocial.op_block_who')" :hint="t('c_outsocial.op_block_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="block" class="field-input" required maxlength="500" autocapitalize="none" :aria-describedby="describedBy"></template></Field>
                    <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_outsocial.op_block') }}</Btn></div>
                </form>
            </section>
        </template>
    </MePage>
</template>

<style scoped>
.so-check { display: flex; gap: var(--space-3); align-items: center; min-block-size: 2.75rem; }
.so-ask { border-inline-start: 3px solid var(--gov-border); padding-inline-start: var(--space-3); }
.so-person { flex-wrap: wrap; }
.so-person .frame-row-main { flex: 1 1 14rem; }
</style>
