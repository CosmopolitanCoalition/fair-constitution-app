<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\AssistantRights;
use App\Services\Assistant\Sessions\ConversationRows;
use App\Services\Assistant\Sessions\EarlierTurns;
use App\Services\Assistant\Sessions\SharedSessions;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use Illuminate\Support\Facades\DB;

/**
 * A saved chat: one conversation that keeps its thread however long it runs (W-1113).
 *
 * It uses the storage of the main conversation (OneConversation), so a saved chat has the same
 * removal of secret values and ballot choices, the same check for locked items and the same place
 * numbers. It uses the same compaction (ConversationUpkeep): the older messages fold into a summary
 * by the context size of the model. The messages themselves are never removed. Each turn sends the
 * standing instruction of the assistant, the summary, the few earlier lines that share words with
 * the new message (EarlierTurns), and the newest messages.
 */
class Conversations
{
    /** The messages one read returns to a screen. */
    public const PAGE = OneConversation::PAGE;

    public function __construct(
        private readonly AssistantService $assistant,
        private readonly OneConversation $one,
        private readonly ConversationUpkeep $upkeep,
        private readonly AssistantBook $book,
        private readonly BrainRoster $roster,
    ) {}

    /**
     * Answer one message in a conversation and store both sides. $commands marks a typed message: the fixed
     * commands run first (lane wj-typed-acts). A spoken turn already ran them in the voice controller.
     *
     * @param  array{id: ?string, kind: string}|null  $device
     * @param  array<string, mixed>  $chat  extra facts for AssistantService::reply, for example the household of a shared display
     */
    public function turn(object $conversation, string $userId, string $message, bool $commands = false, ?array $device = null, array $chat = []): array
    {
        $shared = ConversationRows::shared($conversation);
        $assistant = $shared ? $this->book->of($conversation) : $this->book->adopt($conversation, $userId);
        if ($shared) {
            // The right is asked again here, whoever calls. An answer made for a person who left a moment ago is not started.
            abort_unless(app(AssistantRights::class)->talks($conversation, $userId), 403, __('You can read this assistant. You cannot write to it.'));
            $conversation = clone $conversation;
            $conversation->brain = app(SharedSessions::class)->brain((string) $assistant->id, $userId);
            $chat['model_note'] = app(SharedSessions::class)->modelNote($assistant, $conversation->brain);
        }
        if ($assistant !== null) {
            $chat['session'] = app(SharedSessions::class)->scope($assistant, $conversation, $userId);
        }
        $device ??= $this->one->device(null);
        $channel = ($chat['channel'] ?? null) === 'spoken' ? 'spoken' : 'typed';
        $turn = $this->one->begin($userId, $message, $channel, $device, [], $conversation);
        $earlier = $turn['ballot'] ? [] : rescue(fn () => app(EarlierTurns::class)->lines($conversation, $message, $turn['said_id']), [], false);
        $carried = ['role' => $assistant !== null ? $assistant->directive : ($conversation->role_text ?? null)] + $this->one->carried($turn);
        $reply = $this->assistant->reply($userId, $message, $turn['history'], ['commands' => $commands, 'earlier' => $earlier] + $chat + $carried);
        $reply = $this->one->finish($turn, $userId, $reply, $channel, $device);
        if ($assistant !== null) {
            $this->book->touch((string) $assistant->id);
        }

        return $reply;
    }

    /**
     * Fold the older messages into the summary now. The newest messages stay whole.
     *
     * @return string|null a message when nothing was done
     */
    public function compact(object $conversation, string $userId): ?string
    {
        if (! $this->upkeep->ready() || $this->upkeep->plan($conversation, $userId, true) === null) {
            return __('This conversation is short. There is nothing to summarize yet.');
        }
        if (! $this->upkeep->fold((string) $conversation->id, $userId, true)) {
            return __('No model is connected, or it did not answer. The conversation is unchanged.');
        }
        // A long conversation folds in parts. The queue takes the next part.
        $this->upkeep->carryOn((string) $conversation->id, $userId);

        return null;
    }

    /**
     * One page of the messages, the oldest first. Without $before it is the newest page. With the id
     * of a message it is the page just before that message.
     *
     * @return array{messages: list<object>, older: bool}
     */
    public function page(object $conversation, ?string $before = null): array
    {
        $placed = $this->one->ready();
        $place = $placed ? 'coalesce(seq, 0)' : '0';
        $q = DB::table('assistant_messages')->where('conversation_id', $conversation->id);
        if ($before !== null) {
            $at = DB::table('assistant_messages')->where('conversation_id', $conversation->id)->where('id', $before)
                ->selectRaw("id, role, created_at, $place as place")->first();
            if ($at === null) {
                return ['messages' => [], 'older' => false];
            }
            // The same order as below, as a condition. The first line lets the index on the time do the work.
            $q->where('created_at', '<=', $at->created_at)->where(fn ($w) => $w->where('created_at', '<', $at->created_at)
                ->orWhereRaw("$place < ?", [(int) $at->place])
                ->orWhere(fn ($s) => $s->whereRaw("$place = ?", [(int) $at->place])->where(fn ($r) => $r->where('role', '>', $at->role)
                    ->orWhere(fn ($i) => $i->where('role', $at->role)->where('id', '<', $at->id)))));
        }
        // Messages from before the place numbers have times of one second only: the question comes before its answer.
        $rows = $q->orderByDesc('created_at')->orderByRaw("$place desc")->orderBy('role')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $older = $rows->count() > self::PAGE;

        return ['messages' => $rows->take(self::PAGE)->reverse()->values()->all(), 'older' => $older];
    }

    /** The conversation as a screen shows it: with the standing instruction and the keep rule of its assistant, and the model that answers it now. */
    public function shown(object $conversation, string $userId): object
    {
        $c = clone $conversation;
        $assistant = $this->book->of($c);
        $c->role_text = $assistant !== null ? $assistant->directive : ($c->role_text ?? null);
        $c->keep = $assistant->keep ?? AssistantBook::KEPT;
        $c->assistant = $assistant === null ? null : ['id' => (string) $assistant->id, 'name' => $assistant->name, 'subject' => $assistant->subject];
        // A spoken or typed switch of the model comes before the saved choice.
        $c->brain = $this->roster->pick($userId, (string) $c->id)->brain ?? $c->brain ?? null;

        return $c;
    }

    /** The model connections a conversation of this person can be set to. */
    public function brains(string $userId): array
    {
        return array_values(array_map(fn ($b) => ['key' => $b['key'], 'name' => $b['name'], 'model' => $b['model']],
            array_filter($this->roster->brains($userId), fn ($b) => $b['switchable'])));
    }

    /** May the conversation be set to this model choice? Empty follows the setting of the person. */
    public function takesBrain(string $userId, ?string $brain): bool
    {
        return in_array($brain, [null, '', 'main', 'local', 'agent'], true) || in_array($brain, array_column($this->brains($userId), 'key'), true);
    }

    /**
     * Change a conversation and its assistant. The title, the standing instruction, the model and
     * the keep rule can change. Only the fields given are changed.
     *
     * @param  array{title?: string, role_text?: ?string, brain?: ?string, keep?: string}  $changes
     */
    public function change(object $conversation, string $userId, array $changes): void
    {
        $assistant = $this->book->adopt($conversation, $userId);
        $set = array_intersect_key($changes, ['title' => 1]);
        if (array_key_exists('role_text', $changes) && $assistant === null) {
            $set['role_text'] = $changes['role_text'];
        }
        $brain = array_key_exists('brain', $changes) ? ($changes['brain'] ?: null) : null;
        $moved = array_key_exists('brain', $changes) && $brain !== $this->shown($conversation, $userId)->brain;
        if ($moved) {
            $set['brain'] = $brain;
            if ($this->roster->ready()) {
                // A switch said earlier in this conversation would win over the new choice, so it ends here.
                DB::table('assistant_brain_switches')->where('conversation_id', $conversation->id)->where('user_id', $userId)->delete();
            }
        }
        if ($set !== []) {
            DB::table('assistant_conversations')->where('id', $conversation->id)->where('user_id', $userId)->update($set + ['updated_at' => now()]);
        }
        if ($assistant !== null) {
            $this->book->update((string) $assistant->id, (array_key_exists('role_text', $changes) ? ['directive' => $changes['role_text']] : [])
                + ($moved ? ['brain' => $brain] : []) + array_intersect_key($changes, ['keep' => 1]));
        }
    }
}
