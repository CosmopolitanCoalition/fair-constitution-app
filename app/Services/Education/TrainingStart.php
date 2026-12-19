<?php

namespace App\Services\Education;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Offers\LessonPractice;
use Illuminate\Support\Facades\DB;

/**
 * Operator rulings 2026-12-19 (rubric flow-practice-training and flow-office-offer): the training
 * of a role is the guided tutorial of its tools followed by its check questions, and it starts at
 * once where the person meets the need for it.
 *
 * This class answers where the training of a track starts for a person. One owner: the refusal
 * of the act gate, the office pages and the notice of a new office all read it.
 *
 *   flows(track)        the guided flows the live lessons of the track name, in lesson order
 *   open(user, track)   those the person has not yet finished in practice with every answer right
 *   href(user, track)   the first open flow in practice mode; with none named, the lesson page
 *
 * It reads lessons and practice completions only. It opens no gate and files nothing.
 */
final class TrainingStart
{
    public function __construct(private readonly FlowRegistry $registry, private readonly LessonPractice $practice) {}

    /** @return list<array{flow: string, module: string}> */
    public function flows(string $track): array
    {
        if (! LessonPractice::column()) {
            return [];
        }
        $rows = DB::table('education_modules as m')->join('education_tracks as t', 't.id', '=', 'm.track_id')
            ->where('t.key', $track)->where('t.status', 'live')->whereNull('t.deleted_at')
            ->where('m.status', 'live')->whereNull('m.deleted_at')->whereNotNull('m.practice_flow')
            ->orderBy('m.ordering')->orderBy('m.key')->get(['m.key', 'm.practice_flow']);
        $out = [];
        foreach ($rows as $r) {
            // A lesson that names a flow this box does not have names nothing.
            if ($this->registry->get((string) $r->practice_flow) !== null) {
                $out[] = ['flow' => (string) $r->practice_flow, 'module' => (string) $r->key];
            }
        }

        return $out;
    }

    /** @return list<string> the named flows the person has still to finish with every answer right */
    public function open(?User $user, string $track): array
    {
        $ids = array_values(array_unique(array_map(fn ($f) => $f['flow'], $this->flows($track))));

        return $user === null ? $ids : array_values(array_filter($ids, fn ($id) => ! $this->practice->met($user, $id)));
    }

    /** The first open flow of the track, or null when the track names none or all are done. */
    public function flow(?User $user, string $track): ?string
    {
        return $this->open($user, $track)[0] ?? null;
    }

    /** The address where the training of the track starts for the person. */
    public function href(?User $user, string $track): string
    {
        $flow = $this->flow($user, $track);

        return $flow !== null
            ? '/flows/'.$flow.'?mode=practice'
            : (string) (config('cga.education.lesson_href_by_track')[$track] ?? '/learn');
    }
}
