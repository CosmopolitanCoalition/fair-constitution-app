<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\LocalNames;

/**
 * W-0673, W-0824: the services of the home-names guide (resources/flows/home-names.json): the names of the
 * boxes in the DNS server of a pfSense firewall, so that each name goes straight to its box at home.
 *
 *   names.state    (read) how many entries there are, what is missing, the last check
 *   names.entries  (read) each host override with the four fields the pfSense page asks for
 *   names.check    asks for each name one time
 *
 * Practice: a sample entry, and a sample answer of the check. Nothing is asked over the network.
 */
final class HomeNamesGuide
{
    private const PAGE = '/node/local-names';

    public function __construct(private readonly LocalNames $names) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);
        if (! $owner) {
            return $id === 'names.check' ? ['status' => 'refused', 'reason' => __('Only the owner of this box tests its names.')]
                : ['status' => 'read', 'may_act' => false, 'offer_practice' => true, 'records' => [], 'lines' => [['key' => 'hn_owner_only']]];
        }
        $practice = Rehearsal::open();
        $s = $practice ? ['name' => 'box.sample-domain.example', 'home_address' => '192.0.2.10', 'unknown' => [], 'last_check' => null, 'entries' => [
            ['name' => 'box.sample-domain.example', 'host' => 'box', 'parent' => 'sample-domain.example', 'ip' => '192.0.2.10', 'note' => __('This box')]]] : $this->names->state();
        $missing = array_values(array_filter([
            $s['name'] === null ? ['key' => 'hn_no_name'] : null,
            $s['home_address'] === null ? ['key' => 'hn_no_home'] : null,
            ...array_map(fn ($u) => ['key' => 'hn_unknown', 'args' => ['name' => $u['label']]], array_slice($s['unknown'], 0, 5)),
        ]));

        return match ($id) {
            'names.state' => ['status' => 'read', 'may_act' => true, 'offer_practice' => false, 'lines' => [
                ['key' => 'hn_count', 'args' => ['n' => count($s['entries'])]], ...$missing,
                ['key' => $s['last_check'] === null ? 'hn_untested' : ($s['last_check']['ok'] ? 'hn_works' : 'hn_not_all')],
            ]],
            'names.entries' => ['status' => 'read', 'lines' => $missing, 'records' => array_map(fn ($e) => ['about' => 'override', 'name' => $e['name'], 'value' => $e['ip'], 'fields' => [
                ['name' => 'host', 'value' => $e['host']], ['name' => 'parent', 'value' => $e['parent']], ['name' => 'ip', 'value' => $e['ip']], ['name' => 'note', 'value' => $e['note']],
            ]], array_slice($s['entries'], 0, 12)), 'links' => [['key' => 'hn_open_page', 'href' => self::PAGE]]],
            'names.check' => $this->check($practice),
        };
    }

    private function check(bool $practice): array
    {
        $r = $practice ? ['ok' => true, 'names' => [['name' => 'box.sample-domain.example', 'dns' => 'home', 'box' => null]]] : $this->names->check();
        $words = $this->names->words($r);

        return $r['ok'] ? ['status' => 'accepted', 'words' => $words] : ['status' => 'refused', 'reason' => $words];
    }
}
