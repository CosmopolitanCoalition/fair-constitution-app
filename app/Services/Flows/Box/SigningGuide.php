<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\PublicAccess;
use App\Services\Node\TunnelMaker;
use App\Services\Signing\SigningProgram;

/**
 * Row W-1115: the services of the signing-program guide (resources/flows/signing-program.json). Each act is
 * the act of the page Signing program, with the owner right (BoxOwner).
 *
 *   signing.state    (read) where the program, its name and its connection stand
 *   signing.on       asks the box to start the program
 *   signing.name     saves the name of the program
 *   signing.tunnel   adds the name to the tunnel this box made
 *   signing.records  (read) the name and the service, for a tunnel a person made
 *   signing.reach    asks the name one time if it leads to this box
 *   signing.door     (read) the address DocuSeal asks for at its first start, and the page that opens it
 *   signing.paper    (read) the signature sheet of the free edition, to upload to DocuSeal one time
 *   signing.connect  (read) the address of the API, and the page where the key is pasted
 *   signing.test     asks DocuSeal one time. When it answers, the connection serves the box
 *   signing.sheet    looks at the uploaded sheet and sets the places to sign on it
 *
 * Practice: nothing starts, nothing is saved and nothing is asked over the network.
 */
final class SigningGuide
{
    private const PAGE = '/node/signing';

    private const CONNECT = '/connections/services/docuseal/setup';

    private const SAMPLE = 'docuseal.sample-domain.example';

    private const READS = ['signing.state', 'signing.records', 'signing.door', 'signing.paper', 'signing.connect'];

    public function __construct(private readonly SigningProgram $signing) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        if (! BoxOwner::is($holder)) {
            return in_array($id, self::READS, true)
                ? ['status' => 'read', 'may_act' => false, 'offer_practice' => true, 'records' => [], 'lines' => [['key' => 'sg_owner_only']]]
                : ['status' => 'refused', 'reason' => __('Only the owner of this box changes the signing program.')];
        }
        $practice = Rehearsal::open();
        $by = (string) $holder->userId();
        $name = $practice ? self::SAMPLE : $this->signing->address();

        return match ($id) {
            'signing.state' => ['status' => 'read', 'may_act' => true, 'offer_practice' => false, 'lines' => $this->lines($practice, $by)],
            'signing.on' => $this->told($practice ? null : $this->signing->ask('start', $by),
                $practice ? __('Practice: the sample signing program is on. Nothing was started.') : __('The box starts the signing program now. The first start can take some minutes.')),
            'signing.name' => $this->told($practice ? null : $this->signing->saveAddress((string) ($p['address'] ?? '')), __('The name is saved.')),
            'signing.tunnel' => $this->answered($practice ? ['ok' => true, 'words' => __('Practice: the sample tunnel carries the name. Nothing was asked.')] : app(TunnelMaker::class)->addName((string) $name)),
            'signing.records' => ['status' => 'read', 'lines' => $name === null ? [['key' => 'sg_no_name']] : [], 'records' => $name === null ? [] : [
                ['about' => 'signing_name', 'value' => $name], ['about' => 'service', 'value' => PublicAccess::SERVICE_URL]]],
            'signing.reach' => $this->answered($practice ? ['ok' => true, 'words' => SigningProgram::checkWords('reachable')] : $this->signing->checkAddress()),
            'signing.door' => ['status' => 'read', 'lines' => $name === null ? [['key' => 'sg_no_name']] : [], 'records' => $name === null ? [] : [['about' => 'signing_app', 'value' => 'https://'.$name]],
                'links' => [['key' => 'sg_open_page', 'href' => self::PAGE]]],
            'signing.paper' => ['status' => 'read', 'lines' => [], 'records' => [], 'links' => [['key' => 'sg_open_sheet', 'href' => '/signatures/sheet.pdf'], ['key' => 'sg_open_page', 'href' => self::PAGE]]],
            'signing.connect' => ['status' => 'read', 'lines' => [], 'records' => [['about' => 'signing_api', 'value' => SigningProgram::LOCAL_API]],
                'links' => [['key' => 'sg_open_connect', 'href' => self::CONNECT.'?back='.rawurlencode('/flows/signing-program')]]],
            'signing.test' => $this->answered($practice ? ['ok' => true, 'words' => __('Practice: the sample DocuSeal answers. Nothing was asked.')] : $this->signing->test($by)),
            'signing.sheet' => $this->answered($practice ? ['ok' => true, 'words' => __('Practice: the sample sheet is ready. Nothing was asked.')] : $this->signing->arrangeSheet($by)),
        };
    }

    /** @return list<array{key: string, args?: array<string, string>}> */
    private function lines(bool $practice, string $by): array
    {
        if ($practice) {
            return [['key' => 'sg_off'], ['key' => 'sg_no_name'], ['key' => 'sg_not_connected']];
        }
        $s = $this->signing->state($by);

        return [
            ['key' => $s['running'] ? 'sg_runs' : 'sg_off'],
            $s['address'] === null ? ['key' => 'sg_no_name'] : ['key' => 'sg_name_is', 'args' => ['name' => $s['address']]],
            ['key' => $s['connection'] === null ? 'sg_not_connected' : ($s['connection']['serves'] ? 'sg_serves' : 'sg_press_test')],
        ];
    }

    private function told(?string $problem, string $words): array
    {
        return $this->answered(['ok' => $problem === null, 'words' => $problem ?? $words]);
    }

    /** @param  array{ok: bool, words: string}  $r */
    private function answered(array $r): array
    {
        return $r['ok'] ? ['status' => 'accepted', 'words' => $r['words']] : ['status' => 'refused', 'reason' => $r['words']];
    }
}
