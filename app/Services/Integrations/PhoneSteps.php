<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\Node\BoxAddress;
use App\Services\Organizations\OrgAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1108. One connection step, opened on a phone by a code on the screen.
 *
 * A signed-in person asks for the step of one connection (start()). The answer is a link the screen
 * shows as a QR code. The link lasts LINK_MINUTES. Opening it shows who signs in and for what (waiting());
 * the person goes on there, and that works one time (enter()). Only the hash of the link is kept.
 * The phone that opens it is signed in as that person for this ONE step: the session carries the step
 * (SESSION), and Http\Middleware\KeepPhoneStep lets it reach the guide of that connection and nothing
 * else, for SESSION_MINUTES at most. The key is typed on the phone and goes to the vault by the form of
 * the guide. The screen asks state() and goes on by itself when the connection is saved.
 */
final class PhoneSteps
{
    public const TABLE = 'connection_phone_steps';

    /** The name of the step in the session of the phone. */
    public const SESSION = 'phone_step';

    public const LINK_MINUTES = 10;

    public const SESSION_MINUTES = 30;

    public function __construct(private readonly ConnectionList $list) {}

    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * A new link for one connection of one owner. An earlier link of the person for the same step ends.
     *
     * @return array{id: string, url: string, expires_in: int, note: ?string}|null null when the person may not set this connection up
     */
    public function start(User $by, string $ownerType, string $ownerId, string $service, ?Request $request = null): ?array
    {
        // A second account ("telegram.work") is the connection of its service.
        $service = (string) (ConnectionList::find($service)['id'] ?? '');
        if (! self::ready() || ! $this->list->may($by, $service, $ownerType, $ownerId) || in_array((string) $by->status, ['closed', 'deceased'], true)) {
            return null;
        }
        $uid = (string) $by->id;
        DB::table(self::TABLE)->where('user_id', $uid)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('service', $service)
            ->whereNull('opened_at')->delete();
        // The table keeps the last day only, and each write removes what is older, a bounded number at a time.
        $old = DB::table(self::TABLE)->where('user_id', $uid)->where('created_at', '<', now()->subDay())->limit(100)->pluck('id')->all();
        if ($old !== []) {
            DB::table(self::TABLE)->whereIn('id', $old)->delete();
        }
        $link = Str::random(48);
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'user_id' => $uid, 'link_hash' => hash('sha256', $link), 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'service' => $service,
            'expires_at' => now()->addMinutes(self::LINK_MINUTES), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'url' => BoxAddress::link('/phone-step/'.$link, $request), 'expires_in' => self::LINK_MINUTES * 60, 'note' => BoxAddress::note($request)];
    }

    /** The step of a link that still works, without using it. A reader ahead of the person (a link preview) changes nothing. */
    public function waiting(string $link): ?object
    {
        return self::ready() && preg_match('/^[A-Za-z0-9]{48}$/D', $link) === 1
            ? DB::table(self::TABLE)->where('link_hash', hash('sha256', $link))->whereNull('opened_at')->whereNull('closed_at')->where('expires_at', '>', now())->first()
            : null;
    }

    /**
     * The phone uses a link. It works one time: the row is claimed with a guarded update, so two
     * phones that open the same link at the same moment get one step. Null for a link that is unknown,
     * used, closed or too old.
     */
    public function enter(string $link): ?object
    {
        if (! self::ready() || preg_match('/^[A-Za-z0-9]{48}$/D', $link) !== 1) {
            return null;
        }
        $hash = hash('sha256', $link);
        $claimed = DB::table(self::TABLE)->where('link_hash', $hash)->whereNull('opened_at')->whereNull('closed_at')->where('expires_at', '>', now())
            ->update(['opened_at' => now(), 'updated_at' => now()]);

        return $claimed === 1 ? DB::table(self::TABLE)->where('link_hash', $hash)->first() : null;
    }

    /** What the session of the phone keeps of a step. No link and no key is in it. */
    public static function forSession(object $step): array
    {
        return ['id' => (string) $step->id, 'service' => (string) $step->service, 'owner_type' => (string) $step->owner_type, 'owner_id' => (string) $step->owner_id,
            'until' => now()->addMinutes(self::SESSION_MINUTES)->getTimestamp()];
    }

    /** The step of this session, or null when there is none or its time is over. */
    public static function ofSession(Request $request): ?array
    {
        $step = $request->hasSession() ? $request->session()->get(self::SESSION) : null;

        return is_array($step) && isset($step['id'], $step['service'], $step['owner_type'], $step['owner_id'], $step['until']) ? $step : null;
    }

    /** The page of the guide a step opens. */
    public static function page(array $step): string
    {
        return (string) (ConnectionList::href((string) $step['service'], (string) $step['owner_type'], (string) $step['owner_id']) ?? '/phone-step');
    }

    /**
     * May the session of a phone step send this request? It reaches the pages of the step itself, and
     * the guide of its one connection: the page, its lists, its save, its sign-in at the provider and its
     * test. It removes nothing and reads no stored key.
     */
    public static function allows(Request $request, array $step): bool
    {
        if ($request->is('phone-step', 'phone-step/*', 'logout', 'locale', 'help/setup/*')) {
            return true;
        }
        if ($request->isMethod('DELETE')) {
            return false;
        }
        // W-1120: the step "I have no account yet" keeps who gets the sign-up credit of this person. The page of the settings stays closed.
        if ($request->isMethod('PUT') && $request->is('settings/sign-up-credits/choice')) {
            return true;
        }
        $service = (string) $step['service'];
        $base = Integrations::base($service);
        if (in_array($service, PaymentProviders::IDS, true)) {
            return $request->is("connections/payments/$service/setup")
                || ($request->is("connections/payments/accounts/$service", "connections/payments/accounts/$service/check")
                    && $request->input('owner_type') === $step['owner_type'] && $request->input('owner_id') === $step['owner_id']);
        }
        if (isset(ConnectGuideDesk::MAILBOXES[$service])) {
            return $request->is("connections/setup/$service", "connections/setup/$service/*");
        }
        if ($step['owner_type'] === 'organization') {
            $org = (string) $step['owner_id'];

            // The guide of an organization is the page of the service with the organization named in the address.
            return $request->is("connections/services/$base/oauth/callback")
                || ($request->is("organizations/$org/accounts") && ($request->isMethodSafe() || $request->input('service') === $service))
                || ($request->is("organizations/$org/accounts/*") && self::accountIsOf($org, (string) $request->segment(4), $service))
                || ($request->is("connections/services/$service/setup") && $request->query('owner') === 'organization' && $request->query('id') === $org);
        }

        // The guide and what it calls: save, check, test, the sign-in at the provider. A guide may copy
        // the items one time (sync). Not the other acts of a connected service (run, start, stop).
        return $step['owner_type'] === 'user' && $request->query('owner') === null
            && $request->is("connections/services/$base", "connections/services/$base/setup", "connections/services/$base/setup/*",
                "connections/services/$base/oauth/*", "connections/services/$base/test", "connections/services/$base/uses", "connections/services/$base/sync",
                ...($base === 'home_assistant' ? ['connections/services/home_assistant/entities'] : []));
    }

    /** Is this an account of that service at the organization? The other accounts of the organization stay out of the step. */
    private static function accountIsOf(string $org, string $account, string $service): bool
    {
        $row = Str::isUuid($account) && Schema::hasTable('org_accounts')
            ? DB::table('org_accounts')->where('id', $account)->where('organization_id', $org)->whereNull('removed_at')->first() : null;

        return $row !== null && OrgAccounts::serviceOf($row) === $service;
    }

    /**
     * What the screen learns of a step it started: did the phone open it, is the connection saved, is
     * the step over (the link is too old, or the phone left or ran out of time with no connection). The row is read by its id and its person.
     *
     * @return array{opened: bool, connected: bool, expired: bool}|null
     */
    public function state(User $by, string $id): ?array
    {
        $row = self::ready() && Str::isUuid($id) ? DB::table(self::TABLE)->where('id', $id)->where('user_id', (string) $by->id)->first() : null;
        if ($row === null) {
            return null;
        }
        $connected = in_array((string) $row->service, $this->list->connected((string) $row->owner_type, (string) $row->owner_id), true);
        if ($connected && $row->closed_at === null) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['closed_at' => now(), 'updated_at' => now()]);
        }

        return ['opened' => $row->opened_at !== null, 'connected' => $connected,
            'expired' => ! $connected && ($row->closed_at !== null
                || now()->gte($row->opened_at === null ? $row->expires_at : \Illuminate\Support\Carbon::parse((string) $row->opened_at)->addMinutes(self::SESSION_MINUTES)))];
    }

    /** The phone leaves its step, or the screen takes the code away. A link not used yet stops working. */
    public function close(string $id, string $userId): void
    {
        if (self::ready() && Str::isUuid($id)) {
            DB::table(self::TABLE)->where('id', $id)->where('user_id', $userId)->whereNull('closed_at')->update(['closed_at' => now(), 'updated_at' => now()]);
        }
    }
}
