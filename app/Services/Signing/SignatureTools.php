<?php

namespace App\Services\Signing;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use App\Support\ReaderLanguage;

/**
 * Row W-1115: documents out for signature, by the assistant and by voice.
 *
 *   sgr_list     says which documents wait for the person, and how the sent ones stand
 *   sgr_send     sends an agreement, a contract or a document of an organization for signature
 *   sgr_confirm  confirms the own signature in the app. This is the act that counts
 *   sgr_cancel   cancels a document that is out for signature
 *
 * The acts are the acts of the page "Documents to sign" (SignatureRequests), with the same rights, and each one runs
 * after its approval card. The signature itself is made by hand in DocuSeal: no tool signs for a person, and no
 * answer says a signing link aloud.
 */
final class SignatureTools
{
    public const LIST = 'sgr_list';

    public const SEND = 'sgr_send';

    public const CONFIRM = 'sgr_confirm';

    public const CANCEL = 'sgr_cancel';

    public const TOOLS = [self::LIST, self::SEND, self::CONFIRM, self::CANCEL];

    /** The most lines one answer says. */
    private const LINES = 8;

    public function __construct(private readonly SignatureRequests $requests, private readonly SignatureSubjects $subjects) {}

    /**
     * The values the card shows: the full title of the document, and who signs a document of an organization.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    public function prepared(string $userId, string $toolId, array $args): array
    {
        if ($toolId === self::LIST) {
            return [];
        }
        $said = self::text($args, 'document') ?: self::text($args, 'text');
        $rows = $this->rows($userId, $toolId);
        $row = self::pick($rows, $said) ?? (count($rows) === 1 ? $rows[0] : null);
        $out = ['document' => $row['title'] ?? self::text($args, 'document')];
        if (($row['people'] ?? false) && self::text($args, 'people') !== '') {
            $out['people'] = self::text($args, 'people');
        }

        return $out;
    }

    /** What is missing before the card, or null. A request that cannot be done files no card. */
    public function missing(string $userId, string $toolId, array $args): ?string
    {
        if ($toolId === self::LIST) {
            return null;
        }
        $rows = $this->rows($userId, $toolId);
        if ($rows === []) {
            return match ($toolId) {
                self::SEND => __('You have no document to send for signature.'),
                self::CONFIRM => __('No signature waits for your confirmation.'),
                default => __('You have no document out for signature that you can cancel.'),
            };
        }
        $row = self::pick($rows, self::text($args, 'document'));
        if ($row === null) {
            return __('Which document do you mean? These fit: :names.', ['names' => ReaderLanguage::list(array_slice(array_unique(array_column($rows, 'title')), 0, self::LINES))]);
        }
        if ($row['people'] ?? false) {
            $found = $this->people($userId, $row, self::text($args, 'people'));

            return is_string($found) ? $found : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        $by = User::query()->findOrFail($userId);
        $say = fn (string $text) => ['text' => $text, 'data' => ['open' => SignatureRequests::PAGE]];
        if ($toolId === self::LIST) {
            return $say($this->words($by));
        }
        if (($no = $this->missing($userId, $toolId, $args)) !== null) {
            return $say($no);
        }
        $row = self::pick($this->rows($userId, $toolId), self::text($args, 'document'));
        try {
            $done = match ($toolId) {
                self::SEND => $this->requests->send($by, $row['type'], $row['id'], $row['people'] ? $this->people($userId, $row, self::text($args, 'people')) : []),
                self::CONFIRM => $this->requests->confirm($by, $row['id']),
                default => $this->requests->cancel($by, $row['id']),
            };
        } catch (ConstitutionalViolation $e) {
            return $say($e->getMessage());
        }

        return $say($done['words']);
    }

    /** What waits for the person, then how the other open documents stand. The guide says the same words. */
    public function words(User $by): string
    {
        $lines = [];
        foreach ($this->requests->listed($by) as $r) {
            $line = match (true) {
                $r['my']['needs_confirm'] => __('You signed ":title". Confirm it, and it counts.', ['title' => $r['title']]),
                $r['my']['link'] !== null => __('":title" waits for your signature.', ['title' => $r['title']]),
                $r['status'] === 'open' => __('":title" is out: :done of :all signed.', ['title' => $r['title'], 'all' => count($r['signers']),
                    'done' => count(array_filter($r['signers'], fn ($s) => $s['status'] === 'signed'))]),
                default => null,
            };
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        return $lines === [] ? __('No document waits for a signature.') : implode(' ', array_slice($lines, 0, self::LINES));
    }

    /** The documents this act can be done with now. @return list<array{id: string, title: string, type?: string, people?: bool}> */
    private function rows(string $userId, string $toolId): array
    {
        $by = User::query()->find($userId);
        if ($by === null || ! SignatureRequests::ready()) {
            return [];
        }
        if ($toolId === self::SEND) {
            return $this->subjects->sendable($by);
        }
        $fits = array_filter($this->requests->listed($by), fn ($r) => $toolId === self::CONFIRM ? $r['my']['needs_confirm'] : $r['can_cancel']);

        return array_values(array_map(fn ($r) => ['id' => $r['id'], 'title' => $r['title']], $fits));
    }

    /**
     * The members named for a document of an organization, or a sentence.
     *
     * @return list<string>|string
     */
    private function people(string $userId, array $row, string $names): array|string
    {
        $names = array_values(array_filter(array_map('trim', explode(',', $names)), fn ($n) => $n !== ''));
        if ($names === []) {
            return __('Who signs it? Say the full name of each member. You can also pick them on the page of the organization.');
        }
        $by = User::query()->findOrFail($userId);
        $ids = [];
        foreach (array_slice($names, 0, 10) as $name) {
            $found = $this->requests->memberChoices($by, $row['id'], $name) ?? [];
            $same = array_values(array_filter($found, fn ($p) => mb_strtolower($p['name']) === mb_strtolower($name)));
            $one = $same !== [] ? $same : $found;
            if (count($one) !== 1) {
                return $one === [] ? __('No member of the organization has the name :name.', ['name' => $name]) : __('More than one member fits :name. Say the full name, or pick the person on the page of the organization.', ['name' => $name]);
            }
            $ids[] = $one[0]['id'];
        }

        return array_values(array_unique($ids));
    }

    private static function text(array $args, string $key): string
    {
        return trim(is_string($args[$key] ?? null) ? $args[$key] : '');
    }

    /** The one document whose title is these words, or whose title these words hold. Null when none or more than one fits. */
    private static function pick(array $rows, string $said): ?array
    {
        $low = fn (string $s) => mb_strtolower(trim($s));
        $said = $low($said);
        if ($said === '') {
            return null;
        }
        $same = array_values(array_filter($rows, fn ($r) => $low($r['title']) === $said));
        $fit = $same !== [] ? $same : array_values(array_filter($rows, fn ($r) => $low($r['title']) !== '' && str_contains($said, $low($r['title']))));

        return count($fit) === 1 ? $fit[0] : null;
    }
}
