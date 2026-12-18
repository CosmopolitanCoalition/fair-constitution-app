<script setup>
/* The device panel of a display (W-0555): the devices the person connected, with on, off and a level.
   Devices connected directly go through their own template actions. Devices in Home Assistant go
   through the same allow-listed actions as the Home and TV page. A guest display has no panel:
   the node refuses a guest. */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { wapi } from '@/lib/workspaceApi';
import HomeIcon from '@/Components/Household/HomeIcon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

const { t, te } = useI18n();
const direct = ref([]), home = ref([]);
const busy = ref(false), error = ref(''), loaded = ref(false);
const levels = ref({}); // the level a person picked, by device

/* Home Assistant kinds the panel offers on, off and a level for. The Home and TV page has the rest. */
const HOME_KINDS = ['light', 'switch', 'fan', 'media_player'];
const kindOf = d => d.entity_id.split('.')[0];

async function load() {
    try {
        const r = await fetch('/display/shell/devices', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) direct.value = (await r.json()).devices || [];
    } catch { /* The list stays as it is. */ }
    /* Home Assistant is one of the ways to connect devices. With none connected this part stays empty. */
    try { home.value = (await wapi('/svc/devices')).data.filter(d => HOME_KINDS.includes(kindOf(d))); } catch { home.value = []; }
    loaded.value = true;
}
onMounted(load);

async function act(d, action, value = null) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch('/display/shell/devices/act', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ key: d.key, action, value }) });
        if (!r.ok) throw new Error((await r.json().catch(() => ({}))).message || t('c_personal.failed'));
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function homeAct(d, service, data = {}) {
    busy.value = true; error.value = '';
    try { await wapi('/svc/devices/act', 'POST', { entity_id: d.entity_id, service, data }); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
/* A light takes its level as a brightness in percent. A player takes it as a volume from 0 to 1. */
const homeHasLevel = d => ['light', 'media_player'].includes(kindOf(d));
const homeLevel = d => {
    if (kindOf(d) === 'light') return Math.round(((d.attributes?.brightness ?? 0) / 255) * 100);
    return Math.round((d.attributes?.volume_level ?? 0) * 100);
};
const setHomeLevel = (d, pct) => kindOf(d) === 'light' ? homeAct(d, 'turn_on', { brightness_pct: pct }) : homeAct(d, 'volume_set', { volume_level: pct / 100 });
/* Lane R2: a state of Home Assistant in plain words, and a mark for each kind. */
const stateWord = s => (te(`c_hhpages.dev_state_${s}`) ? t(`c_hhpages.dev_state_${s}`) : s);
const ICON = { light: 'light', switch: 'plug', fan: 'fan', media_player: 'tv' };
</script>

<template>
    <div class="dvp">
        <p v-if="error" role="alert" class="hh-msg hh-msg--error"><HomeIcon name="alert-triangle" /><span>{{ error }}</span></p>
        <EmptyState v-if="loaded && !direct.length && !home.length" icon="home" :title="t('c_personal.scp_dev_none')">
            <a href="/connections/services" class="btn btn--secondary btn--sm">{{ t('c_personal.scp_dev_connect') }}</a>
        </EmptyState>
        <ul class="frame-list">
            <li v-for="d in direct" :key="d.key" class="frame-row">
                <span class="hh-lead" aria-hidden="true"><HomeIcon name="plug" /></span>
                <span class="frame-row-main"><span class="frame-row-t">{{ d.name }}</span><span class="frame-row-s">{{ d.kind }}</span></span>
                <span class="frame-row-end hh-transport">
                    <button v-if="d.on" type="button" class="btn btn--secondary" :disabled="busy" @click="act(d, 'on')"><HomeIcon name="power" />{{ t('c_personal.dev_on') }}</button>
                    <button v-if="d.off" type="button" class="btn btn--secondary" :disabled="busy" @click="act(d, 'off')">{{ t('c_personal.dev_off') }}</button>
                    <label v-if="d.level" class="dvp-level">
                        <span>{{ t('c_personal.scp_dev_level') }}</span>
                        <input type="range" :min="d.level_min" :max="d.level_max" :value="levels[d.key] ?? d.level_min" :disabled="busy" :aria-label="d.level_label || t('c_personal.scp_dev_level')"
                            @change="levels[d.key] = Number($event.target.value); act(d, 'level', levels[d.key])">
                    </label>
                </span>
            </li>
            <li v-for="d in home" :key="d.entity_id" class="frame-row">
                <span class="hh-lead" aria-hidden="true"><HomeIcon :name="ICON[kindOf(d)] || 'power'" /></span>
                <span class="frame-row-main"><span class="frame-row-t">{{ d.name }}</span><span class="frame-row-s">{{ stateWord(d.state) }}</span></span>
                <span class="frame-row-end hh-transport">
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="homeAct(d, 'turn_on')"><HomeIcon name="power" />{{ t('c_personal.dev_on') }}</button>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="homeAct(d, 'turn_off')">{{ t('c_personal.dev_off') }}</button>
                    <label v-if="homeHasLevel(d)" class="dvp-level">
                        <span>{{ t('c_personal.scp_dev_level') }}</span>
                        <input type="range" min="0" max="100" :value="homeLevel(d)" :disabled="busy" @change="setHomeLevel(d, Number($event.target.value))">
                    </label>
                </span>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.dvp { display: flex; flex-direction: column; gap: var(--space-3); }
.dvp-level { display: inline-flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; }
.dvp-level input { inline-size: min(12rem, 60vw); min-block-size: var(--frame-target, var(--target-min)); accent-color: var(--gov-gold); }
</style>
