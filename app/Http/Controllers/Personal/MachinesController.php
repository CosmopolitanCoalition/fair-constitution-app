<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\Households;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Monitoring\NetworkState;
use App\Services\Monitoring\Topology;
use App\Services\Organizations\OrgAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Lane monitoring (W-0724, W-0739): the Machines and network page.
 *
 * A person sees the Zabbix problems and the network devices (UniFi and SNMP), with their state and a topology tree, of
 * every source they see: their own connections, and those of their households and organizations.
 * A source they do not see answers "not found". Only the person who made the connection changes
 * its priority table, its owner, its protected networks, its push secret, or marks a client known.
 * No answer ever holds the connection's key or the push secret, except the one answer that makes
 * a new push secret, which shows it to the keeper once.
 */
class MachinesController extends Controller
{
    public function __construct(private readonly MonitorSources $sources, private readonly Topology $topology) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/Machines', $this->state((string) $r->user()->id));
    }

    public function data(Request $r)
    {
        return response()->json($this->state((string) $r->user()->id));
    }

    public function one(Request $r, string $source)
    {
        $uid = (string) $r->user()->id;
        $row = $this->sources->find($uid, $source);
        abort_unless($row, 404);

        return response()->json($this->topology->view($row, $this->sources->keeps($uid, $row)));
    }

    public function priorities(Request $r, string $source)
    {
        [$uid, $row] = $this->kept($r, $source);
        $d = $r->validate(['priorities' => 'required|array|max:12', 'priorities.*' => 'integer|between:0,3']);
        abort_if(($no = $this->sources->savePriorities($uid, $row, $d['priorities'])) !== null, 422, $no ?? '');

        return $this->one($r, $source);
    }

    public function owner(Request $r, string $source)
    {
        [$uid, $row] = $this->kept($r, $source);
        $d = $r->validate(['owner_type' => 'required|string|in:'.implode(',', MonitorSources::OWNER_TYPES), 'owner_id' => 'nullable|uuid']);
        abort_if(($no = $this->sources->setOwner($uid, $row, $d['owner_type'], $d['owner_id'] ?? null)) !== null, 422, $no ?? '');

        return $this->one($r, $source);
    }

    public function networks(Request $r, string $source)
    {
        [$uid, $row] = $this->kept($r, $source);
        $d = $r->validate(['networks' => 'present|array|max:20', 'networks.*' => 'string|max:80']);
        abort_if(($no = $this->sources->saveNetworks($uid, $row, $d['networks'])) !== null, 422, $no ?? '');

        return $this->one($r, $source);
    }

    public function known(Request $r, string $source, string $client, NetworkState $network)
    {
        [, $row] = $this->kept($r, $source);
        abort_unless($network->markKnown($row, $client), 404);

        return $this->one($r, $source);
    }

    /** Makes a new push secret and shows it this once. */
    public function pushSecret(Request $r, string $source)
    {
        [$uid, $row] = $this->kept($r, $source);
        $secret = $this->sources->makePushSecret($uid, $row);
        abort_unless($secret !== null, 422, __('Only a Zabbix connection takes pushed problems.'));

        return response()->json(['secret' => $secret, 'path' => '/api/v1/monitor/'.$row->id.'/push']);
    }

    public function dropPush(Request $r, string $source)
    {
        [$uid, $row] = $this->kept($r, $source);
        $this->sources->dropPushSecret($uid, $row);

        return $this->one($r, $source);
    }

    /** The keeper reads the source now, without waiting for the scheduler. */
    public function poll(Request $r, string $source, MonitorPoller $poller)
    {
        [, $row] = $this->kept($r, $source);
        $poller->poll($row);

        return $this->one($r, $source);
    }

    /**
     * The source and the signed-in person, when that person sees it. A person who sees it but did
     * not make the connection is refused the change. Anyone else is told it does not exist.
     *
     * @return array{0: string, 1: object}
     */
    private function kept(Request $r, string $source): array
    {
        $uid = (string) $r->user()->id;
        $row = $this->sources->find($uid, $source);
        abort_unless($row, 404);
        abort_unless($this->sources->keeps($uid, $row), 403, __('Only the person who made this connection changes it.'));

        return [$uid, $row];
    }

    /** @return array<string, mixed> */
    private function state(string $uid): array
    {
        $sources = [];
        foreach ($this->sources->visibleTo($uid) as $row) {
            $sources[] = $this->topology->view($row, $this->sources->keeps($uid, $row));
        }

        return [
            'ready' => MonitorSources::ready(),
            'sources' => $sources,
            'owners' => $this->owners($uid),
            'setup' => ['zabbix' => '/connections/services/zabbix/setup', 'unifi' => '/connections/services/unifi/setup', 'snmp' => '/connections/services/snmp/setup'],
        ];
    }

    /**
     * The owners the person may give a source to: themselves, their households and their organizations.
     *
     * @return list<array{type: string, id: string, name: string}>
     */
    private function owners(string $uid): array
    {
        $out = [['type' => 'person', 'id' => $uid, 'name' => '']];
        if (Schema::hasTable('household_members')) {
            $ids = app(Households::class)->ids($uid, true);
            if ($ids !== []) {
                foreach (DB::table('households')->whereIn('id', $ids)->orderBy('name')->limit(20)->get(['id', 'name']) as $h) {
                    $out[] = ['type' => 'household', 'id' => (string) $h->id, 'name' => (string) $h->name];
                }
            }
        }
        $orgs = app(OrgAssets::class)->orgsOf($uid);
        if ($orgs !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', array_slice($orgs, 0, 50))->orderBy('name')->get(['id', 'name']) as $o) {
                $out[] = ['type' => 'organization', 'id' => (string) $o->id, 'name' => (string) $o->name];
            }
        }

        return $out;
    }
}
