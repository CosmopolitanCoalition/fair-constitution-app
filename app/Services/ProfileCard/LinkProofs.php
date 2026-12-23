<?php

namespace App\Services\ProfileCard;

use App\Jobs\CheckProfileLinkProof;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane profile-card (W-0679): the proof that an outside link belongs to the person.
 *
 * Two ways to prove a link. A back-link: the outside page holds a link to the person's profile
 * card or profile page. A code: the owner places the short code of the link on the outside page.
 * One read of the page (ProofFetcher) answers both.
 *
 * The page is read only when the owner presses Check, and then by a queued job. A proven link is
 * read again on a slow schedule (profile-card:upkeep), unless the owner turned that off. A proven
 * link that fails two checks in a row shows as no longer proven.
 */
class LinkProofs
{
    /** Failed checks in a row before a proven link is no longer proven. */
    public const FAILS_TO_LAPSE = 2;

    /** The most links one upkeep run sends to be checked again. */
    private const RECHECK_BATCH = 200;

    public function __construct(private readonly ProfileCard $card, private readonly ProofFetcher $fetcher) {}

    /** The owner presses Check. The page is read by a queued job. */
    public function requestCheck(User $by, string $linkId): ?string
    {
        $row = $this->card->own($by, $linkId);
        if ($row === null) {
            return __('That link was not found.');
        }
        if (! str_starts_with(strtolower((string) $row->address), 'https://')) {
            return __('Only a link that starts with https:// can be checked.');
        }
        CheckProfileLinkProof::dispatch((string) $row->id);

        return null;
    }

    /**
     * Reads the page of one link and records the result. Called by the queued job.
     *
     * @return string the state after the check: proven, lapsed, failed or none
     */
    public function check(string $linkId): string
    {
        if (! $this->card->ready() || ! Str::isUuid($linkId)) {
            return 'none';
        }
        $row = DB::table('profile_links')->where('id', $linkId)->whereNull('deleted_at')->first();
        if ($row === null) {
            return 'none';
        }
        $read = $this->fetcher->fetch((string) $row->address);
        $method = $read['ok'] ? $this->found((string) $read['body'], (string) $row->user_id, (string) $row->proof_code) : null;

        if ($method !== null) {
            DB::table('profile_links')->where('id', $row->id)->update([
                'proof_state' => 'proven', 'proof_method' => $method,
                'proven_at' => $row->proof_state === 'proven' && $row->proven_at !== null ? $row->proven_at : now(),
                'last_checked_at' => now(), 'check_failures' => 0, 'last_check_note' => null, 'updated_at' => now(),
            ]);

            return 'proven';
        }

        $failures = (int) $row->check_failures + 1;
        $note = $read['ok'] ? 'not_on_page' : (string) ($read['reason'] ?? 'unreachable');
        $state = match ((string) $row->proof_state) {
            'proven' => $failures >= self::FAILS_TO_LAPSE ? 'lapsed' : 'proven',
            'lapsed' => 'lapsed',
            default => 'failed',
        };
        DB::table('profile_links')->where('id', $row->id)->update([
            'proof_state' => $state, 'last_checked_at' => now(), 'check_failures' => min($failures, 1000),
            'last_check_note' => mb_substr($note, 0, 40), 'updated_at' => now(),
        ]);

        return $state;
    }

    /**
     * Sends the proven links that are due to be checked again. A link whose owner turned the slow
     * check off is left alone. Returns how many were sent.
     */
    public function recheckDue(): int
    {
        if (! $this->card->ready()) {
            return 0;
        }
        $days = max(1, (int) config('profile_card.recheck_days', 30));
        $ids = DB::table('profile_links')->where('proof_state', 'proven')->where('recheck', true)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subDays($days)))
            ->orderBy('last_checked_at')->limit(self::RECHECK_BATCH)->pluck('id');
        foreach ($ids as $id) {
            CheckProfileLinkProof::dispatch((string) $id);
        }

        return $ids->count();
    }

    /** How the page proves the link: "backlink", "code", or null when it does not. */
    private function found(string $body, string $userId, string $code): ?string
    {
        if ($code !== '' && str_contains($body, $code)) {
            return 'code';
        }
        // The person id names one person on every node, so a link to the card or the profile page is enough.
        foreach (['/people/card?who='.$userId, '/people?who='.$userId] as $path) {
            if (str_contains($body, $path) || str_contains($body, str_replace('?', '&#63;', $path))) {
                return 'backlink';
            }
        }

        return null;
    }
}
