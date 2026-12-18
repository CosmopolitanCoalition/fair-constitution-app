<script setup>
/**
 * Home and TV (GET /workspace/devices). Lights, switches, climate, covers, locks, scenes and the TV,
 * read from the person's Home Assistant. Nothing here unlocks a door.
 *
 * Lane R2: the page sits in the one frame (Household space). Each kind of device is a card, each
 * device a row: its mark, its name, its state in words, and the actions at the row end. With no Home
 * Assistant, or when it does not answer, the page says so and links the page that connects it.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import '../../../css/cga/household.css';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HomeIcon from '@/Components/Household/HomeIcon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const { t, te } = useI18n();
const busy = ref(false), error = ref(''), loaded = ref(false), reached = ref(false);
const devices = ref([]);
async function load() {
    try { devices.value = (await wapi('/svc/devices')).data; error.value = ''; reached.value = true; } catch (e) { error.value = e.message; } finally { loaded.value = true; }
}
onMounted(load);
const act = (d, service, data = {}) => async () => {
    busy.value = true; error.value = '';
    try { await wapi('/svc/devices/act', 'POST', { entity_id: d.entity_id, service, data }); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const ORDER = ['light', 'switch', 'fan', 'climate', 'cover', 'media_player', 'lock', 'scene'];
const groups = computed(() => {
    const g = {};
    for (const d of devices.value) (g[d.entity_id.split('.')[0]] ||= []).push(d);
    return Object.entries(g).sort(([a], [b]) => (ORDER.indexOf(a) + 99 * (ORDER.indexOf(a) < 0)) - (ORDER.indexOf(b) + 99 * (ORDER.indexOf(b) < 0)));
});
const run = fn => fn();
const label = d => (te(`c_personal.dev_d_${d}`) ? t(`c_personal.dev_d_${d}`) : t('c_hhpages.dev_other'));
const ICON = { light: 'light', switch: 'plug', fan: 'fan', climate: 'thermometer', cover: 'blinds', lock: 'lock-home', scene: 'scene', media_player: 'tv' };
// A state word of Home Assistant, in plain words. A value the list does not know (a reading) shows as it is.
const stateWord = s => (te(`c_hhpages.dev_state_${s}`) ? t(`c_hhpages.dev_state_${s}`) : s);
const isOn = d => ['on', 'playing', 'paused', 'idle', 'heat', 'cool', 'auto', 'heat_cool', 'open', 'locked'].includes(d.state);
const away = d => d.state === 'unavailable' || d.state === 'unknown';
const tone = d => (away(d) ? 'warn' : isOn(d) ? 'ok' : 'muted');
const mark = d => (away(d) ? 'alert-triangle' : d.state === 'playing' ? 'play' : d.state === 'paused' ? 'pause' : isOn(d) ? 'check' : 'power');
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_hhpages.dev_title')" :intro="t('c_personal.dev_intro')">
            <Btn variant="ghost" size="sm" :disabled="busy" @click="load"><HomeIcon name="refresh-cw" />{{ t('c_hhpages.refresh') }}</Btn>
        </SpaceHead>
        <p v-if="!loaded" class="hh-note" role="status">{{ t('c_hhpages.loading') }}</p>

        <EmptyState v-if="loaded && !reached" icon="alert-triangle" :title="t('c_hhpages.dev_unreached')" :body="error">
            <Link href="/connections/services" class="btn btn--primary btn--sm">{{ t('c_personal.svc_goto') }}</Link>
        </EmptyState>
        <template v-else-if="loaded">
            <HhStatus :error="error" />
            <EmptyState v-if="!devices.length" icon="home" :title="t('c_hhpages.dev_none')" :body="t('c_hhpages.dev_none_body')" />
            <div v-else class="frame-grid">
                <FrameCard v-for="[dom, list] in groups" :key="dom" :title="label(dom)">
                    <ul class="frame-list">
                        <li v-for="d in list" :key="d.entity_id" class="frame-row">
                            <span class="hh-lead" :class="{ 'hh-lead--on': isOn(d) }" aria-hidden="true"><HomeIcon :name="ICON[dom] || 'power'" /></span>
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ d.name }}</span>
                                <span v-if="dom === 'climate'" class="frame-row-s">{{ t('c_hhpages.dev_temp', { now: d.attributes.current_temperature ?? '?', set: d.attributes.temperature ?? '?' }) }}</span>
                                <span v-if="dom === 'media_player' && d.attributes.source" class="frame-row-s">{{ d.attributes.source }}</span>
                            </span>
                            <span v-if="dom !== 'scene'" class="frame-chip" :class="`frame-chip--${tone(d)}`"><HomeIcon :name="mark(d)" />{{ stateWord(d.state) }}</span>
                            <div class="frame-row-end hh-transport">
                                <template v-if="dom === 'media_player'">
                                    <Btn variant="secondary" :disabled="busy" :aria-pressed="isOn(d)" @click="run(act(d, isOn(d) ? 'turn_off' : 'turn_on'))"><HomeIcon name="power" />{{ isOn(d) ? t('c_personal.dev_off') : t('c_personal.dev_on') }}</Btn>
                                    <Btn variant="secondary" :disabled="busy" :aria-label="d.state === 'playing' ? t('c_personal.psa_pause') : t('c_personal.psa_play')" @click="run(act(d, d.state === 'playing' ? 'media_pause' : 'media_play'))"><HomeIcon :name="d.state === 'playing' ? 'pause' : 'play'" /></Btn>
                                    <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.dev_vol_down')" :title="t('c_personal.dev_vol_down')" @click="run(act(d, 'volume_down'))"><HomeIcon name="volume-down" /></Btn>
                                    <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.dev_vol_up')" :title="t('c_personal.dev_vol_up')" @click="run(act(d, 'volume_up'))"><HomeIcon name="volume-up" /></Btn>
                                    <Btn variant="secondary" :disabled="busy" :aria-pressed="!!d.attributes.is_volume_muted" @click="run(act(d, 'volume_mute', { is_volume_muted: !d.attributes.is_volume_muted }))"><HomeIcon name="mute" />{{ d.attributes.is_volume_muted ? t('c_personal.dev_muted') : t('c_personal.dev_mute') }}</Btn>
                                </template>
                                <template v-else-if="dom === 'climate'">
                                    <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.psa_temp_down')" :title="t('c_personal.psa_temp_down')" @click="run(act(d, 'set_temperature', { temperature: (d.attributes.temperature || 20) - 1 }))"><HomeIcon name="minus" /></Btn>
                                    <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.psa_temp_up')" :title="t('c_personal.psa_temp_up')" @click="run(act(d, 'set_temperature', { temperature: (d.attributes.temperature || 20) + 1 }))"><HomeIcon name="plus" /></Btn>
                                </template>
                                <template v-else-if="dom === 'cover'">
                                    <Btn variant="secondary" :disabled="busy" @click="run(act(d, 'open_cover'))">{{ t('c_personal.dev_open') }}</Btn>
                                    <Btn variant="secondary" :disabled="busy" @click="run(act(d, 'close_cover'))">{{ t('c_personal.dev_close') }}</Btn>
                                </template>
                                <template v-else-if="dom === 'lock'">
                                    <Btn variant="secondary" :disabled="busy || d.state === 'locked'" @click="run(act(d, 'lock'))"><HomeIcon name="lock-home" />{{ t('c_personal.dev_lock') }}</Btn>
                                </template>
                                <template v-else-if="dom === 'scene'">
                                    <Btn variant="secondary" :disabled="busy" @click="run(act(d, 'turn_on'))"><HomeIcon name="scene" />{{ t('c_personal.dev_run') }}</Btn>
                                </template>
                                <template v-else>
                                    <Btn variant="secondary" :disabled="busy || away(d)" :aria-pressed="isOn(d)" @click="run(act(d, isOn(d) ? 'turn_off' : 'turn_on'))"><HomeIcon name="power" />{{ isOn(d) ? t('c_hhpages.dev_turn_off') : t('c_hhpages.dev_turn_on') }}</Btn>
                                </template>
                            </div>
                            <Field v-if="dom === 'media_player' && d.attributes.source_list?.length" class="hh-full" :label="t('c_hhpages.dev_source_of', { name: d.name })"><template #control="{ id }">
                                <select :id="id" :value="d.attributes.source || ''" @change="run(act(d, 'select_source', { source: $event.target.value }))" class="select">
                                    <option v-for="s in d.attributes.source_list" :key="s" :value="s">{{ s }}</option>
                                </select>
                            </template></Field>
                        </li>
                    </ul>
                </FrameCard>
            </div>
        </template>
    </div>
</template>
