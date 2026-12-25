<script setup>
/**
 * Personal/MapSettings — lane atlas-boot (W-0693, W-0718).
 *
 * A person, an organization and this box each choose how they show on the map (W-1116,
 * Components/Map/MapChoiceFlow.vue): hidden, counted, an area or a closer square, who sees it and
 * what shows. The node operator also chooses the map background and the people-layer grid.
 * Everyone signed in reads the page.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import MapChoiceFlow from '@/Components/Map/MapChoiceFlow.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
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
    choice: Object,
    node_choice: Object,
    groups: Object,
    k_floor_least: Number,
});
const { t } = useI18n();
const state = ref({ ...props, organizations: (props.organizations || []).map(o => ({ ...o })) });
const grid = ref(props.grid_degrees);
const floor = ref(props.k_floor);
const busy = ref(false), error = ref(''), notice = ref('');

function take(j) {
    state.value = { ...j, organizations: (j.organizations || []).map(o => ({ ...o })) };
    grid.value = j.grid_degrees; floor.value = j.k_floor;
}
async function call(method, path, body, said) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.atb_save_failed'));
        take(j);
        if (said) notice.value = said;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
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
            <p class="frame-row-s">{{ t('c_personal.mpc_me_note') }}</p>
            <MapChoiceFlow v-if="state.choice" :choice="state.choice" :name="t('c_personal.mpc_you')" :groups="state.groups" :floor="state.k_floor" @saved="take" />
            <FlowLaunchCards surface="me.map" />
        </section>

        <section class="frame-card" aria-labelledby="atb-orgs">
            <div class="frame-card-head"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span><h2 id="atb-orgs">{{ t('c_personal.atb_orgs_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.atb_orgs_note') }}</p>
            <EmptyState v-if="!state.organizations.length" icon="building" :title="t('c_personal.atb_orgs_none')" :body="t('c_me.map_orgs_none_body')">
                <Link href="/organizations" class="btn btn--ghost btn--sm">{{ t('c_me.map_open_orgs') }}</Link>
            </EmptyState>
            <template v-for="o in state.organizations" v-else :key="o.id">
                <MapChoiceFlow v-if="o.choice" :choice="o.choice" :name="o.name" @saved="take" />
            </template>
        </section>

        <section class="frame-card" aria-labelledby="atb-node">
            <div class="frame-card-head"><span class="frame-mk sp-box" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="atb-node">{{ t('c_personal.atb_node_title') }}</h2></div>
            <p class="frame-row-s">{{ t('c_personal.mpc_node_note') }}</p>
            <MapChoiceFlow v-if="state.node_choice" :choice="state.node_choice" :name="t('c_personal.atb_node_title')" @saved="take" />
            <p v-else class="frame-row-s">{{ state.node_listed ? t('c_personal.atb_node_on') : t('c_personal.atb_node_off') }} {{ t('c_personal.atb_operator_only') }}</p>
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
                            <input :id="id" v-model="floor" class="field-input" type="number" step="1" :min="state.k_floor_least || 3" :disabled="!state.is_operator" :aria-describedby="describedBy" />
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
