<script setup>
/**
 * Sharing/WhoCanSee — the "Who can see this" control of one item or one profile field (W-0504).
 *
 * It opens on request and then reads the audience from the server. The owner ticks the rings:
 * a household, an organization, named people, the community, everyone. Nothing ticked means only me.
 * The server decides who sees the item at each read. This control only sets the choice.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { wordLabel } from '@/lib/relationshipWords'; // relationship-roles lane (W-0492)

const props = defineProps({
    kind: { type: String, required: true },
    id: { type: String, required: true },
});
const emit = defineEmits(['saved']);
const { t, te } = useI18n();

const view = ref(null); // what the server said: fixed, household, options
const picked = ref({ households: {}, guests: {}, organizations: {}, people: {}, relationships: {}, community: false, public: false });
const busy = ref(false), error = ref(''), notice = ref('');
const uid = `aur-${Math.random().toString(36).slice(2, 9)}`;

function fill(data) {
    view.value = data;
    const p = { households: {}, guests: {}, organizations: {}, people: {}, relationships: {}, community: false, public: false };
    for (const r of data.rings) {
        if (r.ring === 'household') { p.households[r.ring_id] = true; p.guests[r.ring_id] = !!r.guests; }
        else if (r.ring === 'organization') p.organizations[r.ring_id] = true;
        else if (r.ring === 'people') p.people[r.ring_id] = true;
        else if (r.ring === 'relationship') p.relationships[r.word] = true; // relationship-roles lane (W-0492)
        else if (r.ring === 'community') p.community = true;
        else if (r.ring === 'public') p.public = true;
    }
    picked.value = p;
}
async function load() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const q = new URLSearchParams({ kind: props.kind, id: props.id });
        const res = await fetch(`/settings/audience/item?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const body = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(body.message || t('c_personal.aur_failed'));
        fill(body.data);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
function opened(event) {
    if (event.target.open && !view.value && !busy.value) load();
}
const rings = computed(() => {
    const p = picked.value, out = [];
    for (const [id, on] of Object.entries(p.households)) if (on) out.push({ ring: 'household', ring_id: id, guests: !!p.guests[id] });
    for (const [id, on] of Object.entries(p.organizations)) if (on) out.push({ ring: 'organization', ring_id: id });
    for (const [id, on] of Object.entries(p.people)) if (on) out.push({ ring: 'people', ring_id: id });
    for (const [word, on] of Object.entries(p.relationships)) if (on) out.push({ ring: 'relationship', word }); // relationship-roles lane (W-0492)
    if (p.community) out.push({ ring: 'community' });
    if (p.public) out.push({ ring: 'public' });
    return out;
});
async function save() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const res = await csrfFetch('/settings/audience/item', {
            method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ kind: props.kind, id: props.id, rings: rings.value }),
        }, t);
        const body = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(body.message || t('c_personal.aur_failed'));
        fill(body.data);
        notice.value = rings.value.length ? t('c_personal.aur_saved') : t('c_personal.aur_saved_private');
        emit('saved', body.data);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
function onlyMe() {
    picked.value = { households: {}, guests: {}, organizations: {}, people: {}, relationships: {}, community: false, public: false };
}
const nothingToPick = computed(() => {
    const o = view.value?.options;
    return !!o && !o.households.length && !o.organizations.length && !o.people.length && !(o.relationships || []).length && !o.community && !o.public;
});
</script>

<template>
    <details class="aur" @toggle="opened">
        <summary>{{ t('c_personal.aur_title') }}</summary>
        <p v-if="busy && !view" class="muted" role="status">{{ t('c_personal.aur_loading') }}</p>
        <template v-if="view">
            <p v-if="view.fixed">{{ t('c_personal.aur_fixed', { name: view.household }) }}</p>
            <form v-else @submit.prevent="save">
                <p class="muted">{{ rings.length ? t('c_personal.aur_now_shared') : t('c_personal.aur_now_private') }}</p>
                <p v-if="nothingToPick" class="muted">{{ t('c_personal.aur_nothing') }}</p>
                <fieldset v-if="view.options.households.length">
                    <legend>{{ t('c_personal.aur_households') }}</legend>
                    <div v-for="h in view.options.households" :key="h.id">
                        <label><input v-model="picked.households[h.id]" type="checkbox"> {{ h.name }}</label>
                        <!-- Lane audience-rings: a whole kind of thing is never opened to guests. -->
                        <label v-if="picked.households[h.id] && kind !== 'data_class'" class="aur-sub"><input v-model="picked.guests[h.id]" type="checkbox"> {{ t('c_personal.aur_guests') }}</label>
                    </div>
                </fieldset>
                <fieldset v-if="view.options.organizations.length">
                    <legend>{{ t('c_personal.aur_organizations') }}</legend>
                    <label v-for="o in view.options.organizations" :key="o.id"><input v-model="picked.organizations[o.id]" type="checkbox"> {{ o.name }}</label>
                </fieldset>
                <fieldset v-if="view.options.people.length">
                    <legend>{{ t('c_personal.aur_people') }}</legend>
                    <label v-for="p in view.options.people" :key="p.id"><input v-model="picked.people[p.id]" type="checkbox"> {{ p.name }}</label>
                </fieldset>
                <!-- relationship-roles lane (W-0492): everyone the owner names with a word, read at each look. -->
                <fieldset v-if="(view.options.relationships || []).length">
                    <legend>{{ t('c_personal.rrl_tie_aur_legend') }}</legend>
                    <label v-for="w in view.options.relationships" :key="w"><input v-model="picked.relationships[w]" type="checkbox"> {{ wordLabel(t, te, w) }}</label>
                </fieldset>
                <fieldset v-if="view.options.community || view.options.public">
                    <legend>{{ t('c_personal.aur_wider') }}</legend>
                    <label v-if="view.options.community"><input v-model="picked.community" type="checkbox"> {{ t('c_personal.aur_community') }}</label>
                    <label v-if="view.options.public"><input v-model="picked.public" type="checkbox" :aria-describedby="`${uid}-public`"> {{ t('c_personal.aur_public') }}</label>
                    <p v-if="view.options.public" :id="`${uid}-public`" class="muted">{{ t('c_personal.aur_public_hint') }}</p>
                </fieldset>
                <div class="app-setting-actions">
                    <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.aur_save') }}</button>
                    <button type="button" class="btn btn--secondary" :disabled="busy || !rings.length" @click="onlyMe">{{ t('c_personal.aur_only_me') }}</button>
                </div>
            </form>
        </template>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </details>
</template>

<style scoped>
.aur { margin-block: 0.5rem; }
.aur summary { cursor: pointer; }
.aur fieldset { margin-block: 0.5rem; }
.aur label { display: block; margin-block: 0.25rem; }
.aur-sub { margin-inline-start: 1.5rem; }
</style>
