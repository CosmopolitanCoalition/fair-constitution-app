<?php

namespace App\Services\Routines;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0755 - the incoming hook address of a routine.
 *
 * The node makes a secret of 48 letters and numbers. The address holds the secret and is shown
 * once; only its sha256 hash and its last four letters are kept. A call to the address starts the
 * routine as the person who saved it last. The call sends at most a small JSON object of plain
 * values. The values are data: they are checked against a strict shape, kept at trigger.data and
 * never read as an instruction. The caller learns only that the call was taken, never what the
 * routine said, because the steps read the owner's own data.
 *
 * This replaces an outside workflow service for incoming calls: the node needs no other program.
 */
final class RoutineHooks
{
    public const SECRET_LENGTH = 48;

    /** The most values a call may send, at the top and inside one object. */
    public const MAX_KEYS = 20;

    /** The longest text value a call may send. */
    public const MAX_TEXT = 300;

    /** The largest body a call may send, in bytes. */
    public const MAX_BYTES = 8192;

    /**
     * Makes a new hook address for the routine, in place of any old one. Returns the address path
     * with the secret, shown to the person once, or a sentence.
     */
    public function make(string $userId, string $routineId): string|array
    {
        if (! RoutineFlow::ready()) {
            return __('This box needs a database update before a routine can have a hook address.');
        }
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return __('That routine is gone.');
        }
        $secret = Str::random(self::SECRET_LENGTH);
        DB::table('routines')->where('id', $r->id)->update(['hook_hash' => hash('sha256', $secret), 'hook_hint' => substr($secret, -4), 'updated_at' => now()]);

        return ['path' => '/hooks/routines/'.$secret, 'hint' => substr($secret, -4)];
    }

    /** Removes the hook address of the routine. False when the person may not change it. */
    public function remove(string $userId, string $routineId): bool
    {
        if (! RoutineFlow::ready()) {
            return false;
        }
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return false;
        }
        DB::table('routines')->where('id', $r->id)->update(['hook_hash' => null, 'hook_hint' => null, 'updated_at' => now()]);

        return true;
    }

    /**
     * A call to a hook address. Returns "started", "unknown" (no switched-on routine has this
     * secret), "refused" (the body is not in the allowed shape) or "not_run" (the person who saved
     * it may no longer run it).
     */
    public function receive(string $secret, string $body): string
    {
        if (! RoutineFlow::ready() || ! preg_match('/^[A-Za-z0-9]{'.self::SECRET_LENGTH.'}$/', $secret)) {
            return 'unknown';
        }
        $r = DB::table('routines')->where('hook_hash', hash('sha256', $secret))->whereNull('deleted_at')->where('enabled', true)->first(['id', 'user_id']);
        if (! $r) {
            return 'unknown';
        }
        $data = self::check($body);
        if (! is_array($data)) {
            return 'refused';
        }

        return app(Routines::class)->run((string) $r->user_id, (string) $r->id, 'hook', null, ['data' => $data]) === null ? 'not_run' : 'started';
    }

    /**
     * The body of a call as checked data, or null when it is not in the allowed shape: empty, or a
     * JSON object whose keys are small words and whose values are plain values or one level of
     * objects of plain values.
     *
     * @return array<string, mixed>|null
     */
    public static function check(string $body): ?array
    {
        if (trim($body) === '') {
            return [];
        }
        if (strlen($body) > self::MAX_BYTES) {
            return null;
        }
        try {
            $d = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($d) || ($d !== [] && array_is_list($d))) {
            return null;
        }

        return self::object($d, true);
    }

    /** @return array<string, mixed>|null */
    private static function object(array $d, bool $top): ?array
    {
        if (count($d) > self::MAX_KEYS) {
            return null;
        }
        $out = [];
        foreach ($d as $k => $v) {
            if (! is_string($k) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k)) {
                return null;
            }
            if (is_array($v)) {
                if (! $top || ($v !== [] && array_is_list($v))) {
                    return null;
                }
                $inner = self::object($v, false);
                if ($inner === null) {
                    return null;
                }
                $out[$k] = $inner;
            } elseif (is_string($v)) {
                if (mb_strlen($v) > self::MAX_TEXT) {
                    return null;
                }
                $out[$k] = $v;
            } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
                $out[$k] = $v;
            } else {
                return null;
            }
        }

        return $out;
    }
}
