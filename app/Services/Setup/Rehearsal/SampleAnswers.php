<?php

namespace App\Services\Setup\Rehearsal;

/**
 * Setup flow wave V1: the sample values every step handler uses in sample().
 * They are made up. Each address is under example.org, which is reserved for examples.
 */
final class SampleAnswers
{
    /** @return array{name: string, email: string, timezone: string, locale: string} */
    public static function person(): array
    {
        return ['name' => 'Sam Rivera', 'email' => 'sam@example.org', 'timezone' => 'Europe/Warsaw', 'locale' => 'en'];
    }

    /** @return array{name: string, link_name: string} */
    public static function box(): array
    {
        return ['name' => __('Rivera home'), 'link_name' => 'home.rivera'];
    }

    /** A household of four. @return list<array{name: string, email: ?string, role: string, relation: string}> */
    public static function household(): array
    {
        return [
            ['name' => 'Sam Rivera', 'email' => 'sam@example.org', 'role' => 'adult', 'relation' => 'me'],
            ['name' => 'Alex Rivera', 'email' => 'alex@example.org', 'role' => 'adult', 'relation' => 'partner'],
            ['name' => 'Kim Rivera', 'email' => 'kim@example.org', 'role' => 'child', 'relation' => 'daughter'],
            ['name' => 'Jo Park', 'email' => 'jo@example.org', 'role' => 'guest', 'relation' => 'friend'],
        ];
    }

    /** Two community boxes, as a search shows them. @return list<array{name: string, address: string, runs: string}> */
    public static function communities(): array
    {
        return [
            ['name' => __('Riverside neighbours'), 'address' => 'https://riverside.example.org', 'runs' => __('Riverside residents group')],
            ['name' => __('Old Town community'), 'address' => 'https://oldtown.example.org', 'runs' => __('Old Town council of residents')],
        ];
    }
}
