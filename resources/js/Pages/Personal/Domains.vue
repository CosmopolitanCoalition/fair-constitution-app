<script setup>
/**
 * The "Addresses and domains" page (W-0495, W-0498). A person sees their addresses in every
 * written form and adds one in a place they belong to. A holder adds its own domain, proves it
 * with one DNS record, lets chosen boxes host it, and keeps its certificates. Dates that end soon
 * are marked. A private key is sent to the node once and is never shown again.
 * Lane R5b: redrawn in the cards of the frame. The DNS record is two values with Copy buttons;
 * a domain's state and a certificate's date are a mark and a word.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { parse as parseAddress } from '@/lib/addressText';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import Icon from '@/Components/Ui/Icon.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';

const props = defineProps({ view: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');

const day = iso => { const d = new Date(iso); return !iso || Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const ownerKey = o => `${o.type}:${o.id}`;

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/settings/domains${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

/* Addresses */
const zones = computed(() => state.value.zones || []);
const address = ref({ zone: zones.value[0]?.zone || '', owner: zones.value[0]?.owners?.[0] ? ownerKey(zones.value[0].owners[0]) : '', name: '', sub: '' });
const zoneOwners = computed(() => zones.value.find(z => z.zone === address.value.zone)?.owners || []);
// Another place has its own list of holders. The first one is chosen again.
watch(() => address.value.zone, () => { address.value.owner = zoneOwners.value[0] ? ownerKey(zoneOwners.value[0]) : ''; });
const pickedOwner = computed(() => zoneOwners.value.find(o => ownerKey(o) === address.value.owner) || zoneOwners.value[0] || null);
async function addAddress() {
    const o = pickedOwner.value;
    if (!o) return;
    const j = await call('/addresses', 'POST', { owner_type: o.type, owner_id: o.id, name: address.value.name, sub: address.value.sub || null, zone: address.value.zone }, t('c_personal.adr_address_added'));
    if (j) { address.value.name = ''; address.value.sub = ''; }
}
const removeAddress = a => { if (window.confirm(t('c_personal.adr_address_remove_confirm', { address: a.short }))) call(`/addresses/${a.id}`, 'DELETE', null, t('c_personal.adr_address_removed')); };

const aliases = ref({});
const aliasOf = i => (aliases.value[ownerKey(i.owner)] ??= i.alias || '');
const saveAlias = i => call('/alias', 'POST', { owner_type: i.owner.type, owner_id: i.owner.id, alias: aliases.value[ownerKey(i.owner)] || null }, t('c_personal.adr_alias_saved'));

const lookup = ref(''), found = ref(null), finding = ref(false);
const lookupValid = computed(() => parseAddress(lookup.value, state.value.root ? [state.value.root] : []) !== null);
async function find() {
    error.value = ''; found.value = null; finding.value = true;
    try {
        const r = await fetch(`/settings/domains/find?address=${encodeURIComponent(lookup.value)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(r.status === 422 ? t('c_personal.adr_find_invalid') : t('c_personal.failed'));
        found.value = j;
    } catch (e) { error.value = e.message; } finally { finding.value = false; }
}

/* Domains and certificates */
const owners = computed(() => state.value.owners || []);
const domain = ref({ owner: owners.value[0] ? ownerKey(owners.value[0]) : '', name: '', renews_at: '' });
async function addDomain() {
    const o = owners.value.find(x => ownerKey(x) === domain.value.owner) || owners.value[0];
    if (!o) return;
    const j = await call('', 'POST', { owner_type: o.type, owner_id: o.id, name: domain.value.name, renews_at: domain.value.renews_at || null }, t('c_personal.adr_domain_added'));
    if (j) domain.value = { owner: domain.value.owner, name: '', renews_at: '' };
}
async function check(d) {
    const j = await call(`/${d.id}/verify`, 'POST', null);
    if (!j) return;
    if (j.checked?.result === 'verified') notice.value = t('c_personal.adr_check_verified');
    else error.value = t({ no_answer: 'c_personal.adr_check_no_answer', taken: 'c_personal.adr_check_taken' }[j.checked?.result] || 'c_personal.adr_check_missing');
}
const grants = ref({}); // domain id -> box id
const grantBox = d => { if (grants.value[d.id]) call(`/${d.id}/boxes`, 'POST', { server_id: grants.value[d.id] }, t('c_personal.adr_box_added')); };
const revokeBox = (d, b) => call(`/${d.id}/boxes/${b.id}`, 'DELETE', null, t('c_personal.adr_box_removed'));
const removeDomain = d => { if (window.confirm(t('c_personal.adr_domain_remove_confirm', { name: d.name }))) call(`/${d.id}`, 'DELETE', null, t('c_personal.adr_domain_removed')); };
const askCertificate = d => call(`/${d.id}/certificates`, 'POST', {}, t('c_personal.adr_cert_asked'));
const pasted = ref({}); // domain id -> { certificate, private_key }
const pastedOf = id => (pasted.value[id] ??= { certificate: '', private_key: '' });
async function keepCertificate(d) {
    const j = await call(`/${d.id}/certificates`, 'POST', pastedOf(d.id), t('c_personal.adr_cert_kept'));
    if (j) pasted.value[d.id] = { certificate: '', private_key: '' };
}
const removeCertificate = c => { if (window.confirm(t('c_personal.adr_cert_remove_confirm'))) call(`/certificates/${c.id}`, 'DELETE', null, t('c_personal.adr_cert_removed')); };
/* Where a domain stands, in one line of the first card. */
const domainNow = d => (d.state !== 'verified' ? 'c_boxpages.dom_wait' : d.certificates.some(c => c.state !== 'needs_acme' && c.state !== 'revoked' && c.flag !== 'expired') ? 'c_boxpages.dom_ready' : 'c_boxpages.dom_proved');
/* A certificate's state as a mark and a tone. */
const certLook = c => (c.state === 'needs_acme' ? ['clock', 'info'] : c.state === 'revoked' ? ['alert-triangle', 'warn'] : c.flag === 'expired' ? ['alert-triangle', 'warn'] : c.flag === 'soon' ? ['clock', 'warn'] : ['check', 'ok']);
const freeBoxes = d => (state.value.boxes || []).filter(b => !d.boxes.some(g => g.server_id === b.server_id));
</script>

<template>
    <SettingsShell current="domains" :title="t('c_personal.adr_title')">
        <template #intro>{{ t('c_boxpages.dom_intro') }}</template>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="!state.ready" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.adr_not_ready') }}</p></div>

        <!-- Operator order 2026-12-23: what this is for (the intro), what is here now, and the first act as one button. -->
        <FrameCard :title="t('c_boxpages.dom_first_t')" mark="globe" space="box" data-first-screen>
            <ul class="bx-marks" data-domain-state>
                <li v-if="!state.domains.length"><Icon name="minus" size="sm" />{{ t('c_boxpages.dom_none') }}</li>
                <li v-for="d in state.domains" :key="'now-' + d.id"><Icon :name="d.state === 'verified' ? 'check' : 'clock'" size="sm" /><span><strong data-no-i18n>{{ d.name }}</strong> {{ t(domainNow(d)) }}</span></li>
            </ul>
            <FlowStart surface="settings.domains" flow="own-domain" :may="state.ready && owners.length > 0" :label="state.domains.length ? t('c_boxpages.dom_start_more') : t('c_boxpages.dom_start')" />
        </FrameCard>

        <FrameCard :title="t('c_personal.adr_domains_title')" mark="globe" space="box">
            <p class="frame-row-s">{{ t('c_personal.adr_domains_note') }}</p>
            <!-- Wave Q: host on another box, short name and remove, one step at a time and by voice. -->
            <FlowStart v-if="state.domains.length" surface="settings.domains.manage" flow="manage-domain" variant="secondary" :label="t('c_boxpages.dom_manage')" />
            <EmptyState v-if="state.domains.length === 0" icon="globe" :title="t('c_personal.adr_domains_empty')" />

            <article v-for="d in state.domains" :key="d.id" class="bx-sub" :aria-label="d.name">
                <h3 class="bx-h3">{{ d.name }}</h3>
                <p class="bx-chips">
                    <span class="frame-chip" :class="d.state === 'verified' ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="d.state === 'verified' ? 'check' : 'clock'" size="sm" />{{ t(d.state === 'verified' ? 'c_personal.adr_state_verified' : 'c_personal.adr_state_unverified') }}</span>
                    <span v-if="d.flag" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t(`c_personal.adr_domain_flag_${d.flag}`) }}</span>
                </p>
                <p class="frame-row-s">
                    {{ t('c_personal.adr_owned_by', { name: d.owner.label }) }}
                    <template v-if="d.renews_at"> · {{ t('c_personal.adr_renews_on', { date: day(d.renews_at) }) }}</template>
                </p>
                <p v-if="d.note" class="frame-row-s">{{ d.note }}</p>

                <template v-if="d.can_manage">
                    <div v-if="d.state !== 'verified' && d.record" class="wz-form">
                        <p>{{ t('c_personal.adr_record_note') }}</p>
                        <CopyValue :label="t('c_personal.adr_record_host')" :value="d.record.host" />
                        <CopyValue :label="t('c_personal.adr_record_value')" :value="d.record.value" />
                    </div>
                    <div class="wz-actions">
                        <Btn variant="primary" :disabled="busy" @click="check(d)">{{ t(d.state === 'verified' ? 'c_personal.adr_check_again' : 'c_personal.adr_check') }}</Btn>
                        <span class="wz-grow"></span>
                        <Btn variant="ghost" :disabled="busy" @click="removeDomain(d)">{{ t('c_personal.adr_domain_remove') }}</Btn>
                    </div>
                </template>

                <h4 class="bx-h3">{{ t('c_personal.adr_boxes_title') }}</h4>
                <p v-if="d.boxes.length === 0" class="frame-row-s">{{ t('c_personal.adr_boxes_empty') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="b in d.boxes" :key="b.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ b.name || t('c_personal.adr_box_unnamed') }}</span><span v-if="b.expires_at" class="frame-row-s">{{ t('c_personal.adr_until', { date: day(b.expires_at) }) }}</span></span>
                        <Btn v-if="d.can_manage" size="sm" variant="ghost" :disabled="busy" @click="revokeBox(d, b)">{{ t('c_personal.adr_remove') }}</Btn>
                    </li>
                </ul>
                <form v-if="d.can_manage && d.state === 'verified' && freeBoxes(d).length" class="wz-form" @submit.prevent="grantBox(d)">
                    <Field :id="`adr-box-${d.id}`" :label="t('c_personal.adr_box_label')"><template #control="{ id }"><select :id="id" v-model="grants[d.id]" required class="select">
                        <option v-for="b in freeBoxes(d)" :key="b.server_id" :value="b.server_id">{{ b.name }}</option>
                    </select></template></Field>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn size="sm" variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.adr_box_add') }}</Btn></div>
                </form>
                <p v-else-if="d.can_manage && d.state === 'verified' && d.boxes.length === 0" class="frame-row-s">{{ t('c_personal.adr_no_trusted_boxes') }}</p>

                <h4 class="bx-h3">{{ t('c_personal.adr_certs_title') }}</h4>
                <p v-if="d.certificates.length === 0" class="frame-row-s">{{ t('c_personal.adr_certs_empty') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="c in d.certificates" :key="c.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-chip" :class="'frame-chip--' + certLook(c)[1]"><Icon :name="certLook(c)[0]" size="sm" />
                                <template v-if="c.state === 'needs_acme'">{{ t(d.delegation ? 'c_personal.adr_cert_waiting_record' : 'c_personal.adr_cert_waiting') }}</template>
                                <template v-else-if="c.state === 'revoked'">{{ t('c_personal.adr_cert_revoked') }}</template>
                                <template v-else-if="c.flag === 'expired'">{{ t('c_personal.adr_cert_expired', { date: day(c.expires_at) }) }}</template>
                                <template v-else-if="c.flag === 'soon'">{{ t('c_personal.adr_cert_soon', { date: day(c.expires_at) }) }}</template>
                                <template v-else>{{ t('c_personal.adr_cert_good', { date: day(c.expires_at) }) }}</template>
                            </span>
                            <span v-if="c.issuer" class="frame-row-s">{{ c.issuer }}</span>
                        </span>
                        <Btn v-if="d.can_manage" size="sm" variant="ghost" :disabled="busy" @click="removeCertificate(c)">{{ t('c_personal.adr_remove') }}</Btn>
                    </li>
                </ul>
                <template v-if="d.can_manage">
                    <!-- W-0498: the one CNAME record that lets this box get and renew the certificate. The DNS key of the domain stays with its holder. -->
                    <div v-if="d.state === 'verified' && d.delegation" class="wz-form">
                        <p>{{ t('c_personal.adr_delegation_note') }}</p>
                        <CopyValue :label="t('c_personal.adr_record_host')" :value="d.delegation.host" />
                        <CopyValue :label="t('c_personal.adr_delegation_target')" :value="d.delegation.value" />
                    </div>
                    <div v-if="d.state === 'verified'" class="wz-actions"><Btn variant="secondary" :disabled="busy" @click="askCertificate(d)">{{ t('c_personal.adr_cert_ask') }}</Btn></div>
                    <details class="bx-more">
                        <summary>{{ t('c_personal.adr_cert_have') }}</summary>
                        <form class="wz-form" @submit.prevent="keepCertificate(d)">
                            <Field :id="`adr-cert-${d.id}`" :label="t('c_personal.adr_cert_text')"><template #control="{ id }"><textarea :id="id" v-model="pastedOf(d.id).certificate" rows="4" spellcheck="false" autocomplete="off" required class="field-input" /></template></Field>
                            <Field :id="`adr-key-${d.id}`" :label="t('c_personal.adr_cert_key')" :hint="t('c_personal.adr_cert_key_note')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="pastedOf(d.id).private_key" :aria-describedby="describedBy" rows="4" spellcheck="false" autocomplete="off" required class="field-input" /></template></Field>
                            <div class="wz-actions"><span class="wz-grow"></span><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.adr_cert_keep') }}</Btn></div>
                        </form>
                    </details>
                </template>
            </article>

            <form v-if="owners.length" class="wz-form bx-sub" @submit.prevent="addDomain">
                <h3 class="bx-h3">{{ t('c_personal.adr_domain_add_title') }}</h3>
                <template v-if="owners.length > 1">
                    <Field id="adr-domain-owner" :label="t('c_personal.adr_owner_label')"><template #control="{ id }"><select :id="id" v-model="domain.owner" class="select">
                        <option v-for="o in owners" :key="ownerKey(o)" :value="ownerKey(o)">{{ o.label }}</option>
                    </select></template></Field>
                </template>
                <Field id="adr-domain-name" :label="t('c_personal.adr_domain_label')"><template #control="{ id }"><input :id="id" v-model="domain.name" type="text" maxlength="253" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_domain_sample')" class="field-input"></template></Field>
                <Field id="adr-domain-renews" :label="t('c_personal.adr_domain_renews')" :hint="t('c_personal.adr_domain_note', { days: state.soon_days })"><template #control="{ id, describedBy }"><input :id="id" v-model="domain.renews_at" :aria-describedby="describedBy" type="date" class="field-input"></template></Field>
                <div class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.adr_domain_add') }}</Btn></div>
            </form>
        </FrameCard>

        <FrameCard :title="t('c_personal.adr_addresses_title')" mark="mail" space="box">
            <p class="frame-row-s">{{ t('c_personal.adr_addresses_note') }}</p>
            <EmptyState v-if="state.addresses.length === 0" icon="mail" :title="t('c_personal.adr_addresses_empty')" />
            <ul v-else class="frame-list">
                <li v-for="a in state.addresses" :key="a.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ a.short }}<template v-if="a.owner.type !== 'user'"> · {{ a.owner.label }}</template></span>
                        <span v-if="a.full" class="frame-row-s">{{ t('c_personal.adr_form_full', { text: a.full }) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.adr_form_web', { text: a.web }) }}</span>
                    </span>
                    <Btn size="sm" variant="ghost" :disabled="busy" @click="removeAddress(a)">{{ t('c_personal.adr_remove') }}</Btn>
                </li>
            </ul>

            <p v-if="zones.length === 0" class="frame-row-s">{{ t('c_personal.adr_no_place') }}</p>
            <form v-else class="wz-form bx-sub" @submit.prevent="addAddress">
                <Field id="adr-zone" :label="t('c_personal.adr_zone_label')"><template #control="{ id }"><select :id="id" v-model="address.zone" required class="select">
                    <option v-for="z in zones" :key="z.zone" :value="z.zone">{{ z.zone }}</option>
                </select></template></Field>
                <template v-if="zoneOwners.length > 1">
                    <Field id="adr-owner" :label="t('c_personal.adr_owner_label')"><template #control="{ id }"><select :id="id" v-model="address.owner" class="select">
                        <option v-for="o in zoneOwners" :key="ownerKey(o)" :value="ownerKey(o)">{{ o.label }}</option>
                    </select></template></Field>
                </template>
                <Field id="adr-name" :label="t('c_personal.adr_name_label')" :hint="t('c_personal.adr_name_note')"><template #control="{ id, describedBy }"><input :id="id" v-model="address.name" :aria-describedby="describedBy" type="text" maxlength="63" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_name_sample')" class="field-input"></template></Field>
                <Field id="adr-sub" :label="t('c_personal.adr_sub_label')"><template #control="{ id }"><input :id="id" v-model="address.sub" type="text" maxlength="63" autocomplete="off" spellcheck="false" class="field-input"></template></Field>
                <div class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.adr_address_add') }}</Btn></div>
            </form>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard v-if="state.identities.length" :title="t('c_personal.adr_id_title')" mark="user" space="me">
                <p class="frame-row-s">{{ t('c_personal.adr_id_note') }}</p>
                <ul class="frame-list">
                    <li v-for="i in state.identities" :key="ownerKey(i.owner)" class="bx-stack-row">
                        <p class="frame-row-t">{{ i.text }} <span class="frame-row-s">· {{ i.owner.label }}</span></p>
                        <form class="wz-form" @submit.prevent="saveAlias(i)">
                            <Field :id="`adr-alias-${i.unique}`" :label="t('c_personal.adr_alias_label')"><template #control="{ id }"><input :id="id" :value="aliasOf(i)" type="text" maxlength="63" autocomplete="off" spellcheck="false" @input="aliases[ownerKey(i.owner)] = $event.target.value" class="field-input"></template></Field>
                            <div class="wz-actions"><span class="wz-grow"></span><Btn size="sm" variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.adr_alias_save') }}</Btn></div>
                        </form>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_personal.adr_find_title')" mark="search" space="box">
                <form class="wz-form" @submit.prevent="find">
                    <Field id="adr-lookup" :label="t('c_personal.adr_find_label')"><template #control="{ id }"><input :id="id" v-model="lookup" type="text" maxlength="320" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_find_sample')" class="field-input"></template></Field>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn variant="secondary" type="submit" :disabled="finding || !lookupValid"><Icon name="search" size="sm" />{{ t('c_personal.adr_find_go') }}</Btn></div>
                </form>
                <div v-if="found" role="status">
                    <p v-if="found.owner" class="frame-row-t">{{ t(`c_personal.adr_found_${found.owner.type}`, { name: found.owner.label }) }}</p>
                    <p v-else class="frame-row-s">{{ t('c_personal.adr_found_unknown') }}</p>
                    <p v-if="found.boxes.length === 0" class="frame-row-s">{{ t('c_personal.adr_found_no_boxes') }}</p>
                    <ul v-else class="frame-list">
                        <li v-for="b in found.boxes" :key="b.server_id" class="frame-row"><span class="frame-row-t">{{ b.name || t('c_personal.adr_box_unnamed') }}</span></li>
                    </ul>
                </div>
            </FrameCard>
        </div>
    </SettingsShell>
</template>
