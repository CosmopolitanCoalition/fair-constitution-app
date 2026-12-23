<script setup>
/**
 * W-1106: the Discord role of a membership level, on the page "My organizations".
 *
 * A member writes their own Discord user ID. The box then gives the role of their level on the
 * Discord server of the organization, and takes it when the level ends.
 * An officer links each level to a role (the ID of the server, the ID of the role and the bot
 * account of the organization), reads one plain line for each change Discord refused, and asks
 * for a check now.
 *
 * The part loads when the person opens it.
 */
import { ref } from 'vue';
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
        return j;
    } catch { failed.value = true; message.value = t('c_zo_sites.dr_failed'); return null; } finally { busy.value = false; }
}
async function open(e) {
    if (!e.target.open || view.value) return;
    await call('');
}
const saveMine = () => call('/me', 'PUT', { discord_user_id: myId.value.trim() }, t('c_zo_sites.dr_saved'));
const saveLevel = (l) => call(`/levels/${l.id}`, 'PUT', { guild_id: l.guild_id.trim(), role_id: l.role_id.trim(), account_id: l.account_id }, t('c_zo_sites.dr_saved'));
const removeLevel = (l) => call(`/levels/${l.id}`, 'PUT', { guild_id: '', role_id: '', account_id: '' }, t('c_zo_sites.dr_removed'));
async function checkNow() {
    const j = await call('/check', 'POST');
    if (j) message.value = t('c_zo_sites.dr_checked', { done: j.checked.done, given: j.checked.given, taken: j.checked.taken, problems: j.checked.problems });
}
</script>

<template>
    <details class="dr" data-section="discord-roles" @toggle="open">
        <summary>{{ t('c_zo_sites.dr_title') }}</summary>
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
                <FlowStart surface="organizations.discord-roles" flow="discord-roles" variant="secondary" :label="t('c_flow_keys.dr_launch')" />
                <p v-if="!view.accounts.length" class="muted">{{ t('c_zo_sites.dr_no_bot') }}</p>
                <p v-if="!view.levels.length" class="muted">{{ t('c_zo_sites.dr_no_levels') }}</p>
                <form v-for="l in view.levels" :key="l.id" class="dr-form dr-level" @submit.prevent="saveLevel(l)">
                    <fieldset class="dr-set">
                        <legend>{{ l.name }}</legend>
                        <Field :id="`dr-guild-${l.id}`" :label="t('c_zo_sites.dr_f_guild')"><template #control="{ id }">
                            <input :id="id" v-model="l.guild_id" class="field-input" type="text" inputmode="numeric" maxlength="20" autocomplete="off" spellcheck="false">
                        </template></Field>
                        <Field :id="`dr-role-${l.id}`" :label="t('c_zo_sites.dr_f_role')"><template #control="{ id }">
                            <input :id="id" v-model="l.role_id" class="field-input" type="text" inputmode="numeric" maxlength="20" autocomplete="off" spellcheck="false">
                        </template></Field>
                        <Field :id="`dr-bot-${l.id}`" :label="t('c_zo_sites.dr_f_bot')"><template #control="{ id }"><select :id="id" v-model="l.account_id" class="select">
                            <option value="">{{ t('c_zo_sites.dr_bot_choose') }}</option>
                            <option v-for="a in view.accounts" :key="a.id" :value="a.id" :disabled="!a.roles_on">{{ a.roles_on ? a.name : t('c_zo_sites.dr_bot_off', { name: a.name }) }}</option>
                        </select></template></Field>
                        <div class="dr-actions">
                            <Btn variant="primary" size="sm" type="submit" :disabled="busy">{{ t('c_zo_sites.dr_level_save') }}</Btn>
                            <Btn v-if="l.role_id" variant="ghost" size="sm" :disabled="busy" @click="removeLevel(l)">{{ t('c_zo_sites.dr_level_remove') }}</Btn>
                        </div>
                    </fieldset>
                </form>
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
