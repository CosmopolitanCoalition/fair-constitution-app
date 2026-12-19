<?php

namespace App\Services\Flows\Find;

use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Offers\LessonPractice;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF13: the lessons that name a guide as their practice part (education_modules.practice_flow,
 * lane GF8). The Learn by doing page shows each lesson beside its guide. Live lessons of live
 * tracks only. One read. No progress row is read.
 */
final class FlowLessons
{
    public function __construct(private readonly FlowRegistry $flows) {}

    /**
     * @return array<string, list<array{track: string, module: string, title: string, href: string}>> by flow id
     */
    public function byFlow(): array
    {
        if (! LessonPractice::column()) {
            return [];
        }
        try {
            $rows = DB::table('education_modules as m')->join('education_tracks as t', 't.id', '=', 'm.track_id')
                ->whereNotNull('m.practice_flow')->where('m.status', 'live')->whereNull('m.deleted_at')
                ->where('t.status', 'live')->whereNull('t.deleted_at')
                ->orderBy('t.ordering')->orderBy('m.ordering')
                ->get(['t.key as track', 'm.key as module', 'm.title', 'm.practice_flow']);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $flow = (string) $r->practice_flow;
            if ($this->flows->get($flow) === null) {
                continue;
            }
            $out[$flow][] = ['track' => (string) $r->track, 'module' => (string) $r->module, 'title' => (string) $r->title,
                'href' => '/learn/'.rawurlencode((string) $r->track).'/'.rawurlencode((string) $r->module)];
        }

        return $out;
    }
}
