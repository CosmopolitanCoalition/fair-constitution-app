<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Links\JoinLinks;
use App\Services\Links\NodeConnect;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S3.3 (W-0780): ask to join a community box. One page, two halves.
 *
 *   1. Link the box: the address picked at S3.2 (or typed here); compare digits; confirm.
 *   2. Choose what to share and send. The switch 'Payments between the two boxes' is off by
 *      default; on, the request also asks for the 'economy' scope (JoinLinks::SCOPES).
 *
 * Status: waiting, approved or refused. 'Approval gives a link. You still live in places on your
 * own box until the community says otherwise.' Only the box owner sends a community request.
 */
class S3_3 extends BaseStepPage
{
    use LinksABox;

    /** What the page offers to share. 'economy' is the payments switch, shown apart. */
    public const SHARE = ['members', 'calendar', 'messages', 'datastore', 'storage', 'compute'];

    /** Ticked when the page opens. */
    public const DEFAULT_SHARE = ['members', 'calendar', 'messages'];

    public function part(): string
    {
        return 'community';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $typed = $request->query('address');
        $address = is_string($typed) && trim($typed) !== '' ? $typed : S3_2::picked();
        $chain = app(NodeConnect::class)->chain(DisplaySession::operator($request), $address);
        $sent = self::shapeRequest($this->latestRequest($request->user(), 'community'));

        return [
            'part' => $this->part(),
            'chain' => $chain,
            'share' => self::SHARE,
            'share_on' => self::DEFAULT_SHARE,
            'economy' => false,
            'request' => $sent,
            'half' => self::afterJoin($chain, $sent),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'part' => $this->part(),
            'chain' => self::sampleChain('https://riverside.example.org'),
            'share' => self::SHARE,
            'share_on' => self::DEFAULT_SHARE,
            'economy' => false,
            'request' => null,
            'half' => 'confirm',
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'action' => ['required', 'string', 'in:'.implode(',', array_merge(self::connectActions(), ['join']))],
            'peer' => ['nullable', 'required_if:action,join', 'uuid'],
            'scopes' => ['nullable', 'array', 'max:'.count(self::SHARE)],
            'scopes.*' => ['string', 'in:'.implode(',', self::SHARE)],
            'economy' => ['nullable', 'boolean'],
            'message' => ['nullable', 'string', 'max:500'],
        ] + $this->connectRules();
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($this->runConnect($request, $data)) {
            return $this->stay(__('Box link step saved'));
        }
        $scopes = self::scopesOf($data);
        if ($scopes === []) {
            $this->refuse(__('Choose at least one thing to ask for.'));
        }
        $why = app(JoinLinks::class)->send($request->user(), 'community', (string) $data['peer'], '', $scopes, $data['message'] ?? null);
        if ($why !== null) {
            $this->refuse($why);
        }

        return $this->stay(__('Asked to join a community box'));
    }

    public function probe(?User $user): ?string
    {
        if (! Schema::hasTable('join_requests') || ! Schema::hasTable('peer_links')) {
            return 'not_started';
        }
        if (DB::table('peer_links')->where('kind', 'community')->where('direction', 'outgoing')->where('status', 'active')->exists()) {
            return 'done';
        }

        return DB::table('join_requests')->where('kind', 'community')->where('direction', 'outgoing')->where('status', 'pending')->exists()
            ? 'running' : 'not_started';
    }

    /**
     * The scopes a request asks for: the ticked ones, plus 'economy' when the payments switch is on.
     *
     * @return list<string>
     */
    public static function scopesOf(array $data): array
    {
        $scopes = array_values(array_intersect(self::SHARE, (array) ($data['scopes'] ?? [])));
        if (! empty($data['economy'])) {
            $scopes[] = 'economy';
        }

        return $scopes;
    }
}
