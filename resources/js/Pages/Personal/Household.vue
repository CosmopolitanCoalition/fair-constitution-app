<script setup>
/**
 * The household page. A household is private: its members, and the calendars, task lists and notes
 * they share. The head invites people and sets each person's role. Everyone sees who is in it.
 * The head also sets how the household decides, names who takes over as head, and can register
 * the household with a community, which makes it a formal organization there.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import HouseholdFiles from '@/Components/Household/HouseholdFiles.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ home_id: String, households: Array, invitations: Array, rules: Array, relationships: Array });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ households: props.households, invitations: props.invitations, rules: props.rules });
const busy = ref(false), error = ref(''), notice = ref('');
const invite = ref({}); // household id -> { email, role, relationship }
const space = ref({}); // household id -> { kind, name }
const newName = ref('');
const ROLES = ['adult', 'child', 'guest'];
const inviteOf = id => (invite.value[id] ??= { email: '', role: 'adult', relationship: '', minor: false });
const spaceOf = id => (space.value[id] ??= { kind: 'calendar', name: '' });

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/household${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const sendInvite = h => call(`/${h.id}/invite`, 'POST', inviteOf(h.id), t('c_personal.hh_invited')).then(() => { if (!error.value) invite.value[h.id] = { email: '', role: 'adult', relationship: '', minor: false }; });
const addSpace = h => call(`/${h.id}/spaces`, 'POST', spaceOf(h.id), t('c_personal.hh_space_added')).then(() => { if (!error.value) space.value[h.id].name = ''; });
// Relationship roles, the under-18 mark, and invite links for people who have no account yet.
const RELATIONSHIPS = props.relationships || [];
const relName = r => (RELATIONSHIPS.includes(r) ? t(`c_personal.hro_rel_${r}`) : r);
// The child role means under 18 and the adult role means an adult. Any other role keeps the mark.
const minorFor = (m, role) => (role === 'child' ? true : role === 'adult' ? false : m.is_minor);
const setRole = (h, m, role) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role, relationship: m.relationship, minor: minorFor(m, role) });
const setRelationship = (h, m, relationship) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role: m.role, relationship: relationship || null, minor: m.is_minor }, t('c_personal.hro_saved'));
const setMinor = (h, m, minor) => call(`/${h.id}/members/${m.user_id}`, 'POST', { role: m.role, relationship: m.relationship, minor }, t('c_personal.hro_saved'));
const link = ref({}); // household id -> { name, email, role, relationship, minor }
const blankLink = () => ({ name: '', email: '', role: 'adult', relationship: '', minor: false });
const linkOf = id => (link.value[id] ??= blankLink());
const makeLink = h => call(`/${h.id}/links`, 'POST', linkOf(h.id), t('c_personal.hro_link_made')).then(() => { if (!error.value) link.value[h.id] = blankLink(); });
const cancelLink = (h, l) => call(`/${h.id}/links/${l.id}`, 'DELETE', null, t('c_personal.hro_link_cancelled'));
const copied = ref('');
async function copyLink(l) {
    try { await navigator.clipboard.writeText(l.url); copied.value = l.id; } catch { copied.value = ''; }
}
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const remove = (h, m) => call(`/${h.id}/members/${m.user_id}`, 'DELETE');
const respond = (i, accept) => call(`/${i.id}/respond`, 'POST', { accept });
// The communities the head belongs to. They load when the head opens the registration form.
const places = ref(null);
const place = ref({}); // household id -> community id
async function loadPlaces() {
    if (places.value) return;
    try {
        const r = await csrfFetch('/household/places', { headers: { Accept: 'application/json' } });
        places.value = r.ok ? (await r.json()).data : [];
    } catch { places.value = []; }
}
const adults = h => h.members.filter(m => m.status === 'active' && m.role === 'adult');
const nextHead = h => h.members.find(m => m.user_id === h.successor_user_id);
const setRule = (h, rule) => call(`/${h.id}/rule`, 'POST', { rule }, t('c_personal.hhr_rule_saved'));
const setNext = (h, user_id) => call(`/${h.id}/successor`, 'POST', { user_id: user_id || null }, t('c_personal.hhr_next_saved'));
const register = h => call(`/${h.id}/register`, 'POST', { jurisdiction_id: place.value[h.id] }, t('c_personal.hhr_reg_done'));
const withdraw = h => call(`/${h.id}/register`, 'DELETE', null, t('c_personal.hhr_reg_withdrawn'));
const create = () => call('', 'POST', { name: newName.value }).then(() => { if (!error.value) newName.value = ''; });
</script>

<template>
    <SettingsShell current="household" :title="t('c_personal.set_nav_household')">
        <template #intro>{{ t('c_personal.hh_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section v-for="i in state.invitations" :key="i.id" class="app-setting-card settings-tile--open">
            <h3>{{ t('c_personal.hh_invitation', { name: i.name }) }}</h3>
            <p>{{ t('c_personal.hh_invitation_body', { by: i.by, role: t(`c_personal.hh_role_${i.role}`) }) }}</p>
            <div class="cluster">
                <button type="button" class="btn btn--primary" :disabled="busy" @click="respond(i, true)">{{ t('c_personal.hh_join') }}</button>
                <button type="button" class="btn btn--secondary" :disabled="busy" @click="respond(i, false)">{{ t('c_personal.hh_decline') }}</button>
            </div>
        </section>

        <section v-for="h in state.households" :key="h.id" class="app-setting-card" :aria-labelledby="`hh-${h.id}`">
            <h3 :id="`hh-${h.id}`">{{ h.name }} <span class="settings-pill">{{ t(`c_personal.hh_role_${h.my_role}`) }}</span></h3>

            <h4>{{ t('c_personal.hh_people') }}</h4>
            <ul class="settings-list">
                <li v-for="m in h.members" :key="m.user_id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ m.name }}</strong><span v-if="m.me" class="muted"> · {{ t('c_personal.hh_you') }}</span>
                        <span v-if="m.relationship" class="muted"> · {{ relName(m.relationship) }}</span>
                        <span v-if="m.is_minor" class="muted"> · {{ t('c_personal.hro_minor') }}</span>
                        <span v-if="m.status === 'invited'" class="settings-pill">{{ t('c_personal.hh_waiting') }}</span>
                    </span>
                    <span class="cluster">
                        <template v-if="h.my_role === 'head' && m.status === 'active' && m.role !== 'head'">
                            <select :value="m.relationship || ''" :disabled="busy" :aria-label="t('c_personal.hro_rel_of', { name: m.name })" @change="setRelationship(h, m, $event.target.value)">
                                <option value="">{{ t('c_personal.hro_rel_none') }}</option>
                                <option v-if="m.relationship && !RELATIONSHIPS.includes(m.relationship)" :value="m.relationship">{{ m.relationship }}</option>
                                <option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ t(`c_personal.hro_rel_${r}`) }}</option>
                            </select>
                            <label><input type="checkbox" :checked="m.is_minor" :disabled="busy" @change="setMinor(h, m, $event.target.checked)"> {{ t('c_personal.hro_minor') }}</label>
                        </template>
                        <select v-if="h.my_role === 'head' && m.status === 'active'" :value="m.role" :disabled="busy" :aria-label="t('c_personal.hh_role_of', { name: m.name })" @change="setRole(h, m, $event.target.value)">
                            <option v-for="role in ['head', ...ROLES]" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }}</option>
                        </select>
                        <span v-else class="muted">{{ t(`c_personal.hh_role_${m.role}`) }}</span>
                        <button v-if="(h.my_role === 'head' && !m.me) || (m.me && h.members.length > 1)" type="button" class="btn btn--ghost" :disabled="busy" @click="remove(h, m)">{{ m.me ? t('c_personal.hh_leave') : t('c_personal.hh_remove') }}</button>
                    </span>
                </li>
            </ul>

            <form v-if="h.my_role === 'head'" @submit.prevent="sendInvite(h)">
                <h4>{{ t('c_personal.hh_invite') }}</h4>
                <p class="muted">{{ t('c_personal.hh_invite_note') }}</p>
                <label>{{ t('c_personal.hh_email') }} <input v-model="inviteOf(h.id).email" type="email" required maxlength="255" autocomplete="off"></label>
                <label>{{ t('c_personal.hh_role') }}
                    <select v-model="inviteOf(h.id).role"><option v-for="role in ROLES" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }} · {{ t(`c_personal.hh_role_${role}_does`) }}</option></select>
                </label>
                <label>{{ t('c_personal.hh_relationship') }}
                    <select v-model="inviteOf(h.id).relationship"><option value="">{{ t('c_personal.hro_rel_none') }}</option><option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ t(`c_personal.hro_rel_${r}`) }}</option></select>
                </label>
                <label><input v-model="inviteOf(h.id).minor" type="checkbox"> {{ t('c_personal.hro_minor') }}</label>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.hh_send_invite') }}</button>
            </form>

            <template v-if="h.my_role === 'head'">
                <form @submit.prevent="makeLink(h)">
                    <h4>{{ t('c_personal.hro_link_title') }}</h4>
                    <p class="muted">{{ t('c_personal.hro_link_note') }}</p>
                    <label>{{ t('c_personal.hro_link_name') }} <input v-model="linkOf(h.id).name" required maxlength="120" autocomplete="off"></label>
                    <label>{{ t('c_personal.hh_email') }} <input v-model="linkOf(h.id).email" type="email" required maxlength="255" autocomplete="off"></label>
                    <label>{{ t('c_personal.hh_role') }}
                        <select v-model="linkOf(h.id).role"><option v-for="role in ROLES" :key="role" :value="role">{{ t(`c_personal.hh_role_${role}`) }} · {{ t(`c_personal.hh_role_${role}_does`) }}</option></select>
                    </label>
                    <label>{{ t('c_personal.hh_relationship') }}
                        <select v-model="linkOf(h.id).relationship"><option value="">{{ t('c_personal.hro_rel_none') }}</option><option v-for="r in RELATIONSHIPS" :key="r" :value="r">{{ t(`c_personal.hro_rel_${r}`) }}</option></select>
                    </label>
                    <label><input v-model="linkOf(h.id).minor" type="checkbox"> {{ t('c_personal.hro_minor') }}</label>
                    <p class="muted">{{ t('c_personal.hro_minor_note') }}</p>
                    <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.hro_link_make') }}</button>
                </form>
                <ul v-if="h.link_invites && h.link_invites.length" class="settings-list">
                    <li v-for="l in h.link_invites" :key="l.id">
                        <p><strong>{{ l.name }}</strong> <span class="muted">· {{ l.email }} · {{ t(`c_personal.hh_role_${l.role}`) }}<template v-if="l.relationship"> · {{ relName(l.relationship) }}</template><template v-if="l.is_minor"> · {{ t('c_personal.hro_minor') }}</template></span></p>
                        <label>{{ t('c_personal.hro_link_label') }} <input type="text" readonly :value="l.url" @focus="$event.target.select()"></label>
                        <p class="muted">{{ t('c_personal.hro_link_until', { date: day(l.expires_at) }) }}</p>
                        <div class="cluster">
                            <button type="button" class="btn btn--secondary" @click="copyLink(l)">{{ copied === l.id ? t('c_personal.hro_link_copied') : t('c_personal.hro_link_copy') }}</button>
                            <button type="button" class="btn btn--ghost" :disabled="busy" @click="cancelLink(h, l)">{{ t('c_personal.hro_link_cancel') }}</button>
                        </div>
                    </li>
                </ul>
            </template>

            <h4>{{ t('c_personal.hhr_rule_title') }}</h4>
            <p class="muted">{{ t('c_personal.hhr_rule_note') }}</p>
            <label v-if="h.my_role === 'head'">{{ t('c_personal.hhr_rule_label') }}
                <select :value="h.decision_rule" :disabled="busy" @change="setRule(h, $event.target.value)">
                    <option v-for="rule in state.rules" :key="rule" :value="rule">{{ t(`c_personal.hhr_rule_${rule}`) }}</option>
                </select>
            </label>
            <p><strong v-if="h.my_role !== 'head'">{{ t(`c_personal.hhr_rule_${h.decision_rule}`) }}. </strong>{{ t(`c_personal.hhr_rule_${h.decision_rule}_does`) }}</p>

            <h4>{{ t('c_personal.hhr_next_title') }}</h4>
            <p class="muted">{{ t('c_personal.hhr_next_note') }}</p>
            <template v-if="h.my_role === 'head'">
                <label v-if="adults(h).length">{{ t('c_personal.hhr_next_label') }}
                    <select :value="h.successor_user_id || ''" :disabled="busy" @change="setNext(h, $event.target.value)">
                        <option value="">{{ t('c_personal.hhr_next_none') }}</option>
                        <option v-for="m in adults(h)" :key="m.user_id" :value="m.user_id">{{ m.name }}</option>
                    </select>
                </label>
                <p v-else class="muted">{{ t('c_personal.hhr_next_no_adults') }}</p>
            </template>
            <p v-else>{{ nextHead(h) ? t('c_personal.hhr_next_is', { name: nextHead(h).name }) : t('c_personal.hhr_next_none') }}</p>

            <h4>{{ t('c_personal.hhr_reg_title') }}</h4>
            <template v-if="h.registration">
                <p>{{ h.registration.community ? t('c_personal.hhr_reg_is', { community: h.registration.community }) : t('c_personal.hhr_reg_is_plain') }}
                    <Link :href="`/organizations/${h.registration.organization_id}`">{{ t('c_personal.hhr_reg_open') }}</Link></p>
                <template v-if="h.my_role === 'head'">
                    <p class="muted">{{ t('c_personal.hhr_reg_withdraw_note') }}</p>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="withdraw(h)">{{ t('c_personal.hhr_reg_withdraw') }}</button>
                </template>
            </template>
            <template v-else>
                <p>{{ t('c_personal.hhr_reg_private') }}</p>
                <details v-if="h.my_role === 'head'" @toggle="loadPlaces">
                    <summary>{{ t('c_personal.hhr_reg_button') }}</summary>
                    <p class="muted">{{ t('c_personal.hhr_reg_note') }}</p>
                    <p v-if="places && !places.length" class="muted">{{ t('c_personal.hhr_reg_no_places') }}</p>
                    <form v-else-if="places" class="cluster" @submit.prevent="register(h)">
                        <label>{{ t('c_personal.hhr_reg_place') }}
                            <select v-model="place[h.id]" required>
                                <option value="" disabled>{{ t('c_personal.hhr_reg_choose') }}</option>
                                <option v-for="p in places" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                        </label>
                        <button class="btn btn--primary" :disabled="busy || !place[h.id]">{{ t('c_personal.hhr_reg_button') }}</button>
                    </form>
                </details>
            </template>

            <h4>{{ t('c_personal.hh_shared_title') }}</h4>
            <p class="muted">{{ t('c_personal.hh_shared_note') }}</p>
            <ul class="settings-list">
                <li v-for="c in h.calendars" :key="c.id"><Link href="/workspace/calendar">{{ c.name }}</Link> <span class="muted">· {{ t('c_personal.hh_kind_calendar') }}</span></li>
                <li v-for="p in h.task_lists" :key="p.id"><Link href="/workspace/tasks">{{ p.name }}</Link> <span class="muted">· {{ t('c_personal.hh_kind_tasks') }}</span></li>
                <li v-if="h.notes"><Link href="/workspace/notes">{{ t('c_personal.hh_notes_count', { n: h.notes }) }}</Link></li>
                <li v-if="!h.calendars.length && !h.task_lists.length && !h.notes" class="muted">{{ t('c_personal.hh_nothing_shared') }}</li>
            </ul>
            <form v-if="h.my_role !== 'guest'" class="cluster" @submit.prevent="addSpace(h)">
                <label>{{ t('c_personal.hh_add_space') }}
                    <select v-model="spaceOf(h.id).kind"><option value="calendar">{{ t('c_personal.hh_kind_calendar') }}</option><option value="tasks">{{ t('c_personal.hh_kind_tasks') }}</option></select>
                </label>
                <label>{{ t('c_personal.hh_space_name') }} <input v-model="spaceOf(h.id).name" required maxlength="80"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.hh_add') }}</button>
            </form>

            <HouseholdFiles :household-id="h.id" />
        </section>

        <section class="app-setting-card">
            <h3>{{ t('c_personal.hh_another') }}</h3>
            <p class="muted">{{ t('c_personal.hh_another_note') }}</p>
            <form class="cluster" @submit.prevent="create">
                <label>{{ t('c_personal.hh_name') }} <input v-model="newName" required maxlength="120"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.hh_create') }}</button>
            </form>
        </section>
    </SettingsShell>
</template>
