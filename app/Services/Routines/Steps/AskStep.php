<?php

namespace App\Services\Routines\Steps;

use App\Services\Assistant\Approvals;
use App\Services\Routines\FlowRun;
use App\Services\Routines\RoutineTools;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0755 - a step that asks the person who runs the routine, and waits for the answer.
 *
 * With no choices it asks for an approval: a yes or a no on an approval card, the same card the
 * assistant uses. A no is an answer too: the routine goes on, and a later test step reads it.
 * With choices it asks a question with those choices, the same open question the assistant uses.
 * The answer is kept at steps.<id>.answer. A question nobody answers in time stops the run.
 */
final class AskStep extends BaseStep
{
    public const MAX_CHOICES = 6;

    public function fields(): array
    {
        return ['question', 'choices'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $question = self::text($step['question'] ?? '', 200);
        if ($question === '') {
            return __('An ask step needs a question.');
        }
        $choices = $step['choices'] ?? [];
        if (! is_array($choices) || ! array_is_list($choices)) {
            return __('The choices of an ask step must be a list.');
        }
        $kept = [];
        foreach ($choices as $c) {
            $c = self::text($c, 60);
            if ($c === '') {
                return __('One choice is empty. Fill it in or remove it.');
            }
            $kept[] = $c;
        }
        $kept = array_values(array_unique($kept));
        if (count($kept) === 1 || count($kept) > self::MAX_CHOICES) {
            return trans_choice('{1} An ask step has no choices (a yes or no) or between 2 and :max_choices choice.|[2,*] An ask step has no choices (a yes or no) or between 2 and :max_choices choices.', self::MAX_CHOICES, ['max_choices' => self::MAX_CHOICES]);
        }

        return ['question' => $question, 'choices' => $kept];
    }

    public function run(FlowRun $run, array $step): array
    {
        $question = (string) $step['question'];
        $choices = array_values(array_map('strval', (array) ($step['choices'] ?? [])));
        if ($run->dry) {
            $answer = $run->answers[(string) ($step['id'] ?? '')] ?? ($choices[0] ?? 'yes');

            return ['outcome' => 'dry', 'reason' => 'dry-run', 'said' => __('Would ask you: :question This test uses the answer: :answer.', ['question' => $question, 'answer' => $answer]),
                'output' => ['answer' => (string) $answer]];
        }
        $title = mb_substr(__('Routine :name: :text', ['name' => $run->routine->name, 'text' => $question]), 0, 200);
        if ($choices === []) {
            $a = app(Approvals::class)->create($run->userId, ['kind' => 'routine', 'title' => $title,
                'detail' => implode("\n", [__('Routine: :name', ['name' => $run->routine->name]), __('Step :number: :text', ['number' => $run->position + 1, 'text' => $question]), __('Approve for yes. Refuse for no.')]),
                'risk' => 'normal', 'minutes' => RoutineTools::approvalMinutes()]);

            return ['outcome' => 'waiting', 'reason' => 'answer-pending', 'said' => __('The routine asks you: :question It goes on when you answer.', ['question' => $question]),
                'approval' => (string) $a->id, 'wait' => ['kind' => 'approval', 'id' => (string) $a->id]];
        }
        if (! Schema::hasTable('assistant_questions')) {
            return ['outcome' => 'skipped', 'reason' => 'needs-update', 'said' => __('This box needs a database update before a routine can ask a question.')];
        }
        $id = (string) Str::uuid();
        DB::table('assistant_questions')->insert(['id' => $id, 'user_id' => $run->userId, 'question' => mb_substr($title, 0, 400),
            'options' => json_encode($choices, JSON_UNESCAPED_UNICODE), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        return ['outcome' => 'waiting', 'reason' => 'answer-pending', 'said' => __('The routine asks you: :question Choose: :choices.', ['question' => $question, 'choices' => ReaderLanguage::list($choices)]),
            'wait' => ['kind' => 'question', 'id' => $id]];
    }

    public function pending(FlowRun $run, array $step, object $runRow): bool
    {
        if (! empty($runRow->question_id)) {
            $q = DB::table('assistant_questions')->where('id', $runRow->question_id)->where('user_id', $run->userId)->first(['status', 'created_at']);

            return $q !== null && (string) $q->status === 'open' && ! self::late($q->created_at);
        }

        return ToolStep::approvalState($run->userId, $runRow->waiting_approval_id ?? null) === 'pending';
    }

    public function resume(FlowRun $run, array $step, object $runRow): array
    {
        $n = $run->position + 1;
        $late = ['outcome' => 'expired', 'reason' => null, 'said' => __('Nobody answered step :count in time. The routine stopped there.', ['count' => $n]), 'end' => 'expired'];
        if (! empty($runRow->question_id)) {
            $q = DB::table('assistant_questions')->where('id', $runRow->question_id)->where('user_id', $run->userId)->first(['status', 'answer']);
            if ($q === null || (string) $q->status !== 'answered') {
                // The open question is put aside, so the person is not asked for an answer nobody waits for.
                DB::table('assistant_questions')->where('id', $runRow->question_id)->where('status', 'open')->update(['status' => 'deferred', 'updated_at' => now()]);

                return $late;
            }
            $answer = mb_substr((string) $q->answer, 0, 200);

            return ['outcome' => 'ran', 'reason' => null, 'said' => '', 'output' => ['answer' => $answer]];
        }
        $state = ToolStep::approvalState($run->userId, $runRow->waiting_approval_id ?? null);
        if ($state === 'approved' || $state === 'rejected') {
            return ['outcome' => 'ran', 'reason' => null, 'said' => '', 'output' => ['answer' => $state === 'approved' ? 'yes' : 'no']];
        }

        return $late;
    }

    private static function late(mixed $createdAt): bool
    {
        return now()->greaterThan(Carbon::parse((string) $createdAt)->addMinutes(RoutineTools::approvalMinutes()));
    }
}
