<script setup>
/**
 * Lane credential-homes (W-0681). Homes for my credentials.
 *
 * The owner chooses linked nodes where the same account lives. Each chosen node receives the owner
 * key sealed for that node only, and the sealed credentials: all of them, or those of chosen
 * connections. Adding a home asks for the password again, and the code when the second factor is
 * on. Removing a home tells the node to delete its copy. When the node does not answer, the page
 * says the copy may still be there and advises a new secret at the provider.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({ state: Object, twoFactorOn: Boolean });
const { t } = useI18n();
const state = ref(props.state || {});
const busy = ref(false), error = ref(''), notice = ref(''), warning = ref('');
const form = ref({ link_id: '', selection: 'all', connections: [], password: '', code: '' });
const chosen = computed(() => (state.value.choices || []).find(c => c.link_id === form.value.link_id) || null);

async function call(path, method, data) {
    busy.value = true; error.value = ''; notice.value = ''; warning.value = '';
    try {
        const r = await csrfFetch(`/connections/homes${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.crh_failed'));
        if (j.state) state.value = j.state;
        return j;
    } catch (e) {
        error.value = e.message;
        return null;
    } finally {
        busy.value = false;
    }
}

async function add() {
    const f = form.value;
    const out = await call('', 'POST', { link_id: f.link_id, selection: f.selection, connections: f.selection === 'connections' ? f.connections : [], password: f.password, code: f.code || null });
    form.value.password = ''; form.value.code = '';
    if (out) {
        form.value = { link_id: '', selection: 'all', connections: [], password: '', code: '' };
        notice.value = t('c_personal.crh_added');
    }
}

async function remove(home) {
    const out = await call(`/${home.id}`, 'DELETE');
    if (!out) return;
    if (out.result === 'confirmed') notice.value = t('c_personal.crh_removed_ok', { node: home.node });
    else warning.value = t('c_personal.crh_may_remain', { node: home.node });
}

const setRenewer = (credentialId, serverId) => call(`/renewer/${credentialId}`, 'PUT', { server_id: serverId || null });
const toggle = key => {
    const list = form.value.connections;
    form.value.connections = list.includes(key) ? list.filter(k => k !== key) : [...list, key];
};
// Lane R1b: the state of a home as a chip, an icon and a word.
const CHIPS = { active: ['frame-chip--ok', 'check'], removing: ['frame-chip--info', 'clock'], removed: ['frame-chip--muted', 'x'], refused: ['frame-chip--warn', 'alert-triangle'] };
const chip = h => CHIPS[h.status] || CHIPS.removed;
const statusText = h => (CHIPS[h.status] ? t(`c_me.crh_chip_${h.status}`) : t('c_me.crh_chip_removed'));
const whatOptions = computed(() => [{ value: 'all', label: t('c_personal.crh_all') }, { value: 'connections', label: t('c_personal.crh_some') }]);
</script>

<template>
    <MePage settings :title="t('c_personal.crh_title')">
        <template #intro>{{ t('c_personal.crh_intro') }}</template>

        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="warning" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> <strong>{{ warning }}</strong> {{ t('c_personal.crh_change_secret') }}</p>
        <p v-if="!state.ready" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_personal.crh_not_ready') }}</p>

        <section class="frame-card" aria-labelledby="crh-homes-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="home" size="sm" /></span><h2 id="crh-homes-title">{{ t('c_personal.crh_homes_title') }}</h2></div>
            <p>{{ t('c_personal.crh_homes_body') }}</p>
            <EmptyState v-if="!(state.homes || []).length" icon="home" :title="t('c_personal.crh_no_homes')">
                <a href="#crh-add-title" class="btn btn--ghost btn--sm">{{ t('c_personal.crh_add_title') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="h in state.homes" :key="h.id" class="frame-row crh-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ h.node }}</span>
                        <span v-if="h.status === 'active'" class="frame-row-s">{{ t('c_personal.crh_holds', { n: h.held }) }}</span>
                        <span v-if="h.selection === 'connections'" class="frame-row-s">{{ t('c_me.crh_only_some', { list: listText(h.connections) }) }}</span>
                        <span v-if="h.problem" class="frame-row-s">{{ h.problem }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chip(h)[0]"><Icon :name="chip(h)[1]" size="sm" />{{ statusText(h) }}</span>
                        <span v-if="h.waiting && h.status === 'active'" class="frame-chip frame-chip--info"><Icon name="clock" size="sm" />{{ t('c_me.crh_waiting') }}</span>
                        <Btn v-if="h.status !== 'removed'" variant="ghost" size="sm" :disabled="busy" @click="remove(h)">{{ t('c_personal.crh_remove') }}</Btn>
                    </span>
                    <p v-if="h.may_remain" role="alert" class="crh-warn"><Icon name="alert-triangle" size="sm" /> <strong>{{ t('c_personal.crh_may_remain', { node: h.node }) }}</strong> {{ t('c_personal.crh_change_secret') }}</p>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="crh-add-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="crh-add-title">{{ t('c_personal.crh_add_title') }}</h2></div>
            <p>{{ t('c_personal.crh_add_body') }}</p>
            <EmptyState v-if="!(state.choices || []).length" icon="globe" :title="t('c_me.crh_no_choices_title')" :body="t('c_personal.crh_no_choices')">
                <a href="/settings/sharing?part=links" class="btn btn--ghost btn--sm">{{ t('c_personal.crh_sharing_link') }}</a>
            </EmptyState>
            <form v-else class="me-form" @submit.prevent="add">
                <Field :label="t('c_personal.crh_node')"><template #control="{ id }">
                    <select :id="id" v-model="form.link_id" required class="select">
                        <option value="" disabled>{{ t('c_personal.crh_pick_node') }}</option>
                        <option v-for="c in state.choices" :key="c.link_id" :value="c.link_id">{{ c.node }}</option>
                    </select>
                </template></Field>
                <fieldset class="me-form">
                    <legend>{{ t('c_personal.crh_what') }}</legend>
                    <RadioGroup v-model="form.selection" :options="whatOptions" :label="t('c_personal.crh_what')" />
                    <div v-if="form.selection === 'connections'" class="me-form">
                        <p v-if="!(state.connections || []).length" class="frame-row-s">{{ t('c_personal.crh_no_connections') }}</p>
                        <CheckboxField v-for="c in state.connections || []" :key="c.key" :model-value="form.connections.includes(c.key)" @update:model-value="toggle(c.key)">{{ c.name }}</CheckboxField>
                    </div>
                </fieldset>
                <p v-if="chosen" role="note" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_personal.crh_confirm', { node: chosen.node }) }}</p>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.crh_password')"><template #control="{ id }"><input :id="id" v-model="form.password" type="password" autocomplete="current-password" required class="field-input"></template></Field>
                    <Field v-if="twoFactorOn" :label="t('c_personal.crh_code')"><template #control="{ id }"><input :id="id" v-model="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
                </div>
                <div><Btn type="submit" variant="primary" :disabled="busy || !form.link_id || !form.password">{{ t('c_personal.crh_add_button') }}</Btn></div>
            </form>
        </section>

        <section v-if="(state.credentials || []).length" class="frame-card" aria-labelledby="crh-renew-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="crh-renew-title">{{ t('c_personal.crh_renew_title') }}</h2></div>
            <p>{{ t('c_personal.crh_renew_body') }}</p>
            <ul class="frame-list">
                <li v-for="c in state.credentials" :key="c.id" class="frame-row">
                    <span class="frame-row-main"><span :id="`crh-renew-${c.id}`" class="frame-row-t">{{ c.name }}</span></span>
                    <span class="frame-row-end">
                        <select :value="c.renewed_by || ''" :disabled="busy" class="select" :aria-labelledby="`crh-renew-${c.id}`" @change="setRenewer(c.id, $event.target.value)">
                            <option value="">{{ t('c_personal.crh_this_node') }}</option>
                            <option v-for="r in state.renewers || []" :key="r.server_id" :value="r.server_id">{{ r.node }}</option>
                        </select>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.crh-row { flex-wrap: wrap; }
.crh-warn { flex-basis: 100%; margin: 0; }
</style>
