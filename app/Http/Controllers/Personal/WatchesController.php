<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\SpokenTasks;
use App\Services\Watches\SpokenWatches;
use App\Services\Watches\Watches;
use App\Services\Watches\WatchWords;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/**
 * Lane watches (W-0737): the Watches page of Settings.
 *
 * The person reads their watches, each in one sentence, makes a new one by typing the same words
 * they would say, and cancels one. Every action is about the signed-in person only.
 */
class WatchesController extends Controller
{
    public function __construct(private readonly Watches $watches, private readonly SpokenWatches $spoken) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/Watches', $this->state($r));
    }

    public function data(Request $r)
    {
        return $this->state($r);
    }

    /** The person types the words of a new watch, for example "tell me if WAN latency goes above 80 ms". */
    public function store(Request $r)
    {
        $d = $r->validate(['text' => 'required|string|max:300']);
        $words = SpokenTasks::words((string) $d['text']);
        $said = $this->spoken->handle((string) $r->user()->id, $words, $this->tz($r)) ?? __(WatchWords::QUESTION);

        return ['said' => $said] + $this->state($r);
    }

    public function cancel(Request $r, string $id)
    {
        $this->watches->cancel((string) $r->user()->id, [$id]);

        return $this->state($r);
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $tz = $this->tz($r);
        if (! Watches::ready()) {
            return ['active' => [], 'ended' => [], 'ready' => false];
        }
        $view = fn ($w) => [
            'id' => (string) $w->id, 'name' => (string) $w->name, 'said' => $this->watches->describe($w, $tz), 'kind' => (string) $w->source_kind,
            'status' => (string) $w->status, 'priority' => (int) $w->priority, 'every_time' => (bool) $w->every_time,
            'last_value' => $w->last_value, 'fired_count' => (int) $w->fired_count, 'ended_reason' => $w->ended_reason,
            'ended_at' => $w->ended_at !== null ? Carbon::parse((string) $w->ended_at)->toIso8601String() : null,
        ];

        return [
            'active' => array_map($view, $this->watches->active($uid)),
            'ended' => array_map($view, $this->watches->ended($uid)),
            'ready' => true,
        ];
    }

    private function tz(Request $r): string
    {
        $tz = (string) ($r->user()->timezone ?? 'UTC');

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }
}
