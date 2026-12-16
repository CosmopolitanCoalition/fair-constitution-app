<?php

namespace App\Services\Setup\Steps\Concerns;

use App\Models\User;
use App\Services\Links\NodeConnect;
use App\Support\DisplaySession;
use App\Support\SetupRun;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane join (W-0780): the parts every setup step of lane join shares.
 *
 * The chained page (S2.4, S2.5, S2.7 on another box, S3.3) has two halves on one page:
 *   1. link the box: type the address, compare the six groups of digits, confirm (NodeConnect);
 *   2. ask to join, over the link (JoinLinks or OwnBox).
 * Each half saves through the one setup save address with an 'action'. Each half is resumable:
 * props() reads where the box stands (NodeConnect::chain) every time the page opens.
 *
 * A step of this lane shows the page Setup/Steps/JoinSteps with its own part.
 */
trait LinksABox
{
    /** The actions of the connect half. */
    public static function connectActions(): array
    {
        return ['allow', 'connect', 'confirm', 'refuse', 'resend'];
    }

    public function component(): string
    {
        return 'Setup/Steps/JoinSteps';
    }

    /** The validation rules of the connect half. */
    protected function connectRules(): array
    {
        return [
            'address' => ['nullable', 'string', 'max:300'],
            'connection' => ['nullable', 'uuid'],
            'mismatch' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Runs one action of the connect half. False when the action is not a connect action.
     * A refusal of the service ends the request with its sentence (422).
     */
    protected function runConnect(Request $request, array $data): bool
    {
        $action = (string) ($data['action'] ?? '');
        if (! in_array($action, self::connectActions(), true)) {
            return false;
        }
        $operator = DisplaySession::operator($request);
        $connect = app(NodeConnect::class);
        $id = (string) ($data['connection'] ?? '');
        $why = match ($action) {
            'allow' => $connect->allow($operator),
            'connect' => $connect->start($request->user(), $operator, (string) ($data['address'] ?? '')),
            'confirm' => $connect->confirm($request->user(), $operator, $id),
            'refuse' => $connect->refuse($operator, $id, (bool) ($data['mismatch'] ?? false)),
            'resend' => $connect->resend($operator, $id),
        };
        if ($why !== null) {
            $this->refuse($why);
        }

        return true;
    }

    /** Ends the save with one plain sentence. The page shows it. */
    protected function refuse(string $why): never
    {
        throw new HttpResponseException(response()->json(['error' => __($why)], 422));
    }

    /** The answer of a save that keeps the person on this step: the page opens again with fresh props. */
    protected function stay(?string $summary = null): array
    {
        return ['next' => SetupRun::STEP_PATH.$this->id(), 'summary' => $summary, 'reload' => false];
    }

    /** The answer of a save that ends this step: the flow goes on to the next step. */
    protected function onward(?string $summary = null): array
    {
        return ['next' => null, 'summary' => $summary, 'reload' => false];
    }

    /** The newest join request of this kind that this person (or, for a node request, this box) sent. */
    protected function latestRequest(?User $user, string $kind, string $direction = 'outgoing'): ?object
    {
        if (! Schema::hasTable('join_requests')) {
            return null;
        }
        $q = DB::table('join_requests')->where('kind', $kind)->where('direction', $direction);
        if (! in_array($kind, ['community', 'organization'], true) || $direction === 'local') {
            if ($user === null) {
                return null;
            }
            $q->where('requester_user_id', (string) $user->id);
        }

        return $q->orderByDesc('created_at')->first();
    }

    /** A request row as the page shows it. */
    protected static function shapeRequest(?object $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id, 'status' => (string) $row->status, 'target' => (string) ($row->target_label ?? ''),
            'node' => $row->peer_name !== null ? (string) $row->peer_name : null, 'note' => $row->decision_note !== null ? (string) $row->decision_note : null,
        ];
    }

    /** The half of the page after the connect half: waiting or done, from the join request. */
    protected static function afterJoin(array $chain, ?array $request): string
    {
        if ($request !== null && $request['status'] === 'pending') {
            return 'waiting';
        }
        if ($request !== null && $request['status'] === 'approved') {
            return 'done';
        }

        return $chain['half'];
    }

    /** A sample chain for the rehearsal: the digits half, with made-up digits. No database read. */
    protected static function sampleChain(string $address): array
    {
        return [
            'half' => 'confirm', 'links_on' => true, 'operator' => true, 'address' => $address, 'this_box' => 'https://home.example.org',
            'connection' => ['id' => '00000000-0000-4000-8000-000000000001', 'direction' => 'outgoing', 'node' => parse_url($address, PHP_URL_HOST) ?: $address,
                'address' => $address, 'fingerprint' => '1234 5678 9012 3456 7890 1234', 'status' => 'pending', 'confirmed_here' => false,
                'confirmed_by' => null, 'confirmed_there' => false, 'refused_side' => null, 'reason' => null, 'at' => null, 'decided_at' => null,
                'not_told' => false, 'can_confirm' => true, 'can_refuse' => true, 'can_resend' => false],
            'peer_id' => null, 'peer_name' => null,
        ];
    }
}
