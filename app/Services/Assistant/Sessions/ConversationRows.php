<?php

namespace App\Services\Assistant\Sessions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * W-1113, lane 2 - which rows of a conversation a turn reads and writes.
 *
 * A personal conversation carries the id of its person, and every query names that person. A
 * conversation of a shared assistant carries no person: several people write in it, and each
 * message names who spoke. Its queries name the conversation alone. So a shared conversation is
 * loaded for one person only through find(), which asks AssistantRights first.
 */
final class ConversationRows
{
    /** Does this conversation belong to a shared assistant? A row that does not say so is a personal one. */
    public static function shared(object $conversation): bool
    {
        return property_exists($conversation, 'user_id') && $conversation->user_id === null && ($conversation->assistant_id ?? null) !== null;
    }

    /** The row of the conversation, for a change of it. */
    public static function row(object $conversation, string $userId): Builder
    {
        $q = DB::table('assistant_conversations')->where('id', $conversation->id);

        return self::shared($conversation) ? $q->whereNull('user_id') : $q->where('user_id', $userId);
    }

    /** The messages, or with another table the summaries, of the conversation. */
    public static function of(object $conversation, string $userId, string $table = 'assistant_messages'): Builder
    {
        $q = DB::table($table)->where('conversation_id', $conversation->id);

        return self::shared($conversation) ? $q : $q->where('user_id', $userId);
    }

    /**
     * The conversation, when this person may talk in it now: their own one, or one of a shared
     * assistant. The background work after a turn asks here again, so it stops with the membership.
     */
    public static function find(string $id, string $userId): ?object
    {
        $c = DB::table('assistant_conversations')->where('id', $id)->first();
        if ($c === null) {
            return null;
        }
        if (! self::shared($c)) {
            return (string) $c->user_id === $userId ? $c : null;
        }
        if (! app(AssistantRights::class)->talks($c, $userId)) {
            return null;
        }
        $c->brain = app(SharedSessions::class)->brain((string) $c->assistant_id, $userId);

        return $c;
    }

    /**
     * The names of the people who spoke, by id, as the app shows them.
     *
     * @param  iterable<object>  $messages
     * @return array<string, string>
     */
    public static function names(iterable $messages): array
    {
        $ids = [];
        foreach ($messages as $m) {
            if (($m->user_id ?? null) !== null) {
                $ids[(string) $m->user_id] = true;
            }
        }

        return self::people(array_keys($ids));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function people(array $ids): array
    {
        return $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->get()
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: ($u->name ?? ''))])->all();
    }

    /** The words of one message with the name of the person who said them, for a model that reads several people. */
    public static function said(object $message, array $names, string $text): string
    {
        $name = $message->role === 'user' ? trim((string) ($names[(string) ($message->user_id ?? '')] ?? '')) : '';

        return $name === '' ? $text : mb_substr($name, 0, 60).': '.$text;
    }
}
