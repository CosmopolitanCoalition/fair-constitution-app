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
import MePage from '@/Components/Me/MePage.vue';
import BasemapChoiceForm from '@/Components/Map/BasemapChoiceForm.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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
const setNode = (on, placeId = null) => call('POST', '/settings/map/node', placeId ? { on, place_id: placeId } : { on }, t('c_personal.atb_saved'));

// The place picker of the box point (W-0693): the operator searches the places of this box by
// name and chooses one. With no place chosen the home place of the operator is used.
const placeQuery = ref(''), placeResults = ref([]), placeChosen = ref(null), placeSearched = ref(false);
async function searchPlaces() {
    const q = placeQuery.value.trim();
    placeSearched.value = false; placeResults.value = [];
    if (q.length < 2) return;
    try {
        const r = await fetch('/civic/jurisdictions/search?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        placeResults.value = Array.isArray(j.results) ? j.results : [];
    } catch (e) { placeResults.value = []; }
    placeSearched.value = true;
}
function choosePlace(p) { placeChosen.value = p; placeResults.value = []; placeSearched.value = false; }
function listNode() { return setNode(true, placeChosen.value ? placeChosen.value.id : null); }
const saveLayer = () => call('PUT', '/settings/map/layer', {
    grid_degrees: grid.value === '' || grid.value === null ? null : Number(grid.value),
    k_floor: floor.value === '' || floor.value === null ? null : Number(floor.value),
}, t('c_personal.atb_saved'));
</script>

<template>
    <MePage settings :title="t('c_personal.atb_title')">
        <template #intro>{{ t('c_personal.atb_intro') }}</template>
        <template #actions>
            <Link href="/atlas" class="btn btn--ghost btn--sm"><Icon name="map" size="sm" />{{ t('c_personal.atb_open_atlas') }}</Link>
        </template>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="!state.ready" class="settings-notice"><Icon name="clock" size="sm" /> {{ t('c_personal.atb_not_ready') }}</p>

        <section class="frame-card" aria-labelledby="atb-me">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="map-pin" size="sm" /></span><h2 id="atb-me">{{ t('c_personal.atb_me_title') }}</h2></div>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ state.on_map ? t('c_personal.atb_me_on') : t('c_personal.atb_me_off') }}</span>
                        <span class="frame-row-s">{{ t('c_personal.atb_me_note', { floor: state.k_floor }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="state.on_map" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.atb_shown') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.atb_hidden') }}</span>
                        <Btn v-if="!state.on_map" variant="primary" size="sm" :disabled="busy || !state.ready" @click="setMe(true)">{{ t('c_personal.atb_me_put') }}</Btn>
                        <Btn v-else variant="secondary" size="sm" :disabled="busy" @click="setMe(false)">{{ t('c_personal.atb_me_remove') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="atb-orgs">
            <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span><h2 id="atb-orgs">{{ t('c_personal.atb_orgs_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.atb_orgs_note') }}</p>
            <EmptyState v-if="!state.organizations.length" icon="building" :title="t('c_personal.atb_orgs_none')" :body="t('c_me.map_orgs_none_body')">
                <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_me.map_open_orgs') }}</Link>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="o in state.organizations" :key="o.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ o.name }}</span></span>
                    <span class="frame-row-end">
                        <span v-if="o.listed" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.atb_shown') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.atb_hidden') }}</span>
                        <Btn size="sm" :variant="o.listed ? 'secondary' : 'primary'" :disabled="busy" @click="setOrg(o, !o.listed)">{{ o.listed ? t('c_personal.atb_hide') : t('c_personal.atb_show') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="atb-node">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="atb-node">{{ t('c_personal.atb_node_title') }}</h2></div>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ state.node_listed ? t('c_personal.atb_node_on') : t('c_personal.atb_node_off') }}</span>
                        <span class="frame-row-s">{{ t('c_personal.atb_node_note') }}</span>
                        <span v-if="!state.is_operator" class="frame-row-s">{{ t('c_personal.atb_operator_only') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="state.node_listed" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.atb_shown') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.atb_hidden') }}</span>
                        <Btn v-if="state.is_operator" size="sm" :variant="state.node_listed ? 'secondary' : 'primary'" :disabled="busy" @click="state.node_listed ? setNode(false) : listNode()">{{ state.node_listed ? t('c_personal.atb_hide') : t('c_personal.atb_node_list') }}</Btn>
                    </span>
                </li>
            </ul>
            <form v-if="state.is_operator" class="me-form" data-test="atb-node-place" @submit.prevent="searchPlaces">
                <Field :label="t('c_personal.atb_node_place')" :hint="t('c_personal.atb_node_place_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="placeQuery" class="field-input" type="search" autocomplete="off" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <div><Btn type="submit" variant="secondary" size="sm" :disabled="busy || placeQuery.trim().length < 2">{{ t('c_personal.atb_node_place_search') }}</Btn></div>
                <p v-if="placeChosen" role="status" class="frame-row-s">
                    {{ t('c_personal.atb_node_place_chosen', { place: placeChosen.name }) }}
                    <Btn variant="primary" size="sm" :disabled="busy" @click="listNode">{{ state.node_listed ? t('c_personal.atb_node_place_move') : t('c_personal.atb_node_list') }}</Btn>
                </p>
                <p v-if="placeSearched && !placeResults.length" class="frame-row-s">{{ t('c_personal.atb_node_place_none') }}</p>
                <ul v-if="placeResults.length" class="frame-list" :aria-label="t('c_personal.atb_node_place_results')">
                    <li v-for="p in placeResults" :key="p.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ p.name }}</span>
                            <span v-if="p.parent_name" class="frame-row-s">{{ p.parent_name }}</span>
                        </span>
                        <span class="frame-row-end"><Btn type="button" variant="secondary" size="sm" @click="choosePlace(p)">{{ t('c_personal.atb_node_place_choose') }}</Btn></span>
                    </li>
                </ul>
            </form>
        </section>

        <BasemapChoiceForm :background="state.background" :can-edit="state.is_operator" />

        <section class="frame-card" aria-labelledby="atb-layer">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="atb-layer">{{ t('c_personal.atb_layer_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.atb_layer_note') }}</p>
            <form class="me-form" @submit.prevent="saveLayer">
                <div class="me-form-pair">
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
                </div>
                <p class="frame-row-s">{{ t('c_personal.atb_people_shown', { n: state.people_shown }) }}</p>
                <p v-if="!state.is_operator" class="frame-row-s">{{ t('c_personal.atb_operator_only') }}</p>
                <div v-else><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.atb_layer_save') }}</Btn></div>
            </form>
        </section>
    </MePage>
</template>
