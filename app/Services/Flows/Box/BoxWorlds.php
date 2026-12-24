<?php

namespace App\Services\Flows\Box;

use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Links\NodeConnect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF11: the sample things of the box guides, made only inside a rehearsal (Practice\Rehearsal
 * rolls every row back).
 *
 *   box-link  a request to link from a sample box, waiting for the owner of this box: one incoming
 *             row of node_connections, as NodeConnect::receive keeps it. The sample box has its own
 *             own key, so the six groups of numbers are made from the two keys the real way.
 *   box-peer-link  an approved link between this box and a sample box, as JoinLinks keeps it: one
 *             row of peer_links (a community link, made by the other box). The leave-mesh guide ends it.
 */
final class BoxWorlds
{
    public function build(string $make, ?User $for, array $with): array
    {
        if (! Rehearsal::open()) {
            throw new \LogicException('A sample thing is made only inside a rehearsal.');
        }

        return match ($make) {
            'box-link' => $this->link($for, (string) ($with['name'] ?? __('Sample box'))),
            'box-peer-link' => $this->peerLink($for, (string) ($with['name'] ?? __('Sample box'))),
        };
    }

    /**
     * The ids and the key of the sample box are the same in every rehearsal of the same person, so the
     * request a read found is the request a later act confirms (each act runs in its own rehearsal).
     */
    private function link(?User $for, string $name): array
    {
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL, 'statecraft-practice:box-link:'.($for?->getKey() ?? 'box').':'.$part)->toString();
        if (! Schema::hasTable('node_connections')) {
            return [];
        }
        $mine = app(InstanceIdentityService::class)->publicKey();
        $seed = hash('sha256', $key('key'), true);
        $theirs = sodium_bin2base64(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)), SODIUM_BASE64_VARIANT_ORIGINAL);
        $id = $key('request');
        $digits = (string) NodeConnect::fingerprint($mine, $theirs);
        DB::table('node_connections')->insert([
            'id' => $id, 'wire_id' => $key('wire'), 'direction' => 'incoming', 'peer_server_id' => $key('server'),
            'peer_name' => $name, 'peer_url' => 'https://sample-box.example.invalid', 'peer_public_key' => $theirs, 'fingerprint' => $digits,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'name' => $name, 'digits' => $digits];
    }

    /** An approved community link with a sample box. The sample box cannot be reached, as in every rehearsal. */
    private function peerLink(?User $for, string $name): array
    {
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL, 'statecraft-practice:box-peer-link:'.($for?->getKey() ?? 'box').':'.$part)->toString();
        if (! Schema::hasTable('peer_links')) {
            return [];
        }
        $id = $key('link');
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => $key('wire'), 'join_request_id' => $key('request'), 'direction' => 'incoming', 'kind' => 'community',
            'target_label' => __('This box'), 'requester_name' => $name, 'peer_server_id' => $key('server'), 'peer_name' => $name,
            'scopes' => json_encode(['members']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'name' => $name];
    }
}
