<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Mesh\PeerBlocks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** W-1112 - the row of this box in node_network, and the boxes it is linked with. */
class NetworkStore
{
    public const TABLE = 'node_network';

    public const MEMBERS = 'node_network_members';

    private const JSON = ['successors', 'offers', 'told', 'owed', 'places', 'doors', 'lets_in', 'houses'];

    /** The columns of the ways over the network. A box before its database update has none of them. */
    private const WAYS = ['places' => [], 'doors' => [], 'carries' => false, 'way_server_id' => null, 'way_name' => null, 'way_host' => null, 'way_port' => null, 'way_state' => null, 'way_dns' => null, 'way_at' => null];

    /** The columns of the devices of the household and of the way out to the internet. */
    private const DEVICES = ['exits' => false, 'lets_in' => [], 'houses' => [], 'own_address' => null, 'own_dns' => null];

    public function __construct(private readonly InstanceIdentityService $identity) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(self::MEMBERS) && Schema::hasTable('peer_links') && Schema::hasTable('user_secrets');
    }

    /** The row with its JSON read. A box that chose nothing yet has a row with nothing in it. */
    public function row(): object
    {
        $row = DB::table(self::TABLE)->orderBy('created_at')->first();
        if ($row === null) {
            return (object) (array_fill_keys(self::JSON, []) + ['id' => null, 'serving' => false, 'host' => null, 'joins' => false, 'moves_by_itself' => true, 'network_id' => null, 'epoch' => 0,
                'primary_server_id' => null, 'primary_name' => null, 'primary_url' => null, 'primary_closed' => false, 'before_server_id' => null, 'api_secret_id' => null, 'api_ends_at' => null,
                'hello_at' => null, 'primary_ok_at' => null, 'failed_since' => null, 'address' => null, 'note' => null, 'updated_by' => null] + self::WAYS + self::DEVICES);
        }
        foreach (self::JSON as $column) {
            $value = json_decode((string) ($row->{$column} ?? ''), true);
            $row->{$column} = is_array($value) ? $value : [];
        }
        foreach (['serving', 'joins', 'moves_by_itself', 'primary_closed'] as $column) {
            $row->{$column} = (bool) $row->{$column};
        }
        $row = (object) ((array) $row + self::WAYS + self::DEVICES);
        $row->carries = (bool) $row->carries;
        $row->exits = (bool) $row->exits;

        return $row;
    }

    public function write(array $values): object
    {
        if (! PrivatePath::ready()) {
            $values = array_diff_key($values, self::WAYS);
        }
        if (! PersonalDevices::ready()) {
            $values = array_diff_key($values, self::DEVICES);
        }
        foreach (self::JSON as $column) {
            if (isset($values[$column])) {
                $values[$column] = json_encode($values[$column]);
            }
        }
        $values['updated_at'] = now();
        if (DB::table(self::TABLE)->update($values) === 0) {
            DB::table(self::TABLE)->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }

        return $this->row();
    }

    public function serverId(): string
    {
        return strtolower($this->identity->serverId());
    }

    /** What other boxes call this box. */
    public function name(): string
    {
        return mb_substr((string) (DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') ?: ''), 0, 200);
    }

    /**
     * The boxes this box has an approved link with, that it trusts and did not block.
     *
     * @return array<string, FederationPeer> server id => the box
     */
    public function links(): array
    {
        if (! $this->identity->isEnabled()) {
            return [];
        }
        $ids = DB::table('peer_links')->where('kind', 'community')->where('status', 'active')->whereNotNull('peer_server_id')
            ->whereIn('direction', ['incoming', 'outgoing'])->orderBy('created_at')->limit(1000)->pluck('peer_server_id')
            ->map(fn ($id) => strtolower((string) $id))->unique()->values()->all();
        $out = [];
        foreach (FederationPeer::query()->whereIn('server_id', $ids)->get() as $peer) {
            $id = strtolower((string) $peer->server_id);
            if ($id !== $this->serverId() && $peer->isTrusted() && trim((string) $peer->url) !== '' && ! PeerBlocks::blocks($id)) {
                $out[$id] = $peer;
            }
        }

        return $out;
    }
}
