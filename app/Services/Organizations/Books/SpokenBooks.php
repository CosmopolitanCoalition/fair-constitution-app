<?php

namespace App\Services\Organizations\Books;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Credentials\AssetOwners;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Organizations\OrgAssets;
use App\Services\Payments\Money;
use Illuminate\Support\Facades\DB;

/**
 * W-1120: "What did our organization pay this year?" The assistant says what each organization of the
 * person received and paid this year, from the open accounts. It reads what that person may read on the
 * page and nothing else, and it names no payer.
 *
 * "Write down a cost of 12.50 dollars for Google Cloud", "Read our running costs": the acts of the page
 * for a person who manages the organization. The words become plain values first (prepared), so the
 * approval card shows every value, and nothing is written before the person approves it.
 */
class SpokenBooks
{
    public const TOOL = 'obk_accounts';

    public const WRITE = 'obk_write';

    /** The acts of the second tool. */
    public const ACTS = ['cost', 'receipt', 'read'];

    private const MOST = 10;

    public function __construct(private readonly OpenBooks $books, private readonly OrgAssets $orgs, private readonly AssetOwners $owners) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function tool(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $ids = $this->orgs->orgsOf($userId);
        $all = $ids === [] ? [] : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->all();
        $plain = fn (string $s) => ' '.mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $s))).' ';
        $words = $plain((string) ($args['text'] ?? ''));
        $named = array_filter($all, fn ($o) => SpokenScript::holds($words, $plain((string) $o->name)));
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

    /**
     * The values of the card. The words of a person are read in their language (c_spoken); a model gives the values itself.
     *
     * @return array<string, string>
     */
    public function prepared(string $userId, array $args): array
    {
        if (is_string($args['organization_id'] ?? null)) {
            // From the card. The name is always the name of that id, so a card never shows one organization and writes to another.
            $org = $this->books->organization($args['organization_id']);
            $text = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', array_intersect_key($args, array_flip(['action', 'title', 'amount', 'currency', 'day'])));

            return ($org === null ? [] : ['organization' => (string) $org->name, 'organization_id' => (string) $org->id]) + $text + ['action' => '', 'title' => '', 'amount' => '', 'currency' => '', 'day' => now('UTC')->toDateString()];
        }
        $said = trim((string) ($args['text'] ?? ''));
        $v = fn (string $k) => trim(is_scalar($args[$k] ?? null) ? (string) $args[$k] : '');
        $act = $v('action');
        [$title, $amount, $currency, $place] = [$v('title'), $v('amount'), strtoupper($v('currency')), $v('organization')];
        if ($said !== '') {
            $lex = CommandWords::current();
            $act = $lex->holds('book_read', CommandWords::norm($said)) ? 'read' : '';
            foreach ($act === '' ? ['cost' => 'book_cost', 'receipt' => 'book_receipt'] : [] as $kind => $list) {
                if (($m = $lex->match($list, rtrim($said, " .!\t\n"), [], true)) !== null) {
                    [$act, $title, $amount, $place] = [$kind, trim($m['name'] ?? ''), trim($m['value'] ?? ''), trim($m['place'] ?? '')];
                    $currency = self::currencyIn($lex, $amount);
                    $amount = preg_match('/\d+(?:[.,]\d+)?/', $amount, $n) === 1 ? str_replace(',', '.', $n[0]) : '';
                    break;
                }
            }
            $place = $place === '' ? $said : $place;
        }
        $org = $this->organizationIn($userId, $place);
        $out = ['action' => $act] + ($org === null ? [] : ['organization' => $org['label']]);
        if (in_array($act, OpenBooks::KINDS, true)) {
            $currency = $currency === '' && $org !== null ? (string) DB::table('org_book_entries')->where('organization_id', $org['id'])->orderByDesc('created_at')->value('currency') : $currency;
            $out += ['title' => $title, 'amount' => $amount, 'currency' => $currency, 'day' => $v('day') === '' ? now('UTC')->toDateString() : $v('day')];
        }

        return $out + ($org === null ? [] : ['organization_id' => $org['id']]);
    }

    /** The currency in the words of an amount: its three letters, its sign or its name. */
    private static function currencyIn(CommandWords $lex, string $words): string
    {
        foreach (preg_split('/[^A-Za-z]+/', $words) ?: [] as $w) {
            if (strlen($w) === 3 && Money::known(strtoupper($w))) {
                return strtoupper($w);
            }
        }
        foreach (['$' => 'USD', "\u{20AC}" => 'EUR', "\u{00A3}" => 'GBP'] as $sign => $code) {
            if (str_contains($words, $sign)) {
                return $code;
            }
        }

        return (string) $lex->heldValue('book_money', CommandWords::norm($words));
    }

    /** The organization the words name among those the person manages, or the only one. @return array{id: string, label: string}|null */
    private function organizationIn(string $userId, string $words): ?array
    {
        $by = User::query()->find($userId);
        $mine = $by === null || ! OpenBooks::ready() ? [] : array_values(array_filter($this->owners->managed($by, ['organization'], 'spending'), fn ($o) => $this->books->mayManage($by, $o['id'])));
        $words = ' '.CommandWords::norm($words).' ';
        $named = array_values(array_filter($mine, fn ($o) => SpokenScript::holds($words, CommandWords::norm($o['label']))));
        $hit = count($named) === 1 ? $named[0] : (count($mine) === 1 ? $mine[0] : null);

        return $hit === null ? null : ['id' => (string) $hit['id'], 'label' => (string) $hit['label']];
    }

    /** What is missing before the card, in words, or null. */
    public function missing(string $userId, array $args): ?string
    {
        $a = $this->prepared($userId, $args);

        return match (true) {
            ! in_array($a['action'], self::ACTS, true) => __('Say it in one sentence. For example: write down a cost of 12.50 dollars for Google Cloud.'),
            ! isset($a['organization_id']) => __('Say the name of an organization whose money you manage.'),
            $a['action'] === 'read' => null,
            default => $this->books->wrong($a['action'], $a['title'], $a['amount'], $a['currency'], $a['day']),
        };
    }

    /** One approved act. @return array{text: string, data: array<string, mixed>} */
    public function write(string $userId, array $args): array
    {
        $by = User::query()->find($userId);
        $a = $this->prepared($userId, $args);
        if ($by === null || ($no = $this->missing($userId, $a) ?? $this->books->refused($by, $a['organization_id'])) !== null) {
            return ['text' => $no ?? '', 'data' => []];
        }
        if ($a['action'] === 'read') {
            $said = array_column(app(CostReader::class)->read($a['organization_id'], $by), 'message');
            $text = $said === [] ? __('No paid service is connected yet.') : implode(' ', $said);
        } else {
            $made = $this->books->add($by, $a['organization_id'], $a['action'], $a['title'], $a['amount'], $a['currency'], $a['day']);
            $text = is_string($made) ? $made : __('The line is written in the accounts of :organization.', ['organization' => $a['organization']]);
        }
        $href = OpenBooks::href($a['organization_id']);

        return ['text' => $text."\n".__('Page: :page', ['page' => $href]), 'data' => ['href' => $href]];
    }
}
