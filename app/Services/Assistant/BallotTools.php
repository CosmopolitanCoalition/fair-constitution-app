<?php

namespace App\Services\Assistant;

use App\Domain\Ballots\BallotReceiptHolder;
use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Handlers\BallotSubmission;
use App\Domain\Forms\Support\RaceFootprint;
use App\Http\Controllers\Elections\ApprovalController;
use App\Http\Controllers\Elections\ElectionController;
use App\Models\BallotEnvelope;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Candidacy;
use App\Models\ChamberVote;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Organization;
use App\Models\ReferendumQuestion;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Civic\BoardFlow;
use App\Support\CommunityMode;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * W-0602 - the ballot path of the assistant (operator ruling 2026-12-13).
 *
 * The assistant may carry the person's choices to the ballot. It is as if the person talks to
 * themselves: nothing about the choices is kept outside the person's own space.
 *
 * Four tools:
 *   blt_cast_ballot      the ranked ballot of a race that is open to the person (form F-IND-007)
 *   blt_ballot_approve   approvals on the open ballot, the first phase of an election
 *   blt_referendum_vote  the yes or no ballot of a referendum question that is open to the person
 *                        (form F-IND-008). Operator ruling 2026-12-19, rubric `voice-ballot-kinds`:
 *                        the assistant carries a referendum ballot as it carries an election
 *                        ballot, once the person confirms, and it reads only what the person
 *                        may read. The card, the seal and the cast path are the same.
 *   blt_board_chair_vote the ranked ballot for the chair of a board the person sits on (form
 *                        F-ORG-010, work row W-0911). The card, the seal and the one cast are the
 *                        same. One thing differs, and the tool and the card say it: a board vote is
 *                        public, so the ranking is published with the person's name after the cast.
 *
 * What a tool call does. It finds the race that is open to the person, reads the names the person
 * said, and makes a ballot card. The card is one approval request (Approvals). The choices are
 * kept on it only as a seal (BallotSeal). The title and the detail of the request name the race
 * and never a candidate. Nothing is cast by the tool call.
 *
 * What the card does. The person's own signed-in screen opens the seal and shows the race and
 * every choice in order. The person can change the order on the card. When the person approves,
 * the seal is destroyed first, and then the ballot is cast once, as the person:
 *   - a ranked ballot through ConstitutionalEngine::file('F-IND-007'), the call the ballot page makes;
 *   - an approval through the gate and the service the open ballot page uses;
 *   - a referendum ballot through ConstitutionalEngine::file('F-IND-008'), the call the ballot page makes;
 *   - a board chair ballot through ConstitutionalEngine::file('F-ORG-010'), the call the board page makes.
 * Every gate of that path decides: the role, the window, the footprint, one ballot a race.
 * This class writes no ballot table and no form table.
 *
 * Where the choices are: in memory for the request, and in the seal while the card waits.
 * They are not written to the conversation, the memory store, the change feed, the drafts, the
 * continue record, a log line, a job or an audit entry. The answer after casting says only that
 * the ballot was cast.
 */
class BallotTools
{
    public const CAST = 'blt_cast_ballot';

    public const APPROVE = 'blt_ballot_approve';

    public const REFERENDUM = 'blt_referendum_vote';

    /** What is said after a referendum ballot is cast. It names no choice. */
    public const REFERENDUM_DONE = 'Your referendum ballot was cast.';

    public const BOARD_CHAIR = 'blt_board_chair_vote';

    /** What is said after a board chair ballot is cast. It names no person. */
    public const BOARD_CHAIR_DONE = 'Your board chair ballot was cast. A board vote is public, so your ranking is now on the public record.';

    /** What the tool says before the cast, because this ballot is not a secret one. */
    public const BOARD_CHAIR_PUBLIC = 'A board vote is public. Your ranking is published with your name after you approve it.';

    /** The most boards looked at for one person. */
    private const BOARD_CAP = 6;

    /** The most open questions read for one person. */
    private const QUESTION_CAP = 6;

    /** What is said after a ranked ballot is cast. It names no candidate. */
    public const CAST_DONE = 'Your ballot was cast.';

    /** What is said after approvals are recorded. It names no candidate. */
    public const APPROVE_DONE = 'Your approvals were recorded. You can take one back on the open ballot page until the cutoff.';

    /** What is said when a card was approved somewhere that does not show the choices. */
    public const ELSEWHERE = 'A ballot is approved only on its own card, where every choice shows. Nothing was cast. Say your choices again.';

    /**
     * Lane N1 (operator, 2026-12-19: "the assistant would just be able to bring up your ballot"): the person's
     * own ballot page for each tool, the page used by hand. An election ballot and a referendum ballot are on
     * the same page. Every answer of a ballot tool names it, and the reply carries it as "page".
     */
    public const PAGES = [
        self::CAST => ['title' => 'Your ballot', 'link' => '/elections/ranked-ballot'],
        self::APPROVE => ['title' => 'The open ballot', 'link' => '/elections/open-ballot'],
        self::REFERENDUM => ['title' => 'Your ballot', 'link' => '/elections/ranked-ballot'],
        self::BOARD_CHAIR => ['title' => 'Board chair vote', 'link' => '/flows/board-chair-vote'],
    ];

    /** The words that start the same act by voice with no screen: the guide ranks, reads back in private and takes the spoken yes. */
    public const BY_VOICE = [
        self::CAST => 'By voice with no screen, say: start the ballot guide.',
        self::REFERENDUM => 'By voice with no screen, say: start the referendum guide.',
        self::BOARD_CHAIR => 'By voice with no screen, say: start the board chair vote guide.',
    ];

    /** How long a ballot card waits, in minutes. After that its seal is destroyed. */
    private const MINUTES = 10;

    /** The most places read for one person, the most elections looked at and the most candidates read for one race. */
    private const PLACE_CAP = 32;

    private const ELECTION_CAP = 6;

    private const CANDIDATE_CAP = 300;

    /** Words of a request that are never read as a part of a name. */
    private const NOT_A_NAME = 'ballot_not_a_name';

    public function __construct(
        private readonly Approvals $approvals,
        private readonly ConstitutionalEngine $engine,
        private readonly BallotReceiptHolder $receipts,
        private readonly ApprovalService $openBallot,
    ) {}

    /**
     * One tool call. It makes a ballot card and casts nothing.
     *
     * @param  array<string, mixed>  $args  text: the person's own words. race: the name of a race. ranking or candidates: names in order.
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (! BallotSeal::ready()) {
            return self::say(__('This box needs a database update before the assistant can carry a ballot.'));
        }
        BallotSeal::sweep($userId);
        if (array_key_exists('card', $args)) {
            // A yes given on a card that shows no choices reaches here. Its seal is already destroyed.
            return self::say(__(self::ELSEWHERE));
        }
        if ($toolId === self::REFERENDUM) {
            return $this->runReferendum($userId, $args);
        }
        if ($toolId === self::BOARD_CHAIR) {
            return $this->runBoardChair($userId, $args);
        }
        $cast = $toolId === self::CAST;
        $text = is_string($args['text'] ?? null) ? $args['text'] : '';
        $races = $this->openRaces($userId, $cast ? Election::STATUS_RANKED_OPEN : Election::STATUS_APPROVAL_OPEN);
        if ($races === []) {
            return self::say($cast ? __('No race is open for your ranked ballot right now.') : __('No open ballot takes approvals from you right now.'));
        }
        $race = self::pickRace($races, is_string($args['race'] ?? null) ? $args['race'] : '', $text);
        if ($race === null) {
            return self::say(__("More than one race is open to you. Say which one:\n:value", ['value' => implode("\n", array_map(fn ($r) => '- '.$r['label'], $races))]));
        }
        if ($cast && BallotEnvelope::query()->where('race_id', (string) $race['race']->id)->where('user_id', $userId)->where('kind', BallotEnvelope::KIND_RANKED)->exists()) {
            return self::say(__('You already cast your ballot in this race. A ballot is cast once.'));
        }
        $candidates = $this->candidates($race['race'], $toolId);
        [$ids, $missing] = $this->resolve($race['race'], $toolId, $candidates, $args, $text);
        if ($missing !== []) {
            return self::say(__('I did not find these names in this race: :missing. Say each name as it is on the ballot.', ['missing' => ReaderLanguage::list($missing)]));
        }
        if ($ids === []) {
            $names = ReaderLanguage::list(array_slice(array_column($candidates, 'name'), 0, 12));

            // The person asked for the ballot and named no one: the answer opens the person's own ballot page.
            return self::opens($toolId, ($cast ? __('Your ballot for :label is open to you.', ['label' => $race['label']]) : __('The open ballot for :label takes your approvals.', ['label' => $race['label']]))
                .' '.self::pageLine($toolId)
                .($cast ? ' '.__('Or tell me your ranking. For example: cast my ballot, first one name, second another name.') : ' '.__('Or tell me who you approve. For example: on the open ballot approve one name and another name.'))
                .($names !== '' ? ' '.__('In this race: :names.', ['names' => $names]) : ''));
        }
        $this->file($userId, $toolId, $race, $ids);

        return self::opens($toolId, ($cast
            ? __('Your ballot card is ready. It shows the race and your full ranking in order. Check it and approve it there. Nothing is cast until you approve.')
            : __('Your card is ready. It shows the race and everyone you chose. Check it and approve it there. Nothing is recorded until you approve.'))
            .' '.self::pageLine($toolId));
    }

    /** The sentence that names the person's own ballot page, and the words that start the act by voice. */
    public static function pageLine(string $toolId): string
    {
        $page = \App\Support\Words::of(self::PAGES[$toolId] ?? null);
        if ($page === null) {
            return '';
        }

        return trim(__('You can also mark it yourself on your ballot page: :link.', ['link' => $page['link']]).' '.\App\Support\Words::of(self::BY_VOICE[$toolId] ?? ''));
    }

    /**
     * An answer that carries the person's own ballot page. AssistantService passes "page" on with the reply.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    private static function opens(string $toolId, string $text): array
    {
        return ['text' => $text, 'data' => isset(self::PAGES[$toolId]) ? ['page' => \App\Support\Words::of(self::PAGES[$toolId])] : []];
    }

    /**
     * The ballot cards that wait for one person, opened for their own screen. The answer is made
     * for one response and is never stored.
     *
     * @return list<array<string, mixed>>
     */
    public function cards(string $userId): array
    {
        if (! BallotSeal::ready()) {
            return [];
        }
        BallotSeal::sweep($userId);
        $out = [];
        $rows = DB::table('assistant_approvals')->where('user_id', $userId)->whereIn('tool', BallotSeal::TOOLS)->where('status', 'pending')
            ->where('expires_at', '>', now())->orderBy('created_at')->limit(4)->get(['id', 'tool', 'expires_at']);
        foreach ($rows as $row) {
            // W-0763: the seal is in the cache, never in the row. A card whose seal is gone shows nothing.
            $sealed = BallotSeal::held((string) $row->id);
            if ($sealed === null) {
                continue;
            }
            $choices = BallotSeal::open((string) $row->id, $userId, $sealed);
            if ($row->tool === self::REFERENDUM) {
                $question = $choices === null ? null : ReferendumQuestion::query()->find($choices['question_id'] ?? null);
                $choice = (string) ($choices['choice'] ?? '');
                if ($question !== null && in_array($choice, ['yes', 'no'], true)) {
                    $out[] = [
                        'id' => (string) $row->id,
                        'kind' => 'referendum',
                        'race' => ['label' => (string) $question->question, 'seats' => 0],
                        'place' => (string) (DB::table('jurisdictions')->where('id', $question->jurisdiction_id)->value('name') ?? ''),
                        'expires_at' => Carbon::parse((string) $row->expires_at)->toIso8601String(),
                        'choice' => $choice,
                        'choices' => [],
                        'others' => [],
                    ];
                }

                continue;
            }
            if ($row->tool === self::BOARD_CHAIR) {
                $card = $choices === null ? null : $this->boardChairCard($choices);
                if ($card !== null) {
                    $out[] = ['id' => (string) $row->id, 'kind' => 'board_chair', 'expires_at' => Carbon::parse((string) $row->expires_at)->toIso8601String()] + $card;
                }

                continue;
            }
            $race = $choices === null ? null : ElectionRace::query()->find($choices['race_id'] ?? null);
            if ($choices === null || $race === null) {
                continue;
            }
            $all = $this->candidates($race, (string) $row->tool);
            $names = array_column($all, 'name', 'id');
            $chosen = array_values(array_map('strval', (array) ($choices['choices'] ?? [])));
            // A chosen person outside the first rows of the race is read by id.
            $names += $this->namesOf($race, array_values(array_diff($chosen, array_keys($names))));
            $others = [];
            foreach ($all as $c) {
                if (! in_array($c['id'], $chosen, true) && count($others) < 40) {
                    $others[] = ['id' => $c['id'], 'name' => $c['name']];
                }
            }
            $out[] = [
                'id' => (string) $row->id,
                'kind' => $row->tool === self::CAST ? 'ranked' : 'approval',
                'race' => ['label' => ElectionController::raceLabel($race), 'seats' => (int) $race->seats],
                'expires_at' => Carbon::parse((string) $row->expires_at)->toIso8601String(),
                'choices' => array_map(fn ($id) => ['id' => $id, 'name' => (string) ($names[$id] ?? '')], $chosen),
                'others' => $others,
            ];
        }

        return $out;
    }

    /**
     * The person approves a ballot card on their own screen. The seal is destroyed, then the ballot
     * is cast once through the path the page uses. $picked is the order the person set on the card,
     * when they changed it.
     *
     * $choice is the yes or no the person set on a referendum card, when they changed it.
     *
     * @param  list<string>|null  $picked
     * @return array{ok: bool, waiting: bool, text: string, receipt: ?array{hash: string}}
     */
    public function approve(User $user, string $cardId, ?array $picked = null, ?string $choice = null): array
    {
        $userId = (string) $user->getKey();
        $none = ['ok' => false, 'waiting' => false, 'text' => __('That ballot card is no longer waiting. Say your choices again.'), 'receipt' => null];
        if (! BallotSeal::ready()) {
            return $none;
        }
        // The card is taken and its seal destroyed in one step. A second yes finds nothing to take.
        $card = DB::transaction(function () use ($userId, $cardId) {
            $row = DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->whereIn('tool', BallotSeal::TOOLS)
                ->where('status', 'pending')->where('expires_at', '>', now())->lockForUpdate()->first(['id', 'tool']);
            if ($row === null || BallotSeal::held($cardId) === null) {
                return null;
            }
            $taken = DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->where('status', 'pending')
                ->update(['status' => 'approved', 'decided_via' => 'screen', 'decided_at' => now(), 'sealed' => null, 'result' => '', 'updated_at' => now()]);

            return $taken === 1 ? $row : null;
        });
        if ($card === null) {
            BallotSeal::sweep($userId);

            return $none;
        }
        // The seal leaves the cache as it is taken. A second yes finds nothing to open.
        $sealed = BallotSeal::take($cardId);
        $choices = BallotSeal::open($cardId, $userId, $sealed);
        $sealed = null;
        $receipt = null;
        $ok = false;
        if ($choices === null) {
            $text = __('Nothing was cast. The card could not be opened. Say your choices again.');
        } else {
            $ids = array_values(array_map('strval', $picked ?? (array) ($choices['choices'] ?? [])));
            try {
                if ($card->tool === self::REFERENDUM) {
                    [$ok, $text, $receipt] = $this->castReferendum($user, (string) ($choices['question_id'] ?? ''), $choice ?? (string) ($choices['choice'] ?? ''));
                } elseif ($card->tool === self::BOARD_CHAIR) {
                    [$ok, $text] = $this->castBoardChair($user, $choices, $ids);
                } elseif ($card->tool === self::CAST) {
                    [$ok, $text, $receipt] = $this->castRanked($user, (string) ($choices['race_id'] ?? ''), $ids);
                } else {
                    [$ok, $text] = $this->castApprovals($user, (string) ($choices['election_id'] ?? ''), $ids);
                }
            } catch (ConstitutionalViolation $no) {
                $text = __('Nothing was cast.').' '.self::safe(\App\Support\MarkedText::of($no->getMessage()));
            } catch (\Throwable $e) {
                // Only the kind of failure is logged. The message of a failure can hold values of the request.
                Log::warning('A ballot card could not be cast.', ['error' => $e::class]);
                $text = __('Nothing was cast. Something went wrong on this box. Use the ballot page.');
            }
        }
        DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->update(['result' => mb_substr($text, 0, 4000), 'updated_at' => now()]);
        // The answer joins the person's one conversation. It names no candidate.
        rescue(fn () => app(OneConversation::class)->noteRan($userId, $text, (string) $card->tool), null, false);

        return ['ok' => $ok, 'waiting' => true, 'text' => $text, 'receipt' => $receipt];
    }

    /** The person refuses a ballot card. Its seal is destroyed. True when a waiting card was refused. */
    public function refuse(string $userId, string $cardId): bool
    {
        if (! BallotSeal::ready()) {
            return false;
        }
        $refused = DB::table('assistant_approvals')->where('id', $cardId)->where('user_id', $userId)->whereIn('tool', BallotSeal::TOOLS)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_via' => 'screen', 'decided_at' => now(), 'sealed' => null, 'updated_at' => now()]) === 1;
        if ($refused) {
            BallotSeal::forget($cardId);
        }
        BallotSeal::sweep($userId);

        return $refused;
    }

    /**
     * The people of a list in the order their names appear in the words. A full name is matched
     * first. A single word of a name counts when no other person on the list has that word.
     *
     * @param  list<array{id: string, name: string}>  $candidates
     * @return list<string>  ids, in the order of the words
     */
    public static function inOrder(string $text, array $candidates): array
    {
        // A space beside a letter of a script that writes none is no part of a name.
        $hay = \App\Services\Flows\Spoken\SpokenScript::tight(self::plain($text));
        usort($candidates, fn ($a, $b) => strlen(self::plain((string) $b['name'])) <=> strlen(self::plain((string) $a['name'])));
        $shared = [];
        foreach ($candidates as $c) {
            foreach (array_unique(explode(' ', self::plain((string) $c['name']))) as $word) {
                $shared[$word] = ($shared[$word] ?? 0) + 1;
            }
        }
        $at = [];
        // Full names, the longest first. A matched name is blanked, so a shorter name inside it does not match too.
        foreach ($candidates as $c) {
            $full = \App\Services\Flows\Spoken\SpokenScript::tight(self::plain((string) $c['name']));
            if ($full !== '' && ($pos = CommandWords::foundAt($full, $hay)) !== null) {
                $at[(string) $c['id']] = $pos;
                $hay = substr_replace($hay, str_repeat('#', strlen($full)), $pos, strlen($full));
            }
        }
        foreach ($candidates as $c) {
            if (isset($at[(string) $c['id']])) {
                continue;
            }
            $first = null;
            foreach (explode(' ', self::plain((string) $c['name'])) as $word) {
                if (strlen($word) < 3 || ($shared[$word] ?? 0) !== 1 || CommandWords::current()->isEither(self::NOT_A_NAME, $word)) {
                    continue;
                }
                $pos = CommandWords::foundAt($word, $hay);
                if ($pos !== null && ($first === null || $pos < $first)) {
                    $first = $pos;
                }
            }
            if ($first !== null) {
                $at[(string) $c['id']] = $first;
            }
        }
        asort($at, SORT_NUMERIC);

        return array_map('strval', array_keys($at));
    }

    /**
     * Work row W-0962: the race of an election the open ballot page shows the person, with the people
     * the person may approve there. Null when the person takes part in no race of the election.
     *
     * @return array{race_id: string, people: list<array{id: string, name: string}>}|null
     */
    public function approvablePeople(string $userId, string $electionId): ?array
    {
        $best = RaceFootprint::bestRaceForUser($userId, $electionId);
        $race = $best === null ? null : ElectionRace::query()->find((string) $best->race_id);
        if ($race === null || (string) $race->election_id !== $electionId) {
            return null;
        }

        return ['race_id' => (string) $race->id, 'people' => $this->candidates($race, self::APPROVE)];
    }

    /** A failure message with every id taken out, so a result never holds a part of a ballot. */
    public static function safe(string $message): string
    {
        $message = (string) preg_replace('/offending ids:.*$/is', '', $message);
        $message = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '', $message);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $message)), 0, 300);
    }

    /**
     * The races open to the person in one phase: one race for each election, the race the ballot
     * page shows them. The read starts from the person's own places.
     *
     * @return list<array{election: Election, race: ElectionRace, label: string, place: string}>
     */
    private function openRaces(string $userId, string $status): array
    {
        $places = DB::table('residency_confirmations')->where('user_id', $userId)->where('is_active', true)->limit(self::PLACE_CAP)
            ->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->all();
        if ($places === []) {
            return [];
        }
        $out = [];
        foreach (Election::query()->whereIn('jurisdiction_id', $places)->where('status', $status)->orderBy('id')->limit(self::ELECTION_CAP)->get() as $election) {
            $best = RaceFootprint::bestRaceForUser($userId, (string) $election->id);
            $race = $best === null ? null : ElectionRace::query()->find((string) $best->race_id);
            // A board race of an organization has its own electorate. The page is the way to that ballot.
            if ($race === null || ($race->electorate_type ?? ElectionRace::ELECTORATE_RESIDENTS) !== ElectionRace::ELECTORATE_RESIDENTS) {
                continue;
            }
            $out[] = ['election' => $election, 'race' => $race, 'label' => ElectionController::raceLabel($race), 'place' => (string) ($race->jurisdiction?->name ?? '')];
        }

        return $out;
    }

    /**
     * The race the person means. One open race needs no name. With more, the name of the race or
     * of its place must be in the words.
     *
     * @param  list<array{election: Election, race: ElectionRace, label: string, place: string}>  $races
     * @return array{election: Election, race: ElectionRace, label: string, place: string}|null
     */
    private static function pickRace(array $races, string $named, string $text): ?array
    {
        if (count($races) === 1) {
            return $races[0];
        }
        $hay = ' '.self::plain($named.' '.$text).' ';
        $hits = [];
        foreach ($races as $r) {
            foreach ([self::plain($r['label']), self::plain($r['place'])] as $needle) {
                if ($needle !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($hay, $needle)) {
                    $hits[] = $r;
                    break;
                }
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The people of one race the person may choose: finalists first, then the others the ballot
     * path accepts. The read is held to one race and a fixed number of rows.
     *
     * @return list<array{id: string, name: string}>
     */
    private function candidates(ElectionRace $race, string $toolId): array
    {
        return $this->people($race, $toolId)
            ->orderByRaw('case when c.status = ? then 0 else 1 end', [Candidacy::STATUS_FINALIST])->orderBy('c.validated_at')->orderBy('c.id')
            ->limit(self::CANDIDATE_CAP)->get(['c.id', 'u.name', 'u.display_name'])
            ->map(fn ($row) => ['id' => (string) $row->id, 'name' => (string) ($row->display_name ?: $row->name)])->all();
    }

    /**
     * The names of chosen people of one race, by id.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function namesOf(ElectionRace $race, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->people($race, null)->whereIn('c.id', array_slice($ids, 0, self::CANDIDATE_CAP))->get(['c.id', 'u.name', 'u.display_name']) as $row) {
            $out[(string) $row->id] = (string) ($row->display_name ?: $row->name);
        }

        return $out;
    }

    /** The candidacies of one race with the person behind each. With a tool, only the statuses that tool may choose. */
    private function people(ElectionRace $race, ?string $toolId): \Illuminate\Database\Query\Builder
    {
        return CommunityMode::joinedUsers(DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id'), 'u')
            ->where('c.race_id', (string) $race->id)->whereNull('c.deleted_at')
            ->when($toolId !== null, fn ($q) => $q->whereIn('c.status', self::statuses((string) $toolId)));
    }

    /** @return list<string> the candidacy statuses a tool may choose, the same as its page accepts */
    private static function statuses(string $toolId): array
    {
        return $toolId === self::CAST
            ? BallotSubmission::RANKABLE_STATUSES
            : [Candidacy::STATUS_VALIDATED, Candidacy::STATUS_IN_POOL, Candidacy::STATUS_FINALIST];
    }

    /**
     * The chosen ids in order, and the names that matched nobody. A model gives a list of names.
     * The phrase router gives the person's words whole, and the names are found inside them.
     *
     * @param  list<array{id: string, name: string}>  $candidates
     * @param  array<string, mixed>  $args
     * @return array{0: list<string>, 1: list<string>}
     */
    private function resolve(ElectionRace $race, string $toolId, array $candidates, array $args, string $text): array
    {
        $entries = [];
        foreach (['ranking', 'candidates'] as $key) {
            $given = $args[$key] ?? null;
            foreach (is_array($given) ? $given : (is_string($given) ? [$given] : []) as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $entries[] = trim($entry);
                }
            }
        }
        if ($entries === []) {
            return [$text === '' ? [] : self::inOrder($text, $candidates), []];
        }
        $known = array_column($candidates, 'id');
        $ids = [];
        $missing = [];
        foreach (array_slice($entries, 0, self::CANDIDATE_CAP) as $entry) {
            $found = Str::isUuid($entry) && in_array(strtolower($entry), $known, true) ? [strtolower($entry)] : self::inOrder($entry, $candidates);
            if ($found === []) {
                // A person outside the first rows of the race is looked up by name. One match is taken. None, or more than one, is not.
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($entry)).'%';
                $rows = $this->people($race, $toolId)->where(fn ($w) => $w->whereRaw('lower(u.name) like ?', [$like])->orWhereRaw('lower(u.display_name) like ?', [$like]))
                    ->limit(2)->pluck('c.id');
                $found = $rows->count() === 1 ? [(string) $rows[0]] : [];
            }
            if ($found === []) {
                $missing[] = mb_substr($entry, 0, 80);
            }
            foreach ($found as $id) {
                if (! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return [$ids, $missing];
    }

    /**
     * Makes the ballot card: one approval request with the choices under a seal. An earlier card
     * of the same kind is closed first, so one card waits at a time.
     *
     * @param  array{election: Election, race: ElectionRace, label: string, place: string}  $race
     * @param  list<string>  $ids
     */
    private function file(string $userId, string $toolId, array $race, array $ids): string
    {
        $replaced = DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', $toolId)->where('status', 'pending')->pluck('id')->all();
        DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', $toolId)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_via' => 'replaced', 'decided_at' => now(), 'sealed' => null, 'updated_at' => now()]);
        foreach ($replaced as $old) {
            BallotSeal::forget((string) $old);
        }
        // High risk: the room voice does not approve it. The words of the request name the race and no candidate.
        $card = $this->approvals->create($userId, [
            'kind' => 'ballot', 'risk' => 'high', 'minutes' => self::MINUTES, 'tool' => $toolId,
            'title' => mb_substr($toolId === self::CAST ? __('Cast your ballot: :race', ['race' => $race['label']]) : __('Approve on the open ballot:').' '.$race['label'], 0, 200),
            'detail' => __('Your choices are not shown here. Open the assistant on your own signed-in screen. The ballot card there shows every choice in order. Approve it there. A yes given here casts nothing.'),
        ]);
        $id = (string) $card->id;
        DB::table('assistant_approvals')->where('id', $id)->update(['tool' => $toolId, 'tool_args' => json_encode(['card' => $id])]);
        // W-0763: the ranking is sealed in the cache until the card ends, never in a row.
        BallotSeal::keep($id, $userId, ['election_id' => (string) $race['election']->id, 'race_id' => (string) $race['race']->id, 'choices' => array_values($ids)],
            Carbon::parse((string) $card->expires_at));

        return $id;
    }

    /**
     * Casts the ranked ballot as the person, through the call the ballot page makes.
     *
     * @param  list<string>  $ids
     * @return array{0: bool, 1: string, 2: ?array{hash: string}}
     */
    private function castRanked(User $user, string $raceId, array $ids): array
    {
        $race = ElectionRace::query()->find($raceId);
        if ($race === null) {
            return [false, __('Nothing was cast. That race is not on this box any more.'), null];
        }
        $this->receipts->take();
        $this->engine->file('F-IND-007', $user, [
            'race_id' => (string) $race->id,
            'rankings' => $ids,
            'jurisdiction_id' => (string) $race->jurisdiction_id,
        ]);
        // Ruling ballot-receipt-on-card (2026-12-23, W-0758): the screen gets the fingerprint alone, once, as
        // the ballot page does. The secret number would prove the vote to a buyer. It ends with this request.
        $receipt = $this->receipts->take();

        return [true, __(self::CAST_DONE), $receipt === null ? null : ['hash' => $receipt->ballotHash]];
    }

    /**
     * The referendum tool call. It makes a ballot card and casts nothing.
     *
     * @param  array<string, mixed>  $args  text: the person's own words. choice: yes or no. question: words of the question or the name of its place.
     * @return array{text: string, data: array<string, mixed>}
     */
    private function runReferendum(string $userId, array $args): array
    {
        $text = is_string($args['text'] ?? null) ? $args['text'] : '';
        $questions = $this->openQuestions($userId);
        if ($questions === []) {
            return self::say(__('No referendum question is open for your vote right now.'));
        }
        $question = self::pickQuestion($questions, is_string($args['question'] ?? null) ? $args['question'] : '', $text);
        if ($question === null) {
            return self::say(__("More than one question is open to you. Say the place of the one you mean:\n:value", ['value' => implode("\n", array_map(fn ($q) => '- '.$q['place'].': '.$q['text'], $questions))]));
        }
        $choice = self::yesOrNo(is_string($args['choice'] ?? null) ? $args['choice'] : '', $text);
        if ($choice === null) {
            // The person asked for the referendum ballot and gave no choice: the answer opens the person's own ballot page.
            return self::opens(self::REFERENDUM, __('The question is: :text :referendum Or tell me yes or no. For example: vote yes on the referendum.', ['text' => $question['text'], 'referendum' => self::pageLine(self::REFERENDUM)]));
        }
        $replaced = DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', self::REFERENDUM)->where('status', 'pending')->pluck('id')->all();
        DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', self::REFERENDUM)->where('status', 'pending')
            ->update(['status' => 'rejected', 'decided_via' => 'replaced', 'decided_at' => now(), 'sealed' => null, 'updated_at' => now()]);
        foreach ($replaced as $old) {
            BallotSeal::forget((string) $old);
        }
        // High risk: the room voice does not approve it. The words of the request name the place and no choice.
        $card = $this->approvals->create($userId, [
            'kind' => 'ballot', 'risk' => 'high', 'minutes' => self::MINUTES, 'tool' => self::REFERENDUM,
            'title' => mb_substr(__('Cast your referendum ballot: :place', ['place' => $question['place']]), 0, 200),
            'detail' => __('Your choice is not shown here. Open the assistant on your own signed-in screen. The ballot card there shows the question and your choice. Approve it there. A yes given here casts nothing.'),
        ]);
        $id = (string) $card->id;
        DB::table('assistant_approvals')->where('id', $id)->update(['tool' => self::REFERENDUM, 'tool_args' => json_encode(['card' => $id])]);
        // W-0763: the choice is sealed in the cache until the card ends, never in a row.
        BallotSeal::keep($id, $userId, ['question_id' => $question['id'], 'choice' => $choice], Carbon::parse((string) $card->expires_at));

        return self::opens(self::REFERENDUM, __('Your referendum card is ready. It shows the question and your choice. Check it and approve it there. Nothing is cast until you approve.').' '.self::pageLine(self::REFERENDUM));
    }

    /**
     * The referendum questions open to the person: on a ballot whose vote is open, in a place the
     * person is associated with (the election owner's rows: the home and every place around it),
     * with no ballot of the person yet. The read starts from the person's own places.
     *
     * @return list<array{id: string, text: string, place: string}>
     */
    private function openQuestions(string $userId): array
    {
        $voted = BallotEnvelope::query()->where('user_id', $userId)->where('kind', BallotEnvelope::KIND_REFERENDUM)
            ->whereNotNull('referendum_question_id')->pluck('referendum_question_id')->map(fn ($id) => (string) $id)->all();
        $rows = DB::table('referendum_questions as q')->join('elections as e', 'e.id', '=', 'q.election_id')
            ->leftJoin('jurisdictions as j', 'j.id', '=', 'q.jurisdiction_id')
            ->where('q.status', ReferendumQuestion::STATUS_SCHEDULED)->where('e.status', Election::STATUS_RANKED_OPEN)
            ->whereNull('q.deleted_at')
            ->whereIn('q.jurisdiction_id', RaceFootprint::associationsOf($userId))
            ->when($voted !== [], fn ($q) => $q->whereNotIn('q.id', $voted))
            ->orderBy('q.created_at')->orderBy('q.id')->limit(self::QUESTION_CAP)->get(['q.id', 'q.question', 'j.name']);

        return $rows->map(fn ($row) => ['id' => (string) $row->id, 'text' => (string) $row->question, 'place' => (string) ($row->name ?? '')])->all();
    }

    /**
     * The question the person means. One open question needs no name. With more, the name of
     * its place must be in the words.
     *
     * @param  list<array{id: string, text: string, place: string}>  $questions
     * @return array{id: string, text: string, place: string}|null
     */
    private static function pickQuestion(array $questions, string $named, string $text): ?array
    {
        if (count($questions) === 1) {
            return $questions[0];
        }
        $hay = ' '.self::plain($named.' '.$text).' ';
        $hits = array_values(array_filter($questions, fn ($q) => self::plain($q['place']) !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($hay, self::plain($q['place']))));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /** Yes or no, from the value a model gave or from the person's words. Null when the words hold neither or both. */
    public static function yesOrNo(string $given, string $text): ?string
    {
        $given = self::plain($given);
        if (in_array($given, ['yes', 'no'], true)) {
            return $given;
        }
        // Only the language of the person is read here: "no" is another word in some languages.
        $words = self::plain($text);
        $yes = CommandWords::current()->holds('referendum_yes', $words);
        $no = CommandWords::current()->holds('referendum_no', $words);

        return $yes === $no ? null : ($yes ? 'yes' : 'no');
    }

    /**
     * Casts the referendum ballot as the person, through the call the ballot page makes.
     *
     * @return array{0: bool, 1: string, 2: ?array{hash: string}}
     */
    private function castReferendum(User $user, string $questionId, string $choice): array
    {
        $question = ReferendumQuestion::query()->find($questionId);
        if ($question === null) {
            return [false, __('Nothing was cast. That question is not on this box any more.'), null];
        }
        $this->receipts->take();
        $this->engine->file('F-IND-008', $user, [
            'question_id' => (string) $question->id,
            'choice' => $choice,
            'jurisdiction_id' => (string) $question->jurisdiction_id,
        ]);
        // Ruling ballot-receipt-on-card (2026-12-23, W-0758): the screen gets the fingerprint alone, once, as
        // the ballot page does. The secret number would prove the vote to a buyer. It ends with this request.
        $receipt = $this->receipts->take();

        return [true, __(self::REFERENDUM_DONE), $receipt === null ? null : ['hash' => $receipt->ballotHash]];
    }

    /**
     * Work row W-0911: the board chair tool call. It makes a ballot card and casts nothing.
     *
     * @param  array<string, mixed>  $args  text: the person's own words. organization: the name of the organization. ranking: names in order.
     * @return array{text: string, data: array<string, mixed>}
     */
    private function runBoardChair(string $userId, array $args): array
    {
        $text = is_string($args['text'] ?? null) ? $args['text'] : '';
        $all = $this->openChairVotes($userId);
        if ($all === []) {
            return self::opens(self::BOARD_CHAIR, __('No board chair ballot is open for a seat of yours right now. A seated member can open one in the board chair guide: :link.', ['link' => self::PAGES[self::BOARD_CHAIR]['link']]));
        }
        $boards = array_values(array_filter($all, fn ($b) => ! $b['cast']));
        if ($boards === []) {
            return self::say(__('You already cast your board chair ballot. A ballot is cast once.'));
        }
        $board = $boards[0];
        if (count($boards) > 1) {
            $hay = ' '.self::plain((is_string($args['organization'] ?? null) ? $args['organization'] : '').' '.$text).' ';
            $hits = array_values(array_filter($boards, fn ($b) => self::plain($b['organization']) !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($hay, self::plain($b['organization']))));
            if (count($hits) !== 1) {
                return self::say(__("More than one board chair ballot is open to you. Say the organization:\n:value", ['value' => implode("\n", array_map(fn ($b) => '- '.$b['organization'], $boards))]));
            }
            $board = $hits[0];
        }
        $members = $this->boardMembers($board['board_id']);
        $given = array_values(array_filter((array) ($args['ranking'] ?? []), fn ($one) => is_string($one) && trim($one) !== ''));
        $ids = $given === [] ? ($text === '' ? [] : self::inOrder($text, $members)) : [];
        $missing = [];
        foreach (array_slice($given, 0, self::CANDIDATE_CAP) as $entry) {
            $found = self::inOrder($entry, $members);
            if ($found === []) {
                $missing[] = mb_substr(trim($entry), 0, 80);
            }
            $ids = array_values(array_unique(array_merge($ids, $found)));
        }
        if ($missing !== []) {
            return self::say(__('I did not find these names on this board: :missing. Say each name as it is on the board.', ['missing' => ReaderLanguage::list($missing)]));
        }
        if ($ids === []) {
            return self::opens(self::BOARD_CHAIR, __('The chair ballot of :organization is open to you. :board_chair_public :board_chair Or tell me your ranking. For example: cast my board chair ballot, first one name, second another name. On this board: :members.', ['organization' => $board['organization'], 'board_chair_public' => __(self::BOARD_CHAIR_PUBLIC), 'board_chair' => self::pageLine(self::BOARD_CHAIR), 'members' => ReaderLanguage::list(array_slice(array_column($members, 'name'), 0, 12))]));
        }
        $this->keep($userId, self::BOARD_CHAIR, __('Cast your board chair ballot: :organization', ['organization' => $board['organization']]),
            __('Your ranking is not shown here. Open the assistant on your own signed-in screen. The ballot card there shows your ranking in order. Approve it there. A yes given here casts nothing.'),
            ['organization_id' => $board['organization_id'], 'board_id' => $board['board_id'], 'seat_id' => $board['seat_id'], 'vote_id' => $board['vote_id'], 'choices' => $ids]);

        return self::opens(self::BOARD_CHAIR, __('Your board chair ballot card is ready. It shows your ranking in order. :board_chair_public Check it and approve it there. Nothing is cast until you approve.', ['board_chair_public' => __(self::BOARD_CHAIR_PUBLIC)]).' '.self::pageLine(self::BOARD_CHAIR));
    }

    /**
     * The chair ballots open now on the boards where the person holds a seat, with the seat that casts.
     * The read starts from the person's own seats.
     *
     * @return list<array{organization_id: string, organization: string, board_id: string, seat_id: string, vote_id: string, cast: bool}>
     */
    private function openChairVotes(string $userId): array
    {
        $rows = DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')->join('organizations as o', fn ($j) => $j->on('o.id', '=', 'b.boardable_id')->on('o.board_id', '=', 'b.id'))
            ->join('chamber_votes as v', 'v.body_id', '=', 'b.id')
            ->where('s.holder_user_id', $userId)->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->where('b.status', '!=', Board::STATUS_DISSOLVED)->where('b.boardable_type', Board::BOARDABLE_ORGANIZATIONS)->whereNull('b.chair_seat_id')
            ->where('o.status', Organization::STATUS_ACTIVE)->whereNull('o.deleted_at')
            ->where('v.body_type', ChamberVote::BODY_BOARD)->where('v.vote_type', BoardFlow::VOTE_TYPE)->where('v.status', ChamberVote::STATUS_OPEN)
            ->orderBy('o.name')->orderBy('s.id')->orderByDesc('v.opened_at')->limit(self::BOARD_CAP)
            ->get(['o.id as organization_id', 'o.name', 'b.id as board_id', 's.id as seat_id', 'v.id as vote_id']);
        $cast = DB::table('vote_casts')->whereIn('vote_id', $rows->pluck('vote_id'))->whereIn('board_seat_id', $rows->pluck('seat_id'))
            ->get(['vote_id', 'board_seat_id'])->map(fn ($c) => $c->vote_id.':'.$c->board_seat_id)->all();

        return $rows->unique('seat_id')->map(fn ($r) => ['organization_id' => (string) $r->organization_id, 'organization' => (string) $r->name, 'board_id' => (string) $r->board_id,
            'seat_id' => (string) $r->seat_id, 'vote_id' => (string) $r->vote_id, 'cast' => in_array($r->vote_id.':'.$r->seat_id, $cast, true)])->values()->all();
    }

    /** @return list<array{id: string, name: string}> the seated members of one board, by seat */
    private function boardMembers(string $boardId): array
    {
        return DB::table('board_seats as s')->leftJoin('users as u', 'u.id', '=', 's.holder_user_id')
            ->where('s.board_id', $boardId)->where('s.status', BoardSeat::STATUS_SEATED)->whereNull('s.deleted_at')
            ->orderBy('s.seat_class')->orderBy('s.seat_no')->orderBy('s.id')->limit(self::CANDIDATE_CAP)->get(['s.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name)])->all();
    }

    /**
     * What the card of a board chair ballot shows: the board, the ranking and the members not ranked.
     *
     * @param  array<string, mixed>  $choices
     * @return array<string, mixed>|null
     */
    private function boardChairCard(array $choices): ?array
    {
        $name = DB::table('organizations')->where('id', $choices['organization_id'] ?? null)->value('name');
        if ($name === null) {
            return null;
        }
        $members = $this->boardMembers((string) ($choices['board_id'] ?? ''));
        $names = array_column($members, 'name', 'id');
        $chosen = array_values(array_map('strval', (array) ($choices['choices'] ?? [])));

        return [
            'race' => ['label' => (string) $name, 'seats' => 1],
            'choices' => array_map(fn ($id) => ['id' => $id, 'name' => (string) ($names[$id] ?? '')], $chosen),
            'others' => array_values(array_filter($members, fn ($m) => ! in_array($m['id'], $chosen, true))),
        ];
    }

    /**
     * Casts the board chair ballot as the person, through the call the board page makes. The seat and
     * the ballot are those the card was made for, so a ballot replaced in between is refused by the form.
     *
     * @param  array<string, mixed>  $card
     * @param  list<string>  $ids
     * @return array{0: bool, 1: string}
     */
    private function castBoardChair(User $user, array $card, array $ids): array
    {
        $this->engine->file('F-ORG-010', $user, [
            'organization_id' => (string) ($card['organization_id'] ?? ''),
            'action' => 'cast',
            'board_seat_id' => (string) ($card['seat_id'] ?? ''),
            'vote_id' => (string) ($card['vote_id'] ?? ''),
            'rankings' => $ids,
        ]);

        return [true, __(self::BOARD_CHAIR_DONE)];
    }

    /**
     * Makes one ballot card with its choices under a seal. An earlier card of the same tool is closed
     * first, so one card waits at a time.
     *
     * @param  array<string, mixed>  $sealed
     */
    private function keep(string $userId, string $toolId, string $title, string $detail, array $sealed): void
    {
        $waiting = fn () => DB::table('assistant_approvals')->where('user_id', $userId)->where('tool', $toolId)->where('status', 'pending');
        $replaced = $waiting()->pluck('id')->all();
        $waiting()->update(['status' => 'rejected', 'decided_via' => 'replaced', 'decided_at' => now(), 'sealed' => null, 'updated_at' => now()]);
        foreach ($replaced as $old) {
            BallotSeal::forget((string) $old);
        }
        // High risk: the room voice does not approve it. The words of the request hold no choice.
        $card = $this->approvals->create($userId, ['kind' => 'ballot', 'risk' => 'high', 'minutes' => self::MINUTES, 'tool' => $toolId,
            'title' => mb_substr($title, 0, 200), 'detail' => $detail]);
        $id = (string) $card->id;
        DB::table('assistant_approvals')->where('id', $id)->update(['tool' => $toolId, 'tool_args' => json_encode(['card' => $id])]);
        BallotSeal::keep($id, $userId, $sealed, Carbon::parse((string) $card->expires_at));
    }

    /**
     * Records the approvals as the person, through the gate and the service the open ballot page uses.
     *
     * @param  list<string>  $ids
     * @return array{0: bool, 1: string}
     */
    private function castApprovals(User $user, string $electionId, array $ids): array
    {
        if ($ids === []) {
            return [false, __('Nothing was recorded. The card held no name.')];
        }
        $done = 0;
        $refused = null;
        foreach ($ids as $id) {
            try {
                $candidacy = Candidacy::query()->where('election_id', $electionId)->find($id);
                if ($candidacy === null) {
                    throw new ConstitutionalViolation(__('One of the people chosen is not in this election.'), 'Art. II §2');
                }
                ApprovalController::assertFootprint($user, $candidacy);
                $this->openBallot->cast($user, $candidacy);
                $done++;
            } catch (ConstitutionalViolation $no) {
                $refused ??= self::safe(\App\Support\MarkedText::of($no->getMessage()));
            }
        }
        if ($refused === null) {
            return [true, __(self::APPROVE_DONE)];
        }

        return [false, ($done > 0 ? __('Some of your approvals were recorded, and some were not.').' ' : __('Nothing was recorded.').' ').$refused];
    }

    /** Lower case words with one space between them. Marks and signs become spaces. */
    private static function plain(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', ' ', mb_strtolower($s))));
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private static function say(string $text): array
    {
        return ['text' => $text, 'data' => []];
    }
}
