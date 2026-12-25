<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\BoxFirewall;

/**
 * W-1112: the services of the close-box guide (resources/flows/close-box.json).
 *
 *   ports.state    (read) what the firewall does now, and what is in the way of closing the box
 *   ports.list     (read) the services that answer now and from where, and each open port not on the list
 *   ports.blocked  (read) what a closed box would stop
 *   ports.close    closes the box for two minutes
 *   ports.keep     keeps it closed
 *
 * Practice: a sample box with one port that nobody listed. No rule is changed.
 */
final class CloseBoxGuide
{
    private const REACH = ['box' => 'cb_r_box', 'home' => 'cb_r_home', 'mesh' => 'cb_r_mesh', 'internet' => 'cb_r_internet'];

    public function __construct(private readonly BoxFirewall $firewall) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $act = in_array($id, ['ports.close', 'ports.keep'], true);
        if (! BoxOwner::is($holder)) {
            return $act ? ['status' => 'refused', 'reason' => __('Only the owner of this box closes it.')]
                : ['status' => 'read', 'may_act' => false, 'offer_practice' => true, 'lines' => [['key' => 'cb_owner_only']]];
        }
        $practice = Rehearsal::open();
        if ($act) {
            $no = $practice ? null : ($id === 'ports.close' ? $this->firewall->close($holder->userId()) : $this->firewall->keep($holder->userId()));

            return $no !== null ? ['status' => 'refused', 'reason' => $no]
                : ['status' => 'accepted', 'words' => $id === 'ports.close' ? __('The box closes in some seconds. You have two minutes to keep it closed.') : __('The box stays closed. Only the services on the list answer.')];
        }
        $s = $practice ? self::sample() : $this->firewall->state();

        return ['status' => 'read', 'may_act' => true, 'offer_practice' => ! $practice && $s['helper'] !== 'on', 'lines' => match ($id) {
            'ports.state' => $this->stand($s),
            'ports.list' => $this->list($s),
            'ports.blocked' => $this->blocked($s),
        }];
    }

    private function stand(array $s): array
    {
        $out = [match (true) {
            $s['helper'] !== 'on' => ['key' => 'cb_helper_'.$s['helper']],
            $s['asked'] => ['key' => 'cb_asked'],
            $s['phase'] === 'trial' => ['key' => 'cb_trial', 'args' => ['n' => (int) $s['left']]],
            $s['phase'] === 'closed' => ['key' => 'cb_closed'],
            default => ['key' => 'cb_watch'],
        }];
        if (in_array($s['said'], ['not_kept', 'refused', 'ask_again', 'opened_at_box'], true) && ! $s['asked']) {
            $out[] = ['key' => 'cb_said_'.$s['said']];
        }

        return $out;
    }

    private function list(array $s): array
    {
        $out = [];
        foreach ($s['services'] as $x) {
            if ($x['seen'] === 'open' && ! $x['inside'] && $x['reach'] !== 'box') {
                $out[] = ['key' => 'cb_row', 'args' => ['name' => $x['name']], 'keys' => ['reach' => self::REACH[$x['reach']]]];
            }
        }
        foreach (array_slice($s['unlisted'], 0, 8) as $x) {
            $out[] = ['key' => $x['who'] === null ? 'cb_odd' : 'cb_odd_who', 'args' => ['port' => (string) $x['port'], 'who' => (string) $x['who']]];
        }

        return $out === [] ? [['key' => $s['helper'] === 'none' ? 'cb_helper_none' : 'cb_none_open']] : $out;
    }

    private function blocked(array $s): array
    {
        $out = [];
        foreach (array_slice($s['blocked'], 0, 10) as $x) {
            $out[] = ['key' => 'cb_stop_'.$x['from'].($x['tried'] ? '_tried' : ''), 'args' => ['name' => $x['name'] ?? (string) $x['who'], 'port' => (string) $x['port']]];
        }

        return $out === [] ? [['key' => 'cb_stop_none']] : $out;
    }

    /** The practice box: the pages, the remote sign-in, and one program that nobody listed. */
    private static function sample(): array
    {
        $in = fn ($port, $program, $service = null) => ['proto' => 'tcp', 'port' => $port, 'bind' => 'net', 'program' => $program, 'service' => $service, 'short' => false];

        return \App\Services\Node\ExposedServices::compare([], [$in((int) (\App\Services\Node\ExposedServices::ports('web')[0]['port']), null, 'nginx'), $in(22, 'sshd'), $in(9999, 'sample-program')],
            [['proto' => 'tcp', 'port' => 22, 'from' => 'outside']])
            + ['ready' => true, 'helper' => 'on', 'phase' => 'watch', 'asked' => false, 'left' => null, 'kept' => false, 'said' => '', 'seen_at' => null];
    }
}
