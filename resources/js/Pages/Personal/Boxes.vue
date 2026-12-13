<script setup>
/**
 * The "My boxes" page (W-0500). It shows the boxes that can serve the signed-in person, nearest
 * first, which one is in use, and how fast each answers. The person can pick another box or let
 * the app choose. The node operator names this box in the community tree here.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePage } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useNearestBox } from '@/composables/useNearestBox';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ this_box: Object, can_name: Boolean, stores: Array, well_known_path: String });
const { t } = useI18n();
const page = usePage();
const box = useNearestBox(page.props.auth?.user?.id);
const thisBox = ref(props.this_box);
const error = ref(''), notice = ref('');
const name = ref(props.this_box?.name || '');
const address = ref(''), found = ref(null), finding = ref(false);

async function load() {
    error.value = '';
    try {
        await box.refresh();
        await box.measureAll();
    } catch { error.value = t('c_personal.nbx_list_failed'); }
}
onMounted(load);

const timing = b => box.state.value.timings[b.server_id];
const inUse = b => box.current.value?.server_id === b.server_id;
const picked = b => box.state.value.pick === b.server_id;

async function saveName() {
    error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/settings/boxes/name', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: name.value }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(r.status === 422 ? t('c_personal.nbx_name_invalid') : t('c_personal.nbx_name_failed'));
        thisBox.value = j.this_box;
        name.value = j.this_box?.name || '';
        notice.value = t('c_personal.nbx_name_saved');
        await load();
    } catch (e) { error.value = e.message; }
}

async function find() {
    error.value = ''; found.value = null; finding.value = true;
    try {
        const r = await fetch(`/settings/boxes/find?address=${encodeURIComponent(address.value)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error(r.status === 422 ? t('c_personal.nbx_find_invalid') : t('c_personal.nbx_find_failed'));
        found.value = await r.json();
    } catch (e) { error.value = e.message; } finally { finding.value = false; }
}
</script>

<template>
    <SettingsShell current="boxes" :title="t('c_personal.nbx_title')">
        <template #intro>{{ t('c_personal.nbx_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="nbx-list">
            <h3 id="nbx-list">{{ t('c_personal.nbx_list_title') }}</h3>
            <p class="muted">{{ t('c_personal.nbx_list_note') }}</p>
            <p v-if="box.ordered.value.length === 0" class="muted">{{ t('c_personal.nbx_list_empty') }}</p>
            <ul class="settings-list">
                <li v-for="b in box.ordered.value" :key="b.server_id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ b.name || t('c_personal.nbx_unnamed') }}</strong>
                        <span class="muted"> · {{ t(`c_personal.nbx_tier_${b.tier}`) }}</span>
                        <span v-if="inUse(b)" class="settings-pill">{{ t('c_personal.nbx_in_use') }}</span>
                        <span v-if="picked(b)" class="settings-pill">{{ t('c_personal.nbx_your_pick') }}</span>
                        <br>
                        <small v-if="timing(b)?.failed" class="muted">{{ t('c_personal.nbx_no_answer') }}</small>
                        <small v-else-if="timing(b)" class="muted">{{ t('c_personal.nbx_answer_ms', { ms: timing(b).ms }) }}</small>
                        <small v-else class="muted">{{ t('c_personal.nbx_not_measured') }}</small>
                    </span>
                    <Btn v-if="!picked(b)" variant="secondary" :disabled="box.busy.value || timing(b)?.failed" @click="box.choose(b.server_id)">{{ t('c_personal.nbx_use_this') }}</Btn>
                </li>
            </ul>
            <div class="cluster">
                <Btn variant="primary" :disabled="box.busy.value" @click="load">{{ t('c_personal.nbx_measure') }}</Btn>
                <Btn v-if="box.state.value.pick" variant="secondary" @click="box.choose(null)">{{ t('c_personal.nbx_choose_for_me') }}</Btn>
            </div>
            <p class="muted">{{ t('c_personal.nbx_privacy_note') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="nbx-this">
            <h3 id="nbx-this">{{ t('c_personal.nbx_this_title') }}</h3>
            <p v-if="thisBox?.name">{{ t('c_personal.nbx_this_name', { name: thisBox.name }) }}</p>
            <p v-else class="muted">{{ t('c_personal.nbx_this_no_name') }}</p>
            <form v-if="can_name" @submit.prevent="saveName">
                <Field id="nbx-name" :label="t('c_personal.nbx_name_label')"><template #control="{ id }"><input :id="id" v-model="name" type="text" maxlength="255" autocomplete="off" spellcheck="false" :placeholder="t('c_personal.nbx_name_sample')" class="field-input"></template></Field>
                <p class="muted">{{ t('c_personal.nbx_name_note') }}</p>
                <Btn variant="primary" type="submit">{{ t('c_personal.nbx_name_save') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="nbx-find">
            <h3 id="nbx-find">{{ t('c_personal.nbx_find_title') }}</h3>
            <form @submit.prevent="find">
                <Field id="nbx-address" :label="t('c_personal.nbx_find_label')"><template #control="{ id }"><input :id="id" v-model="address" type="text" maxlength="320" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.nbx_find_sample')" class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="finding">{{ t('c_personal.nbx_find_go') }}</Btn>
            </form>
            <div v-if="found" role="status">
                <p v-if="found.boxes.length === 0" class="muted">{{ t('c_personal.nbx_find_none') }}</p>
                <ul class="settings-list">
                    <li v-for="b in found.boxes" :key="b.server_id">
                        <strong>{{ b.name }}</strong><span class="muted"> · {{ t(`c_personal.nbx_tier_${b.tier}`) }}</span>
                    </li>
                </ul>
                <p v-if="found.stopped" class="muted">{{ t('c_personal.nbx_find_stopped') }}</p>
            </div>
        </section>
    </SettingsShell>
</template>
