<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;

/**
 * What a service said about the thing a person chose (the Page ID), at the last test that asked for it.
 *
 * A saved ID is not a working ID. The test of a service can read the chosen thing ("ping": "/{page_id|me}").
 * When the service refuses it, the settings keep the refused value under "_refused", so the guided setup
 * does not show the choice as done. Another value, or a good test, ends the refusal.
 */
final class ChoiceAnswers
{
    private const KEY = '_refused';

    /** Codes of Meta that speak of the sign-in, of too many calls or of a fault, and not of the chosen thing. */
    private const NOT_THE_CHOICE = [1, 2, 4, 17, 32, 102, 190, 613];

    /**
     * The settings after one answer of the test.
     *
     * @param  string  $ping  the path of the test, with its settings still as names
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function after(array $config, string $ping, Response $r): array
    {
        preg_match_all('/\{([a-z_]+)/', $ping, $m);
        $asked = array_filter(array_unique($m[1]), fn ($k) => trim((string) ($config[$k] ?? '')) !== '');
        $refuses = $r->clientError() && ! in_array($r->status(), [401, 429], true) && ! in_array($r->json('error.code'), self::NOT_THE_CHOICE, true);
        if ($asked === [] || ! ($r->successful() || $refuses)) {
            return $config; // the answer says nothing about the chosen thing
        }
        $kept = array_diff_key((array) ($config[self::KEY] ?? []), array_flip($asked));
        foreach ($refuses ? $asked : [] as $k) {
            $kept[$k] = trim((string) $config[$k]);
        }
        unset($config[self::KEY]);

        return $kept === [] ? $config : $config + [self::KEY => $kept];
    }

    /**
     * Keep what one test showed: the refusal of the chosen thing, or its end, and the name of the account when the box
     * had none. A test can take seconds. The settings are read again here, so a setting that a person changed while the
     * service was asked stays as the person set it.
     *
     * @param  array<string, mixed>  $asked  the settings the test was made with
     */
    public static function keep(string $table, string $id, array $asked, string $ping, Response $r, ?string $account): void
    {
        $answer = self::after($asked, $ping, $r);
        if ($answer === $asked && $account === null) {
            return;
        }
        DB::transaction(function () use ($table, $id, $answer, $account) {
            $old = json_decode((string) DB::table($table)->where('id', $id)->lockForUpdate()->value('config'), true) ?: [];
            $new = array_diff_key($old, [self::KEY => 1]) + array_intersect_key($answer, [self::KEY => 1]);
            if ($account !== null && empty($new['_account'])) {
                $new['_account'] = $account;
            }
            if ($new !== $old) {
                DB::table($table)->where('id', $id)->update(['config' => json_encode($new)]);
            }
        });
    }

    /**
     * The settings whose present value the service refused at the last test.
     *
     * @return list<string>
     */
    public static function refused(array $config): array
    {
        return array_keys(array_filter((array) ($config[self::KEY] ?? []), fn ($v, $k) => $v === trim((string) ($config[$k] ?? '')), ARRAY_FILTER_USE_BOTH));
    }
}
