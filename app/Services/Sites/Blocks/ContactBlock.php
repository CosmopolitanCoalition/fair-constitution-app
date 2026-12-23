<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SafeLink;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;

/**
 * Lane sites (W-0748): one contact line the owner writes: an email address, a phone number, a web
 * address or plain words. Only what the owner types here is shown. No address of an account is read.
 */
class ContactBlock extends BaseBlock
{
    public const KINDS = ['email', 'phone', 'web', 'text'];

    public function kind(): string
    {
        return 'contact';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $kind = in_array($input['type'] ?? null, self::KINDS, true) ? (string) $input['type'] : 'text';
        $label = $this->line($input, 'label', 60);
        $value = $this->line($input, 'value', 200, __('Write the contact details.'));
        if ($kind === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new SiteRefused(__('Write a whole email address.'));
        }
        if ($kind === 'phone' && preg_match('/^[0-9+() .\/-]{3,40}$/', $value) !== 1) {
            throw new SiteRefused(__('Write the phone number with digits, spaces and the plus sign only.'));
        }
        if ($kind === 'web') {
            $href = SafeLink::clean($value);
            if ($href === null || ! SafeLink::external($href)) {
                throw new SiteRefused(__('A web address must start with https:// or http://.'));
            }
            $value = $href;
        }

        return ['type' => $kind, 'label' => $label, 'value' => $value];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $kind = (string) ($data['type'] ?? 'text');
        $value = (string) ($data['value'] ?? '');
        if ($value === '') {
            return null;
        }
        $href = match ($kind) {
            'email' => SafeLink::clean('mailto:'.$value),
            'web' => SafeLink::clean($value),
            default => null,
        };

        return ['label' => (string) ($data['label'] ?? ''), 'value' => $value, 'href' => $href, 'external' => $href !== null && SafeLink::external($href)];
    }
}
