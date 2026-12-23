<?php

namespace App\Services\FirstStart;

use App\Models\User;
use App\Services\Links\NodeConnect;
use Illuminate\Support\Facades\DB;

/**
 * Lane start-point (S3): join a box of the household at the first start.
 *
 * The join uses the node link that exists (NodeConnect, W-0614), unchanged in its checks:
 *   1. this box reads the signed reach document of the chosen box and sends a signed request;
 *   2. both boxes show the same digits (made from both public keys);
 *   3. the person here says the digits match, and the owner of the other box approves on its own
 *      page (/node/connect). The link starts only when both did. A refusal there ends it here.
 * The other box then is a trusted node of this box (federation_peers, made by PeerService).
 *
 * The one new piece: on a box with no account yet, the request and the confirmation here carry no
 * person (NodeConnect::start and confirm take a null person). The first visitor of such a box holds
 * the owner's rights, as on every other first-run page. Links to other nodes are switched on here
 * when they are off, through NodeConnect::allow, as the owner's "Allow links" button does.
 *
 * After the owner account exists, the same person makes this box their own box of the household on
 * the existing satellite step (OwnBox::ask, setup step S2.5 or /node/kind): that request names a
 * person, so it needs the account.
 */
class StartJoin
{
    /** Seconds between two re-asks of the other box while the status is read. */
    private const REASK_SECONDS = 5;

    public function __construct(private readonly NodeConnect $connect) {}

    /**
     * Sends the request to the box at $address.
     *
     * @return array{error: ?string, notice: ?string, connection: ?array<string, mixed>, stage: string, peer_id: ?string}
     */
    public function ask(?User $by, string $address): array
    {
        $base = NodeConnect::baseUrl($address);
        if ($base === null) {
            return $this->failed(__('Enter an address such as http://192.168.1.20:8080.'));
        }
        if (! $this->connect->ready()) {
            return $this->failed(__('This box is not ready for links yet.'));
        }
        $problem = $this->connect->allow(true);
        if ($problem !== null) {
            return $this->failed($problem);
        }
        $mine = fn () => DB::table('node_connections')->where('direction', 'outgoing')->where('peer_url', $base);
        $before = $mine()->pluck('id')->all();
        $problem = $this->connect->start($by, true, $base);
        // The row this call made. When it made none (a request already waits, or the box is known), the
        // open or approved one before it, then the newest.
        $row = $mine()->whereNotIn('id', $before)->first()
            ?? $mine()->whereIn('status', ['pending', 'approved'])->orderByDesc('created_at')->first()
            ?? $mine()->orderByDesc('created_at')->first();
        if ($row === null) {
            return $this->failed($problem ?? __('The request was not saved.'));
        }
        $refused = $row->status === 'refused';

        return ['error' => $refused ? $problem : null, 'notice' => $refused ? null : $problem] + $this->status((string) $row->id);
    }

    private function failed(string $error): array
    {
        return ['error' => $error, 'notice' => null, 'connection' => null, 'stage' => 'none', 'peer_id' => null];
    }

    /**
     * Where the request stands. While this side has confirmed and waits for the other owner, the
     * other box is asked again at most once every REASK_SECONDS seconds: its signed answer says when
     * its owner approved, so a box behind a router learns it too.
     *
     * @return array{connection: ?array<string, mixed>, stage: string, peer_id: ?string}
     */
    public function status(string $id): array
    {
        $row = $this->outgoing($id);
        if ($row === null) {
            return ['connection' => null, 'stage' => 'none', 'peer_id' => null];
        }
        $waiting = $row->status === 'pending' && $row->confirmed_here_at !== null && $row->confirmed_there_at === null;
        $owedRequest = $row->status === 'pending' && $row->owed === 'request';
        if (($waiting || $owedRequest) && \Illuminate\Support\Carbon::parse((string) $row->updated_at)->lte(now()->subSeconds(self::REASK_SECONDS))) {
            $this->connect->resend(true, (string) $row->id);
            $row = $this->outgoing($id);
        }
        $shape = $this->connect->one((string) $row->id, true);
        $stage = $this->stage($row);
        // The trusted node row the link made: the satellite step asks this node after the account exists.
        $peer = $stage === 'joined' ? DB::table('federation_peers')->where('server_id', strtolower((string) $row->peer_server_id))->value('id') : null;

        return ['connection' => $shape, 'stage' => $stage, 'peer_id' => $peer !== null ? (string) $peer : null];
    }

    /** The person here says the digits match. */
    public function confirm(?User $by, string $id): ?string
    {
        if ($this->outgoing($id) === null) {
            return __('There is no such request from this box.');
        }

        return $this->connect->confirm($by, true, $id);
    }

    /** The person here stops the request, or says the digits do not match. */
    public function cancel(string $id, bool $mismatch): ?string
    {
        if ($this->outgoing($id) === null) {
            return __('There is no such request from this box.');
        }

        return $this->connect->refuse(true, $id, $mismatch);
    }

    /**
     * sending   the other box has not received the request yet
     * compare   compare the digits and say they match
     * waiting   this side confirmed; the owner of the other box has not yet
     * joined    both confirmed: the other box is a trusted node of this box
     * refused   the request ended without a link
     */
    private function stage(object $row): string
    {
        return match (true) {
            $row->status === 'approved' => 'joined',
            $row->status === 'refused' => 'refused',
            $row->owed === 'request' => 'sending',
            $row->confirmed_here_at === null => 'compare',
            default => 'waiting',
        };
    }

    private function outgoing(string $id): ?object
    {
        if (! \Illuminate\Support\Str::isUuid($id) || ! $this->connect->ready()) {
            return null;
        }

        return DB::table('node_connections')->where('id', $id)->where('direction', 'outgoing')->first();
    }
}
