<?php

namespace App\Services\Flows;

/**
 * Lane GF1: the flow definitions, one JSON file per flow in resources/flows/<id>.json. The author
 * contract is at the top of resources/js/flows/definition.js; FlowValidator checks every file
 * (tests/Feature/Flows/FlowLinterTest.php). A new flow is a new file: no code change.
 */
class FlowRegistry
{
    public const ID = '/^[a-z][a-z0-9-]{0,39}$/';

    /** @var array<string, array>|null */
    private ?array $all = null;

    public function __construct(private readonly ?string $dir = null) {}

    public function dir(): string
    {
        return $this->dir ?? resource_path('flows');
    }

    /** @return array<string, array> every definition, by id */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $out = [];
        foreach (glob($this->dir().'/*.json') ?: [] as $file) {
            $def = json_decode((string) file_get_contents($file), true);
            if (is_array($def) && is_string($def['id'] ?? null)) {
                $out[$def['id']] = $def;
            }
        }
        ksort($out);

        return $this->all = $out;
    }

    /** The definition of a flow, or null. */
    public function get(string $id): ?array
    {
        if (! preg_match(self::ID, $id)) {
            return null;
        }

        return $this->all()[$id] ?? null;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->all());
    }

    /**
     * The definition as the page reads it: the whole file. It holds keys and conditions, never a
     * secret, so it goes out as it is.
     */
    public function forPage(array $def): array
    {
        return $def;
    }
}
