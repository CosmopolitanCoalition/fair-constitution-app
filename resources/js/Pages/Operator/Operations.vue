<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
// Operator Operations console (Phase 1, read-only) — the infrastructure & identity
// inventory. Every hardcoded / env-baked / file-managed knob in one place, with its
// apply tier and live status. Secrets are surfaced as configured?/dev-default? only —
// their values never reach this page. Edit/apply controls are a later increment
// (Tier-A instant edits, then the Tier-B host-apply supervisor + credential pass).
import { computed, reactive, ref, onMounted, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import HostNav from '@/Components/Operator/HostNav.vue';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';

/* This page uses the default frame. PageScaffold sets the tab title and the one page heading. */

const { t } = useI18n();

/* The instance class act (operator ruling 2026-09-17): a founded box flips to
   scale_demo (arms demo mode) or back, recorded on the audit log. */
const classDraft = ref(null);
const classReason = ref('');
const classBusy = ref(false);
function submitInstanceClass() {
    const target = classDraft.value ?? props.instanceClass;
    if (classBusy.value || !target || target === props.instanceClass) return;
    router.post('/operator/operations/instance-class', { class: target, reason: classReason.value.trim() || null }, {
        preserveScroll: true,
        onStart: () => { classBusy.value = true; },
        onFinish: () => { classBusy.value = false; classDraft.value = null; classReason.value = ''; },
    });
}

const props = defineProps({
    instanceClass: { type: String, default: 'production' },
    authed: { type: Boolean, default: false },
    operator: { type: String, default: null },
    inventory: { type: Object, default: null },
});

const sections = computed(() => props.inventory?.sections ?? []);
const tiers = computed(() => props.inventory?.tiers ?? []);

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const tuningError = computed(() => page.props.errors?.operator_tuning ?? null);

// Phase 2 — instant-tier edits. Drafts hold the in-progress input value per knob.
const drafts = reactive({});
const draftVal = (it) => (drafts[it.key] !== undefined ? drafts[it.key] : (it.value ?? ''));
const saveTuning = (it) =>
    router.post('/operator/operations/tuning', { key: it.key, value: draftVal(it) }, { preserveScroll: true });
const resetTuning = (it) =>
    router.post('/operator/operations/tuning/reset', { key: it.key }, { preserveScroll: true, onSuccess: () => delete drafts[it.key] });
const toggleBool = (it) =>
    router.post('/operator/operations/tuning', { key: it.key, value: it.value !== 'yes' }, { preserveScroll: true });

// Phase 3 — restart-tier host-apply (LiveKit ICE networking). Stage a change → the
// host supervisor rewrites .env + recreates the container → poll the lifecycle.
const applyError = computed(() => page.props.errors?.operator_apply ?? null);
const APPLYABLE = [
    { key: 'LIVEKIT_NODE_IP', label: t('c_operator_pages.operations.applyable_node_ip', 'LiveKit ICE node IP'), from: 'livekit_node_ip' },
    { key: 'LIVEKIT_PUBLIC_URL', label: t('c_operator_pages.operations.applyable_public_url', 'LiveKit public (browser) URL'), from: 'livekit_public_url' },
];
const applyDrafts = reactive({});
const applyState = ref(null);
let applyTimer = null;
const liveValue = (fromKey) => {
    for (const s of sections.value) {
        const it = (s.items || []).find((i) => i.key === fromKey);
        if (it) return it.value ?? '';
    }
    return '';
};
const applyVal = (a) => (applyDrafts[a.key] !== undefined ? applyDrafts[a.key] : liveValue(a.from));
async function fetchApplyStatus() {
    try {
        const res = await fetch('/operator/operations/apply-status', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (res.ok) applyState.value = await res.json();
    } catch (e) {
        /* swallow — next tick retries */
    }
}
function submitApply() {
    const changes = {};
    for (const a of APPLYABLE) {
        const v = applyVal(a);
        if (v !== '' && v !== liveValue(a.from)) changes[a.key] = v;
    }
    if (Object.keys(changes).length === 0) return;
    router.post('/operator/operations/apply', { changes }, { preserveScroll: true, onSuccess: fetchApplyStatus });
}
const applyLabel = computed(
    () => ({
        pending: t('c_operator_pages.operations.apply_pending', 'Pending'),
        applying: t('c_operator_pages.operations.apply_applying', 'Applying…'),
        applied: t('c_operator_pages.operations.apply_applied', 'Applied ✓'),
        failed: t('c_operator_pages.operations.apply_failed', 'Failed'),
    }[applyState.value?.lifecycle] || ''),
);
onMounted(() => {
    if (props.authed) {
        fetchApplyStatus();
        applyTimer = setInterval(fetchApplyStatus, 3000);
    }
});
onBeforeUnmount(() => {
    if (applyTimer) clearInterval(applyTimer);
});

// The colour of each small label comes from the shared badge tones, so it follows the theme.
const tierTone = (tier) => ({ instant: 'success', restart: 'warning', locked: 'neutral' }[tier] || 'neutral');
const stateTone = (state) => ({ established: 'success', requested: 'warning', qualifiable: 'info', lapsed: 'danger', needs_config: 'neutral' }[state] || 'neutral');
const certTone = (cert) => (cert.expired ? 'danger' : cert.expiring ? 'warning' : 'neutral');
const applyTone = computed(() => ({ applied: 'info', failed: 'emergency' }[applyState.value?.lifecycle] || 'info'));
const fmtDate = (iso) => (iso ? localeFmt.date(new Date(iso)) : '—');
</script>

<template>
    <PageScaffold :title="t('c_operator_pages.operations.h1', 'Host resources and services')">
        <template #intro>
            {{ t('c_operator_pages.operations.subtitle', 'Review this host’s infrastructure and edit supported settings. Each setting shows whether it applies immediately, requires a service restart, or is managed elsewhere.') }}
        </template>
        <!-- This mark switches on the shared control sizes for this page (resources/css/cga/node-pages.css). -->
        <span class="ndp-page" hidden></span>
        <HostNav current="operations" />

        <Banner v-if="flash" tone="info">{{ flash }}</Banner>
        <Banner v-if="tuningError" tone="emergency">{{ tuningError }}</Banner>
        <Banner v-if="applyError" tone="emergency">{{ applyError }}</Banner>

        <!-- Not an operator: the sign-in card, and no data about the host. -->
        <section v-if="!authed" class="app-setting-card" aria-labelledby="ops-signin-h">
            <h2 id="ops-signin-h">{{ t('c_operator_pages.operations.signin_title', 'Operator sign-in required') }}</h2>
            <p>{{ t('c_operator_pages.operations.signin_body', 'The operations inventory is shown only to a signed-in operator.') }}</p>
            <Btn as="a" href="/operator/login" variant="primary">{{ t('c_operator_pages.operations.signin_link', 'Sign in as an operator →') }}</Btn>
        </section>

        <template v-else>
            <!-- The instance class act (operator ruling 2026-09-17) -->
            <section class="app-setting-card" aria-labelledby="instance-class-h">
                <h2 id="instance-class-h">{{ t('c_operator_pages.operations.instance_class_h', 'Instance class') }}</h2>
                <p>
                    {{ t('c_operator_pages.operations.instance_class_body', 'production runs a real world. scale_demo arms demo mode: guests go through the motions, their writes are session-scoped and purged, nothing enters the permanent record. Changing the class is an operator act recorded on the audit log.') }}
                </p>
                <p>
                    {{ t('c_operator_pages.operations.instance_class_current', 'Current class') }}: <code>{{ instanceClass }}</code>
                </p>
                <form @submit.prevent="submitInstanceClass">
                    <Field :label="t('c_operator_pages.operations.instance_class_target', 'New class')">
                        <template #control="{ id }">
                            <select :id="id" class="select" :value="classDraft ?? instanceClass" data-no-i18n @change="classDraft = $event.target.value">
                                <option value="production">production</option>
                                <option value="scale_demo">scale_demo</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_operator_pages.operations.instance_class_reason', 'Reason (recorded)')">
                        <template #control="{ id }"><input :id="id" v-model="classReason" class="field-input" type="text" maxlength="200" /></template>
                    </Field>
                    <Btn type="submit" variant="primary" :disabled="classBusy || (classDraft ?? instanceClass) === instanceClass">
                        {{ classBusy ? t('c_operator_pages.operations.instance_class_saving', 'Recording…') : t('c_operator_pages.operations.instance_class_submit', 'Change class') }}
                    </Btn>
                </form>
            </section>

            <!-- What each apply tier means -->
            <section class="app-setting-card" aria-labelledby="ops-tiers-h">
                <h2 id="ops-tiers-h">{{ t('c_operator_pages.operations.apply_tiers', 'Apply tiers') }}</h2>
                <ul>
                    <li v-for="tier in tiers" :key="tier.key">
                        <StatusBadge :tone="tierTone(tier.key)">{{ tier.label }}</StatusBadge>
                        <span class="muted">{{ tier.note }}</span>
                    </li>
                </ul>
                <p class="muted">
                    {{ t('c_operator_pages.operations.signed_in_as', 'Signed in as') }} <strong>{{ operator }}</strong>{{ t('c_operator_pages.operations.secrets_note', '. Secrets show only whether they are set — values never leave the box.') }}
                </p>
            </section>

            <!-- One card for each part of the host -->
            <section v-for="s in sections" :key="s.key" class="app-setting-card" :aria-labelledby="'ops-' + s.key">
                <div class="ndp-head">
                    <h2 :id="'ops-' + s.key">{{ s.label }}</h2>
                    <a v-if="s.doc" :href="`https://github.com/CosmopolitanCoalition/fair-constitution-app/blob/main/${s.doc}`"
                       target="_blank" rel="noopener">{{ t('c_operator_pages.operations.runbook', 'Runbook ↗') }}</a>
                </div>
                <p class="muted">{{ s.summary }}</p>

                <!-- The settings of this part -->
                <div>
                    <div v-for="it in s.items" :key="it.key" class="ndp-row">
                        <span class="ndp-row-name">{{ it.label }}</span>
                        <StatusBadge :tone="tierTone(it.tier)">{{ it.tier }}</StatusBadge>

                        <template v-if="it.secret">
                            <span v-if="!it.configured" class="muted">{{ t('c_operator_pages.operations.not_set', 'not set') }}</span>
                            <span v-else>{{ t('c_operator_pages.operations.configured', 'configured') }}</span>
                            <StatusBadge v-if="it.dev_default" tone="danger">{{ t('c_operator_pages.operations.dev_default', 'dev default — rotate') }}</StatusBadge>
                        </template>

                        <!-- A setting that is on or off (federation enabled) -->
                        <Btn v-else-if="it.control === 'bool'" variant="secondary" @click="toggleBool(it)">
                            {{ it.value === 'yes' ? t('c_operator_pages.operations.enabled_disable', 'Enabled — disable') : t('c_operator_pages.operations.disabled_enable', 'Disabled — enable') }}
                        </Btn>

                        <!-- A number or a text the operator may change at once -->
                        <template v-else-if="it.editable">
                            <Field :label="it.label">
                                <template #control="{ id }">
                                    <input :id="id" class="field-input ndp-value" :value="draftVal(it)" :type="it.control === 'int' ? 'number' : 'text'" @input="drafts[it.key] = $event.target.value" />
                                </template>
                            </Field>
                            <Btn variant="primary" @click="saveTuning(it)">{{ t('c_operator_pages.operations.save', 'Save') }}</Btn>
                            <StatusBadge v-if="it.overridden" tone="success">{{ t('c_operator_pages.operations.overridden', 'overridden') }}</StatusBadge>
                            <Btn v-if="it.overridden" variant="ghost" @click="resetTuning(it)">{{ t('c_operator_pages.operations.reset', 'reset') }}</Btn>
                        </template>

                        <!-- A value that is only read here -->
                        <span v-else class="ndp-value" :class="{ 'ndp-value--unset': !it.configured }">
                            {{ it.configured ? it.value : '—' }}
                        </span>

                        <span v-if="it.note" class="ndp-row-note">{{ it.note }}</span>
                    </div>
                </div>

                <!-- Installed certificates -->
                <template v-if="s.certs">
                    <h3>{{ t('c_operator_pages.operations.installed_certs', 'Installed certificates') }}</h3>
                    <p v-if="!s.certs.length" class="muted">{{ t('c_operator_pages.operations.none_tls', 'None installed under the TLS path.') }}</p>
                    <ul v-else>
                        <li v-for="c in s.certs" :key="c.fqdn">
                            <span class="ndp-value">{{ c.fqdn }}</span>
                            <span>{{ t('c_operator_pages.operations.cert_expires', { date: fmtDate(c.not_after) }) }}</span>
                            <StatusBadge v-if="c.expired" tone="danger">{{ t('c_operator_pages.operations.cert_expired', '· EXPIRED') }}</StatusBadge>
                            <StatusBadge v-else-if="c.days_left !== null" :tone="certTone(c)">{{ t('c_operator_pages.operations.cert_days_left', { days: c.days_left }) }}</StatusBadge>
                        </li>
                    </ul>
                    <p v-if="s.grants && s.grants.length" class="muted">
                        {{ t('c_operator_pages.operations.grants_ready', 'Delivered grants ready to issue:') }} <span class="ndp-value">{{ s.grants.join(', ') }}</span>
                    </p>
                </template>

                <!-- DNS credentials. Only the domain and the zone are shown, never the token. -->
                <template v-if="s.credentials">
                    <h3>{{ t('c_operator_pages.operations.dns_credentials', 'DNS credentials') }}</h3>
                    <p v-if="!s.credentials.length" class="muted">
                        {{ t('c_operator_pages.operations.no_dns_cred', 'No DNS credential stored. Set one (write-only) on the Federation console.') }}
                    </p>
                    <ul v-else>
                        <li v-for="c in s.credentials" :key="c.domain">
                            <span class="ndp-value">{{ c.domain }}</span>
                            <span class="muted">{{ t('c_operator_pages.operations.zone', { id: c.zone_id || '—' }) }}</span>
                            <StatusBadge tone="neutral">{{ c.source }}</StatusBadge>
                            <StatusBadge tone="success">{{ t('c_operator_pages.operations.token_stored', 'token stored ✓') }}</StatusBadge>
                        </li>
                    </ul>
                </template>

                <!-- Capability channels -->
                <template v-if="s.channels && s.channels.length">
                    <h3>{{ t('c_operator_pages.operations.capability_channels', 'Capability channels') }}</h3>
                    <ul>
                        <li v-for="ch in s.channels" :key="ch.capability">
                            <span class="ndp-value">{{ ch.capability }}</span>
                            <StatusBadge :tone="stateTone(ch.state)">{{ ch.state || t('c_operator_pages.operations.unknown', 'unknown') }}</StatusBadge>
                        </li>
                    </ul>
                </template>
            </section>

            <!-- Changes that need a restart (LiveKit networking). A program on the host applies them. -->
            <section class="app-setting-card" aria-labelledby="ops-apply-h">
                <h2 id="ops-apply-h">{{ t('c_operator_pages.operations.apply_restart_title', 'Apply restart-tier changes — LiveKit networking') }}</h2>
                <p class="muted">
                    {{ t('c_operator_pages.operations.apply_restart_before', 'These knobs are env-baked, so applying rewrites') }} <code data-no-i18n>.env</code> {{ t('c_operator_pages.operations.apply_restart_mid', "and recreates the container — which the app can't do from inside itself. A host-side supervisor does it: run") }}
                    <code data-no-i18n>python3 scripts/ops/infra_supervisor.py</code> {{ t('c_operator_pages.operations.apply_restart_after', 'on the host first (see the LiveKit runbook). No secrets are applyable here.') }}
                </p>

                <Field v-for="a in APPLYABLE" :key="a.key" :label="a.label">
                    <template #control="{ id }">
                        <input :id="id" class="field-input ndp-value" :value="applyVal(a)" @input="applyDrafts[a.key] = $event.target.value" />
                    </template>
                </Field>
                <Btn variant="primary" @click="submitApply">{{ t('c_operator_pages.operations.apply_recreate', 'Apply & recreate') }}</Btn>

                <Banner v-if="applyState && applyState.lifecycle !== 'idle'" :tone="applyTone" role="status">
                    <strong>{{ applyLabel }}</strong>
                    <span v-if="applyState.lifecycle === 'pending' && !applyState.supervisor_seen">
                        {{ t('c_operator_pages.operations.waiting_supervisor_before', '— waiting for the host supervisor. Is') }} <code data-no-i18n>scripts/ops/infra_supervisor.py</code> {{ t('c_operator_pages.operations.waiting_supervisor_after', 'running on the host?') }}
                    </span>
                    <span v-if="applyState.error"> — {{ applyState.error }}</span>
                </Banner>
            </section>

            <p class="app-setting-card" role="note">
                {{ t('c_operator_pages.operations.footer_before', 'Instant-tier knobs are edited in place (applied on the next request). Restart-tier LiveKit networking is applied via the host supervisor above. Secret rotation is intentionally not yet wired — it is gated on the credential-security pass; rotate via') }} <code data-no-i18n>matrix:setup</code> {{ t('c_operator_pages.operations.footer_after', 'for now.') }}
            </p>
        </template>
    </PageScaffold>
</template>
