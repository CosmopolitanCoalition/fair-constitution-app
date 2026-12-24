<?php

namespace App\Services\Import\Kinds;

use App\Http\Controllers\Personal\Api\CrmApiController;
use App\Models\User;
use App\Services\Dav\DavText;
use App\Services\Dav\VCard;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use App\Services\Import\StoreCall;

/**
 * Lane import-tools (W-0665). Contacts from vCard files (.vcf, .vcard). One file may hold many cards.
 *
 * Each card is read by the vCard reader of the phone sync (App\Services\Dav\VCard), so the node
 * keeps the same fields as for a card a phone sends: name, organization, one email address, one
 * phone number and the categories as tags. A card with no UID gets one made from its text, as the
 * reader needs one. vCard 3.0 and 4.0 are read. The card is saved through the contacts store
 * (CrmApiController::store), so its checks and its change-feed row apply.
 */
class ContactsImporter implements FileImporter
{
    public function kind(): string
    {
        return 'contacts';
    }

    public function endings(): array
    {
        return ['vcf', 'vcard'];
    }

    public function maxBytes(): int
    {
        return 20971520;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        $n = 0;
        foreach (Blocks::of($text, 'VCARD') as $block) {
            $n++;
            $parsed = DavText::parse($block);
            if (! $parsed['ok'] || count($parsed['items']) !== 1) {
                $ctx->refuse(__(':rel card :count: :error', ['rel' => $rel, 'count' => $n, 'error' => $parsed['error'] ?? __('the card cannot be read.')]));

                continue;
            }
            $card = $parsed['items'][0];
            if (DavText::first($card, 'UID') === null) {
                $card['items'][] = DavText::prop('UID', 'import-'.substr(hash('sha256', DavText::write($card)), 0, 40));
            }
            $one = DavText::write($card);
            $label = __(':file card :number', ['file' => $rel, 'number' => $n]);
            $read = VCard::read($one);
            if (! $read['ok']) {
                $ctx->refuse($label.': '.$read['error']);

                continue;
            }
            $f = $read['fields'];
            $ctx->item(LocalSource::key($rel, $one), $label, function () use ($user, $f) {
                $data = array_filter(['name' => $f['name'], 'organization' => $f['organization'], 'email' => $f['email'], 'phone' => $f['phone']], fn ($v) => $v !== null && $v !== '');
                if ($f['tags'] !== []) {
                    $data['tags'] = $f['tags'];
                }
                $answer = StoreCall::as($user, $data, fn ($r) => app(CrmApiController::class)->store($r));
                if (is_string($answer)) {
                    return $answer;
                }
                $id = StoreCall::idOf($answer);

                return $id === null ? __('The card was not saved.') : ['id' => $id];
            });
        }

        return $n === 0 ? __('the file holds no contact card.') : null;
    }
}
