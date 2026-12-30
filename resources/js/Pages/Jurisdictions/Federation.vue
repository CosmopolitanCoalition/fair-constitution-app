<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/Federation — the operator's host connections console at /operator/federation,
 * in the one frame (CivicPage + FrameCards, no HostNav). Anyone may read it. Every write
 * (channels, broker credentials, discover / handshake / probe, transports, join and leave,
 * invite keys, adoption and read-write requests) keeps its endpoint and its operator gate
 * (host.authed) exactly as before. Read-write authority is never granted here: it is the
 * governed flow (Art. V §7).
 */
import { tail } from '@/lib/joinText.js';
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import '../../../css/cga/secret-field.css'; // the key field (.wz-secret)
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SyncProgress from '@/Components/Federation/SyncProgress.vue';
import { HOST_PAGES } from '@/Components/Operator/hostNavigation.js';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, default: null },
    instance: { type: Object, required: true },
    mirror: { type: Object, default: () => ({ is_mirror: false }) },
    roots: { type: Array, default: () => [] },
    peers: { type: Array, default: () => [] },
    sync: { type: Array, default: () => [] },
    checkpoints: { type: Array, default: () => [] },
    claims: { type: Array, default: () => [] },
    host: { type: Object, default: () => ({ authed: false }) },
    mesh: { type: Object, default: () => ({ gates: [], transports: [], self_url: null, probe: null }) },
    roles: { type: Object, default: () => ({ channels: [], scope: null, pending: [] }) },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
// W-0666 (one sign-in): no operator sign-in exists. A guest signs in at /login; a signed-in person
// without the node operator permission reads who gives it.
const signedIn = computed(() => !!page.props.auth?.user);

// G3b/G3c — "Join a cluster": a stepped wizard that adopts this instance as a
// read-only mirror and composes the adoption negotiation (what to pull, the
// relationship, instance options). co_member is ADVISORY — read-write is never
// granted by joining; it is a separate governed request (Art. V §7).
const joinForm = useForm({
    host_url: '',
    join_key: '',
    requested_relation: 'mirror',
    requested_scope_jurisdiction_id: '',
    note: '',
    geodata_posture: 'already_have',
});
const joinStep = ref(1);
const joinScopeMode = ref('whole'); // 'whole' (whole corpus) | 'subtree'
const syncPanel = ref(null); // SyncProgress — kicked to poll the moment a join is accepted
const joinSteps = computed(() => [
    { key: '1', label: t('c_jurisdictions.federation.step_host_key', 'Host & key') },
    { key: '2', label: t('c_jurisdictions.federation.step_what_pull', 'What to pull') },
    { key: '3', label: t('c_jurisdictions.federation.step_relationship', 'Relationship') },
    { key: '4', label: t('c_jurisdictions.federation.step_review', 'Review') },
]);

const join = () => {
    joinForm
        .transform((data) => ({
            ...data,
            requested_scope_jurisdiction_id:
                joinScopeMode.value === 'subtree' && data.requested_scope_jurisdiction_id
                    ? data.requested_scope_jurisdiction_id
                    : null,
        }))
        .post('/federation/cluster/join', {
            preserveScroll: true,
            onSuccess: () => syncPanel.value?.start(),
        });
};

const leave = () => {
    if (window.confirm(t('c_jurisdictions.federation.confirm_leave', 'Leave the cluster? This instance will stop being a read-only mirror.'))) {
        router.post('/federation/cluster/leave', {}, { preserveScroll: true });
    }
};

// G3c — mirror-side: petition the host for read-write authority over a subtree.
// Operator-grade; it only composes + sends the request (the host's government
// decides, Art. V §7). It grants nothing locally.
const rwForm = useForm({ root_jurisdiction_id: props.roots?.[0]?.id ?? '', note: '' });
const requestRw = () => rwForm.post('/federation/cluster/request-read-write', { preserveScroll: true });

// G3c — host adoption console (operator-gated). The minted key is a ONE-SHOT
// flash, gone on reload — it is shown only once.
const mintedKey = computed(() => page.props.flash?.minted_key ?? null);
const mintForm = useForm({ max_uses: 1, expires_in_days: null });
const mint = () => mintForm.post('/federation/host/keys', { preserveScroll: true });
const revokeKey = (handle) => {
    if (window.confirm(t('c_jurisdictions.federation.confirm_revoke_key', { handle }))) {
        router.post('/federation/host/keys/revoke', { handle }, { preserveScroll: true });
    }
};
const approveReq = (id) => router.post(`/federation/host/requests/${id}/approve`, {}, { preserveScroll: true });
const rejectReq = (id) => router.post(`/federation/host/requests/${id}/reject`, {}, { preserveScroll: true });
const denyRw = (id) => router.post(`/federation/host/rw/${id}/deny`, {}, { preserveScroll: true });

// G8b — the operator's two-way mesh setup + verification gates. discover/handshake/probe
// are the GUI front doors to federation:peer:discover/:handshake + mesh:doctor; the gates
// checklist is the operator's "run the tests, get the greens." The probe result is read
// from props.mesh.probe (the controller flashes it back into the prop).
const discoverForm = useForm({ url: '' });
const discover = () => discoverForm.post('/federation/mesh/discover', { preserveScroll: true });
const handshakeForm = useForm({ peer: '' });
const handshake = () => handshakeForm.post('/federation/mesh/handshake', { preserveScroll: true });
const probeForm = useForm({ target: '' });
const probe = () => probeForm.post('/federation/mesh/probe', { preserveScroll: true });
const recheckGates = () => router.reload({ only: ['mesh'], preserveScroll: true });
const meshProbe = computed(() => props.mesh?.probe ?? null);

const shortId = (id) => (id ? String(id).slice(0, 8) : noneWord());

/* Every state is a code word; each shows as a chip with an icon and a plain word, never colour alone. */
const unknown = () => ({ tone: 'muted', word: t('c_civic_frame.stage_unknown') });
const GATE = {
    pass: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_gate_pass') }),
    warn: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_gate_warn') }),
    fail: () => ({ tone: 'bad', word: t('c_civic_frame.rd_fed_gate_fail') }),
};
const gateChip = (s) => (GATE[s] ?? unknown)();
const CHANNEL = {
    established: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_ch_established') }),
    qualifiable: () => ({ tone: 'info', word: t('c_civic_frame.rd_fed_ch_qualifiable') }),
    requested: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_ch_requested') }),
    'needs-config': () => ({ tone: 'muted', word: t('c_civic_frame.rd_fed_ch_needs_config') }),
    lapsed: () => ({ tone: 'bad', word: t('c_civic_frame.rd_fed_ch_lapsed') }),
};
const channelChip = (s) => (CHANNEL[s] ?? unknown)();
const kindWord = (k) => (k === 'governed' ? t('c_civic_frame.rd_fed_kind_governed') : k === 'self-asserted' ? t('c_civic_frame.rd_fed_kind_self') : t('c_civic_frame.stage_unknown'));
const PEER = {
    discovered: () => ({ tone: 'muted', word: t('c_civic_frame.rd_fed_peer_discovered') }),
    handshake: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_peer_handshake') }),
    trust_established: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_peer_trusted') }),
    syncing: () => ({ tone: 'info', word: t('c_civic_frame.rd_fed_peer_syncing') }),
    conflict_resolution: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_peer_conflict') }),
    border_settled: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_peer_border') }),
    merged: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_peer_merged') }),
    departed: () => ({ tone: 'bad', word: t('c_civic_frame.rd_fed_peer_departed') }),
};
const peerChip = (s) => (PEER[s] ?? unknown)();
const RESULT = {
    applied: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_res_applied') }),
    conflict_authoritative_wins: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_res_conflict') }),
    rejected_tamper: () => ({ tone: 'bad', word: t('c_civic_frame.rd_fed_res_tamper') }),
    rejected_non_authoritative: () => ({ tone: 'bad', word: t('c_civic_frame.rd_fed_res_not_holder') }),
};
const resultChip = (s) => (RESULT[s] ?? unknown)();
const DIRECTION = {
    in: () => t('c_civic_frame.rd_fed_dir_in'), incoming: () => t('c_civic_frame.rd_fed_dir_in'),
    out: () => t('c_civic_frame.rd_fed_dir_out'), outgoing: () => t('c_civic_frame.rd_fed_dir_out'),
    initiated: () => t('c_civic_frame.rd_fed_dir_out'), local: () => t('c_civic_frame.rd_fed_dir_local'),
};
const directionWord = (d) => (DIRECTION[d] ? DIRECTION[d]() : t('c_civic_frame.stage_unknown'));
const RESOLUTION = {
    uncontested: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_claim_uncontested') }),
    recognized: () => ({ tone: 'ok', word: t('c_civic_frame.rd_fed_claim_recognized') }),
    negotiating: () => ({ tone: 'warn', word: t('c_civic_frame.rd_fed_claim_negotiating') }),
    mirrored: () => ({ tone: 'info', word: t('c_civic_frame.rd_fed_claim_mirrored') }),
};
const resolutionChip = (s) => (RESOLUTION[s] ?? unknown)();
const MEMBERSHIP = {
    requested: () => t('c_civic_frame.rd_fed_mem_requested'), admitted: () => t('c_civic_frame.rd_fed_mem_admitted'),
    syncing: () => t('c_civic_frame.rd_fed_peer_syncing'), live: () => t('c_civic_frame.rd_fed_mem_live'),
    suspended: () => t('c_civic_frame.rd_fed_mem_suspended'), departed: () => t('c_civic_frame.rd_fed_peer_departed'),
    rejected: () => t('c_civic_frame.rd_state_rejected'),
};
const membershipWord = (s) => (MEMBERSHIP[s] ? MEMBERSHIP[s]() : t('c_civic_frame.stage_unknown'));
/* A pending request names a channel by its code; the channel list carries its plain name. */
const capLabel = (cap) => props.roles.channels?.find((c) => c.capability === cap)?.label ?? cap;

// Mesh Roles ★14/★15 — the Role Board. A box's role = the SET of channels it has established; each is
// qualified → requested → approved → joined independently. Controls sit behind the operator guard.
const establishChannel = (capability) => router.post('/federation/roles/establish', { capability }, { preserveScroll: true });
const requestChannel = (capability) =>
    router.post('/federation/roles/request', { capability, scope_jurisdiction_id: props.roles.scope }, { preserveScroll: true });
const approveRole = (id) => router.post('/federation/roles/approve', { proposal_id: id }, { preserveScroll: true });
const revokeChannel = (capability) => {
    if (window.confirm(t('c_jurisdictions.federation.confirm_drop_channel', { capability }))) {
        router.post('/federation/roles/revoke', { capability }, { preserveScroll: true });
    }
};

// Transport switcher (★15) — the operator's composable JOIN channels (no consent gate).
const transportForm = useForm({ transport: 'tailnet', address: '', priority: 100 });
const registerTransport = () => transportForm.post('/federation/transports/register', { preserveScroll: true });
const disableTransport = (transport) => router.post('/federation/transports/disable', { transport }, { preserveScroll: true });

// Broker credentials — the operator drops the Cloudflare token for a domain into this box's local,
// encrypted store. Write-only: the token field is never pre-filled and the value never comes back.
const brokerCredForm = useForm({ domain: '', zone_id: '', cloudflare_token: '' });
const showBrokerToken = ref(false);
const setBrokerCred = () =>
    brokerCredForm.post('/federation/broker/credentials', { preserveScroll: true, onSuccess: () => brokerCredForm.reset() });
const forgetBrokerCred = (domain) => {
    if (window.confirm(t('c_jurisdictions.federation.confirm_forget_cred', { domain }))) {
        router.post('/federation/broker/credentials/forget', { domain }, { preserveScroll: true });
    }
};
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.federation.page_title', 'Host connections and access')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.federation.header_body', 'Connect this host to the network, manage invitations and access requests, and verify peer connections. For the current peer list and synchronization record, open Peers and sync.') }}
        </template>
        <template #actions>
            <a v-if="!host.authed && !signedIn" href="/login" class="btn btn--secondary btn--sm">{{ t('c_boxpages.opx_signin') }}</a>
            <a :href="HOST_PAGES.mesh.href" class="btn btn--secondary btn--sm">{{ t('c_host.nav.mesh', 'Peers and sync') }}</a>
            <a href="/federation" class="btn btn--ghost btn--sm">{{ t('c_jurisdictions.between_governments.title', 'Between governments') }}</a>
        </template>

        <p v-if="flash" class="civ-note" role="status">{{ flash }}</p>

        <!-- This instance's identity -->
        <FrameCard :title="t('c_jurisdictions.federation.this_instance', 'This instance')">
            <dl class="civ-facts">
                <dt>{{ t('c_jurisdictions.federation.dt_name', 'Name') }}</dt>
                <dd>{{ instance.name }}</dd>
                <dt>{{ t('c_jurisdictions.federation.dt_server_id', 'Server ID') }}</dt>
                <dd class="fed-mono">{{ shortId(instance.server_id) }}</dd>
                <dt>{{ t('c_jurisdictions.federation.dt_fingerprint', 'Key fingerprint') }}</dt>
                <dd class="fed-mono">{{ instance.public_key_fp || noneWord() }}</dd>
                <dt>{{ t('c_jurisdictions.federation.dt_mesh', 'Mesh') }}</dt>
                <dd>
                    <CivicChip v-if="instance.enabled" tone="ok" icon="check">{{ t('c_jurisdictions.federation.mesh_enabled', 'enabled') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="minus">{{ t('c_jurisdictions.federation.mesh_disabled', 'disabled') }}</CivicChip>
                </dd>
            </dl>
        </FrameCard>

        <!-- Mesh Roles ★14 — the Role Board: a box's role = the SET of channels it has established -->
        <FrameCard :title="t('c_jurisdictions.federation.role_board_title', 'Role board: capability channels')">
            <p class="civ-note">
                {{ t('c_jurisdictions.federation.role_board_body', 'A box\'s role is the set of channels it has established, each qualified, requested, approved, and joined independently. Self-asserted channels are the operator\'s own infra choice; governed channels route through the mesh\'s dual-meter consent (the operator board, or a seated government).') }}
            </p>
            <EmptyState v-if="!roles.channels?.length" icon="info" :title="t('c_civic_frame.rd_fed_no_channels')" />
            <ul v-else class="frame-list">
                <li v-for="c in roles.channels" :key="c.capability" class="frame-row fed-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ c.label }}</span>
                        <span class="frame-row-s">{{ c.what }}</span>
                        <span class="frame-row-s">{{ kindWord(c.kind) }}<template v-if="c.affects_peer_subtree"> {{ t('c_jurisdictions.federation.co_affected', '· co-affected peers consent') }}</template></span>
                        <ul v-if="c.gates?.length" class="fed-gates">
                            <li v-for="g in c.gates" :key="g.key">
                                <CivicChip :tone="gateChip(g.status).tone">{{ gateChip(g.status).word }}</CivicChip>
                                <span>{{ g.label }}<span class="civ-note">: {{ g.detail }}</span></span>
                            </li>
                        </ul>
                        <span v-if="host.authed && c.kind === 'governed' && c.state === 'needs-config'" class="civ-note">{{ t('c_jurisdictions.federation.needs_config', 'drop the required token/key to qualify') }}</span>
                        <span v-if="c.state === 'requested'" class="civ-note">{{ t('c_jurisdictions.federation.awaiting_consent', 'awaiting consent (see Pending requests)') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="channelChip(c.state).tone">{{ channelChip(c.state).word }}</CivicChip>
                        <template v-if="host.authed">
                            <button v-if="c.kind === 'self-asserted' && c.state !== 'established'" type="button" class="btn btn--secondary btn--sm" @click="establishChannel(c.capability)">{{ t('c_jurisdictions.federation.btn_establish', 'Establish') }}</button>
                            <button v-if="c.kind === 'governed' && c.state === 'qualifiable'" type="button" class="btn btn--secondary btn--sm" @click="requestChannel(c.capability)">{{ t('c_jurisdictions.federation.btn_request', 'Request') }}</button>
                            <button v-if="c.state === 'established'" type="button" class="btn btn--ghost btn--sm" @click="revokeChannel(c.capability)">{{ t('c_jurisdictions.federation.btn_drop', 'Drop') }}</button>
                        </template>
                    </span>
                </li>
            </ul>
            <p v-if="!host.authed" class="civ-note frame-card-foot">{{ t('c_civic_frame.rd_fed_operator_only') }}</p>
        </FrameCard>

        <!-- Mesh Roles ★14 — Pending role requests + their live dual-meter consent state (operator-only) -->
        <FrameCard v-if="host.authed && roles.pending.length" :title="t('c_jurisdictions.federation.pending_title', 'Pending role requests')">
            <p class="civ-note">
                {{ t('c_jurisdictions.federation.pending_body_1', 'Each request\'s live consent state. ') }}<strong>{{ t('c_jurisdictions.federation.pending_approve', 'Approve') }}</strong>{{ t('c_jurisdictions.federation.pending_body_2', ' runs the bootstrap operator-board attestation (Meter A) then ratifies; a seated government approves through its supermajority vote (Meter B). Meter C is the co-affected peers\' unanimity for a channel that acts under a peer\'s subtree.') }}
            </p>
            <ul class="frame-list">
                <li v-for="r in roles.pending" :key="r.id" class="frame-row fed-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ capLabel(r.capability) }}</span>
                        <span class="frame-row-s">{{ t('c_jurisdictions.federation.pending_scope', { scope: r.scope, by: r.requested_by, leg: r.consent_leg }) }}</span>
                        <span class="civ-actions fed-meters">
                            <CivicChip :tone="r.meter_a ? 'ok' : 'muted'">{{ t('c_jurisdictions.federation.meter_a', 'Meter A') }}</CivicChip>
                            <CivicChip :tone="r.meter_b ? 'ok' : 'muted'">{{ t('c_jurisdictions.federation.meter_b', 'Meter B') }}</CivicChip>
                            <CivicChip :tone="r.meter_c ? 'ok' : 'muted'">{{ t('c_jurisdictions.federation.meter_c', 'Meter C') }}</CivicChip>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <button type="button" class="btn btn--primary btn--sm" @click="approveRole(r.id)">{{ t('c_jurisdictions.federation.approve_ratify', 'Approve + ratify') }}</button>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Mesh Roles — Broker credentials (operator-only): drop the Cloudflare token for a domain locally -->
        <FrameCard v-if="host.authed" :title="t('c_jurisdictions.federation.broker_title', 'Broker credentials')">
            <p class="civ-note">
                {{ t('c_jurisdictions.federation.broker_body_1', 'To run the DNS/TLS broker role, drop a Cloudflare DNS-edit token for each domain you\'ll broker. The token is stored ') }}<strong>{{ t('c_jurisdictions.federation.broker_body_strong', 'encrypted on this box only') }}</strong>{{ t('c_jurisdictions.federation.broker_body_2', '. It never federates, never appears in any response, and can\'t be read back here. After this (plus ') }}<code class="fed-mono" data-no-i18n>lego</code>{{ t('c_jurisdictions.federation.broker_body_3', ' on PATH), this box qualifies for ') }}<span class="fed-mono" data-no-i18n>broker.dns</span> /
                <span class="fed-mono" data-no-i18n>broker.tls</span>.
            </p>
            <ul v-if="roles.broker_credentials && roles.broker_credentials.length" class="frame-list">
                <li v-for="b in roles.broker_credentials" :key="b.domain" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t fed-mono">{{ b.domain }}</span>
                        <span class="frame-row-s">{{ t('c_jurisdictions.federation.broker_zone', { id: b.zone_id }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip tone="ok" icon="check">{{ t('c_jurisdictions.federation.broker_configured', 'configured') }}</CivicChip>
                        <button type="button" class="btn btn--ghost btn--sm" @click="forgetBrokerCred(b.domain)">{{ t('c_jurisdictions.federation.broker_remove', 'Remove') }}</button>
                    </span>
                </li>
            </ul>
            <form class="civ-form fed-form frame-card-foot" @submit.prevent="setBrokerCred">
                <input v-model="brokerCredForm.domain" class="field-input" type="text" :aria-label="t('c_jurisdictions.federation.broker_domain_aria', 'Broker domain')" :placeholder="t('c_jurisdictions.federation.broker_domain_ph', 'domain (e.g. worldofstatecraft.org)')" />
                <input v-model="brokerCredForm.zone_id" class="field-input" type="text" :aria-label="t('c_jurisdictions.federation.broker_zone_aria', 'Cloudflare zone id')" :placeholder="t('c_jurisdictions.federation.broker_zone_ph', 'Cloudflare zone id')" />
                <!-- Lane R5b: a key field is a text field hidden by a font mark until Show, never type=password. -->
                <span class="wz-secret">
                    <input id="fed-broker-token" v-model="brokerCredForm.cloudflare_token" class="field-input" :class="{ 'is-hidden': !showBrokerToken }" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" :aria-label="t('c_jurisdictions.federation.broker_token_aria', 'Cloudflare DNS-edit token')"
                           :placeholder="t('c_jurisdictions.federation.broker_token_ph', 'Cloudflare DNS-edit token (stored encrypted; never shown again)')" />
                    <button type="button" class="btn btn--ghost btn--sm" :aria-pressed="showBrokerToken" aria-controls="fed-broker-token" @click="showBrokerToken = !showBrokerToken">{{ showBrokerToken ? t('c_boxspace.hide') : t('c_boxspace.show') }}</button>
                </span>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary btn--sm" :disabled="brokerCredForm.processing">{{ t('c_jurisdictions.federation.broker_store', 'Store credential') }}</button>
                    <span v-if="brokerCredForm.errors.domain || brokerCredForm.errors.cloudflare_token" class="field-error">{{ brokerCredForm.errors.domain || brokerCredForm.errors.cloudflare_token }}</span>
                </div>
            </form>
        </FrameCard>

        <!-- G8b — Two-way mesh: setup + verification gates (the operator's "run the gates") -->
        <FrameCard :title="t('c_jurisdictions.federation.mesh_title', 'Two-way mesh: setup & gates')">
            <p class="civ-note">
                {{ t('c_jurisdictions.federation.mesh_checklist_body', 'The operator\'s readiness checklist: green is ready, amber a step not yet done, red a hard blocker. Pair with a peer probe (below) to prove the two-way datapath before the rig\'s certification gates.') }}
            </p>
            <div class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--ghost btn--sm" @click="recheckGates">{{ t('c_jurisdictions.federation.mesh_recheck', 'Re-check') }}</button>
            </div>
            <EmptyState v-if="!mesh.gates?.length" icon="info" :title="t('c_civic_frame.rd_fed_no_gates')" />
            <ul v-else class="frame-list">
                <li v-for="g in mesh.gates" :key="g.key" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ g.label }}</span>
                        <span class="frame-row-s">{{ g.detail }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="gateChip(g.status).tone">{{ gateChip(g.status).word }}</CivicChip></span>
                </li>
            </ul>
            <p class="civ-note frame-card-foot">
                <strong>{{ t('c_jurisdictions.federation.advertised', 'Advertised:') }}</strong>
                <span v-if="mesh.transports.length" class="fed-mono"> {{ listText(mesh.transports.map((tp) => tp.transport)) }}</span>
                <span v-else> {{ t('c_jurisdictions.federation.advertised_none', 'none, run transport:register') }}</span>
            </p>

            <!-- operator actions -->
            <div v-if="host.authed" class="civ-form frame-card-foot">
                <div class="civ-split">
                    <form class="civ-form" @submit.prevent="discover">
                        <label class="field">
                            <span class="field-label">{{ t('c_jurisdictions.federation.lbl_discover', 'Discover a peer (URL)') }}</span>
                            <input v-model="discoverForm.url" class="field-input" type="text" :aria-label="t('c_jurisdictions.federation.aria_discover', 'Peer URL to discover')" :placeholder="t('c_jurisdictions.federation.discover_url_ph', 'http://[200:…]:8080')" />
                        </label>
                        <div class="civ-actions"><button type="submit" class="btn btn--secondary btn--sm" :disabled="discoverForm.processing">{{ t('c_jurisdictions.federation.btn_discover', 'Discover') }}</button></div>
                    </form>
                    <form class="civ-form" @submit.prevent="handshake">
                        <label class="field">
                            <span class="field-label">{{ t('c_jurisdictions.federation.lbl_handshake', 'Handshake (server_id or URL)') }}</span>
                            <input v-model="handshakeForm.peer" class="field-input" type="text" :aria-label="t('c_jurisdictions.federation.aria_handshake', 'Peer server id or URL to handshake')" :placeholder="t('c_jurisdictions.federation.peer_id_or_url_ph', 'server_id or url')" />
                        </label>
                        <div class="civ-actions"><button type="submit" class="btn btn--secondary btn--sm" :disabled="handshakeForm.processing">{{ t('c_jurisdictions.federation.btn_handshake', 'Handshake') }}</button></div>
                    </form>
                </div>

                <form class="civ-form" @submit.prevent="probe">
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_probe', 'Probe a peer over every transport (mesh:doctor)') }}</span>
                        <input v-model="probeForm.target" class="field-input" type="text" :aria-label="t('c_jurisdictions.federation.aria_probe', 'Peer server id or URL to probe')" :placeholder="t('c_jurisdictions.federation.peer_id_or_url_ph', 'server_id or url')" />
                    </label>
                    <div class="civ-actions"><button type="submit" class="btn btn--secondary btn--sm" :disabled="probeForm.processing">{{ t('c_jurisdictions.federation.btn_probe', 'Probe') }}</button></div>
                </form>

                <div v-if="meshProbe" class="fed-probe">
                    <p><strong>{{ t('c_jurisdictions.federation.probe_reached', { reached: meshProbe.reached, total: meshProbe.total, target: meshProbe.target, count: meshProbe.total }) }}</strong></p>
                    <ul class="frame-list">
                        <li v-for="(r, i) in meshProbe.rungs" :key="i" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t fed-mono">[{{ r.transport }}] {{ r.url }}</span>
                                <span class="frame-row-s">
                                    <template v-if="r.error">{{ r.error }}</template>
                                    <template v-else-if="r.reachable">{{ t('c_jurisdictions.federation.probe_latency', '{n}ms', { named: { n: r.latency_ms ?? '?' } }) }} · {{ r.version === '' ? t('c_jurisdictions.federation.probe_no_version', 'no version') : (r.version_match ? t('c_jurisdictions.federation.probe_version_match', 'version match') : t('c_jurisdictions.federation.probe_version_mismatch', 'version MISMATCH')) }}</template>
                                    <template v-else>{{ t('c_jurisdictions.federation.probe_http', 'HTTP {status}', { named: { status: r.http_status ?? '?' } }) }}</template>
                                </span>
                            </span>
                            <span class="frame-row-end">
                                <CivicChip v-if="r.reachable" tone="ok" icon="check">{{ t('c_jurisdictions.federation.probe_ok', 'OK') }}</CivicChip>
                                <CivicChip v-else tone="bad" icon="x">{{ t('c_civic_frame.rd_fed_unreachable') }}</CivicChip>
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- Transport switcher (Mesh Roles ★15) — register / drop a JOIN channel (operator infra choice, no consent gate) -->
                <div class="civ-form">
                    <h3 class="fed-sub">{{ t('c_jurisdictions.federation.lbl_transports', 'Transports (switch method)') }}</h3>
                    <div v-if="mesh.transports.length" class="civ-actions">
                        <span v-for="tp in mesh.transports" :key="tp.transport" class="civ-actions fed-transport">
                            <span class="fed-mono">{{ tp.transport }}</span>
                            <button type="button" class="btn btn--ghost btn--sm" :aria-label="t('c_jurisdictions.federation.transport_stop', 'Stop advertising') + ' ' + tp.transport" @click="disableTransport(tp.transport)">{{ t('c_jurisdictions.federation.transport_stop', 'Stop advertising') }}</button>
                        </span>
                    </div>
                    <form class="civ-actions fed-transport-form" @submit.prevent="registerTransport">
                        <select v-model="transportForm.transport" class="field-input fed-auto" :aria-label="t('c_jurisdictions.federation.aria_transport_type', 'Transport type')">
                            <option value="https" data-no-i18n>https</option>
                            <option value="tailnet" data-no-i18n>tailnet</option>
                            <option value="onion" data-no-i18n>onion</option>
                            <option value="yggdrasil" data-no-i18n>yggdrasil</option>
                            <option value="sneakernet" data-no-i18n>sneakernet</option>
                        </select>
                        <input v-model="transportForm.address" class="field-input fed-grow" type="text" :aria-label="t('c_jurisdictions.federation.aria_transport_addr', 'Transport address')" :placeholder="t('c_jurisdictions.federation.transport_addr_ph', 'address / url')" />
                        <button type="submit" class="btn btn--secondary btn--sm" :disabled="transportForm.processing">{{ t('c_jurisdictions.federation.btn_advertise', 'Advertise') }}</button>
                    </form>
                </div>
            </div>
            <p v-else class="civ-note frame-card-foot">
                <template v-if="signedIn">{{ t('c_boxpages.opx_member') }}</template>
                <template v-else>{{ t('c_boxpages.opx_guest') }} <a href="/login" class="prose-link">{{ t('c_boxpages.opx_signin') }}</a></template>
                {{ t('c_boxpages.opx_terminal') }} <code class="fed-mono" data-no-i18n>php artisan mesh:gates</code>{{ t('c_jurisdictions.federation.mesh_terminal_2', ', ') }}<code class="fed-mono" data-no-i18n>mesh:doctor &lt;peer&gt;</code>.
            </p>
        </FrameCard>

        <!-- G3b — Cluster membership: join as a read-only mirror, or leave -->
        <FrameCard :title="t('c_jurisdictions.federation.cluster_title', 'Cluster membership')">
            <!-- G3b — live seed/drain progress (polls the sync-progress endpoint; hides itself when idle) -->
            <SyncProgress ref="syncPanel" />

            <!-- Already a read-only mirror -->
            <div v-if="mirror.is_mirror" class="civ-form">
                <p>
                    <CivicChip tone="info" icon="globe">{{ t('c_jurisdictions.federation.mirror_ro', 'read-only mirror') }}</CivicChip>
                    <CivicChip v-if="mirror.membership_state" tone="muted">{{ membershipWord(mirror.membership_state) }}</CivicChip>
                </p>
                <p>
                    {{ t('c_jurisdictions.federation.mirror_1', 'This instance is a ') }}<strong>{{ t('c_jurisdictions.federation.mirror_ro', 'read-only mirror') }}</strong>{{ tail(t('c_jurisdictions.federation.mirror_2', ' of host ')) }}
                    <span class="fed-mono">{{ shortId(mirror.host_server_id) }}</span>{{ t('c_jurisdictions.federation.mirror_3', '. It is authoritative for nothing and accepts no constitutional filings.') }}
                </p>
                <p v-if="mirror.adopted_at" class="civ-note">{{ t('c_jurisdictions.federation.mirror_adopted', { when: localeFmt.dateTime(new Date(mirror.adopted_at)) }) }}</p>
                <div class="civ-actions">
                    <button type="button" class="btn btn--secondary" @click="leave">{{ t('c_jurisdictions.federation.btn_leave', 'Leave the cluster') }}</button>
                </div>

                <!-- G3c — operator-grade: petition the host for read-write authority.
                     Composes + sends the request only; the grant is the governed flow. -->
                <section v-if="host.authed" class="civ-form fed-box">
                    <h3 class="fed-sub">{{ t('c_jurisdictions.federation.rw_title', 'Request read-write authority') }}</h3>
                    <p class="civ-note">
                        {{ t('c_jurisdictions.federation.rw_body_1', 'Read-write is ') }}<strong>{{ t('c_jurisdictions.federation.rw_notgranted', 'not granted by joining') }}</strong>{{ t('c_jurisdictions.federation.rw_body_2', '. This sends a petition to the host; its government must approve it by a supermajority of your jurisdiction\'s residents and a supermajority of constituent jurisdictions (Art. V §7). Only then does authority flip and the sealed operational bundle transfer. This instance stays authoritative for nothing until then.') }}
                    </p>
                    <form class="civ-form fed-form" @submit.prevent="requestRw">
                        <label class="field">
                            <span class="field-label">{{ t('c_jurisdictions.federation.lbl_subtree', 'Jurisdiction subtree') }}</span>
                            <select v-model="rwForm.root_jurisdiction_id" class="field-input">
                                <option v-for="j in roots" :key="j.id" :value="j.id">{{ j.name }}</option>
                            </select>
                        </label>
                        <label class="field">
                            <span class="field-label">{{ t('c_jurisdictions.federation.lbl_note', 'Note') }} {{ t('c_jurisdictions.federation.optional', '(optional)') }}</span>
                            <input v-model="rwForm.note" class="field-input" type="text" maxlength="1000" :placeholder="t('c_jurisdictions.federation.rw_note_ph', 'why we run a vetted node here')" />
                        </label>
                        <div class="civ-actions">
                            <button type="submit" class="btn btn--primary btn--sm" :disabled="rwForm.processing || !rwForm.root_jurisdiction_id">
                                {{ rwForm.processing ? t('c_jurisdictions.federation.rw_sending', 'Sending…') : t('c_jurisdictions.federation.rw_submit', 'Request read-write authority') }}
                            </button>
                        </div>
                    </form>
                    <p v-if="rwForm.errors.rw_request" class="field-error">{{ rwForm.errors.rw_request }}</p>
                    <p v-if="rwForm.errors.root_jurisdiction_id" class="field-error">{{ rwForm.errors.root_jurisdiction_id }}</p>
                </section>
            </div>

            <!-- Not a mirror — the stepped join wizard (G3c) -->
            <div v-else class="civ-form">
                <CivicSteps :steps="joinSteps" :current="String(joinStep)" :label="t('c_civic_frame.rd_fed_join_steps')" />

                <!-- Step 1 — host & credential -->
                <div v-if="joinStep === 1" class="civ-form fed-form">
                    <p>
                        {{ t('c_jurisdictions.federation.step1_body_1', 'Adopt this instance into an existing cluster as a ') }}<strong>{{ t('c_jurisdictions.federation.mirror_ro', 'read-only mirror') }}</strong>{{ tail(t('c_jurisdictions.federation.step1_body_2', ' of its public records, authoritative for nothing. With a join key it is admitted at once; without one, a request is queued for the host operator to vouch.')) }}
                    </p>
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_host_url', 'Host URL') }}</span>
                        <input v-model="joinForm.host_url" class="field-input" type="url" required :placeholder="t('c_jurisdictions.federation.join_host_ph', 'https://host.example')" />
                        <span v-if="joinForm.errors.host_url" class="field-error">{{ joinForm.errors.host_url }}</span>
                    </label>
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_join_key', 'Join key') }} {{ t('c_jurisdictions.federation.join_key_opt', '(optional: leave blank to request a vouch)') }}</span>
                        <input v-model="joinForm.join_key" class="field-input fed-mono" type="text" :placeholder="t('c_jurisdictions.federation.join_key_ph', 'handle.secret')" />
                    </label>
                </div>

                <!-- Step 2 — what to pull -->
                <div v-else-if="joinStep === 2" class="civ-form fed-form">
                    <label class="civ-actions">
                        <input type="checkbox" checked disabled />
                        <span>{{ t('c_jurisdictions.federation.step2_pub_1', 'The host\'s ') }}<strong>{{ t('c_jurisdictions.federation.step2_pub_records', 'public records') }}</strong>{{ t('c_jurisdictions.federation.step2_pub_2', ', always pulled (this is what mirroring means).') }}</span>
                    </label>
                    <fieldset class="civ-form fed-fieldset">
                        <legend class="field-label">{{ t('c_jurisdictions.federation.lbl_scope', 'Scope') }}</legend>
                        <label class="civ-actions"><input v-model="joinScopeMode" type="radio" value="whole" /> {{ t('c_jurisdictions.federation.scope_whole', 'Whole corpus') }}</label>
                        <label class="civ-actions"><input v-model="joinScopeMode" type="radio" value="subtree" /> {{ t('c_jurisdictions.federation.scope_subtree', 'A specific jurisdiction subtree') }}</label>
                        <input v-if="joinScopeMode === 'subtree'" v-model="joinForm.requested_scope_jurisdiction_id" class="field-input fed-mono"
                               type="text" :aria-label="t('c_jurisdictions.federation.aria_subtree_uuid', 'Jurisdiction subtree UUID')" :placeholder="t('c_jurisdictions.federation.subtree_uuid_ph', 'jurisdiction UUID')" />
                    </fieldset>
                    <fieldset class="civ-form fed-fieldset">
                        <legend class="field-label">{{ t('c_jurisdictions.federation.lbl_geodata', 'Geodata') }}</legend>
                        <label class="civ-actions"><input v-model="joinForm.geodata_posture" type="radio" value="already_have" /> {{ t('c_jurisdictions.federation.geo_have', 'I already have the map archive') }}</label>
                        <label class="civ-actions"><input v-model="joinForm.geodata_posture" type="radio" value="pull_from_origin" /> {{ t('c_jurisdictions.federation.geo_pull', 'Pull geodata from the origin') }} <span class="civ-note">{{ t('c_civic_frame.rd_fed_geo_licence') }}</span></label>
                        <label class="civ-actions"><input v-model="joinForm.geodata_posture" type="radio" value="skip" /> {{ t('c_jurisdictions.federation.geo_skip', 'Skip: text-only mirror') }}</label>
                    </fieldset>
                </div>

                <!-- Step 3 — relationship & instance options -->
                <div v-else-if="joinStep === 3" class="civ-form fed-form">
                    <fieldset class="civ-form fed-fieldset">
                        <legend class="field-label">{{ t('c_jurisdictions.federation.lbl_relationship', 'Relationship') }}</legend>
                        <label class="civ-actions"><input v-model="joinForm.requested_relation" type="radio" value="mirror" /> {{ t('c_jurisdictions.federation.rel_mirror', 'Read-only mirror') }}</label>
                        <label class="civ-actions">
                            <input v-model="joinForm.requested_relation" type="radio" value="co_member" />
                            <span>{{ t('c_jurisdictions.federation.rel_co_1', 'Read-only mirror, ') }}<em>{{ t('c_jurisdictions.federation.rel_co_and', 'and') }}</em>{{ t('c_jurisdictions.federation.rel_co_2', ' I intend to request read-write') }}</span>
                        </label>
                    </fieldset>
                    <p v-if="joinForm.requested_relation === 'co_member'" class="civ-note">
                        {{ t('c_jurisdictions.federation.comember_1', 'Read-write is ') }}<strong>{{ t('c_jurisdictions.federation.rw_notgranted', 'not granted by joining') }}</strong>{{ t('c_jurisdictions.federation.comember_2', '. After you are a mirror, you submit a read-write request; the host\'s government must approve it by a supermajority of your jurisdiction\'s residents and a supermajority of constituent jurisdictions (Art. V §7). Only then does authority flip and the sealed operational bundle transfer.') }}
                    </p>
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_note_host', 'Note to the host operator') }} {{ t('c_jurisdictions.federation.optional', '(optional)') }}</span>
                        <input v-model="joinForm.note" class="field-input" type="text" maxlength="1000" :placeholder="t('c_jurisdictions.federation.note_mirror_ph', 'why we want to mirror')" />
                    </label>
                </div>

                <!-- Step 4 — review & submit -->
                <div v-else class="civ-form fed-form">
                    <p>{{ t('c_jurisdictions.federation.review_1', 'You will become a ') }}<strong>{{ t('c_jurisdictions.federation.mirror_ro', 'read-only mirror') }}</strong>{{ tail(t('c_jurisdictions.federation.review_2', ' of ')) }}<span class="fed-mono">{{ joinForm.host_url || noneWord() }}</span>{{ t('c_jurisdictions.federation.review_3', ', pulling its public records') }}<span v-if="joinScopeMode === 'subtree'">{{ t('c_jurisdictions.federation.review_scoped', ' (scoped to ') }}<span class="fed-mono">{{ joinForm.requested_scope_jurisdiction_id || noneWord() }}</span>)</span>.</p>
                    <p>{{ t('c_jurisdictions.federation.review_geodata', 'Geodata:') }} <strong>{{ { already_have: t('c_jurisdictions.federation.geo_lbl_have', 'already have the archive'), pull_from_origin: t('c_jurisdictions.federation.geo_lbl_pull', 'pull from the origin'), skip: t('c_jurisdictions.federation.geo_lbl_skip', 'skip (text-only)') }[joinForm.geodata_posture] }}</strong>.</p>
                    <p>{{ t('c_jurisdictions.federation.review_admission', 'Admission:') }} <strong>{{ joinForm.join_key ? t('c_jurisdictions.federation.admission_onestep', 'one-step (join key supplied)') : t('c_jurisdictions.federation.admission_vouch', 'request a vouch') }}</strong>.</p>
                    <p>{{ t('c_jurisdictions.federation.review_you', 'You ') }}<strong>{{ joinForm.requested_relation === 'co_member' ? t('c_jurisdictions.federation.will', 'will') : t('c_jurisdictions.federation.will_not', 'will not') }}</strong>{{ tail(t('c_jurisdictions.federation.review_pursue', ' pursue read-write afterward.')) }}</p>
                    <span v-if="joinForm.errors.host_url" class="field-error">{{ joinForm.errors.host_url }}</span>
                    <span v-if="joinForm.errors.requested_scope_jurisdiction_id" class="field-error">{{ joinForm.errors.requested_scope_jurisdiction_id }}</span>
                </div>

                <!-- Wizard nav -->
                <div class="civ-actions">
                    <button v-if="joinStep > 1" type="button" class="btn btn--ghost" @click="joinStep--">{{ t('c_jurisdictions.federation.btn_back', 'Back') }}</button>
                    <button v-if="joinStep < 4" type="button" class="btn btn--secondary" :disabled="joinStep === 1 && !joinForm.host_url" @click="joinStep++">{{ t('c_jurisdictions.federation.btn_next', 'Next') }}</button>
                    <button v-else type="button" class="btn btn--primary" :disabled="joinForm.processing" @click="join">
                        {{ joinForm.processing ? t('c_jurisdictions.federation.joining', 'Joining…') : t('c_jurisdictions.federation.btn_join', 'Join a cluster') }}
                    </button>
                </div>
            </div>
        </FrameCard>

        <!-- G3c — Host adoption console (operator-gated): mint/approve invite keys in the browser -->
        <FrameCard :title="t('c_jurisdictions.federation.console_title', 'Host adoption console')">
            <!-- Not signed in as an operator -->
            <p v-if="!host.authed" class="civ-note">
                {{ t('c_jurisdictions.federation.console_signin_1', 'Minting and approving invite keys is an operator action.') }}
                <template v-if="signedIn">{{ t('c_boxpages.opx_member') }}</template>
                <template v-else>{{ t('c_boxpages.opx_guest') }} <a href="/login" class="prose-link">{{ t('c_boxpages.opx_signin') }}</a></template>
            </p>

            <div v-else class="civ-form">
                <!-- The minted key, shown ONCE (one-shot flash) -->
                <div v-if="mintedKey" class="fed-box" role="status">
                    <p><strong>{{ t('c_jurisdictions.federation.minted_copy', 'Copy this invite key now. It is shown only once:') }}</strong></p>
                    <code class="fed-mono fed-key">{{ mintedKey }}</code>
                </div>

                <!-- Mint -->
                <form class="civ-actions fed-mint" @submit.prevent="mint">
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_max_uses', 'Max uses') }}</span>
                        <input v-model.number="mintForm.max_uses" class="field-input fed-num" type="number" min="1" max="100" />
                    </label>
                    <label class="field">
                        <span class="field-label">{{ t('c_jurisdictions.federation.lbl_expires', 'Expires in (days)') }}</span>
                        <input v-model.number="mintForm.expires_in_days" class="field-input fed-num" type="number" min="1" max="365" :placeholder="t('c_jurisdictions.federation.expires_never', 'never')" />
                    </label>
                    <button type="submit" class="btn btn--primary btn--sm" :disabled="mintForm.processing">
                        {{ mintForm.processing ? t('c_jurisdictions.federation.minting', 'Minting…') : t('c_jurisdictions.federation.btn_mint', 'Mint invite key') }}
                    </button>
                </form>

                <!-- Invite keys -->
                <h3 class="fed-sub">{{ t('c_jurisdictions.federation.invite_keys_title', 'Invite keys') }}</h3>
                <p v-if="!host.keys || host.keys.length === 0" class="civ-note">{{ t('c_jurisdictions.federation.no_keys', 'No keys minted yet.') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="k in host.keys" :key="k.handle" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t fed-mono">{{ k.handle }}</span>
                            <span class="frame-row-s">{{ t('c_jurisdictions.federation.th_uses', 'Uses') }}: {{ k.uses }}/{{ k.max_uses }} · {{ t('c_jurisdictions.federation.th_expires', 'Expires') }}: {{ k.expires_at ? localeFmt.dateTime(new Date(k.expires_at)) : noneWord() }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="k.revoked_at" tone="bad" icon="x">{{ t('c_jurisdictions.federation.key_revoked', 'revoked') }}</CivicChip>
                            <CivicChip v-else-if="k.live" tone="ok" icon="check">{{ t('c_jurisdictions.federation.key_live', 'live') }}</CivicChip>
                            <CivicChip v-else tone="muted" icon="minus">{{ t('c_jurisdictions.federation.key_dead', 'dead') }}</CivicChip>
                            <button v-if="k.live" type="button" class="btn btn--ghost btn--sm" @click="revokeKey(k.handle)">{{ t('c_jurisdictions.federation.btn_revoke', 'Revoke') }}</button>
                        </span>
                    </li>
                </ul>

                <!-- Pending adoption requests -->
                <h3 class="fed-sub">{{ t('c_jurisdictions.federation.adopt_pending_title', 'Pending adoption requests') }}</h3>
                <p v-if="!host.requests || host.requests.length === 0" class="civ-note">{{ t('c_jurisdictions.federation.no_pending', 'No pending requests.') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="r in host.requests" :key="r.id" class="frame-row fed-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.applicant_name || t('c_jurisdictions.federation.unnamed', 'Unnamed applicant') }}</span>
                            <span class="frame-row-s fed-mono">{{ r.applicant_server_id }}…</span>
                            <span v-if="r.requested_scope" class="frame-row-s">{{ t('c_jurisdictions.federation.scope_label', 'scope:') }} <span class="fed-mono">{{ r.requested_scope }}…</span></span>
                            <span v-if="r.note" class="frame-row-s">{{ r.note }}</span>
                            <span v-if="r.requested_relation === 'co_member'" class="civ-note">{{ t('c_jurisdictions.federation.approve_note', 'Approving admits a read-only mirror only. Read-write is the jurisdiction\'s government\'s call (Art. V §7).') }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="r.requested_relation === 'co_member'" tone="warn">{{ t('c_jurisdictions.federation.intends_rw', 'intends read-write') }}</CivicChip>
                            <CivicChip v-else tone="muted">{{ t('c_jurisdictions.federation.tag_mirror', 'mirror') }}</CivicChip>
                            <button type="button" class="btn btn--primary btn--sm" @click="approveReq(r.id)">{{ t('c_jurisdictions.federation.btn_approve', 'Approve') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" @click="rejectReq(r.id)">{{ t('c_jurisdictions.federation.btn_reject', 'Reject') }}</button>
                        </span>
                    </li>
                </ul>

                <!-- Read-write petitions (G3c intake; the GRANT is the governed flow) -->
                <h3 class="fed-sub">{{ t('c_jurisdictions.federation.rw_petitions_title', 'Read-write petitions') }}</h3>
                <p v-if="!host.rw_requests || host.rw_requests.length === 0" class="civ-note">{{ t('c_jurisdictions.federation.no_rw_petitions', 'No read-write petitions.') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="r in host.rw_requests" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><span class="fed-mono">{{ r.applicant_server_id }}…</span>{{ t('c_jurisdictions.federation.wants_rw_over', ' wants read-write over ') }}<span class="fed-mono">{{ r.root_jurisdiction_id }}…</span></span>
                            <span v-if="r.note" class="frame-row-s">{{ r.note }}</span>
                        </span>
                        <span class="frame-row-end">
                            <button type="button" class="btn btn--ghost btn--sm" @click="denyRw(r.id)">{{ t('c_jurisdictions.federation.btn_deny', 'Deny') }}</button>
                        </span>
                    </li>
                </ul>

                <p class="civ-note">
                    {{ t('c_jurisdictions.federation.console_foot_1', 'Approving an adoption admits a ') }}<strong>{{ t('c_jurisdictions.federation.mirror_ro', 'read-only mirror') }}</strong>{{ t('c_jurisdictions.federation.console_foot_2', ' (authoritative for nothing). Read-write is a separate ') }}<strong>{{ t('c_jurisdictions.federation.console_foot_governed', 'governed') }}</strong>{{ tail(t('c_jurisdictions.federation.console_foot_3', ' grant, decided by the jurisdiction\'s standing government (Art. V §7) or, where there is none, the de-facto operator board, not a console click.')) }}
                </p>
            </div>
        </FrameCard>

        <!-- Peers -->
        <FrameCard :title="t('c_jurisdictions.federation.peers_title', 'Peers') + ' (' + peers.length + ')'">
            <EmptyState v-if="peers.length === 0" icon="globe" :title="t('c_civic_frame.rd_fed_no_peers')">
                <p class="civ-note">{{ t('c_jurisdictions.federation.no_peers', 'No peers yet. Discover one with ') }}<code class="fed-mono" data-no-i18n>federation:peer:discover &lt;url&gt;</code>.</p>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="p in peers" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name || noneWord() }}</span>
                        <span class="frame-row-s fed-mono">{{ shortId(p.server_id) }} · {{ p.url }}</span>
                        <span class="frame-row-s">{{ t('c_jurisdictions.federation.peer_heartbeat', 'Last heartbeat') }}: {{ p.last_heartbeat_at ? localeFmt.dateTime(new Date(p.last_heartbeat_at)) : noneWord() }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="peerChip(p.status).tone">{{ peerChip(p.status).word }}</CivicChip></span>
                </li>
            </ul>
        </FrameCard>

        <!-- Sync ledger -->
        <FrameCard :title="t('c_jurisdictions.federation.sync_title', 'Sync ledger') + ' ' + t('c_jurisdictions.federation.sync_appendonly', '(append-only)')">
            <EmptyState v-if="sync.length === 0" icon="info" :title="t('c_jurisdictions.federation.no_sync', 'No sync exchanges recorded yet.')" />
            <ul v-else class="frame-list">
                <li v-for="s in sync" :key="s.seq" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">#{{ s.seq }} · {{ directionWord(s.direction) }}</span>
                        <span class="frame-row-s">{{ t('c_jurisdictions.federation.sync_seqs', 'Seqs') }}: <span class="fed-mono">{{ s.from_seq ?? noneWord() }} → {{ s.to_seq ?? noneWord() }}</span> · {{ s.created_at ? localeFmt.dateTime(new Date(s.created_at)) : noneWord() }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="resultChip(s.result).tone">{{ resultChip(s.result).word }}</CivicChip></span>
                </li>
            </ul>
        </FrameCard>

        <!-- Authority claims + checkpoints -->
        <div class="civ-split">
            <FrameCard :title="t('c_jurisdictions.federation.claims_title', 'Authority claims')">
                <EmptyState v-if="claims.length === 0" icon="info" :title="t('c_jurisdictions.federation.no_claims', 'No flipped partitions.')" />
                <ul v-else class="frame-list">
                    <li v-for="c in claims" :key="c.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t fed-mono">{{ shortId(c.jurisdiction_id) }}</span>
                            <span class="frame-row-s">→ {{ c.authority }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip :tone="resolutionChip(c.resolution).tone">{{ resolutionChip(c.resolution).word }}</CivicChip></span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard :title="t('c_jurisdictions.federation.checkpoints_title', 'Head checkpoints')">
                <EmptyState v-if="checkpoints.length === 0" icon="info" :title="t('c_jurisdictions.federation.no_checkpoints', 'No checkpoints published.')" />
                <ul v-else class="frame-list">
                    <li v-for="c in checkpoints" :key="c.seq" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_jurisdictions.federation.audit_seq', { seq: c.audit_seq }) }}</span>
                            <span class="frame-row-s fed-mono">{{ c.head_hash }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </div>
    </CivicPage>
</template>

<style scoped>
.fed-mono { font-family: var(--font-mono, monospace); overflow-wrap: anywhere; }
.fed-row { flex-wrap: wrap; align-items: flex-start; }
.fed-gates { list-style: none; margin: var(--space-2) 0 0; padding: 0; display: flex; flex-direction: column; gap: var(--space-1); }
.fed-gates > li { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.fed-meters { margin-block-start: var(--space-2); }
.fed-form { max-inline-size: 40rem; }
.fed-fieldset { border: 0; padding: 0; margin: 0; }
.fed-sub { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-base); }
.fed-box { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); background: var(--gov-surface-2, var(--gov-surface)); }
.fed-key { display: block; margin-block-start: var(--space-1); }
.fed-probe { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); }
.fed-transport { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding-inline-start: var(--space-2); }
.fed-transport-form { align-items: stretch; }
.fed-auto { inline-size: auto; }
.fed-grow { flex: 1 1 12rem; min-inline-size: 0; inline-size: auto; }
.fed-mint { align-items: flex-end; }
.fed-num { inline-size: 8rem; }
</style>
