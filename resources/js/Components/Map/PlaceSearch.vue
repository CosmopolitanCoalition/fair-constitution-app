<script setup>
/**
 * Map/PlaceSearch — W-1116 (from W-0693). Finds a place of this box by name. Emits the chosen
 * place. The node uses it: its operator names the place, and the home place is never filled in.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

defineProps({ chosen: { type: Object, default: null } });
const emit = defineEmits(['choose']);
const { t } = useI18n();
const query = ref(''), results = ref([]), searched = ref(false);

async function search() {
    const q = query.value.trim();
    searched.value = false; results.value = [];
    if (q.length < 2) return;
    try {
        const r = await fetch('/civic/jurisdictions/search?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        results.value = Array.isArray(j.results) ? j.results : [];
    } catch { results.value = []; }
    searched.value = true;
}
function choose(p) { results.value = []; searched.value = false; emit('choose', { id: p.id, name: p.name }); }
</script>

<template>
    <form class="me-form" data-test="atb-node-place" @submit.prevent="search">
        <Field :label="t('c_personal.atb_node_place')" :hint="t('c_personal.mpc_node_place_hint')">
            <template #control="{ id, describedBy }">
                <input :id="id" v-model="query" class="field-input" type="search" autocomplete="off" :aria-describedby="describedBy" />
            </template>
        </Field>
        <div><Btn type="submit" variant="secondary" size="sm" :disabled="query.trim().length < 2">{{ t('c_personal.atb_node_place_search') }}</Btn></div>
        <p v-if="chosen" role="status" class="frame-row-s">{{ t('c_personal.atb_node_place_chosen', { place: chosen.name }) }}</p>
        <p v-if="searched && !results.length" role="status" class="frame-row-s">{{ t('c_personal.atb_node_place_none') }}</p>
        <ul v-if="results.length" class="frame-list" :aria-label="t('c_personal.atb_node_place_results')">
            <li v-for="p in results" :key="p.id" class="frame-row">
                <span class="frame-row-main">
                    <span class="frame-row-t">{{ p.name }}</span>
                    <span v-if="p.parent_name" class="frame-row-s">{{ p.parent_name }}</span>
                </span>
                <span class="frame-row-end"><Btn type="button" variant="secondary" size="sm" @click="choose(p)">{{ t('c_personal.atb_node_place_choose') }}</Btn></span>
            </li>
        </ul>
    </form>
</template>
