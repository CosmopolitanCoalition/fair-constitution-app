<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\BundlePrograms;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\BoxChoices;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S7.4 (W-0781): server tools. Box step, asked of the owner.
 *
 * One switch per program (BundlePrograms::SERVER_TOOLS) with its memory: the home file share, the
 * stream server, chat and calls (it starts the call server with it), the call server. Each says
 * 'ready to start' or 'running'. A start or a stop is a request for the host step
 * (scripts/ops/bundle_supervisor.py, installed in S0.1); without it a request waits.
 * The file share asks for the home address of this box and the home network: they are kept in
 * storage/app/folders-network.json, which config/folders.php reads when .env has no value.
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
            'folders' => ['bind_address' => (string) config('folders.bind_address', '127.0.0.1'), 'home_network' => (string) config('folders.home_network', '')],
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
            'folders_home_network' => ['nullable', 'string', 'max:43', 'regex:#^(\d{1,3}\.){3}\d{1,3}/(\d|[12]\d|3[0-2])$#'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $summary = [];
        $bind = $data['folders_bind_address'] ?? null;
        $net = $data['folders_home_network'] ?? null;
        if ($bind !== null || $net !== null) {
            $values = array_filter(['bind_address' => $bind, 'home_network' => $net], fn ($v) => $v !== null && $v !== '');
            $kept = array_merge((array) BoxChoices::get('folders', []), $values);
            BoxChoices::put('folders', $kept);
            $file = (string) config('folders.network_file', storage_path('app/folders-network.json'));
            if (@file_put_contents($file, (string) json_encode($kept, JSON_PRETTY_PRINT)) === false) {
                throw new HttpResponseException(response()->json(['error' => __('The home network could not be written on this box.')], 500));
            }
            // This request reads the new values as config/folders.php will on the next start.
            config(['folders.bind_address' => env('FOLDERS_BIND_ADDRESS') ?: ($kept['bind_address'] ?? '127.0.0.1'),
                'folders.home_network' => env('FOLDERS_HOME_NETWORK') ?: ($kept['home_network'] ?? '')]);
            $summary[] = 'Home network saved';
        }
        $programs = app(BundlePrograms::class);
        foreach (['stop' => (array) ($data['stop'] ?? []), 'start' => (array) ($data['start'] ?? [])] as $action => $ids) {
            foreach (array_unique($ids) as $id) {
                $problem = $programs->request((string) $id, $action, $uid, 'setup');
                if ($problem !== null) {
                    throw new HttpResponseException(response()->json(['error' => __($problem)], 422));
                }
                $summary[] = ucfirst($action).' '.$id;
            }
        }

        return ['next' => null, 'summary' => $summary === [] ? null : implode(', ', $summary), 'reload' => false];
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

    private function pageDefaults(): array
    {
        return ['sets' => [], 'can_node' => true, 'bundles' => [], 'external' => [], 'host' => ['memory_mb' => null, 'disk_free_gb' => null], 'programs' => [], 'can_programs' => true];
    }
}
