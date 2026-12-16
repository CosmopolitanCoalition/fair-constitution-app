<?php

namespace App\Services\Setup\Steps;

use App\Http\Controllers\SetupController;
use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use App\Services\Node\MapSourceCopy;
use App\Services\Node\MapSources;
use App\Support\DisplaySession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Setup flow S4.1 (W-0779): get the community data. Full box that hosts, first owner.
 *
 * Five cards: A) download the prebuilt community data (the whole world or chosen countries),
 * B) copy it from a linked box, C) restore a file from another box or a disk, D) build it on
 * this box from the raw sources (the wizard Step 2), E) not now. The answer is
 * first_run.community_data.
 *
 * Before A to D, Steps 0 and 1 of the wizard are recorded with no question
 * (SetupController::recordSilentFoundation), so the map steps are reachable.
 *
 * B starts the existing copy from a linked node (MapSourceCopy), which ends with the map
 * acceptance. A is the download that lane mapserve serves (the 'baseline' key of the map sources
 * state); this step records the choice and the scope. A copy that runs never starts twice: the
 * copy refuses while one is open.
 *
 * Probe: 'running' while a copy or the download runs, 'done' when the map is on this box and
 * accepted, else 'not_started'. A light install, a satellite, and a box that reads its community
 * tools from a linked box are refused with a sentence that names the box that keeps the data.
 */
class S4_1 extends BaseStepPage
{
    /** The cards of this step. */
    public const CHOICES = ['download', 'copy', 'restore', 'build', 'later'];

    /** The download scopes (owner question 2, dropped with this default on 2026-12-14). */
    public const SCOPES = ['world', 'countries'];

    /** The states of the download that count as work running. */
    public const BASELINE_RUNNING = ['listed', 'fetching', 'fetched', 'loading'];

    /** Where the build from the raw sources starts: the map data step of the wizard. */
    public const BUILD_URL = '/setup/step/2';

    public function component(): string
    {
        return 'Setup/Steps/CommunityData';
    }

    public function part(): string
    {
        return 'data';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        if (! DisplaySession::operator($request)) {
            return false;
        }
        if (S3_4::boxHoldsNoData() || (S3_4::answers()['community_tools'] ?? null) === FirstRun::COMMUNITY_LINKED) {
            S3_4::refuse($request, S3_4::holderSentence());
        }

        return true;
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
        $record = (array) (S3_4::answers()['community_data'] ?? []);
        $state = S4_3::downloadsState($request->user());
        $copy = app(MapSourceCopy::class);
        $latest = $copy->open() ?? ($copy->recent()[0] ?? null);
        $linked = S3_4::linkedBoxes($request->user());
        $room = rescue(fn () => S3_4::roomForCommunity(app(FirstRunCheck::class)->report()), null, false);
        $baseline = is_array($state['baseline'] ?? null) ? $state['baseline'] : null;

        return $this->shape($record, $state['here'] ?? null, $baseline, $latest, $linked, $room, $state, false);
    }

    private function stepSample(array $ctx): array
    {
        $gib = 1073741824;

        return $this->shape(
            [],
            ['state' => 'absent', 'loaded' => false, 'resume_from' => null, 'accepted_at' => null, 'places_estimate' => null],
            ['state' => 'listed', 'files_total' => 24, 'files_done' => 0, 'bytes_total' => 6 * $gib, 'bytes_done' => 0,
                'started_at' => null, 'eta_seconds' => null, 'source_node' => 'Sample box', 'error' => null],
            null,
            [['server_id' => '00000000-0000-4000-8000-000000000001', 'name' => 'Home box']],
            'yes',
            [],
            true,
        );
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'choice' => ['required', 'string', Rule::in(self::CHOICES)],
            'server_id' => ['nullable', 'required_if:choice,copy', 'uuid'],
            'scope' => ['nullable', 'string', Rule::in(self::SCOPES)],
            'countries' => ['nullable', 'array', 'max:300', 'required_if:scope,countries'],
            'countries.*' => ['string', 'regex:/^[A-Z]{3}$/'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $choice = (string) $data['choice'];
        $scope = $choice === 'download' ? (string) ($data['scope'] ?? 'world') : null;
        $record = [
            'choice' => $choice,
            'at' => now()->toIso8601String(),
            'scope' => $scope,
            'countries' => $scope === 'countries' ? array_values(array_unique((array) ($data['countries'] ?? []))) : [],
            'server_id' => $choice === 'copy' ? (string) $data['server_id'] : null,
        ];

        if ($choice !== 'later') {
            // Before any of A to D: Steps 0 and 1 with no question (design S4.1).
            $silent = app(SetupController::class)->recordSilentFoundation();
            if (! $silent['ok']) {
                throw new HttpResponseException(response()->json([
                    'error' => __('This box has no address row for Earth yet. Apply the database updates, then try again.'),
                ], 409));
            }
        }

        if ($choice === 'copy') {
            $user = $request->user();
            $result = $user instanceof User ? app(MapSourceCopy::class)->request($user, (string) $data['server_id']) : ['ok' => false, 'reason' => 'not_operator'];
            if (! $result['ok']) {
                throw new HttpResponseException(response()->json(['error' => self::copyRefusal((string) $result['reason'])], 422));
            }
        }

        S3_4::remember(['community_data' => $record]);

        return [
            'next' => $choice === 'build' ? self::BUILD_URL : null,
            'summary' => $choice,
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        return rescue(function () {
            if (self::mapReady()) {
                return 'done';
            }
            if (app(MapSourceCopy::class)->open() !== null) {
                return 'running';
            }
            $baseline = self::baseline();
            if ($baseline !== null && in_array($baseline['state'] ?? null, self::BASELINE_RUNNING, true)) {
                return 'running';
            }

            return 'not_started';
        }, null, false);
    }

    /** True when the map is on this box and accepted. Two bounded reads. */
    public static function mapReady(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'map_accepted_at')) {
            return false;
        }
        $accepted = DB::table('instance_settings')->whereNull('deleted_at')->whereNotNull('map_accepted_at')->exists();

        return $accepted && app(MapSources::class)->loaded();
    }

    /** The download state of lane mapserve (the 'baseline' key), or null when the box has none. */
    public static function baseline(): ?array
    {
        $state = (array) rescue(fn () => app(MapSources::class)->state(null), [], false);

        return is_array($state['baseline'] ?? null) ? $state['baseline'] : null;
    }

    /** The plain sentence of a copy refusal (MapSourceCopy::request reasons). */
    public static function copyRefusal(string $reason): string
    {
        return match ($reason) {
            'not_operator' => __('Only the owner of this box can copy the community data.'),
            'not_ready' => __('This box needs a database update first.'),
            'busy' => __('A copy is already running. Wait for it to finish, or stop it first.'),
            'already_here' => __('This box already has community data.'),
            'not_linked' => __('That box is not linked to this box.'),
            'no_map' => __('That box has no community data to copy.'),
            'silent' => __('That box did not answer. Try again later.'),
            default => __('The copy could not start. Try again later.'),
        };
    }

    /** The props of the data part. */
    private function shape(array $record, ?array $here, ?array $baseline, ?array $copy, array $linked, ?string $room, array $state, bool $sample): array
    {
        $recommended = $room === 'no' && $linked !== [] ? 'copy' : 'download';

        return [
            'choice' => $record['choice'] ?? null,
            'scope' => $record['scope'] ?? 'world',
            'countries' => array_values((array) ($record['countries'] ?? [])),
            'here' => $here,
            'baseline' => $baseline,
            'copy' => $copy,
            'linked' => $linked,
            'room' => $room,
            'recommended' => $recommended,
            // Measured sizes only. The download size comes from the published bundle; none is
            // guessed here. In the rehearsal the size is a sample and the page says so.
            'download_bytes' => isset($baseline['bytes_total']) ? (int) $baseline['bytes_total'] : null,
            'sizes_are_samples' => $sample,
            'build_url' => self::BUILD_URL,
            // The first answer of the Downloads card; the card then polls the same address.
            'downloads' => $state === [] ? null : $state,
        ];
    }
}
