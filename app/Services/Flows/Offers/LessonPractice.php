<?php

namespace App\Services\Flows\Offers;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\PracticeCompletions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: the practice part of a lesson. A published lesson (education_modules) may name a guided
 * flow in its column practice_flow. Passing that lesson then also needs the person's practice of
 * the flow finished with every check question right (flow_completions). The lesson check
 * (Education\LearnController::check) asks met() before it files F-EDU-001.
 *
 * This only adds a condition to passing a lesson. The training gate itself is unchanged: it still
 * reads only accepted F-EDU-001 entries (TrainingGateService). A lesson with no practice_flow, or a
 * box without the column, is graded as before. Whether a practice alone counts as the training is
 * the operator's open question (rubric flow-practice-training); nothing here answers it.
 */
final class LessonPractice
{
    private static ?bool $column = null;

    public function __construct(private readonly FlowRegistry $flows) {}

    /** The flow a live lesson names as its practice part, or null. */
    public function flowOf(string $trackKey, string $moduleKey): ?string
    {
        if (! self::column()) {
            return null;
        }
        $id = DB::table('education_modules as m')->join('education_tracks as t', 't.id', '=', 'm.track_id')
            ->where('t.key', $trackKey)->whereNull('t.deleted_at')->where('m.key', $moduleKey)->whereNull('m.deleted_at')
            ->value('m.practice_flow');

        return is_string($id) && $this->flows->get($id) !== null ? $id : null;
    }

    /** True when the person finished the practice of the flow with every check question right. */
    public function met(User $user, string $flowId): bool
    {
        if (! PracticeCompletions::available()) {
            return false;
        }
        $r = DB::table(PracticeCompletions::TABLE)->where('user_id', (string) $user->getKey())->where('flow_id', $flowId)->first();

        return $r !== null && (bool) $r->passed && (int) $r->right_count === (int) $r->question_count;
    }

    public static function column(): bool
    {
        try {
            // Only a yes is kept, and only on a box. A test run makes and drops tables in one process, so it reads each time.
            if (app()->runningUnitTests()) {
                return Schema::hasTable('education_modules') && Schema::hasColumn('education_modules', 'practice_flow');
            }

            return (self::$column ?? false) ?: (self::$column = Schema::hasTable('education_modules') && Schema::hasColumn('education_modules', 'practice_flow'));
        } catch (\Throwable) {
            return false;
        }
    }

    public static function reset(): void
    {
        self::$column = null;
    }
}
