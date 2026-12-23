<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Auth\Concerns\CompletesSignIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Support\RegistrationGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sign in, register or link an account through an outside provider the node operator set up.
 *
 * - sign in: the outside account must already be linked to a person here.
 * - register: allowed when the provider permits it, the node's registration mode permits it, the
 *   visitor accepted the terms, and the provider states the email is verified.
 * - link: a signed-in person attaches the outside account to themselves.
 *
 * An outside account is never attached to an existing person by matching email. That person signs in
 * first and links it. This stops a takeover through a provider that reports someone else's address.
 */
class ExternalSignInController extends Controller
{
    use CompletesSignIn;

    /** The providers to show on the sign-in page, or on the register page when $forRegistration. */
    public static function offered(bool $forRegistration): array
    {
        if (! Schema::hasTable('signin_providers')) {
            return [];
        }

        return DB::table('signin_providers')->where('enabled', true)
            ->when($forRegistration, fn ($q) => $q->where('allow_registration', true))
            ->orderBy('name')->get(['slug', 'name'])->map(fn ($p) => (array) $p)->all();
    }

    public function redirect(Request $request, string $slug, OidcClient $oidc)
    {
        $provider = $this->provider($slug);
        $intent = $request->user() ? 'link' : ($request->query('intent') === 'register' ? 'register' : 'signin');
        if ($intent === 'register') {
            abort_unless($provider->allow_registration, 404);
            if (($refusal = RegistrationGate::refusal($request)) !== null) {
                return redirect('/login')->with('status', $refusal);
            }
            if (! $request->boolean('terms')) {
                return redirect('/register')->with('status', __('Confirm the terms to continue.'));
            }
        }
        $begin = $oidc->begin($provider, $this->callbackUrl($slug));
        if ($begin === null) {
            return $this->back($request, __('That sign-in service did not answer.'));
        }
        $request->session()->put('external_signin', [
            'slug' => $slug, 'intent' => $intent, 'state' => $begin['state'], 'nonce' => $begin['nonce'], 'verifier' => $begin['verifier'], 'at' => time(),
        ]);

        return redirect()->away($begin['url']);
    }

    public function callback(Request $request, string $slug, OidcClient $oidc, ConstitutionalEngine $engine)
    {
        $provider = $this->provider($slug);
        $flow = $request->session()->pull('external_signin');
        if (! is_array($flow) || $flow['slug'] !== $slug || time() - (int) $flow['at'] > 600
            || ! is_string($request->query('state')) || ! hash_equals((string) $flow['state'], (string) $request->query('state'))
            || ! is_string($request->query('code'))) {
            return $this->back($request, __('The sign-in did not complete. Try again.'));
        }
        $claims = $oidc->finish($provider, (string) $request->query('code'), $this->callbackUrl($slug), (string) $flow['verifier'], (string) $flow['nonce']);
        if ($claims === null) {
            return $this->back($request, __('The sign-in service did not confirm who you are.'));
        }
        $subject = mb_substr((string) $claims['sub'], 0, 255);
        $email = isset($claims['email']) && is_string($claims['email']) ? mb_strtolower(trim($claims['email'])) : null;
        $display = mb_substr((string) ($claims['name'] ?? $claims['preferred_username'] ?? $email ?? ''), 0, 255) ?: null;
        $identity = DB::table('user_identities')->where('provider_id', $provider->id)->where('subject', $subject)->first();

        // Link: a signed-in person attaches this outside account to themselves.
        if ($request->user()) {
            if ($identity && (string) $identity->user_id !== (string) $request->user()->id) {
                return redirect('/connections/security')->with('status', __('That outside account is linked to another person here.'));
            }
            if (! $identity) {
                $this->link((string) $request->user()->id, $provider, $subject, $email, $display);
            }

            return redirect('/connections/security')->with('status', __(':name is linked.', ['name' => $provider->name]));
        }

        if ($identity) {
            $user = User::query()->find($identity->user_id);
            if (! $user || in_array((string) $user->status, ['closed', 'deceased'], true)) {
                return redirect('/login')->with('status', __('That account is not available.'));
            }
            DB::table('user_identities')->where('id', $identity->id)->update(['last_used_at' => now(), 'updated_at' => now()]);

            return $this->completeSignIn($request, $user);
        }

        if ($flow['intent'] !== 'register' || ! $provider->allow_registration) {
            return redirect('/login')->with('status', __('No account here is linked to that sign-in. Sign in with your password and link it under Connections, or register.'));
        }
        if (($refusal = RegistrationGate::refusal($request)) !== null) {
            return redirect('/login')->with('status', $refusal);
        }
        if ($email === null || ($claims['email_verified'] ?? null) === false || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect('/register')->with('status', __('That service did not give a verified email. Register with an email and password, then link it.'));
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            return redirect('/login')->with('status', __('An account with that email exists. Sign in with your password and link this service under Connections.'));
        }

        // The same filing as the register form (F-IND-001). The password is random: the person signs in
        // through the provider, and can set a password later.
        $result = $engine->file('F-IND-001', null, [
            'name' => $display ?? Str::before($email, '@'), 'email' => $email, 'password_hash' => Hash::make(Str::random(48)),
            'terms' => true, 'languages' => ['en'], 'timezone' => 'UTC',
        ]);
        $user = User::query()->findOrFail($result->recorded['user_id']);
        $this->link((string) $user->id, $provider, $subject, $email, $display);

        return $this->openSession($request, $user, false)->with('status', __('Account created through :name.', ['name' => $provider->name]));
    }

    private function link(string $userId, object $provider, string $subject, ?string $email, ?string $display): void
    {
        DB::table('user_identities')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'provider_id' => $provider->id, 'subject' => $subject,
            'email' => $email, 'display' => $display, 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function provider(string $slug): object
    {
        $p = DB::table('signin_providers')->where('slug', $slug)->where('enabled', true)->first();
        abort_unless($p, 404);

        return $p;
    }

    private function callbackUrl(string $slug): string
    {
        return url('/auth/'.$slug.'/callback');
    }

    private function back(Request $request, string $message)
    {
        return redirect($request->user() ? '/connections/security' : '/login')->with('status', $message);
    }
}
