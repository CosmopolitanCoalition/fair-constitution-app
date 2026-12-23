<?php

namespace App\Services\Setup\Steps;

use App\Jobs\Node\TellPeersNewAddressJob;
use App\Models\User;
use App\Services\Node\PublicAccess;
use App\Services\Node\SelfAddress;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S5.1 (W-0781): reach from outside the home. Box step, asked of the owner.
 *
 * 'Should phones and other boxes reach this box away from home?' Not now (the default), a
 * Cloudflare Tunnel, a relay through a linked box, or the owner's own address. The page is the
 * reach page (Node/Reach) with the part 'reach'. A saved address becomes the address this box
 * states (SelfAddress::saved comes first), so invite links and QR codes use it.
 * Starting the tunnel program needs the host program runner (S0.1); this step saves the address
 * and the token only.
 */
class S5_1 extends ConnectStepPage
{
    /** The choices of the page. 'later' saves nothing. */
    public const CHOICES = ['later', 'tunnel', 'relay', 'address'];

    /** What needs a secure address, in the order the page lists them. */
    public const NEEDS = ['install', 'notifications', 'passkeys', 'outside_sign_in', 'texts_calls', 'guest_camera'];

    public function component(): string
    {
        return 'Node/Reach';
    }

    public function part(): string
    {
        return 'reach';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->owner($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $access = app(PublicAccess::class);

        return $access->state(true) + [
            'stated_address' => SelfAddress::url(),
            'part' => 'reach',
            'choices' => self::CHOICES,
            'needs' => self::NEEDS,
            'secure' => (bool) ($ctx['secure'] ?? false),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'ready' => true, 'can_manage' => true, 'method' => 'tunnel', 'host' => null, 'token_stored' => false, 'last_check' => null,
            'service_url' => PublicAccess::SERVICE_URL, 'check_path' => PublicAccess::CHECK_PATH, 'token_file' => 'storage/'.PublicAccess::TOKEN_FILE,
            'commands' => PublicAccess::COMMANDS, 'stated_address' => null,
            'tunnel' => ['state' => 'unknown', 'waiting' => null, 'silent' => false, 'lines' => [], 'reported_at' => null],
            'part' => 'reach', 'choices' => self::CHOICES, 'needs' => self::NEEDS, 'secure' => (bool) ($ctx['secure'] ?? false),
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'choice' => ['required', 'string', Rule::in(self::CHOICES)],
            'host' => ['nullable', 'required_unless:choice,later', 'string', 'max:300'],
            'token' => ['nullable', 'string', 'max:6000'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $choice = (string) $data['choice'];
        if ($choice === 'later') {
            return ['next' => null, 'summary' => __('Not now'), 'reload' => false];
        }
        $access = app(PublicAccess::class);
        if (! $access->ready()) {
            throw new HttpResponseException(response()->json(['error' => __('This box cannot store the address yet. Run the database update first.')], 422));
        }
        $before = SelfAddress::url();
        $access->save((string) $request->user()->id, ['method' => $choice, 'host' => (string) $data['host'], 'token' => $data['token'] ?? null]);
        if (SelfAddress::url() !== $before) {
            rescue(fn () => TellPeersNewAddressJob::dispatch(), null, false);
        }

        return ['next' => null, 'summary' => (string) PublicAccess::host((string) $data['host']), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        // No address: 'Not now' is a lawful answer, so the stored row decides.
        return SelfAddress::saved() !== null ? 'done' : null;
    }
}
