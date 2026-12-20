<?php

namespace App\Services\Assistant\Voice;

use App\Models\User;
use App\Services\Assistant\BallotTools;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenCarry;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0962: the words of a ballot said or typed in the assistant drawer while the person's
 * own ballot page is in front.
 *
 * WHICH SCREEN. A ballot is shown only on a person's own signed-in screen: a room display shows the
 * "mark this on your own phone" card instead (App\Support\OwnPhone). The assistant on such a screen
 * is the drawer of the page, so the turn comes from the page itself and the answer goes back to the
 * same page. The caller (AssistantChatController through TypedGuides) runs this only on the person's
 * own screen: never on a shared display, a locked display or a guest session.
 *
 * THE RANKED BALLOT PAGE. "Rank Maria first, then Omar", "rank Omar first", "read my ballot",
 * "cast my ballot". The words go to the one spoken runner (SpokenFlows) and its ranking step, as
 * with no screen. The order is held in the closed token of the turn, as before. This class adds one
 * thing: the answer carries `ballot_page`, the order that waits (the same order a read-back says),
 * and the page puts it in its own ranking list. So after each spoken change the page shows the
 * order.
 *   - The order goes back in the answer of this request only: to the page that sent the words.
 *   - It is written to no table, no cache, no log and no conversation record. The answer text names
 *     no candidate. The tool name of the answer marks the turn as a ballot turn, so the stored
 *     conversation holds the fixed sentence in place of both lines (OneConversation, TurnRedactor).
 *   - "Cast my ballot" moves the guide to its cast step and the page opens its own review card.
 *     A clear spoken yes casts once through the cast step of the guide (FlowActs, form F-IND-007,
 *     the form the Commit button of the page files). A typed yes casts nothing: the person presses
 *     Commit ballot on the page. One ballot a race is the rule of the envelope, whichever way.
 *
 * THE OPEN BALLOT PAGE. "Approve Maria", "clear Maria". The name is found among the people of the
 * race the page shows. The answer carries the mark, and the page marks or clears it through its own
 * switch (the request a tap makes: POST or DELETE /elections/{election}/approvals). The gate of that
 * request decides, as for a tap. Nothing is recorded here.
 *
 * Words that are not the words of a ballot return null: the turn goes on.
 */
final class BallotPageVoice
{
    /** The tool name of an answer of this class. It holds the word "ballot", so the conversation keeps no line of the turn. */
    public const TOOL = 'flw_ballot_page';

    private const FLOW = 'ranked-ballot';

    public function __construct(private readonly SpokenFlows $spoken, private readonly SpokenWords $words, private readonly BallotTools $ballots) {}

    /**
     * One turn of the drawer. Null when the page in front is no ballot page or the words are not for it.
     *
     * @param  array<string, mixed>  $screen  what the drawer sent of its page: path
     * @return array<string, mixed>|null
     */
    public function turn(User $user, string $message, ?string $guide, array $screen, bool $spoken): ?array
    {
        $front = PageVoice::ballotPage((string) ($screen['path'] ?? ''));
        if ($front === null) {
            return null;
        }
        $before = (string) app()->getLocale();
        app()->setLocale(SpokenLexicon::localeOf($user));
        try {
            return $front['page'] === 'open-ballot'
                ? $this->open($user, $message, $front['election'])
                : $this->ranked($user, $message, $guide, $front['election'], $spoken);
        } finally {
            app()->setLocale($before);
        }
    }

    // ------------------------------------------------------------------ the ranked ballot page

    private function ranked(User $user, string $message, ?string $guide, string $election, bool $spoken): ?array
    {
        $uid = (string) $user->getKey();
        $state = SpokenCarry::open($uid, $guide);
        $inRun = is_array($state) && ($state['flow'] ?? null) === self::FLOW && ($state['mode'] ?? null) === 'real';
        if (! $inRun && (SpokenIntents::parse($message)['kind'] ?? null) !== 'ballot') {
            return null;
        }
        if ($inRun && ($state['step'] ?? null) === 'cast' && ! $spoken && SpokenAnswers::actYes($message)) {
            // A typed yes is not a spoken yes. The page shows its review card; Commit ballot is pressed there.
            return $this->reply('typed_ballot_hand', $guide, 'cast', $this->page($election, $state, 'review'));
        }
        PageVoice::ballotHere($uid, $election);
        try {
            $out = $this->spoken->turn($user, $message, $inRun ? $guide : null);
        } finally {
            PageVoice::ballotHere($uid, null);
        }
        if (($out['mode'] ?? 'pass') === 'pass') {
            return null;
        }
        $carry = is_string($out['carry'] ?? null) ? $out['carry'] : null;
        $after = SpokenCarry::open($uid, $carry);
        if (! is_array($after) || ($after['flow'] ?? null) !== self::FLOW) {
            // The guide was left ("stop"). The page keeps what it shows.
            return $this->reply(null, null, null, null, (string) ($out['speech'] ?? ''));
        }
        $step = (string) ($after['step'] ?? '');
        $private = ! empty($out['private']);
        if ($step === 'rank') {
            $page = $this->page($election, $after, 'ranking');
            $held = $inRun ? (array) ($state['pending']['order'] ?? []) : [];
            if ($page['order'] === [] && $held === []) {
                // No order waited and none waits now: the page keeps what the person put in it by hand.
                $page['state'] = 'other';
            }
            // A private turn reads the order back or names what was not understood: the drawer says neither.
            // Words that were not understood take the waiting order off (RankingSpoken), and the page shows that.
            $key = $private ? ($page['order'] !== [] ? 'typed_ballot_shown' : ($held !== [] ? 'typed_ballot_cleared' : 'typed_ballot_again')) : null;

            return $this->reply($key, $carry, $step, $page, (string) ($out['speech'] ?? ''));
        }
        if ($step === 'cast') {
            return $this->reply('typed_ballot_review', $carry, $step, $this->page($election, $after, 'review'));
        }
        // Past the cast step: the ballot was cast in this turn, or the guide is on another step.
        $cast = $inRun && ($state['step'] ?? null) === 'cast';

        return $this->reply($cast ? 'typed_ballot_done' : null, $carry, $step, $this->page($election, $after, $cast ? 'cast' : 'other'),
            $private ? '' : (string) ($out['speech'] ?? ''));
    }

    /**
     * What the page gets: the race of the run and the order that waits in the token.
     *
     * @return array{kind: string, election: string, race: ?string, state: string, order: list<string>}
     */
    private function page(string $election, array $state, string $what): array
    {
        $order = $what === 'review' ? (array) ($state['held']['rankings'] ?? []) : ($what === 'ranking' ? (array) ($state['pending']['order'] ?? []) : []);
        $row = isset($state['run']) ? DB::table(FlowRuns::TABLE)->where('id', (string) $state['run'])->first(['answers']) : null;
        $answers = $row !== null ? FlowRuns::decode($row->answers) : [];
        $race = $answers['which']['race_id'] ?? ($answers['race']['race_id'] ?? null);

        return ['kind' => 'ranked', 'election' => $election, 'race' => is_string($race) ? $race : null, 'state' => $what,
            'order' => array_values(array_map('strval', $order))];
    }

    // ------------------------------------------------------------------ the open ballot page

    private function open(User $user, string $message, string $election): ?array
    {
        $lex = SpokenLexicon::current();
        $mark = $lex->mark($lex->trim(SpokenLexicon::plain($message)));
        if ($mark === null) {
            return null;
        }
        $found = $this->ballots->approvablePeople((string) $user->getKey(), $election);
        $ids = $found === null ? [] : BallotTools::inOrder($mark['name'], $found['people']);
        if ($ids === []) {
            // The words name nobody of this race ("clear filters" is a control of the page): they go on.
            return null;
        }
        $on = $mark['kind'] === 'approve';

        return $this->reply($on ? 'typed_open_marked' : 'typed_open_cleared', null, null, ['kind' => 'open', 'election' => $election,
            'race' => $found['race_id'], 'marks' => array_map(fn (string $id) => ['id' => $id, 'on' => $on], $ids)]);
    }

    // ------------------------------------------------------------------ the answer

    /** @return array<string, mixed> */
    private function reply(?string $key, ?string $guide, ?string $step, ?array $page, string $speech = ''): array
    {
        $text = $key !== null ? $this->words->t(['catalogue' => SpokenWords::SHARED], $key) : $speech;

        return [
            'text' => $text !== '' ? $text : $this->words->t(['catalogue' => SpokenWords::SHARED], 'typed_ballot_quiet'),
            'mode' => 'command', 'tool' => self::TOOL, 'denied' => null,
            // The closed token of the next turn. The conversation record never keeps it.
            'guide' => $guide, 'flow' => $guide !== null ? self::FLOW : null, 'step' => $step, 'finished' => false,
        ] + ($page !== null ? ['ballot_page' => $page] : []);
    }
}
