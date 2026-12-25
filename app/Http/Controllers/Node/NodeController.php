<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\NodeKits;
use App\Support\NodeCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * The node surfaces: what this box hosts, which datastores a person owns and who may use them,
 * what is shared with peers, which bundled tools to add, and the assistant with its tools and
 * surfaces. Pages read the catalog plus real counts. Choices on these pages are held in the
 * browser until the wiring items in the rubric land.
 */
class NodeController extends Controller
{
    public function home(Request $request)
    {
        return Inertia::render('Node/Home', [
            'node' => $this->nodeFacts(),
            'kits' => $this->kits(),
            'counts' => $this->counts($request->user()->id),
            // Only the node operator switches a kit. Everyone reads the state.
            'can_switch' => (bool) $request->user()->is_operator,
            // W-0494 - how the Community kit runs: the simulation or a real community.
            'community' => \App\Support\CommunityMode::shared('/node'),
            // W-0828 - the display-only community demo, and whether a real government stands.
            'demo_display' => \App\Support\DemoDisplayMode::shared('/node') + ['government' => \App\Support\DemoDisplayMode::standingGovernment()],
            // Lane satellite-node (travel-box-shape): full or satellite, read only. It is chosen at the first setup.
            'node_kind' => \App\Services\Satellite\NodeKind::current(),
        ]);
    }

    public function data(Request $request)
    {
        $counts = $this->counts($request->user()->id);

        $kits = app(NodeKits::class);

        return Inertia::render('Node/Data', [
            // A store that belongs to a kit that is off is left out.
            'stores' => collect(NodeCatalog::datastores())->filter(fn ($s) => $kits->storeOn($s['id']))->values()->map(fn ($s) => $s + ['count' => $s['table'] ? ($counts[$s['table']] ?? null) : null, 'status_name' => NodeCatalog::word($s['status']), 'owner_name' => NodeCatalog::word($s['owner'])])->all(),
            'audiences' => \App\Support\Words::of(NodeCatalog::AUDIENCES),
            'rights' => \App\Support\Words::of(NodeCatalog::ASSISTANT_RIGHTS),
            'after' => \App\Support\Words::of(NodeCatalog::AFTER_RELATIONSHIP),
            'replication' => NodeCatalog::replication(),
        ]);
    }

    /** Work row W-0579: the links of this box are the second part of the one sharing page. This address leads there. */
    public function sharing(Request $request)
    {
        return redirect('/settings/sharing?'.http_build_query(['part' => 'links'] + $request->query()));
    }

    /** @return array{sharing: array, peers: array} the values of the links part of the sharing page */
    public function linksProps(): array
    {
        return ['sharing' => NodeCatalog::sharing(), 'peers' => $this->peers()];
    }

    public function bundles(Request $request)
    {
        return Inertia::render('Node/Bundles', [
            // W-0526 - the bundles a person installs, removes and checks. The bundle class owns the answer.
            'sets' => app(\App\Services\Node\Bundles::class)->listing((string) $request->user()->id),
            'can_node' => \App\Support\DisplaySession::operator($request),
            // The self-hosted programs and outside services, for reading. This page does not start or stop them.
            'bundles' => NodeCatalog::bundles(),
            'external' => NodeCatalog::externalConnections(),
            'host' => $this->hostSize(),
            // Lane bundles: the programs bundles run on the box, with health, measured figures and requests.
            'programs' => app(\App\Services\Node\BundlePrograms::class)->listing(),
            // W-1118: the bridges to outside chats, with their notice and what each lacks.
            'bridges' => app(\App\Services\Matrix\Bridges\BoxBridges::class)->all(),
            'can_programs' => \App\Support\DisplaySession::operator($request) && ! \App\Support\DisplaySession::isKiosk($request),
        ]);
    }

    /**
     * Work row W-0579: this page held a choice of model that no code read and an explanation. The model is chosen on the
     * Assistant keys page, the rights per store on the datastores page, and the tools page links to both. This address leads there.
     */
    public function assistant(Request $request)
    {
        return redirect()->route('settings.tools');
    }

    /** The tools page is the one under Settings. This address is kept so that no old link breaks. */
    public function tools(Request $request)
    {
        return redirect()->route('settings.tools');
    }

    /** Where the assistant can be used is part of the Interfaces page. This address is kept so that no old link breaks. */
    public function surfaces(Request $request)
    {
        return redirect()->route('settings.interfaces');
    }

    /** Facts about the box that exist today. */
    private function nodeFacts(): array
    {
        $row = Schema::hasTable('instance_settings') ? DB::table('instance_settings')->whereNull('deleted_at')->first() : null;

        return [
            'name' => $row->instance_name ?? null,
            'federation' => (bool) ($row->federation_enabled ?? false),
            'setup_mode' => $row->setup_mode ?? null,
            'map_mode' => $row->map_mode ?? null,
            'setup_done' => (bool) ($row->setup_completed_at ?? false),
            'host' => request()->getHost(),
        ];
    }

    /** The four kits, read from the one class that answers which kits are on (W-0533). */
    private function kits(): array
    {
        return app(NodeKits::class)->rows();
    }

    private function peers(): array
    {
        if (! Schema::hasTable('federation_peers')) {
            return [];
        }

        return DB::table('federation_peers')->orderBy('created_at')->limit(50)->get()->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name ?? $p->url, 'status' => $p->status ?? null,
        ])->all();
    }

    private function counts(string $userId): array
    {
        $out = [];
        foreach (['personal_events', 'personal_tasks', 'crm_contacts', 'mail_messages', 'user_secrets', 'api_keys'] as $t) {
            $out[$t] = $this->countWhere($t, $userId);
        }

        return $out;
    }

    private function countWhere(string $table, string $userId, ?callable $extra = null): ?int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
            return null;
        }
        $q = DB::table($table)->where('user_id', $userId);
        if ($extra) {
            $extra($q);
        }

        return $q->count();
    }

    /** Memory and free disk of the host. */
    private function hostSize(): array
    {
        // The box is the host, not this container: read the host total from meminfo.
        $mem = null;
        $info = is_readable('/proc/meminfo') ? (string) @file_get_contents('/proc/meminfo') : '';
        if (preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $info, $m)) {
            $mem = (int) round(((int) $m[1]) / 1024);
        }
        $free = @disk_free_space(base_path());

        return ['memory_mb' => $mem, 'disk_free_gb' => $free ? (int) round($free / 1073741824) : null];
    }
}
