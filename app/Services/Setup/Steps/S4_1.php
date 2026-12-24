<?php

namespace App\Services\Setup\Steps;

use App\Http\Controllers\SetupController;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Node\BaselineBundle;
use App\Services\Node\BaselineFetch;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use App\Services\Node\MapSourceCopy;
use App\Services\Node\MapSources;
use App\Support\DisplaySession;
use App\Support\SetupLadder;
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
 * state): this step starts its fetch from a linked box that holds the files (BaselineFetch), for
 * the whole world. A copy or a download that runs never starts twice.
 *
 * Probe: 'running' while a copy or the download runs, 'done' when the map is on this box and
 * accepted and no copy left a gap (copyGap), else 'not_started'. A light install, a satellite, and a box that reads its community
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

    /** The wizard step that takes the map data in, and the step that builds the districts and the offices. */
    public const MAP_STEP = 2;

    public const DISTRICTS_STEP = 3;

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

        // W-0779: before a download starts, the size on the step is the measured size of the
        // published bundle (BUNDLE.json). Once a run exists, the run's own list gives it.
        $bundle = $baseline === null || ($baseline['state'] ?? null) === 'absent'
            ? rescue(fn () => app(BaselineBundle::class)->describe(), null, false)
            : null;

        return ['gap' => self::copyGap(), 'bundle' => $bundle] + $this->shape($record, $state['here'] ?? null, $baseline, $latest, $linked, $room, $state, false, $bundle);
    }

    private function stepSample(array $ctx): array
    {
        $gib = 1073741824;

        return $this->shape(
            [],
            ['state' => 'absent', 'loaded' => false, 'resume_from' => null, 'accepted_at' => null, 'places_estimate' => null],
            ['state' => 'listed', 'files_total' => 24, 'files_done' => 0, 'bytes_total' => 6 * $gib, 'bytes_done' => 0,
                'started_at' => null, 'eta_seconds' => null, 'source_node' => __('Sample box'), 'error' => null],
            null,
            [['server_id' => '00000000-0000-4000-8000-000000000001', 'name' => __('Home box')]],
            'yes',
            [],
            true,
        ) + ['gap' => null, 'bundle' => null];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'choice' => ['required', 'string', Rule::in(self::CHOICES)],
            // For a copy: the box to copy from. For a download: the box to ask, or none (the step picks).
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

        if ($choice === 'download' && $scope !== 'world') {
            // The files hold the whole world. Nothing is written for a choice that cannot start.
            throw new HttpResponseException(response()->json(['error' => self::downloadRefusal('countries')], 422));
        }

        // A choice that cannot start is refused before any write. The address row for Earth is
        // checked first (a read), then the copy or the download starts, then Steps 0 and 1 are
        // recorded. A refusal leaves the box as it was: no wizard step, no answer.
        $noEarth = fn () => throw new HttpResponseException(response()->json([
            'error' => __('This box has no address row for Earth yet. Apply the database updates, then try again.'),
        ], 409));
        if ($choice !== 'later' && ! self::foundationCanBeRecorded()) {
            $noEarth();
        }

        if ($choice === 'copy') {
            $user = $request->user();
            $result = $user instanceof User ? app(MapSourceCopy::class)->request($user, (string) $data['server_id']) : ['ok' => false, 'reason' => 'not_operator'];
            if (! $result['ok']) {
                throw new HttpResponseException(response()->json(['error' => self::copyRefusal((string) $result['reason'])], 422));
            }
        }

        if ($choice === 'download') {
            // Wave V7: the choice starts the download. A choice that starts nothing is refused in
            // words, and nothing is recorded: no answer and no wizard step. The same as a copy.
            $record['fetch_id'] = $this->startDownload($request->user(), (string) $scope, isset($data['server_id']) ? (string) $data['server_id'] : null);
        }

        if ($choice !== 'later') {
            // For each of A to D: Steps 0 and 1 with no question (design S4.1), so the map steps
            // are reachable. The copy or the download started already; its last step is far away.
            $silent = app(SetupController::class)->recordSilentFoundation();
            if (! $silent['ok']) {
                $noEarth();
            }
        }

        S3_4::remember(['community_data' => $record]);

        return [
            'next' => $choice === 'build' ? self::BUILD_URL : null,
            'summary' => $choice,
            'reload' => false,
        ];
    }

    /**
     * True when Steps 0 and 1 can be recorded with no question, or are recorded already: the box
     * has its address, or the address row for Earth exists. A read only. The same test as
     * SetupController::recordSilentFoundation makes before it writes.
     */
    public static function foundationCanBeRecorded(): bool
    {
        // A read: no settings row is made here (InstanceSettings::current() makes one).
        $settings = InstanceSettings::query()->first();
        if ($settings !== null && (SetupLadder::communityDone($settings) || $settings->cosmic_address_id !== null)) {
            return true;
        }

        return Schema::hasTable('cosmic_addresses')
            && DB::table('cosmic_addresses')->where('type', 'world')->where('slug', 'earth')->exists();
    }

    /**
     * Starts the fetch of the community data files from a linked box (BaselineFetch), and returns
     * the id of the run. Refuses in words, with nothing started, when:
     *
     *   - the owner asked for some countries only: the files hold the whole world, so no fetch of
     *     the whole world starts in its place;
     *   - a copy from a linked box runs: two tasks never write the same tables;
     *   - the box already has its community data;
     *   - no linked box holds the files, the box did not answer, its list failed its check, or
     *     the disk has too little free space (the reasons of BaselineFetch::start).
     *
     * A fetch or a load that runs already is not started twice: its id is returned. When the
     * files are on this box already, no box is asked and the run goes to the load.
     */
    private function startDownload(mixed $user, string $scope, ?string $serverId): ?string
    {
        $refuse = fn (string $sentence) => throw new HttpResponseException(response()->json(['error' => $sentence], 422));
        if (! $user instanceof User) {
            $refuse(self::downloadRefusal('not_operator'));
        }
        if ($scope !== 'world') {
            $refuse(self::downloadRefusal('countries'));
        }
        if (app(MapSourceCopy::class)->open() !== null) {
            $refuse(self::copyRefusal('busy'));
        }
        $fetch = app(BaselineFetch::class);
        $running = $fetch->running();
        if ($running !== null) {
            // W-0793: a run that brings the files only now loads them too, because the owner asked for the data.
            $fetch->loadAfter();

            return (string) $running['id'];
        }
        $result = $fetch->start($user, $serverId ?? $this->downloadSource($user));
        if (! $result['ok']) {
            if ($result['reason'] === 'busy' && is_array($result['fetch'] ?? null)) {
                return (string) $result['fetch']['id'];
            }
            $refuse(self::downloadRefusal((string) $result['reason']));
        }

        return isset($result['fetch']['id']) ? (string) $result['fetch']['id'] : null;
    }

    /**
     * The linked box the download asks: the first one that holds the files itself, else the first
     * one that names a box that holds them. An empty text when no linked box does. Each linked box
     * is asked once (MapSources::linked), the same read the copy makes.
     */
    private function downloadSource(User $user): string
    {
        $nodes = (array) rescue(fn () => app(MapSources::class)->linked($user), [], false);
        foreach ($nodes as $node) {
            if (($node['baseline_files'] ?? false) === true) {
                return (string) $node['server_id'];
            }
        }
        foreach ($nodes as $node) {
            if (($node['serve_from'] ?? []) !== []) {
                return (string) $node['server_id'];
            }
        }

        return '';
    }

    /** The plain sentence of a download refusal (BaselineFetch::start reasons, and 'countries'). */
    public static function downloadRefusal(string $reason): string
    {
        return match ($reason) {
            'countries' => __('This box cannot download single countries yet. Choose the whole world, or choose another way.'),
            'not_operator' => __('Only the owner of this box can download the community data.'),
            'not_ready' => __('This box needs a database update first.'),
            'busy' => __('A download is already running. Wait for it to finish, or stop it first.'),
            'already_here' => __('This box already has community data.'),
            'not_linked', 'no_files' => __('No linked box holds the community data files. Link this box to a box that holds them, then choose this again. You can also restore a file, or build the data on this box.'),
            'link_first' => __('The linked box names another box that holds the community data files. Link this box to that box first. The map data page in Settings shows its address.'),
            'silent' => __('The linked box did not answer. Try again later.'),
            'list_failed' => __('The list of files from the linked box failed its check. Nothing was downloaded.'),
            'bundle_failed' => __('The published community data did not answer, or its list failed its check. Nothing was downloaded. Try again later.'),
            'no_space' => __('This box does not have enough free disk space for the community data files.'),
            default => __('The download could not start. Try again later.'),
        };
    }

    public function probe(?User $user): ?string
    {
        return rescue(function () {
            // Wave V7: a copy from a linked box that brought the places only is not the whole
            // community data, so the step is not done (copyGap()).
            if (self::mapReady() && self::copyGap() === null) {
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

    /** The tables a copy from a linked box does not carry, by what a person calls them. */
    public const COPY_LEAVES_OUT = [
        'district_maps' => 'legislature_district_maps',
        'offices' => 'legislatures',
    ];

    /**
     * Wave V7: what a copy from a linked box left out, or null when nothing is known to be absent.
     *
     * A copy from a linked box (MapSourceCopy) moves the places, their borders, the population
     * rasters and the settings rows: 5 tables. It does not move the other 19 tables of the
     * 'without people' set (district maps, districts, panels, the empty offices of each place).
     * The gap is reported when the map on this box came from such a copy (the latest finished
     * request is done, and no download of the prebuilt files loaded) and the box holds no district
     * map and no office. Once the owner builds them on this box, the gap is gone.
     *
     * Bounded reads: one row of the requests, one row of the downloads, one EXISTS per table.
     *
     * The answer names the wizard step the owner can open now (districtsStep()): build_url is its
     * address and build_step its number. Both are null when no wizard step opens yet.
     *
     * @return array{from: string|null, absent: list<string>, build_url: string|null, build_step: int|null}|null
     */
    public static function copyGap(): ?array
    {
        return rescue(function () {
            if (! MapSourceCopy::available()) {
                return null;
            }
            $copy = DB::table('map_source_requests')->where('state', MapSourceCopy::DONE)->orderByDesc('finished_at')->first();
            if ($copy === null) {
                return null;
            }
            if (BaselineFetch::available() && DB::table(BaselineFetch::TABLE)->where('state', BaselineFetch::LOADED)->exists()) {
                return null;
            }
            $absent = [];
            foreach (self::COPY_LEAVES_OUT as $name => $table) {
                if (! Schema::hasTable($table) || DB::table($table)->doesntExist()) {
                    $absent[] = $name;
                }
            }
            if (count($absent) < count(self::COPY_LEAVES_OUT)) {
                // The box holds district maps or offices: it was built on after the copy.
                return null;
            }

            $step = self::districtsStep();

            return ['from' => $copy->node_name === null ? null : (string) $copy->node_name, 'absent' => $absent,
                'build_url' => $step === null ? null : '/setup/step/'.$step, 'build_step' => $step];
        }, null, false);
    }

    /**
     * The wizard step the owner can open now to build the districts: the districts step when the
     * map data step is done, else the map data step (its Continue button opens the districts
     * step). Null when the wizard opens neither one, by the same tests SetupController::step
     * makes: the box does not walk the wizard, the first run is not finished, or Steps 0 and 1 are
     * not recorded on the personal path. A map acceptance alone leaves the map data step open, so
     * the districts step is not reachable straight after a copy.
     */
    public static function districtsStep(): ?int
    {
        // A read: this runs on a page read, so no settings row is made here.
        $settings = InstanceSettings::query()->first();
        if ($settings === null || ! SetupLadder::buildsHere($settings)) {
            return null;
        }
        if ((string) $settings->setup_mode === SetupLadder::PERSONAL) {
            if (! $settings->isSetupComplete() || $settings->cosmic_address_id === null || (int) $settings->setup_step_completed < self::MAP_STEP) {
                return null;
            }
        }
        $step = min(self::DISTRICTS_STEP, SetupLadder::next($settings));

        return $step >= self::MAP_STEP && SetupLadder::reachable($step, $settings) ? $step : null;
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
    private function shape(array $record, ?array $here, ?array $baseline, ?array $copy, array $linked, ?string $room, array $state, bool $sample, ?array $bundle = null): array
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
            'download_bytes' => isset($baseline['bytes_total']) && (int) $baseline['bytes_total'] > 0
                ? (int) $baseline['bytes_total']
                : (isset($bundle['bytes']) ? (int) $bundle['bytes'] : null),
            'sizes_are_samples' => $sample,
            'build_url' => self::BUILD_URL,
            // The first answer of the Downloads card; the card then polls the same address.
            'downloads' => $state === [] ? null : $state,
        ];
    }
}
