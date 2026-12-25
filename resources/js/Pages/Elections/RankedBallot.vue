<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Elections/RankedBallot — FE-B5 (PHASE_B_DESIGN_frontend.md §B.5 + §D).
 *
 * The §D commitment flow: rank (page-local only — nothing persists before
 * commit; closing the tab loses the draft, stated in the guidance gloss) →
 * review (distinct visual register) → commit (F-IND-007 through the
 * engine) → receipt (session flash, shown exactly once; the marked ranking
 * is REMOVED from screen — shoulder-surf window).
 *
 * Already-voted state: the envelope check renders the committed card with
 * the receipt-verify input (POST /receipt-check — anonymized lookup).
 * Double vote in a second tab → the envelope unique 422s through the
 * engine; the page reloads into the already-voted state. Window close
 * mid-session → engine 422 with citation; a 30s client timer additionally
 * disables the commit button (UX only — never the boundary).
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { useI18n } from 'vue-i18n';
import { Link, router, usePage } from '@inertiajs/vue3';
// Work row W-0921: on a shared display the ballot and the vote are marked on the person's own phone.
import OwnPhoneCard from '@/Components/Frame/OwnPhoneCard.vue';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
// Lane GF4: the guided flow of this ballot, after the ballot (resources/flows/ranked-ballot.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Field from '@/Components/Ui/Field.vue';
import BallotReceipt from '@/Components/Electoral/BallotReceipt.vue';
import RankList from '@/Components/Electoral/RankList.vue';
import StvBar from '@/Components/Electoral/StvBar.vue';
import { useAnnounce } from '@/composables/useAnnounce';
import { usePageVoice } from '@/composables/usePageVoice.js';
import { useSpoken } from '@/lib/spokenAct.js';
import { BALLOT_ACT, rankedFromVoice } from '@/lib/ballotVoice.js';

// The prop ownPhone ({ url, note }) is set on a TV kiosk session only (App\Support\OwnPhone).
const ownPhone = computed(() => { const own = usePage().props?.ownPhone; return own && typeof own.url === 'string' && own.url !== '' ? own : null; });

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    race: { type: Object, required: true },
    finalists: { type: Array, default: () => [] },
    writeInsAvailable: { type: Number, default: 0 },
    alreadyVoted: { type: Object, default: null },
    referendum: { type: Object, default: null },
    referendumVoted: { type: Boolean, default: false },
    liveAggregate: { type: Object, default: null },
    machine: { type: Array, default: () => [] },
    /** Optional prop — present only after a write-in search partial reload. */
    writeInMatches: { type: Array, default: () => [] },
});

const { t } = useI18n();
const page = usePage();
const { announce } = useAnnounce();
/* Lane V1 (W-0962): this page shows a ballot. Its choices give no voice entry and no text to the
   screen report (data-voice-sealed below). By voice the ballot is ranked, read back and cast in the
   sealed turns of the ballot guide: "rank Maria first", "read my ballot", "cast my ballot". The
   other controls of the page take voice commands by their names, as on every page. */
usePageVoice({ sealed: true });

const flashStatus = computed(() => page.props.flash?.status ?? null);
const receiptHash = computed(() => page.props.flash?.receipt_hash ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* ------------------------------------------------------------- state -- */

const isRanked = computed(() => props.race.phase === 'ranked');
const committedNow = computed(() => receiptHash.value !== null);
const votedEarlier = computed(() => props.alreadyVoted !== null && !committedNow.value);
const showBallotArea = computed(() => isRanked.value && !committedNow.value && !votedEarlier.value && !ownPhone.value);

/* Client-side window-close disable (UX only — the engine is the boundary). */
const windowClosed = ref(false);
let closeTimer = null;
function checkWindow() {
    if (!props.race.ranked_closes_at) return;
    windowClosed.value = Date.now() >= new Date(props.race.ranked_closes_at).getTime();
}
onMounted(() => {
    checkWindow();
    closeTimer = setInterval(checkWindow, 30_000);
});
onBeforeUnmount(() => clearInterval(closeTimer));

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}
/** A day with no time (YYYY-MM-DD). Noon keeps it the same day in every time zone. */
function fmtDay(day) {
    return localeFmt.date(new Date(`${day}T12:00:00`));
}

/* ------------------------------------------------------- rank → review -- */

/* [{ id: candidacy_id, name, write_in, chips }] — page-local ONLY (§D.1).
   FE-C1: RankList generalized to { id, name, chips } (write-in renders as
   a chip); write_in stays for the review-card suffix + commit semantics. */
const ranking = ref([]);
const reviewing = ref(false);
const committing = ref(false);
const reviewCard = ref(null);

const rankedIds = computed(() => new Set(ranking.value.map((e) => e.id)));
const rankIndex = (id) => ranking.value.findIndex((e) => e.id === id);

const guidance = computed(() =>
    ranking.value.length < props.race.seats
        ? t('c_elections.ranked.guidance_more', 'Rank for all {seats} seat (or more) so your vote can transfer. {more} more recommended. Nothing is saved until you commit; closing this tab loses the draft. | Rank for all {seats} seats (or more) so your vote can transfer. {more} more recommended. Nothing is saved until you commit; closing this tab loses the draft.', { named: { seats: props.race.seats, count: props.race.seats, more: props.race.seats - ranking.value.length } })
        : t('c_elections.ranked.guidance_full', 'All seats covered. Extra ranks only help your vote transfer further. Nothing is saved until you commit; closing this tab loses the draft.'),
);

/* Lane F29-W2: the focus never falls off the page. A press that removes its own button (Add, Clear,
   Keep editing, Review) moves the focus to the next sensible control, so a TV remote, a keyboard and a
   screen reader go on from there. `data-rb` names the controls; the page root is the search scope. */
const pageRoot = ref(null);
async function focusOn(...selectors) {
    await nextTick();
    const root = pageRoot.value?.$el?.parentElement ?? (typeof document !== 'undefined' ? document : null);
    for (const sel of selectors) {
        const el = root?.querySelector?.(sel);
        if (el) { el.focus?.(); el.scrollIntoView?.({ block: 'nearest' }); return; }
    }
}

function addFinalist(entry) {
    if (rankedIds.value.has(entry.candidacy_id)) return;
    ranking.value = [...ranking.value, { id: entry.candidacy_id, name: entry.name, write_in: false, chips: [] }];
    announce(`${entry.name}: ${t('c_elections.ranked.ranked_hash', 'ranked #{n}', { named: { n: ranking.value.length } })}`);
    // The Add button of this name is gone: go to the next name not yet ranked, else to Review.
    focusOn('[data-rb="add"]', '[data-rb="review"]:not([disabled])');
}

function clearRanking() {
    ranking.value = [];
    reviewing.value = false;
    focusOn('[data-rb="add"]', '[data-rb="writein"]');
}

function keepEditing() {
    reviewing.value = false;
    focusOn('[data-rb="review"]:not([disabled])', '[data-rb="add"]');
}

function review() {
    if (ranking.value.length === 0) return;
    reviewing.value = true;
    // The review card takes the focus, not the Commit button: a second press of OK must never commit by accident.
    focusOn('[data-rb="review-card"]');
}

function commit() {
    committing.value = true;
    router.post(
        `/elections/${props.race.election_id}/races/${props.race.id}/ballots`,
        { rankings: ranking.value.map((e) => e.id) },
        {
            preserveScroll: true,
            onSuccess: () => {
                /* §D.4 — remove the marked ranking from screen entirely. */
                ranking.value = [];
                reviewing.value = false;
                announce(t('c_elections.ranked.announce_committed', 'Ballot committed. Copy your receipt now; it is shown once.'));
                focusOn('[data-rb="receipt"]');
            },
            onFinish: () => {
                committing.value = false;
            },
        },
    );
}

/* --------------------------------------------------- ranking by voice -- */

/* Work row W-0962: words of a ballot said or typed in the assistant drawer of this page ("rank Maria
   first", "cast my ballot"). The node answers with the order that waits, and this page shows it in its
   own ranking list, so the list holds the order a read-back says. The order came in the answer to this
   page only and stays page-local, as a ranking made by hand. "Cast my ballot" opens the review card.
   After a spoken yes cast the ballot, the page reads its state again and shows the committed card. */
useSpoken(BALLOT_ACT, (arg) => {
    if (!showBallotArea.value) return;
    const said = rankedFromVoice(arg, { electionId: props.race.election_id, raceId: props.race.id, finalists: props.finalists, current: ranking.value });
    if (!said) return;
    if (said.reload) {
        ranking.value = [];
        reviewing.value = false;
        router.reload({ onFinish: () => announce(t('c_civic_frame.rb_voice_cast')) });
        return;
    }
    if (said.ranking === null) return;
    ranking.value = said.ranking;
    reviewing.value = said.review;
    announce(t('c_civic_frame.rb_voice_order', { n: said.ranking.length }));
    if (said.review) focusOn('[data-rb="review-card"]');
});

/* -------------------------------------------------- write-in search ---- */

const writeInQuery = ref('');
const searching = ref(false);
let searchTimer = null;

watch(writeInQuery, (q) => {
    clearTimeout(searchTimer);
    if (!q || q.trim().length < 2) return;
    searching.value = true;
    searchTimer = setTimeout(() => {
        router.reload({
            only: ['writeInMatches'],
            data: { wq: q.trim() },
            onFinish: () => {
                searching.value = false;
            },
        });
    }, 300);
});

const writeInResults = computed(() =>
    (props.writeInMatches ?? []).filter((m) => !rankedIds.value.has(m.candidacy_id)),
);

function addWriteIn(match) {
    ranking.value = [
        ...ranking.value,
        { id: match.candidacy_id, name: match.name, write_in: true, chips: [t('c_elections.ranked.writein_chip', 'write-in')] },
    ];
    announce(t('c_elections.ranked.announce_writein', '{name} added as a write-in, rank {rank}', { named: { name: match.name, rank: ranking.value.length } }));
    focusOn('[data-rb="add-writein"]', '[data-rb="writein"]');
}

/* ------------------------------------------------- receipt self-check -- */

const checkHash = ref('');
const checkBusy = ref(false);
const checkResult = ref(null);

async function runReceiptCheck() {
    const hash = checkHash.value.trim();
    if (!hash) return;
    checkBusy.value = true;
    checkResult.value = null;
    try {
        const res = await fetch('/receipt-check', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ hash }),
        });
        checkResult.value = await res.json();
    } catch {
        checkResult.value = { found: false, message: t('c_elections.ranked.check_unreachable', 'Could not reach the receipt check. Try again.') };
    } finally {
        checkBusy.value = false;
    }
}

const checkLine = computed(() => {
    const r = checkResult.value;
    if (!r) return null;
    if (r.found) {
        return t('c_elections.ranked.check_found', 'Found: committed {when} (hour bucket), counted: {counted}', { named: {
            when: fmt(r.cast_bucket),
            counted: r.counted ? t('c_elections.ranked.counted_yes', 'yes') : t('c_elections.ranked.counted_no', 'no'),
        } });
    }
    return r.message ?? t('c_elections.ranked.check_not_found', 'Not found. Check for typos; hashes are 64 characters.');
});

/* ------------------------------------------------------ the stages ---- */
const words = civicWords(t);
const stageSteps = computed(() => words.electionStages());
const stageNow = computed(() => ({ approval: 'open', ranked: 'ranked', certifying: 'count' }[props.race.phase] ?? null));

/* ------------------------------------------------ referendum question -- */
/* F-IND-008 through POST /elections/{id}/referendum-ballots (BallotController::storeReferendum).
   The choice is sealed by the server; the page shows only that the person took part. */
const refChoice = ref('');
const refBusy = ref(false);
function commitReferendum() {
    if (!props.referendum || !refChoice.value) return;
    refBusy.value = true;
    router.post(`/elections/${props.race.election_id}/referendum-ballots`, { question_id: props.referendum.id, choice: refChoice.value }, {
        preserveScroll: true,
        onSuccess: () => { refChoice.value = ''; announce(t('c_civic_frame.rb_ref_done')); },
        onFinish: () => { refBusy.value = false; },
    });
}

/* ----------------------------------------------------- live aggregate -- */

const aggScale = computed(() =>
    props.liveAggregate?.top?.length ? props.liveAggregate.top[0][1] * 1.3 : 1,
);
</script>

<template>
    <CivicPage ref="pageRoot" :surface="surface" :title="t('c_elections.ranked.title', 'Ranked ballot: {race}', { named: { race: race.label } })">
        <template #intro>
            {{ t('c_elections.ranked.intro', 'Rank as many candidates as you like. Ranking for all seats keeps your vote alive as the count unfolds. Your ballot is secret. Your receipt code lets you check it was counted.') }}
        </template>
        <template #actions>
            <Link :href="`/elections/${race.election_id}`" class="btn btn--ghost">{{ t('c_civic_frame.ballot_back_election') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_elections.ranked.how_body', 'Instant multi-winner PR-STV with the Droop quota: every candidate reaching the quota is elected, surpluses transfer at fractional value (Gregory method), and all seats fill in one count.') }}</p>
            <p>{{ t('c_elections.ranked.how_gloss', 'Droop quota is the smallest vote total that only the seated candidates can all reach: floor(votes / (seats + 1)) + 1.') }}</p>
            <p>{{ t('c_elections.ranked.about', 'Interaction note: ranking is click-to-rank with up and down keys, keyboard operable, no drag required.') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <FrameCard :title="t('c_civic_frame.el_where')">
            <CivicSteps :steps="stageSteps" :current="stageNow" :label="t('c_civic_frame.el_steps_label')" />
            <p v-if="race.ranked_closes_at" class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_closes', { when: fmt(race.ranked_closes_at) }) }}</p>
            <p class="civ-note">{{ t('c_civic_frame.rb_how') }}</p>
        </FrameCard>

        <!-- Work row W-0921: a shared display shows the card instead of the ballot and the referendum question. -->
        <OwnPhoneCard v-if="ownPhone && isRanked" :card="ownPhone" />

        <!-- ============================== window closed (phase ≠ ranked) -->
        <Banner v-if="!isRanked && !committedNow" tone="warning" role="status" icon="clock" :title="t('c_elections.ranked.closed_title', 'The ranked window is not open.')">
            <template v-if="race.phase === 'approval'">
                {{ t('c_elections.ranked.closed_approval', 'The approval phase is still under way. Finalists lock at the cutoff, then the ranked window opens.') }}
                <Link :href="`/elections/${race.election_id}/open-ballot`">{{ t('c_elections.ranked.browse_open', 'Browse the open ballot') }}</Link>.
            </template>
            <template v-else>
                {{ t('c_elections.ranked.closed_voting', 'Voting has closed for this race.') }}
                <Link :href="`/elections/${race.election_id}/results`">{{ t('c_elections.ranked.watch_count', 'Watch the count') }}</Link>.
            </template>
        </Banner>

        <!-- ======================================= committed just now ==== -->
        <FrameCard v-if="committedNow" data-rb="receipt" tabindex="-1" :title="t('c_elections.ranked.committed_title', 'Ballot committed')">
            <p>{{ t('c_elections.ranked.committed_body', 'Keep your receipt hash to verify your ballot was tabulated. The lookup is anonymized.') }}</p>
            <BallotReceipt :hash="receiptHash" :results-href="`/elections/${race.election_id}/results`" />
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_custody') }}</p>
        </FrameCard>

        <!-- ======================================= already voted ========= -->
        <FrameCard v-if="votedEarlier" :title="t('c_elections.ranked.voted_title', 'Your ballot is in the count')">
            <p><CivicChip tone="ok" icon="check-circle">{{ t('c_elections.ranked.committed_at', 'Ballot committed') }} · {{ fmt(alreadyVoted.committed_at) }}</CivicChip></p>
            <p class="frame-card-foot">{{ t('c_elections.ranked.voted_body', 'Your ballot is in the count. Your receipt hash was shown once at commit. It cannot be re-issued by you or by anyone.') }}</p>
            <h3 class="frame-card-foot">{{ t('c_elections.ranked.verify_title', 'Verify a receipt') }}</h3>
            <Field :label="t('c_elections.ranked.verify_label', 'Paste a receipt hash')" :hint="t('c_elections.ranked.verify_hint', 'Anonymized lookup. Anyone may check any hash against the public count record.')" :error="null">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="checkHash" class="field-input" data-no-i18n autocomplete="off" spellcheck="false" :aria-describedby="describedBy" @keydown.enter.prevent="runReceiptCheck" />
                </template>
            </Field>
            <div class="civ-actions">
                <Btn variant="secondary" :disabled="checkBusy || !checkHash.trim()" @click="runReceiptCheck">
                    {{ checkBusy ? t('c_elections.ranked.checking', 'Checking…') : t('c_elections.ranked.check_receipt', 'Check receipt') }}
                </Btn>
                <span v-if="checkLine" class="civ-note" role="status" data-no-i18n>{{ checkLine }}</span>
            </div>
        </FrameCard>

        <!-- ======================================= the ballot area ======= -->
        <div v-if="showBallotArea" id="ballot-area" class="civ-split" data-voice-sealed>
            <FrameCard :title="t('c_elections.ranked.finalists_title', 'Finalists')">
                <p class="civ-note">{{ t('c_civic_frame.rb_finalists_note', { n: race.finalist_count }) }}</p>
                <ul class="frame-list">
                    <li v-for="entry in finalists" :key="entry.candidacy_id" class="frame-row">
                        <span class="frame-row-main">
                            <Link class="frame-row-t" :href="entry.profile_href" :title="t('c_elections.ranked.profile_title', '{name}: open public profile', { named: { name: entry.name } })">{{ entry.name }}</Link>
                            <span v-if="rankIndex(entry.candidacy_id) >= 0" class="frame-row-s">{{ t('c_elections.ranked.ranked_hash', 'ranked #{n}', { named: { n: rankIndex(entry.candidacy_id) + 1 } }) }}</span>
                        </span>
                        <CivicChip v-if="rankedIds.has(entry.candidacy_id)" tone="ok" icon="check">{{ t('c_civic_frame.rb_in_ranking') }}</CivicChip>
                        <Btn v-else variant="secondary" size="sm" data-rb="add" :aria-label="t('c_elections.ranked.add_btn', 'Add') + ': ' + entry.name" @click="addFinalist(entry)">{{ t('c_elections.ranked.add_btn', 'Add') }}</Btn>
                    </li>
                </ul>
                <h3 class="frame-card-foot">{{ t('c_elections.ranked.writein_title', 'Write-in') }}</h3>
                <p class="civ-note">{{ t('c_elections.ranked.writein_body', 'Any validated candidate may be written in, finalist or not. {n} validated non-finalists remain write-in eligible in this race.', { named: { n: writeInsAvailable } }) }}</p>
                <Field :label="t('c_elections.ranked.writein_label', 'Write in a validated candidate')" :hint="t('c_elections.ranked.writein_hint', 'Search by name. Write-ins are search-driven, never enumerated.')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="writeInQuery" class="field-input" data-rb="writein" autocomplete="off" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <p v-if="searching" class="civ-note" role="status">{{ t('c_elections.ranked.searching', 'Searching…') }}</p>
                <template v-else-if="writeInQuery.trim().length >= 2">
                    <ul v-if="writeInResults.length" class="frame-list">
                        <li v-for="match in writeInResults" :key="match.candidacy_id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ match.name }}</span></span>
                            <Btn variant="secondary" size="sm" data-rb="add-writein" :aria-label="t('c_elections.ranked.add_writein', 'Add write-in') + ': ' + match.name" @click="addWriteIn(match)">{{ t('c_elections.ranked.add_writein', 'Add write-in') }}</Btn>
                        </li>
                    </ul>
                    <p v-else class="civ-note">{{ t('c_elections.ranked.no_match', 'No validated candidates match your search.') }}</p>
                </template>
            </FrameCard>

            <FrameCard :title="t('c_elections.ranked.your_ranking', 'Your ranking')">
                <p class="civ-note">{{ t('c_elections.ranked.ranked_count', '{n} ranked', { named: { n: ranking.length } }) }} · {{ guidance }}</p>
                <RankList v-model="ranking" :seats="race.seats" />
                <div class="civ-actions frame-card-foot">
                    <Btn variant="primary" data-rb="review" :disabled="ranking.length === 0" @click="review">{{ t('c_elections.ranked.review_btn', 'Review ballot') }}</Btn>
                    <Btn variant="ghost" :disabled="ranking.length === 0" @click="clearRanking">{{ t('c_elections.ranked.clear_btn', 'Clear') }}</Btn>
                </div>
            </FrameCard>
        </div>

        <!-- ======================================= review & commit ======= -->
        <div v-if="showBallotArea && reviewing" ref="reviewCard" data-rb="review-card" tabindex="-1" class="rb-review-card" data-voice-sealed>
            <FrameCard :title="t('c_elections.ranked.review_title', 'Review and commit')">
                <ol class="rb-review">
                    <li v-for="entry in ranking" :key="entry.id">
                        {{ entry.name }}<template v-if="entry.write_in"> {{ t('c_elections.ranked.writein_tag', '(write-in)') }}</template>
                    </li>
                </ol>
                <p class="civ-note frame-card-foot">{{ t('c_elections.ranked.commit_body', 'Committing encrypts your ballot and separates it cryptographically from your identity. You will receive a receipt hash for self-audit. Nobody can connect it back to you.') }}</p>
                <Banner v-if="windowClosed" tone="warning" role="status" icon="clock">{{ t('c_civic_frame.rb_window_closed') }}</Banner>
                <div class="civ-actions frame-card-foot">
                    <Btn variant="gold" :disabled="committing || windowClosed" @click="commit">
                        {{ committing ? t('c_elections.ranked.committing', 'Committing…') : t('c_elections.ranked.commit_btn', 'Commit ballot') }}
                    </Btn>
                    <Btn variant="ghost" @click="keepEditing">{{ t('c_elections.ranked.keep_editing', 'Keep editing') }}</Btn>
                </div>
            </FrameCard>
        </div>

        <!-- Lane GF4: cast this ballot with a guide, or practise it on a sample first. -->
        <FlowLaunchCards surface="elections.ranked-ballot" />

        <!-- ======================================= referendum question === -->
        <FrameCard v-if="referendum" :title="t('c_elections.ranked.ref_title', 'Referendum question on this ballot')">
            <p class="frame-row-t">{{ referendum.text }}</p>
            <details v-if="referendum.law_text" class="frame-card-foot">
                <summary>{{ t('c_civic_frame.rb_ref_law') }}</summary>
                <p class="rb-law">{{ referendum.law_text }}</p>
            </details>
            <!-- Lane GF9: vote on this question with a guide, or practise it on a sample first. -->
            <FlowLaunchCards surface="elections.ranked-ballot.referendum" :subject="'referendum:' + referendum.id" :level="4" />
            <p v-if="referendumVoted" class="frame-card-foot"><CivicChip tone="ok" icon="check-circle">{{ t('c_civic_frame.rb_ref_voted') }}</CivicChip></p>
            <p v-else-if="isRanked && ownPhone" class="civ-note frame-card-foot" data-own-phone-note>{{ t('c_frame.own_phone_above') }}</p>
            <form v-else-if="isRanked" class="civ-form frame-card-foot" @submit.prevent="commitReferendum">
                <fieldset class="rb-choice">
                    <legend>{{ t('c_civic_frame.rb_ref_choose') }}</legend>
                    <label><input v-model="refChoice" type="radio" name="ref-choice" value="yes" /> {{ t('c_civic_frame.rb_ref_yes') }}</label>
                    <label><input v-model="refChoice" type="radio" name="ref-choice" value="no" /> {{ t('c_civic_frame.rb_ref_no') }}</label>
                </fieldset>
                <p class="civ-note">{{ t('c_civic_frame.rb_ref_secret') }}</p>
                <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="!refChoice || refBusy">{{ refBusy ? t('c_elections.ranked.committing', 'Committing…') : t('c_civic_frame.rb_ref_commit') }}</Btn></div>
            </form>
            <p v-else class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_ref_closed') }}</p>
        </FrameCard>

        <!-- ======================================= live aggregate ======== -->
        <FrameCard v-if="liveAggregate" class="civ-tv-skip" :title="t('c_elections.ranked.live_title', 'Live aggregate: if the window closed now')">
            <p class="civ-note">{{ t('c_elections.ranked.live_body', 'Standings stay visible through the ranked window: first preferences counted so far, as if the window closed this minute.') }}</p>
            <p class="civ-note">{{ t('c_elections.ranked.live_agg_note', '{ballots} ballot so far · Droop quota if closed now: {quota} | {ballots} ballots so far · Droop quota if closed now: {quota}', { named: { ballots: localeFmt.number(liveAggregate.ballotsSoFar), count: localeFmt.number(liveAggregate.ballotsSoFar), quota: localeFmt.number(liveAggregate.quotaIfClosedNow) } }) }}</p>
            <p v-if="liveAggregate.asOf" class="civ-note">{{ t('c_elections.ranked.live_hold', 'Counted on {date}. This preview changes once a day, and only when at least {step} new ballot is in. A smaller step could show how one person voted. | Counted on {date}. This preview changes once a day, and only when at least {step} new ballots are in. A smaller step could show how one person voted.', { named: { date: fmtDay(liveAggregate.asOf), step: localeFmt.number(liveAggregate.step), count: localeFmt.number(liveAggregate.step) } }) }}</p>
            <StvBar v-for="[name, votes] in liveAggregate.top" :key="name" :name="name" :votes="votes" :quota="liveAggregate.quotaIfClosedNow" :scale="aggScale"
                    :elected="votes >= liveAggregate.quotaIfClosedNow" :quota-title="t('c_elections.ranked.quota_title', 'Quota if closed now')" />
            <p v-if="liveAggregate.remainderNote" class="civ-note frame-card-foot">{{ liveAggregate.remainderNote }}</p>
            <p class="civ-note frame-card-foot">{{ t('c_civic_frame.rb_projection') }} <Link :href="`/elections/${race.election_id}/results`">{{ t('c_elections.ranked.proj_link', 'results page') }}</Link></p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.rb-review-card:focus-visible, [data-rb="receipt"]:focus-visible { outline: 2px solid var(--gov-focus); outline-offset: 2px; }
.rb-review { margin: 0; padding-inline-start: var(--space-6); display: grid; gap: var(--space-1); font-weight: 600; }
.rb-choice { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-4); }
.rb-choice legend { font-weight: 600; margin-block-end: var(--space-2); }
.rb-choice label { display: inline-flex; align-items: center; gap: var(--space-2); min-block-size: var(--frame-target, 2.75rem); }
.rb-law { white-space: pre-wrap; margin: var(--space-2) 0 0; }
</style>
