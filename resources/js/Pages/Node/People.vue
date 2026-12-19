<script setup>
/**
 * People on this box (lane R5b redraw). One row per account: the name, the email, the state of the
 * account in words, how the person signs in and when they were last seen. The node operator makes a
 * password link for a person who cannot sign in. The server shows this page to the node operator only
 * (PeopleController), because it lists every email address on the box.
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF11: the box guide of this page
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { initialsOf } from '@/lib/spaces.js';
import { whenText } from '@/lib/boxPages.js';
import GuestCallsOwnerPanel from '@/Components/Civic/Room/GuestCallsOwnerPanel.vue'; // lane guest (G8, G11): the guest seats of the box

const props = defineProps({ people: { type: Array, default: () => [] }, total: Number, q: String, page: Number, more: Boolean, registration: String });
const { t, locale } = useI18n();
const search = ref(props.q || '');
const busy = ref(false), error = ref(''), link = ref(null);
const go = (page = 1) => router.get('/node/people', { q: search.value || undefined, page: page > 1 ? page : undefined }, { preserveState: true });

/* The account states of the users table, in words. An unknown state reads as its own row, muted. */
const STATUS = { registered: ['', 'pp_status_registered'], identity_verified: ['active', 'pp_status_verified'], closed: ['failed', 'pp_status_closed'], deceased: ['', 'pp_status_deceased'] };
const statusOf = s => STATUS[s] || ['', 'pp_status_other'];
const REG = ['open', 'invite', 'closed'];
const regKey = m => 'c_boxpages.pp_reg_' + (REG.includes(m) ? m : 'open');

async function resetLink(person, clear) {
    busy.value = true; error.value = ''; link.value = null;
    try {
        const r = await csrfFetch('/connections/security/reset-links', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: person.email, clear_second_factor: clear }),
        });
        const data = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(data.message || t('c_personal.failed'));
        link.value = { name: person.name, url: data.url };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <NodeFrame page="node-people" :title="t('c_personal.set_nav_people')">
        <template #intro>{{ t('c_personal.people_intro') }}</template>
        <FlowLaunchCards v-if="!q && total <= 1" surface="node.people" />

        <FrameCard :title="t('c_personal.people_title', { n: total })" mark="users" space="box">
            <p class="frame-row-s">{{ t('c_personal.people_registration') }}: <strong>{{ t(regKey(registration)) }}</strong></p>
            <form class="bx-search" role="search" @submit.prevent="go(1)">
                <Field :label="t('c_personal.people_find')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="search" maxlength="120" type="search"></template>
                </Field>
                <Btn type="submit" variant="secondary"><Icon name="search" size="sm" />{{ t('c_personal.people_search') }}</Btn>
            </form>

            <div v-if="link" role="status" class="wz-msg wz-msg--ok">
                <Icon name="key" size="sm" />
                <div class="wz-msg-body">
                    <strong>{{ link.name }}</strong>
                    <CopyValue :label="t('c_personal.sec_reset_made')" :value="link.url" />
                </div>
            </div>
            <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>

            <EmptyState v-if="!people.length" icon="users" :title="q ? t('c_boxpages.pp_none_found') : t('c_boxpages.pp_none')" />
            <ul v-else class="frame-list bx-people">
                <li v-for="p in people" :key="p.id" class="frame-row bx-person">
                    <span class="avatar" aria-hidden="true">{{ initialsOf(p.name) }}</span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}<span v-if="p.operator" class="frame-chip frame-chip--info bx-inline"><Icon name="shield" size="sm" />{{ t('c_boxpages.pp_owner') }}</span></span>
                        <span class="frame-row-s">{{ p.email }}</span>
                        <span class="frame-row-s">
                            <StateChip :state="statusOf(p.status)[0]">{{ t('c_boxpages.' + statusOf(p.status)[1]) }}</StateChip>
                            {{ t('c_boxpages.pp_joined', { when: whenText(p.joined, '', locale) }) }}
                        </span>
                        <span class="frame-row-s">
                            <Icon :name="p.two_factor ? 'lock' : 'minus'" size="sm" /> {{ p.two_factor ? t('c_personal.people_2fa_on') : t('c_personal.people_2fa_off') }}
                            · {{ t('c_personal.people_passkeys', { n: p.passkeys }) }} · {{ t('c_personal.people_linked', { n: p.linked }) }}
                        </span>
                        <span class="frame-row-s">{{ t('c_personal.people_data') }}: {{ t('c_personal.people_secrets', { n: p.secrets }) }} · {{ t('c_personal.people_services', { n: p.services }) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.people_seen') }}: {{ whenText(p.last_seen, t('c_personal.people_never'), locale) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn size="sm" variant="secondary" :disabled="busy" @click="resetLink(p, false)">{{ t('c_personal.people_reset') }}</Btn>
                        <Btn v-if="p.two_factor" size="sm" variant="secondary" :disabled="busy" @click="resetLink(p, true)">{{ t('c_personal.people_reset_2fa') }}</Btn>
                    </span>
                </li>
            </ul>
            <div v-if="page > 1 || more" class="wz-actions">
                <Btn v-if="page > 1" variant="secondary" @click="go(page - 1)"><Icon name="chevron-left" size="sm" />{{ t('c_personal.people_prev') }}</Btn>
                <span class="wz-grow"></span>
                <Btn v-if="more" variant="secondary" @click="go(page + 1)">{{ t('c_personal.people_next') }}<Icon name="chevron-right" size="sm" /></Btn>
            </div>
        </FrameCard>
        <GuestCallsOwnerPanel />
    </NodeFrame>
</template>
