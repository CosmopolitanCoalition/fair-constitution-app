<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Payments\Providers\MoneyRule;
use App\Services\Sharing\Audience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane pay-connections (W-0750): the payment handles an owner shows, and who sees them.
 *
 * A handle is display text and, for some kinds, a checked https link. The node never calls it.
 * A person's handle is an item of the audience rules (Audience, kind "payment_handle"): only the
 * person sees it until they open it to a ring. A handle of a household, an organization or the
 * community has one of three audiences: everyone (public), the members, or the people who manage it.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says why not.
 */
class PaymentHandles
{
    public const KINDS = ['payment_link', 'zelle', 'cash_app', 'paypal_me', 'venmo', 'bank_note', 'crypto'];

    /** The audiences of a handle that a household, an organization or the community owns. */
    public const HOLDER_AUDIENCES = ['public', 'members', 'managers'];

    /** The first audience of a person's handle. Later changes use the "Who can see this" control. */
    public const PERSON_START = ['private', 'community', 'public'];

    /** The audience kind of a person's handle in the audience rules. */
    public const AUDIENCE_KIND = 'payment_handle';

    /** The most handles one holder keeps. Every read of a holder's handles is bounded by this. */
    public const PER_HOLDER = 20;

    public function __construct(
        private readonly AssetOwners $owners,
        private readonly Audience $audience,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('payment_handles');
    }

    /**
     * The text and the link of a handle of this kind, or a sentence that says what is wrong.
     *
     * @return array{text: string, url: ?string}|string
     */
    public static function clean(string $kind, string $value): array|string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        switch ($kind) {
            case 'payment_link':
                return self::httpsLink($value) ?? __('A payment link is a full address that starts with https://.');
            case 'zelle':
                if (filter_var($value, FILTER_VALIDATE_EMAIL) && mb_strlen($value) <= 120) {
                    return ['text' => $value, 'url' => null];
                }

                return preg_match('/^\+?[0-9 ().-]{7,20}$/', $value) ? ['text' => $value, 'url' => null] : __('Enter the email address or the phone number you use with Zelle.');
            case 'cash_app':
                return preg_match('/^\$?([A-Za-z][A-Za-z0-9_-]{0,19})$/', $value, $m)
                    ? ['text' => '$'.$m[1], 'url' => 'https://cash.app/$'.$m[1]] : __('A Cash App tag is a letter followed by up to 19 letters or digits.');
            case 'paypal_me':
                return preg_match('#^(?:https://)?(?:www\.)?(?:paypal\.me/)?([A-Za-z0-9]{1,20})/?$#i', $value, $m)
                    ? ['text' => 'paypal.me/'.$m[1], 'url' => 'https://paypal.me/'.$m[1]] : __('Enter your PayPal.me name or your paypal.me link.');
            case 'venmo':
                return preg_match('/^@?([A-Za-z0-9_-]{5,30})$/', $value, $m)
                    ? ['text' => '@'.$m[1], 'url' => 'https://venmo.com/u/'.$m[1]] : __('A Venmo name is 5 to 30 letters, digits, dashes or underscores.');
            case 'bank_note':
                return $value !== '' && mb_strlen($value) <= 300 ? ['text' => $value, 'url' => null] : __('Write the bank transfer note in 300 characters or fewer.');
            case 'crypto':
                // W-1117: the public address of a wallet. Display text only: no link, and the box never uses it.
                if (CryptoAddress::isSecret($value) || MoneyRule::secretNotWanted([$value]) !== null) {
                    return __('This looks like the secret of a wallet. Nothing was saved. Never give it to an app or to a person: whoever has it can take the money.');
                }
                $a = CryptoAddress::read($value);

                return $a !== null ? ['text' => $a['coin'].': '.$a['address'], 'url' => null]
                    : __('This is not a complete address of Bitcoin, Litecoin, Dogecoin, Ethereum, Monero or Solana. Copy it again from your wallet.');
        }

        return __('That kind of handle is not known.');
    }

    /** An https address with a host and no user name or password in it, or null. */
    public static function httpsLink(string $value): ?array
    {
        if (mb_strlen($value) > 300 || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }
        $p = parse_url($value);
        if (! is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }

        return ['text' => $value, 'url' => $value];
    }

    /** Add a handle for a holder this person manages. */
    public function add(User $by, string $ownerType, string $ownerId, string $kind, string $label, string $value, string $audience): ?string
    {
        if (! $this->ready()) {
            return __('Payment handles are not set up on this box yet.');
        }
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return __('You do not manage that holder.');
        }
        if (! in_array($kind, self::KINDS, true)) {
            return __('That kind of handle is not known.');
        }
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 60) {
            return __('Give the handle a name of 60 characters or fewer.');
        }
        $clean = self::clean($kind, $value);
        if (is_string($clean)) {
            return $clean;
        }
        $person = $ownerType === 'user';
        if (! in_array($audience, $person ? self::PERSON_START : self::HOLDER_AUDIENCES, true)) {
            return __('Choose who sees the handle.');
        }
        $count = DB::table('payment_handles')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->whereNull('deleted_at')->count();
        if ($count >= self::PER_HOLDER) {
            return __('Remove a handle before you add another one.');
        }
        $id = (string) Str::uuid();
        DB::table('payment_handles')->insert([
            'id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'user_id' => $person ? $ownerId : null,
            'kind' => $kind, 'label' => $label, 'text' => $clean['text'], 'url' => $clean['url'],
            'audience' => $person ? 'rings' : $audience, 'position' => $count, 'created_by' => (string) $by->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($person && $audience !== 'private') {
            $problem = $this->audience->set($ownerId, self::AUDIENCE_KIND, $id, [['ring' => $audience]]);
            if ($problem !== null) {
                // The audience could not be set, so the handle is not kept.
                DB::table('payment_handles')->where('id', $id)->delete();

                return $problem;
            }
        }

        return null;
    }

    /** Change the audience of a handle of a household, an organization or the community. */
    public function setAudience(User $by, string $id, string $audience): ?string
    {
        $row = $this->managed($by, $id);
        if ($row === null) {
            return __('That handle was not found.');
        }
        if ($row->owner_type === 'user') {
            return __('Use "Who can see this" to change who sees your own handle.');
        }
        if (! in_array($audience, self::HOLDER_AUDIENCES, true)) {
            return __('Choose who sees the handle.');
        }
        DB::table('payment_handles')->where('id', $id)->update(['audience' => $audience, 'updated_at' => now()]);

        return null;
    }

    public function remove(User $by, string $id): ?string
    {
        $row = $this->managed($by, $id);
        if ($row === null) {
            return __('That handle was not found.');
        }
        DB::table('payment_handles')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->audience->forget(self::AUDIENCE_KIND, $id);

        return null;
    }

    /**
     * Every handle of a holder, for the people who manage it.
     *
     * @return list<array<string, mixed>>
     */
    public function forOwner(string $ownerType, string $ownerId): array
    {
        return array_map(fn ($h) => [
            'id' => (string) $h->id, 'kind' => (string) $h->kind, 'label' => (string) $h->label, 'text' => (string) $h->text,
            'url' => $h->url !== null ? (string) $h->url : null, 'audience' => (string) $h->audience,
        ], $this->rows($ownerType, $ownerId));
    }

    /**
     * The handles of a holder that this viewer may see. A null viewer is a visitor who is not signed in.
     * No id is given out: a visitor gets the kind, the name, the text and the link only.
     *
     * @return list<array{kind: string, label: string, text: string, url: ?string}>
     */
    public function visibleTo(?User $viewer, string $ownerType, string $ownerId): array
    {
        if (! $this->ready() || ! in_array($ownerType, AssetOwners::TYPES, true) || $ownerId === '' || mb_strlen($ownerId) > 64) {
            return [];
        }
        $out = [];
        foreach ($this->rows($ownerType, $ownerId) as $h) {
            if ($this->sees($viewer, $h)) {
                $out[] = ['kind' => (string) $h->kind, 'label' => (string) $h->label, 'text' => (string) $h->text, 'url' => $h->url !== null ? (string) $h->url : null];
            }
        }

        return $out;
    }

    /** May this viewer see this one handle right now? */
    private function sees(?User $viewer, object $h): bool
    {
        $type = (string) $h->owner_type;
        $owner = (string) $h->owner_id;
        if ($type === 'user') {
            if ($viewer !== null && (string) $viewer->id === $owner) {
                return true;
            }

            return $this->audience->may($viewer?->id !== null ? (string) $viewer->id : null, self::AUDIENCE_KIND, (string) $h->id);
        }

        return match ((string) $h->audience) {
            'public' => true,
            'members' => $viewer !== null && ($this->owners->manages($viewer, $type, $owner, 'spending') || $this->owners->belongs($viewer, $type, $owner)),
            'managers' => $viewer !== null && $this->owners->manages($viewer, $type, $owner, 'spending'),
            default => false,
        };
    }

    /** @return list<object> */
    private function rows(string $ownerType, string $ownerId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('payment_handles')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('created_at')->limit(self::PER_HOLDER)->get()->all();
    }

    private function managed(User $by, string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }
        $row = DB::table('payment_handles')->where('id', $id)->whereNull('deleted_at')->first();

        return $row !== null && $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id, 'spending') ? $row : null;
    }
}
