<?php

namespace App\Services\Flows\Spoken;

use App\Domain\Engine\ConfirmedBy;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Condition;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRefusal;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane F29-W1: the spoken runner of the guided flows. A person with no screen (a car, a kitchen)
 * runs a flow by voice: the assistant says the step, the person answers, the assistant confirms
 * and goes on.
 *
 * ONE RUN, ONE POSITION. The spoken runner works on the same run row as the flow page (flow_runs)
 * through the same owners: FlowRuns keeps the answers and decides Next and Back with FlowPath,
 * FlowActs performs the acts and the reads. So a person may start by voice and finish on a screen,
 * or the reverse; the page follows a run moved by voice (resources/js/flows/follow.js), and
 * "continue the guide" takes up a run moved on a screen.
 *
 * ONE SOURCE OF WORDS. Every sentence comes from the catalogue the page shows (SpokenWords): the
 * step's caption, the option labels, the field labels, the words of the read services, the act's
 * answer. The spoken path's own sentences ("Say next to go on") are the keys spoken_* of c_flow.
 *
 * WHAT IS SAID FOR EACH KIND OF STEP, AND THE ANSWER WANTED
 *   info    the caption, the text and the words of its read service        "next"
 *   choice  the caption and the options with their numbers                  an option by name or number
 *   input   the caption and each field's label, one field at a time         a short free text
 *   check   each question with its options                                  an option by name or number
 *   act     the caption, what will be done, and the question                yes or no
 *   own     its spoken contract (SpokenScreen), or "This step needs a screen."
 * Every step also takes: why (the source note of the step, FlowCitations::source), next, back, repeat, stop, skip, help, "show me" (opens the flow on the
 * paired screen) and "start again". An answer that fits nothing, or more than one thing, is asked
 * again in plain words. It is never guessed (SpokenAnswers).
 *
 * ACTS
 *   practice  the act runs by voice after a spoken yes ("Say yes to do this: Cast my vote."). It is
 *             the same rehearsal as on the page: the same gates, and nothing is saved.
 *   real      rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): any act and its
 *             confirmation may be done by voice alone. The runner reads back what will be filed
 *             (the act and every answer it sends) and asks for a yes. Only a clear yes of the
 *             closed list (SpokenAnswers::actYes) to THAT read-back performs the act: the yes
 *             must come with the token of the turn that read it back, for the same step and the
 *             same pass, inside CONFIRM_SECONDS. A no, silence, "next", "okay" or any other
 *             words file nothing. The same card as before goes to the person's screen through
 *             the approval path of the assistant (Approvals), so a person at a screen approves
 *             there. Both ways perform the act through the one owner of acts (FlowActs), so the
 *             engine path and the record are the same. A filing confirmed by voice carries the
 *             mark `_confirmed_by: voice` (App\Domain\Engine\ConfirmedBy), and its card is
 *             closed as decided by voice. A sealed act (a real ballot) has no card and no mark:
 *             its order is read back in a private turn only, and a clear yes casts it once.
 *
 * PRIVATE STEPS (work row W-0971). A step marked `private` (the vote of a juror) holds an answer the
 * person gives in confidence. Its question takes the answer as a sealed turn: the loop writes down no
 * words. The turn that says the answer back, and the read-back of the act that sends it, are private
 * turns: the loop says them aloud and shows them nowhere. The card of such an act names the act and
 * not the answer, so the vote is in no table but the one of its owner.
 *
 * SEALED VALUES. A ballot's order is never kept by the box: not in the run, not in a table, not
 * in a cache, not in a log, not in the conversation record. It travels in the closed token of the
 * voice loop (SpokenCarry) from the rank step to the cast step and goes to the act request once
 * (FlowActs::sealedValues). An answer that holds it is marked `private`: the loop says it aloud
 * and shows it nowhere. A step that takes it is marked `sealed`: the loop writes down no words.
 *
 * The answer of a turn: mode ('flow', or 'pass' when the words are not for a flow), speech, follow
 * (the microphone stays open for the answer), active, carry (the closed token for the next turn),
 * wants, sealed, private, needs_screen, flow, step, run.
 */
class SpokenFlows
{
    /** The most characters of one spoken answer. */
    public const MAX_SPEECH = 3000;

    /** Seconds a spoken yes counts after the read-back of a real act. After them the act is read back again. */
    public const CONFIRM_SECONDS = 300;

    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly FlowRuns $runs,
        private readonly FlowActs $acts,
        private readonly SpokenWords $words,
    ) {}

    /**
     * The voice key of the box the person speaks to, for this turn ('' for none). A screen in the
     * room of that box is the one a step that needs a screen opens on (SpokenRoom).
     */
    private string $keyId = '';

    /**
     * One spoken turn of a person: the words said and the token of the turn before.
     *
     * Lane F29-W4: the turn is read in the person's language (SpokenLexicon::localeOf): the
     * control words, the words that open a flow, the option labels and every sentence said.
     * $keyId names the box the person speaks to (a room box or a satellite in another room).
     */
    public function turn(User $user, string $message, ?string $carry = null, string $keyId = ''): array
    {
        $before = (string) app()->getLocale();
        $this->keyId = $keyId;
        app()->setLocale(SpokenLexicon::localeOf($user));
        try {
            return $this->turnIn($user, $message, $carry);
        } finally {
            app()->setLocale($before);
            $this->keyId = '';
        }
    }

    private function turnIn(User $user, string $message, ?string $carry): array
    {
        if (! FlowRuns::available()) {
            return $this->pass();
        }
        $uid = (string) $user->getKey();
        $state = SpokenCarry::open($uid, $carry);
        $holder = FlowHolder::person($user);
        $said = trim($message);
        try {
            if ($state !== null && isset($state['pick'])) {
                return $this->pickTurn($user, $holder, $state, $said);
            }
            if ($state === null || ! isset($state['flow'])) {
                return $this->openTurn($user, $holder, $said);
            }

            return $this->stepTurn($user, $holder, $state, $said);
        } catch (FlowRefusal $e) {
            return $this->out($user, $state, null, [$e->getMessage()], ['wants' => 'next']);
        }
    }

    /** The flows a person may run by voice, by id. */
    public function spokenFlows(): array
    {
        return array_filter($this->flows->all(), fn ($def) => SpokenIntents::spoken($def));
    }

    // ------------------------------------------------------------------ outside a flow

    private function openTurn(User $user, FlowHolder $holder, string $said): array
    {
        $intent = SpokenIntents::parse($said);
        if ($intent === null) {
            return $this->pass();
        }
        $none = ['catalogue' => SpokenWords::SHARED];
        if ($intent['kind'] === 'list') {
            $defs = array_filter($this->spokenFlows(), fn ($d) => in_array('practice', (array) ($d['modes'] ?? []), true));
            if ($defs === []) {
                return $this->out($user, null, null, [$this->words->t($none, 'spoken_none')]);
            }
            // Lane GF8: the guides offered to the person now lead the list, each with its reason.
            $reasons = [];
            try {
                foreach (app(\App\Services\Flows\Offers\FlowOffers::class)->for($user) as $o) {
                    if (isset($defs[$o['flow']])) {
                        $reasons[$o['flow']] = (string) $o['reason_text'];
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
            $first = [];
            foreach (array_keys($reasons) as $id) {
                $first[$id] = $defs[$id];
            }
            $defs = $first + $defs;
            $lines = [$this->words->t($none, 'spoken_list')];
            foreach (array_values($defs) as $i => $def) {
                $args = ['n' => $i + 1, 'label' => $this->words->t($def, $def['title'] ?? null)];
                $lines[] = isset($reasons[$def['id']]) && $reasons[$def['id']] !== ''
                    ? $this->words->t($none, 'spoken_option_offer', $args + ['reason' => $reasons[$def['id']]])
                    : $this->words->t($none, 'spoken_option', $args);
            }
            $lines[] = $this->words->t($none, 'spoken_list_how');

            return $this->out($user, ['pick' => array_keys($defs), 'pick_mode' => 'practice'], null, $lines, ['wants' => 'option']);
        }
        if ($intent['kind'] === 'resume') {
            $rows = DB::table(FlowRuns::TABLE)->where('holder', $holder->key)->whereNull('finished_at')->whereNotNull('at')
                // The time is kept in seconds. Of two runs moved in the same second, the real one comes before the practice.
                ->orderByDesc('updated_at')->orderByRaw("case when mode = 'real' then 0 else 1 end")->limit(10)->get();
            foreach ($rows as $row) {
                $def = $this->flows->get((string) $row->flow_id);
                if ($def !== null && SpokenIntents::spoken($def)) {
                    return $this->present($user, $holder, $def, $row, $this->fresh($def, $row), [$this->startLine($def, (string) $row->mode)]);
                }
            }

            return $this->out($user, null, null, [$this->words->t($none, 'spoken_nothing_open')]);
        }
        if ($intent['kind'] === 'act') {
            // Lane N1 (rulings of 2026-12-19): the person asked to vote, to vote on a referendum or to endorse.
            // The guide of that act opens for real: the same logic as the page, by voice.
            $def = $this->spokenFlows()[$intent['flow']] ?? null;

            return $def === null ? $this->pass() : $this->start($user, $holder, $def, 'real');
        }
        if ($intent['kind'] === 'ballot') {
            return $this->ballotTurn($user, $holder, $intent, $said);
        }
        [$kind, $ids] = SpokenIntents::resolve($intent['name'], $this->spokenFlows(), $this->words, ! empty($intent['loose']));
        if ($kind === 'none') {
            // Not the name of a guide: the words go on to the assistant.
            return $this->pass();
        }
        if ($kind === 'many') {
            $lines = [$this->words->t($none, 'spoken_which')];
            foreach ($ids as $i => $id) {
                $def = $this->flows->get($id);
                $lines[] = $this->words->t($none, 'spoken_option', ['n' => $i + 1, 'label' => $this->words->t($def, $def['title'] ?? null)]);
            }

            return $this->out($user, ['pick' => $ids, 'pick_mode' => $intent['mode']], null, $lines, ['wants' => 'option']);
        }

        return $this->start($user, $holder, $this->flows->get($ids[0]), $intent['mode']);
    }

    /**
     * Lane V1 (W-0962): the words of a ballot said outside the guide, with the ballot page in front or
     * with no screen: "rank Maria first", "read my ballot", "cast my ballot". The real ballot guide opens
     * at its ranking step for the race open to the person, and the words are heard there. Nothing new
     * decides or files: the order is held in the closed token, read back in a private turn, and cast by
     * the cast step of the guide on a clear yes (hearAct). With several races open, the election of the
     * ballot page in front names the race; with none in front the guide asks which. With no race open
     * the words go on.
     */
    private function ballotTurn(User $user, FlowHolder $holder, array $intent, string $said): array
    {
        $def = $this->spokenFlows()[(string) $intent['flow']] ?? null;
        $race = $def !== null ? FlowPath::step($def, 'race') : null;
        $rank = $def !== null ? FlowPath::step($def, 'rank') : null;
        $contract = $race !== null ? SpokenScreens::of($race) : null;
        if ($rank === null || $contract === null) {
            return $this->pass();
        }
        $row = $this->runs->row($def, $holder, 'real', '');
        $answer = $contract->ask($this->ctx($def, $row, $holder, $race, $this->fresh($def, $row)))['answer'] ?? null;
        if (! is_array($answer) || ($answer['why'] ?? null) !== 'open') {
            // No race is open to the person now: these are not the words of a ballot. The run stays as it is.
            return $this->pass();
        }
        if ($row->finished_at !== null || FlowRuns::currentActs($row) !== []) {
            // A run that is finished, or that cast in this pass, starts a new pass: its cast step may file again.
            $row = $this->runs->restart($row, $def, $holder);
        }
        $state = $this->fresh($def, $row);
        $row = $this->runs->answer($def, $row, $holder, 'race', $answer);
        if (! isset($answer['race_id'])) {
            $election = \App\Services\Assistant\Voice\PageVoice::ballotInFront((string) $user->getKey());
            $races = FlowPath::step($def, 'which') !== null ? (array) ($this->acts->read($def, $row, $holder, 'which')['races'] ?? []) : [];
            $hit = array_values(array_filter($races, fn ($r) => $election !== null && strtolower((string) ($r['election_id'] ?? '')) === $election));
            if (count($hit) !== 1) {
                return $this->present($user, $holder, $def, $this->runs->moveTo($def, $row, $holder, 'which'), $state, [$this->startLine($def, 'real')]);
            }
            $row = $this->runs->answer($def, $row, $holder, 'which', ['race_id' => $hit[0]['race_id'], 'election_id' => $hit[0]['election_id'], 'jurisdiction_id' => $hit[0]['jurisdiction_id']]);
        }
        $row = $this->runs->moveTo($def, $row, $holder, 'rank');
        $state = ['step' => 'rank', 'pass' => (int) $row->pass] + $state;
        if (($intent['word'] ?? null) !== 'rank') {
            // "Read my ballot" or "cast my ballot" with no order held yet: the ranking step is said.
            return $this->present($user, $holder, $def, $row, $state, []);
        }

        return $this->hearOwn($user, $holder, $def, $row, $state, $rank, $said, null);
    }

    /** A list of guides was read out: the answer names one. */
    private function pickTurn(User $user, FlowHolder $holder, array $state, string $said): array
    {
        $none = ['catalogue' => SpokenWords::SHARED];
        if (SpokenAnswers::control($said) === 'stop') {
            return $this->out($user, null, null, [$this->words->t($none, 'spoken_left')]);
        }
        $defs = [];
        foreach ((array) $state['pick'] as $id) {
            if (is_string($id) && ($def = $this->flows->get($id)) !== null && SpokenIntents::spoken($def)) {
                $defs[$id] = $def;
            }
        }
        // "Practice a chamber vote" after the list is a full name too.
        $intent = SpokenIntents::parse($said);
        $name = ($intent['kind'] ?? null) === 'start' ? $intent['name'] : $said;
        $mode = ($intent['kind'] ?? null) === 'start' ? $intent['mode'] : (string) ($state['pick_mode'] ?? 'practice');
        $ids = array_keys($defs);
        [$kind, $hit] = SpokenAnswers::option($name, array_map(fn ($d) => $this->words->t($d, $d['title'] ?? null), array_values($defs)));
        if ($kind !== 'one') {
            [$kind, $byName] = SpokenIntents::resolve($name, $defs, $this->words);
            $hit = $kind === 'one' ? [array_search($byName[0], $ids, true)] : [];
        }
        if ($kind !== 'one') {
            return $this->out($user, $state, null, [$this->words->t($none, $kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')], ['wants' => 'option']);
        }

        return $this->start($user, $holder, $defs[$ids[$hit[0]]], $mode);
    }

    private function start(User $user, FlowHolder $holder, array $def, string $mode): array
    {
        if (! in_array($mode, (array) ($def['modes'] ?? ['real']), true)) {
            return $this->out($user, null, null, [$this->words->t($def, 'spoken_no_practice', ['title' => $this->words->t($def, $def['title'] ?? null)])]);
        }
        $row = $this->runs->row($def, $holder, $mode, $mode === 'real' ? $this->workSubject($user, $def) : '');
        if ($row->finished_at !== null) {
            $row = $this->runs->restart($row, $def, $holder);
        }

        return $this->present($user, $holder, $def, $row, $this->fresh($def, $row), [$this->startLine($def, $mode)]);
    }

    /**
     * Work row W-0971: the thing a real run started by voice is about. A person with no screen has no
     * link that names it, so the open work of the flow's own offer rules names it (OfferFacts::work):
     * the case of the jury the person sits on, the open floor vote of the person's chamber. The first
     * rule with a subject wins. '' when no rule names one: the run starts with no subject, as before.
     */
    private function workSubject(User $user, array $def): string
    {
        $facts = app(\App\Services\Flows\Offers\OfferFacts::class);
        foreach (\App\Services\Flows\Offers\OfferRules::of($def) as $rule) {
            if ($rule['kind'] !== 'work') {
                continue;
            }
            $subject = (string) ($facts->work((string) $user->getKey(), $rule['value'])['subject'] ?? '');
            if ($subject !== '' && preg_match(FlowRuns::SUBJECT, $subject) === 1) {
                return $subject;
            }
        }

        return '';
    }

    private function startLine(array $def, string $mode): string
    {
        return $this->words->t($def, $mode === 'practice' ? 'spoken_start_practice' : 'spoken_start_real', ['title' => rtrim($this->words->t($def, $def['title'] ?? null), '.')]);
    }

    /** The token state of a run that is spoken from now. */
    private function fresh(array $def, object $row): array
    {
        return ['flow' => (string) $def['id'], 'mode' => (string) $row->mode, 'subject' => (string) $row->subject_ref, 'run' => (string) $row->id,
            'pass' => (int) $row->pass, 'step' => null, 'pending' => [], 'held' => [], 'held_say' => []];
    }

    // ------------------------------------------------------------------ inside a flow

    private function stepTurn(User $user, FlowHolder $holder, array $state, string $said): array
    {
        $none = ['catalogue' => SpokenWords::SHARED];
        $def = $this->flows->get((string) $state['flow']);
        $row = $def !== null && SpokenIntents::spoken($def) ? $this->runs->own((string) ($state['run'] ?? ''), $holder) : null;
        if ($row === null) {
            return $this->out($user, null, null, [$this->words->t($none, 'spoken_nothing_open')]);
        }
        $control = SpokenAnswers::control($said);
        if ($control === 'stop') {
            return $this->out($user, null, null, [$this->words->t($def, 'spoken_stopped')]);
        }
        if ($row->finished_at !== null) {
            return $this->finished($user, $holder, $def, $row, []);
        }
        $at = $this->runs->state($def, $row, $holder)['at'];
        if ($at !== ($state['step'] ?? null) || (int) $row->pass !== (int) ($state['pass'] ?? 0)) {
            // The run moved on a screen since the last spoken turn. The answer was for another step: nothing is applied.
            if ((int) $row->pass !== (int) ($state['pass'] ?? 0)) {
                $state['held'] = $state['held_say'] = [];
            }

            return $this->present($user, $holder, $def, $row, $state, [$this->words->t($def, 'spoken_moved')]);
        }
        $step = FlowPath::step($def, $at);
        if ($control !== null && $this->namesOption($def, $step, $state, $said)) {
            // The step asks for an option and the words are one of its options ("Nothing", "Pass"): the option wins.
            $control = null;
        }
        try {
            return match ($control) {
                'repeat' => $this->present($user, $holder, $def, $row, $state, []),
                'help' => $this->present($user, $holder, $def, $row, $state, [$this->words->t($def, 'spoken_help')]),
                'why' => $this->present($user, $holder, $def, $row, $state, [$this->why($def, $step, (string) ($row->subject_ref ?? ''))]),
                'back' => $this->back($user, $holder, $def, $row, $state),
                'restart' => $this->present($user, $holder, $def, $this->runs->restart($row), ['held' => [], 'held_say' => [], 'pending' => []] + $state, []),
                'screen' => $this->out($user, $state, $row, [$this->handOver($user, $def, $row)], ['wants' => 'next', 'needs_screen' => true, 'step' => $at]),
                default => $this->answer($user, $holder, $def, $row, $state, $step, $said, $control),
            };
        } catch (FlowRefusal $e) {
            return $this->present($user, $holder, $def, $this->runs->fresh($row), $state, [$e->getMessage()]);
        }
    }

    /**
     * Lane D1 (ruling flow-founding-text, 2026-12-19): the source note of the step, said on "why".
     * The one line, the article, and the line that the app's rules are the ones in force. A step with
     * no note, or a box with the setting off, says that the step has no source note.
     */
    private function why(array $def, ?array $step, string $subject = ''): string
    {
        $cites = app(\App\Services\Flows\FlowCitations::class);
        $src = $cites->source($step);
        // Work row W-0859: the value in force of each setting the step cites, with its default.
        $settings = array_map(fn (array $l) => $this->words->t($def, $l['key'], $l['args']), $cites->settingLines($step, $subject));
        if ($src === null) {
            return $settings !== [] ? implode(' ', $settings) : $this->words->t($def, 'spoken_why_none');
        }
        $where = $src['section'] !== null
            ? $this->words->t($def, 'cite_section', ['article' => $src['article'], 'section' => $src['section'], 'name' => $src['name']])
            : $this->words->t($def, 'cite_article', ['article' => $src['article'], 'name' => $src['name']]);

        return implode(' ', [...$settings, $this->words->t($def, $src['line']), $where.'.', $this->words->t($def, 'cite_advisory')]);
    }

    private function back(User $user, FlowHolder $holder, array $def, object $row, array $state): array
    {
        $answers = FlowRuns::decode($row->answers);
        if (FlowPath::prev($def, (string) $state['step'], $answers, FlowRuns::facts($row, $holder)) === null) {
            return $this->present($user, $holder, $def, $row, $state, [$this->words->t($def, 'spoken_first')]);
        }

        return $this->present($user, $holder, $def, $this->runs->back($def, $row, $holder, (string) $state['step']), $state, []);
    }

    /** True when the step asks for an option and the words name exactly one of them. */
    private function namesOption(array $def, ?array $step, array $state, string $said): bool
    {
        $kind = $step['kind'] ?? null;
        if ($kind === 'choice') {
            $options = array_values((array) $step['options']);
        } elseif ($kind === 'check') {
            $qs = array_values((array) $step['questions']);
            $options = array_values((array) ($qs[min(max(0, (int) ($state['pending']['q'] ?? 0)), count($qs) - 1)]['options'] ?? []));
        } else {
            return false;
        }
        $labels = array_map(fn ($o) => $this->words->t($def, $o['label'] ?? null), $options);

        return SpokenAnswers::option($said, $labels, array_map(fn ($o) => (string) $o['value'], $options))[0] === 'one';
    }

    /** Reads the answer of the step the person is on. */
    private function answer(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        return match ($step['kind'] ?? 'own') {
            // Lane F29-W4: "okay" or "yes" on a step that only tells goes on, as "next" does. It does nothing else.
            'info' => $control === 'next' || SpokenAnswers::yesNo($said) === true
                ? $this->advance($user, $holder, $def, $row, $state, [])
                : $this->out($user, $state, $row, [$this->words->t($def, 'spoken_help_next')], ['wants' => 'next', 'step' => $step['id']]),
            'choice' => $this->hearChoice($user, $holder, $def, $row, $state, $step, $said, $control),
            'input' => $this->hearInput($user, $holder, $def, $row, $state, $step, $said, $control),
            'check' => $this->hearCheck($user, $holder, $def, $row, $state, $step, $said, $control),
            'act' => $this->hearAct($user, $holder, $def, $row, $state, $step, $said, $control),
            default => $this->hearOwn($user, $holder, $def, $row, $state, $step, $said, $control),
        };
    }

    /** Goes on from the step, by the server's own rules. The last step finishes the run. */
    private function advance(User $user, FlowHolder $holder, array $def, object $row, array $state, array $lines, array $flags = []): array
    {
        $row = $this->runs->next($def, $row, $holder, (string) $state['step']);
        $state['pending'] = [];
        if ($row->finished_at !== null) {
            return $this->finished($user, $holder, $def, $row, $lines);
        }

        return $this->present($user, $holder, $def, $row, $state, $lines, $flags);
    }

    private function finished(User $user, FlowHolder $holder, array $def, object $row, array $lines): array
    {
        if ($row->mode === 'practice') {
            $done = app(PracticeCompletions::class)->of((string) $holder->userId(), (string) $def['id']);
            $lines[] = $this->words->t($def, ! empty($done['passed']) ? 'practice_completed_pass' : 'practice_completed');
        } else {
            $lines[] = $this->words->t($def, 'spoken_done');
        }

        return $this->out($user, null, $row, $lines, ['flow' => (string) $def['id'], 'finished' => true]);
    }

    /** Says the step the run is on, and keeps that step as the spoken position. */
    private function present(User $user, FlowHolder $holder, array $def, object $row, array $state, array $lines, array $flags = []): array
    {
        if ($row->finished_at !== null) {
            return $this->finished($user, $holder, $def, $row, $lines);
        }
        $at = $this->runs->state($def, $row, $holder)['at'];
        $step = FlowPath::step($def, $at);
        if ($step === null) {
            return $this->out($user, null, $row, array_merge($lines, [$this->words->t($def, 'spoken_done')]));
        }
        if (($state['step'] ?? null) !== $at) {
            $state['pending'] = [];
            unset($state['card']);
        }
        $state['step'] = $at;
        $state['pass'] = (int) $row->pass;
        if ($row->at !== $at) {
            // The position is kept, so a screen that shows the run shows this step.
            $row = $this->runs->moveTo($def, $row, $holder, $at);
        }
        $asked = $this->ask($user, $holder, $def, $row, $step, $state);

        return $this->out($user, $state, $row, array_merge($lines, $asked['say']), $flags + ['step' => $at] + array_diff_key($asked, ['say' => true]));
    }

    // ------------------------------------------------------------------ what is said for a step

    /** @return array{say: list<string>, wants: string, sealed?: bool, private?: bool, needs_screen?: bool} */
    private function ask(User $user, FlowHolder $holder, array $def, object &$row, array $step, array &$state): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $caption = $t($step['say'] ?? null);
        $last = FlowPath::next($def, (string) $step['id'], FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder)) === null;
        $go = $t($last ? 'spoken_finish' : 'spoken_next');
        switch ($step['kind'] ?? 'own') {
            case 'info':
                $say = [$caption];
                $lede = $t($step['lede'] ?? null);
                if ($lede !== '' && $lede !== $caption) {
                    $say[] = $lede;
                }
                if (isset($step['read'])) {
                    $say = array_merge($say, $this->readWords($def, $row, $holder, $step));
                }

                return ['say' => array_merge($say, [$go]), 'wants' => 'next'];
            case 'choice':
                $say = [$caption];
                foreach (array_values((array) $step['options']) as $i => $o) {
                    $say[] = $t('spoken_option', ['n' => $i + 1, 'label' => rtrim($t($o['label'] ?? null), '.')]);
                }
                $say[] = $t(! empty($step['many']) ? 'spoken_many' : 'spoken_options');
                if (! empty($step['optional'])) {
                    $say[] = $t('spoken_skip');
                }

                return ['say' => $say, 'wants' => 'option', 'sealed' => ! empty($step['private'])];
            case 'input':
                $fields = array_values((array) $step['fields']);
                $i = min(max(0, (int) ($state['pending']['field'] ?? 0)), count($fields) - 1);
                $say = $i === 0 ? [$caption] : [];
                $label = $t($fields[$i]['label'] ?? null);
                if (count($fields) > 1 || $caption === '') {
                    $say[] = rtrim($label, '.?').'?';
                }
                if (($fields[$i]['type'] ?? null) === 'time') {
                    $say[] = $t('spoken_time_how');
                }
                if (! empty($step['optional']) || empty($fields[$i]['required'])) {
                    $say[] = $t('spoken_skip');
                }

                return ['say' => $say, 'wants' => 'text'];
            case 'check':
                $qs = array_values((array) $step['questions']);
                $i = min(max(0, (int) ($state['pending']['q'] ?? 0)), count($qs) - 1);
                $say = $i === 0 ? [$caption] : [];
                $say[] = rtrim($t('check_question', ['n' => $i + 1, 'of' => count($qs)]), '.').'.';
                $say[] = $t($qs[$i]['q'] ?? null);
                foreach (array_values((array) $qs[$i]['options']) as $n => $o) {
                    $say[] = $t('spoken_option', ['n' => $n + 1, 'label' => rtrim($t($o['label'] ?? null), '.')]);
                }
                $say[] = $t('spoken_options');

                return ['say' => $say, 'wants' => 'option'];
            case 'act':
                return $this->askAct($user, $holder, $def, $row, $step, $state, $caption, $go);
        }
        // An own step: its spoken contract, or a screen.
        $screen = SpokenScreens::of($step);
        if ($screen === null) {
            return ['say' => [$caption, $this->handOver($user, $def, $row)], 'wants' => 'next', 'needs_screen' => true];
        }
        $asked = $screen->ask($this->ctx($def, $row, $holder, $step, $state));
        if (! empty($asked['screen'])) {
            // The contract says this run of the step needs a screen (a search over the real map).
            return ['say' => array_merge([$caption], (array) ($asked['say'] ?? []), [$this->handOver($user, $def, $row)]), 'wants' => 'next', 'needs_screen' => true];
        }
        if (is_array($asked['answer'] ?? null) && $asked['answer'] != (FlowRuns::decode($row->answers)[$step['id']] ?? null)) {
            // The answer the screen keeps the moment it shows.
            $row = $this->runs->answer($def, $row, $holder, (string) $step['id'], $asked['answer']);
        }
        $say = array_merge([$caption], (array) ($asked['say'] ?? []));
        if (($asked['wants'] ?? 'next') === 'next') {
            $last = FlowPath::next($def, (string) $step['id'], FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder)) === null;
            $say[] = $t($last ? 'spoken_finish' : 'spoken_next');
        }

        return ['say' => $say, 'wants' => (string) ($asked['wants'] ?? 'next'), 'sealed' => ! empty($asked['sealed']), 'private' => ! empty($asked['private'])];
    }

    /** The words of a step's read service, as its screen shows them (SpokenWords::facts). */
    private function readWords(array $def, object $row, FlowHolder $holder, array $step): array
    {
        try {
            $got = $this->acts->read($def, $row, $holder, (string) $step['id']);
        } catch (\Throwable $e) {
            if (! $e instanceof FlowRefusal) {
                report($e);
            }

            return [$this->words->t($def, 'spoken_read_failed')];
        }

        return $this->words->facts($def, $got);
    }

    /**
     * How the act of a step is done in this run.
     *   voice    a clear spoken yes performs it: practice; a real act that files no form on a handsFree
     *            step; a real sealed act (a ballot), whose order is read back in a private turn only
     *   confirm  a real act: it is read back, and a clear spoken yes to that read-back performs it.
     *            A card on the person's screen, approved there, performs it too
     *   blocked  practice cannot hold this act (the step says so and goes on)
     */
    public function gate(array $def, object $row, array $step): string
    {
        $act = (array) ($step['act'] ?? []);
        if ($row->mode === 'practice') {
            return $this->acts->practiceBlock($act, $def) !== [] ? 'blocked' : 'voice';
        }
        if (((array) ($act['sealed'] ?? [])) !== []) {
            return 'voice';
        }
        $files = isset($act['form']) || ((array) (FlowActs::SERVICES[$act['service'] ?? '']['forms'] ?? [])) !== [];
        if (! $files && ! empty($step['handsFree'])) {
            return 'voice';
        }

        return 'confirm';
    }

    /** True when this box has the approval path, so a real act also gets its card on a screen. */
    private function cards(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('assistant_approvals'), false, false);
    }

    private function askAct(User $user, FlowHolder $holder, array $def, object $row, array $step, array &$state, string $caption, string $go): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $record = FlowRuns::currentActs($row)[$id] ?? null;
        if (is_array($record)) {
            return ['say' => array_merge($this->told($def, $row, $record, false), [$go]), 'wants' => 'next'];
        }
        $label = rtrim($t($step['act']['label'] ?? null), '.');
        switch ($this->gate($def, $row, $step)) {
            case 'blocked':
                return ['say' => [$caption, $t('practice_unavailable'), $go], 'wants' => 'next'];
            case 'confirm':
                $card = $this->card($user, $state, $step, $row);
                if ($card === 'approved') {
                    return ['say' => [$t('spoken_card_yes')], 'wants' => 'next'];
                }
                $review = $this->review($def, $row, $step);
                $private = ! empty($step['private']);
                if ($card !== 'pending') {
                    unset($state['card']);
                    $made = $this->cards() ? app(Approvals::class)->create((string) $user->getKey(), [
                        'kind' => 'flow', 'risk' => 'high', 'minutes' => 30,
                        'title' => mb_substr(rtrim($t($def['title'] ?? null), '.').': '.$label, 0, 250),
                        // Work row W-0971: the card of a private act names the act and not the answer it sends.
                        'detail' => mb_substr(implode(' ', array_filter([$t($step['title'] ?? null), $private ? '' : implode('. ', $review)])), 0, 1000) ?: null,
                    ]) : null;
                    $state['card'] = ['id' => (string) ($made->id ?? ''), 'step' => $id, 'pass' => (int) $row->pass];
                }
                // The read-back: the act and every answer it sends. The yes that follows is a yes to these words.
                $state['card']['read'] = now()->getTimestamp();
                $say = [$caption, $t('spoken_real_act', ['label' => $label])];
                if (($about = $this->subjectLine($def, $row, $holder, $step)) !== null) {
                    $say[] = $about;
                }
                if ($review !== []) {
                    $say[] = $t('spoken_have', ['text' => ReaderLanguage::list($review)]);
                }
                $say[] = $t(($state['card']['id'] ?? '') !== '' ? 'spoken_real_confirm_card' : 'spoken_real_confirm');

                return ['say' => $say, 'wants' => 'yes', 'private' => $private];
        }
        // By voice after a spoken yes.
        $sealed = (array) ($step['act']['sealed'] ?? []);
        if ($sealed !== [] && array_diff($sealed, array_keys((array) ($state['held'] ?? []))) !== []) {
            return ['say' => [$caption, $t('spoken_rank_lost')], 'wants' => 'back'];
        }
        $say = [$caption];
        if ($sealed !== []) {
            $say = array_merge($say, array_map('strval', (array) ($state['held_say'] ?? [])));
        } elseif (($review = $this->review($def, $row, $step)) !== []) {
            $say[] = $t('spoken_have', ['text' => ReaderLanguage::list($review)]);
        }
        $say[] = $t('spoken_confirm_act', ['label' => $label]);

        return ['say' => $say, 'wants' => 'yes', 'private' => $sealed !== [] || ! empty($step['private'])];
    }

    /**
     * The thing a real act is about, in the words of the flow's own first read step ("The question:
     * shall the bill ... pass?"). An act that names its thing by an id says this line in its
     * read-back, because an id tells a listener nothing. Null when the act names no such thing.
     */
    private function subjectLine(array $def, object $row, FlowHolder $holder, array $step): ?string
    {
        if (! str_contains((string) json_encode($step['act']['payload'] ?? []), 'facts.subject.')) {
            return null;
        }
        foreach ((array) $def['steps'] as $s) {
            if (($s['kind'] ?? null) === 'info' && isset($s['read'])) {
                try {
                    $line = $this->words->facts($def, $this->acts->read($def, $row, $holder, (string) $s['id']))[0] ?? null;
                } catch (\Throwable) {
                    return null;
                }

                return is_string($line) && trim($line) !== '' ? trim($line) : null;
            }
        }

        return null;
    }

    /** What the act will save, as the act screen lists it: an answer of a choice step shows its option's label. */
    private function review(array $def, object $row, array $step): array
    {
        $answers = FlowRuns::decode($row->answers);
        $out = [];
        foreach ((array) ($step['act']['payload'] ?? []) as $ref) {
            foreach (is_array($ref) ? $ref : [$ref] as $one) {
                if (! is_string($one) || ! str_starts_with($one, 'answers.')) {
                    continue;
                }
                $parts = explode('.', $one);
                $v = Condition::read($one, ['answers' => $answers, 'facts' => []]);
                $from = FlowPath::step($def, $parts[1] ?? null);
                if (($parts[2] ?? null) === 'value' && ($from['kind'] ?? null) === 'choice' && is_string($v)) {
                    foreach ((array) $from['options'] as $o) {
                        if (($o['value'] ?? null) === $v) {
                            $v = rtrim($this->words->t($def, $o['label'] ?? null), '.');
                        }
                    }
                }
                // An id tells a listener nothing.
                if (is_scalar($v) && $v !== '' && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-/i', (string) $v)) {
                    $out[] = (string) $v;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The state of the confirmation of this step: 'none', 'pending', 'approved' or 'closed'.
     * 'pending' means the act was read back in this token, for this step and this pass, and waits
     * for the person's yes: a spoken one, or one on the card. On a box with no approval path there
     * is no card, and the token alone holds the read-back.
     */
    private function card(User $user, array $state, array $step, object $row): string
    {
        $c = $state['card'] ?? null;
        if (! is_array($c) || ($c['step'] ?? null) !== $step['id'] || (int) ($c['pass'] ?? 0) !== (int) $row->pass) {
            return 'none';
        }
        if ((string) ($c['id'] ?? '') === '') {
            return $this->cards() ? 'none' : 'pending';
        }
        $a = app(Approvals::class)->find((string) $user->getKey(), (string) ($c['id'] ?? ''));
        // A card found approved here was approved on a screen. The runner's own spoken yes closes the card and performs
        // the act in one turn, so an approval by voice seen here came from another path and had no read-back: it does not count.
        if ($a !== null && $a->status === 'approved') {
            // Work row W-1080: a card approved with a passkey that checked the person is approved on the device too.
            return in_array($a->decided_via ?? null, ['screen', Approvals::VIA_BIOMETRIC], true) ? 'approved' : 'closed';
        }

        return $a !== null && $a->status === 'pending' ? 'pending' : 'closed';
    }

    /** The answer of an act in words, as the act screen says it. */
    private function told(array $def, object $row, array $record, bool $again): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $practice = $row->mode === 'practice';
        $form = isset($record['form']);
        $name = ['name' => (string) ($record['name'] ?? '')];
        $status = $record['status'] ?? null;
        if ($status === 'practice_unavailable') {
            return [$t('practice_unavailable')];
        }
        if ($status === 'error') {
            return [$t('practice_error')];
        }
        if ($status === 'filing') {
            return [$t('act_filing').'.'];
        }
        if ($status === 'accepted') {
            // As the act screen: the answer line, then the words of the act. A practice always says nothing was saved.
            $heading = $practice ? ($form ? $t('practice_accepted_form', $name) : $t('practice_accepted')) : ($form ? $t('act_accepted_form', $name) : $t('act_accepted'));
            $words = is_string($record['words'] ?? null) ? trim($record['words']) : '';
            $say = $practice ? array_values(array_filter([$heading, $words])) : [$words !== '' ? $words : $heading];
            if ($again) {
                $say[] = $t('act_again');
            }
            // What the sample others did, by the scripted move's own label. A long list (the ballots of a sample election) is not read out.
            $others = array_values(array_filter((array) ($record['others'] ?? []), fn ($o) => is_array($o) && ($o['status'] ?? null) === 'accepted' && is_string($o['label'] ?? null)));
            foreach (count($others) <= 3 ? $others : [] as $o) {
                $say[] = $t($o['label'], ['by' => (string) ($o['by'] ?? '')]);
            }

            return $say;
        }
        $say = [$practice ? ($form ? $t('practice_refused_form', $name) : $t('practice_refused')) : ($form ? $t('act_refused_form', $name) : $t('act_refused'))];
        if (is_string($record['reason'] ?? null) && $record['reason'] !== '') {
            $say[] = $t('act_reason', ['reason' => $record['reason']]);
        }

        return $say;
    }

    /**
     * Opens the run on the person's paired screen, and says where the step goes on.
     *
     * Lane F29-W4: when the box the person speaks to stands in a room (a satellite in the kitchen),
     * the screen of THAT room opens the run, and no screen elsewhere. A room with no screen, or with
     * a screen that is off or shows another person, gets "this step needs a screen".
     */
    private function handOver(User $user, array $def, object $row): string
    {
        $uid = (string) $user->getKey();
        $path = '/flows/'.$def['id'].'?mode='.$row->mode.((string) $row->subject_ref !== '' ? '&subject='.rawurlencode((string) $row->subject_ref) : '');
        $room = rescue(fn () => app(SpokenRoom::class)->of($uid, $this->keyId), ['room' => false, 'screen' => null], true);
        if ($room['room']) {
            $live = $room['screen'] !== null && (bool) rescue(fn () => app(SpokenRoom::class)->open($uid, (string) $room['screen'], $path), false, true);

            return $this->words->t($def, $live ? 'spoken_opened' : 'spoken_needs_screen');
        }
        $live = false;
        try {
            // The paired screen follows this within a few seconds (the same channel as "open my calendar").
            VoiceCommands::sendToScreen($uid, 'nav', $path);
            $live = Cache::has('jarvis:ui:'.$uid);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->words->t($def, $live ? 'spoken_opened' : 'spoken_needs_screen');
    }

    private function ctx(array $def, object $row, FlowHolder $holder, array $step, array $state): SpokenStep
    {
        return new SpokenStep($def, $row, $holder, $step, (array) ($state['pending'] ?? []), (array) ($state['held'] ?? []), $this->words, $this->acts);
    }

    // ------------------------------------------------------------------ what is heard for a step

    private function hearChoice(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $has = array_key_exists($id, FlowRuns::decode($row->answers));
        if ($control === 'next' || $control === 'skip') {
            if (($control === 'next' && $has) || ! empty($step['optional'])) {
                return $this->advance($user, $holder, $def, $row, $state, []);
            }

            return $this->present($user, $holder, $def, $row, $state, [$t('spoken_needed')]);
        }
        $options = array_values((array) $step['options']);
        $labels = array_map(fn ($o) => $t($o['label'] ?? null), $options);
        $values = array_map(fn ($o) => (string) $o['value'], $options);
        [$kind, $hit] = ! empty($step['many']) ? SpokenAnswers::options($said, $labels, $values) : SpokenAnswers::option($said, $labels, $values);
        if ($kind !== 'one') {
            $say = [$t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($kind === 'many' ? $hit : array_keys($options) as $i) {
                $say[] = $t('spoken_option', ['n' => $i + 1, 'label' => rtrim($labels[$i], '.')]);
            }

            return $this->out($user, $state, $row, $say, ['wants' => 'option', 'step' => $id, 'sealed' => ! empty($step['private'])]);
        }
        $row = $this->runs->answer($def, $row, $holder, $id, ! empty($step['many'])
            ? ['values' => array_map(fn ($i) => $values[$i], $hit)] : ['value' => $values[$hit[0]]]);
        $chosen = ReaderLanguage::list(array_map(fn ($i) => rtrim($labels[$i], '.'), $hit));

        // Work row W-0971: the answer of a private step is said back in a private turn.
        return $this->advance($user, $holder, $def, $row, $state, [$t('spoken_chose', ['label' => $chosen])], ! empty($step['private']) ? ['private' => true] : []);
    }

    private function hearInput(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $fields = array_values((array) $step['fields']);
        $i = min(max(0, (int) ($state['pending']['field'] ?? 0)), count($fields) - 1);
        $values = (array) ($state['pending']['values'] ?? []);
        $field = $fields[$i];
        $has = array_key_exists($id, FlowRuns::decode($row->answers));
        $heard = null;
        if ($control === 'next' && $has && $values === []) {
            return $this->advance($user, $holder, $def, $row, $state, []);
        }
        if ($control === 'next' || $control === 'skip') {
            if (! empty($field['required'])) {
                return $this->present($user, $holder, $def, $row, $state, [$t('spoken_needed')]);
            }
        } else {
            $text = trim($said);
            $v = match ($field['type'] ?? 'text') {
                'number' => SpokenAnswers::amount($text),
                'date' => SpokenAnswers::day($text, (string) ($user->timezone ?? 'UTC') ?: 'UTC'),
                'time' => SpokenAnswers::time($text),
                // Speech to text ends a short answer with a full stop. It is not part of the answer.
                default => rtrim($text, " .\t\n") !== '' ? rtrim($text, " .\t\n") : null,
            };
            if ($v === null) {
                $say = [$t(match ($field['type'] ?? 'text') {
                    'number' => 'spoken_again_number', 'date' => 'spoken_again_day', 'time' => 'spoken_again_time', default => 'spoken_again_text'
                })];

                return $this->out($user, $state, $row, $say, ['wants' => 'text', 'step' => $id]);
            }
            if (is_string($v) && isset($field['max']) && mb_strlen($v) > (int) $field['max']) {
                return $this->out($user, $state, $row, [$t('spoken_too_long')], ['wants' => 'text', 'step' => $id]);
            }
            $values[$field['name']] = $v;
            $heard = $t('spoken_have', ['text' => (string) $v]);
        }
        if ($i + 1 < count($fields)) {
            $state['pending'] = ['field' => $i + 1, 'values' => $values];
            $asked = $this->ask($user, $holder, $def, $row, $step, $state);

            return $this->out($user, $state, $row, array_merge(array_filter([$heard]), $asked['say']), ['wants' => 'text', 'step' => $id]);
        }
        if ($values !== [] || empty($step['optional'])) {
            $row = $this->runs->answer($def, $row, $holder, $id, $values);
        }

        return $this->advance($user, $holder, $def, $row, $state, array_values(array_filter([$heard])));
    }

    private function hearCheck(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $qs = array_values((array) $step['questions']);
        $i = min(max(0, (int) ($state['pending']['q'] ?? 0)), count($qs) - 1);
        $values = (array) ($state['pending']['values'] ?? []);
        $graded = FlowRuns::decode($row->answers)[$id] ?? null;
        if ($control === 'next' || $control === 'skip') {
            if (is_array($graded) && isset($graded['of']) && $values === []) {
                return $this->advance($user, $holder, $def, $row, $state, []);
            }

            return $this->present($user, $holder, $def, $row, $state, [$t('spoken_needed')]);
        }
        $options = array_values((array) $qs[$i]['options']);
        $labels = array_map(fn ($o) => $t($o['label'] ?? null), $options);
        [$kind, $hit] = SpokenAnswers::option($said, $labels, array_map(fn ($o) => (string) $o['value'], $options));
        if ($kind !== 'one') {
            $say = [$t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($kind === 'many' ? $hit : array_keys($options) as $n) {
                $say[] = $t('spoken_option', ['n' => $n + 1, 'label' => rtrim($labels[$n], '.')]);
            }

            return $this->out($user, $state, $row, $say, ['wants' => 'option', 'step' => $id]);
        }
        $values[$qs[$i]['id']] = (string) $options[$hit[0]]['value'];
        if ($i + 1 < count($qs)) {
            $state['pending'] = ['q' => $i + 1, 'values' => $values];
            $asked = $this->ask($user, $holder, $def, $row, $step, $state);

            return $this->out($user, $state, $row, $asked['say'], ['wants' => 'option', 'step' => $id]);
        }
        // Graded on the server, as on the page. The right answers are never said.
        $row = $this->runs->answer($def, $row, $holder, $id, ['values' => $values]);
        $grade = (array) (FlowRuns::decode($row->answers)[$id] ?? []);
        $state['pending'] = [];
        $say = [$t('check_score', ['right' => (int) ($grade['right'] ?? 0), 'of' => (int) ($grade['of'] ?? count($qs))])];
        if (! empty($grade['passed'])) {
            return $this->advance($user, $holder, $def, $row, $state, array_merge($say, [$t('check_pass')]));
        }

        return $this->out($user, $state, $row, array_merge($say, [$t('spoken_check_fail')]), ['wants' => 'next', 'step' => $id]);
    }

    private function hearAct(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $flags = ['step' => $id];
        if (isset(FlowRuns::currentActs($row)[$id])) {
            // Done already, here or on a screen.
            return $control === 'next' || SpokenAnswers::yesNo($said) === true
                ? $this->advance($user, $holder, $def, $row, $state, [])
                : $this->out($user, $state, $row, [$t('spoken_help_next')], $flags + ['wants' => 'next']);
        }
        $gate = $this->gate($def, $row, $step);
        $yes = SpokenAnswers::yesNo($said);
        $label = rtrim($t($step['act']['label'] ?? null), '.');
        $sealedKeys = (array) ($step['act']['sealed'] ?? []);
        $byVoice = $row->mode !== 'practice' && $gate === 'voice';
        if ($gate === 'confirm') {
            $card = $this->card($user, $state, $step, $row);
            $cardId = (string) ($state['card']['id'] ?? '');
            $uid = (string) $user->getKey();
            if ($card === 'none') {
                // Nothing was read back in this token for this step: the act is read back now. No words file it before that.
                return $this->present($user, $holder, $def, $row, $state, []);
            }
            if ($card === 'closed') {
                unset($state['card']);

                return $this->out($user, $state, $row, [$t('spoken_card_no')], $flags + ['wants' => 'next']);
            }
            if ($card === 'pending') {
                if ($yes === false) {
                    // A spoken no: the card is closed as refused by voice, and nothing is filed.
                    if ($cardId !== '') {
                        app(Approvals::class)->decide($uid, $cardId, false, 'voice');
                    }
                    unset($state['card']);

                    return $this->out($user, $state, $row, [$t('spoken_real_no')], $flags + ['wants' => 'next']);
                }
                if (! SpokenAnswers::actYes($said)) {
                    // "Next", "okay", a stray sound or any other words: not a yes. Nothing is filed.
                    return $this->out($user, $state, $row, [$t('spoken_real_yes_or_no')], $flags + ['wants' => 'yes']);
                }
                if (now()->getTimestamp() - (int) ($state['card']['read'] ?? 0) > self::CONFIRM_SECONDS) {
                    // The yes came long after the read-back: the act is read back again.
                    return $this->present($user, $holder, $def, $row, $state, []);
                }
                // The clear yes of the person of this turn, to the read-back of this token. The card closes as approved
                // by voice, once: a card decided elsewhere in the meantime performs nothing here.
                if ($cardId !== '' && ! app(Approvals::class)->decide($uid, $cardId, true, 'voice')) {
                    return $this->card($user, $state, $step, $row) === 'approved'
                        ? $this->hearAct($user, $holder, $def, $row, $state, $step, 'next', 'next')
                        : $this->out($user, array_diff_key($state, ['card' => true]), $row, [$t('spoken_card_no')], $flags + ['wants' => 'next']);
                }
                $byVoice = true;
            }
            unset($state['card']);
        } elseif ($gate === 'voice') {
            if ($yes === false) {
                return $this->out($user, $state, $row, [$t('spoken_not_done')], $flags + ['wants' => 'yes']);
            }
            if ($sealedKeys !== [] && array_diff($sealedKeys, array_keys((array) ($state['held'] ?? []))) !== []) {
                return $this->out($user, $state, $row, [$t('spoken_rank_lost')], $flags + ['wants' => 'back']);
            }
            if (! SpokenAnswers::actYes($said)) {
                // Lane F29-W4: only a clear yes of the closed list does an act. "Next", "okay" or a stray
                // sound written down as a word is never a yes to an act.
                return $this->out($user, $state, $row, [$t('spoken_act_yes_or_no')], $flags + ['wants' => 'yes']);
            }
        } elseif ($control !== 'next' && $yes !== true) {
            return $this->out($user, $state, $row, [$t('spoken_help_next')], $flags + ['wants' => 'next']);
        }
        // The act, through the one owner of acts: the same gates as the button on the page.
        $sealed = $sealedKeys !== [] ? array_intersect_key((array) ($state['held'] ?? []), array_flip($sealedKeys)) : null;
        $perform = fn () => $this->acts->perform($def, $row, $holder, $id, $sealed);
        // A real act confirmed by a spoken yes is the same filing, marked as confirmed by voice. A ballot takes no mark:
        // its record names the race and the envelope and nothing more.
        // Work row W-1080: when the voice of the yes matched the voice print of the person, the mark is voice_print.
        $done = $byVoice && $sealedKeys === [] ? ConfirmedBy::spoken(app(\App\Services\Display\SpeakerGate::class)->matched((string) $user->getKey()), $perform) : $perform();
        if ($sealedKeys !== []) {
            // The sealed values went to the act once. The token holds them no more.
            $state['held'] = $state['held_say'] = [];
        }
        $row = $this->runs->fresh($row);
        $say = $this->told($def, $row, (array) $done['record'], ! empty($done['again']));
        if (($done['record']['status'] ?? null) === 'filing') {
            return $this->out($user, $state, $row, $say, $flags + ['wants' => 'next']);
        }

        return $this->advance($user, $holder, $def, $row, $state, $say);
    }

    private function hearOwn(User $user, FlowHolder $holder, array $def, object $row, array $state, array $step, string $said, ?string $control): array
    {
        $t = fn (?string $key, array $args = []) => $this->words->t($def, $key, $args);
        $id = (string) $step['id'];
        $screen = SpokenScreens::of($step);
        if ($control === 'next' || ($control === 'skip' && ! empty($step['optional']))) {
            try {
                return $this->advance($user, $holder, $def, $row, $state, []);
            } catch (FlowRefusal) {
                return $screen === null
                    ? $this->out($user, $state, $row, [$t('spoken_screen_wait')], ['wants' => 'next', 'needs_screen' => true, 'step' => $id])
                    : $this->present($user, $holder, $def, $row, $state, [$t('spoken_needed')]);
            }
        }
        if ($screen === null) {
            return $this->out($user, $state, $row, [$this->handOver($user, $def, $row)], ['wants' => 'next', 'needs_screen' => true, 'step' => $id]);
        }
        $heard = $screen->hear($this->ctx($def, $row, $holder, $step, $state), $said);
        if (! empty($heard['screen'])) {
            return $this->out($user, $state, $row, [$this->handOver($user, $def, $row)], ['wants' => 'next', 'needs_screen' => true, 'step' => $id]);
        }
        if (array_key_exists('pending', $heard)) {
            $state['pending'] = (array) ($heard['pending'] ?? []);
        }
        if (is_array($heard['hold'] ?? null)) {
            $state['held'] = $heard['hold'] + (array) ($state['held'] ?? []);
            $state['held_say'] = array_values(array_map('strval', (array) ($heard['hold_say'] ?? [])));
        }
        if (is_array($heard['answer'] ?? null)) {
            $row = $this->runs->answer($def, $row, $holder, $id, $heard['answer']);
        }
        $say = array_values(array_map('strval', (array) ($heard['say'] ?? [])));
        if (! empty($heard['next'])) {
            return $this->advance($user, $holder, $def, $row, $state, $say, ! empty($heard['private']) ? ['private' => true] : []);
        }

        return $this->out($user, $state, $row, $say, ['wants' => (string) ($heard['wants'] ?? 'next'), 'step' => $id, 'sealed' => ! empty($heard['sealed']), 'private' => ! empty($heard['private'])]);
    }

    // ------------------------------------------------------------------ the answer of a turn

    private function pass(): array
    {
        return ['mode' => 'pass', 'speech' => '', 'text' => '', 'follow' => false, 'active' => false, 'carry' => null, 'sealed' => false, 'private' => false];
    }

    /** The answer of one spoken turn. $state null: no flow is spoken after this turn. */
    private function out(User $user, ?array $state, ?object $row, array $lines, array $flags = []): array
    {
        $speech = trim(implode(' ', array_filter(array_map(fn ($l) => trim((string) $l), $lines), fn ($l) => $l !== '')));
        $speech = mb_substr($speech, 0, self::MAX_SPEECH);
        $active = $state !== null;

        return [
            'mode' => 'flow', 'speech' => $speech, 'text' => $speech,
            // The microphone stays open for the answer while a flow is spoken.
            'follow' => $active, 'active' => $active,
            // Lane F29-W4: the token says whether the next words are secret, so a node that writes the
            // words down for a satellite knows it from the token itself, not from the box.
            'carry' => $active ? SpokenCarry::seal((string) $user->getKey(), ['seal' => $active && ! empty($flags['sealed'])] + $state) : null,
            'wants' => $active ? (string) ($flags['wants'] ?? 'next') : null,
            'sealed' => $active && ! empty($flags['sealed']),
            'private' => ! empty($flags['private']),
            'needs_screen' => ! empty($flags['needs_screen']),
            'finished' => ! empty($flags['finished']),
            'flow' => $state['flow'] ?? ($flags['flow'] ?? null),
            'step' => $active ? ($flags['step'] ?? ($state['step'] ?? null)) : null,
            'run' => $row !== null ? (string) $row->id : ($state['run'] ?? null),
        ];
    }
}
