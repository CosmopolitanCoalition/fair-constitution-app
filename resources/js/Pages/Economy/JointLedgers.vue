<script setup>
/**
 * Economy/JointLedgers — co-owned accounts (design contract:
 * mockups/v3/economy/joint-ledgers.html).
 *
 * A joint ledger is a co-owned account: its balance belongs to more than
 * one party, and no movement leaves it until the required co-owners agree.
 * The money lives in an ordinary ESCROW account on the one public ledger —
 * funding it is a plain transfer to that account; a movement settles as a
 * plain transfer out of it, gated on the approval rule.
 *
 * PRIVACY: a public ledger (a jurisdiction shared fund) is anyone's to
 * watch; a private one is readable only by its co-owners — like a ballot.
 * This is the MONEY plane, so parties render as ACCOUNTS, never people.
 *
 * Every write files F-IND-023 through the ConstitutionalEngine (the
 * joint_open / joint_propose / joint_approve actions) — there is no
 * economy write API, and a refusal (non-party, double approval, an
 * underfunded escrow) renders as the constitutional answer it is.
 */
import { tail } from '@/lib/joinText.js';
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import { tradeState } from '@/lib/tradeStates.js';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { formatMoney, formatWhen as formatWhenRaw, shortId } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    currency: { type: Object, default: null },
    ledgers: { type: Array, default: () => [] },
    can_open: { type: Boolean, default: false },
    my_account_id: { type: String, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

// joint_open. Co-owners arrive as ACCOUNT ids — the same way a transfer
// names its recipient. The opener is always a party; the server adds them.
const open = useForm({
    name: '',
    purpose: '',
    approval_rule: 'all',
    public: false,
    parties_raw: '',
});

function submitOpen() {
    open.transform((data) => ({
        name: data.name,
        purpose: data.purpose,
        approval_rule: data.approval_rule,
        public: data.public,
        party_account_ids: data.parties_raw
            .split(/[\s,]+/)
            .map((s) => s.trim())
            .filter(Boolean),
    })).post('/economy/joint-ledgers', {
        preserveScroll: true,
        onSuccess: () => open.reset(),
    });
}

// joint_propose — one form per ledger, keyed by ledger id.
const propose = useForm({ ledger_id: '', to_account_id: '', amount: '', memo: '' });

function submitPropose(ledgerId) {
    propose.ledger_id = ledgerId;
    propose.post(`/economy/joint-ledgers/${ledgerId}/propose`, {
        preserveScroll: true,
        onSuccess: () => propose.reset(),
    });
}

const approving = useForm({});

function submitApprove(movementId) {
    approving.post(`/economy/joint-movements/${movementId}/approve`, {
        preserveScroll: true,
    });
}
const st = (code) => tradeState(code, t);
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.joint_ledgers.title', 'Joint ledgers')" :intro="t('c_orgspace_trade.joint_intro')" />
        <TradeTabs active="funds" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <FrameCard :title="t('c_economy.joint_ledgers.your_ledgers', 'Your joint ledgers')">
            <EmptyState v-if="!ledgers.length" icon="users" :title="t('c_orgspace_trade.no_ledgers_title')" :body="t('c_economy.joint_ledgers.none_yet', 'None yet. You are not a co-owner of any joint ledger, and no public one exists in this world.')">
                <a v-if="can_open" href="#jl-new" class="btn btn--primary btn--sm">{{ t('c_economy.joint_ledgers.new_ledger_heading', 'New joint ledger') }}</a>
                <Link v-else href="/economy/wallet" class="btn btn--ghost btn--sm">{{ t('c_economy.home.walletAction', 'Open my wallet') }}</Link>
            </EmptyState>

            <article v-for="l in ledgers" :key="l.id" class="jl-card">
                <div class="frame-row jl-head">
                    <span class="frame-row-main">
                        <h3 class="jl-name">{{ l.name }}</h3>
                        <span v-if="l.purpose" class="frame-row-s">{{ l.purpose }}</span>
                    </span>
                    <span class="frame-chip" :class="l.public ? 'frame-chip--info' : 'frame-chip--muted'"><Icon :name="l.public ? 'globe' : 'lock'" size="sm" aria-hidden="true" />{{ l.public ? t('c_economy.joint_ledgers.public_ledger', 'Public ledger') : t('c_economy.joint_ledgers.private_ledger', 'Private ledger') }}</span>
                </div>

                <p class="jl-balance"><strong class="frame-big">{{ formatMoney(l.balance, currency) }}</strong></p>
                <p class="econ-note">{{ t('c_economy.joint_ledgers.rule_line', { rule: l.approval_rule === 'all' ? t('c_economy.joint_ledgers.every_signer', 'every signer') : t('c_economy.joint_ledgers.majority_of_signers', 'a majority of signers') }) }}</p>
                <p v-if="!l.public" class="econ-note">{{ t('c_economy.joint_ledgers.private_note', 'A private ledger is readable only by its co-owners, like a ballot.') }}</p>

                <p class="econ-note">
                    <span>{{ t('c_economy.joint_ledgers.co_owners_label', 'Co-owners (signers):') }}</span>
                    <span v-for="p in l.parties" :key="p.account_id" class="mono jl-party">{{ shortId(p.account_id) }}<template v-if="p.is_me">{{ t('c_economy.joint_ledgers.you_suffix', ' (you)') }}</template></span>
                </p>

                <p v-if="l.is_party && l.escrow_account_id" class="econ-note">
                    {{ t('c_economy.joint_ledgers.fund_before', 'Fund it: send a plain transfer to account') }}
                    <span class="mono">{{ l.escrow_account_id }}</span>{{ tail(t('c_economy.joint_ledgers.fund_after', 'from your wallet.')) }}
                </p>

                <h4 class="jl-h4">{{ t('c_economy.joint_ledgers.movements_heading', 'Movements') }}</h4>
                <p v-if="!l.movements.length" class="econ-note">
                    {{ t('c_economy.joint_ledgers.no_movements_before', 'No movements yet. Any new one will need') }}
                    {{ l.approval_rule === 'all' ? t('c_economy.joint_ledgers.every_signer', 'every signer') : t('c_economy.joint_ledgers.a_majority', 'a majority') }} {{ t('c_economy.joint_ledgers.no_movements_after', 'to agree.') }}
                </p>
                <ul v-else class="frame-list">
                    <li v-for="m in l.movements" :key="m.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ formatMoney(m.amount, currency) }} {{ t('c_economy.joint_ledgers.movement_to', 'to') }} <span class="mono">{{ shortId(m.to_account_id) }}</span></span>
                            <span v-if="m.memo" class="frame-row-s">{{ m.memo }}</span>
                            <span v-if="m.status === 'pending'" class="frame-row-s">{{ t('c_economy.joint_ledgers.movement_pending', { approvals: m.approvals, needed: m.needed }) }}<template v-if="m.i_approved">{{ t('c_economy.joint_ledgers.movement_pending_mine', ' Your signature is on it.') }}</template></span>
                            <span v-else-if="m.status === 'settled'" class="frame-row-s">{{ t('c_economy.joint_ledgers.movement_settled', { when: formatWhen(m.at) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="'frame-chip--' + st(m.status).tone"><Icon :name="st(m.status).icon" size="sm" aria-hidden="true" />{{ st(m.status).word }}</span>
                            <Btn v-if="m.can_approve" size="sm" :disabled="approving.processing" @click="submitApprove(m.id)">{{ t('c_economy.joint_ledgers.approve_movement', 'Approve this movement') }}</Btn>
                        </span>
                    </li>
                </ul>

                <details v-if="l.is_party" class="jl-details">
                    <summary>{{ t('c_economy.joint_ledgers.propose_movement_heading', 'Propose a movement') }}</summary>
                    <form class="jl-form" @submit.prevent="submitPropose(l.id)">
                        <Field :label="t('c_economy.joint_ledgers.to_account_label', 'To account')" :error="propose.errors.to_account_id">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="propose.to_account_id" class="field-input" :aria-describedby="describedBy" type="text" :placeholder="t('c_economy.joint_ledgers.to_account_placeholder', 'The recipient\'s account id')" />
                            </template>
                        </Field>
                        <Field :label="t('c_economy.joint_ledgers.amount_label', 'Amount')" :error="propose.errors.amount">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="propose.amount" class="field-input" :aria-describedby="describedBy" type="text" inputmode="decimal" placeholder="0.00" />
                            </template>
                        </Field>
                        <Field :label="t('c_economy.joint_ledgers.what_for_label', 'What for (optional)')" :error="propose.errors.memo">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="propose.memo" class="field-input" :aria-describedby="describedBy" type="text" maxlength="240" />
                            </template>
                        </Field>
                        <p class="econ-note">{{ t('c_economy.joint_ledgers.propose_note', 'Proposing signs it. It settles only when the rule is met. Your signature alone moves nothing.') }}</p>
                        <div class="frame-card-foot"><Btn type="submit" :disabled="propose.processing">{{ t('c_economy.joint_ledgers.propose', 'Propose') }}</Btn></div>
                    </form>
                </details>
            </article>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard v-if="can_open" id="jl-new" :title="t('c_economy.joint_ledgers.new_ledger_heading', 'New joint ledger')">
                <p class="econ-note">{{ t('c_economy.joint_ledgers.new_ledger_desc', 'Name the co-owners and the approval rule up front. You are always a signer of a ledger you open; the other co-owners join as their account ids, the same way a transfer names its recipient.') }}</p>
                <form class="jl-form" @submit.prevent="submitOpen">
                    <Field :label="t('c_economy.joint_ledgers.name_label', 'Name')" :error="open.errors.name">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="open.name" class="field-input" :aria-describedby="describedBy" type="text" maxlength="160" /></template>
                    </Field>
                    <Field :label="t('c_economy.joint_ledgers.purpose_label', 'Purpose (optional)')" :error="open.errors.purpose">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="open.purpose" class="field-input" :aria-describedby="describedBy" type="text" maxlength="500" /></template>
                    </Field>
                    <Field :label="t('c_economy.joint_ledgers.co_owners_ids_label', 'Co-owners\' account ids (comma or space separated)')" :error="open.errors.party_account_ids">
                        <template #control="{ id, describedBy }"><textarea :id="id" v-model="open.parties_raw" class="field-input" :aria-describedby="describedBy" rows="2"></textarea></template>
                    </Field>
                    <Field :label="t('c_economy.joint_ledgers.approval_rule_label', 'Approval rule')" :error="open.errors.approval_rule">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="open.approval_rule" class="select" :aria-describedby="describedBy">
                                <option value="all">{{ t('c_economy.joint_ledgers.rule_option_all', 'Every signer must agree') }}</option>
                                <option value="majority">{{ t('c_economy.joint_ledgers.rule_option_majority', 'A majority of signers') }}</option>
                            </select>
                        </template>
                    </Field>
                    <label class="jl-public">
                        <input v-model="open.public" type="checkbox" />
                        {{ t('c_economy.joint_ledgers.public_ledger_option', 'Public ledger: anyone may watch it (a jurisdiction-style shared fund)') }}
                    </label>
                    <div class="frame-card-foot"><Btn type="submit" :disabled="open.processing">{{ t('c_economy.joint_ledgers.open_ledger', 'Open the ledger') }}</Btn></div>
                </form>
            </FrameCard>

            <FrameCard :title="t('c_economy.joint_ledgers.how_title', 'How a joint movement settles')">
                <ol class="jl-steps">
                    <li><strong>{{ t('c_economy.joint_ledgers.step_propose_strong', 'Propose.') }}</strong> {{ t('c_economy.joint_ledgers.step_propose_body', 'Any co-owner proposes a movement out: a payment, a transfer, a drawdown. Proposing counts as their signature.') }}</li>
                    <li><strong>{{ t('c_economy.joint_ledgers.step_wait_strong', 'Wait.') }}</strong> {{ t('c_economy.joint_ledgers.step_wait_body', 'The movement is held while the remaining co-owners decide. Each approval is on the record.') }}</li>
                    <li><strong>{{ t('c_economy.joint_ledgers.step_settle_strong', 'Settle.') }}</strong> {{ t('c_economy.joint_ledgers.step_settle_body', 'The approval that meets the rule (all signers, or a majority, as agreed at opening) moves the money in the same act.') }}</li>
                </ol>
                <p class="econ-note">{{ t('c_economy.joint_ledgers.money_enters_note', 'Money enters a joint ledger the ordinary way: a plain transfer to its account. The ledger holds and moves the unit; it never issues it.') }}</p>
                <details class="jl-details">
                    <summary>{{ t('c_economy.joint_ledgers.rails_title', 'The rails that hold a joint ledger') }}</summary>
                    <ul class="jl-steps">
                        <li><strong>{{ t('c_economy.joint_ledgers.rail_1_strong', 'No movement without agreement.') }}</strong>{{ t('c_economy.joint_ledgers.rail_1_body', ' A single co-owner can never move shared money. The movement waits until the approval rule is met.') }}</li>
                        <li><strong>{{ t('c_economy.joint_ledgers.rail_2_strong', 'Freedom to contract, with a floor.') }}</strong>{{ t('c_economy.joint_ledgers.rail_2_body', ' Parties set their own rule and purpose, but no clause may waive a right.') }}</li>
                        <li><strong>{{ t('c_economy.joint_ledgers.rail_3_strong', 'One set of rails.') }}</strong> {{ t('c_orgspace_trade.rail_3_body') }}</li>
                        <li><strong>{{ t('c_economy.joint_ledgers.rail_4_strong', 'No overdraft.') }}</strong>{{ t('c_economy.joint_ledgers.rail_4_body', ' An underfunded ledger refuses a movement the same way a wallet refuses an overdraft.') }}</li>
                        <li><strong>{{ t('c_economy.joint_ledgers.rail_5_strong', 'Currency stays root-reserved.') }}</strong> {{ t('c_orgspace_trade.rail_5_body') }}</li>
                    </ul>
                </details>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.jl-card { border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); margin-block-end: var(--space-3); }
.jl-head { border: 0; padding-block-start: 0; }
.jl-name { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.jl-balance { margin: var(--space-2) 0; }
.jl-h4 { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-sm); }
.jl-party { margin-inline-start: var(--space-2); }
.jl-details { margin-block-start: var(--space-3); }
.jl-details > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.jl-form { display: flex; flex-direction: column; gap: var(--space-3); margin-block-start: var(--space-2); }
.jl-public { display: flex; align-items: center; gap: var(--space-2); min-block-size: var(--frame-target, 2.75rem); }
.jl-public input { inline-size: 1.25rem; block-size: 1.25rem; flex: none; }
.jl-steps { margin: 0; padding-inline-start: var(--space-5); display: flex; flex-direction: column; gap: var(--space-2); overflow-wrap: anywhere; }
.econ-note { margin: var(--space-1) 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.mono { font-family: var(--font-mono, ui-monospace, monospace); overflow-wrap: anywhere; }
a:focus-visible, button:focus-visible, summary:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
