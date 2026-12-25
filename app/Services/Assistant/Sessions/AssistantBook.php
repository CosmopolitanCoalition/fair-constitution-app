<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\OneConversation;
use App\Services\Assistant\ToolCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1113 - the record of the named assistants and the one owner of their storage.
 *
 * An assistant has an owner, a name, a subject, a directive, a model choice and a keep rule. A
 * conversation points at its assistant. The directive of a linked conversation is read here, from
 * its assistant, and nowhere else.
 *
 * A saved chat made before this lane has no assistant. It becomes a personal assistant when its
 * person opens the list, writes in it or changes it. Only the row of the conversation is changed.
 * No message is read. The drawer conversation (OneConversation::MAIN) is not a saved chat and gets
 * no assistant while it is the current one.
 *
 * Keep rules. A kept assistant never expires. A throwaway assistant is deleted with its
 * conversations after THROWAWAY_DAYS without use. A throwaway one can be made kept, not the other
 * way round, so nothing a person kept can start to expire.
 *
 * This class stores and reads. It does not decide who may use an assistant of a household, an
 * organization or a community: every method here that takes a person works on that person's own
 * assistants only.
 */
class AssistantBook
{
    public const PERSON = 'person';

    public const OWNER_KINDS = [self::PERSON, 'household', 'organization', 'community'];

    public const KEPT = 'kept';

    public const THROWAWAY = 'throwaway';

    /** The days without use after which a throwaway assistant is deleted. */
    public const THROWAWAY_DAYS = 7;

    /** The longest directive. The model reads the same length (AssistantService::instructions). */
    public const DIRECTIVE_MAX = 2000;

    /** The most saved chats that get their assistant in one request. */
    private const ADOPT = 100;

    /** True once this process has seen the table. A no is read again on the next call. */
    private static bool $ready = false;

    public function ready(): bool
    {
        if (! self::$ready || app()->runningUnitTests()) {
            self::$ready = (bool) rescue(fn () => Schema::hasTable('assistants') && Schema::hasColumn('assistant_conversations', 'assistant_id'), false, false);
        }

        return self::$ready;
    }

    /**
     * Make an assistant.
     *
     * @param  array{name?: ?string, subject?: ?string, directive?: ?string, brain?: ?string, keep?: ?string, template?: ?string, tool_groups?: ?list<string>}  $values
     */
    public function create(string $ownerKind, string $ownerId, ?string $madeBy, array $values = []): string
    {
        if (! in_array($ownerKind, self::OWNER_KINDS, true)) {
            throw new \InvalidArgumentException($ownerKind);
        }
        $id = (string) Str::uuid();
        DB::table('assistants')->insert(self::clean($values) + self::groups($values) + AssistantRights::defaults($ownerKind) + [
            'id' => $id, 'owner_kind' => $ownerKind, 'owner_id' => $ownerId, 'made_by' => $madeBy,
            'keep' => ($values['keep'] ?? null) === self::THROWAWAY ? self::THROWAWAY : self::KEPT,
            'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The assistant of a conversation, or null when it has none. */
    public function of(object $conversation): ?object
    {
        $id = $conversation->assistant_id ?? null;

        return $id === null ? null : $this->find((string) $id);
    }

    /** One assistant that is not deleted. It says nothing about who may use it: AssistantRights does. */
    public function find(string $id): ?object
    {
        return ! Str::isUuid($id) || ! $this->ready() ? null : DB::table('assistants')->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** The assistant of a saved chat of this person. A chat with none gets a personal one, which takes over its role text. */
    public function adopt(object $conversation, string $userId): ?object
    {
        if (! $this->ready() || ($conversation->channel ?? null) === OneConversation::MAIN || (string) $conversation->user_id !== $userId) {
            return null;
        }
        if (($conversation->assistant_id ?? null) !== null) {
            return $this->of($conversation);
        }

        return DB::transaction(function () use ($conversation, $userId) {
            // The row is locked, so two requests that arrive together make one assistant.
            $c = DB::table('assistant_conversations')->where('id', $conversation->id)->where('user_id', $userId)->lockForUpdate()->first();
            if ($c === null || $c->channel === OneConversation::MAIN) {
                return null;
            }
            if ($c->assistant_id === null) {
                $c->assistant_id = $this->create(self::PERSON, $userId, $userId, ['directive' => $c->role_text ?? null, 'brain' => $c->brain ?? null]);
                // The time of the last use stays as it was, so the order of the list does not change.
                DB::table('assistants')->where('id', $c->assistant_id)->update(['last_used_at' => $c->updated_at]);
                DB::table('assistant_conversations')->where('id', $c->id)->update(['assistant_id' => $c->assistant_id, 'role_text' => null]);
            }

            return $this->of($c);
        });
    }

    /** Give every saved chat of this person that has no assistant a personal one. At most ADOPT in one call. */
    public function adoptAll(string $userId): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table('assistant_conversations')->where('user_id', $userId)->where('channel', '!=', OneConversation::MAIN)
            ->whereNull('assistant_id')->whereNull('deleted_at')->orderByDesc('updated_at')->limit(self::ADOPT)->get();
        foreach ($rows as $c) {
            $this->adopt($c, $userId);
        }

        return $rows->count();
    }

    /** The standing instruction of a conversation: the directive of its assistant, or its own role text when it has none. */
    public function directive(object $conversation): ?string
    {
        $a = $this->of($conversation);

        return $a !== null ? $a->directive : ($conversation->role_text ?? null);
    }

    /**
     * Change the assistant. Only the fields given are changed.
     *
     * @param  array{name?: ?string, subject?: ?string, directive?: ?string, brain?: ?string, keep?: string, tool_groups?: ?list<string>}  $values
     */
    public function update(string $assistantId, array $values): void
    {
        $set = self::clean($values) + self::groups($values) + (($values['keep'] ?? null) === self::KEPT ? ['keep' => self::KEPT] : []);
        if ($set !== []) {
            DB::table('assistants')->where('id', $assistantId)->whereNull('deleted_at')->update($set + ['updated_at' => now()]);
        }
    }

    /** The assistant was used now. The keep rule of a throwaway one counts from this moment. */
    public function touch(string $assistantId): void
    {
        DB::table('assistants')->where('id', $assistantId)->update(['last_used_at' => now()]);
    }

    /** Remove a personal assistant that has no conversation left. A named one stays, with its directive and its memories: its person made it on purpose. */
    public function dropEmpty(?string $assistantId, string $userId): void
    {
        if ($assistantId === null || ! $this->ready() || DB::table('assistant_conversations')->where('assistant_id', $assistantId)->whereNull('deleted_at')->exists()) {
            return;
        }
        DB::table('assistants')->where('id', $assistantId)->where('owner_kind', self::PERSON)->where('owner_id', $userId)->whereNull('name')->whereNull('deleted_at')
            ->update(['deleted_at' => now()]);
    }

    /**
     * Delete the throwaway assistants with no use for THROWAWAY_DAYS, with their conversations and
     * messages. It works one assistant at a time, each in its own transaction, so a stop in the
     * middle costs one of them. Returns the number deleted.
     */
    public function sweep(int $limit = 1000): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $cut = now()->subDays(self::THROWAWAY_DAYS);
        $due = fn ($q) => $q->where('keep', self::THROWAWAY)->where('last_used_at', '<', $cut);
        $done = 0;
        foreach ($due(DB::table('assistants'))->orderBy('last_used_at')->limit($limit)->pluck('id') as $id) {
            $done += DB::transaction(function () use ($id, $due) {
                // Read again under a lock: the person may have used it or kept it a moment ago.
                if ($due(DB::table('assistants')->where('id', $id))->lockForUpdate()->first(['id']) === null) {
                    return 0;
                }
                foreach (DB::table('assistant_conversations')->where('assistant_id', $id)->pluck('id') as $c) {
                    foreach (['assistant_messages', 'assistant_conversation_summaries', 'assistant_brain_switches', 'assistant_conversation_people'] as $table) {
                        if (Schema::hasTable($table)) {
                            DB::table($table)->where('conversation_id', $c)->delete();
                        }
                    }
                    DB::table('assistant_conversations')->where('id', $c)->delete();
                }

                app(SessionMemories::class)->clear((string) $id);
                if (Schema::hasTable('assistant_marks')) {
                    DB::table('assistant_marks')->where('assistant_id', $id)->delete();
                }

                return DB::table('assistants')->where('id', $id)->delete();
            });
        }

        return $done;
    }

    /**
     * The tool list of an assistant, or null when it has none and every tool of the speaking person counts.
     * A list that cannot be read gives no tool at all.
     *
     * @return ?list<string>
     */
    public static function toolGroups(object $assistant): ?array
    {
        $raw = $assistant->tool_groups ?? null;
        if ($raw === null) {
            return null;
        }
        $list = json_decode((string) $raw, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{tool_groups?: ?string}
     */
    private static function groups(array $values): array
    {
        if (! array_key_exists('tool_groups', $values)) {
            return [];
        }

        return ['tool_groups' => is_array($values['tool_groups']) ? (string) json_encode(array_values(array_intersect(array_keys(ToolCatalog::TOOLKITS), $values['tool_groups']))) : null];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, ?string>
     */
    private static function clean(array $values): array
    {
        $out = [];
        foreach (['name' => 120, 'subject' => 200, 'directive' => self::DIRECTIVE_MAX, 'brain' => 80, 'template' => 40] as $field => $max) {
            if (array_key_exists($field, $values)) {
                $text = trim((string) $values[$field]);
                $out[$field] = $text === '' ? null : mb_substr($text, 0, $max);
            }
        }

        return $out;
    }
}
