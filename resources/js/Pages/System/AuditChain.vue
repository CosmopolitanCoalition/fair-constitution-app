<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * System/AuditChain — read-only viewer over the hash-chained audit_log
 * (WF-SYS-04; mockups/system/audit-chain.html), latest-first.
 *
 * Anyone authenticated can read the chain — it is the shared public record
 * of the instance. Full-chain verification recomputes every link, so it is
 * operator-triggered (POST), never run per-request; the result is flashed.
 * Rejections are part of the chain: append-only means the rejection itself
 * is appended.
 */
import { computed, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import HardenedChip from '@/Components/Ui/HardenedChip.vue';
import ConfirmedByMark from '@/Components/Ui/ConfirmedByMark.vue';
import { referenceLabel } from '@/lib/referenceLabels.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** Bounded history page or one exact receipt, with published metadata only. */
    entries: { type: Object, required: true },
    /** { head_seq, genesis }; a sequence number is not an entry count. */
    chain: { type: Object, required: true },
    canVerify: { type: Boolean, default: false },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status ?? null);
const errors = computed(() => page.props.errors ?? {});
const busy = ref(false);
const loadError = ref('');
const failedUrl = ref('');
const lookup = ref(props.entries.selection.seq ?? '');
const selection = computed(() => props.entries.selection);
watch(() => props.entries.selection.seq, seq => { lookup.value = seq ?? ''; });
const receiptUrl = seq => `${props.entries.latest_url}${props.entries.latest_url.includes('?') ? '&' : '?'}seq=${encodeURIComponent(seq)}`;

function visit(url) {
    if (busy.value) return;
    let completed = false;
    let cancelled = false;
    const failed = () => { loadError.value = t('c_system.audit_chain.load_failed', 'The history could not be loaded. Try again or return to the latest entries.'); };
    router.get(url, {}, {
        only: ['entries', 'chain'], preserveState: true, preserveScroll: true,
        onStart: () => { busy.value = true; loadError.value = ''; failedUrl.value = url; },
        onSuccess: () => { completed = true; },
        onCancel: () => { cancelled = true; },
        onFinish: () => { busy.value = false; if (!completed && !cancelled) failed(); },
        onError: failed,
    });
}

/* The chain stores UTC; this systems surface shows it as UTC, explicitly. */
const UTC_FORMAT_OPTIONS = {
    dateStyle: 'medium',
    timeStyle: 'medium',
    timeZone: 'UTC',
};

function formatUtc(iso) {
    if (!iso) return noneWord();
    try {
        return `${localeFmt.dateTime(new Date(iso), UTC_FORMAT_OPTIONS)} UTC`;
    } catch {
        return iso;
    }
}

const shortHash = (hash) => (hash ? `${hash.slice(0, 12)}…` : null);
/* A reference to a form, process, clock or role reads as its plain name; other refs are internal. */
const refLabel = (ref) => (typeof ref === 'string' && /^(?:F-|WF-|CLK-|R-)/.test(ref) ? referenceLabel(ref, { translate: (key, fallback) => t(key, fallback) }) : null);
/* The event is stored as a dotted code; people read it as words. */
const eventWords = (entry) => [entry.module, entry.event].filter(Boolean).join(' ').replace(/[._-]+/g, ' ').trim();

const verifyForm = useForm({});

function verify() {
    verifyForm.post('/system/audit-chain/verify', { preserveScroll: true });
}

/* Operator-only: re-ground a detected chain break by a signed, recorded reason
   (the UI twin of `audit:reconcile`). The chain is tamper-EVIDENT, never
   rewritten — the acknowledgement is what verifyChain then treats as grounded. */
const reconcileForm = useForm({ reason: '' });
function reconcile() {
    reconcileForm.post('/system/audit-chain/reconcile', {
        preserveScroll: true,
        onSuccess: () => reconcileForm.reset('reason'),
    });
}
</script>

<template>
    <CivicPage :surface="surface">
        <template #intro>
            {{ t('c_system.audit_chain.intro', 'Browse recorded actions and open the receipt for a specific entry.') }}
        </template>
        <template #actions>
            <a href="/system/public-records" class="btn btn--ghost">{{ t('c_civic_frame.rc_ac_public_record') }}</a>
        </template>
        <template #about>
            <h2>{{ t('c_system.audit_chain.about_title', 'How the chain works') }}</h2>
            <p>
                {{ t('c_system.audit_chain.about_p1', 'Each entry\'s hash covers the previous entry\'s hash plus its own payload, making changes detectable. Rejected filings are recorded too, with the reason for refusal. Existing entries cannot be edited or deleted.') }} <HardenedChip />
            </p>
            <p>
                {{ t('c_system.audit_chain.about_p2', 'This viewer shows published metadata. It does not expose the underlying payload or participant identities. Sequence numbers can have gaps, so the latest sequence number is not a count of entries.') }}
            </p>
            <p>
                {{ t('c_system.audit_chain.about_p3a', 'The chain begins with the genesis previous hash') }} <code class="ac-hash">{{ chain.genesis }}</code>.
                {{ t('c_system.audit_chain.about_p3b', 'Each link follows') }} <code data-no-i18n>hash(n) = H(hash(n−1) ∥ payload(n))</code>.
                {{ t('c_system.audit_chain.about_p3c', 'Full verification recalculates the links; browsing a receipt does not verify it.') }}
            </p>
        </template>

        <Banner v-if="flash" tone="info" role="status">{{ flash }}</Banner>
        <Banner v-if="errors.chain" tone="warning" :title="t('c_system.audit_chain.verify_failed', 'Chain verification failed')">
            {{ errors.chain }}
        </Banner>

        <!-- ─────────────────────────────────────────────── Chain head -->
        <FrameCard :title="t('c_civic_frame.rc_ac_head')">
            <dl class="civ-stats">
                <div>
                    <dt>{{ t('c_system.audit_chain.latest_sequence', 'Latest sequence') }}</dt>
                    <dd data-no-i18n>{{ chain.head_seq === null ? t('c_system.audit_chain.no_entries_yet', 'No entries yet') : `#${chain.head_seq}` }}</dd>
                </div>
            </dl>
            <div v-if="canVerify" class="civ-actions frame-card-foot">
                <Btn variant="primary" icon="refresh-cw" :disabled="verifyForm.processing" @click="verify">
                    {{ verifyForm.processing ? t('c_system.audit_chain.recomputing', 'Recomputing every link…') : t('c_system.audit_chain.verify_full', 'Verify the full chain') }}
                </Btn>
                <span class="civ-note">{{ t('c_system.audit_chain.recompute_note', 'Recomputes every link. This may take time on a large instance.') }}</span>
            </div>
            <p v-else class="civ-note frame-card-foot">
                {{ t('c_system.audit_chain.verify_operator', 'Full-chain verification recomputes every link and is operator-triggered; the result is recorded when it runs.') }}
            </p>

            <!-- Operator-only: re-ground a detected break by a recorded reason. -->
            <div v-if="canVerify" class="civ-form frame-card-foot">
                <div class="field">
                    <label class="field-label" for="reconcile-reason">{{ t('c_system.audit_chain.reconcile_label', 'Reconcile a chain break') }}</label>
                    <input
                        id="reconcile-reason"
                        v-model="reconcileForm.reason"
                        class="field-input"
                        :placeholder="t('c_system.audit_chain.reconcile_placeholder', 'Why is this break grounded? (recorded on the chain)')"
                    />
                    <span v-if="errors.reason" class="field-error" role="alert">{{ errors.reason }}</span>
                    <span class="field-hint">{{ t('c_civic_frame.rc_ac_reconcile_note') }}</span>
                </div>
                <div class="civ-actions">
                    <Btn
                        variant="secondary"
                        icon="shield"
                        :disabled="reconcileForm.processing || !reconcileForm.reason.trim()"
                        @click="reconcile"
                    >
                        {{ reconcileForm.processing ? t('c_system.audit_chain.signing', 'Signing…') : t('c_system.audit_chain.reconcile_break', 'Reconcile break') }}
                    </Btn>
                </div>
            </div>
        </FrameCard>

        <!-- ───────────────────────────────────────────── Latest entries -->
        <FrameCard :title="selection.status === 'found' ? t('c_system.audit_chain.receipt_n', 'Receipt #{seq}', { named: { seq: selection.seq } }) : t('c_system.audit_chain.history_title', 'Audit history')">
            <form class="ac-lookup" @submit.prevent="visit(receiptUrl(lookup))">
                <div class="field">
                    <label class="field-label" for="audit-sequence">{{ t('c_system.audit_chain.entry_number', 'Entry number') }}</label>
                    <input id="audit-sequence" v-model="lookup" class="field-input" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,18}" required />
                </div>
                <button type="submit" class="btn btn--secondary" :disabled="busy">{{ t('c_system.audit_chain.open_receipt', 'Open receipt') }}</button>
            </form>
            <nav class="civ-actions frame-card-foot" :aria-label="t('c_system.audit_chain.nav_label', 'Audit history navigation')" :aria-busy="busy">
                <button v-if="entries.pages.previous" type="button" class="btn btn--ghost btn--sm" :disabled="busy" @click="visit(entries.pages.previous)">{{ t('c_system.audit_chain.newer', 'Newer entries') }}</button>
                <button v-if="entries.pages.next" type="button" class="btn btn--ghost btn--sm" :disabled="busy" @click="visit(entries.pages.next)">{{ t('c_system.audit_chain.older', 'Older entries') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" :disabled="busy" @click="visit(entries.latest_url)">{{ t('c_system.audit_chain.browse_latest', 'Browse latest history') }}</button>
                <span role="status" class="civ-note">{{ busy ? t('c_system.audit_chain.loading', 'Loading history…') : '' }}</span>
            </nav>
            <div v-if="loadError" role="alert" class="civ-actions frame-card-foot">
                <span>{{ loadError }}</span> <button type="button" class="btn btn--secondary btn--sm" :disabled="busy" @click="visit(failedUrl)">{{ t('c_system.audit_chain.try_again', 'Try again') }}</button>
            </div>
            <p v-if="selection.status === 'invalid'" role="alert" class="frame-card-foot">{{ t('c_system.audit_chain.invalid', 'This entry number is invalid. Use a positive whole number or browse the latest history.') }}</p>
            <p v-else-if="selection.status === 'invalid_cursor'" role="alert" class="frame-card-foot">{{ t('c_system.audit_chain.invalid_cursor', 'This history page link is invalid. Browse the latest history to continue.') }}</p>
            <p v-else-if="selection.status === 'missing'" role="status" class="frame-card-foot">{{ t('c_system.audit_chain.missing', 'Entry #{seq} was not found on this instance. Sequence numbers can have gaps.', { named: { seq: selection.seq } }) }}</p>
            <EmptyState v-else-if="entries.data.length === 0" icon="list-checks" :title="t('c_system.audit_chain.empty_page', 'No entries on this page. Browse the latest history to check for new records.')" />
            <p class="civ-note frame-card-foot">{{ selection.status === 'history' ? t('c_system.audit_chain.newest_first', 'Newest first · ') : '' }}{{ t('c_system.audit_chain.times_utc', 'Times are shown in UTC.') }}</p>

            <template v-if="entries.data.length">
                <ul class="frame-list frame-card-foot">
                    <li v-for="entry in entries.data" :key="entry.seq">
                        <div class="frame-row ac-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ eventWords(entry) }}</span>
                                <span class="frame-row-s">
                                    <span data-no-i18n>#{{ entry.seq }}</span> · <span data-no-i18n>{{ formatUtc(entry.occurred_at) }}</span>
                                    <template v-if="entry.hash"> · <code data-no-i18n>{{ shortHash(entry.hash) }}</code></template>
                                    <template v-if="refLabel(entry.ref)"> · {{ refLabel(entry.ref) }}</template>
                                </span>
                                <span v-if="entry.rejected && entry.blocked_reason" class="frame-row-s">{{ entry.blocked_reason }}</span>
                            </span>
                            <span class="frame-row-end civ-actions">
                                <ConfirmedByMark :level="entry.confirmed_by" />
                                <CivicChip v-if="entry.rejected" tone="bad" icon="x">{{ t('c_system.audit_chain.rejected', 'rejected') }}</CivicChip>
                                <CivicChip v-else tone="ok" icon="check">{{ t('c_civic_frame.rc_ac_recorded') }}</CivicChip>
                                <a v-if="selection.status === 'history'" class="btn btn--secondary btn--sm" :href="receiptUrl(entry.seq)" :aria-disabled="busy" @click.prevent="visit(receiptUrl(entry.seq))">{{ t('c_system.audit_chain.open_receipt_n', 'Open receipt #{seq}', { named: { seq: entry.seq } }) }}</a>
                            </span>
                        </div>
                    </li>
                </ul>

                <dl v-if="selection.status === 'found'" class="civ-facts frame-card-foot">
                    <dt>{{ t('c_system.audit_chain.entry_hash', 'Entry hash') }}</dt><dd><code class="ac-hash">{{ entries.data[0].hash }}</code></dd>
                    <dt>{{ t('c_system.audit_chain.prev_hash', 'Previous entry hash') }}</dt><dd><code class="ac-hash">{{ entries.data[0].prev_hash }}</code></dd>
                </dl>
            </template>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ac-lookup { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-3); }
.ac-lookup .field { flex: 1 1 14rem; min-inline-size: 0; }
.ac-row { flex-wrap: wrap; align-items: flex-start; }
.ac-row .frame-row-main { flex: 1 1 16rem; min-inline-size: 0; overflow-wrap: anywhere; }
.ac-row .frame-row-end { flex-wrap: wrap; }
.ac-hash { overflow-wrap: anywhere; word-break: break-all; }
</style>
