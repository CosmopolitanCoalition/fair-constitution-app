<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Media\MediaPullPlanner;
use App\Services\Node\MapSourceCopy;
use App\Services\Node\MapSources;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S4.3 (W-0779): long tasks keep running. Infrastructure, every box kind.
 *
 * The page holds the Downloads card (resources/js/Components/Setup/DownloadsCard.vue): each task
 * with done and total, elapsed time and time left, from the numbers the box measures. 'You can go
 * on. Stage 8 waits for this.' One button goes on; the tasks keep running.
 *
 * downloadsState() is the one answer the card polls (GET /api/setup/data/downloads): the map
 * sources state (MapSources::state, with the 'baseline' key of lane mapserve when it exists and
 * the copy requests) and the film copy of S4.4 ('films').
 *
 * Probe: 'running' while any task runs, 'done' after the owner saw the card and nothing runs,
 * else 'not_started'.
 */
class S4_3 extends BaseStepPage
{
    public function component(): string
    {
        return 'Setup/Steps/CommunityData';
    }

    public function part(): string
    {
        return 'downloads';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    /** The props of the page. The part rides with them until setupSteps.json names it (lane core). */
    public function props(Request $request, array $ctx): array
    {
        return ['part' => $this->part()] + $this->stepProps($request, $ctx);
    }

    public function sample(array $ctx): array
    {
        return ['part' => $this->part()] + $this->stepSample($ctx);
    }

    private function stepProps(Request $request, array $ctx): array
    {
        return ['downloads' => self::downloadsState($request->user())];
    }

    private function stepSample(array $ctx): array
    {
        // The rehearsal gives the card its sample clock (design R5); no state is read here.
        return ['downloads' => null];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        S3_4::remember(['downloads_seen_at' => now()->toIso8601String()]);

        return ['next' => null, 'summary' => null, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return rescue(function () {
            if (self::anyRunning()) {
                return 'running';
            }

            return ! empty(S3_4::answers()['downloads_seen_at'] ?? null) ? 'done' : 'not_started';
        }, null, false);
    }

    /**
     * What the Downloads card reads. Every value is measured on this box; nothing is estimated
     * here. Never throws.
     *
     * @return array<string, mixed>
     */
    public static function downloadsState(?User $user): array
    {
        $state = (array) rescue(fn () => app(MapSources::class)->state($user), [], false);
        $state['films'] = self::films();
        // The film copy has its own Halt and Resume (POST /api/setup/wizard/step2/media/control,
        // operator only). The card shows the two buttons only to an operator.
        $state['can_control_films'] = (bool) ($user?->is_operator ?? false);

        return $state;
    }

    /** True while the map copy, the download or the film copy runs. */
    public static function anyRunning(): bool
    {
        if (app(MapSourceCopy::class)->open() !== null) {
            return true;
        }
        $baseline = S4_1::baseline();
        if ($baseline !== null && in_array($baseline['state'] ?? null, S4_1::BASELINE_RUNNING, true)) {
            return true;
        }

        return (self::films()['status'] ?? null) === 'running';
    }

    /**
     * The film copy that runs or waits (S4.4), with the numbers MediaPullPlanner measures, or
     * null when none runs or the box has no film copy table.
     *
     * @return array<string, mixed>|null
     */
    public static function films(): ?array
    {
        return rescue(function () {
            if (! Schema::hasTable('media_pulls')) {
                return null;
            }
            $planner = app(MediaPullPlanner::class);
            $pull = $planner->activePull();
            if ($pull === null) {
                return null;
            }
            $progress = $planner->progress($pull);

            return [
                'id' => (string) $pull->id,
                'status' => (string) $pull->status,
                'items_total' => (int) $pull->items_total,
                'items_done' => (int) $pull->items_done,
                'bytes_done' => (int) $progress['bytes_done'],
                'bytes_total' => $progress['bytes_total'],
                'elapsed_seconds' => (int) $progress['elapsed_seconds'],
                'eta_seconds' => $progress['eta_seconds'],
                'started_at' => optional($pull->started_at)->toIso8601String(),
                'error' => $pull->error,
            ];
        }, null, false);
    }
}
