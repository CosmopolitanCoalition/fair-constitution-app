<?php

namespace App\Services\Assistant\Community;

use App\Http\Controllers\Elections\ElectionController;
use App\Models\Election;
use Illuminate\Support\Facades\DB;

/**
 * W-0599 - "which elections are open for me now".
 *
 * It reads the elections of the person's own places that are in a voting stage, the same
 * three stages the home feed lists as open (TodayFeedService). Board elections inside an
 * organization are left out, as on the elections page. Each line gives the stage, the time
 * the stage ends and the address of the election page.
 */
final class OpenElections
{
    /** The address of the page that shows the person's election. */
    public const PAGE = '/elections';

    /** The most elections one answer lists. */
    private const CAP = 8;

    /** The stages in which a person can act on a ballot now. */
    public const OPEN_STAGES = [Election::STATUS_APPROVAL_OPEN, Election::STATUS_FINALIST_CUTOFF, Election::STATUS_RANKED_OPEN];

    public function __construct(private readonly PersonPlaces $places) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId): array
    {
        $places = $this->places->of($userId);
        if ($places === []) {
            return PersonPlaces::missing('elections');
        }
        $rank = [];
        foreach ($places as $i => $p) {
            $rank[$p['id']] = ['rank' => $i, 'name' => (string) ($p['name'] ?? __('your community'))];
        }
        $rows = DB::table('elections')->whereIn('jurisdiction_id', array_keys($rank))
            ->whereIn('status', self::OPEN_STAGES)
            ->whereNotIn('kind', [Election::KIND_ORG_BOARD_OWNER, Election::KIND_ORG_BOARD_WORKER])
            ->whereNull('deleted_at')
            ->orderBy('created_at')->limit(self::CAP)
            ->get(['id', 'jurisdiction_id', 'kind', 'status', 'finalist_cutoff_at', 'ranked_opens_at', 'ranked_closes_at'])
            ->sortBy(fn ($e) => $rank[(string) $e->jurisdiction_id]['rank'])->values();
        if ($rows->isEmpty()) {
            return ['text' => __('No election is open for you now. Page: :page', ['page' => self::PAGE]), 'data' => ['elections' => [], 'href' => self::PAGE]];
        }

        $zone = $this->places->zone($userId);
        $lines = [];
        $data = [];
        foreach ($rows as $e) {
            [$stage, $at] = match ((string) $e->status) {
                Election::STATUS_APPROVAL_OPEN => [__('Approval voting is open.'), $e->finalist_cutoff_at],
                Election::STATUS_FINALIST_CUTOFF => [__('The finalists are being settled.'), $e->ranked_opens_at],
                default => [__('Ranked voting is open.'), $e->ranked_closes_at],
            };
            $href = self::PAGE.'/'.$e->id;
            $time = PersonPlaces::when($at, $zone);
            $next = match (true) {
                $time === null => __('No closing time is set.'),
                (string) $e->status === Election::STATUS_FINALIST_CUTOFF => __('Ranked voting opens :time.', ['time' => $time]),
                default => __('It closes :time.', ['time' => $time]),
            };
            $lines[] = '- '.$rank[(string) $e->jurisdiction_id]['name'].', '.__(Election::kindLabel((string) $e->kind)).'. '.$stage.' '.$next.' '.__('Page: :href', ['href' => $href]);
            $data[] = ['id' => (string) $e->id, 'jurisdiction_id' => (string) $e->jurisdiction_id, 'status' => (string) $e->status,
                'phase' => ElectionController::phase((string) $e->status), 'target_at' => PersonPlaces::iso($at), 'href' => $href];
        }

        return ['text' => __("Elections open for you now:\n:lines", ['lines' => implode("\n", $lines)]), 'data' => ['elections' => $data, 'href' => self::PAGE]];
    }
}
