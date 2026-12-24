<?php

namespace App\Services\Flows\Box;

use App\Jobs\Node\TellPeersNewAddressJob;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\BundlePrograms;
use App\Services\Node\DirectPath;
use App\Services\Node\PublicAccess;
use App\Services\Node\SelfAddress;
use App\Services\Node\TunnelMaker;
use Illuminate\Validation\ValidationException;

/**
 * W-0673, operator order 2026-12-23: the services of the reach-box guide (resources/flows/reach-box.json).
 * Each act is the act of the page Reach this box from outside, with the same owner right (BoxOwner).
 *
 *   reach.state         (read) the three ways and where each one stands
 *   reach.console       (read) the address of the tunnel page, the value it asks for, the help document
 *   reach.tunnel        saves the name and the tunnel token and asks the box to start the tunnel. The token is a
 *                       sealed value of the step: it goes to the vault, never into the run or an answer.
 *   reach.make          makes the tunnel at the provider with the DNS key this box keeps, and starts it
 *   reach.address       saves a name that points at the box's own outside address
 *   reach.check         asks the outside address one time
 *   reach.router        (read) the entry the home router needs
 *   reach.direct        asks the box to answer the name on port 443 at home
 *   reach.home          checks the path at home from inside the box
 *
 * Practice: the rows are written inside the rehearsal and rolled back. The list of names on disk is not
 * written and nothing is asked over the network: the two checks answer with a sample answer.
 */
final class ReachGuide
{
    public const CONSOLE = 'https://one.dash.cloudflare.com/';

    public function __construct(private readonly PublicAccess $access, private readonly DirectPath $direct) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        if ($id === 'reach.state') {
            return $this->state(BoxOwner::is($holder));
        }
        if (! BoxOwner::is($holder)) {
            return in_array($id, ['reach.console', 'reach.router'], true)
                ? ['status' => 'read', 'records' => [], 'lines' => [['key' => 'rb_owner_only']]]
                : ['status' => 'refused', 'reason' => __('Only the owner of this box changes how it is reached.')];
        }

        return match ($id) {
            'reach.console' => ['status' => 'read', 'service' => 'tunnel', 'console' => self::CONSOLE, 'help' => SetupHelp::href('tunnel'), 'video' => SetupHelp::video('tunnel'),
                'records' => [['about' => 'service', 'value' => PublicAccess::SERVICE_URL]], 'lines' => []],
            'reach.tunnel' => $this->save($holder, 'tunnel', $payload),
            'reach.make' => $this->make($holder, (string) ($payload['host'] ?? '')),
            'reach.address' => $this->save($holder, 'address', $payload),
            'reach.check' => $this->check(),
            'reach.router' => $this->router(),
            'reach.direct' => $this->startDirect($holder),
            'reach.home' => $this->checkDirect(),
        };
    }

    /** The state of each way: tunnel, direct, name. The page and the guide say the same words (keys rb_way_*). */
    public function ways(): array
    {
        $s = $this->access->state(false);
        $d = $this->direct->state(false);
        $host = $s['host'];
        $seen = ($s['last_check']['status'] ?? null) === 'reachable';
        $outside = fn (string $method): string => $host === null || $s['method'] !== $method ? 'off' : ($seen ? 'on' : 'set');

        return [
            ['id' => 'tunnel', 'state' => $outside('tunnel'), 'name' => $s['method'] === 'tunnel' ? $host : null],
            ['id' => 'direct', 'state' => $d['service']['state'] === 'running' ? (($d['last_check']['status'] ?? null) === 'ok' ? 'on' : 'set') : 'off', 'name' => $d['name']],
            ['id' => 'name', 'state' => $outside('address'), 'name' => $s['method'] === 'address' ? $host : null],
        ];
    }

    private function state(bool $owner): array
    {
        $lines = $owner ? [] : [['key' => 'rb_owner_only']];
        foreach ($this->ways() as $w) {
            $lines[] = ['key' => 'rb_way_'.$w['id'].'_'.$w['state'], 'args' => ['name' => (string) $w['name']]];
        }

        return ['status' => 'read', 'may_act' => $owner, 'offer_practice' => ! $owner, 'lines' => $lines];
    }

    private function save(FlowHolder $holder, string $method, array $p): array
    {
        if (! $this->access->ready()) {
            return ['status' => 'refused', 'reason' => __('This box cannot store the address yet. Run the database update first.')];
        }
        $before = SelfAddress::url();
        try {
            $this->access->save((string) $holder->userId(), ['method' => $method, 'host' => (string) ($p['host'] ?? ''), 'token' => (string) ($p['token'] ?? '')]);
        } catch (ValidationException $e) {
            return ['status' => 'refused', 'reason' => (string) collect($e->errors())->flatten()->first()];
        }
        TellPeersNewAddressJob::ifMoved($before);

        return ['status' => 'accepted', 'words' => $method === 'tunnel'
            ? __('The name and the tunnel token are saved. The box starts the tunnel now. This can take a minute.')
            : __('The name is saved.')];
    }

    private function make(FlowHolder $holder, string $host): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: a sample tunnel for :name is made. Nothing was asked.', ['name' => $host])];
        }
        $before = SelfAddress::url();
        $r = app(TunnelMaker::class)->make((string) $holder->userId(), $host);
        if (! $r['ok']) {
            return ['status' => 'refused', 'reason' => $r['words']];
        }
        TellPeersNewAddressJob::ifMoved($before);

        return ['status' => 'accepted', 'words' => $r['words']];
    }

    private function check(): array
    {
        $r = Rehearsal::open() ? ['status' => 'reachable'] : $this->access->check();

        return $r['status'] === 'reachable' ? ['status' => 'accepted', 'words' => __('The box answers at its outside address.')] : ['status' => 'refused', 'reason' => match ($r['status']) {
            'no_address' => __('No outside address is saved yet.'),
            'wrong_host' => __('Another computer answers at that address. Look at the name in the tunnel or in the DNS page.'),
            'certificate' => __('The address answers, and its certificate is not good.'),
            'refused' => __('The box may not ask that address.'),
            default => __('Nothing answers at that address yet. Wait two minutes and check again.'),
        }];
    }

    private function router(): array
    {
        $d = $this->direct->state(true);
        $lines = [];
        if ($d['name'] === null) {
            $lines[] = ['key' => 'rb_router_no_name'];
        }
        if ($d['home_address'] === null) {
            $lines[] = ['key' => 'rb_router_no_home'];
        }
        if ($d['name'] !== null && $d['certificate'] === null) {
            $lines[] = ['key' => 'rb_router_no_cert', 'args' => ['name' => $d['name']]];
        }

        return ['status' => 'read', 'lines' => $lines, 'records' => $d['router'] === null ? [] : [
            ['about' => 'router', 'host' => $d['router']['name'], 'value' => $d['router']['address']],
            ['about' => 'router_line', 'value' => $d['router']['hosts']],
        ], 'links' => array_values(array_filter([
            $d['home_address'] === null ? ['key' => 'rb_open_names', 'href' => '/node/zone'] : null,
            $d['certificate'] === null ? ['key' => 'rb_open_domains', 'href' => DomainGuide::PAGE] : null,
        ]))];
    }

    private function startDirect(FlowHolder $holder): array
    {
        $said = Rehearsal::open()
            ? app(BundlePrograms::class)->request(DirectPath::PROGRAM, 'start', (string) $holder->userId(), 'reach')
            : $this->direct->ask('start', (string) $holder->userId());

        return $said === null ? ['status' => 'accepted', 'words' => __('The box starts to answer the name at home. This can take a minute.')] : ['status' => 'refused', 'reason' => __($said)];
    }

    private function checkDirect(): array
    {
        $r = Rehearsal::open() ? ['status' => 'ok', 'router' => 'home'] : $this->direct->check();
        if ($r['status'] !== 'ok') {
            return ['status' => 'refused', 'reason' => match ($r['status']) {
                'no_name' => __('The box has no name yet.'),
                'no_certificate' => __('The box has no certificate for its name yet. The page Addresses and domains makes one.'),
                'no_service' => __('The box does not answer the name at home yet. Wait one minute and check again.'),
                default => __('Another program answers for the name at home.'),
            }];
        }

        return $r['router'] === 'home' ? ['status' => 'accepted', 'words' => __('At home the name goes straight to the box.')]
            : ['status' => 'refused', 'reason' => __('The box is ready. The home router does not send the name to the box yet.')];
    }
}
