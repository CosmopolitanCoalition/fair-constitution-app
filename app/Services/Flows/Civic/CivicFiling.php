<?php

namespace App\Services\Flows\Civic;

use App\Domain\Counting\CountResult;
use App\Domain\Counting\Micro;
use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Models\User;

/**
 * Lane GF3-B: what the civic flow services share. A filing goes through the real
 * ConstitutionalEngine::file with every gate, and its answer comes back in the shape of a flow act
 * record (FlowActs::file does the same for a form act step). A count comes back in a plain display
 * shape: whole and part votes, names in place of ids.
 */
final class CivicFiling
{
    /** Files a form as the person. Accepted, or refused with the reason, the rule and who may file it. */
    public static function file(string $formId, User $actor, array $payload): array
    {
        $canonical = FormRegistry::canonical($formId);
        $meta = FormRegistry::meta($canonical);
        $base = ['form' => $canonical, 'name' => $meta['name'], 'who' => array_values($meta['roles'])];
        try {
            app(ConstitutionalEngine::class)->file($canonical, $actor, $payload);
        } catch (TrainingRequired $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson(),
                'training' => $e->trainingRequired()];
        } catch (ConstitutionalViolation $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }

        return $base + ['status' => 'accepted'];
    }

    /**
     * A count as a screen shows it.
     *
     * @param  array  $result  CountResult::toArray() (a ranked board vote keeps it as rcv_record)
     * @param  array<string, string>  $names  id => name
     * @return array{seats: int, quota: int, total: int, rounds: list<array>, elected: list<string>}
     */
    public static function display(array $result, array $names): array
    {
        $name = fn (?string $id): string => $id === null ? '' : ($names[$id] ?? '?');
        $votes = fn (int $micro): float => round($micro / Micro::SCALE, 2);
        $rounds = [];
        foreach ((array) ($result['rounds'] ?? []) as $r) {
            $tallies = [];
            foreach ((array) ($r['tallies']['candidates'] ?? []) as $id => $micro) {
                $tallies[] = ['name' => $name((string) $id), 'votes' => $votes((int) $micro)];
            }
            usort($tallies, fn ($a, $b) => [$b['votes'], $a['name']] <=> [$a['votes'], $b['name']]);
            $t = $r['transfer'] ?? null;
            $rounds[] = [
                'n' => (int) ($r['round_no'] ?? count($rounds) + 1),
                'action' => (string) ($r['action'] ?? ''),
                'who' => $name($r['candidacy_id'] ?? null),
                'tallies' => $tallies,
                'transfer' => is_array($t) ? [
                    'kind' => (string) ($t['kind'] ?? ''),
                    'to' => array_map(fn ($p) => ['name' => $name((string) $p[0]), 'votes' => $votes((int) $p[1])], (array) ($t['to'] ?? [])),
                    'exhausted' => $votes((int) ($t['exhausted_micro'] ?? 0)),
                ] : null,
            ];
        }

        return [
            'seats' => (int) ($result['seats'] ?? 0), 'quota' => (int) ($result['quota'] ?? 0), 'total' => (int) ($result['total_valid'] ?? 0),
            'rounds' => $rounds,
            'elected' => array_map(fn ($e) => $name((string) ($e['candidacy_id'] ?? '')), (array) ($result['elected'] ?? [])),
        ];
    }

    /** @param CountResult $r */
    public static function displayOf(CountResult $r, array $names): array
    {
        return self::display($r->toArray(), $names);
    }
}
