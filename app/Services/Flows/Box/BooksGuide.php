<?php

namespace App\Services\Flows\Box;

use App\Services\Credentials\AssetOwners;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\Books\OpenBooks;

/**
 * W-1120: the services of the guide open-accounts: the organization, its costs, its donation button and
 * the switch that shows the accounts to everybody. Each read says where the job is and whether it is
 * done. The last act reads the accounts like a visitor who is not signed in.
 *
 * Practice: the reads answer with a made-up sample and the last act reads no table.
 */
final class BooksGuide
{
    public function __construct(private readonly OpenBooks $books, private readonly AssetOwners $owners) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $org = (string) (((array) ($p['answers'] ?? []))['org']['id'] ?? '');

        return match ($id) {
            'books.orgs' => $this->orgs($holder),
            'books.costs' => $this->read($holder, $org, __('Practice: the sample club has two costs this year.'), fn (array $v) => $v['costs']['lines'] !== [] || $v['settings']['accounts'] !== []
                ? [true, __('The accounts have costs.')] : [false, __('No cost is there yet. Connect a paid service, or write a cost by hand.')]),
            'books.button' => $this->read($holder, $org, __('Practice: the sample club has a donation button beside its accounts.'), fn (array $v) => $v['donate'] !== null
                ? [true, __('The donation button stands beside the accounts.')] : [false, __('No donation button is chosen. Choose one under "Who sees the accounts".')]),
            'books.open' => $this->read($holder, $org, __('Practice: the accounts of the sample club are open.'), fn (array $v) => $v['open']
                ? [true, __('The accounts are open.')] : [false, __('The accounts are closed. Select "Show the accounts to everybody" and save.')]),
            'books.test' => $this->test($holder, (string) ($p['organization_id'] ?? '')),
        };
    }

    private function orgs(FlowHolder $holder): array
    {
        $all = Rehearsal::open() ? [['id' => 'sample', 'label' => __('Sample garden club')]]
            : array_filter(OpenBooks::ready() ? $this->owners->managed($holder->user, ['organization'], 'spending') : [], fn ($o) => $this->books->mayManage($holder->user, (string) $o['id']));
        $items = array_map(fn ($o) => ['id' => (string) $o['id'], 'name' => (string) $o['label'], 'line' => ['key' => 'ke_item', 'args' => ['name' => (string) $o['label']]]], array_slice(array_values($all), 0, 50));

        return ['status' => 'read', 'lines' => $items === [] ? [['key' => 'ke_no_org']] : [], 'items' => $items];
    }

    /** @param  callable(array<string, mixed>): array{0: bool, 1: string}  $say */
    private function read(FlowHolder $holder, string $org, string $practice, callable $say): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'read', 'done' => true, 'words' => $practice, 'page' => null];
        }
        $v = $this->books->view($holder->user, $org);
        if ($v === null || ! $v['can_manage']) {
            return ['status' => 'read', 'done' => false, 'words' => __('Only a person who manages the organization does this.'), 'page' => null];
        }
        [$done, $words] = $say($v);

        return ['status' => 'read', 'done' => $done, 'words' => $words, 'page' => OpenBooks::href($org)];
    }

    /** What a person who is not signed in reads. */
    private function test(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: a visitor reads that the sample club received 120.00 USD and paid 45.00 USD. The numbers are made up.')];
        }
        if (! $this->books->mayManage($holder->user, $org)) {
            return ['status' => 'refused', 'reason' => __('Only a person who manages the organization does this.')];
        }
        $v = $this->books->view(null, $org);
        if ($v === null || ! $v['open']) {
            return ['status' => 'refused', 'reason' => __('The accounts are closed. Select "Show the accounts to everybody" and save.')];
        }

        return ['status' => 'accepted', 'words' => $v['sums'] === [] ? __('A visitor sees the page. Nothing is written down for this year yet.')
            : implode(' ', array_map(fn ($s) => __('A visitor reads: received :received, paid :paid this year.', ['received' => $s['received'], 'paid' => $s['paid']]), $v['sums']))];
    }
}
