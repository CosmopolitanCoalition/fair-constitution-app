<?php

namespace App\Jobs;

use App\Services\Institutions\InstitutionBreakpoints;
use App\Services\Notifier\Notifier;
use App\Support\RealPeople;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The notice of an opened institution to the residents of the place (operator ruling 2026-12-19,
 * night, rubric box-settings-constitutional: the open seats are announced).
 *
 * BOUNDED AND RESUMABLE. One run reads CHUNK residents after a cursor (keyset on the person id),
 * sends each one notice through the one notifier, and files the next run with the new cursor.
 * A run that is stopped loses one chunk. Only real people get a notice. Each notice carries the
 * key of the opening, so the notifier folds a repeat.
 */
class AnnounceInstitutionOpeningJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public const CHUNK = 500;

    public function __construct(public string $openingId, public string $after = '00000000-0000-0000-0000-000000000000')
    {
        $this->onQueue('long-running');
    }

    public function handle(Notifier $notifier): void
    {
        if (! Schema::hasTable('institution_openings') || ! Notifier::ready()) {
            return;
        }
        $opening = DB::table('institution_openings')->where('id', $this->openingId)->first();
        if ($opening === null) {
            return;
        }
        $place = (string) (DB::table('jurisdictions')->where('id', $opening->jurisdiction_id)->value('name') ?? '');

        $people = DB::table('residency_confirmations as rc')
            ->join('users as u', 'u.id', '=', 'rc.user_id')
            ->where('rc.jurisdiction_id', $opening->jurisdiction_id)
            ->where('rc.is_active', true)
            ->whereNull('u.deleted_at')
            ->whereRaw('u.'.RealPeople::PREDICATE)
            ->where('rc.user_id', '>', $this->after)
            ->orderBy('rc.user_id')
            ->limit(self::CHUNK)
            ->pluck('rc.user_id')
            ->map(fn ($id) => (string) $id)
            ->unique()->values()->all();

        if ($people === []) {
            return;
        }

        // Lane reader-language: the words are made for each resident in the language of that resident.
        $words = fn (int $part) => fn () => self::words((string) $opening->institution, $place, (int) $opening->open_seats)[$part];
        foreach ($people as $userId) {
            rescue(fn () => $notifier->toPerson($userId, 'civic', 3, $words(0), $words(1), 'institution-open:'.$this->openingId), null, false);
        }

        if (count($people) === self::CHUNK) {
            self::dispatch($this->openingId, (string) end($people));
        }
    }

    /**
     * The words of the notice, in the language in use (the job calls it once for each reader).
     *
     * @return array{0:string, 1:string}
     */
    public static function words(string $institution, string $place, int $seats): array
    {
        $body = match ($institution) {
            InstitutionBreakpoints::COUNCIL => __('The legislature of :place is open. Open seats: :seats. Every resident may stand in its election.', ['place' => $place, 'seats' => $seats]),
            InstitutionBreakpoints::COMMITTEES => __('The committees of the legislature of :place are open. Seats: :seats. The members of the legislature take them.', ['place' => $place, 'seats' => $seats]),
            InstitutionBreakpoints::EXECUTIVE => __('The executive of :place is open. Open seats: :seats. The seats go to members of the legislature.', ['place' => $place, 'seats' => $seats]),
            InstitutionBreakpoints::COURT => __('The court of :place is open. Open seats of judge: :seats. A member of the legislature proposes a judge.', ['place' => $place, 'seats' => $seats]),
            InstitutionBreakpoints::DEPARTMENTS => __('The departments of :place are open. Departments: :seats. The legislature names their governors.', ['place' => $place, 'seats' => $seats]),
            default => __(':place forms an election board of its own. Seats: :seats or more. The legislature names its members.', ['place' => $place, 'seats' => $seats]),
        };

        return [__('Open seats in :place', ['place' => $place]), $body];
    }
}
