<?php

namespace App\Services\Assistant;

use App\Services\Routines\RoutineTools;

/**
 * Work row W-0525 - the dry run of one tool from the tools page.
 *
 * A dry run answers: would this tool run for me now, with these values, and what would it do?
 * It passes the same permission check and the same check of the values as a real call.
 * A tool that only reads is run, because reading changes nothing, and its answer is shown.
 * A tool that changes something is never run: the answer names the values it would use and says
 * whether a real call shows an approval card first. A dry run files no approval card, records no
 * refusal and writes nothing.
 */
class ToolDryRun
{
    /** The outcomes, as the page names them. */
    public const OUTCOMES = ['ran', 'would_change', 'refused', 'incomplete', 'not_built', 'failed'];

    public function __construct(private readonly AssistantAccess $access, private readonly AssistantTools $tools, private readonly RoutineTools $values) {}

    /**
     * @param  array<string, mixed>  $given  the values typed on the page
     * @return array{tool: string, outcome: string, said: string, reason: ?string, asks_first: bool, values: array<string, mixed>}|null  null for a tool that is not in the catalog
     */
    public function run(string $userId, string $toolId, array $given): ?array
    {
        $tool = ToolCatalog::find($toolId);
        if ($tool === null) {
            return null;
        }
        $out = fn (string $outcome, string $said, ?string $reason = null, array $values = []) => ['tool' => $toolId, 'outcome' => $outcome, 'said' => $said,
            'reason' => $reason, 'asks_first' => (bool) $tool['needs_approval'], 'values' => $values];
        if ($tool['status'] === 'not_built') {
            return $out('not_built', '', 'not-built');
        }
        // The permission check, at this moment. It is only asked: a dry run records no refusal.
        $d = $this->access->decide($userId, $toolId);
        if (! $d['allowed']) {
            return $out('refused', AssistantAccess::sentence((string) $d['reason']), (string) $d['reason']);
        }
        $args = $this->values->checkArgs($toolId, $given);
        if (is_string($args)) {
            return $out('incomplete', $args, 'incomplete');
        }
        try {
            if (($need = $this->tools->missing($userId, $toolId, $args)) !== null) {
                return $out('incomplete', $need, 'incomplete', $args);
            }
            if (RoutineTools::changes($tool, $args)) {
                // Nothing runs. The page says what a real call would do with these values.
                return $out('would_change', (string) $tool['writes'], null, $args);
            }
            $call = $this->access->call($userId, $toolId, 'dry-run');
            if (! $call['allowed']) {
                return $out('refused', (string) $call['text'], (string) $call['reason']);
            }
            $answer = $this->tools->run($call['permit'], $args);

            return $out('ran', trim((string) ($answer['text'] ?? '')), null, $args);
        } catch (\Throwable $e) {
            report($e);

            return $out('failed', '', 'error', $args);
        }
    }
}
