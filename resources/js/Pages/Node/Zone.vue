<script setup>
/**
 * Names of this box. The page shows the DNS zone of this node in plain words: the records of the
 * box itself, the service records, the boxes below it, and the boxes it relays for. The node
 * operator saves addresses, switches service records, and offers, asks for or ends a relay.
 * Everyone else reads. No private key is ever on this page.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({
    ready: Boolean, can_manage: Boolean, name: String, origin: String, ipv4: String, ipv4_saved: String, ipv6: String, lan_ipv4: String, ttl: Number,
    services: Array, services_on: Array, children: Array, records: Array, zone_file: String, export_dir: String, commands: Object, relay: Object,
});
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');

const fill = s => ({
    ipv4: s.ipv4_saved || '', ipv6: s.ipv6 || '', lan_ipv4: s.lan_ipv4 || '', services: [...(s.services_on || [])],
    child_addresses: Object.fromEntries((s.children || []).map(c => [c.server_id, c.saved_address || ''])),
    // Only what the operator saved goes into the form. An empty field keeps the value this box works out itself.
    relay_host: s.relay?.saved?.host || '', relay_port: s.relay?.saved?.port || '', relay_network: s.relay?.saved?.network || '',
});
const form = ref(fill(props));

async function call(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/zone${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        form.value = fill(j);
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const save = () => call('', form.value, t('c_personal.znr_saved'));
// One service is switched on or off in the list the form sends.
const setService = (s, on) => { form.value.services = on ? [...new Set([...form.value.services, s])] : form.value.services.filter(x => x !== s); };
const offer = id => call('/relay/offer', { link_id: id }, t('c_personal.znr_offer_done'));
const ask = id => call('/relay/ask', { link_id: id }, t('c_personal.znr_ask_done'));
const end = id => call(`/relay/${id}/end`, null, t('c_personal.znr_end_done'));

const groups = ['self', 'service', 'child', 'relay', 'tree'];
const grouped = computed(() => groups.map(g => ({ id: g, rows: (state.value.records || []).filter(r => r.group === g) })).filter(g => g.rows.length));
const types = ['A', 'AAAA', 'NS', 'MX', 'TXT', 'SRV', 'NAPTR'];
const typeKey = v => (types.includes(v) ? v : 'other');
const childStates = ['delegated', 'relayed', 'needs_address', 'no_name', 'outside', 'taken'];
const childKey = v => (childStates.includes(v) ? v : 'no_name');
const relayStates = ['offered', 'asked', 'active', 'ended'];
const relayKey = v => (relayStates.includes(v) ? v : 'ended');
const fullName = n => (n === '@' ? state.value.origin : `${n}.${state.value.origin}`);
</script>

<template>
    <NodeFrame page="node-zone" :title="t('c_personal.znr_title')">
        <template #intro>{{ t('c_personal.znr_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.znr_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="znr-now">
            <h3 id="znr-now">{{ t('c_personal.znr_now_title') }}</h3>
            <p v-if="!state.name">{{ t('c_personal.znr_no_name') }}</p>
            <dl v-else class="znr">
                <dt>{{ t('c_personal.znr_zone_name') }}</dt>
                <dd><strong data-no-i18n>{{ state.origin }}</strong></dd>
                <dt>{{ t('c_personal.znr_public_address') }}</dt>
                <dd>{{ state.ipv4 || state.ipv6 ? listText([state.ipv4, state.ipv6].filter(Boolean)) : t('c_personal.znr_no_address') }}</dd>
                <dt>{{ t('c_personal.znr_home_address') }}</dt>
                <dd>{{ state.lan_ipv4 || t('c_personal.znr_none') }}</dd>
            </dl>
            <p class="muted">{{ t('c_personal.znr_read_right') }}</p>
            <p v-if="!state.can_manage" class="muted">{{ t('c_personal.znr_operator_only') }}</p>
        </section>

        <section v-if="state.name" class="app-setting-card" aria-labelledby="znr-records">
            <h3 id="znr-records">{{ t('c_personal.znr_records_title') }}</h3>
            <p v-if="!grouped.length" class="muted">{{ t('c_personal.znr_records_none') }}</p>
            <div v-for="g in grouped" :key="g.id" class="znr-group">
                <h4>{{ t(`c_personal.znr_group_${g.id}`) }}</h4>
                <p class="muted">{{ t(`c_personal.znr_group_${g.id}_note`) }}</p>
                <ul class="znr-list">
                    <li v-for="(r, i) in g.rows" :key="g.id + i">
                        <strong data-no-i18n>{{ fullName(r.name) }}</strong>
                        <span>{{ t(`c_personal.znr_type_${typeKey(r.type)}`) }}</span>
                        <code data-no-i18n>{{ r.value }}</code>
                    </li>
                </ul>
            </div>
        </section>

        <section v-if="state.name && state.children?.length" class="app-setting-card" aria-labelledby="znr-children">
            <h3 id="znr-children">{{ t('c_personal.znr_children_title') }}</h3>
            <p class="muted">{{ t('c_personal.znr_children_note') }}</p>
            <ul class="znr-list">
                <li v-for="c in state.children" :key="c.server_id">
                    <strong>{{ c.name || c.label }}</strong>
                    <span class="settings-pill">{{ t(`c_personal.znr_child_${childKey(c.state)}`) }}</span>
                    <span class="muted">{{ t(`c_personal.znr_child_${childKey(c.state)}_note`) }}</span>
                    <Field v-if="state.can_manage && ['delegated', 'needs_address'].includes(c.state)" :label="t('c_personal.znr_child_address_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.child_addresses[c.server_id]" type="text" maxlength="45" autocomplete="off" spellcheck="false"></template>
                    </Field>
                </li>
            </ul>
        </section>

        <template v-if="state.can_manage && state.ready">
            <section class="app-setting-card" aria-labelledby="znr-edit">
                <h3 id="znr-edit">{{ t('c_personal.znr_edit_title') }}</h3>
                <p class="muted">{{ t('c_personal.znr_edit_note') }}</p>
                <form class="znr-form" @submit.prevent="save">
                    <Field :label="t('c_personal.znr_ipv4_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.ipv4" type="text" maxlength="45" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t('c_personal.znr_ipv6_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.ipv6" type="text" maxlength="45" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <Field :label="t('c_personal.znr_lan_label')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.lan_ipv4" type="text" maxlength="45" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <fieldset>
                        <legend>{{ t('c_personal.znr_services_legend') }}</legend>
                        <p class="muted">{{ t('c_personal.znr_services_note') }}</p>
                        <CheckboxField v-for="s in state.services" :key="s" :model-value="form.services.includes(s)" :value="s" @update:model-value="setService(s, $event)">{{ t(`c_personal.znr_service_${s}`) }}</CheckboxField>
                    </fieldset>
                    <fieldset>
                        <legend>{{ t('c_personal.znr_relay_settings_legend') }}</legend>
                        <p class="muted">{{ t('c_personal.znr_relay_settings_note') }}</p>
                        <Field :label="t('c_personal.znr_relay_host_label')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.relay_host" type="text" maxlength="300" autocomplete="off" spellcheck="false"></template>
                        </Field>
                        <Field :label="t('c_personal.znr_relay_port_label')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.relay_port" type="number" min="1" max="65535" inputmode="numeric"></template>
                        </Field>
                        <Field :label="t('c_personal.znr_relay_network_label')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="form.relay_network" type="text" maxlength="18" autocomplete="off" spellcheck="false"></template>
                        </Field>
                    </fieldset>
                    <div class="cluster">
                        <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.znr_save') }}</Btn>
                    </div>
                </form>
            </section>

            <section v-if="state.name" class="app-setting-card" aria-labelledby="znr-export">
                <h3 id="znr-export">{{ t('c_personal.znr_export_title') }}</h3>
                <p class="muted">{{ t('c_personal.znr_export_note', { folder: state.export_dir }) }}</p>
                <ol class="znr-steps">
                    <li>{{ t('c_personal.znr_export_a') }} <code class="znr-cmd" data-no-i18n>{{ state.commands?.export }}</code></li>
                    <li>{{ t('c_personal.znr_export_b') }} <code class="znr-cmd" data-no-i18n>{{ state.commands?.internal }}</code></li>
                </ol>
                <details>
                    <summary>{{ t('c_personal.znr_file_show') }}</summary>
                    <pre tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="znr-file" data-no-i18n>{{ state.zone_file }}</pre>
                </details>
            </section>
        </template>

        <section class="app-setting-card" aria-labelledby="znr-relay">
            <h3 id="znr-relay">{{ t('c_personal.znr_relay_title') }}</h3>
            <p class="muted">{{ t('c_personal.znr_relay_note') }}</p>
            <p v-if="!state.relay?.relays?.length" class="muted">{{ t('c_personal.znr_relay_none') }}</p>
            <ul v-else class="znr-list">
                <li v-for="r in state.relay.relays" :key="r.id">
                    <strong>{{ r.name || r.node }}</strong>
                    <span>{{ t(`c_personal.znr_role_${r.role === 'relay' ? 'relay' : 'client'}`) }}</span>
                    <span class="settings-pill">{{ t(`c_personal.znr_relay_${relayKey(r.status)}`) }}</span>
                    <span v-if="r.my_address" class="muted">{{ t('c_personal.znr_relay_addresses_fmt', { mine: r.my_address, theirs: r.peer_address }) }}</span>
                    <span v-if="r.rate_kbps === 0" class="settings-pill">{{ t('c_personal.znr_relay_closed_now') }}</span>
                    <span v-else-if="r.rate_kbps" class="muted">{{ t('c_personal.znr_relay_rate_fmt', { n: r.rate_kbps }) }}</span>
                    <span v-if="r.not_told" class="muted">{{ t('c_personal.znr_relay_not_told') }}</span>
                    <Btn variant="ghost" v-if="r.can_end" :disabled="busy" @click="end(r.id)">{{ t('c_personal.znr_relay_end') }}</Btn>
                </li>
            </ul>

            <template v-if="state.can_manage">
                <div v-if="state.relay?.can_offer?.length" class="znr-group">
                    <h4>{{ t('c_personal.znr_offer_title') }}</h4>
                    <p class="muted">{{ t('c_personal.znr_offer_note') }}</p>
                    <ul class="znr-list">
                        <li v-for="l in state.relay.can_offer" :key="l.link_id">
                            <strong>{{ l.node }}</strong>
                            <Btn variant="secondary" :disabled="busy" @click="offer(l.link_id)">{{ t('c_personal.znr_offer_button') }}</Btn>
                        </li>
                    </ul>
                </div>
                <div v-if="state.relay?.can_ask?.length" class="znr-group">
                    <h4>{{ t('c_personal.znr_ask_title') }}</h4>
                    <p class="muted">{{ t('c_personal.znr_ask_note') }}</p>
                    <ul class="znr-list">
                        <li v-for="l in state.relay.can_ask" :key="l.link_id">
                            <strong>{{ l.node }}</strong>
                            <Btn variant="secondary" :disabled="busy" @click="ask(l.link_id)">{{ t('c_personal.znr_ask_button') }}</Btn>
                        </li>
                    </ul>
                </div>
                <div class="znr-group">
                    <h4>{{ t('c_personal.znr_tunnel_title') }}</h4>
                    <p class="muted">{{ t('c_personal.znr_tunnel_note', { folder: state.relay?.folder }) }}</p>
                    <ol class="znr-steps">
                        <li>{{ t('c_personal.znr_tunnel_a') }} <code class="znr-cmd" data-no-i18n>{{ state.relay?.commands?.write }}</code></li>
                        <li>{{ t('c_personal.znr_tunnel_b') }} <code class="znr-cmd" data-no-i18n>{{ state.relay?.commands?.start }}</code></li>
                        <li>{{ t('c_personal.znr_tunnel_c') }} <code class="znr-cmd" data-no-i18n>{{ state.relay?.commands?.restart }}</code></li>
                    </ol>
                    <p class="muted">{{ t('c_personal.znr_tunnel_stop') }} <code class="znr-cmd" data-no-i18n>{{ state.relay?.commands?.stop }}</code> <code class="znr-cmd" data-no-i18n>{{ state.relay?.commands?.remove }}</code></p>
                </div>
            </template>
        </section>
    </NodeFrame>
</template>

<style scoped>
.znr { display: grid; grid-template-columns: minmax(8rem, max-content) 1fr; gap: 0.25rem 1rem; margin: 0; }
.znr dt { font-weight: 600; } .znr dd { margin: 0; overflow-wrap: anywhere; }
.znr-group { margin-block-start: 1rem; }
.znr-list { display: grid; gap: 0.5rem; padding: 0; margin: 0.5rem 0; list-style: none; }
.znr-list li { display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem 0.75rem; overflow-wrap: anywhere; }
.znr-list label { display: grid; gap: 0.25rem; flex-basis: 100%; }
.znr-steps { display: grid; gap: 0.5rem; padding-inline-start: 1.25rem; margin: 0.5rem 0; }
.znr-cmd { display: block; margin-block: 0.25rem; padding: 0.4rem 0.6rem; overflow-wrap: anywhere; user-select: all; }
.znr-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.znr-form label { display: grid; gap: 0.25rem; }
.znr-form fieldset { display: grid; gap: 0.5rem; }
.znr-form .znr-check { display: flex; align-items: center; gap: 0.5rem; }
.znr-file { overflow-x: auto; padding: 0.6rem; white-space: pre; }
@media (max-width: 30rem) { .znr { grid-template-columns: 1fr; } }
</style>
