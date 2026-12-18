<script setup>
/**
 * The "My boxes" page (W-0500). It shows the boxes that can serve the signed-in person, nearest
 * first, which one is in use, and how fast each answers. The person can pick another box or let
 * the app choose. The node operator names this box in the community tree here.
 * Lane R5b: redrawn in the cards of the frame; a state is a mark and a word.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePage } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useNearestBox } from '@/composables/useNearestBox';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';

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
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>

        <FrameCard :title="t('c_personal.nbx_list_title')" mark="box" space="box">
            <p class="frame-row-s">{{ t('c_personal.nbx_list_note') }}</p>
            <EmptyState v-if="box.ordered.value.length === 0" icon="box" :title="t('c_personal.nbx_list_empty')" />
            <ul v-else class="frame-list">
                <li v-for="b in box.ordered.value" :key="b.server_id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ b.name || t('c_personal.nbx_unnamed') }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.nbx_tier_${b.tier}`) }}</span>
                        <span class="frame-row-s">
                            <template v-if="timing(b)?.failed"><Icon name="alert-triangle" size="sm" /> {{ t('c_personal.nbx_no_answer') }}</template>
                            <template v-else-if="timing(b)"><Icon name="clock" size="sm" /> {{ t('c_personal.nbx_answer_ms', { ms: timing(b).ms }) }}</template>
                            <template v-else>{{ t('c_personal.nbx_not_measured') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="inUse(b)" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.nbx_in_use') }}</span>
                        <span v-if="picked(b)" class="frame-chip frame-chip--info"><Icon name="user" size="sm" />{{ t('c_personal.nbx_your_pick') }}</span>
                        <Btn v-if="!picked(b)" size="sm" variant="secondary" :disabled="box.busy.value || timing(b)?.failed" @click="box.choose(b.server_id)">{{ t('c_personal.nbx_use_this') }}</Btn>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn variant="primary" :disabled="box.busy.value" @click="load"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.nbx_measure') }}</Btn>
                <Btn v-if="box.state.value.pick" variant="secondary" @click="box.choose(null)">{{ t('c_personal.nbx_choose_for_me') }}</Btn>
            </div>
            <p class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.nbx_privacy_note') }}</p>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.nbx_this_title')" mark="house" space="box">
                <p v-if="thisBox?.name" class="frame-row-t">{{ t('c_personal.nbx_this_name', { name: thisBox.name }) }}</p>
                <p v-else class="frame-row-s">{{ t('c_personal.nbx_this_no_name') }}</p>
                <form v-if="can_name" class="wz-form" @submit.prevent="saveName">
                    <Field id="nbx-name" :label="t('c_personal.nbx_name_label')" :hint="t('c_personal.nbx_name_note')"><template #control="{ id, describedBy }"><input :id="id" v-model="name" :aria-describedby="describedBy" type="text" maxlength="255" autocomplete="off" spellcheck="false" :placeholder="t('c_personal.nbx_name_sample')" class="field-input"></template></Field>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" type="submit">{{ t('c_personal.nbx_name_save') }}</Btn></div>
                </form>
                <p v-else class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_boxpages.owner_changes') }}</p>
            </FrameCard>

            <FrameCard :title="t('c_personal.nbx_find_title')" mark="search" space="box">
                <form class="wz-form" @submit.prevent="find">
                    <Field id="nbx-address" :label="t('c_personal.nbx_find_label')"><template #control="{ id }"><input :id="id" v-model="address" type="text" maxlength="320" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.nbx_find_sample')" class="field-input"></template></Field>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn variant="secondary" type="submit" :disabled="finding"><Icon name="search" size="sm" />{{ t('c_personal.nbx_find_go') }}</Btn></div>
                </form>
                <div v-if="found" role="status">
                    <EmptyState v-if="found.boxes.length === 0" icon="search" :title="t('c_personal.nbx_find_none')" />
                    <ul v-else class="frame-list">
                        <li v-for="b in found.boxes" :key="b.server_id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ b.name }}</span><span class="frame-row-s">{{ t(`c_personal.nbx_tier_${b.tier}`) }}</span></span>
                        </li>
                    </ul>
                    <p v-if="found.stopped" class="frame-row-s">{{ t('c_personal.nbx_find_stopped') }}</p>
                </div>
            </FrameCard>
        </div>
    </SettingsShell>
</template>
