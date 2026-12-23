<?php

namespace App\Services\Drafts;

use App\Support\SecretVault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0592 - the draft store of one person.
 *
 * A draft is the unsent text of a message, a post or a mail. It belongs to one person and is
 * read only with that person's id. The text is sealed with the person's own key. Nothing here
 * writes to a log, to the audit chain or to another node. DraftRules decides what may be kept.
 *
 * Every query starts from the person's id and has a limit.
 */
class Drafts
{
    private const TABLE = 'personal_drafts';

    /**
     * The draft of one person for one key, or null.
     *
     * @return array{key: string, text: string, fields: array<string, string>, at: string}|null
     */
    public function read(string $userId, string $key): ?array
    {
        if (DraftRules::checkKey($key) !== null) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('user_id', $userId)->where('draft_key', $key)->first();
        if ($row === null) {
            return null;
        }
        // A draft past its keep time is removed when it is asked for, and is not given.
        if (Carbon::parse($row->updated_at)->lt($this->cutoff())) {
            DB::table(self::TABLE)->where('id', $row->id)->delete();

            return null;
        }
        $data = json_decode((string) SecretVault::open($this->seal($userId), (string) $row->sealed), true);
        if (! is_array($data) || ! is_string($data['text'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ((array) ($data['fields'] ?? []) as $name => $value) {
            if (is_string($value) && ! DraftRules::nameDenied((string) $name)) {
                $fields[(string) $name] = $value;
            }
        }

        return ['key' => $key, 'text' => $data['text'], 'fields' => $fields, 'at' => Carbon::parse($row->updated_at)->toIso8601String()];
    }

    /**
     * The time of the draft of one person for one key, or null when there is none. No text is
     * read. The Continue record asks this, so it can offer a draft without carrying its text.
     */
    public function savedAt(string $userId, string $key): ?string
    {
        if (DraftRules::checkKey($key) !== null) {
            return null;
        }
        $at = DB::table(self::TABLE)->where('user_id', $userId)->where('draft_key', $key)
            ->where('updated_at', '>=', $this->cutoff())->limit(1)->value('updated_at');

        return $at === null ? null : Carbon::parse($at)->toIso8601String();
    }

    /**
     * The draft keys of one person, newest first. No text is read.
     *
     * @return list<array{key: string, at: string}>
     */
    public function keys(string $userId): array
    {
        return DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('updated_at', '>=', $this->cutoff())
            ->orderByDesc('updated_at')
            ->limit(DraftRules::MAX_PER_PERSON)
            ->get(['draft_key', 'updated_at'])
            ->map(fn ($row) => ['key' => (string) $row->draft_key, 'at' => Carbon::parse($row->updated_at)->toIso8601String()])
            ->all();
    }

    /**
     * Saves a draft. A refused draft is not stored and the answer says why. A draft with no
     * text and no filled field is removed.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array{saved: bool, at?: string, problem?: string, denied?: bool}
     */
    public function save(string $userId, string $key, string $text, array $fields = []): array
    {
        $refused = DraftRules::checkKey($key) ?? DraftRules::checkFields($fields);
        if ($refused !== null) {
            return ['saved' => false] + $refused;
        }
        if (strlen($text) > DraftRules::MAX_TEXT_BYTES) {
            return ['saved' => false, 'problem' => __('This text is too long to keep as a draft.'), 'denied' => false];
        }
        if (trim($text) === '' && array_filter($fields, fn ($value) => $value !== '') === []) {
            $this->forget($userId, $key);

            return ['saved' => false];
        }

        $now = now();
        $sealed = SecretVault::seal($this->seal($userId), (string) json_encode(['text' => $text, 'fields' => (object) $fields], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $change = ['sealed' => $sealed, 'updated_at' => $now];
        $own = fn () => DB::table(self::TABLE)->where('user_id', $userId)->where('draft_key', $key);
        if ($own()->update($change) === 0) {
            try {
                DB::table(self::TABLE)->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'draft_key' => $key, 'created_at' => $now] + $change);
            } catch (QueryException) {
                // Another session of the person made the row at the same moment. The newer text wins.
                $own()->update($change);
            }
            $this->trim($userId);
        }

        return ['saved' => true, 'at' => $now->toIso8601String()];
    }

    /** Removes one draft. Called on send and on discard. */
    public function forget(string $userId, string $key): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->where('draft_key', $key)->delete();
    }

    /** Removes every draft of one person. Called when the account is deleted. */
    public function forgetPerson(string $userId): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->delete();
    }

    /**
     * Removes drafts older than the keep time, on the whole node. It works in small groups and
     * stops after `$rounds` groups, so one call is short. Returns the number removed.
     */
    public function removeOld(int $rounds = 40, int $group = 500): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }
        $removed = 0;
        for ($i = 0; $i < $rounds; $i++) {
            $ids = DB::table(self::TABLE)->where('updated_at', '<', $this->cutoff())->orderBy('updated_at')->limit($group)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $removed += DB::table(self::TABLE)->whereIn('id', $ids)->delete();
        }

        return $removed;
    }

    /** Keeps one person inside the limits: old drafts go, and the oldest go when there are too many. */
    private function trim(string $userId): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->where('updated_at', '<', $this->cutoff())->delete();
        $extra = DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->skip(DraftRules::MAX_PER_PERSON)
            ->take(DraftRules::MAX_PER_PERSON)
            ->pluck('id')
            ->all();
        if ($extra !== []) {
            DB::table(self::TABLE)->where('user_id', $userId)->whereIn('id', $extra)->delete();
        }
    }

    private function cutoff(): Carbon
    {
        return now()->subDays(DraftRules::KEEP_DAYS);
    }

    /** The name the person's draft key is made from. A draft sealed for one person does not open for another. */
    private function seal(string $userId): string
    {
        return 'draft:'.$userId;
    }
}
