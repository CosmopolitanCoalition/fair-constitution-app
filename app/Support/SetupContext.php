<?php

namespace App\Support;

use App\Models\User;
use App\Services\Satellite\NodeKind;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V1 (W-0766): the context the setup flow reads.
 *
 * The same keys everywhere (PHP, the page prop setup.context, resources/js/lib/setupFlow.js):
 *   variant    one of VARIANTS
 *   box_kind   'full' or 'satellite'
 *   light      true on a light install
 *   online     false on a box with no internet
 *   secure     true when the page is at a secure address
 *   model_key  true when an assistant model key exists
 *   device     one of DEVICES, or null (any)
 *   role       'owner', 'head', 'person', 'child', 'house_guest' or 'guest'
 *   operator   true for the box owner signed in fully
 *   rehearsal  true in the rehearsal
 *   shown      the step ids a household head switched on for a child (S9.5); [] when none
 * A step page reads these facts from its props only, never from the browser (W-0768).
 */
final class SetupContext
{
    public const VARIANTS = [
        'owner_full', 'satellite', 'light', 'large_host', 'offline', 'invited', 'household_adult',
        'child', 'house_guest', 'org_member', 'resident_public', 'call_guest', 'other_box',
    ];

    public const DEVICES = ['phone', 'tablet', 'desktop', 'tv', 'car'];

    public const ROLES = ['owner', 'head', 'person', 'child', 'house_guest', 'guest'];

    /** What each variant changes from the defaults. The same table as in setupFlow.js. */
    private const VARIANT_CONTEXT = [
        'owner_full' => ['role' => 'owner'],
        'satellite' => ['role' => 'owner', 'box_kind' => 'satellite'],
        'light' => ['role' => 'owner', 'light' => true],
        'large_host' => ['role' => 'owner'],
        'offline' => ['role' => 'owner', 'online' => false],
        'invited' => ['role' => 'head'],
        'household_adult' => ['role' => 'person'],
        'child' => ['role' => 'child'],
        'house_guest' => ['role' => 'house_guest'],
        'org_member' => ['role' => 'head'],
        'resident_public' => ['role' => 'head'],
        'call_guest' => ['role' => 'guest'],
        'other_box' => ['role' => 'head'],
    ];

    /** The hosts that count as a secure address for the browser. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /** The context of a variant. An unknown variant gives the first owner on a full box. */
    public static function forVariant(string $variant): array
    {
        $name = array_key_exists($variant, self::VARIANT_CONTEXT) ? $variant : 'owner_full';
        $ctx = array_merge([
            'variant' => $name,
            'box_kind' => NodeKind::FULL,
            'light' => false,
            'online' => true,
            'secure' => false,
            'model_key' => false,
            'device' => null,
            'role' => 'owner',
            'operator' => false,
            'rehearsal' => false,
            'shown' => [],
        ], self::VARIANT_CONTEXT[$name]);
        $ctx['operator'] = $ctx['role'] === 'owner';

        return $ctx;
    }

    /** The real context of a request on this box. */
    public static function real(Request $request): array
    {
        $boxKind = NodeKind::current();
        $light = LightInstall::lightProfile();
        $operator = DisplaySession::operator($request);
        if ($operator || ! self::anyUser()) {
            $role = 'owner';
        } elseif ($request->user() !== null) {
            $role = self::householdRole((string) $request->user()->id);
        } else {
            $role = 'guest';
        }
        $variant = match (true) {
            $role === 'owner' && $boxKind === NodeKind::SATELLITE => 'satellite',
            $role === 'owner' && $light => 'light',
            $role === 'owner' => 'owner_full',
            $role === 'guest' => 'call_guest',
            $role === 'person' => 'household_adult',
            $role === 'child' => 'child',
            $role === 'house_guest' => 'house_guest',
            default => 'invited',
        };

        return [
            'variant' => $variant,
            'box_kind' => $boxKind,
            'light' => $light,
            'online' => true,
            'secure' => self::secure($request),
            'model_key' => false,
            'device' => null,
            'role' => $role,
            'operator' => $operator,
            'rehearsal' => false,
            'shown' => $role === 'child' && $request->user() !== null ? self::shownFor((string) $request->user()->id) : [],
        ];
    }

    /**
     * S9.5: the steps the heads of this person's households switched on for a child. Only the
     * households that are not deleted, where the person is an active child, count. When the table cannot be read the
     * answer is none, so the defaults of the step list hold.
     *
     * @return list<string>
     */
    public static function shownFor(string $userId): array
    {
        try {
            if (! Schema::hasTable('household_setup_shown') || ! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
                return [];
            }

            // A deleted household switches nothing on.
            return DB::table('household_setup_shown as s')
                ->join('household_members as m', 'm.household_id', '=', 's.household_id')
                ->join('households as h', 'h.id', '=', 's.household_id')->whereNull('h.deleted_at')
                ->where('m.user_id', $userId)->where('m.status', 'active')->where('m.role', 'child')
                ->distinct()->orderBy('s.step_id')->pluck('s.step_id')->map(fn ($v) => (string) $v)->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * W-0789: the context of a household person record with no account. The record role gives the
     * setup role: child gives 'child', guest gives 'house_guest', adult gives 'person'. A child
     * record reads the steps its head switched on for the household.
     */
    public static function forRecord(string $recordRole, ?string $householdId = null): array
    {
        $variant = match ($recordRole) {
            'child' => 'child',
            'guest' => 'house_guest',
            default => 'household_adult',
        };
        $ctx = self::forVariant($variant);
        if ($ctx['role'] === 'child' && $householdId !== null) {
            try {
                $ctx['shown'] = Schema::hasTable('household_setup_shown')
                    ? DB::table('household_setup_shown')->where('household_id', $householdId)->orderBy('step_id')->pluck('step_id')->map(fn ($v) => (string) $v)->values()->all()
                    : [];
            } catch (\Throwable) {
                $ctx['shown'] = [];
            }
        }

        return $ctx;
    }

    /**
     * The rehearsal context from the query: variant, device, secure, model, online.
     * secure, model and online read '1' or '0'. Values that are not known are left at the variant.
     */
    public static function rehearsal(Request $request): array
    {
        $ctx = self::forVariant((string) $request->query('variant', 'owner_full'));
        $device = (string) $request->query('device', '');
        if (in_array($device, self::DEVICES, true)) {
            $ctx['device'] = $device;
        }
        foreach (['secure' => 'secure', 'model' => 'model_key', 'online' => 'online'] as $query => $key) {
            $value = $request->query($query);
            if (in_array($value, ['1', '0', 'true', 'false'], true)) {
                $ctx[$key] = in_array($value, ['1', 'true'], true);
            }
        }
        $ctx['rehearsal'] = true;

        return $ctx;
    }

    /** True when the request is https, or its host is this machine (the browser treats both as secure). */
    public static function secure(Request $request): bool
    {
        return $request->isSecure() || in_array(strtolower($request->getHost()), self::LOCAL_HOSTS, true);
    }

    /**
     * The setup role of a signed-in person who is not the box owner, from the household roles
     * (App\Services\Household\Households::ROLES). Every person is the head of a household of
     * one until they join another (S9.2): no active membership, or a head membership, gives
     * 'head'. Otherwise an adult membership gives 'person', a child membership 'child', and a
     * guest membership only 'house_guest'. When the table cannot be read the answer is 'head'.
     */
    public static function householdRole(string $userId): string
    {
        try {
            if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
                return 'head';
            }
            $roles = DB::table('household_members as m')
                ->join('households as h', 'h.id', '=', 'm.household_id')
                ->whereNull('h.deleted_at')
                ->where('m.user_id', $userId)
                ->where('m.status', 'active')
                ->distinct()
                ->pluck('m.role')
                ->map(fn ($r) => (string) $r)
                ->all();
        } catch (\Throwable) {
            return 'head';
        }

        return match (true) {
            $roles === [] || in_array('head', $roles, true) => 'head',
            in_array('adult', $roles, true) => 'person',
            in_array('child', $roles, true) => 'child',
            in_array('guest', $roles, true) => 'house_guest',
            default => 'head',
        };
    }

    private static function anyUser(): bool
    {
        try {
            return Schema::hasTable('users') && User::query()->exists();
        } catch (\Throwable) {
            return true; // when the table cannot be read, nobody is the owner by default
        }
    }
}
