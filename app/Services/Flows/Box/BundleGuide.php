<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Integrations\SetupRecipes;
use App\Services\Node\Bundles;

/**
 * W-0527, operator order 2026-12-23: the services of the set-up-bundle guide (resources/flows/set-up-bundle.json).
 * One guide sets up any set of tools of the page Tools to add. The run is about one set when its subject is
 * "bundle:<id>" (FlowActs::NAMED); without a subject the person picks one.
 *
 *   bundle.list    (read) the set the run is about, or every set this box allows, with what it needs
 *   bundle.add     adds the set for the person: the act of the page (Bundles::install)
 *   bundle.first   (read) the first outside connection of the set: each service with its sign-in page, its
 *   bundle.second  (read) and the second: help document, its video, its step-by-step page and whether it is made
 *   bundle.check   asks the set what works and what is missing
 *
 * No key passes through this guide. The step-by-step page of a service takes it into the vault.
 */
final class BundleGuide
{
    public const PAGE = '/node/bundles';

    public function __construct(private readonly Bundles $bundles) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'bundle.list' => $this->list($holder, (array) ($payload['subject'] ?? [])),
            'bundle.add' => $this->add($holder, (string) ($payload['bundle'] ?? '')),
            'bundle.first' => $this->connection($holder, $payload, 0),
            'bundle.second' => $this->connection($holder, $payload, 1),
            'bundle.check' => $this->check($holder, (string) ($payload['bundle'] ?? '')),
        };
    }

    private function list(FlowHolder $holder, array $subject): array
    {
        $all = $this->bundles->listing((string) $holder->userId());
        $named = ($subject['kind'] ?? null) === 'bundle' ? array_values(array_filter($all, fn ($b) => $b['id'] === $subject['id'])) : [];
        $items = [];
        foreach ($named !== [] ? $named : $all as $b) {
            if (in_array($b['by'], ['kit', 'node'], true)) {
                continue;
            }
            $lines = [['key' => 'sb_does', 'args' => ['note' => $b['note']]]];
            foreach ($b['connections'] as $c) {
                $lines[] = ['key' => $c['made'] ? 'sb_needs_made' : ($c['required'] ? 'sb_needs' : 'sb_needs_optional'), 'args' => ['name' => $c['name']]];
            }
            if ($b['connections'] === []) {
                $lines[] = ['key' => 'sb_needs_nothing'];
            }
            $items[] = ['id' => $b['id'], 'name' => $b['name'], 'line' => ['key' => 'sb_item', 'args' => ['name' => $b['name']]], 'lines' => $lines,
                'keep' => array_filter(['first' => $b['connections'][0]['id'] ?? null, 'second' => $b['connections'][1]['id'] ?? null])];
        }

        return ['status' => 'read', 'items' => $items, 'lines' => $items === [] ? [['key' => 'sb_not_allowed']] : []];
    }

    private function add(FlowHolder $holder, string $id): array
    {
        $error = $this->bundles->install((string) $holder->userId(), $id);

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => __(':name is added for you.', ['name' => Bundles::find($id)['name']])];
    }

    private function connection(FlowHolder $holder, array $p, int $n): array
    {
        $id = (string) ($p['answers']['pick']['id'] ?? '');
        $bundle = collect($this->bundles->listing((string) $holder->userId()))->firstWhere('id', $id);
        $group = $bundle['connections'][$n] ?? null;
        if ($group === null) {
            return ['status' => 'read', 'services' => [], 'lines' => [['key' => 'sb_needs_nothing']]];
        }
        $back = '/flows/set-up-bundle'.(($p['subject']['kind'] ?? null) === 'bundle' ? '?subject=bundle:'.$id : '');
        $services = array_map(fn ($s) => [
            'id' => $s['id'], 'name' => $s['name'], 'made' => $s['made'], 'page' => $s['href'].'?back='.rawurlencode($back),
            'console' => SetupRecipes::service($s['id'])['console'] ?? null, 'help' => SetupHelp::href($s['id']), 'video' => SetupHelp::video($s['id']),
        ], $group['providers']);

        return ['status' => 'read', 'name' => $group['name'], 'made' => $group['made'], 'required' => $group['required'], 'services' => $services,
            'lines' => [['key' => $group['made'] ? 'sb_conn_made' : ($group['required'] ? 'sb_conn_need' : 'sb_conn_optional'), 'args' => ['name' => $group['name'], 'why' => $group['why']]]]];
    }

    private function check(FlowHolder $holder, string $id): array
    {
        if (Bundles::find($id) === null) {
            return ['status' => 'refused', 'reason' => __('That bundle does not exist.')];
        }
        $c = $this->bundles->check((string) $holder->userId(), $id)[0];

        return $c['ok'] ? ['status' => 'accepted', 'words' => implode(' ', $c['works'])] : ['status' => 'refused', 'reason' => implode(' ', array_column($c['missing'], 'text'))];
    }
}
