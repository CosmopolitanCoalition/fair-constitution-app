<script setup>
/**
 * The "Addresses and domains" page (W-0495, W-0498). A person sees their addresses in every
 * written form and adds one in a place they belong to. A holder adds its own domain, proves it
 * with one DNS record, lets chosen boxes host it, and keeps its certificates. Dates that end soon
 * are marked. A private key is sent to the node once and is never shown again.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { parse as parseAddress } from '@/lib/addressText';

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
const freeBoxes = d => (state.value.boxes || []).filter(b => !d.boxes.some(g => g.server_id === b.server_id));
</script>

<template>
    <SettingsShell current="domains" :title="t('c_personal.adr_title')">
        <template #intro>{{ t('c_personal.adr_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.adr_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="adr-addresses">
            <h3 id="adr-addresses">{{ t('c_personal.adr_addresses_title') }}</h3>
            <p class="muted">{{ t('c_personal.adr_addresses_note') }}</p>
            <p v-if="state.addresses.length === 0" class="muted">{{ t('c_personal.adr_addresses_empty') }}</p>
            <ul class="settings-list">
                <li v-for="a in state.addresses" :key="a.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ a.short }}</strong>
                        <span v-if="a.owner.type !== 'user'" class="muted"> · {{ a.owner.label }}</span>
                        <br>
                        <small v-if="a.full" class="muted">{{ t('c_personal.adr_form_full', { text: a.full }) }}<br></small>
                        <small class="muted">{{ t('c_personal.adr_form_web', { text: a.web }) }}</small>
                    </span>
                    <button type="button" class="btn btn--secondary" :disabled="busy" @click="removeAddress(a)">{{ t('c_personal.adr_remove') }}</button>
                </li>
            </ul>

            <p v-if="zones.length === 0" class="muted">{{ t('c_personal.adr_no_place') }}</p>
            <form v-else @submit.prevent="addAddress">
                <label for="adr-zone">{{ t('c_personal.adr_zone_label') }}</label>
                <select id="adr-zone" v-model="address.zone" required>
                    <option v-for="z in zones" :key="z.zone" :value="z.zone">{{ z.zone }}</option>
                </select>
                <template v-if="zoneOwners.length > 1">
                    <label for="adr-owner">{{ t('c_personal.adr_owner_label') }}</label>
                    <select id="adr-owner" v-model="address.owner">
                        <option v-for="o in zoneOwners" :key="ownerKey(o)" :value="ownerKey(o)">{{ o.label }}</option>
                    </select>
                </template>
                <label for="adr-name">{{ t('c_personal.adr_name_label') }}</label>
                <input id="adr-name" v-model="address.name" type="text" maxlength="63" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_name_sample')">
                <label for="adr-sub">{{ t('c_personal.adr_sub_label') }}</label>
                <input id="adr-sub" v-model="address.sub" type="text" maxlength="63" autocomplete="off" spellcheck="false">
                <p class="muted">{{ t('c_personal.adr_name_note') }}</p>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.adr_address_add') }}</button>
            </form>
        </section>

        <section v-if="state.identities.length" class="app-setting-card" aria-labelledby="adr-ids">
            <h3 id="adr-ids">{{ t('c_personal.adr_id_title') }}</h3>
            <p class="muted">{{ t('c_personal.adr_id_note') }}</p>
            <ul class="settings-list">
                <li v-for="i in state.identities" :key="ownerKey(i.owner)">
                    <strong>{{ i.text }}</strong><span class="muted"> · {{ i.owner.label }}</span>
                    <form class="cluster" @submit.prevent="saveAlias(i)">
                        <label :for="`adr-alias-${i.unique}`">{{ t('c_personal.adr_alias_label') }}</label>
                        <input :id="`adr-alias-${i.unique}`" :value="aliasOf(i)" type="text" maxlength="63" autocomplete="off" spellcheck="false" @input="aliases[ownerKey(i.owner)] = $event.target.value">
                        <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.adr_alias_save') }}</button>
                    </form>
                </li>
            </ul>
        </section>

        <section class="app-setting-card" aria-labelledby="adr-find">
            <h3 id="adr-find">{{ t('c_personal.adr_find_title') }}</h3>
            <form @submit.prevent="find">
                <label for="adr-lookup">{{ t('c_personal.adr_find_label') }}</label>
                <input id="adr-lookup" v-model="lookup" type="text" maxlength="320" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_find_sample')">
                <button class="btn btn--secondary" :disabled="finding || !lookupValid">{{ t('c_personal.adr_find_go') }}</button>
            </form>
            <div v-if="found" role="status">
                <p v-if="found.owner">{{ t(`c_personal.adr_found_${found.owner.type}`, { name: found.owner.label }) }}</p>
                <p v-else class="muted">{{ t('c_personal.adr_found_unknown') }}</p>
                <p v-if="found.boxes.length === 0" class="muted">{{ t('c_personal.adr_found_no_boxes') }}</p>
                <ul class="settings-list">
                    <li v-for="b in found.boxes" :key="b.server_id"><strong>{{ b.name || t('c_personal.adr_box_unnamed') }}</strong></li>
                </ul>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="adr-domains">
            <h3 id="adr-domains">{{ t('c_personal.adr_domains_title') }}</h3>
            <p class="muted">{{ t('c_personal.adr_domains_note') }}</p>
            <p v-if="state.domains.length === 0" class="muted">{{ t('c_personal.adr_domains_empty') }}</p>

            <article v-for="d in state.domains" :key="d.id" class="app-setting-card" :aria-label="d.name">
                <h4>
                    {{ d.name }}
                    <span class="settings-pill">{{ t(d.state === 'verified' ? 'c_personal.adr_state_verified' : 'c_personal.adr_state_unverified') }}</span>
                    <span v-if="d.flag" class="settings-pill">{{ t(`c_personal.adr_domain_flag_${d.flag}`) }}</span>
                </h4>
                <p class="muted">
                    {{ t('c_personal.adr_owned_by', { name: d.owner.label }) }}
                    <template v-if="d.renews_at"> · {{ t('c_personal.adr_renews_on', { date: day(d.renews_at) }) }}</template>
                </p>
                <p v-if="d.note" class="muted">{{ d.note }}</p>

                <template v-if="d.can_manage">
                    <div v-if="d.state !== 'verified' && d.record">
                        <p>{{ t('c_personal.adr_record_note') }}</p>
                        <label :for="`adr-host-${d.id}`">{{ t('c_personal.adr_record_host') }}</label>
                        <input :id="`adr-host-${d.id}`" type="text" readonly :value="d.record.host">
                        <label :for="`adr-value-${d.id}`">{{ t('c_personal.adr_record_value') }}</label>
                        <input :id="`adr-value-${d.id}`" type="text" readonly :value="d.record.value">
                    </div>
                    <div class="cluster">
                        <button type="button" class="btn btn--primary" :disabled="busy" @click="check(d)">{{ t(d.state === 'verified' ? 'c_personal.adr_check_again' : 'c_personal.adr_check') }}</button>
                        <button type="button" class="btn btn--secondary" :disabled="busy" @click="removeDomain(d)">{{ t('c_personal.adr_domain_remove') }}</button>
                    </div>
                </template>

                <h5>{{ t('c_personal.adr_boxes_title') }}</h5>
                <p v-if="d.boxes.length === 0" class="muted">{{ t('c_personal.adr_boxes_empty') }}</p>
                <ul class="settings-list">
                    <li v-for="b in d.boxes" :key="b.id" class="cluster" style="justify-content: space-between">
                        <span>{{ b.name || t('c_personal.adr_box_unnamed') }}<small v-if="b.expires_at" class="muted"> · {{ t('c_personal.adr_until', { date: day(b.expires_at) }) }}</small></span>
                        <button v-if="d.can_manage" type="button" class="btn btn--secondary" :disabled="busy" @click="revokeBox(d, b)">{{ t('c_personal.adr_remove') }}</button>
                    </li>
                </ul>
                <form v-if="d.can_manage && d.state === 'verified' && freeBoxes(d).length" class="cluster" @submit.prevent="grantBox(d)">
                    <label :for="`adr-box-${d.id}`">{{ t('c_personal.adr_box_label') }}</label>
                    <select :id="`adr-box-${d.id}`" v-model="grants[d.id]" required>
                        <option v-for="b in freeBoxes(d)" :key="b.server_id" :value="b.server_id">{{ b.name }}</option>
                    </select>
                    <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.adr_box_add') }}</button>
                </form>
                <p v-else-if="d.can_manage && d.state === 'verified' && d.boxes.length === 0" class="muted">{{ t('c_personal.adr_no_trusted_boxes') }}</p>

                <h5>{{ t('c_personal.adr_certs_title') }}</h5>
                <p v-if="d.certificates.length === 0" class="muted">{{ t('c_personal.adr_certs_empty') }}</p>
                <ul class="settings-list">
                    <li v-for="c in d.certificates" :key="c.id" class="cluster" style="justify-content: space-between">
                        <span>
                            <template v-if="c.state === 'needs_acme'">{{ t('c_personal.adr_cert_waiting') }}</template>
                            <template v-else-if="c.flag === 'expired'">{{ t('c_personal.adr_cert_expired', { date: day(c.expires_at) }) }}</template>
                            <template v-else-if="c.flag === 'soon'">{{ t('c_personal.adr_cert_soon', { date: day(c.expires_at) }) }}</template>
                            <template v-else>{{ t('c_personal.adr_cert_good', { date: day(c.expires_at) }) }}</template>
                            <small v-if="c.issuer" class="muted"> · {{ c.issuer }}</small>
                        </span>
                        <button v-if="d.can_manage" type="button" class="btn btn--secondary" :disabled="busy" @click="removeCertificate(c)">{{ t('c_personal.adr_remove') }}</button>
                    </li>
                </ul>
                <template v-if="d.can_manage">
                    <button v-if="d.state === 'verified'" type="button" class="btn btn--secondary" :disabled="busy" @click="askCertificate(d)">{{ t('c_personal.adr_cert_ask') }}</button>
                    <details>
                        <summary>{{ t('c_personal.adr_cert_have') }}</summary>
                        <form @submit.prevent="keepCertificate(d)">
                            <label :for="`adr-cert-${d.id}`">{{ t('c_personal.adr_cert_text') }}</label>
                            <textarea :id="`adr-cert-${d.id}`" v-model="pastedOf(d.id).certificate" rows="4" spellcheck="false" autocomplete="off" required />
                            <label :for="`adr-key-${d.id}`">{{ t('c_personal.adr_cert_key') }}</label>
                            <textarea :id="`adr-key-${d.id}`" v-model="pastedOf(d.id).private_key" rows="4" spellcheck="false" autocomplete="off" required />
                            <p class="muted">{{ t('c_personal.adr_cert_key_note') }}</p>
                            <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.adr_cert_keep') }}</button>
                        </form>
                    </details>
                </template>
            </article>

            <form v-if="owners.length" @submit.prevent="addDomain">
                <h4>{{ t('c_personal.adr_domain_add_title') }}</h4>
                <template v-if="owners.length > 1">
                    <label for="adr-domain-owner">{{ t('c_personal.adr_owner_label') }}</label>
                    <select id="adr-domain-owner" v-model="domain.owner">
                        <option v-for="o in owners" :key="ownerKey(o)" :value="ownerKey(o)">{{ o.label }}</option>
                    </select>
                </template>
                <label for="adr-domain-name">{{ t('c_personal.adr_domain_label') }}</label>
                <input id="adr-domain-name" v-model="domain.name" type="text" maxlength="253" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.adr_domain_sample')">
                <label for="adr-domain-renews">{{ t('c_personal.adr_domain_renews') }}</label>
                <input id="adr-domain-renews" v-model="domain.renews_at" type="date">
                <p class="muted">{{ t('c_personal.adr_domain_note', { days: state.soon_days }) }}</p>
                <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.adr_domain_add') }}</button>
            </form>
        </section>
    </SettingsShell>
</template>
