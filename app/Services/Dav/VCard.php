<?php

namespace App\Services\Dav;

use App\Http\Controllers\Personal\Api\CrmApiController;
use Carbon\CarbonImmutable;

/**
 * Lane dav-sync (W-0680): one contact card as vCard text (version 3.0 or 4.0), both ways.
 *
 * read() turns the card a phone app sent into the fields the node's contacts store: name,
 * organization, email, phone and tags. It checks the shape first: one VCARD of version 3.0 or 4.0.
 * Every other line of the card (a second phone, an address, a birthday, a photo) is kept in the
 * stored text and goes back to the phone unchanged.
 *
 * render() writes a card back the same way ICalendar does: the kept text as it came when nothing
 * changed in the app, or the node's values written over the fields it stores.
 */
final class VCard
{
    /** The most bytes one card may hold. A card can carry a small photo. */
    public const MAX_BYTES = 1048576;

    public const NO_NAME = '(no name)';

    /**
     * @return array{ok: bool, error: ?string, fields?: array<string, mixed>, uid?: string}
     */
    public static function read(string $text): array
    {
        if (strlen($text) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => __('The card is too large.')];
        }
        $parsed = DavText::parse($text);
        if (! $parsed['ok']) {
            return ['ok' => false, 'error' => $parsed['error']];
        }
        if (count($parsed['items']) !== 1 || $parsed['items'][0]['name'] !== 'VCARD') {
            return ['ok' => false, 'error' => __('The text must hold one contact card.')];
        }
        $card = $parsed['items'][0];
        foreach ($card['items'] as $item) {
            if ($item['type'] === 'comp') {
                return ['ok' => false, 'error' => __('The card nests parts the box does not read.')];
            }
        }
        $version = trim((string) (DavText::first($card, 'VERSION')['value'] ?? ''));
        if (! in_array($version, ['3.0', '4.0'], true)) {
            return ['ok' => false, 'error' => __('The box reads vCard 3.0 and 4.0 cards.')];
        }
        $uid = trim((string) (DavText::first($card, 'UID')['value'] ?? ''));
        if ($uid === '' || strlen($uid) > 255) {
            return ['ok' => false, 'error' => __('The card has no UID.')];
        }

        return ['ok' => true, 'error' => null, 'fields' => self::fieldsOf($card), 'uid' => $uid];
    }

    /** @param  object  $contact  a crm_contacts row */
    public static function render(object $contact, ?string $raw, bool $current, string $uid): string
    {
        if ($raw !== null && $current) {
            return $raw;
        }
        $mine = self::columns($contact);
        if ($raw !== null) {
            $parsed = DavText::parse($raw);
            if ($parsed['ok'] && count($parsed['items']) === 1 && $parsed['items'][0]['name'] === 'VCARD') {
                $card = self::apply($parsed['items'][0], $mine, self::fieldsOf($parsed['items'][0]));
                $card = DavText::replace($card, 'REV', [DavText::prop('REV', self::rev($contact->updated_at ?? null))]);

                return DavText::write($card);
            }
        }
        $card = ['type' => 'comp', 'name' => 'VCARD', 'items' => [
            DavText::prop('VERSION', '3.0'),
            DavText::prop('PRODID', '-//CGA//Node contacts//EN'),
            DavText::prop('UID', $uid),
        ]];
        $card = self::apply($card, $mine, null);
        $card['items'][] = DavText::prop('REV', self::rev($contact->updated_at ?? null));

        return DavText::write($card);
    }

    /**
     * The contact's stored values in the shape read() gives.
     *
     * @return array<string, mixed>
     */
    public static function columns(object $contact): array
    {
        $tags = is_string($contact->tags ?? null) ? json_decode($contact->tags, true) : ($contact->tags ?? null);

        return [
            'name' => (string) $contact->name,
            'organization' => self::orNull($contact->organization ?? null),
            'email' => self::orNull($contact->email ?? null),
            'phone' => self::orNull($contact->phone ?? null),
            'tags' => is_array($tags) ? array_values(array_map('strval', $tags)) : [],
        ];
    }

    /** A hash of the stored values. It changes whenever the app changes the card. */
    public static function stampOf(object $contact): string
    {
        return sha1(json_encode(self::columns($contact)) ?: '');
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function fieldsOf(array $card): array
    {
        $name = trim(DavText::unescape((string) (DavText::first($card, 'FN')['value'] ?? '')));
        if ($name === '' && ($n = DavText::first($card, 'N')) !== null) {
            $parts = array_map(fn ($p) => trim(DavText::unescape($p)), DavText::split((string) $n['value'], ';'));
            // N is family;given;additional;prefix;suffix. The name is read as "given additional family".
            $name = trim(implode(' ', array_filter([$parts[3] ?? '', $parts[1] ?? '', $parts[2] ?? '', $parts[0] ?? '', $parts[4] ?? ''], fn ($p) => $p !== '')));
        }
        $org = DavText::first($card, 'ORG');
        $organization = $org === null ? null : trim(DavText::unescape(DavText::split((string) $org['value'], ';')[0]));
        $email = DavText::first($card, 'EMAIL');
        $email = $email === null ? null : trim(DavText::unescape((string) $email['value']));
        if ($email !== null && preg_match('/^mailto:(.+)$/i', $email, $m)) {
            $email = $m[1];
        }
        $phone = DavText::first($card, 'TEL');
        $phone = $phone === null ? null : trim(preg_replace('/^tel:/i', '', DavText::unescape((string) $phone['value'])) ?? '');
        $tags = [];
        foreach (DavText::props($card, 'CATEGORIES') as $c) {
            foreach (DavText::split((string) $c['value'], ',') as $t) {
                $t = trim(DavText::unescape($t));
                if ($t !== '' && ! in_array($t, $tags, true)) {
                    $tags[] = mb_substr($t, 0, 40);
                }
            }
        }

        return [
            'name' => mb_substr($name !== '' ? $name : \App\Support\Words::of(self::NO_NAME), 0, 160),
            'organization' => self::orNull($organization === null ? null : mb_substr($organization, 0, 160)),
            // The node keeps one email address that is valid. Any other stays in the kept card.
            'email' => $email !== null && strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            // The node keeps one phone number as + and digits, the way the app writes it.
            'phone' => $phone !== null && preg_match('/\d/', $phone) && strlen($phone) <= 40 ? CrmApiController::phone($phone) : null,
            'tags' => array_slice($tags, 0, 20),
        ];
    }

    // ── Writing ──────────────────────────────────────────────────────────────────────────────

    /** Sets each stored field on the card, where it differs from what the card already says. */
    private static function apply(array $card, array $mine, ?array $theirs): array
    {
        $differs = fn (string $k) => $theirs === null || $theirs[$k] !== $mine[$k];
        if ($differs('name')) {
            $card = DavText::replace($card, 'FN', [DavText::prop('FN', DavText::escape($mine['name']))]);
            $card = DavText::replace($card, 'N', [DavText::prop('N', self::nameParts($mine['name']))]);
        }
        if ($differs('organization')) {
            $card = DavText::replace($card, 'ORG', $mine['organization'] === null ? [] : [DavText::prop('ORG', DavText::escape($mine['organization']))]);
        }
        if ($differs('email')) {
            if ($theirs !== null && $theirs['email'] !== null) {
                $card = DavText::dropFirst($card, 'EMAIL');
            }
            if ($mine['email'] !== null) {
                $card = DavText::prepend($card, 'EMAIL', DavText::prop('EMAIL', DavText::escape($mine['email']), ['TYPE' => ['INTERNET']]));
            }
        }
        if ($differs('phone')) {
            if ($theirs !== null && $theirs['phone'] !== null) {
                $card = DavText::dropFirst($card, 'TEL');
            }
            if ($mine['phone'] !== null) {
                $card = DavText::prepend($card, 'TEL', DavText::prop('TEL', DavText::escape($mine['phone']), ['TYPE' => ['CELL']]));
            }
        }
        if ($differs('tags')) {
            $card = DavText::replace($card, 'CATEGORIES', $mine['tags'] === [] ? [] : [DavText::prop('CATEGORIES', implode(',', array_map([DavText::class, 'escape'], $mine['tags'])))]);
        }

        return $card;
    }

    /** "Given Family" as the N value family;given;;; */
    private static function nameParts(string $name): string
    {
        $name = trim($name);
        $cut = strrpos($name, ' ');
        if ($cut === false) {
            return DavText::escape($name).';;;;';
        }

        return DavText::escape(substr($name, $cut + 1)).';'.DavText::escape(substr($name, 0, $cut)).';;;';
    }

    private static function rev(mixed $at): string
    {
        try {
            return CarbonImmutable::parse($at ?? 'now', 'UTC')->utc()->format('Ymd\THis\Z');
        } catch (\Throwable) {
            return CarbonImmutable::now('UTC')->format('Ymd\THis\Z');
        }
    }

    private static function orNull(mixed $v): ?string
    {
        $v = $v === null ? '' : trim((string) $v);

        return $v === '' ? null : $v;
    }
}
