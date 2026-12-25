<?php

namespace App\Services\Assistant\Brain;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\TurnRedactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane brain-voices (W-0732) - switching the brain of one conversation.
 *
 * The person says or types "switch to local", "switch to <name of a connection>" or "switch back".
 * The switch holds for that conversation only and is answered with one line. A switch to a brain
 * the person does not have is refused in plain words.
 *
 * "Switch to local and carry on" is a carry switch. The brain being left writes a short brief of
 * the conversation so far. The brief is bounded in length, stored with the conversation, and read
 * first by the new brain. Without "carry" nothing from before the switch is passed to the new brain:
 * it sees only the turns made after the switch.
 *
 * When the brain of a switched conversation cannot answer, the person is offered another of their
 * connections (BrainOffer). Nothing is sent to it before the person says yes.
 */
class BrainSwitch
{
    /** The mode of a switch answer, as stored with the turn. */
    public const MODE = 'switch';

    public function __construct(private readonly BrainRoster $roster) {}

    /**
     * Reads switch words. Null when the words are not a switch.
     *
     * @return array{target: string, carry: bool}|null target is "back" or the words that name a brain
     */
    public static function parse(string $text): ?array
    {
        $t = BrainRoster::norm(str_replace("'", '', $text));
        $lex = CommandWords::current();
        $t = $lex->withoutTail('brain_tail', $lex->withoutLead('brain_lead', $t));
        // The words at the end that make a switch a carry switch.
        $bare = $lex->withoutTail('brain_carry', $t);
        [$carry, $t] = [$bare !== $t, $bare];
        // W-0735: a bare "go back" is the page or layout back of the display, never a switch of the brain.
        if ($lex->is('brain_back', $t)) {
            return ['target' => 'back', 'carry' => $carry];
        }
        if (($m = $lex->match('brain_to', $t, ['name' => [null, '.{2,60}']])) !== null) {
            return ['target' => $m['name'], 'carry' => $carry];
        }

        return null;
    }

    /**
     * True when these words are a brain switch of this person: they name one of the person's
     * brains, say "switch back", or name a model the person does not have. Other words that start
     * with "switch to" (a page, a screen) are left to the other commands.
     */
    public function claims(string $userId, string $text): bool
    {
        $p = self::parse($text);
        if ($p === null || ! $this->roster->ready()) {
            return false;
        }
        if ($p['target'] === 'back') {
            return true;
        }

        return $this->roster->find($userId, $p['target']) !== null || CommandWords::current()->ends('brain_model_words', BrainRoster::norm($p['target']));
    }

    /**
     * One turn of the person's own assistant, around the answer AssistantService makes.
     *
     * @param  list<array{role: string, text: string}>  $history
     * @param  array<string, mixed>  $chat
     * @param  callable(array, array): array  $answer  answers the turn with this history and these conversation facts
     * @return array<string, mixed>
     */
    public function around(string $userId, string $message, array $history, array $chat, callable $answer): array
    {
        $guest = is_string($chat['guest_household'] ?? null) && $chat['guest_household'] !== '';
        // W-1113: the managers of a shared assistant choose its model. No member switches it with words, and no private offer is made there.
        $shared = ($chat['session'] ?? null) instanceof \App\Services\Assistant\Sessions\SessionScope && $chat['session']->shared();
        if ($guest || $shared || ! $this->roster->ready()) {
            return $answer($history, $chat);
        }
        $conversation = is_string($chat['conversation'] ?? null) && Str::isUuid($chat['conversation']) ? $chat['conversation'] : null;
        if ($this->claims($userId, $message)) {
            return $conversation === null
                ? $this->line(__('I can switch the brain only inside a conversation.'), 'no-conversation')
                : $this->switchTo($userId, $conversation, $message, $history, $chat);
        }
        $pick = $conversation !== null ? $this->roster->pick($userId, $conversation) : null;
        if ($pick === null) {
            return $answer($history, $chat);
        }
        [$history, $chat] = $this->since($pick, $history, $chat);
        $chat['brain'] = BrainRoster::choiceFor((string) $pick->brain);
        $reply = $answer($history, $chat);
        // An offer that is accepted runs outside this conversation, so an assistant with a tool list makes none (W-1113).
        $listed = ($chat['session'] ?? null) instanceof \App\Services\Assistant\Sessions\SessionScope && $chat['session']->toolGroups !== null;
        if (! $listed && empty($chat['bvc_no_offer']) && self::cannot($reply) && ! TurnRedactor::isBallot($message)) {
            return app(BrainOffer::class)->offer($userId, (string) $pick->brain, $message, $reply) ?? $reply;
        }

        return $reply;
    }

    /**
     * True when the answer says the brain could not do the request: an error, a spent limit, the rules with no tool for the
     * words, or a model whose tool rounds ran out before it finished (W-0732: the request is beyond that model).
     */
    public static function cannot(array $reply): bool
    {
        $mode = (string) ($reply['mode'] ?? '');

        return in_array($mode, ['error', 'limit'], true) || ! empty($reply['beyond'])
            || ($mode === 'router' && ($reply['tool'] ?? null) === null && ($reply['denied'] ?? null) === null);
    }

    /**
     * After a switch the brain sees only the turns made after it. The brief of a carry switch takes
     * the place of the summary of the earlier turns. With no brief, no summary is passed.
     *
     * @param  list<array{role: string, text: string}>  $history
     * @param  array<string, mixed>  $chat
     * @return array{0: list<array{role: string, text: string}>, 1: array<string, mixed>}
     */
    private function since(object $pick, array $history, array $chat): array
    {
        $seq = Schema::hasColumn('assistant_messages', 'seq');
        // The one conversation stores the words of this turn before the answer, with a place: they are counted too, so one is taken off.
        $placed = $seq ? DB::table('assistant_messages')->where('conversation_id', $pick->conversation_id)->where('seq', '>', (int) $pick->since_seq)->count() : 0;
        // The late answer of the coding agent and the turns from before the place numbers have no place. Those are counted by their time from the switch.
        $unplaced = $pick->switched_at === null ? 0 : DB::table('assistant_messages')->where('conversation_id', $pick->conversation_id)
            ->when($seq, fn ($q) => $q->whereNull('seq'))->where('created_at', '>=', $pick->switched_at)->count();
        $keep = max(0, $placed - 1) + $unplaced;
        $history = $keep === 0 ? [] : array_slice($history, -$keep);
        $brief = trim((string) ($pick->brief ?? ''));
        // W-1113: the older lines of a saved conversation were said before the switch, so they are not passed on.
        unset($chat['earlier']);
        $chat['summary'] = $brief === '' ? null
            : 'A brief from '.$this->nameOf((string) $pick->user_id, (string) ($pick->brief_from ?? '')).", written when this conversation was switched to you. Read it first:\n".$brief;

        return [$history, $chat];
    }

    /**
     * Switches the conversation, or refuses in plain words.
     *
     * @param  list<array{role: string, text: string}>  $history
     * @param  array<string, mixed>  $chat
     * @return array<string, mixed>
     */
    private function switchTo(string $userId, string $conversation, string $message, array $history, array $chat): array
    {
        $p = self::parse($message);
        $brains = $this->roster->keyed($userId);
        $pick = $this->roster->pick($userId, $conversation);
        $from = $this->roster->current($userId, $conversation);
        if ($p['target'] === 'back') {
            $to = $pick !== null && is_string($pick->previous) ? $pick->previous : null;
            if ($to === null || ! isset($brains[$to])) {
                return $this->line(__('This conversation has no earlier brain to switch back to.'), 'no-earlier');
            }
        } else {
            $to = $this->roster->find($userId, $p['target']);
            if ($to === null) {
                return $this->line(__('You have no connection called :target. Your connections are under Settings, Assistant voices.', ['target' => mb_substr($p['target'], 0, 60)]), 'no-connection');
            }
        }
        if (! $brains[$to]['switchable']) {
            return $this->line(__('A conversation cannot be switched to :name. Choose one of your own connections.', ['name' => $brains[$to]['name']]), 'not-switchable');
        }
        if ($to === $from) {
            return $this->line(__('This conversation already uses :name.', ['name' => $brains[$to]['name']]), null, $to);
        }
        $brief = null;
        if ($p['carry']) {
            // The brain being left sees what it saw before: the turns since its own switch and its own brief.
            [$h, $c] = $pick !== null ? $this->since($pick, $history, $chat) : [$history, $chat];
            $brief = $this->brief($userId, $from, $h, is_string($c['summary'] ?? null) ? $c['summary'] : null);
        }
        $revision = Schema::hasColumn('assistant_conversations', 'revision')
            ? (int) DB::table('assistant_conversations')->where('id', $conversation)->where('user_id', $userId)->value('revision') : 0;
        $values = ['brain' => $to, 'previous' => $from, 'brief' => $brief, 'brief_from' => $brief !== null ? $from : null,
            'since_seq' => $revision, 'switched_at' => now(), 'updated_at' => now()];
        if ($pick !== null) {
            DB::table('assistant_brain_switches')->where('id', $pick->id)->update($values);
        } else {
            DB::table('assistant_brain_switches')->insert($values + ['id' => (string) Str::uuid(), 'conversation_id' => $conversation, 'user_id' => $userId, 'created_at' => now()]);
        }

        return $this->line($brief !== null ? __('Switched to :name, with a short brief of what we said.', ['name' => $brains[$to]['name']]) : __('Switched to :name.', ['name' => $brains[$to]['name']]), null, $to);
    }

    /**
     * The brief the brain being left writes. A model brain writes it with the summary call. The rules,
     * the node's model and a model that does not answer give the last turns as short plain lines.
     * Either way it is bounded in length and no secret value is kept.
     *
     * @param  list<array{role: string, text: string}>  $history
     */
    private function brief(string $userId, string $from, array $history, ?string $earlier): ?string
    {
        $max = max(200, (int) config('assistant.brain_voices.brief_chars', 1500));
        if ($history === [] && trim((string) $earlier) === '') {
            return null;
        }
        $text = null;
        if (in_array($from, [BrainRoster::LOCAL, BrainRoster::OWN], true) || BrainRoster::named($from)) {
            $made = rescue(fn () => app(AssistantService::class)->summarize($userId, $earlier, $history, BrainRoster::choiceFor($from)), null, false);
            $text = is_array($made) ? trim((string) ($made['text'] ?? '')) : null;
        }
        if ($text === null || $text === '') {
            $lines = [];
            if (trim((string) $earlier) !== '') {
                $lines[] = Str::limit(trim((string) $earlier), (int) ($max / 3), '...');
            }
            foreach (array_slice($history, -8) as $h) {
                $lines[] = (($h['role'] ?? '') === 'assistant' ? 'Assistant: ' : 'Person: ').Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) ($h['text'] ?? ''))), 160, '...');
            }
            $text = implode("\n", $lines);
        }
        $text = mb_substr(TurnRedactor::text($text), 0, $max);

        return trim($text) === '' ? null : $text;
    }

    private function nameOf(string $userId, string $key): string
    {
        return $key !== '' ? (string) ($this->roster->keyed($userId)[$key]['name'] ?? 'the brain before') : 'the brain before';
    }

    /** @return array{text: string, mode: string, tool: null, denied: ?string, voice_brain?: string} */
    private function line(string $text, ?string $denied, ?string $brain = null): array
    {
        return ['text' => $text, 'mode' => self::MODE, 'tool' => null, 'denied' => $denied] + ($brain !== null ? ['voice_brain' => $brain] : []);
    }
}
