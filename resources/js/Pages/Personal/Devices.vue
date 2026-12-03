<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { wapi } from '@/lib/workspaceApi';

const { t } = useI18n();
const busy = ref(false), error = ref('');
const devices = ref([]);
async function load() {
    try { devices.value = (await wapi('/svc/devices')).data; error.value = ''; } catch (e) { error.value = e.message; }
}
onMounted(load);
const act = (d, service, data = {}) => async () => {
    busy.value = true; error.value = '';
    try { await wapi('/svc/devices/act', 'POST', { entity_id: d.entity_id, service, data }); await load(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const groups = computed(() => {
    const g = {};
    for (const d of devices.value) (g[d.entity_id.split('.')[0]] ||= []).push(d);
    return g;
});
const run = fn => fn();
const label = d => t(`c_personal.dev_d_${d}`);
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.dev_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }} <a href="/connections/services">{{ t('c_personal.svc_goto') }}</a></p>
        <section v-for="(list, dom) in groups" :key="dom" class="app-setting-card" :aria-labelledby="`dv-${dom}`">
            <h2 :id="`dv-${dom}`">{{ label(dom) }}</h2>
            <ul class="ws-list">
                <li v-for="d in list" :key="d.entity_id">
                    <strong>{{ d.name }}</strong> <span class="muted">· {{ d.state }}</span>
                    <div class="app-setting-actions">
                        <template v-if="dom === 'media_player'">
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'turn_on'))">{{ t('c_personal.dev_on') }}</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'turn_off'))">{{ t('c_personal.dev_off') }}</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'volume_down'))">−</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'volume_up'))">+</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'volume_mute', { is_volume_muted: !d.attributes.is_volume_muted }))">{{ t('c_personal.dev_mute') }}</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'media_play'))">▶</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'media_pause'))">❚❚</button>
                            <label v-if="d.attributes.source_list?.length">{{ t('c_personal.dev_source') }}
                                <select :value="d.attributes.source || ''" @change="run(act(d, 'select_source', { source: $event.target.value }))">
                                    <option v-for="s in d.attributes.source_list" :key="s" :value="s">{{ s }}</option>
                                </select>
                            </label>
                        </template>
                        <template v-else-if="dom === 'climate'">
                            <span class="muted">{{ d.attributes.current_temperature }}° → {{ d.attributes.temperature }}°</span>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'set_temperature', { temperature: (d.attributes.temperature || 20) - 1 }))">−</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'set_temperature', { temperature: (d.attributes.temperature || 20) + 1 }))">+</button>
                        </template>
                        <template v-else-if="dom === 'cover'">
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'open_cover'))">{{ t('c_personal.dev_open') }}</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'close_cover'))">{{ t('c_personal.dev_close') }}</button>
                        </template>
                        <template v-else-if="dom === 'lock'">
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'lock'))">{{ t('c_personal.dev_lock') }}</button>
                        </template>
                        <template v-else-if="dom === 'scene'">
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'turn_on'))">{{ t('c_personal.dev_run') }}</button>
                        </template>
                        <template v-else>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'turn_on'))">{{ t('c_personal.dev_on') }}</button>
                            <button class="btn btn--secondary" :disabled="busy" @click="run(act(d, 'turn_off'))">{{ t('c_personal.dev_off') }}</button>
                        </template>
                    </div>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>

<style scoped>.ws-list { list-style: none; padding: 0; } .ws-list li { margin-block: 0.8rem; overflow-wrap: anywhere; }</style>
