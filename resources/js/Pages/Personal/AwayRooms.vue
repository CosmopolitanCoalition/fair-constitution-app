<script setup>
/**
 * Work row W-0545: broadcast a room that another box holds. The person pastes the address of the room;
 * this box asks the host of that room. The page lists the person's questions with the answers. When the
 * host allowed one, its room opens here: the call of that room, and the panel that sends it to the
 * person's own accounts. `current` is the room this address names, `requests` is the list.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import LiveRoom from '@/Components/Civic/Room/LiveRoom.vue';
import { askCohost, listCohosts, withdrawCohost } from '@/lib/roomBroadcast.js';
import '../../../css/cga/household.css';

const props = defineProps({ requests: { type: Array, default: () => [] }, currentId: { type: String, default: null }, myMxid: { type: String, required: true }, myUserId: { type: String, required: true } });
const { t } = useI18n();
const rows = ref(props.requests);
const address = ref('');
const busy = ref(false), error = ref(''), notice = ref('');
let poll = null;

const current = computed(() => (props.currentId ? rows.value.find((r) => r.id === props.currentId) ?? null : null));
const nameOf = (r) => r.title || t('c_personal.awr_room_on', { box: r.box });
const stateWord = (r) => t(`c_personal.awr_state_${r.state}`);
const tone = (r) => ({ allowed: 'frame-chip--ok', refused: 'frame-chip--warn' }[r.state] ?? 'frame-chip--info');
const mark = (r) => ({ allowed: 'check', refused: 'alert-triangle' }[r.state] ?? 'clock');

async function load() {
    try { rows.value = (await listCohosts()).requests; } catch { /* the next poll tries again */ }
}
async function act(step) {
    busy.value = true; error.value = ''; notice.value = '';
    try { return await step(); } catch (e) { error.value = e.message || t('c_personal.failed'); return null; } finally { busy.value = false; }
}
async function ask() {
    const said = await act(() => askCohost(address.value.trim()));
    if (!said) return;
    address.value = '';
    await load();
    if (said.state === 'allowed') { router.visit(`/broadcasts/rooms/${said.id}`); return; }
    notice.value = said.state === 'asked' ? t('c_personal.coh_asked') : '';
    error.value = said.state === 'refused' ? t('c_personal.awr_refused') : '';
}
async function takeBack(r) {
    if (await act(() => withdrawCohost(r.id)) === null) return;
    if (r.id === props.currentId) { router.visit('/broadcasts/rooms'); return; }
    await load();
}
onMounted(() => { poll = setInterval(load, 5000); });
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="current ? nameOf(current) : t('c_personal.awr_title')" :intro="current ? t('c_personal.coh_away', { box: current.box }) : t('c_personal.awr_intro')" />
        <HhStatus :notice="notice" :error="error" />

        <template v-if="currentId">
            <p class="hh-actions"><Link class="btn btn--ghost btn--sm" href="/broadcasts/rooms"><Icon name="arrow-left" size="sm" />{{ t('c_personal.awr_all') }}</Link></p>
            <FrameCard v-if="current && current.state === 'allowed'" :title="t('c_personal.awr_call')">
                <p class="hh-note">{{ t('c_personal.awr_call_note', { box: current.box }) }}</p>
                <LiveRoom :key="current.room" jurisdiction-id="" :room="current.room" :pseudonym="myMxid" :subject-user-id="myUserId"
                    call-mode="cohost" :token-url="`/broadcasts/cohosts/${current.id}/call-token`" :title="nameOf(current)" />
            </FrameCard>
            <FrameCard v-else :title="t('c_personal.awr_call')">
                <p role="status">{{ !current ? t('c_personal.awr_gone') : current.state === 'refused' ? t('c_personal.awr_refused') : t('c_personal.coh_asked') }}</p>
            </FrameCard>
        </template>

        <template v-else>
            <FlowStart surface="broadcasts.rooms" flow="first-broadcast" :label="t('c_flow_keys.fb_launch')" variant="secondary" />
            <FrameCard :title="t('c_personal.awr_ask_title')">
                <form class="hh-stack" @submit.prevent="ask">
                    <Field :label="t('c_personal.awr_address')" :hint="t('c_personal.awr_address_hint')" required>
                        <template #control="{ id, describedBy }"><input :id="id" v-model="address" class="field-input" type="text" inputmode="url" dir="ltr" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="500" required :aria-describedby="describedBy"></template>
                    </Field>
                    <div class="hh-actions"><Btn type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('c_personal.coh_ask') }}</Btn></div>
                </form>
            </FrameCard>
            <FrameCard :title="t('c_personal.awr_list')">
                <EmptyState v-if="!rows.length" icon="info" :title="t('c_personal.awr_none')" />
                <ul v-else class="frame-list">
                    <li v-for="r in rows" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ nameOf(r) }}</span>
                            <span v-if="r.title" class="frame-row-s">{{ t('c_personal.awr_room_on', { box: r.box }) }}</span>
                        </span>
                        <span class="frame-chip" :class="tone(r)"><Icon :name="mark(r)" />{{ stateWord(r) }}</span>
                        <span class="frame-row-end">
                            <Link v-if="r.state === 'allowed'" class="btn btn--primary" :href="`/broadcasts/rooms/${r.id}`" :aria-label="t('c_personal.awr_open_label', { name: nameOf(r) })">{{ t('c_personal.awr_open') }}</Link>
                            <Btn v-if="r.state !== 'refused'" variant="secondary" :disabled="busy" :aria-label="r.state === 'asked' ? t('c_personal.awr_back_label', { name: nameOf(r) }) : t('c_personal.awr_remove_label', { name: nameOf(r) })" @click="takeBack(r)">{{ r.state === 'asked' ? t('c_personal.coh_ask_back') : t('c_personal.awr_remove') }}</Btn>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </div>
</template>
