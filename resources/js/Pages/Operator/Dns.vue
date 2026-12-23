<script setup>
/**
 * Operator/Dns: names and certificates (lane R5b redraw).
 *
 * It reads the certificate broker of the mesh: the domain keys this box keeps (never shown again),
 * which broker may act for which domain, the certificates on this box and, where this box is a
 * broker, every certificate it issued. Setting and forgetting a domain key posts to the existing
 * /federation/broker endpoints.
 *
 * What is not built is said in plain words in one card: certificates for every name under a domain,
 * moving boxes that update their own record, weekly issue limits, and DNS providers other than
 * Cloudflare. Nothing of those is shown as if it worked. Only a signed-in operator of this box reads
 * the keys and the lists (the controller sends no data to anyone else).
 *
 * W-0498, W-0824: the first card is the certificate service of the box. The owner chooses no service,
 * the test service or the real one, and gives the contact address and the zone for certificate
 * challenges. It posts to /operator/dns/certificate-service. No key is in that form. The guide
 * "Certificates of this box" does the same steps one at a time, and by voice.
 */
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SecretInput from '@/Components/Wizard/SecretInput.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import OperatorAccess from '@/Components/Node/OperatorAccess.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import FlowStart from '@/Components/Flows/FlowStart.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();
const localeFmt = useLocaleFormat();

const props = defineProps({
    surface: { type: Object, default: null },
    authed: { type: Boolean, default: false },
    operator: { type: String, default: null },
    /** null for a person who is not an operator of this box: see the controller's gate. */
    dns: { type: Object, default: null },
});

const credDomain = ref('');
const credZone = ref('');
const credToken = ref('');
const busy = ref(false);
const credentials = computed(() => props.dns?.credentials ?? []);
const authorizations = computed(() => props.dns?.authorizations ?? []);
const installed = computed(() => props.dns?.installed_certs ?? []);
const issuances = computed(() => props.dns?.issuances ?? []);

function setCredential() {
    if (!credDomain.value || !credZone.value || !credToken.value) return;
    busy.value = true;
    router.post('/federation/broker/credentials', {
        domain: credDomain.value,
        zone_id: credZone.value,
        cloudflare_token: credToken.value,
    }, {
        preserveScroll: true,
        onFinish: () => { busy.value = false; credToken.value = ''; },
    });
}

function forgetCredential(domain) {
    busy.value = true;
    router.post('/federation/broker/credentials/forget', { domain }, {
        preserveScroll: true,
        onFinish: () => { busy.value = false; },
    });
}

/* The certificate service of the box: what is saved now, and the form that changes it. */
const page = usePage();
const service = computed(() => props.dns?.service ?? { ready: false, authority: 'off', email: '', zone: '', from: 'none', key: false, key_domain: null });
const svc = ref({ authority: service.value.authority, email: service.value.email, zone: service.value.zone });
const svcBusy = ref(false);
const svcSaved = ref(false);
const svcError = computed(() => page.props.errors?.service ?? null);
const svcChoices = computed(() => ['test', 'real', 'off'].map((value) => ({ value, label: t('c_boxpages.dns_svc_pick_' + value) })));
function saveService() {
    svcBusy.value = true;
    svcSaved.value = false;
    router.post('/operator/dns/certificate-service', { authority: svc.value.authority, email: svc.value.email, zone: svc.value.zone }, {
        preserveScroll: true,
        onSuccess: () => { svcSaved.value = !page.props.errors?.service; },
        onFinish: () => { svcBusy.value = false; },
    });
}

const fmtEpoch = (n) => (n ? localeFmt.date(new Date(n * 1000)) : '');
const certLook = (c) => (c.expired ? ['alert-triangle', 'warn', 'dns_cert_expired'] : c.expiring ? ['clock', 'warn', 'dns_cert_soon'] : ['check', 'ok', 'dns_cert_good']);
/* The parts that are designed and not built. Each is one plain line; none is offered as a control. */
const NOT_BUILT = ['wildcard', 'moving', 'limits', 'providers'];
</script>

<template>
    <NodeFrame :title="t('c_boxpages.dns_title')">
        <template #intro>{{ t('c_boxpages.dns_intro') }}</template>

        <!-- W-0666 (one sign-in): no operator sign-in exists. A guest signs in at /login; a member reads who gives the permission. -->
        <OperatorAccess v-if="!authed" />

        <template v-else>
            <FrameCard :title="t('c_boxpages.dns_how_title')" mark="info" space="box">
                <ol class="wz-steps-plain">
                    <li><p>{{ t('c_boxpages.dns_how_1') }}</p></li>
                    <li><p>{{ t('c_boxpages.dns_how_2') }}</p></li>
                    <li><p>{{ t('c_boxpages.dns_how_3') }}</p></li>
                    <li><p>{{ t('c_boxpages.dns_how_4') }}</p></li>
                </ol>
            </FrameCard>

            <FrameCard :title="t('c_boxpages.dns_svc_title')" mark="shield" space="box">
                <p class="frame-row-s">{{ t('c_boxpages.dns_svc_body') }}</p>
                <p class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_boxpages.dns_svc_now_' + service.authority) }}</span>
                        <span class="frame-row-s">{{ t('c_boxpages.dns_svc_from_' + service.from) }}</span>
                    </span>
                    <span v-if="service.authority !== 'off' && service.key" class="frame-chip frame-chip--ok"><Icon name="lock" size="sm" />{{ t('c_boxpages.dns_svc_key_kept', { domain: service.key_domain }) }}</span>
                    <span v-else-if="service.authority !== 'off'" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_boxpages.dns_svc_key_missing') }}</span>
                </p>
                <FlowStart surface="operator.dns" flow="box-certificates" :may="true" :label="t('c_boxpages.dns_svc_guide')" />
                <form class="wz-form bx-sub" @submit.prevent="saveService">
                    <RadioGroup v-model="svc.authority" :options="svcChoices" :label="t('c_boxpages.dns_svc_pick_label')" name="dns-service-authority" />
                    <template v-if="svc.authority !== 'off'">
                        <Field :label="t('c_boxpages.dns_svc_email_label')" :hint="t('c_boxpages.dns_svc_email_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="svc.email" :aria-describedby="describedBy" class="field-input" type="email" autocomplete="off" spellcheck="false" maxlength="190" /></template>
                        </Field>
                        <Field :label="t('c_boxpages.dns_svc_zone_label')" :hint="t('c_boxpages.dns_svc_zone_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="svc.zone" :aria-describedby="describedBy" class="field-input" type="text" autocomplete="off" spellcheck="false" maxlength="253" /></template>
                        </Field>
                    </template>
                    <p v-if="svcError" class="field-error" role="alert"><Icon name="alert-triangle" size="sm" /> {{ svcError }}</p>
                    <p v-else-if="svcSaved" class="frame-row-s" role="status"><Icon name="check" size="sm" /> {{ t('c_boxpages.dns_svc_saved') }}</p>
                    <div class="wz-actions"><span class="wz-grow"></span><Btn type="submit" variant="primary" :disabled="svcBusy || !service.ready">{{ t('c_boxpages.dns_svc_save') }}</Btn></div>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_boxpages.dns_keys_title')" mark="key" space="box">
                <EmptyState v-if="credentials.length === 0" icon="key" :title="t('c_boxpages.dns_keys_none')" :body="t('c_boxpages.dns_keys_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="row in credentials" :key="row.domain" class="frame-row bx-row-wrap">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.domain }}</span>
                            <span class="frame-row-s">{{ t('c_boxpages.dns_zone', { zone: row.zone_id }) }}</span>
                            <span class="frame-row-s">{{ row.source === 'local' ? t('c_boxpages.dns_source_here') : t('c_boxpages.dns_source_mesh') }}</span>
                        </span>
                        <span v-if="row.configured" class="frame-chip frame-chip--ok"><Icon name="lock" size="sm" />{{ t('c_boxpages.dns_key_kept') }}</span>
                        <span v-else class="frame-chip frame-chip--warn"><Icon name="minus" size="sm" />{{ t('c_boxpages.dns_key_missing') }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="forgetCredential(row.domain)">{{ t('c_boxpages.dns_forget') }}</Btn>
                    </li>
                </ul>

                <form class="wz-form bx-sub" @submit.prevent="setCredential">
                    <h3 class="bx-h3">{{ t('c_boxpages.dns_add_title') }}</h3>
                    <p class="frame-row-s">{{ t('c_boxpages.dns_add_body') }}</p>
                    <Field :label="t('c_boxpages.dns_domain_label')">
                        <template #control="{ id }"><input :id="id" v-model="credDomain" class="field-input" type="text" autocomplete="off" spellcheck="false" :placeholder="t('c_operator_pages.dns.cred_domain_ph', 'domain (example.org)')" /></template>
                    </Field>
                    <Field :label="t('c_boxpages.dns_zone_label')" :hint="t('c_boxpages.dns_zone_hint')">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="credZone" :aria-describedby="describedBy" class="field-input" type="text" autocomplete="off" spellcheck="false" /></template>
                    </Field>
                    <SecretInput v-model="credToken" :label="t('c_boxpages.dns_token_label')" :hint="t('c_boxpages.dns_token_hint')" name="dns-broker-token" />
                    <div class="wz-actions"><span class="wz-grow"></span><Btn type="submit" variant="primary" :disabled="busy || !credDomain || !credZone || !credToken">{{ t('c_boxpages.dns_save') }}</Btn></div>
                </form>
            </FrameCard>

            <div class="frame-grid">
                <FrameCard :title="t('c_boxpages.dns_brokers_title')" mark="globe" space="box">
                    <p class="frame-row-s">{{ t('c_boxpages.dns_brokers_body') }}</p>
                    <EmptyState v-if="authorizations.length === 0" icon="globe" :title="t('c_boxpages.dns_brokers_none')" />
                    <ul v-else class="frame-list">
                        <li v-for="row in authorizations" :key="row.domain" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ row.domain }}</span><span class="frame-row-s">{{ t('c_boxpages.dns_broker_known') }}</span></span>
                            <span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_boxpages.dns_signed') }}</span>
                        </li>
                    </ul>
                </FrameCard>

                <FrameCard :title="t('c_boxpages.dns_certs_title')" mark="shield" space="box">
                    <p class="frame-row-s">{{ t('c_boxpages.dns_certs_counts', { grants: (dns?.received_grants ?? []).length, certs: installed.length }) }}</p>
                    <EmptyState v-if="installed.length === 0" icon="shield" :title="t('c_boxpages.dns_certs_none')" />
                    <ul v-else class="frame-list">
                        <li v-for="row in installed" :key="row.fqdn" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ row.fqdn }}</span>
                                <span class="frame-row-s">{{ t('c_boxpages.dns_cert_until', { date: localeFmt.date(new Date(row.not_after)), n: row.days_left }) }}</span>
                            </span>
                            <span class="frame-chip" :class="'frame-chip--' + certLook(row)[1]"><Icon :name="certLook(row)[0]" size="sm" />{{ t('c_boxpages.' + certLook(row)[2]) }}</span>
                        </li>
                    </ul>
                </FrameCard>
            </div>

            <FrameCard v-if="issuances.length" :title="t('c_boxpages.dns_ledger_title')" mark="file-text" space="box">
                <p class="frame-row-s">{{ t('c_boxpages.dns_ledger_body') }}</p>
                <ul class="frame-list">
                    <li v-for="row in issuances" :key="row.fqdn + row.issued_at" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.fqdn }}</span>
                            <span class="frame-row-s">{{ t('c_boxpages.dns_ledger_line', { issued: fmtEpoch(row.issued_at), until: fmtEpoch(row.not_after) }) }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_boxpages.dns_not_built_title')" mark="info" space="box">
                <p>{{ t('c_boxpages.dns_not_built_body') }}</p>
                <ul class="frame-list">
                    <li v-for="k in NOT_BUILT" :key="k" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_boxpages.dns_nb_' + k) }}</span>
                            <span class="frame-row-s">{{ t('c_boxpages.dns_nb_' + k + '_body') }}</span>
                        </span>
                        <span class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_boxpages.dns_nb_state') }}</span>
                    </li>
                </ul>
                <p class="frame-row-s"><Icon name="check" size="sm" /> {{ t('c_boxpages.dns_built_now') }}</p>
            </FrameCard>
        </template>

        <template #about>
            <p>{{ t('c_boxpages.dns_about') }} <a href="/operator/mesh">{{ t('c_operator_pages.dns.about_link', 'the server mesh') }}</a>.</p>
        </template>
    </NodeFrame>
</template>
