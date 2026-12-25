<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Credentials\CredentialAccess;
use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\Providers\ApprovedAtBank;
use App\Services\Payments\Providers\KeyRights;
use App\Services\Payments\Providers\MoneyProvider;
use App\Services\Payments\Providers\MoneyRule;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Payments\Providers\ReadProvider;
use App\Services\Payments\Providers\ServerAddress;
use App\Support\CredentialVault;
use App\Support\ReaderLanguage;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane pay-connections (W-0750): the owner's own payment provider account, and the payment reports.
 *
 * The provider key and the signing secret are sealed rows of user_secrets, on the credential rail,
 * under the holder as owner. They carry the node-only kind (CredentialAccess::ASSET_KIND): they are
 * never revealed to a person, never attached to another connection and never granted. This class is
 * the only reader. It opens a secret for one named use, "payments", and writes each opening to the
 * owner's credential log. No method returns a key, except to the adapter's own call.
 *
 * W-1117: a provider the box only reads (ReadProvider) is a row here too, with the same owner, the same
 * sealed key and the same right. Its key is refused when it can move money: before it is stored, and
 * again each time it is opened (readKey). The balances and the transactions are kept by Outside\OutsideMoney.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says why not.
 */
class PaymentAccounts
{
    /** The named use written to the credential log each time a payment secret is opened. */
    public const USE = 'payments';

    /** The most reports one read returns. */
    public const REPORT_LIMIT = 200;

    public function __construct(
        private readonly AssetOwners $owners,
        private readonly CredentialAccess $access,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('payment_accounts');
    }

    /**
     * Connect a provider for a holder, or replace its key, its signing secret or its settings.
     *
     * @param  array<string, mixed>  $in  server, key, signing, client_id, mode, payer_names
     */
    public function connect(User $by, string $ownerType, string $ownerId, string $providerId, array $in): ?string
    {
        if (! $this->ready()) {
            return __('Payment connections are not set up on this box yet.');
        }
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return __('You do not manage that holder.');
        }
        $provider = PaymentProviders::find($providerId);
        if ($provider === null) {
            return __('That payment provider is not known.');
        }
        if (! PaymentProviders::allows($providerId, $ownerType)) {
            return __('This owner cannot connect :name.', ['name' => $provider->name()]);
        }
        $old = $this->account($ownerType, $ownerId, $providerId);
        $problem = MoneyRule::secretNotWanted($in) ?? $this->server($provider, $old, $in);
        if ($problem !== null) {
            return $problem;
        }
        $clean = $provider->clean($in, $old === null, $old !== null ? $this->shape($old) : []);
        if (is_string($clean)) {
            return $clean;
        }
        $uid = (string) $by->id;
        $id = $old !== null ? (string) $old->id : (string) Str::uuid();
        if ($provider instanceof KeyRights && $clean['key'] !== null) {
            $made = $this->{$provider instanceof ReadProvider ? 'readingKey' : 'takingKey'}($provider, ['id' => $id, 'mode' => $clean['mode'], 'settings' => $clean['settings']], $clean['key']);
            if (is_string($made)) {
                return $made;
            }
            $clean = $made + $clean;
        }
        DB::transaction(function () use ($old, $id, $uid, $ownerType, $ownerId, $providerId, $provider, $clean, $in) {
            $keyId = $old?->key_credential_id;
            $signingId = $old?->signing_credential_id;
            if ($clean['key'] !== null) {
                $keyId = $this->seal($keyId, $uid, $ownerType, $ownerId, $providerId, __('Payment key :provider :number', ['provider' => $provider->name(), 'number' => substr($id, 0, 8)]), $clean['key'], ! PaymentProviders::form($providerId)['key_file']);
            }
            if ($clean['signing'] !== null) {
                $signingId = $this->seal($signingId, $uid, $ownerType, $ownerId, $providerId, __('Payment signing :provider :number', ['provider' => $provider->name(), 'number' => substr($id, 0, 8)]), $clean['signing']);
            }
            $row = [
                'mode' => $clean['mode'], 'key_credential_id' => $keyId, 'signing_credential_id' => $signingId,
                'settings' => json_encode($clean['settings']), 'updated_at' => now(),
                // A save that does not name the choice keeps the one stored.
                'payer_names' => array_key_exists('payer_names', $in) && $in['payer_names'] !== null ? (bool) $in['payer_names'] : (bool) ($old->payer_names ?? false),
            ];
            if ($old !== null) {
                DB::table('payment_accounts')->where('id', $id)->update($row);
            } else {
                DB::table('payment_accounts')->insert($row + [
                    'id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'provider' => $providerId,
                    'notice_token' => Str::random(48), 'created_by' => $uid, 'created_at' => now(),
                ]);
            }
        });
        if ($provider instanceof ReadProvider) {
            app(OutsideMoney::class)->connected($id, $old !== null && ($this->shape($old)['settings']['client_id'] ?? null) !== ($clean['settings']['client_id'] ?? null));
        }

        return null;
    }

    /**
     * The address of the owner's own server, checked and in its plain form. The key goes to that address,
     * so another address needs the key again: a person who manages the holder too cannot send a kept key
     * to a server of their own.
     *
     * @param  array<string, mixed>  $in
     */
    private function server(MoneyProvider $provider, ?object $old, array &$in): ?string
    {
        $typed = trim((string) ($in['server'] ?? ''));
        if (! PaymentProviders::form($provider->id())['server'] || $typed === '') {
            unset($in['server']); // the adapter keeps the saved one, or asks for it
            return null;
        }
        $in['server'] = ServerAddress::clean($typed);
        if ($in['server'] === null) {
            return __('This server address cannot be used. Type the whole address, with https:// at the start.');
        }

        return $old !== null && trim((string) ($in['key'] ?? '')) === '' && $in['server'] !== ($this->shape($old)['settings']['server'] ?? null)
            ? __('The server address changed. Enter the key again.') : null;
    }

    /**
     * What is kept of a typed reading key: the lasting key and the settings, or a sentence that says why it is refused.
     *
     * @return array{key: string, settings: array<string, string>}|string
     */
    private function readingKey(ReadProvider $provider, array $shape, string $typed): array|string
    {
        $made = $this->ask($provider, fn () => $provider->connect($shape, $typed), ['ok' => false]);
        if (! $made['ok'] || ($made['key'] ?? '') === '') {
            return $made['message'] ?? __(':name did not accept the key.', ['name' => $provider->name()]);
        }
        $shape['settings'] = ($made['settings'] ?? []) + $shape['settings'];

        $bad = $this->tooStrong($provider, $shape, $made['key']);
        if ($bad !== null && $made['key'] !== $typed) {
            // The provider made a lasting key for this box. It is not kept, so the provider is told to end it.
            rescue(fn () => $provider->disconnect($shape, $made['key']), null, false);
        }

        return $bad['message'] ?? ['key' => $made['key'], 'settings' => $shape['settings']];
    }

    /**
     * Ask a provider the box reads. A call that fails, or that the rule stops, is an answer with a plain
     * sentence and not an error page.
     *
     * @param  array<string, mixed>  $no  what the answer is then, next to the sentence
     */
    private function ask(ReadProvider $provider, \Closure $call, array $no): array
    {
        try {
            return $call();
        } catch (\Throwable) {
            return $no + ['message' => __(':name did not answer. Try again in a moment.', ['name' => $provider->name()])];
        }
    }

    /**
     * What is kept of the key of a provider that takes payments and says what a key can do, or a sentence
     * that says why the key is refused.
     *
     * @return array{settings: array<string, string>}|string
     */
    private function takingKey(KeyRights $provider, array $shape, string $key): array|string
    {
        $may = $provider->permissions($shape, $key);

        return match (true) {
            $may['moves'] !== [] => __('This key can do more than take payments: :rights. It is not kept. Make a new key at :name with only the rights this guide names.', ['rights' => ReaderLanguage::list($may['moves']), 'name' => $provider->name()]),
            ! $may['answered'] => $may['message'],
            default => ['settings' => ($may['settings'] ?? []) + $shape['settings']],
        };
    }

    /**
     * Why a reading key is not used: it can move money, or the provider does not say what it can do.
     *
     * @return array{moves: bool, message: string, why: string}|null null when the key can only read
     */
    private function tooStrong(ReadProvider $provider, array $shape, string $key): ?array
    {
        $may = $this->ask($provider, fn () => $provider->permissions($shape, $key), ['answered' => false, 'moves' => []]);

        return match (true) {
            $may['moves'] !== [] => ['moves' => true, 'why' => 'strong', 'message' => __('This key can move money: :rights. It is not kept. Make a new key at :name that can only read.', ['rights' => ReaderLanguage::list($may['moves']), 'name' => $provider->name()])],
            ! $may['answered'] => ['moves' => false, 'why' => $may['why'] ?? 'no_answer', 'message' => $may['message']],
            default => null,
        };
    }

    /**
     * Open the key of a provider the box reads, for one read. Its rights are read first. A key that can
     * move money by now is deleted and not given out.
     *
     * @return array{key: ?string, message: ?string, why?: string} why: a code of OutsideMoney::PROBLEMS
     */
    public function readKey(object $account, ?string $actorId): array
    {
        $provider = PaymentProviders::reader((string) $account->provider);
        $key = $provider === null ? null : $this->secret($account, 'key', $actorId);
        if ($key === null) {
            return ['key' => null, 'why' => 'refused', 'message' => __('Nothing is saved yet. Enter the key and save it first.')];
        }
        $bad = $this->tooStrong($provider, $this->shape($account), $key);
        if ($bad !== null && $bad['moves']) {
            DB::transaction(function () use ($account) {
                DB::table('payment_accounts')->where('id', $account->id)->update(['key_credential_id' => null, 'updated_at' => now()]);
                DB::table('user_secrets')->where('id', $account->key_credential_id)->where('kind', CredentialAccess::ASSET_KIND)->delete();
            });
        }

        return $bad === null ? ['key' => $key, 'message' => null] : ['key' => null, 'why' => $bad['why'], 'message' => $bad['message']];
    }

    /**
     * Ask the provider whether it accepts the stored key, and say whether its notices arrive.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(User $by, string $ownerType, string $ownerId, string $providerId): array
    {
        $row = $this->owners->manages($by, $ownerType, $ownerId, 'spending') ? $this->account($ownerType, $ownerId, $providerId) : null;
        $provider = PaymentProviders::find($providerId);
        if ($row !== null && $provider instanceof ReadProvider) {
            $most = (int) PaymentProviders::form($providerId)['checks_a_day'];
            if ($most > 0 && ! RateLimiter::attempt('money-check:'.$row->id, $most, fn () => true, 86400)) {
                return ['ok' => false, 'message' => __('The box read this account often enough today. It reads again by itself.')];
            }
            $read = $this->readKey($row, (string) $by->id);

            return $read['key'] === null ? ['ok' => false, 'message' => (string) $read['message']] : $this->ask($provider, fn () => $provider->check($this->shape($row), $read['key']), ['ok' => false]);
        }
        $key = $row !== null && $provider !== null ? $this->secret($row, 'key', (string) $by->id) : null;
        if ($key === null) {
            return ['ok' => false, 'message' => __('Nothing is saved yet. Enter the key and save it first.')];
        }
        $out = $provider->check($this->shape($row), $key);
        if (! $out['ok']) {
            return $out;
        }
        $rest = match (true) {
            $row->signing_credential_id === null && PaymentProviders::form($providerId)['signing'] => __('The signing value is not saved yet. Without it the box cannot read the payment notices.'),
            ($row->notice_at ?? null) === null => __('No payment notice arrived yet. Make a test payment to test the notices.'),
            default => __('Payment notices arrive. The last one came on :when UTC.', ['when' => \Illuminate\Support\Carbon::parse($row->notice_at)->utc()->toDateTimeString()]),
        };

        return ['ok' => true, 'message' => $out['message'].' '.$rest];
    }

    /** A notice with a good signature arrived. A payment report alone does not prove that: the return of the payer makes one too. */
    public function noticed(object $account): void
    {
        if (Schema::hasColumn('payment_accounts', 'notice_at')) {
            DB::table('payment_accounts')->where('id', $account->id)->update(['notice_at' => now()]);
        }
    }

    /**
     * Remove a provider account, its sealed secrets and its buttons. The reports stay with the owner.
     * $forget is for a provider the box reads: the copied balances and transactions go too.
     */
    public function remove(User $by, string $id, bool $forget = false): ?string
    {
        $row = $this->ready() && Str::isUuid($id) ? DB::table('payment_accounts')->where('id', $id)->first() : null;
        if ($row === null || ! $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id, 'spending')) {
            return __('That payment connection was not found.');
        }
        $reader = PaymentProviders::reader((string) $row->provider);
        $key = $reader === null ? null : $this->secret($row, 'key', (string) $by->id);
        if ($key !== null) {
            // A provider that does not answer does not keep the connection alive: the key goes in any case.
            rescue(fn () => $reader->disconnect($this->shape($row), $key), null, false);
        }
        DB::transaction(function () use ($row, $reader, $forget) {
            $ids = array_values(array_filter([$row->key_credential_id, $row->signing_credential_id]));
            if ($ids !== []) {
                DB::table('user_secrets')->whereIn('id', $ids)->where('kind', CredentialAccess::ASSET_KIND)->delete();
            }
            if (Schema::hasTable('payment_buttons')) {
                DB::table('payment_buttons')->where('account_id', $row->id)->whereNull('deleted_at')->update(['active' => false, 'deleted_at' => now(), 'updated_at' => now()]);
            }
            DB::table('payment_accounts')->where('id', $row->id)->delete();
            if ($reader !== null) {
                app(OutsideMoney::class)->ended($row, $forget);
            }
        });

        return null;
    }

    /** The stored account of a holder for one provider, or null. */
    public function account(string $ownerType, string $ownerId, string $provider): ?object
    {
        return $this->ready() ? DB::table('payment_accounts')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('provider', $provider)->first() : null;
    }

    /** The stored account with this id, or null. */
    public function find(string $id): ?object
    {
        return $this->ready() && Str::isUuid($id) ? DB::table('payment_accounts')->where('id', $id)->first() : null;
    }

    /** The account by the token in its notice address, or null. The token is the only lookup a provider can make. */
    public function byNoticeToken(string $token): ?object
    {
        return $this->ready() && preg_match('/^[A-Za-z0-9]{48}$/', $token) ? DB::table('payment_accounts')->where('notice_token', $token)->first() : null;
    }

    /** The address the provider sends its notices to. */
    public function noticeUrl(object $row): string
    {
        return url('/pay/notice/'.$row->notice_token);
    }

    /**
     * The account as an adapter reads it: id, mode and the settings that are not secret. A provider with an
     * approval at each bank (ApprovedAtBank) also gets the approvals and the address the person comes back to.
     *
     * @return array{id: string, mode: string, settings: array<string, mixed>, approvals?: list<array<string, mixed>>, return_url?: string}
     */
    public function shape(object $row): array
    {
        return ['id' => (string) $row->id, 'mode' => (string) $row->mode, 'settings' => json_decode((string) ($row->settings ?? ''), true) ?: []]
            + (PaymentProviders::reader((string) $row->provider) instanceof ApprovedAtBank ? ['approvals' => OutsideMoney::approvals((string) $row->id), 'return_url' => OutsideMoney::returnUrl()] : []);
    }

    /**
     * Open the provider key ("key") or the signing secret ("signing") of an account, for the node's own call.
     * The opening is written to the owner's credential log. The value is never sent to a browser.
     */
    public function secret(object $account, string $which, ?string $actorId): ?string
    {
        $id = $which === 'key' ? $account->key_credential_id : $account->signing_credential_id;
        if ($id === null) {
            return null;
        }
        $row = DB::table('user_secrets')->where('id', $id)->where('kind', CredentialAccess::ASSET_KIND)->first();
        if ($row === null) {
            return null;
        }
        $plain = CredentialVault::open($row);
        $this->access->log($row, $actorId, self::USE, $plain === null ? 'refused' : 'ok', null, $which);

        return $plain;
    }

    /**
     * The accounts of a holder for the people who manage it. No key, only its last four characters.
     *
     * @param  ?string  $kind  the providers that take payments (PaymentProviders::RECEIVE), those the box reads (READ), or null for both
     * @return list<array<string, mixed>>
     */
    public function forOwner(string $ownerType, string $ownerId, ?string $kind = PaymentProviders::RECEIVE): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('payment_accounts')->where('owner_type', $ownerType)->where('owner_id', $ownerId)
            ->whereIn('provider', PaymentProviders::ids($kind))->orderBy('provider')->limit(50)->get();
        $hints = DB::table('user_secrets')->whereIn('id', $rows->pluck('key_credential_id')->filter()->all() ?: ['00000000-0000-0000-0000-000000000000'])->pluck('hint', 'id');

        return $rows->map(function ($r) use ($hints) {
            $settings = json_decode((string) ($r->settings ?? ''), true) ?: [];

            return [
                'id' => (string) $r->id, 'provider' => (string) $r->provider, 'mode' => (string) $r->mode,
                'key_hint' => (string) ($hints[(string) $r->key_credential_id] ?? ''), 'key_set' => $r->key_credential_id !== null, 'signing_set' => $r->signing_credential_id !== null,
                'client_id' => isset($settings['client_id']) ? (string) $settings['client_id'] : null,
                'server' => isset($settings['server']) ? (string) $settings['server'] : null,
                'payer_names' => (bool) $r->payer_names, 'notice_at' => isset($r->notice_at) ? (string) $r->notice_at : null, // the last signed notice
                'notice_url' => $this->noticeUrl($r),
                'running' => app(PaymentSubscriptions::class)->running((string) $r->id), // repeat payments that still run at the provider
            ];
        })->values()->all();
    }

    /**
     * The payment reports of a holder, newest first. Only a person who manages the holder reads them.
     *
     * @return list<array<string, mixed>>|null null when this person does not manage the holder
     */
    public function reports(User $by, string $ownerType, string $ownerId): ?array
    {
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return null;
        }
        if (! Schema::hasTable('payment_reports')) {
            return [];
        }
        $rows = DB::table('payment_reports')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->orderByDesc('paid_at')->limit(self::REPORT_LIMIT)->get();
        $names = Schema::hasTable('payment_buttons')
            ? DB::table('payment_buttons')->whereIn('id', $rows->pluck('button_id')->filter()->unique()->all() ?: ['00000000-0000-0000-0000-000000000000'])->pluck('name', 'id')
            : collect();

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id, 'provider' => (string) $r->provider, 'button' => $r->button_id !== null ? ($names[(string) $r->button_id] ?? null) : null,
            'amount' => Money::show((int) $r->amount_minor, (string) $r->currency), 'provider_ref' => $r->provider_ref,
            'payer_name' => $r->payer_name, 'paid_at' => (string) $r->paid_at,
            'refunded' => (int) ($r->refunded_minor ?? 0) > 0 ? Money::show((int) $r->refunded_minor, (string) $r->currency) : null,
            'kind' => $r->kind ?? null, // null: a plain payment; gift: a donation (W-1046); dues: membership dues (W-1104)
        ])->values()->all();
    }

    /** Seal a value as a node-only credential of the holder. A key file has no last characters worth showing. Returns the credential id. */
    private function seal(?string $existingId, string $uid, string $ownerType, string $ownerId, string $provider, string $name, string $value, bool $hint = true): string
    {
        $existing = $existingId !== null ? DB::table('user_secrets')->where('id', $existingId)->first() : null;
        $id = $existing !== null ? (string) $existing->id : (string) Str::uuid();
        $sealed = CredentialVault::seal($ownerType, $ownerId, $id, $value) + ['hint' => $hint ? SecretVault::hint($value) : '', 'updated_at' => now()];
        if ($existing !== null) {
            DB::table('user_secrets')->where('id', $id)->update($sealed);
        } else {
            DB::table('user_secrets')->insert($sealed + [
                'id' => $id, 'user_id' => $uid, 'name' => mb_substr($name, 0, 80), 'provider' => $provider,
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => CredentialAccess::ASSET_KIND, 'created_at' => now(),
            ]);
        }

        return $id;
    }
}
