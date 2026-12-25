<script setup>
/**
 * W-1114: an organization moves in from its Discord server. A member shows that a Discord account is
 * theirs. An officer lets the bot of the organization read the server, looks at the plan, changes it,
 * and makes the groups, levels and rooms. The Discord server stays as it is.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import OrgPage from '@/Components/Social/OrgPage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import PageSays from '@/Components/Social/PageSays.vue';
import DiscordPlan from '@/Components/Social/DiscordPlan.vue';
import { ask, withQuery } from '@/lib/socialPages.js';
import { listText } from '@/lib/listText.js';
import { useSocialPage } from '@/composables/useSocialPage.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ organization: { type: Object, required: true } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const { busy, error, notice, problems, run } = useSocialPage();
const org = `/organizations/${props.organization.id}`, base = `${org}/discord-setup`;
const view = ref(null), plan = ref(null), code = ref(null), waiting = ref(null), invite = ref(null), days = ref(30), form = ref({ account: '', guild: '' }), servers = ref([]), said = ref(''), forgetting = ref('');
const set = (j) => { const { code: c, preview, made, asked, ...rest } = j; if (c) code.value = c; if (preview) plan.value = preview; view.value = { ...view.value, ...rest }; return { made, asked }; };

async function list() {
    servers.value = []; said.value = '';
    if (!form.value.account) return;
    const j = await ask(withQuery(`${org}/discord-roles/choices`, { account_id: form.value.account }));
    servers.value = j.items || []; said.value = j.message || '';
    if (servers.value.length === 1) form.value.guild = servers.value[0].id;
}
onMounted(() => run(async () => {
    set(await ask(base));
    if (view.value.accounts?.length === 1) { form.value.account = view.value.accounts[0].id; await list().catch(() => {}); }
}));
const read = () => run(async () => { set(await ask(base, 'POST', { account_id: form.value.account, guild_id: form.value.guild.trim() })); });
const look = (s) => run(async () => { set(await ask(`${base}/${s.id}`)); });
const choose = (body) => run(async () => { set(await ask(`${base}/${plan.value.id}`, 'PUT', body)); });
const apply = (stamp) => run(async () => {
    const id = plan.value.id;
    try { return set(await ask(`${base}/${id}/apply`, 'POST', { stamp })).made; } catch (e) {
        // The plan changed since it was shown: the new one is read, and the officer looks again.
        if (e.status === 409) set(await ask(`${base}/${id}`));
        throw e;
    }
}).then((m) => { if (m) { plan.value = null; notice.value = t('c_outsocial.ds_made', { levels: m.levels ?? 0, groups: m.groups ?? 0, rooms: m.rooms ?? 0 }); } });
const forget = (s) => run(async () => { set(await ask(`${base}/${s.id}`, 'DELETE')); forgetting.value = ''; if (plan.value?.id === s.id) plan.value = null; }, t('c_outsocial.ds_forgotten'));
const unlink = (l) => run(async () => { set(await ask(`${base}/links/${l.id}`, 'DELETE')); });
const prove = (way) => run(async () => { set(await ask(`${base}/me/${way}`, 'POST')); if (way !== 'code') code.value = null; }, way === 'code' ? '' : t('c_outsocial.ds_proved'));
const readWaiting = () => run(async () => { waiting.value = (await ask(`${base}/waiting`)).waiting; });
const confirm = (m) => run(async () => { set(await ask(`${base}/waiting/${m.user_id}`, 'POST')); waiting.value = waiting.value.filter((x) => x.user_id !== m.user_id); });
const makeInvite = () => run(async () => { invite.value = (await ask(`${base}/invite`, 'POST', { days: Number(days.value) })).invite; });
const askAll = () => run(async () => set(await ask(`${base}/ask`, 'POST')).asked ?? 0).then((n) => { if (n !== null) notice.value = t('c_outsocial.ds_asked', { n: Number(n) || 0 }); });
async function copy(text) { try { await navigator.clipboard.writeText(text); notice.value = t('c_outsocial.copied'); } catch { /* the text is on the screen */ } }
</script>

<template>
    <OrgPage :organization="organization" :title="t('c_outsocial.ds_title')" :intro="t('c_outsocial.ds_intro', { name: organization.name })">
        <template #actions><Link :href="`${org}/groups-rooms`" class="btn btn--ghost btn--sm">{{ t('c_outsocial.gr_title') }}</Link></template>
        <PageSays :notice="notice" :error="error" :problems="problems" />
        <p v-if="!view && busy" role="status" class="muted">{{ t('c_outsocial.loading') }}</p>
        <p v-if="view && !view.mine.ready">{{ t('c_outsocial.not_ready') }}</p>
        <template v-if="view?.mine.ready">
            <FlowLaunchCards v-if="view.manage" surface="organization.discord" :subject="`organization:${organization.id}`" :level="2" />
            <section v-if="view.mine.member" class="frame-card" aria-labelledby="so-mine">
                <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="user" size="sm" /></span><h2 id="so-mine">{{ t('c_outsocial.ds_mine') }}</h2>
                    <span class="frame-chip" :class="view.mine.proved ? 'frame-chip--ok' : 'frame-chip--muted'">{{ view.mine.proved ? t('c_outsocial.ds_is_proved') : t('c_outsocial.ds_not_proved') }}</span></div>
                <p v-if="view.mine.proved">{{ t('c_outsocial.ds_mine_done') }}</p>
                <template v-else>
                    <p>{{ t('c_outsocial.ds_mine_why') }}</p>
                    <p v-if="!view.mine.servers.length" class="muted">{{ t('c_outsocial.ds_mine_early') }}</p>
                    <div class="frame-card-foot">
                        <Btn v-if="view.mine.can_sign_in" variant="primary" :disabled="busy" @click="prove('account')">{{ t('c_outsocial.ds_by_account') }}</Btn>
                        <Btn v-if="view.mine.discord_user_id && view.mine.servers.length" variant="secondary" :disabled="busy" @click="prove('code')">{{ t('c_outsocial.ds_by_code') }}</Btn>
                        <Link v-if="!view.mine.discord_user_id" href="/organizations/mine" class="btn btn--secondary">{{ t('c_outsocial.ds_write_id') }}</Link></div>
                    <div v-if="code" class="so-code"><p>{{ t('c_outsocial.ds_code_how', { server: listText(code.servers), n: code.minutes }) }}</p>
                        <p class="so-code-word"><strong>{{ code.code }}</strong> <Btn variant="ghost" size="sm" icon="copy" @click="copy(code.code)">{{ t('c_outsocial.copy') }}</Btn></p>
                        <Btn variant="primary" :disabled="busy" @click="prove('check')">{{ t('c_outsocial.ds_code_check') }}</Btn></div>
                </template>
                <p v-if="view.mine.problem" class="field-error">{{ view.mine.problem }}</p>
            </section>

            <template v-if="view.manage">
                <section class="frame-card" aria-labelledby="so-read">
                    <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="search" size="sm" /></span><h2 id="so-read">{{ t('c_outsocial.ds_read_title') }}</h2></div>
                    <p class="muted">{{ t('c_outsocial.ds_read_intro') }}</p>
                    <p v-if="!view.accounts.length">{{ t('c_outsocial.ds_no_bot') }} <Link :href="`${org}?section=accounts#org-accounts`">{{ t('c_outsocial.connect') }}</Link></p>
                    <form v-else class="me-form" @submit.prevent="read">
                        <Field :label="t('c_outsocial.ds_bot')"><template #control="{ id }"><select :id="id" v-model="form.account" class="select" required @change="form.guild = ''; run(list)"><option value="" disabled>{{ t('c_outsocial.choose') }}</option><option v-for="a in view.accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></template></Field>
                        <Field v-if="servers.length" :label="t('c_outsocial.ds_server')"><template #control="{ id }"><select :id="id" v-model="form.guild" class="select" required><option value="" disabled>{{ t('c_outsocial.choose') }}</option><option v-for="s in servers" :key="s.id" :value="s.id">{{ s.name }}</option></select></template></Field>
                        <Field v-else :label="t('c_outsocial.ds_server_id')" :hint="said || t('c_outsocial.ds_server_id_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="form.guild" class="field-input" inputmode="numeric" pattern="[0-9]*" required maxlength="24" :aria-describedby="describedBy"></template></Field>
                        <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_outsocial.ds_read') }}</Btn></div>
                    </form>
                    <ul v-if="view.servers.length" class="frame-list" :aria-label="t('c_outsocial.ds_servers')">
                        <li v-for="s in view.servers" :key="s.id" class="frame-row so-wrap"><span class="frame-row-main"><span class="frame-row-t">{{ s.name }}</span><span class="frame-row-s">{{ s.applied_at ? t('c_outsocial.ds_applied', { when: fmt.dateTime(s.applied_at) }) : t('c_outsocial.read_at', { when: fmt.dateTime(s.read_at) }) }}</span></span>
                            <span class="frame-row-end"><Btn variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.ds_look_one', { name: s.name })" @click="look(s)">{{ t('c_outsocial.ds_look') }}</Btn>
                                <Btn v-if="forgetting !== s.id" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.ds_forget_one', { name: s.name })" @click="forgetting = s.id">{{ t('c_outsocial.ds_forget') }}</Btn>
                                <Btn v-else variant="danger" size="sm" :disabled="busy" @click="forget(s)">{{ t('c_outsocial.ds_forget_do') }}</Btn></span></li>
                    </ul>
                </section>

                <section v-if="plan" class="frame-card" aria-labelledby="so-plan">
                    <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="so-plan">{{ t('c_outsocial.ds_plan_title') }}</h2></div>
                    <DiscordPlan :key="plan.id" :plan="plan" :busy="busy" @choose="choose" @apply="apply" @close="plan = null" />
                </section>

                <section class="frame-card" aria-labelledby="so-people">
                    <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="so-people">{{ t('c_outsocial.ds_people') }}</h2></div>
                    <p>{{ t('c_outsocial.ds_people_counts', { members: fmt.number(view.people.members), linked: fmt.number(view.people.linked), proved: fmt.number(view.people.proved) }) }}</p>
                    <p v-if="view.people.asked_at" class="frame-row-s">{{ t('c_outsocial.ds_asked_at', { when: fmt.dateTime(view.people.asked_at) }) }}</p>
                    <ul v-if="view.people.problems.length"><li v-for="(p, i) in view.people.problems" :key="i">{{ p.name }}: {{ p.message }}</li></ul>
                    <div class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="askAll">{{ t('c_outsocial.ds_ask') }}</Btn><Btn variant="secondary" :disabled="busy" @click="readWaiting">{{ t('c_outsocial.ds_waiting') }}</Btn></div>
                    <p v-if="waiting && !waiting.length" role="status">{{ t('c_outsocial.ds_waiting_none') }}</p>
                    <ul v-else-if="waiting" class="frame-list" :aria-label="t('c_outsocial.ds_waiting')">
                        <li v-for="m in waiting" :key="m.user_id" class="frame-row so-wrap"><span class="frame-row-main"><span class="frame-row-t">{{ m.name }}</span><span class="frame-row-s">{{ m.discord_name ? t('c_outsocial.ds_shown_as', { name: m.discord_name }) : m.message }}</span></span>
                            <span class="frame-row-end"><Btn variant="secondary" size="sm" :disabled="busy" :aria-label="t('c_outsocial.ds_confirm_one', { name: m.name })" @click="confirm(m)">{{ t('c_outsocial.ds_confirm') }}</Btn></span></li>
                    </ul>
                    <form class="me-form" @submit.prevent="makeInvite">
                        <Field :label="t('c_outsocial.ds_invite_days')"><template #control="{ id }"><input :id="id" v-model="days" type="number" min="1" max="365" class="field-input" required></template></Field>
                        <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_outsocial.ds_invite') }}</Btn></div>
                    </form>
                    <div v-if="invite" class="so-code" role="status"><p>{{ t('c_outsocial.ds_invite_how') }}</p><p class="me-prose">{{ invite.text }}</p><Btn variant="secondary" size="sm" icon="copy" @click="copy(invite.text)">{{ t('c_outsocial.copy') }}</Btn></div>
                </section>

                <section v-if="view.links.length" class="frame-card" aria-labelledby="so-links">
                    <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="so-links">{{ t('c_outsocial.ds_links') }}</h2></div>
                    <p class="muted">{{ t('c_outsocial.ds_links_intro') }}</p>
                    <ul class="frame-list"><li v-for="l in view.links" :key="l.id" class="frame-row so-wrap"><span class="frame-row-main"><span class="frame-row-t">{{ l.discord_name }}</span><span class="frame-row-s">{{ t(`c_outsocial.ds_link_${l.to}`, { name: l.name }) }}</span></span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_outsocial.ds_unlink_one', { name: l.discord_name })" @click="unlink(l)">{{ t('c_outsocial.ds_unlink') }}</Btn></span></li></ul>
                </section>
            </template>
        </template>
    </OrgPage>
</template>

<style scoped>
.so-wrap { flex-wrap: wrap; }
.so-wrap .frame-row-main { flex: 1 1 14rem; }
.so-code { display: grid; gap: var(--space-2); justify-items: start; padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); }
.so-code p { margin: 0; }
.so-code-word { font-size: var(--text-xl); }
</style>
