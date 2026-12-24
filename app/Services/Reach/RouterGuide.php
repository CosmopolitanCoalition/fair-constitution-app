<?php

namespace App\Services\Reach;

use App\Support\Words;

/**
 * Lane S2 (wn-reach-check) - the list of known routers and providers (resources/reach/routers.json)
 * and the choice of the entry that fits what the check found. The file holds English. An entry
 * handed out has its name, steps and notes in the language of the person.
 */
class RouterGuide
{
    public const KINDS = ['router', 'provider'];

    public const SIGNS = ['cgnat', 'double_nat'];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public static function path(): string
    {
        return resource_path('reach/routers.json');
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        if ($this->data === null) {
            $json = json_decode((string) @file_get_contents(self::path()), true);
            $this->data = is_array($json) ? $json : ['entries' => [], 'fallbacks' => []];
        }

        return $this->data;
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        return array_values(array_filter((array) ($this->data()['entries'] ?? []), 'is_array'));
    }

    /**
     * The schema faults of the file, empty when it is valid.
     *
     * @return list<string>
     */
    public function faults(): array
    {
        $faults = [];
        $data = $this->data();
        if (($data['schema'] ?? null) !== 1) {
            $faults[] = 'schema must be 1';
        }
        foreach (['box', 'gateway'] as $k) {
            if (! is_string($data['fallbacks'][$k] ?? null) || $data['fallbacks'][$k] === '') {
                $faults[] = "fallbacks.$k missing";
            }
        }
        $ids = [];
        $generic = 0;
        foreach ($this->entries() as $i => $e) {
            $id = (string) ($e['id'] ?? '');
            if (preg_match('/^[a-z0-9-_]+$/', $id) !== 1 || isset($ids[$id])) {
                $faults[] = "entry $i: bad or repeated id";
            }
            $ids[$id] = true;
            if (! in_array($e['kind'] ?? null, self::KINDS, true)) {
                $faults[] = "$id: kind";
            }
            if (! is_string($e['name'] ?? null) || $e['name'] === '') {
                $faults[] = "$id: name";
            }
            $words = $e['match']['words'] ?? null;
            $signs = $e['match']['signs'] ?? null;
            if ($words === null && $signs === null) {
                $faults[] = "$id: match";
            }
            if ($words !== null && (! is_array($words) || array_filter($words, fn ($w) => ! is_string($w) || $w === '') !== [])) {
                $faults[] = "$id: match.words";
            }
            if ($signs !== null && (! is_array($signs) || array_diff($signs, self::SIGNS) !== [])) {
                $faults[] = "$id: match.signs";
            }
            if ($words === [] && ($e['kind'] ?? null) === 'router') {
                $generic++;
            }
            foreach ((array) ($e['steps'] ?? []) as $way => $steps) {
                if (! in_array($way, ['open_ports', 'tunnel'], true) || ! is_array($steps) || array_filter($steps, fn ($s) => ! is_string($s) || $s === '') !== []) {
                    $faults[] = "$id: steps.$way";
                }
            }
            if (! is_array($e['notes'] ?? [])) {
                $faults[] = "$id: notes";
            }
        }
        if ($generic !== 1) {
            $faults[] = 'exactly one generic router entry (empty match.words) is needed';
        }

        return $faults;
    }

    /**
     * The router entry whose words appear in what the router said about itself, else the generic one.
     *
     * @param  list<string>  $about  maker, model and name from UPnP
     * @return array<string, mixed>
     */
    public function router(array $about): array
    {
        $text = strtolower(implode(' ', array_filter($about, 'is_string')));
        $generic = null;
        foreach ($this->entries() as $e) {
            if (($e['kind'] ?? null) !== 'router') {
                continue;
            }
            $words = (array) ($e['match']['words'] ?? []);
            if ($words === []) {
                $generic ??= $e;

                continue;
            }
            foreach ($words as $w) {
                if ($text !== '' && str_contains($text, strtolower((string) $w))) {
                    return self::worded($e) + ['matched' => true];
                }
            }
        }

        return self::worded($generic ?? ['id' => 'generic', 'kind' => 'router', 'name' => __('Router'), 'steps' => [], 'notes' => []]) + ['matched' => false];
    }

    /** @return array<string, mixed>|null the provider entry for a sign */
    public function provider(string $sign): ?array
    {
        foreach ($this->entries() as $e) {
            if (($e['kind'] ?? null) === 'provider' && in_array($sign, (array) ($e['match']['signs'] ?? []), true)) {
                return self::worded($e);
            }
        }

        return null;
    }

    /** An entry with its text in the language of the person. The ids and the match words stay. */
    private static function worded(array $entry): array
    {
        return Words::of($entry, ['name', 'open_ports', 'tunnel', 'notes']);
    }

    /**
     * Steps with {box} and {gateway} filled from what the check found, or with the plain fallback.
     *
     * @param  list<string>  $steps
     * @return list<string>
     */
    public function fill(array $steps, ?string $box, ?string $gateway): array
    {
        $fb = Words::of((array) ($this->data()['fallbacks'] ?? []));
        $values = ['{box}' => $box ?? (string) ($fb['box'] ?? ''), '{gateway}' => $gateway ?? (string) ($fb['gateway'] ?? '')];

        return array_values(array_map(fn ($s) => strtr((string) $s, $values), $steps));
    }
}
