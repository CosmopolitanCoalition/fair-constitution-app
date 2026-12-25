<?php

namespace App\Services\Payments\Providers;

/**
 * THE ONE LIST of the outside money connections (W-0750, W-1117). The routes, the form, the guided
 * setup, the connection list and the step on a phone all read it.
 *
 * A new provider is: one adapter class (PaymentProvider or ReadProvider), one line in config/money.php,
 * and one guide (resources/guides/connect/<id>.json with its spoken words in "spoken_words_connect_services" of c_spoken.json).
 */
final class PaymentProviders
{
    /** People pay the owner. */
    public const RECEIVE = 'receive';

    /** The box reads balances and transactions. */
    public const READ = 'read';

    /** Every kind of holder. A provider names fewer when its terms allow fewer. */
    public const OWNERS = ['user', 'household', 'organization', 'community'];

    /**
     * What a form is when the adapter says nothing else.
     *
     *   client_id   the form asks for the id of the owner's app
     *   server      the form asks for the address of the owner's own server
     *   key_file    the key is a file (KeyFile), not a line of text
     *   signing     the provider signs its notices with a value the owner pastes here
     *   notice_key  the adapter needs the owner's key to check a notice
     *   modes       the ways the provider can run ("sandbox", "live"). Empty: the key tells it
     *   owners      who can connect it
     *   every_hours, reads_a_day   for a provider the box reads: how often it reads by itself, and the most reads in one day
     *   checks_a_day  the most tests of the key in one day, for a provider that counts them as reads. 0: no limit
     *   ends_there  the provider can be told that the reading ends. False: the owner ends it there too
     *   approval    the person approves the reading at each bank (ApprovedAtBank)
     *   console, help, events   for the guide: the provider's own pages, and the names of the notices the person copies there
     */
    public const FORM = ['client_id' => false, 'server' => false, 'key_file' => false, 'signing' => true, 'notice_key' => false,
        'modes' => [], 'owners' => self::OWNERS, 'every_hours' => 24, 'reads_a_day' => 4, 'checks_a_day' => 0, 'ends_there' => true, 'approval' => false, 'console' => '', 'help' => '', 'events' => []];

    /** @return list<string> the ids of one kind, or of every kind */
    public static function ids(?string $kind = null): array
    {
        $all = array_map('strval', array_keys((array) config('money.providers', [])));

        return $kind === null ? $all : array_values(array_filter($all, fn ($id) => self::kind($id) === $kind));
    }

    public static function has(string $id): bool
    {
        return self::find($id) !== null;
    }

    /** The adapter of a provider of any kind, or null. */
    public static function find(string $id): ?MoneyProvider
    {
        $class = config('money.providers', [])[$id] ?? null;

        return $class === null ? null : new $class;
    }

    /** The adapter of a provider that takes payments, or null. */
    public static function get(string $id): ?PaymentProvider
    {
        $p = self::find($id);

        return $p instanceof PaymentProvider ? $p : null;
    }

    /** The adapter of a provider the box reads, or null. */
    public static function reader(string $id): ?ReadProvider
    {
        $p = self::find($id);

        return $p instanceof ReadProvider ? $p : null;
    }

    public static function kind(string $id): ?string
    {
        return match (true) {
            self::get($id) !== null => self::RECEIVE,
            self::reader($id) !== null => self::READ,
            default => null,
        };
    }

    /** What a provider is for, in one line. */
    public static function does(string $id): string
    {
        $name = ['name' => self::find($id)?->name() ?? $id];

        return self::kind($id) === self::READ
            ? __('See the balances and the transactions of your account at :name. This box can only read them.', $name)
            : __('Take payments on the page of :name. The money goes to your own account there.', $name);
    }

    /**
     * What the pages need to draw the form of one provider, or null. No address the node calls is in it.
     * Lane R5: the wizard links to the provider's own dashboard (console) and help page, and names the
     * notice events the owner subscribes there (the same constants the notice handler reads).
     *
     * @return array{id: string, name: string, kind: string, recurring: bool, client_id: bool, server: bool, key_file: bool, signing: bool, notice_key: bool, modes: list<string>, owners: list<string>, console: string, help: string, events: list<string>}|null
     */
    public static function form(string $id): ?array
    {
        $p = self::find($id);
        if ($p === null) {
            return null;
        }
        $kind = (string) self::kind($id);

        return ['id' => $id, 'name' => $p->name(), 'kind' => $kind, 'recurring' => $p instanceof PaymentProvider && $p->recurring()]
            + $p->form() + ($kind === self::READ ? ['signing' => false] : []) + self::FORM;
    }

    /** @return list<array<string, mixed>> the forms of the providers that take payments, or of another kind */
    public static function forms(?string $kind = self::RECEIVE): array
    {
        return array_map(fn ($id) => (array) self::form($id), self::ids($kind));
    }

    /**
     * The boxes of the form, in the order the page shows them. The guide file names each one.
     *
     * @return list<string>
     */
    public static function fields(string $id): array
    {
        $f = self::form($id);

        return $f === null ? [] : array_keys(array_filter([
            'server' => $f['server'], 'client_id' => $f['client_id'], 'mode' => $f['modes'] !== [], 'key' => true, 'signing' => $f['signing'],
        ]));
    }

    /** May this kind of holder connect this provider? */
    public static function allows(string $id, string $ownerType): bool
    {
        return in_array($ownerType, self::form($id)['owners'] ?? [], true);
    }
}
