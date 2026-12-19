<?php

namespace App\Services\Flows\Practice;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Education\TrainingStart;
use App\Services\Flows\Offers\LessonPractice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Operator ruling 2026-12-19 (rubric flow-practice-training): "they just need to go through what
 * is effectively the tutorial ... Let's quiz your knowledge ... once you get through those simple
 * questions, you now have that role." The training of a role is the guided tutorial of its tools
 * followed by its check questions.
 *
 * When a person finishes a guided flow in practice mode with every check question right, and a
 * live lesson names that flow as its practice part, the lesson is complete. A track whose lessons
 * name several flows needs each of them.
 *
 * ONE COMPLETION PATH. The completion is the form F-EDU-001, filed by the person through the
 * engine, the same act the lesson check files (Education\LearnController::check). Nothing here
 * writes the audit chain, a progress row or an award: the form's handler does. The act gate is
 * not named here; it reads the accepted F-EDU-001 entry as before.
 */
final class PracticeTraining
{
    public function __construct(private readonly TrainingStart $start, private readonly LessonPractice $practice) {}

    /**
     * Files the completion of each lesson that the finished practice of $flowId completes.
     *
     * @return list<string> the tracks whose training this finish completed
     */
    public function completed(User $user, string $flowId): array
    {
        if (Rehearsal::open() || ! LessonPractice::column() || ! $this->practice->met($user, $flowId)) {
            return [];
        }
        $tracks = $this->tracksNaming($flowId);
        $done = [];
        foreach ($tracks as $track) {
            // A track that names several flows needs each of them.
            if ($this->start->open($user, $track) !== []) {
                continue;
            }
            $filed = false;
            foreach ($this->start->flows($track) as $named) {
                if ($this->has($user, $track, $named['module'])) {
                    continue;
                }
                try {
                    app(ConstitutionalEngine::class)->file('F-EDU-001', $user, [
                        'track_key' => $track, 'module_key' => $named['module'], 'passed' => true, 'score_pct' => 100,
                    ]);
                    $filed = true;
                } catch (ConstitutionalViolation $e) {
                    // The refusal is in the audit record. The practice itself stays finished.
                    Log::info('flows.practice.training_refused', ['track' => $track, 'module' => $named['module'], 'reason' => $e->getMessage()]);
                }
            }
            if ($filed) {
                $done[] = $track;
            }
        }

        return $done;
    }

    /**
     * The tracks the practice of $flowId is part of and whose training the person has completed.
     *
     * @return list<string>
     */
    public function tracksOf(User $user, string $flowId): array
    {
        if (! LessonPractice::column() || ! $this->practice->met($user, $flowId)) {
            return [];
        }
        $out = [];
        foreach ($this->tracksNaming($flowId) as $track) {
            $named = $this->start->flows($track);
            if ($named !== [] && collect($named)->every(fn ($n) => $this->has($user, $track, $n['module']))) {
                $out[] = $track;
            }
        }

        return $out;
    }

    /** @return list<string> the live tracks with a live lesson that names the flow */
    private function tracksNaming(string $flowId): array
    {
        return DB::table('education_modules as m')->join('education_tracks as t', 't.id', '=', 'm.track_id')
            ->where('m.practice_flow', $flowId)->where('m.status', 'live')->whereNull('m.deleted_at')
            ->where('t.status', 'live')->whereNull('t.deleted_at')->orderBy('t.key')->distinct()->pluck('t.key')
            ->map(fn ($k) => (string) $k)->all();
    }

    /** True when the person already filed the completion of this lesson. */
    private function has(User $user, string $track, string $module): bool
    {
        return AuditEntry::query()->where('ref', 'F-EDU-001')->where('event', 'education.training_completed')
            ->where('rejected', false)->where('actor_user_id', (string) $user->getKey())
            ->where('payload->track_key', $track)->where('payload->module_key', $module)->exists();
    }
}
