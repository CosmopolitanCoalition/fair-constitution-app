<script setup>
/**
 * The time zone of the person, on the "Seeing and hearing" settings. The owner can give the clock of this box the
 * same one: the clock in the corner of its screen follows it. The words of the assistant and the calendar use the person's.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const st = ref(null), busy = ref(false), said = ref(''), bad = ref('');
const URL_CLOCK = '/settings/appearance/clock';
const here = (() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch { return ''; } })();
const zones = computed(() => {
    let all = [];
    try { all = Intl.supportedValuesOf('timeZone'); } catch { /* an old browser: the two known ones */ }
    return [...new Set([st.value?.zone, st.value?.box_zone, here, ...all].filter(Boolean))];
});
const show = z => z.replaceAll('_', ' ');
onMounted(async () => {
    try { const r = await fetch(URL_CLOCK, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (r.ok) st.value = await r.json(); } catch { /* the group stays away */ }
});
async function save(timezone, box = false) {
    busy.value = true; said.value = ''; bad.value = '';
    try {
        const r = await csrfFetch(URL_CLOCK, { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(box ? { timezone, box } : { timezone }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_pagewords.change_not_saved'));
        // The box sets its clock in the next second, so its answer still names the old zone.
        st.value = box ? { ...j, box_zone: timezone } : j;
        said.value = t('c_personal.apc_saved');
    } catch (e) { bad.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <div v-if="st" class="look-group">
        <h3 id="apc-zone">{{ t('c_personal.apc_zone_title') }}</h3>
        <p class="muted">{{ t('c_personal.apc_zone_body') }}</p>
        <p><select class="field-input" aria-labelledby="apc-zone" :value="st.zone" :disabled="busy" @change="save($event.target.value)">
            <option v-for="z in zones" :key="z" :value="z" data-no-i18n>{{ show(z) }}</option>
        </select></p>
        <template v-if="st.box_zone && st.box_zone !== st.zone">
            <p>{{ t('c_personal.apc_zone_box', { zone: show(st.box_zone) }) }}</p>
            <p><button type="button" class="btn" :disabled="busy" @click="save(st.zone, true)">{{ t('c_personal.apc_zone_box_same', { zone: show(st.zone) }) }}</button></p>
        </template>
        <p v-if="said" role="status">{{ said }}</p>
        <p v-if="bad" role="alert" class="field-error">{{ bad }}</p>
    </div>
</template>
