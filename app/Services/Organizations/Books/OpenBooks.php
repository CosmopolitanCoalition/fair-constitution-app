<?php

namespace App\Services\Organizations\Books;

use App\Models\User;
use App\Services\Articles\Articles;
use App\Services\Credentials\AssetOwners;
use App\Services\Node\TemplateOrganizations;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentReports;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1120: the open accounts of an organization: every receipt and every cost, for everybody to read,
 * beside the donation button of the organization.
 *
 * A payment that came through this box is read from payment_reports, the one record of a payment.
 * What came or went elsewhere is a line of org_book_entries: written by an officer, or read each day
 * from a connected account of a paid service (CostReader). No payer is ever named here.
 *
 * An officer opens and closes the accounts. The two community organizations every box carries
 * (TemplateOrganizations) have open accounts from the start, by the ruling of 2026-12-24.
 * A line taken back stays on the page with its mark, and counts in no sum.
 */
class OpenBooks
{
    public const KINDS = ['receipt', 'cost'];

    /** The lines of one page of one list. */
    public const PER_PAGE = 50;

    /** The newest articles beside the accounts. */
    private const LOG = 5;

    private const NOT_YET = 'This box needs an update first.';

    private const NOT_YOURS = 'Only a person who manages the organization does this.';

    public function __construct(private readonly AssetOwners $owners, private readonly PaymentButtons $buttons) {}

    public static function ready(): bool
    {
        return Schema::hasTable('org_open_books') && Schema::hasTable('org_book_entries') && Schema::hasTable('organizations');
    }

    public static function href(string $organizationId): string
    {
        return '/organizations/'.$organizationId.'/open-accounts';
    }

    public function mayManage(?User $by, string $organizationId): bool
    {
        return $by !== null && $this->owners->manages($by, 'organization', $organizationId, 'spending');
    }

    /** The organization, or null when it is not here. */
    public function organization(string $organizationId): ?object
    {
        if (! self::ready() || ! Str::isUuid($organizationId)) {
            return null;
        }

        return DB::table('organizations')->where('id', $organizationId)
            ->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->first();
    }

    public function isOpen(object $organization): bool
    {
        $open = DB::table('org_open_books')->where('organization_id', $organization->id)->value('is_open');

        return $open === null ? ($organization->carried_by ?? null) === TemplateOrganizations::MARK : (bool) $open;
    }

    /**
     * What the page draws. The lists and the sums are there when the accounts are open, or for a person
     * who manages them. $pages names the page of each list.
     *
     * @param  array{receipts?: int, costs?: int}  $pages
     * @return array<string, mixed>|null null when the organization is not here
     */
    public function view(?User $by, string $organizationId, ?int $year = null, array $pages = []): ?array
    {
        $org = $this->organization($organizationId);
        if ($org === null) {
            return null;
        }
        $id = (string) $org->id;
        $may = $this->mayManage($by, $id);
        $open = $this->isOpen($org);
        $row = DB::table('org_open_books')->where('organization_id', $id)->first();
        $now = (int) now('UTC')->format('Y');
        $year = $year === null ? $now : max(2000, min($now, $year));
        $out = ['organization' => ['id' => $id, 'name' => (string) $org->name, 'purpose' => $org->purpose ?? null],
            'open' => $open, 'can_manage' => $may, 'year' => $year, 'years' => [], 'intro' => (string) ($row->intro ?? ''), 'sums' => [], 'by_service' => [],
            'receipts' => null, 'costs' => null, 'log' => [], 'donate' => null, 'settings' => null, 'today' => now('UTC')->toDateString()];
        if (! $open && ! $may) {
            return ['intro' => ''] + $out; // the words are not public before the accounts are
        }
        $out['years'] = $this->years($id, $now);
        $out['sums'] = $this->sums($id, $year);
        $out['by_service'] = $this->byTitle($id, $year);
        $out['receipts'] = $this->lines($id, 'receipt', $year, (int) ($pages['receipts'] ?? 1));
        $out['costs'] = $this->lines($id, 'cost', $year, (int) ($pages['costs'] ?? 1));
        // The development log: the newest public articles of the organization, the same as on the blog of its site.
        $out['log'] = array_map(fn (array $a) => ['title' => $a['title'], 'summary' => $a['summary'], 'day' => $a['date'], 'href' => '/articles/'.$a['slug']], app(Articles::class)->blog('organization', $id, 1, self::LOG)['articles']);
        $out['donate'] = $this->donate($id, $row->button_id ?? null);
        if ($may) {
            $out['settings'] = [
                'button_id' => $row->button_id ?? null,
                'buttons' => $this->giftButtons($id)->map(fn ($b) => ['id' => (string) $b->id, 'name' => (string) $b->name])->all(),
                'currencies' => Money::CURRENCIES,
                'accounts' => app(CostReader::class)->accounts($id, json_decode((string) ($row->reads ?? ''), true) ?: []),
                'connect' => array_map(fn (string $s) => ['name' => app(CostReader::class)->nameOf($s), 'href' => \App\Services\Organizations\OrgAccounts::guideHref($s, $id)], CostReader::SERVICES),
            ];
        }

        return $out;
    }

    /** Received and paid of one year, for each currency. A line taken back and a refund do not count. @return list<array<string, string>> */
    public function sums(string $organizationId, int $year): array
    {
        $sum = [];
        foreach ($this->rows($organizationId, 'receipt', $year, true)->groupBy('currency')->orderBy('currency')->selectRaw('currency, SUM(amount_minor) AS minor')->get() as $r) {
            $sum[$r->currency]['in'] = (int) $r->minor;
        }
        foreach ($this->rows($organizationId, 'cost', $year, true)->groupBy('currency')->orderBy('currency')->selectRaw('currency, SUM(amount_minor) AS minor')->get() as $r) {
            $sum[$r->currency]['out'] = (int) $r->minor;
        }
        ksort($sum);
        $out = [];
        foreach ($sum as $currency => $s) {
            $left = ($s['in'] ?? 0) - ($s['out'] ?? 0);
            $out[] = ['currency' => (string) $currency, 'received' => Money::show($s['in'] ?? 0, $currency), 'paid' => Money::show($s['out'] ?? 0, $currency),
                'left' => ($left < 0 ? '-' : '').Money::show(abs($left), $currency), 'short' => $left < 0];
        }

        return $out;
    }

    /** What each cost was for, the largest first. @return list<array{title: string, amount: string}> */
    private function byTitle(string $organizationId, int $year): array
    {
        return $this->rows($organizationId, 'cost', $year, true)->groupBy('title', 'source', 'currency')->selectRaw('title, source, currency, SUM(amount_minor) AS minor')
            ->orderByRaw('SUM(amount_minor) DESC')->orderBy('title')->limit(20)->get()
            ->map(fn ($r) => ['title' => self::titleOf($r), 'amount' => Money::show((int) $r->minor, (string) $r->currency)])->all();
    }

    /** @return list<int> the years with a line, and this year, the newest first */
    private function years(string $organizationId, int $now): array
    {
        $first = [DB::table('org_book_entries')->where('organization_id', $organizationId)->min('day'),
            Schema::hasTable('payment_reports') ? DB::table('payment_reports')->where('owner_type', 'organization')->where('owner_id', $organizationId)->min('paid_at') : null];
        $first = array_map(fn ($d) => (int) substr((string) $d, 0, 4), array_filter($first));

        return range($now, max(2000, min([$now, ...$first])));
    }

    /** One page of a list, the newest first. @return array{lines: list<array<string, mixed>>, page: int, more: bool} */
    private function lines(string $organizationId, string $kind, int $year, int $page): array
    {
        $page = max(1, min(10000, $page));
        $rows = $this->rows($organizationId, $kind, $year)->orderByDesc('day')->orderByDesc('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return ['page' => $page, 'more' => $rows->count() > self::PER_PAGE, 'lines' => $rows->take(self::PER_PAGE)->map(fn ($r) => [
            'id' => (string) $r->id, 'day' => substr((string) $r->day, 0, 10), 'title' => self::titleOf($r),
            'note' => $r->note, 'amount' => Money::show((int) $r->amount_minor, (string) $r->currency), 'source' => (string) $r->source, 'taken_back' => $r->taken_back_at !== null,
        ])->all()];
    }

    /** What a line was for: a payment of this box by its kind (the payer is never named), a line read from a service by its name, else the words of the officer. */
    private static function titleOf(object $r): string
    {
        if ($r->source !== 'box') {
            return $r->source === 'read' ? app(CostReader::class)->nameOf((string) $r->title) : (string) $r->title;
        }

        return match ($r->title) {
            PaymentButtons::GIFT => __('A donation'),
            PaymentButtons::DUES => __('Membership dues'),
            default => __('A payment'),
        };
    }

    /**
     * The lines of one kind and one year as one query: the entries, and for the receipts also the
     * payments of this box, less what was given back. Both are read by the index of the owner and the day.
     */
    private function rows(string $organizationId, string $kind, int $year, bool $counted = false): \Illuminate\Database\Query\Builder
    {
        $from = Carbon::create($year, 1, 1, 0, 0, 0, 'UTC');
        $until = $from->copy()->addYear();
        $own = DB::table('org_book_entries')->where('organization_id', $organizationId)->where('kind', $kind)
            ->where('day', '>=', $from->toDateString())->where('day', '<', $until->toDateString())
            ->when($counted, fn ($q) => $q->whereNull('taken_back_at'))
            ->selectRaw('id, CAST(day AS VARCHAR(10)) AS day, title, note, amount_minor, currency, source, taken_back_at');
        if ($kind === 'receipt' && Schema::hasTable('payment_reports')) {
            $net = PaymentReports::refundsReady() ? '(amount_minor - COALESCE(refunded_minor, 0))' : 'amount_minor';
            $what = PaymentReports::kindsReady() ? 'kind' : 'NULL';
            // A payment in the test mode of the provider moved no money, so it is no receipt. A row kept before
            // is_test was there has the mode of its account now.
            $noTest = Schema::hasTable('payment_accounts') ? fn ($q) => $q->whereNotIn('account_id', DB::table('payment_accounts')->where('owner_type', 'organization')->where('owner_id', $organizationId)->where('mode', '!=', 'live')->select('id')) : fn ($q) => $q;
            $real = PaymentReports::testsReady() ? fn ($q) => $q->where('is_test', false)->orWhere(fn ($q) => $noTest($q->whereNull('is_test'))) : $noTest;
            // The day of a payment in UTC, the same day the year is counted in.
            $day = DB::connection()->getDriverName() === 'pgsql' ? "to_char(paid_at AT TIME ZONE 'UTC', 'YYYY-MM-DD')" : 'substr(paid_at, 1, 10)';
            $own->unionAll(DB::table('payment_reports')->where('owner_type', 'organization')->where('owner_id', $organizationId)
                ->where('paid_at', '>=', $from)->where('paid_at', '<', $until)->whereRaw("$net > 0")->where($real)
                ->selectRaw("id, $day AS day, $what AS title, NULL AS note, $net AS amount_minor, currency, 'box' AS source, NULL AS taken_back_at"));
        }

        return DB::query()->fromSub($own, 'lines');
    }

    // ── The donation button ──────────────────────────────────────────────────────────────────

    private function giftButtons(string $organizationId): \Illuminate\Support\Collection
    {
        return Schema::hasTable('payment_buttons') && PaymentReports::kindsReady()
            ? DB::table('payment_buttons')->where('owner_type', 'organization')->where('owner_id', $organizationId)->where('kind', PaymentButtons::GIFT)->where('active', true)
                ->orderBy('name')->limit(PaymentButtons::PER_HOLDER)->get(['id', 'name'])
            : collect();
    }

    /** The chosen donation button, while it still takes gifts. @return array{name: string, href: string}|null */
    private function donate(string $organizationId, ?string $buttonId): ?array
    {
        $card = $buttonId === null || ! PaymentReports::kindsReady() ? null : $this->buttons->giftOf('organization', $organizationId, $buttonId);

        return $card === null ? null : ['name' => (string) ($card['name'] ?? ''), 'href' => (string) $card['pay_url']];
    }

    /**
     * W-1046 and W-1120: what a donation request of this organization says about its costs: what the
     * organization paid this year, and the address of the open accounts. Null when they are not open.
     *
     * @return array{href: string, paid: list<string>}|null
     */
    public function beside(string $ownerType, string $ownerId): ?array
    {
        $org = $ownerType === 'organization' ? $this->organization($ownerId) : null;
        if ($org === null || ! $this->isOpen($org)) {
            return null;
        }
        $paid = $this->rows((string) $org->id, 'cost', (int) now('UTC')->format('Y'), true)->groupBy('currency')->orderBy('currency')->selectRaw('currency, SUM(amount_minor) AS minor')->get();

        return ['href' => self::href((string) $org->id), 'paid' => $paid->map(fn ($r) => Money::show((int) $r->minor, (string) $r->currency))->all()];
    }

    /**
     * The same beside the public page of one donation button, in the words of the reader. Null for every other button.
     *
     * @param  array<string, mixed>  $card  PaymentButtons::publicButton
     * @return array{href: string, says: string, open: string}|null
     */
    public function besideButton(array $card): ?array
    {
        $b = ($card['kind'] ?? null) === PaymentButtons::GIFT ? DB::table('payment_buttons')->where('id', $card['id'])->first(['owner_type', 'owner_id']) : null;
        $books = $b === null ? null : $this->beside((string) $b->owner_type, (string) $b->owner_id);

        return $books === null ? null : ['href' => $books['href'], 'open' => __('See every receipt and every cost'),
            'says' => $books['paid'] === [] ? __('No cost is written down for this year yet.') : __('Paid out this year: :amounts.', ['amounts' => ReaderLanguage::list($books['paid'])])];
    }

    // ── What an officer does ─────────────────────────────────────────────────────────────────

    /** Open or close the accounts, and write the words and the donation button beside them. A sentence when it is refused, else null. */
    public function save(User $by, string $organizationId, bool $open, string $intro, ?string $buttonId): ?string
    {
        if (($no = $this->refused($by, $organizationId)) !== null) {
            return $no;
        }
        if ($buttonId !== null && ! $this->giftButtons($organizationId)->contains('id', $buttonId)) {
            return __('Choose a donation button of this organization. Make one on the Payments page.');
        }
        $intro = trim($intro);
        DB::table('org_open_books')->upsert([['organization_id' => strtolower($organizationId), 'is_open' => $open, 'intro' => $intro === '' ? null : mb_substr($intro, 0, 500),
            'button_id' => $buttonId, 'changed_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]],
            ['organization_id'], ['is_open', 'intro', 'button_id', 'changed_by', 'updated_at']);

        return null;
    }

    /**
     * Write one receipt or one cost by hand.
     *
     * @return string|array{id: string} a sentence when it was not written
     */
    public function add(User $by, string $organizationId, string $kind, string $title, string $amount, string $currency, string $day, string $note = ''): string|array
    {
        if (($no = $this->refused($by, $organizationId)) !== null) {
            return $no;
        }
        $title = trim($title);
        $currency = strtoupper(trim($currency));
        if (($why = $this->wrong($kind, $title, $amount, $currency, $day)) !== null) {
            return $why;
        }
        DB::table('org_book_entries')->insert(['id' => $id = (string) Str::uuid(), 'organization_id' => strtolower($organizationId), 'kind' => $kind, 'title' => $title,
            'note' => trim($note) === '' ? null : mb_substr(trim($note), 0, 300), 'amount_minor' => Money::parse($amount, $currency), 'currency' => $currency, 'day' => $day,
            'source' => 'hand', 'added_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id];
    }

    /** What is wrong with the values of a line, in words, or null. */
    public function wrong(string $kind, string $title, string $amount, string $currency, string $day): ?string
    {
        return match (true) {
            ! in_array($kind, self::KINDS, true) => __('Say if the organization received or paid the money.'),
            $title === '' || mb_strlen($title) > 120 => __('Write what the money was for, in 120 characters or fewer.'),
            ! Money::known($currency) => __('Choose a currency from the list.'),
            (int) Money::parse($amount, $currency) <= 0 => __('Write the amount as a number, for example 12.50.'),
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $m[1] < '2000' => __('Write a day as year, month and day.'),
            $day > now('UTC')->addDay()->toDateString() => __('The day is not in the future.'),
            default => null,
        };
    }

    /** Take back a line written by hand. It stays on the page with its mark and counts in no sum. */
    public function takeBack(User $by, string $organizationId, string $entryId): ?string
    {
        if (($no = $this->refused($by, $organizationId)) !== null) {
            return $no;
        }
        $n = Str::isUuid($entryId) ? DB::table('org_book_entries')->where('id', $entryId)->where('organization_id', strtolower($organizationId))->where('source', 'hand')
            ->whereNull('taken_back_at')->update(['taken_back_at' => now(), 'updated_at' => now()]) : 0;

        return $n === 1 ? null : __('This line cannot be taken back.');
    }

    /** Why this person may not change the accounts, or null. */
    public function refused(User $by, string $organizationId): ?string
    {
        if (! self::ready()) {
            return __(self::NOT_YET);
        }

        return $this->organization($organizationId) !== null && $this->mayManage($by, $organizationId) ? null : __(self::NOT_YOURS);
    }
}
