<script setup>
/**
 * Personal/MapSettings — lane atlas-boot (W-0693, W-0718).
 *
 * A person puts themselves on the Atlas as one nameless point, or takes themselves off. The person
 * who acts for an organization shows its place, or stops. The node operator lists this node, and
 * chooses the map background and the people-layer grid. Everyone signed in reads the page.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import BasemapChoiceForm from '@/Components/Map/BasemapChoiceForm.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    ready: Boolean,
    is_operator: Boolean,
    on_map: Boolean,
    people_shown: Number,
    grid_degrees: Number,
    k_floor: Number,
    background: Object,
    organizations: Array,
    node_listed: Boolean,
});
const { t } = useI18n();
const state = ref({ ...props, organizations: (props.organizations || []).map(o => ({ ...o })) });
const grid = ref(props.grid_degrees);
const floor = ref(props.k_floor);
const busy = ref(false), error = ref(''), notice = ref('');

async function call(method, path, body, said) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.atb_save_failed'));
        state.value = { ...j, organizations: (j.organizations || []).map(o => ({ ...o })) };
        grid.value = j.grid_degrees; floor.value = j.k_floor;
        if (said) notice.value = said;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const setMe = (on) => call('POST', '/settings/map/presence', { on }, on ? t('c_personal.atb_me_on_said') : t('c_personal.atb_me_off_said'));
const setOrg = (o, on) => call('POST', `/settings/map/organizations/${o.id}`, { on }, t('c_personal.atb_saved'));
const setNode = (on) => call('POST', '/settings/map/node', { on }, t('c_personal.atb_saved'));
const saveLayer = () => call('PUT', '/settings/map/layer', {
    grid_degrees: grid.value === '' || grid.value === null ? null : Number(grid.value),
    k_floor: floor.value === '' || floor.value === null ? null : Number(floor.value),
}, t('c_personal.atb_saved'));
</script>

<template>
    <SettingsShell current="map" :title="t('c_personal.atb_title')">
        <template #intro>{{ t('c_personal.atb_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="settings-notice">{{ t('c_personal.atb_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="atb-me">
            <h3 id="atb-me">{{ t('c_personal.atb_me_title') }}</h3>
            <p>{{ state.on_map ? t('c_personal.atb_me_on') : t('c_personal.atb_me_off') }}</p>
            <p class="muted">{{ t('c_personal.atb_me_note', { floor: state.k_floor }) }}</p>
            <div class="cluster">
                <Btn v-if="!state.on_map" variant="primary" :disabled="busy || !state.ready" @click="setMe(true)">{{ t('c_personal.atb_me_put') }}</Btn>
                <Btn v-else variant="secondary" :disabled="busy" @click="setMe(false)">{{ t('c_personal.atb_me_remove') }}</Btn>
                <Btn :as="Link" href="/atlas" variant="ghost">{{ t('c_personal.atb_open_atlas') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="atb-orgs">
            <h3 id="atb-orgs">{{ t('c_personal.atb_orgs_title') }}</h3>
            <p class="muted">{{ t('c_personal.atb_orgs_note') }}</p>
            <p v-if="!state.organizations.length">{{ t('c_personal.atb_orgs_none') }}</p>
            <ul v-else class="settings-list">
                <li v-for="o in state.organizations" :key="o.id" class="cluster" style="justify-content: space-between">
                    <span><strong>{{ o.name }}</strong> <span class="muted">{{ o.listed ? t('c_personal.atb_shown') : t('c_personal.atb_hidden') }}</span></span>
                    <Btn size="sm" :variant="o.listed ? 'secondary' : 'primary'" :disabled="busy" @click="setOrg(o, !o.listed)">{{ o.listed ? t('c_personal.atb_hide') : t('c_personal.atb_show') }}</Btn>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="atb-node">
            <h3 id="atb-node">{{ t('c_personal.atb_node_title') }}</h3>
            <p class="muted">{{ t('c_personal.atb_node_note') }}</p>
            <p>{{ state.node_listed ? t('c_personal.atb_node_on') : t('c_personal.atb_node_off') }}</p>
            <p v-if="!state.is_operator" class="muted">{{ t('c_personal.atb_operator_only') }}</p>
            <div v-else class="cluster">
                <Btn :variant="state.node_listed ? 'secondary' : 'primary'" :disabled="busy" @click="setNode(!state.node_listed)">{{ state.node_listed ? t('c_personal.atb_hide') : t('c_personal.atb_node_list') }}</Btn>
            </div>
        </section>

        <BasemapChoiceForm :background="state.background" :can-edit="state.is_operator" />

        <section class="app-setting-card" aria-labelledby="atb-layer">
            <h3 id="atb-layer">{{ t('c_personal.atb_layer_title') }}</h3>
            <p class="muted">{{ t('c_personal.atb_layer_note') }}</p>
            <Field :label="t('c_personal.atb_grid')" :hint="t('c_personal.atb_grid_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="grid" class="field-input" type="number" step="0.1" min="0.1" max="10" :disabled="!state.is_operator" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_personal.atb_floor')" :hint="t('c_personal.atb_floor_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="floor" class="field-input" type="number" step="1" min="1" :disabled="!state.is_operator" :aria-describedby="describedBy" />
                </template>
            </Field>
            <p class="muted">{{ t('c_personal.atb_people_shown', { n: state.people_shown }) }}</p>
            <div v-if="state.is_operator" class="cluster">
                <Btn variant="primary" :disabled="busy" @click="saveLayer">{{ t('c_personal.atb_layer_save') }}</Btn>
            </div>
        </section>
    </SettingsShell>
</template>
