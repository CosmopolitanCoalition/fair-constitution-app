<?php

namespace App\Services\FirstStart;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Identity\OperatorIdentityService;
use App\Services\Node\FirstRun;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The one maker of the first person and owner of a box. Setup step S1.3 and the first-start
 * "Who" screen both call make().
 *
 * The owner is made once: a User with is_operator, the owner field (FirstRun::claimOwner, which
 * only the request that finds the field empty wins) and, for the password way, the operator
 * account. The language chosen earlier goes onto the person. Then the person is signed in.
 *
 * How the person signs in next time (SIGN_IN, in the order the screen offers them):
 *   passkey   the account is made with no usable password; the screen then adds a passkey
 *             through the existing passkey path (/connections/security/passkeys).
 *   pair      the account is made with no usable password; this device stays signed in, and
 *             any other screen signs in by pairing (/pair) and approval from this device.
 *   password  the last choice: email and password, as S1.3 always asked.
 * With no email typed, the account gets a placeholder address on the home network name space
 * (RFC 8375 home.arpa). It is never a .invalid address: those mark simulated people.
 */
class OwnerAccount
{
    public const SIGN_IN = ['passkey', 'pair', 'password'];

    /** The domain of a placeholder email. The person can set a real one later in Settings. */
    public const PLACEHOLDER_DOMAIN = 'box.home.arpa';

    public function __construct(private readonly FirstRun $firstRun) {}

    /** True while the box has no owner and no account at all. */
    public static function open(): bool
    {
        if (FirstRun::anyAccount()) {
            return false;
        }
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return $settings === null || $settings->first_run_owner_id === null;
    }

    /** True when the email is a placeholder made by make(). */
    public static function placeholderEmail(?string $email): bool
    {
        return $email !== null && str_ends_with(mb_strtolower($email), '@'.self::PLACEHOLDER_DOMAIN);
    }

    /**
     * Makes the owner and signs the person in. A second request gets 409.
     *
     * @param  array{name: string, sign_in?: string, email?: ?string, password?: ?string, timezone?: ?string}  $data
     */
    public function make(Request $request, array $data): User
    {
        if (! self::open()) {
            throw new HttpResponseException(response()->json(['error' => __('This node already has an owner.')], 409));
        }

        $way = in_array($data['sign_in'] ?? 'password', self::SIGN_IN, true) ? ($data['sign_in'] ?? 'password') : 'password';
        $email = trim((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        if ($way === 'password' && ($email === '' || strlen($password) < 8)) {
            throw new HttpResponseException(response()->json(['error' => __('Type an email and a password of 8 or more characters.')], 422));
        }
        if ($email === '') {
            $email = 'owner-'.Str::lower(Str::random(10)).'@'.self::PLACEHOLDER_DOMAIN;
        }
        // With no password chosen, the stored hash belongs to a random phrase nobody holds.
        $hash = Hash::make($way === 'password' ? $password : Str::random(64));

        InstanceSettings::current(); // the settings row exists before the owner field is written
        $language = $this->language($request);
        $timezone = trim((string) ($data['timezone'] ?? ''));

        $operatorAccount = null;
        try {
            $owner = DB::transaction(function () use ($data, $email, $hash, $way, $password, $language, $timezone, &$operatorAccount) {
                $owner = User::create([
                    'name' => trim((string) $data['name']),
                    'email' => $email,
                    'password' => $hash,
                    'terms_accepted_at' => now(),
                    'is_operator' => true,
                ]);
                // Two visitors can send this form at the same moment. Only one of them writes the owner field.
                if (! $this->firstRun->claimOwner((string) $owner->id)) {
                    throw new \DomainException('owner_taken');
                }
                if ($timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                    $owner->timezone = $timezone;
                }
                if ($language !== '') {
                    $owner->locale = $language;
                }
                $owner->save();
                // The password way also gets the operator account, the same as the founder of a community node.
                if ($way === 'password' && Schema::hasTable('operator_accounts')) {
                    $operatorAccount = app(OperatorIdentityService::class)->register($email, $password);
                }

                return $owner;
            });
        } catch (\DomainException) {
            throw new HttpResponseException(response()->json(['error' => __('This node already has an owner.')], 409));
        }

        // The pairing way keeps this device signed in, so it can approve other screens later.
        Auth::login($owner, $way === 'pair');
        if ($operatorAccount !== null) {
            Auth::guard('operator')->login($operatorAccount);
        }
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $request->setUserResolver(fn () => $owner);
        // The answers of the box run of the first start (look, sound, assistant, voice) become the owner's own.
        rescue(fn () => app(FirstStart::class)->adopt($owner), null, false);

        return $owner;
    }

    /** The language chosen at S1.1, else the session language, when the box supports it. */
    private function language(Request $request): string
    {
        $language = FirstRun::available() ? (string) (FirstRun::record(InstanceSettings::current())['language'] ?? '') : '';
        if ($language === '' && $request->hasSession()) {
            $language = (string) $request->session()->get('locale', '');
        }

        return in_array($language, \App\Http\Middleware\SetLocale::supported(), true) ? $language : '';
    }
}
