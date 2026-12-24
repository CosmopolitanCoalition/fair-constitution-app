<?php

namespace App\Services\Tasks;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1109: who changes a task. A person, or an agent that acts for a person.
 *
 * An agent is a program with an API key of the person, named by the name of that key, or the
 * assistant of the person. A key that a paired device holds (a phone, a screen) is the person.
 */
final class TaskActor
{
    /** The stored name of the assistant. It is shown in the language of the reader (TaskBook::who). */
    public const ASSISTANT = 'assistant';

    private function __construct(public readonly string $kind, public readonly string $userId, public readonly ?string $name) {}

    public static function person(string $userId): self
    {
        return new self('person', $userId, null);
    }

    public static function agent(string $userId, string $name): self
    {
        return new self('agent', $userId, mb_substr(trim($name), 0, 120));
    }

    public static function assistant(string $userId): self
    {
        return self::agent($userId, self::ASSISTANT);
    }

    public static function of(Request $request): self
    {
        $userId = (string) $request->user()->getKey();
        $keyId = (string) $request->attributes->get('api_key_id', '');
        if ($keyId === '') {
            return self::person($userId);
        }
        if (Schema::hasTable('device_pairings') && DB::table('device_pairings')->where('api_key_id', $keyId)->exists()) {
            return self::person($userId);
        }

        return self::agent($userId, (string) DB::table('api_keys')->where('id', $keyId)->value('name'));
    }
}
