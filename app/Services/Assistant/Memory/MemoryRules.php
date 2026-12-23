<?php

namespace App\Services\Assistant\Memory;

use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\Memories;
use App\Services\Assistant\TurnRedactor;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane context-memory (W-0558). The rules around what the assistant keeps and sends.
 *
 *  1. Remember without asking: the person picks kinds of memory on the settings page. A proposal of
 *     such a kind is kept at once. Every other proposal waits for the person.
 *  2. Where nothing is kept: a turn on a shared display, a turn that read a locked item, and any text
 *     that names a locked item. Page text is refused in Memories::propose.
 *  3. The source turn: the words the memory came from are sealed with the person's own key, beside
 *     the memory, so the person can see where each memory came from.
 *  4. The size cap: the memories sent with one turn, pinned first, never longer than PROMPT_CHARS.
 */
class MemoryRules
{
    /** The most characters of memory lines sent with one turn. */
    public const PROMPT_CHARS = 1200;

    /** The most characters of the source turn kept beside a memory. */
    public const TURN_CHARS = 500;

    /** What the assistant says when a write is asked for on a shared display. */
    public const SHARED = 'On a shared display I do not change your memory, because other people may be speaking. Say it on your own device, or use Settings, Memory.';

    /** What the assistant says when the text names something in the locked area. */
    public const LOCKED = 'That names something in your locked area. Locked items are never kept in memory.';

    /**
     * The kinds this person lets the assistant keep without asking. Empty until the person picks some.
     *
     * @return list<string>
     */
    public function autoKinds(string $uid): array
    {
        $row = DB::table('assistant_memory_settings')->where('user_id', $uid)->first();
        $raw = $row !== null && property_exists($row, 'auto_kinds') ? (string) ($row->auto_kinds ?? '') : '';
        $list = json_decode($raw, true);

        return is_array($list) ? array_values(array_intersect(Memories::KINDS, $list)) : [];
    }

    /**
     * Store the kinds this person lets the assistant keep without asking. Unknown kinds are dropped.
     *
     * @param  list<string>  $kinds
     * @return list<string> the kinds now stored
     *
     * @throws \DomainException when the box has no column for the choice yet
     */
    public function setAutoKinds(string $uid, array $kinds): array
    {
        if (! Schema::hasColumn('assistant_memory_settings', 'auto_kinds')) {
            throw new \DomainException(__('This box needs its database update before this choice can be saved.'));
        }
        $kinds = array_values(array_intersect(Memories::KINDS, $kinds));
        $value = json_encode($kinds);
        if (DB::table('assistant_memory_settings')->where('user_id', $uid)->exists()) {
            DB::table('assistant_memory_settings')->where('user_id', $uid)->update(['auto_kinds' => $value, 'updated_at' => now()]);
        } else {
            DB::table('assistant_memory_settings')->insert(['user_id' => $uid, 'enabled' => true, 'auto_kinds' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $kinds;
    }

    /**
     * Why the assistant may not keep this text now, or null when it may.
     * $shared is true for a turn on a shared display.
     */
    public function refusal(string $uid, string $text, bool $shared): ?string
    {
        if ($shared) {
            return __(self::SHARED);
        }
        $locked = rescue(fn () => app(LockedAnswers::class), null, false);
        if ($locked === null) {
            return null;
        }
        // A turn that read a locked item may carry its words in any form. Nothing from it is kept.
        if ((bool) rescue(fn () => $locked->used(), false, false)) {
            return __(self::LOCKED);
        }
        // A text that names a locked item is refused. When the lock cannot be read, the text is refused too.
        if ((bool) rescue(fn () => $locked->mentions($uid, $text), true, false)) {
            return __(self::LOCKED);
        }

        return null;
    }

    /**
     * The sealed columns of the source turn for one memory row, or none when the box has no column
     * for it or there is no turn. Secret values in the words are replaced before sealing.
     *
     * @return array<string, string>
     */
    public function sealTurn(string $uid, string $memoryId, ?string $said): array
    {
        $said = trim((string) $said);
        if ($said === '' || ! Schema::hasColumn('assistant_memories', 'source_turn')) {
            return [];
        }
        $plain = mb_substr(TurnRedactor::text((string) preg_replace('/\s+/u', ' ', $said)), 0, self::TURN_CHARS);
        $sealed = CredentialVault::seal('user', $uid, $memoryId.':turn', $plain);

        return ['source_turn' => $sealed['ciphertext'], 'source_turn_key' => $sealed['wrapped_key']];
    }

    /** The source turn of a stored row, opened for its owner. Null when there is none or it cannot be opened. */
    public static function openTurn(object $row): ?string
    {
        if (! property_exists($row, 'source_turn') || empty($row->source_turn) || empty($row->source_turn_key)) {
            return null;
        }

        return rescue(fn () => CredentialVault::open((object) [
            'id' => $row->id.':turn', 'user_id' => $row->user_id, 'ciphertext' => $row->source_turn,
            'wrapped_key' => $row->source_turn_key, 'owner_type' => $row->owner_type ?? 'user', 'owner_id' => $row->owner_id ?? $row->user_id,
        ]), null, false);
    }

    /**
     * The memories that go with one turn: pinned first, then in the order of the recall, and never
     * more lines than fit in PROMPT_CHARS.
     *
     * @param  list<array<string, mixed>>  $found
     * @return list<array<string, mixed>>
     */
    public function fit(array $found): array
    {
        $pinned = array_values(array_filter($found, fn ($m) => ! empty($m['pinned'])));
        $rest = array_values(array_filter($found, fn ($m) => empty($m['pinned'])));
        $out = [];
        $used = 0;
        foreach (array_merge($pinned, $rest) as $m) {
            $size = mb_strlen(self::line($m)) + 1;
            if ($used + $size > self::PROMPT_CHARS) {
                continue;
            }
            $used += $size;
            $out[] = $m;
        }

        return $out;
    }

    /** One memory as the line the model reads. */
    public static function line(array $m): string
    {
        return '- ('.($m['kind'] ?? 'fact').') '.($m['text'] ?? '');
    }
}
