<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Notifier\NotifierSettings;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S7.5 (W-0781): a first routine. Person step.
 *
 * 'Want a morning brief?' Pick a time: the start of the day the person gave in S1.5 when it is
 * stored (the summary of their S1.5 row may carry day_start), else 07:30. The brief is a routine
 * with one step, the briefing tool, approved in advance, run each day at that time. A second
 * answer turns on the daily digest at the same time (NotifierSettings digest_times).
 * A second save changes the same routine; it never makes a second one.
 */
class S7_5 extends ConnectStepPage
{
    public const NAME = 'Morning brief';

    public const DEFAULT_TIME = '07:30';

    public function component(): string
    {
        return self::STEP_PAGE;
    }

    public function part(): string
    {
        return 'routine';
    }

    public function props(Request $request, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $existing = $this->existing($uid);

        return [
            'part' => 'routine',
            'time' => $existing?->run_at ? substr((string) $existing->run_at, 0, 5) : $this->dayStart($uid),
            'has_brief' => $existing !== null,
            'digest_times' => (array) rescue(fn () => app(NotifierSettings::class)->of($uid)['digest_times'], [], false),
        ];
    }

    public function sample(array $ctx): array
    {
        return ['part' => 'routine', 'time' => self::DEFAULT_TIME, 'has_brief' => false, 'digest_times' => ['08:00', '18:00']];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'brief' => ['required', 'boolean'],
            'time' => ['nullable', 'required_if:brief,true', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'],
            'digest' => ['nullable', 'boolean'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $summary = [];
        if ($data['brief']) {
            $time = (string) $data['time'];
            $existing = $this->existing($uid);
            $problem = app(Routines::class)->save($uid, $existing === null ? null : (string) $existing->id, [
                'name' => self::NAME,
                'steps' => [['kind' => RoutineTools::KIND, 'tool' => 'briefing', 'args' => [], 'pre_approved' => true]],
                'run_at' => $time, 'days' => [], 'enabled' => true,
            ]);
            if ($problem !== null) {
                throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
            }
            $summary[] = 'Brief at '.$time;
        }
        if (! empty($data['digest'])) {
            $time = (string) ($data['time'] ?? self::DEFAULT_TIME);
            app(NotifierSettings::class)->save($uid, ['digest_times' => [$time]]);
            $summary[] = 'Digest at '.$time;
        }

        return ['next' => null, 'summary' => $summary === [] ? 'Not now' : implode(', ', $summary), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return $user !== null && $this->existing((string) $user->id) !== null ? 'done' : null;
    }

    /** The person's morning brief routine made here, or null. */
    private function existing(string $uid): ?object
    {
        return rescue(function () use ($uid) {
            if (! Schema::hasTable('routines')) {
                return null;
            }
            $q = DB::table('routines')->where('user_id', $uid)->where('name', self::NAME);
            if (Schema::hasColumn('routines', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }

            return $q->orderBy('created_at')->first();
        }, null, false);
    }

    /** The start of the day from the S1.5 answer, when stored, else the default time. */
    private function dayStart(string $uid): string
    {
        $summary = rescue(fn () => Schema::hasTable('setup_progress')
            ? DB::table('setup_progress')->where('scope', 'person')->where('subject', $uid)->where('step_id', 'S1.5')->value('summary')
            : null, null, false);
        $decoded = is_string($summary) ? json_decode($summary, true) : null;
        $start = is_array($decoded) ? (string) ($decoded['day_start'] ?? '') : '';

        return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start) ? $start : self::DEFAULT_TIME;
    }
}
