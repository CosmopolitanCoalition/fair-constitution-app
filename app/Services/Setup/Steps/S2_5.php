<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Links\NodeConnect;
use App\Services\Node\FirstRun;
use App\Services\Satellite\OwnBox;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\Request;

/**
 * Setup flow S2.5 (W-0780): a satellite pairs with its main box, inside the flow.
 *
 *   1. Link the box: the main box address from S1.2 is filled in. Both owners compare the digits.
 *   2. 'Make this my own box': this box asks the main box to take it as the person's own box
 *      (OwnBox::ask). One approval there sets calendar and task sync, media and the voice relay.
 *
 * While the request waits the page shows a QR code of the page on the main box where the person
 * approves it, and asks /node/kind/data every few seconds until the link is there. The person
 * uses the same email on both boxes. Box step, satellite only (the step list says so).
 */
class S2_5 extends BaseStepPage
{
    use LinksABox;

    /** The page on the main box that lists the requests that wait. */
    // The older address of the links part of the sharing page (W-0579). The main box may still run an older version, and a newer one leads on.
    public const APPROVE_PATH = '/node/sharing';

    /** The address the page asks while it waits (SatelliteController::data). */
    public const POLL_URL = '/node/kind/data';

    public function part(): string
    {
        return 'pair';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();
        $main = self::mainBoxUrl();
        $chain = app(NodeConnect::class)->chain(DisplaySession::operator($request), $main);
        $own = app(OwnBox::class);
        $link = $user === null ? null : $own->mainLink($user);
        $pending = $user === null ? null : $own->pendingRequest($user);
        $half = $link !== null ? 'done' : ($pending !== null ? 'waiting' : $chain['half']);

        return [
            'part' => $this->part(),
            'chain' => $chain,
            'half' => $half,
            'main_box_url' => $main,
            'approve_url' => $main !== null ? $main.self::APPROVE_PATH : null,
            'poll_url' => self::POLL_URL,
            'email' => $user !== null ? (string) $user->email : '',
            'main' => $link === null ? null : ['name' => (string) ($link->peer_name ?: $link->peer_server_id)],
        ];
    }

    public function sample(array $ctx): array
    {
        $main = 'https://home.example.org';

        return [
            'part' => $this->part(),
            'chain' => self::sampleChain($main),
            'half' => 'confirm',
            'main_box_url' => $main,
            'approve_url' => $main.self::APPROVE_PATH,
            'poll_url' => null,
            'email' => 'sam@example.org',
            'main' => null,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'action' => ['required', 'string', 'in:'.implode(',', array_merge(self::connectActions(), ['own']))],
            'peer' => ['nullable', 'required_if:action,own', 'uuid'],
        ] + $this->connectRules();
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($this->runConnect($request, $data)) {
            return $this->stay(__('Box link step saved'));
        }
        $why = app(OwnBox::class)->ask($request->user(), (string) $data['peer']);
        if ($why !== null) {
            $this->refuse($why);
        }

        return $this->stay(__('Asked the main box to take this box'));
    }

    public function probe(?User $user): ?string
    {
        $user ??= User::query()->where('is_operator', true)->orderBy('created_at')->first();
        if ($user === null || ! OwnBox::ready()) {
            return 'not_started';
        }
        $own = app(OwnBox::class);
        if ($own->mainLink($user) !== null) {
            return 'done';
        }

        return $own->pendingRequest($user) !== null ? 'running' : 'not_started';
    }

    /** The main box address the satellite typed at S1.2, or null. */
    public static function mainBoxUrl(): ?string
    {
        $settings = FirstRun::peek();
        $url = $settings !== null ? trim((string) (FirstRun::record($settings)['main_box_url'] ?? '')) : '';

        return $url !== '' ? NodeConnect::baseUrl($url) : null;
    }
}
