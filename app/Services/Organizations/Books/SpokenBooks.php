<?php

namespace App\Services\Organizations\Books;

use App\Models\User;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;

/**
 * W-1120: "What did our organization pay this year?" The assistant says what each organization of the
 * person received and paid this year, from the open accounts. It reads what that person may read on the
 * page and nothing else, and it names no payer.
 */
class SpokenBooks
{
    public const TOOL = 'obk_accounts';

    private const MOST = 10;

    public function __construct(private readonly OpenBooks $books, private readonly OrgAssets $orgs) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function tool(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $ids = $this->orgs->orgsOf($userId);
        $all = $ids === [] ? [] : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->all();
        $plain = fn (string $s) => ' '.mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s))).' ';
        $words = $plain((string) ($args['text'] ?? ''));
        $named = array_filter($all, fn ($o) => str_contains($words, $plain((string) $o->name)));
        $lines = [];
        $found = [];
        foreach (array_slice($named === [] ? $all : $named, 0, self::MOST) as $o) {
            $view = $this->books->view($by, (string) $o->id);
            if ($view === null || $view['costs'] === null) {
                continue;
            }
            $found[] = ['organization_id' => (string) $o->id, 'name' => (string) $o->name, 'sums' => $view['sums'], 'href' => OpenBooks::href((string) $o->id)];
            if ($view['sums'] === []) {
                $lines[] = __(':organization: nothing is written down for this year yet.', ['organization' => $o->name]);
            }
            foreach ($view['sums'] as $s) {
                $lines[] = __(':organization, this year: received :received, paid :paid.', ['organization' => $o->name, 'received' => $s['received'], 'paid' => $s['paid']]);
            }
        }
        if ($found === []) {
            return ['text' => __('None of your organizations shows its accounts yet.'), 'data' => ['organizations' => []]];
        }

        return ['text' => implode("\n", $lines)."\n".__('Page: :page', ['page' => $found[0]['href']]), 'data' => ['organizations' => $found, 'href' => $found[0]['href']]];
    }
}
