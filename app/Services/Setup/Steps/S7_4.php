<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\BundlePrograms;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\BoxChoices;
use App\Support\ReaderLanguage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Setup flow S7.4 (W-0781): server tools. Box step, asked of the owner.
 *
 * One switch per program (BundlePrograms::SERVER_TOOLS) with its memory: the home file share, the
 * stream server, chat and calls (it starts the call server with it), the call server. Each says
 * 'ready to start' or 'running'. A start or a stop is a request for the host step
 * (scripts/ops/bundle_supervisor.py, installed in S0.1); without it a request waits.
 * The file share asks for the home address of this box and the home network: they are kept in
 * storage/app/folders-network.json, which config/folders.php reads when .env has no value. A box with
 * a cached config reads that file only at config:cache, so a save rebuilds the cache.
 * The bundles page with the part 'server_tools'.
 */
class S7_4 extends ConnectStepPage
{
    public function component(): string
    {
        return 'Node/Bundles';
    }

    public function part(): string
    {
        return 'server_tools';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->owner($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $programs = app(BundlePrograms::class);

        return [
            'part' => 'server_tools',
            'tools' => $programs->serverTools(),
            'calls_ready' => $programs->callsReady(),
            'host_ready' => $programs->ready(),
            'folders' => self::network(),
            'site_href' => '/settings/sites',
            'media_href' => '/connections/services/media/setup',
        ] + $this->pageDefaults();
    }

    public function sample(array $ctx): array
    {
        $tools = [];
        foreach (BundlePrograms::SERVER_TOOLS as $id) {
            $p = BundlePrograms::PROGRAMS[$id];
            $tools[] = ['id' => $id, 'name' => $p['name'], 'note' => $p['note'], 'state' => 'ready',
                'figures' => ['memory_bytes' => $p['estimate_mb'] * 1048576, 'memory_kind' => 'estimate', 'memory_at' => null, 'disk_bytes' => null, 'disk_kind' => 'none', 'disk_at' => null],
                'with' => BundlePrograms::with($id), 'waiting' => null, 'lines' => []];
        }

        return [
            'part' => 'server_tools', 'tools' => $tools, 'calls_ready' => false, 'host_ready' => true,
            'folders' => ['bind_address' => '127.0.0.1', 'home_network' => ''], 'site_href' => '/settings/sites', 'media_href' => '/connections/services/media/setup',
        ] + $this->pageDefaults();
    }

    public function rules(Request $request, array $ctx): array
    {
        $ids = Rule::in(BundlePrograms::SERVER_TOOLS);

        return [
            'start' => ['nullable', 'array', 'max:'.count(BundlePrograms::SERVER_TOOLS)], 'start.*' => ['string', $ids],
            'stop' => ['nullable', 'array', 'max:'.count(BundlePrograms::SERVER_TOOLS)], 'stop.*' => ['string', $ids],
            'folders_bind_address' => ['nullable', 'ipv4'],
            'folders_home_network' => ['nullable', 'string', 'max:18', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! self::validNetwork($value)) {
                    $fail(__('Write the home network as four numbers from 0 to 255 and a size from 0 to 32, for example 192.168.1.0/24.'));
                }
            }],
        ];
    }

    /** True for an IPv4 address and a prefix of 0 to 32 with no leading zero, for example 192.168.1.0/24. */
    public static function validNetwork(string $value): bool
    {
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(0|[1-9]\d?)\z#', $value, $m) !== 1) {
            return false;
        }

        return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && (int) $m[2] <= 32;
    }

    /**
     * A start that needs a program the same save stops. The host takes the start of the needed program
     * after the stop and the stop is lost, so the save is refused. Returns a sentence, or null.
     *
     * @param  list<string>  $start
     * @param  list<string>  $stop
     */
    public static function conflict(array $start, array $stop): ?string
    {
        foreach ($start as $id) {
            if (in_array($id, $stop, true)) {
                return __('You cannot start and stop the same program in one save.');
            }
            foreach (BundlePrograms::with((string) $id) as $needed) {
                if (in_array($needed, $stop, true)) {
                    return __(':program needs :needed. Do not stop :needed when you start :program.', [
                        'program' => __(BundlePrograms::PROGRAMS[$id]['name']), 'needed' => __(BundlePrograms::PROGRAMS[$needed]['name']),
                    ]);
                }
            }
        }

        return null;
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $summary = [];
        // Checked before anything is written, so a refused save changes nothing.
        $problem = self::conflict(array_values(array_unique((array) ($data['start'] ?? []))), array_values(array_unique((array) ($data['stop'] ?? []))));
        if ($problem !== null) {
            throw new HttpResponseException(response()->json(['error' => $problem], 422));
        }
        $bind = $data['folders_bind_address'] ?? null;
        $net = $data['folders_home_network'] ?? null;
        $before = self::network()['bind_address'];
        if ($bind !== null || $net !== null) {
            $values = array_filter(['bind_address' => $bind, 'home_network' => $net], fn ($v) => $v !== null && $v !== '');
            $kept = array_merge((array) BoxChoices::get('folders', []), $values);
            BoxChoices::put('folders', $kept);
            $file = (string) config('folders.network_file', storage_path('app/folders-network.json'));
            if (@file_put_contents($file, (string) json_encode($kept, JSON_PRETTY_PRINT)) === false) {
                throw new HttpResponseException(response()->json(['error' => __('The home network could not be written on this box.')], 500));
            }
            // This request reads the new values now. A cached config is built again, so later requests read them too.
            config(['folders.bind_address' => self::network()['bind_address'], 'folders.home_network' => self::network()['home_network']]);
            self::rebuildCachedConfig();
            $summary[] = __('Home network saved');
        }
        $programs = app(BundlePrograms::class);
        // A running file share takes a new home address only at a start: the host copies it into .env
        // first (scripts/ops/bundle_supervisor.py), then docker compose publishes the port on it.
        // A waiting stop of the file share is the owner's last wish, so no start replaces it.
        $named = array_merge((array) ($data['start'] ?? []), (array) ($data['stop'] ?? []));
        if (self::network()['bind_address'] !== $before && ! in_array('file_share', $named, true)) {
            $share = (array) rescue(fn () => $programs->health('file_share'), [], false);
            $waitingStop = (($share['waiting']['action'] ?? null) === 'stop');
            if (! $waitingStop && in_array((string) ($share['state'] ?? 'unknown'), ['running', 'unhealthy'], true)) {
                $data['start'] = array_merge((array) ($data['start'] ?? []), ['file_share']);
            }
        }
        foreach (['stop' => (array) ($data['stop'] ?? []), 'start' => (array) ($data['start'] ?? [])] as $action => $ids) {
            foreach (array_unique($ids) as $id) {
                $problem = $programs->request((string) $id, $action, $uid, 'setup');
                if ($problem !== null) {
                    throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
                }
                $summary[] = $action === 'stop' ? __('Stop :id', ['id' => $id]) : __('Start :id', ['id' => $id]);
            }
        }

        return ['next' => null, 'summary' => $summary === [] ? null : ReaderLanguage::list($summary), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        $programs = app(BundlePrograms::class);
        foreach (BundlePrograms::SERVER_TOOLS as $id) {
            if ((string) rescue(fn () => $programs->health($id)['state'], 'unknown', false) === 'running') {
                return 'done';
            }
        }

        return null;
    }

    /** The values in force: .env first, then the saved choice, then the defaults. Reads no cached file value. */
    public static function network(): array
    {
        $kept = (array) BoxChoices::get('folders', []);

        return [
            'bind_address' => (string) (config('folders.bind_address_env') ?: ($kept['bind_address'] ?? null) ?: config('folders.bind_address', '127.0.0.1')),
            'home_network' => (string) (config('folders.home_network_env') ?: ($kept['home_network'] ?? null) ?: config('folders.home_network', '')),
        ];
    }

    /** An installed box caches its config (get-started.sh bake_config). Build it again so it reads the saved file. */
    private static function rebuildCachedConfig(): void
    {
        if (! app()->configurationIsCached()) {
            return;
        }
        try {
            Artisan::call('config:cache');
        } catch (\Throwable $e) {
            Log::warning('S7.4: the config cache was not built again; the file share reads the old home address until the next config:cache.', ['error' => $e->getMessage()]);
        }
    }

    private function pageDefaults(): array
    {
        return ['sets' => [], 'can_node' => true, 'bundles' => [], 'external' => [], 'host' => ['memory_mb' => null, 'disk_free_gb' => null], 'programs' => [], 'can_programs' => true];
    }
}
