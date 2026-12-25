<script setup>
/**
 * W-1106: the Discord role of a membership level, on the page "My organizations".
 *
 * A member writes their own Discord user ID. The box then gives the role of their level on the
 * Discord server of the organization, and takes it when the level ends.
 * An officer links each level to a role: they choose the bot account of the organization, then the
 * server and the role by name. The box reads both lists with the bot. When Discord gives no list, the
 * officer types the ID. The officer also reads one plain line for each change Discord refused, and asks
 * for a check now.
 *
 * The part loads when the person opens it.
 */
import { nextTick, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organization: { type: Object, required: true } });
const { t } = useI18n();
const base = `/organizations/${props.organization.id}/discord-roles`;
const view = ref(null);
const myId = ref('');
const busy = ref(false);
const message = ref('');
const failed = ref(false);
/** The lists Discord gave, by address: "bot" => servers, "bot|server" => roles. */
const lists = ref({});
const accountsPage = `/organizations/${props.organization.id}?section=accounts#org-accounts`;

async function readList(account, guild = '') {
    const at = guild ? `${account}|${guild}` : account;
    if (!account || lists.value[at]) return;
    lists.value[at] = { items: [], message: '' };
    try {
        const r = await csrfFetch(`${base}/choices?account_id=${encodeURIComponent(account)}&guild_id=${encodeURIComponent(guild)}`, { headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        lists.value[at] = { items: r.ok ? j.items || [] : [], message: j.message || (r.ok ? '' : t('c_zo_sites.dr_failed')) };
    } catch { lists.value[at] = { items: [], message: t('c_zo_sites.dr_failed') }; }
}
/** The choices of a list. A saved ID that Discord did not name stays in the list as its number. */
function options(at, saved) {
    const items = lists.value[at]?.items || [];
    return items.length && saved && !items.some((i) => i.id === saved) ? [...items, { id: saved, name: saved }] : items;
}
const servers = (l) => options(l.account_id, l.guild_id);
const roles = (l) => options(`${l.account_id}|${l.guild_id}`, l.role_id);
const problem = (l) => lists.value[l.account_id]?.message || lists.value[`${l.account_id}|${l.guild_id}`]?.message || '';
async function readFor(l) {
    if (!view.value.accounts.some((a) => a.id === l.account_id && a.roles_on)) return;
    await readList(l.account_id);
    // One server is no choice: it is taken.
    const only = lists.value[l.account_id].items;
    if (!l.guild_id && only.length === 1) l.guild_id = only[0].id;
    if (l.guild_id) await readList(l.account_id, l.guild_id);
}
async function readAll() { lists.value = {}; await fill(); }
async function pickBot(l) { l.guild_id = ''; l.role_id = ''; await readFor(l); }
async function pickServer(l) { l.role_id = ''; await readFor(l); }
async function fill() {
    const on = view.value.accounts.filter((a) => a.roles_on);
    for (const l of view.value.levels) {
        // One bot is no choice either.
        if (!l.account_id && on.length === 1) l.account_id = on[0].id;
        await readFor(l);
    }
}

function take(j) {
    view.value = j;
    myId.value = j.mine?.discord_user_id || '';
}
async function call(path, method = 'GET', body = undefined, done = '') {
    busy.value = true; message.value = ''; failed.value = false;
    try {
        const r = await csrfFetch(`${base}${path}`, { method, headers: { Accept: 'application/json', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body !== undefined ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { failed.value = true; message.value = j.message || t('c_zo_sites.dr_failed'); return null; }
        take(j);
        message.value = done;
        if (j.manage) await fill();
        return j;
    } catch { failed.value = true; message.value = t('c_zo_sites.dr_failed'); return null; } finally { busy.value = false; }
}
async function open(e) {
    if (!e.target.open || view.value) return;
    await call('');
    // The part is longer now, so a person who came by the link sees it from its start.
    if (linked()) { await nextTick(); fold.value?.scrollIntoView({ block: 'start' }); }
}
/* A link to this part ("#discord-roles-<organization>") opens it and brings it into view. */
const fold = ref(null);
const foldId = `discord-roles-${props.organization.id}`;
const linked = () => globalThis.location?.hash === `#${foldId}`;
onMounted(() => { if (linked() && fold.value) fold.value.open = true; }); // the toggle reads the part and scrolls to it
const saveMine = () => call('/me', 'PUT', { discord_user_id: myId.value.trim() }, t('c_zo_sites.dr_saved'));
const saveLevel = (l) => call(`/levels/${l.id}`, 'PUT', { guild_id: l.guild_id.trim(), role_id: l.role_id.trim(), account_id: l.account_id }, t('c_zo_sites.dr_saved'));
const removeLevel = (l) => call(`/levels/${l.id}`, 'PUT', { guild_id: '', role_id: '', account_id: '' }, t('c_zo_sites.dr_removed'));
async function checkNow() {
    const j = await call('/check', 'POST');
    if (j) message.value = t('c_zo_sites.dr_checked', { done: j.checked.done, count: j.checked.done, given: j.checked.given, taken: j.checked.taken, problems: j.checked.problems });
}
</script>

<template>
    <details :id="foldId" ref="fold" class="dr" data-section="discord-roles" @toggle="open">
        <summary>{{ view?.manage || organization.officer ? t('c_zo_sites.dr_title_officer') : t('c_zo_sites.dr_title') }}</summary>
        <p v-if="message" :role="failed ? 'alert' : 'status'" :class="failed ? 'field-error' : 'muted'">{{ message }}</p>
        <p v-if="view && !view.ready" class="muted">{{ t('c_zo_sites.dr_not_ready') }}</p>
        <template v-if="view && view.ready">
            <form v-if="view.member" class="dr-form" @submit.prevent="saveMine">
                <p class="muted">{{ t('c_zo_sites.dr_mine_note') }}</p>
                <Field :id="`dr-me-${organization.id}`" :label="t('c_zo_sites.dr_f_mine')" :hint="t('c_zo_sites.dr_mine_hint')"><template #control="{ id, describedBy }">
                    <input :id="id" v-model="myId" class="field-input" type="text" inputmode="numeric" maxlength="20" autocomplete="off" spellcheck="false" :aria-describedby="describedBy">
                </template></Field>
                <p v-if="view.mine.has_role" class="frame-chip frame-chip--ok dr-chip">{{ t('c_zo_sites.dr_has_role') }}</p>
                <p v-if="view.mine.problem" class="field-error" role="status">{{ view.mine.problem }}</p>
                <div><Btn variant="primary" size="sm" type="submit" :disabled="busy">{{ t('c_zo_sites.dr_save') }}</Btn></div>
            </form>

            <template v-if="view.manage">
                <h4 class="dr-head">{{ t('c_zo_sites.dr_levels_title') }}</h4>
                <p class="muted">{{ t('c_zo_sites.dr_levels_note') }}</p>
                <p><Link :href="`/organizations/${organization.id}/discord`" class="btn btn--secondary btn--sm">{{ t('c_outsocial.ds_title') }}</Link></p>
                <FlowStart surface="organizations.discord-roles" flow="discord-roles" variant="secondary" :label="t('c_flow_keys.dr_launch')" />
                <p v-if="!view.accounts.length" class="muted">{{ t('c_zo_sites.dr_no_bot') }} <Link :href="accountsPage">{{ t('c_zo_sites.dr_open_accounts') }}</Link></p>
                <p v-if="!view.levels.length" class="muted">{{ t('c_zo_sites.dr_no_levels') }}</p>
                <form v-for="l in view.levels" :key="l.id" class="dr-form dr-level" @submit.prevent="saveLevel(l)">
                    <fieldset class="dr-set">
                        <legend>{{ l.name }}</legend>
                        <Field :id="`dr-bot-${l.id}`" :label="t('c_zo_sites.dr_f_bot')"><template #control="{ id }"><select :id="id" v-model="l.account_id" class="select" @change="pickBot(l)">
                            <option value="">{{ t('c_zo_sites.dr_bot_choose') }}</option>
                            <option v-for="a in view.accounts" :key="a.id" :value="a.id" :disabled="!a.roles_on">{{ a.roles_on ? a.name : t('c_zo_sites.dr_bot_off', { name: a.name }) }}</option>
                        </select></template></Field>
                        <p v-if="problem(l)" class="field-error" role="status">{{ problem(l) }}</p>
                        <Field v-if="servers(l).length" :id="`dr-guild-${l.id}`" :label="t('c_zo_sites.dr_f_server')"><template #control="{ id }"><select :id="id" v-model="l.guild_id" class="select" @change="pickServer(l)">
                            <option value="">{{ t('c_zo_sites.dr_server_choose') }}</option>
                            <option v-for="g in servers(l)" :key="g.id" :value="g.id">{{ g.name }}</option>
                        </select></template></Field>
                        <Field v-else :id="`dr-guild-${l.id}`" :label="t('c_zo_sites.dr_f_guild')" :hint="t('c_zo_sites.dr_id_hint')"><template #control="{ id }">
                            <input :id="id" v-model="l.guild_id" class="field-input" type="text" inputmode="numeric" maxlength="20" autocomplete="off" spellcheck="false">
                        </template></Field>
                        <Field v-if="roles(l).length" :id="`dr-role-${l.id}`" :label="t('c_zo_sites.dr_f_role_name')"><template #control="{ id }"><select :id="id" v-model="l.role_id" class="select">
                            <option value="">{{ t('c_zo_sites.dr_role_choose') }}</option>
                            <option v-for="o in roles(l)" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select></template></Field>
                        <Field v-else :id="`dr-role-${l.id}`" :label="t('c_zo_sites.dr_f_role')" :hint="t('c_zo_sites.dr_id_hint')"><template #control="{ id }">
                            <input :id="id" v-model="l.role_id" class="field-input" type="text" inputmode="numeric" maxlength="20" autocomplete="off" spellcheck="false">
                        </template></Field>
                        <div class="dr-actions">
                            <Btn variant="primary" size="sm" type="submit" :disabled="busy">{{ t('c_zo_sites.dr_level_save') }}</Btn>
                            <Btn v-if="l.role_id" variant="ghost" size="sm" :disabled="busy" @click="removeLevel(l)">{{ t('c_zo_sites.dr_level_remove') }}</Btn>
                        </div>
                    </fieldset>
                </form>
                <div v-if="view.levels.length && view.accounts.length"><Btn variant="ghost" size="sm" :disabled="busy" @click="readAll">{{ t('c_zo_sites.dr_reload') }}</Btn></div>
                <p>{{ t('c_zo_sites.dr_given', { n: view.given }) }}</p>
                <div><Btn variant="ghost" size="sm" :disabled="busy" @click="checkNow">{{ t('c_zo_sites.dr_check') }}</Btn></div>
                <template v-if="view.problems.length">
                    <h4 class="dr-head">{{ t('c_zo_sites.dr_problems_title') }}</h4>
                    <ul class="frame-list">
                        <li v-for="(p, i) in view.problems" :key="i" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ p.message }}</span></span>
                        </li>
                    </ul>
                </template>
            </template>
        </template>
    </details>
</template>

<style scoped>
.dr { padding: 0 var(--space-3, 0.75rem) var(--space-2, 0.5rem); }
.dr summary { min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; cursor: pointer; }
.dr summary:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.dr-form { display: grid; gap: var(--space-2, 0.5rem); margin-block: var(--space-2, 0.5rem); max-inline-size: 32rem; }
.dr-set { display: grid; gap: var(--space-2, 0.5rem); border: 1px solid var(--gov-border, currentColor); border-radius: 8px; padding: var(--space-3, 0.75rem); margin: 0; min-inline-size: 0; }
.dr-set legend { font-weight: 600; padding-inline: var(--space-1, 0.25rem); }
.dr-actions { display: flex; flex-wrap: wrap; gap: var(--space-2, 0.5rem); }
.dr-head { margin-block: var(--space-3, 0.75rem) 0; font-size: 1rem; }
.dr-chip { justify-self: start; margin: 0; }
.muted { color: var(--gov-fg-muted); }
</style>
