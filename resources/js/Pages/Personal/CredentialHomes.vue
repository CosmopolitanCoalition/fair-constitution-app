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
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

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
const statusText = h => t(`c_personal.crh_status_${h.status}`);
</script>

<template>
    <SettingsShell current="keys" :title="t('c_personal.crh_title')">
        <template #intro>{{ t('c_personal.crh_intro') }}</template>

        <p v-if="error" role="alert" class="app-error">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="warning" role="alert" class="app-setting-card"><strong>{{ warning }}</strong> {{ t('c_personal.crh_change_secret') }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.crh_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="crh-homes-title">
            <h2 id="crh-homes-title">{{ t('c_personal.crh_homes_title') }}</h2>
            <p>{{ t('c_personal.crh_homes_body') }}</p>
            <p v-if="!(state.homes || []).length" class="muted">{{ t('c_personal.crh_no_homes') }}</p>
            <ul>
                <li v-for="h in state.homes || []" :key="h.id">
                    <strong>{{ h.node }}</strong> {{ statusText(h) }}
                    <span v-if="h.status === 'active'" class="muted"> · {{ t('c_personal.crh_holds', { n: h.held }) }}</span>
                    <span v-if="h.selection === 'connections'" class="muted"> · {{ t('c_personal.crh_only_some', { list: h.connections.join(', ') }) }}</span>
                    <span v-if="h.waiting && h.status === 'active'" class="muted"> · {{ t('c_personal.crh_waiting') }}</span>
                    <p v-if="h.problem" class="muted">{{ h.problem }}</p>
                    <p v-if="h.may_remain" role="alert"><strong>{{ t('c_personal.crh_may_remain', { node: h.node }) }}</strong> {{ t('c_personal.crh_change_secret') }}</p>
                    <Btn v-if="h.status !== 'removed'" variant="secondary" :disabled="busy" @click="remove(h)">{{ t('c_personal.crh_remove') }}</Btn>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="crh-add-title">
            <h2 id="crh-add-title">{{ t('c_personal.crh_add_title') }}</h2>
            <p>{{ t('c_personal.crh_add_body') }}</p>
            <p v-if="!(state.choices || []).length" class="muted">{{ t('c_personal.crh_no_choices') }} <a href="/node/sharing">{{ t('c_personal.crh_sharing_link') }}</a></p>
            <form v-else @submit.prevent="add">
                <Field :label="t('c_personal.crh_node')"><template #control="{ id }">
                    <select :id="id" v-model="form.link_id" required class="field-input">
                        <option value="" disabled>{{ t('c_personal.crh_pick_node') }}</option>
                        <option v-for="c in state.choices" :key="c.link_id" :value="c.link_id">{{ c.node }}</option>
                    </select>
                </template></Field>
                <fieldset>
                    <legend>{{ t('c_personal.crh_what') }}</legend>
                    <label><input v-model="form.selection" type="radio" value="all"> {{ t('c_personal.crh_all') }}</label>
                    <label><input v-model="form.selection" type="radio" value="connections"> {{ t('c_personal.crh_some') }}</label>
                    <div v-if="form.selection === 'connections'">
                        <p v-if="!(state.connections || []).length" class="muted">{{ t('c_personal.crh_no_connections') }}</p>
                        <CheckboxField v-for="c in state.connections || []" :key="c.key" :model-value="form.connections.includes(c.key)" @update:model-value="toggle(c.key)">{{ c.name }}</CheckboxField>
                    </div>
                </fieldset>
                <p v-if="chosen" role="note"><strong>{{ t('c_personal.crh_confirm', { node: chosen.node }) }}</strong></p>
                <Field :label="t('c_personal.crh_password')"><template #control="{ id }"><input :id="id" v-model="form.password" type="password" autocomplete="current-password" required class="field-input"></template></Field>
                <Field v-if="twoFactorOn" :label="t('c_personal.crh_code')"><template #control="{ id }"><input :id="id" v-model="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
                <Btn type="submit" :disabled="busy || !form.link_id || !form.password">{{ t('c_personal.crh_add_button') }}</Btn>
            </form>
        </section>

        <section v-if="(state.credentials || []).length" class="app-setting-card" aria-labelledby="crh-renew-title">
            <h2 id="crh-renew-title">{{ t('c_personal.crh_renew_title') }}</h2>
            <p>{{ t('c_personal.crh_renew_body') }}</p>
            <ul>
                <li v-for="c in state.credentials" :key="c.id">
                    <Field :label="c.name"><template #control="{ id }">
                        <select :id="id" :value="c.renewed_by || ''" :disabled="busy" class="field-input" @change="setRenewer(c.id, $event.target.value)">
                            <option value="">{{ t('c_personal.crh_this_node') }}</option>
                            <option v-for="r in state.renewers || []" :key="r.server_id" :value="r.server_id">{{ r.node }}</option>
                        </select>
                    </template></Field>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
