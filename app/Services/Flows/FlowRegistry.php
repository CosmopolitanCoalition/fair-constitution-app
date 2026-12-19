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
     * The definition as the page reads it: the file, less the right answers of the check questions
     * (graded on the server, FlowRuns::grade). An act step that a rehearsal cannot hold is marked
     * practice_unavailable, so the page says so before the person presses anything.
     */
    public function forPage(array $def): array
    {
        $practice = in_array('practice', (array) ($def['modes'] ?? []), true);
        foreach ($def['steps'] as $i => $s) {
            if (($s['kind'] ?? null) === 'check') {
                foreach ((array) ($s['questions'] ?? []) as $j => $q) {
                    unset($def['steps'][$i]['questions'][$j]['answer']);
                }
                unset($def['steps'][$i]['pass']);
            }
            if ($practice && ($s['kind'] ?? null) === 'act' && is_array($s['act'] ?? null)
                && app(FlowActs::class)->practiceBlock($s['act'], $def) !== []) {
                $def['steps'][$i]['practice_unavailable'] = true;
            }
        }

        return $def;
    }
}
