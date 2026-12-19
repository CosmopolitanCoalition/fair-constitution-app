<?php

namespace App\Services\Flows\Practice;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF2: the record that a person finished the practice of a flow (flow_completions): pass,
 * date, flow version, and the check score. One row per person and flow; the last finish writes it.
 *
 * THE SEAM TO TRAINING. Whether a passed practice counts as a role's training (F-EDU-001, the act
 * gate of TrainingGateService) is an open question for the operator. Until he rules, a completion
 * grants nothing: grants() answers an empty list and nothing here files a form, writes the audit
 * chain or touches the training gate. When he rules, grants() is the one place that changes.
 */
final class PracticeCompletions
{
    public const TABLE = 'flow_completions';

    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The check score of a run: the check steps on its path and their kept grades.
     *
     * @return array{right: int, of: int, passed: bool}
     */
    public static function score(array $def, object $row, FlowHolder $holder): array
    {
        $answers = FlowRuns::decode($row->answers);
        $path = FlowPath::path($def, $answers, FlowRuns::facts($row, $holder));
        $right = 0;
        $of = 0;
        $passed = true;
        foreach ($def['steps'] as $s) {
            if (($s['kind'] ?? null) !== 'check' || ! in_array($s['id'], $path, true)) {
                continue;
            }
            $a = $answers[$s['id']] ?? null;
            $right += (int) ($a['right'] ?? 0);
            $of += count((array) ($s['questions'] ?? []));
            $passed = $passed && ! empty($a['passed']);
        }

        return ['right' => $right, 'of' => $of, 'passed' => $passed];
    }

    /** Writes the completion of a finished practice run. A real run, or a box run, writes nothing. */
    public function record(array $def, object $row, FlowHolder $holder): ?array
    {
        if ($row->mode !== 'practice' || ! $holder->isPerson() || ! self::available() || Rehearsal::open()) {
            return null;
        }
        $score = self::score($def, $row, $holder);
        $uid = $holder->userId();
        $now = now();
        DB::transaction(function () use ($def, $uid, $score, $now) {
            $old = DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', $def['id'])->lockForUpdate()->first();
            $values = [
                'flow_version' => (int) ($def['version'] ?? 1), 'passed' => $score['passed'],
                'right_count' => $score['right'], 'question_count' => $score['of'], 'finished_at' => $now, 'updated_at' => $now,
                'passed_at' => $old?->passed_at ?? ($score['passed'] ? $now : null),
            ];
            if ($old === null) {
                // Lane GF8: the first finish keeps its check score once (two counts, no answer).
                $first = \App\Services\Flows\Offers\FlowProgress::firstTry()
                    ? ['first_right_count' => $score['right'], 'first_question_count' => $score['of']] : [];
                DB::table(self::TABLE)->insert($values + $first + ['id' => (string) Str::uuid(), 'user_id' => $uid, 'flow_id' => $def['id'], 'created_at' => $now]);
            } else {
                DB::table(self::TABLE)->where('id', $old->id)->update($values);
            }
        });

        return $this->of($uid, (string) $def['id']);
    }

    /** The completion of a person and a flow, or null. */
    public function of(string $userId, string $flowId): ?array
    {
        if (! self::available()) {
            return null;
        }
        $r = DB::table(self::TABLE)->where('user_id', $userId)->where('flow_id', $flowId)->first();

        return $r === null ? null : [
            'flow' => (string) $r->flow_id, 'version' => (int) $r->flow_version, 'passed' => (bool) $r->passed,
            'right' => (int) $r->right_count, 'of' => (int) $r->question_count,
            'finished_at' => (string) $r->finished_at, 'passed_at' => $r->passed_at !== null ? (string) $r->passed_at : null,
        ];
    }

    /**
     * What a completion grants. Today: nothing (the operator's open question on practice and the
     * role training). Never a training completion, never a role, never an audit entry.
     *
     * @return list<string>
     */
    public function grants(array $completion): array
    {
        return [];
    }
}
