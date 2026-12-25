<?php

namespace App\Services\Sites\Toolkit;

use App\Mail\ToolkitOrderList;
use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\SiteToolkits;
use App\Support\ReaderLanguage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1050: the way a node site has its toolkits made and sent, and the orders.
 *
 * Three ways: the print service TrepStar through a connection an editor of the site made with their
 * own key, a list as a file, and the same list by email to a print shop the owner names.
 *
 * Money rules:
 *   - A new setting is in test mode. A test order is never made and never billed.
 *   - A real order needs the word "prod" from the settings AND from the call of the officer.
 *   - The order row with its order number and its live key is written before the call. The live key is
 *     unique, so a second press, a second officer or the assistant cannot order the same toolkit twice.
 *   - An answer that is not clear keeps the live key. Only the state call of the service settles it.
 */
class ToolkitPrint
{
    public const WAYS = ['none', 'trepstar', 'file', 'email'];

    public const MODES = ['test', 'prod'];

    /** The states of an order that is still open. */
    public const OPEN = ['placing', 'placed', 'unsure', 'hold', 'making', 'error', 'handed'];

    public const MAX_PRODUCTS = 10;

    /** The most requests one list holds. */
    public const LIST_ROWS = 200;

    /** An order the service does not know after this time was not taken. */
    public const SETTLE_MINUTES = 10;

    private const MAX_CHOICES = 20;

    private const READY_KEY = 'sites.toolkit_print.ready';

    /** The heading line of the list, in the order of its columns. */
    private const LIST_PARTS = ['name', 'company', 'address', 'city', 'region', 'postcode', 'country', 'email'];

    public function __construct(private readonly SiteOwners $owners, private readonly Integrations $integrations) {}

    /** True when this box has the tables. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('site_toolkit_orders') && Schema::hasTable('site_toolkit_parcels') && Schema::hasTable('site_toolkit_services');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /** @return array{way: string, integration_id: ?string, products: list<array{id: string, quantity: int}>, mail: string, mode: string, notify: bool, email: string} */
    public function settings(string $siteId): array
    {
        $r = self::ready() ? DB::table('site_toolkit_services')->where('site_id', $siteId)->first() : null;
        $s = json_decode((string) ($r->settings ?? ''), true) ?: [];

        return [
            'way' => in_array($r->way ?? null, self::WAYS, true) ? (string) $r->way : 'none',
            'integration_id' => ($r->integration_id ?? null) !== null ? (string) $r->integration_id : null,
            'products' => array_values(array_filter((array) ($s['products'] ?? []), 'is_array')),
            'mail' => in_array($s['mail'] ?? null, TrepStar::MAIL, true) ? $s['mail'] : 'standard',
            'mode' => ($s['mode'] ?? 'test') === 'prod' ? 'prod' : 'test',
            'notify' => (bool) ($s['notify'] ?? false),
            'email' => (string) ($s['email'] ?? ''),
        ];
    }

    /** The name of the print service the "order" button names, or null when the site has none that is ready. */
    public function serviceName(string $siteId): ?string
    {
        $s = $this->settings($siteId);

        return $s['way'] === 'trepstar' && $s['integration_id'] !== null && $s['products'] !== [] ? 'TrepStar' : null;
    }

    /** What the card of the owner shows. No key and no part of a key. */
    public function view(User $by, object $site): array
    {
        if (! self::ready()) {
            return ['ready' => false];
        }
        $s = $this->settings((string) $site->id);
        $choices = $this->choices($by);
        $mine = $s['integration_id'] === null || in_array($s['integration_id'], array_column($choices, 'id'), true);
        $by_state = DB::table('site_toolkit_orders')->where('site_id', $site->id)->where('mode', 'prod')->whereIn('state', self::OPEN)
            ->groupBy('state')->selectRaw('state, count(*) as n')->pluck('n', 'state');

        return ['ready' => true, 'ways' => self::WAYS, 'mails' => TrepStar::MAIL, 'max_products' => self::MAX_PRODUCTS, 'max_pieces' => TrepStar::MAX_PIECES, 'choices' => $choices,
            'other_person' => ! $mine, 'can_mail' => self::canMail(), 'service' => $this->serviceName((string) $site->id),
            'open' => (int) $by_state->sum(), 'attention' => (int) (($by_state['error'] ?? 0) + ($by_state['hold'] ?? 0) + ($by_state['unsure'] ?? 0)),
            'list_rows' => self::LIST_ROWS] + $s;
    }

    /** @return list<array{id: string, label: string, valid: bool}> this person's own print service connections */
    public function choices(User $by): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }

        return DB::table('user_integrations')->where('user_id', (string) $by->getKey())
            ->where(fn ($q) => $q->where('provider', TrepStar::PROVIDER)->orWhere('provider', 'like', TrepStar::PROVIDER.'.%'))
            ->orderBy('provider')->limit(self::MAX_CHOICES)->get(['id', 'config', 'enabled'])
            ->map(function ($r) {
                $config = json_decode((string) $r->config, true) ?: [];

                return ['id' => (string) $r->id, 'label' => (string) ($config['_label'] ?? 'TrepStar'), 'valid' => (bool) $r->enabled];
            })->values()->all();
    }

    /** Saves how the site has its toolkits made. A connection is one of the person's own, or the one that is set already. */
    public function save(User $by, object $site, array $d): void
    {
        $this->needReady();
        $now = $this->settings((string) $site->id);
        $way = in_array($d['way'] ?? null, self::WAYS, true) ? (string) $d['way'] : 'none';
        $integration = is_string($d['integration_id'] ?? null) && $d['integration_id'] !== '' ? strtolower($d['integration_id']) : null;
        if ($integration !== null && $integration !== $now['integration_id']) {
            $choice = collect($this->choices($by))->firstWhere('id', $integration);
            if ($choice === null) {
                throw new SiteRefused(__('Choose one of your own print service connections.'));
            }
            if (! $choice['valid']) {
                throw new SiteRefused(__('That connection is off. Turn it on in the connections area first.'));
            }
        }
        $products = [];
        foreach (array_slice(array_values((array) ($d['products'] ?? [])), 0, self::MAX_PRODUCTS) as $p) {
            $id = is_array($p) ? trim((string) ($p['id'] ?? '')) : '';
            if ($id === '') {
                continue;
            }
            $quantity = (int) ($p['quantity'] ?? 1);
            if (preg_match('/^\d{1,12}$/', $id) !== 1) {
                throw new SiteRefused(__('A product number has digits only. TrepStar shows it beside the title of each product.'));
            }
            if ($quantity < 1 || $quantity > TrepStar::MAX_PIECES) {
                throw new SiteRefused(trans_choice('{1} One order holds up to :n piece.|[2,*] One order holds up to :n pieces.', TrepStar::MAX_PIECES, ['n' => TrepStar::MAX_PIECES]));
            }
            $products[] = ['id' => $id, 'quantity' => $quantity];
        }
        if (array_sum(array_column($products, 'quantity')) > TrepStar::MAX_PIECES) {
            throw new SiteRefused(trans_choice('{1} One order holds up to :n piece.|[2,*] One order holds up to :n pieces.', TrepStar::MAX_PIECES, ['n' => TrepStar::MAX_PIECES]));
        }
        if ($way === 'trepstar' && ($integration === null || $products === [])) {
            throw new SiteRefused(__('Choose the connection and write one product number.'));
        }
        $email = trim((string) ($d['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new SiteRefused(__('Write the whole email address of the print shop.'));
        }
        if ($way === 'email' && $email === '') {
            throw new SiteRefused(__('Write the whole email address of the print shop.'));
        }
        $row = ['way' => $way, 'integration_id' => $integration, 'saved_by' => (string) $by->getKey(), 'updated_at' => now(), 'settings' => json_encode([
            'products' => $products, 'mail' => in_array($d['mail'] ?? null, TrepStar::MAIL, true) ? $d['mail'] : 'standard',
            'mode' => ($d['mode'] ?? 'test') === 'prod' ? 'prod' : 'test', 'notify' => ! empty($d['notify']), 'email' => mb_substr($email, 0, 200),
        ], JSON_UNESCAPED_UNICODE)];
        if (DB::table('site_toolkit_services')->where('site_id', $site->id)->update($row) === 0) {
            DB::table('site_toolkit_services')->insert($row + ['id' => (string) Str::uuid(), 'site_id' => (string) $site->id, 'created_at' => now()]);
        }
    }

    /** The parcel address of one request: the corrected one, or the first guess. */
    public function parcel(object $request, array $details, ?string $countryCode): array
    {
        $kept = self::ready() ? DB::table('site_toolkit_parcels')->where('request_id', $request->id)->value('parcel') : null;

        return $this->opened($kept) ?? ToolkitParcel::guess($details, $countryCode, (string) ($request->place_name ?? ''));
    }

    public function saveParcel(object $site, string $requestId, array $parts): array
    {
        $this->needReady();
        if (($long = ToolkitParcel::tooLong($parts)) !== null) {
            throw new SiteRefused(trans_choice('{1} This part of the address is too long: :part. It holds up to :n letter.|[2,*] This part of the address is too long: :part. It holds up to :n letters.', (int) ToolkitParcel::LONGEST[$long], ['part' => self::partWords()[$long], 'n' => ToolkitParcel::LONGEST[$long]]));
        }
        $parcel = ToolkitParcel::clean($parts);
        DB::table('site_toolkit_parcels')->upsert([['request_id' => $requestId, 'site_id' => (string) $site->id, 'created_at' => now(), 'updated_at' => now(),
            'parcel' => Crypt::encryptString(json_encode($parcel, JSON_UNESCAPED_UNICODE))]], ['request_id'], ['parcel', 'updated_at']);

        return $parcel;
    }

    /**
     * What each request of one page of the list needs beside its own row: the corrected address and the newest order.
     *
     * @param  list<string>  $ids
     * @return array{parcels: array<string, array<string, string>>, orders: array<string, array<string, mixed>>}
     */
    public function about(array $ids): array
    {
        $out = ['parcels' => [], 'orders' => []];
        if ($ids === [] || ! self::ready()) {
            return $out;
        }
        foreach (DB::table('site_toolkit_parcels')->whereIn('request_id', $ids)->get(['request_id', 'parcel']) as $r) {
            if (($p = $this->opened($r->parcel)) !== null) {
                $out['parcels'][(string) $r->request_id] = $p;
            }
        }
        foreach (DB::table('site_toolkit_orders')->whereIn('request_id', $ids)->orderBy('created_at')->orderByRaw('live_key is not null')
            ->get(['request_id', 'way', 'mode', 'state', 'note', 'ref', 'live_key', 'created_at', 'checked_at']) as $o) {
            $now = $out['orders'][(string) $o->request_id] ?? null;
            if ($now !== null && $now['open']) {
                continue; // the open order is the one that counts
            }
            $out['orders'][(string) $o->request_id] = ['way' => (string) $o->way, 'mode' => (string) $o->mode, 'state' => (string) $o->state, 'note' => (string) ($o->note ?? ''),
                'ref' => (string) $o->ref, 'open' => $o->live_key !== null, 'at' => (string) $o->created_at];
        }

        return $out;
    }

    /**
     * Which of these requests have an open real order.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    public function openOf(array $ids): array
    {
        return $ids === [] || ! self::ready() ? [] : DB::table('site_toolkit_orders')->whereIn('live_key', $ids)->pluck('live_key')->mapWithKeys(fn ($k) => [(string) $k => true])->all();
    }

    /** Has the request an open real order? */
    public function isOpen(string $requestId): bool
    {
        return self::ready() && DB::table('site_toolkit_orders')->where('live_key', $requestId)->exists();
    }

    /**
     * One order at the print service for one approved request. Returns the sentence for the officer.
     *
     * @param  string  $mode  what the officer confirmed: "test" or "prod"
     */
    public function order(object $site, string $userId, object $request, array $details, array $parcel, string $mode): string
    {
        $this->needReady();
        $s = $this->settings((string) $site->id);
        if ($this->serviceName((string) $site->id) === null) {
            throw new SiteRefused(__('No print service is connected for this site yet. Connect one, or take the list for a print shop.'));
        }
        if ($s['mode'] !== $mode) {
            throw new SiteRefused($s['mode'] === 'prod' ? __('This site makes real orders now. A real order costs money. Confirm it.') : __('This site makes test orders now. Read the page again.'));
        }
        $this->needParcel($parcel);
        $service = $this->service($site, $s);
        $order = $this->claim($site, $userId, (string) $request->id, 'trepstar', $mode, 'placing', $s['integration_id']);
        $out = $service->send(['id' => (string) $request->id, 'place' => (string) ($request->place_name ?? ''), 'details' => $details, 'ref' => $order['ref'], 'parcel' => $parcel, 'mode' => $mode]);
        $this->mark($order['id'], $out['state'], $out['message']);
        if ($out['state'] === 'failed') {
            throw new SiteRefused(__('The print service did not take the order: :message', ['message' => $out['message']]));
        }

        return $out['message'];
    }

    /**
     * Does the print service of the site take the key? Nothing is ordered.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(object $site): array
    {
        try {
            return $this->service($site, $this->settings((string) $site->id))->check();
        } catch (SiteRefused $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** An officer says that the open order will not come: it was cancelled at the print service or at the print shop. */
    public function release(object $site, string $requestId): void
    {
        $this->needReady();
        $n = DB::table('site_toolkit_orders')->where('site_id', $site->id)->where('live_key', strtolower($requestId))
            // A call that runs now is not touched. One that stopped half way is free again after a while.
            ->where(fn ($q) => $q->where('state', '!=', 'placing')->orWhere('created_at', '<', now()->subMinutes(self::SETTLE_MINUTES)))
            ->update(['live_key' => null, 'state' => 'cancelled', 'note' => null, 'updated_at' => now()]);
        if ($n === 0) {
            throw new SiteRefused(__('This request has no open order.'));
        }
    }

    /** The request is sent or received: its order is done. */
    public function close(string $requestId): void
    {
        if (self::ready()) {
            DB::table('site_toolkit_orders')->where('live_key', $requestId)->update(['live_key' => null, 'state' => 'done', 'note' => null, 'updated_at' => now()]);
        }
    }

    /**
     * The list for a print shop: the approved requests with a whole address and no open order, the oldest first. Each one
     * on the list gets an open order, so the next list does not hold it again. By email, the list goes to the address the owner saved.
     *
     * @return array{count: int, left: int, name: string, csv: ?string, message: string}
     */
    public function orderList(object $site, string $userId, bool $byMail): array
    {
        $this->needReady();
        $s = $this->settings((string) $site->id);
        if ($byMail && $s['email'] === '') {
            throw new SiteRefused(__('Write the whole email address of the print shop.'));
        }
        if ($byMail && ! self::canMail()) {
            throw new SiteRefused(__('This box cannot send mail yet. Take the list as a file.'));
        }
        $kits = app(SiteToolkits::class);
        $rows = DB::table('site_toolkit_requests as r')->where('r.site_id', $site->id)->where('r.state', 'approved')
            ->whereNotExists(fn ($q) => $q->from('site_toolkit_orders as o')->whereColumn('o.live_key', 'r.id'))
            ->orderBy('r.asked_at')->orderBy('r.id')->limit(self::LIST_ROWS)->get('r.*')->all();
        $kept = $this->about(array_map(fn ($r) => (string) $r->id, $rows))['parcels'];
        $lines = [];
        $left = 0;
        foreach ($rows as $r) {
            $parcel = $kept[(string) $r->id] ?? $kits->parcelGuess($r);
            if (ToolkitParcel::missing($parcel) !== []) {
                $left++;

                continue;
            }
            $lines[(string) $r->id] = $parcel;
        }
        if ($lines === []) {
            throw new SiteRefused($left > 0 ? __('No approved request has a whole address. Correct the addresses first.') : __('No approved request waits for an order.'));
        }
        $made = [];
        foreach ($lines as $id => $parcel) {
            try {
                $made[$id] = $this->claim($site, $userId, $id, $byMail ? 'email' : 'file', 'prod', 'handed', null);
            } catch (SiteRefused) {
                unset($lines[$id]); // another officer took it in the same moment
            }
        }
        // One request is one toolkit. The products and pieces of the print service are not part of this list.
        $csv = self::csv(array_map(fn ($id) => [$made[$id]['ref'], ...array_map(fn ($k) => $lines[$id][$k], self::LIST_PARTS), '1'], array_keys($made)));
        $name = 'toolkits-'.now()->format('Y-m-d').'.csv';
        if ($byMail) {
            try {
                Mail::to($s['email'])->send(new ToolkitOrderList((string) $site->title, count($made), $name, $csv));
            } catch (\Throwable) {
                // Nothing went out: the requests wait for the next list. The error text is not kept, it can hold an address.
                DB::table('site_toolkit_orders')->whereIn('id', array_column($made, 'id'))->update(['live_key' => null, 'state' => 'failed', 'updated_at' => now()]);
                throw new SiteRefused(__('The mail did not go out. Nothing is marked as ordered.'));
            }
        }

        return ['count' => count($made), 'left' => $left, 'name' => $name, 'csv' => $byMail ? null : $csv,
            'message' => $byMail ? __('The list went to :email.', ['email' => $s['email']]) : __('The list is ready. Give it to the print shop.')];
    }

    /**
     * Asks the print service for the state of the open orders of one site, or of all sites, the oldest question first. Up to
     * TrepStar::MAX_REFS orders go in one call. Each connection is one step of its own.
     *
     * @return array{asked: int, changed: int, message: string}
     */
    public function follow(?object $site = null, int $limit = 500, ?callable $progress = null): array
    {
        $sum = ['asked' => 0, 'changed' => 0, 'message' => ''];
        if (! self::ready()) {
            return $sum;
        }
        $q = DB::table('site_toolkit_orders')->where('way', 'trepstar')->whereNotNull('live_key')->whereIn('state', self::OPEN);
        if ($site !== null) {
            $q->where('site_id', $site->id);
        }
        $rows = $q->orderByRaw('checked_at is not null')->orderBy('checked_at')->orderBy('id')->limit(max(1, min(2000, $limit)))->get();
        foreach ($rows->groupBy('site_id') as $siteId => $orders) {
            $at = $site ?? DB::table('sites')->where('id', $siteId)->first();
            if ($at === null) {
                continue;
            }
            // An order keeps the connection it was made with. A new connection of the site does not know the old orders.
            foreach ($orders->groupBy('integration_id') as $integration => $mine) {
                try {
                    $service = $this->service($at, ['integration_id' => (string) $integration] + $this->settings((string) $siteId));
                } catch (SiteRefused $e) {
                    $sum['message'] = $e->getMessage();
                    DB::table('site_toolkit_orders')->whereIn('id', $mine->pluck('id'))->update(['checked_at' => now()]);

                    continue;
                }
                foreach ($mine->chunk(TrepStar::MAX_REFS) as $part) {
                    $answer = $service->statuses($part->pluck('ref')->all());
                    $sum['asked'] += $part->count();
                    $sum['message'] = $answer['message'];
                    DB::table('site_toolkit_orders')->whereIn('id', $part->pluck('id'))->update(['checked_at' => now()]);
                    foreach ($part as $o) {
                        $sum['changed'] += isset($answer['orders'][$o->ref]) && $this->settle($at, $o, $answer['orders'][$o->ref]) ? 1 : 0;
                    }
                    $progress === null ?: $progress((string) $at->slug, $sum['asked'], $rows->count());
                }
            }
        }

        return $sum;
    }

    /** Everything about the orders of a site leaves with the site. */
    public function removeAll(string $siteId): void
    {
        if (self::ready()) {
            foreach (['site_toolkit_orders', 'site_toolkit_parcels', 'site_toolkit_services'] as $table) {
                DB::table($table)->where('site_id', $siteId)->delete();
            }
        }
    }

    /** Is a mail line set up on this node? The same rule as the article mail. */
    public static function canMail(): bool
    {
        $mailer = config('mail.default');

        return is_string($mailer) && $mailer !== '' && ! in_array($mailer, ['log', 'null'], true) && is_array(config('mail.mailers.'.$mailer))
            && filter_var((string) config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false;
    }

    /** One line of the state answer. True when the order changed. */
    private function settle(object $site, object $order, array $now): bool
    {
        $old = strtotime((string) $order->created_at) < now()->subMinutes(self::SETTLE_MINUTES)->getTimestamp();
        $state = match ($now['state']) {
            'missing' => in_array((string) $order->state, ['placing', 'unsure'], true) && $old ? 'failed' : null,
            'unclear' => null, // the service had a trouble of its own: the order stays as it is
            'hold', 'making', 'error' => $now['state'],
            'shipped' => 'shipped',
            default => in_array((string) $order->state, ['placing', 'unsure'], true) ? 'placed' : null, // it is there
        };
        if ($state === null || $state === (string) $order->state) {
            return false;
        }
        if ($state === 'shipped') {
            // The parcel is on its way: the request moves, and that closes the order.
            try {
                app(SiteToolkits::class)->setState($site, (string) $order->ordered_by, (string) $order->request_id, 'sent', $now['tracking']);
            } catch (SiteRefused) {
                // An officer moved the request by hand in between. The order is done all the same.
                $this->close((string) $order->request_id);
            }

            return true;
        }

        return DB::table('site_toolkit_orders')->where('id', $order->id)->where('state', $order->state)
            ->update(['state' => $state, 'note' => $now['note'] !== '' ? $now['note'] : null, 'updated_at' => now()] + ($state === 'failed' ? ['live_key' => null] : [])) > 0;
    }

    /** Writes the order row before anything leaves the box. The unique live key decides between two officers. */
    private function claim(object $site, string $userId, string $requestId, string $way, string $mode, string $state, ?string $integration): array
    {
        $id = (string) Str::uuid();
        $ref = 'tk-'.str_replace('-', '', $id); // the order number: random, so it tells nothing about a person
        try {
            DB::transaction(function () use ($id, $ref, $site, $userId, $requestId, $way, $mode, $state, $integration) {
                // The row of the request is held while its state is read, so a refusal in the same moment comes before the order or after it.
                if (DB::table('site_toolkit_requests')->where('id', $requestId)->lockForUpdate()->value('state') !== 'approved') {
                    throw new SiteRefused(__('Approve the request first.'));
                }
                if ($this->isOpen($requestId)) {
                    throw new SiteRefused(__('This toolkit is ordered already.'));
                }
                DB::table('site_toolkit_orders')->insert(['id' => $id, 'site_id' => (string) $site->id, 'request_id' => $requestId, 'integration_id' => $integration, 'way' => $way, 'mode' => $mode,
                    'ref' => $ref, 'live_key' => $mode === 'prod' ? $requestId : null, 'state' => $state, 'ordered_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new SiteRefused(__('This toolkit is ordered already.'));
        }

        return ['id' => $id, 'ref' => $ref];
    }

    private function mark(string $orderId, string $state, string $note): void
    {
        DB::table('site_toolkit_orders')->where('id', $orderId)->where('state', 'placing')
            ->update(['state' => $state, 'note' => $state === 'placed' ? null : $note, 'updated_at' => now()] + ($state === 'failed' ? ['live_key' => null] : []));
    }

    /** The print service with the key of the connection. The person of the connection must still edit the site. */
    private function service(object $site, array $s): TrepStar
    {
        $row = ($s['integration_id'] ?? null) !== null && Str::isUuid($s['integration_id']) && Schema::hasTable('user_integrations')
            ? DB::table('user_integrations')->where('id', $s['integration_id'])->first(['user_id', 'provider', 'enabled']) : null;
        if ($row === null || ! $row->enabled || Integrations::base((string) $row->provider) !== TrepStar::PROVIDER) {
            throw new SiteRefused(__('The print service connection of this site is off or was removed. Choose one again.'));
        }
        $person = User::query()->find((string) $row->user_id);
        if ($person === null || ! $this->owners->mayEdit($person, (string) $site->owner_type, (string) $site->owner_id)) {
            throw new SiteRefused(__('The person who connected the print service no longer edits this site. An editor chooses a connection again.'));
        }
        $key = (string) ($this->integrations->load((string) $row->user_id, (string) $row->provider)['secret'] ?? '');
        if ($key === '') {
            throw new SiteRefused(__('The print service connection did not open. Check it in the connections area.'));
        }

        return new TrepStar($key, $s['products'], $s['mail'], $s['notify']);
    }

    /** @return array<string, string> */
    private static function partWords(): array
    {
        return ['name' => __('name'), 'company' => __('company or group'), 'address' => __('street and number'), 'city' => __('city'), 'region' => __('state or province'),
            'postcode' => __('postcode'), 'country' => __('country'), 'email' => __('email')];
    }

    private function needParcel(array $parcel): void
    {
        $words = self::partWords();
        $missing = ToolkitParcel::missing($parcel);
        if ($missing !== []) {
            throw new SiteRefused(__('The parcel address is not complete. Missing: :parts.', ['parts' => ReaderLanguage::list(array_map(fn ($k) => $words[$k], $missing))]));
        }
    }

    private function needReady(): void
    {
        if (! self::ready()) {
            throw new SiteRefused(__('This box is not ready for toolkit requests yet.'));
        }
    }

    private function opened(mixed $sealed): ?array
    {
        try {
            $p = is_string($sealed) ? json_decode(Crypt::decryptString($sealed), true) : null;
        } catch (\Throwable) {
            return null;
        }

        return is_array($p) ? ToolkitParcel::clean($p) : null;
    }

    /** @param  list<list<string>>  $rows */
    private static function csv(array $rows): string
    {
        // A sheet program runs a cell that starts with one of these signs. A mark in front keeps it a text.
        $cell = fn (string $v) => '"'.str_replace('"', '""', preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'".$v : $v).'"';
        $lines = [implode(',', array_map($cell, ['order', ...self::LIST_PARTS, 'quantity']))];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map($cell, $row));
        }

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }
}
