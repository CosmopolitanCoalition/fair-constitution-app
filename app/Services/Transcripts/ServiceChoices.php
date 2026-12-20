<?php

namespace App\Services\Transcripts;

use App\Models\Motion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Work row W-1020 (operator ruling 2026-12-19, night, rubric transcript-outside-service): "Each
 * level chooses its own means: the community chooses the community's service, a household its
 * own, a person their own. A private room may use an outside service if it chooses. The original
 * speaker and language stay identifiable."
 *
 * The one owner of the choice of each level. Every read and write of transcript_service_choices
 * and transcript_service_offers is here.
 *
 *   Community   the rooms of its public bodies (a legislature, a committee, a court, a public
 *               board). The choice is a decision of the community: an adopted motion of its
 *               legislature of kind transcript_service (F-LEG-007). A volunteer offers an own
 *               outside account to the community (offer()); the motion names the offer it takes.
 *               With no decision the box uses its built-in means.
 *   Household   the private rooms of its members. The head of the household sets the choice. The
 *               account is the head's own.
 *   Person      the private rooms the person owns, when no household of the person holds a choice.
 *               The account is the person's own. The person also chooses to have all incoming text
 *               translated into their language.
 *
 * A private room uses an outside service only when its level chose that (private_rooms_outside).
 * No credential is read here: the choice names the person whose account is used, and
 * TranscriptAccounts opens that account at the moment of a call. A removed account or a withdrawn
 * offer gives the built-in means.
 *
 * A refused act throws RuntimeException with one plain sentence.
 */
class ServiceChoices
{
    public const COMMUNITY = 'community';

    public const HOUSEHOLD = 'household';

    public const PERSON = 'person';

    public const KINDS = [TranscriptAccounts::SPEECH, TranscriptAccounts::TRANSLATION];

    /**
     * The two means, with the values the transcript rows hold. This class names no transcript
     * engine: a motion reaches this class, and a rehearsal of a motion must reach no file and no
     * network call (RehearsalScan).
     */
    public const BUILT_IN = 'built_in';

    public const PROVIDER = 'provider';

    public function __construct(private readonly TranscriptAccounts $accounts) {}

    /** The saved choice of one level, or null. */
    public function of(string $level, ?string $ownerId): ?object
    {
        if ($ownerId === null || $ownerId === '') {
            return null;
        }

        return rescue(fn () => DB::table('transcript_service_choices')->where('level', $level)->where('owner_id', $ownerId)->first(), null, false);
    }

    /**
     * The means of one room: which level decides, and what it chose.
     *
     * @param  ?string  $ownerUserId  the owner of a private room (the person who may turn its transcript on)
     * @return array{level: ?string, owner_id: ?string, speech_means: string, speech_account_user_id: ?string, translation_means: string, translation_account_user_id: ?string, outside_allowed: bool}
     */
    public function forRoom(array $ref, ?string $ownerUserId): array
    {
        if (! $ref['private']) {
            $place = $ref['jurisdiction_id'] ?? null;
            $row = $this->of(self::COMMUNITY, $place);
            $out = $this->shape(self::COMMUNITY, $place, $row, true);
            // A withdrawn offer ends the use of that account.
            foreach (['speech' => TranscriptAccounts::SPEECH, 'translation' => TranscriptAccounts::TRANSLATION] as $part => $kind) {
                if ($out[$part.'_account_user_id'] !== null && ! $this->offered((string) $place, $out[$part.'_account_user_id'], $kind)) {
                    $out[$part.'_means'] = self::BUILT_IN;
                    $out[$part.'_account_user_id'] = null;
                }
            }

            return $out;
        }
        if ($ownerUserId === null) {
            return $this->shape(null, null, null, false);
        }
        $household = $this->householdChoice($ownerUserId);
        if ($household !== null) {
            return $this->shape(self::HOUSEHOLD, (string) $household->owner_id, $household, (bool) $household->private_rooms_outside);
        }
        $own = $this->of(self::PERSON, $ownerUserId);

        return $this->shape(self::PERSON, $ownerUserId, $own, (bool) ($own->private_rooms_outside ?? false));
    }

    /** @return array<string, mixed> */
    private function shape(?string $level, ?string $ownerId, ?object $row, bool $outside): array
    {
        $speech = $outside && $row !== null && $row->speech_means === self::PROVIDER && $row->speech_account_user_id !== null;
        $translation = $outside && $row !== null && $row->translation_means === self::PROVIDER && $row->translation_account_user_id !== null;

        return [
            'level' => $level, 'owner_id' => $ownerId,
            'speech_means' => $speech ? self::PROVIDER : self::BUILT_IN,
            'speech_account_user_id' => $speech ? (string) $row->speech_account_user_id : null,
            'translation_means' => $translation ? self::PROVIDER : self::BUILT_IN,
            'translation_account_user_id' => $translation ? (string) $row->translation_account_user_id : null,
            'outside_allowed' => $outside,
        ];
    }

    /** The choice of the first household of this person that holds one (by the day the person joined, then the id). */
    private function householdChoice(string $userId): ?object
    {
        return rescue(fn () => DB::table('transcript_service_choices as c')
            ->join('household_members as m', 'm.household_id', '=', 'c.owner_id')
            ->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('c.level', self::HOUSEHOLD)->where('m.user_id', $userId)->where('m.status', 'active')
            ->whereIn('m.role', ['head', 'adult'])->whereNull('h.deleted_at')
            ->orderBy('m.joined_at')->orderBy('m.household_id')->select('c.*')->first(), null, false);
    }

    // =========================================================================
    // The choice of a person and of a household
    // =========================================================================

    /**
     * @param  array{speech_means?: string, translation_means?: string, private_rooms_outside?: bool, translate_incoming?: bool}  $with
     */
    public function setPerson(User $me, array $with): object
    {
        return $this->save(self::PERSON, (string) $me->getKey(), (string) $me->getKey(), $with, true);
    }

    /** The head of a household sets the choice of the household. The account is the head's own. */
    public function setHousehold(User $by, string $householdId, array $with): object
    {
        $role = rescue(fn () => DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.household_id', $householdId)->where('m.user_id', (string) $by->getKey())->where('m.status', 'active')->value('m.role'), null, false);
        if ($role !== 'head') {
            throw new RuntimeException(__('Only the head of the household sets the services of the household.'));
        }

        return $this->save(self::HOUSEHOLD, $householdId, (string) $by->getKey(), $with, false);
    }

    private function save(string $level, string $ownerId, string $accountUserId, array $with, bool $incoming): object
    {
        $row = $this->of($level, $ownerId);
        $means = fn (string $key) => ($with[$key] ?? $row?->{$key} ?? self::BUILT_IN) === self::PROVIDER
            ? self::PROVIDER : self::BUILT_IN;
        $speech = $means('speech_means');
        $translation = $means('translation_means');
        if ($speech === self::PROVIDER && ! $this->accounts->saved($accountUserId, TranscriptAccounts::SPEECH)) {
            throw new RuntimeException(__('Add a "Speech to text account" under Connections first. With no account the box uses its built-in speech to text.'));
        }
        if ($translation === self::PROVIDER
            && ! $this->accounts->saved($accountUserId, TranscriptAccounts::TRANSLATION) && ! $this->accounts->saved($accountUserId, 'model')) {
            throw new RuntimeException(__('Add a "Translation account" or an "Assistant model" under Connections first. With no account the box uses its built-in translation.'));
        }
        // The account is the account of the person who sets the choice.
        $values = [
            'speech_means' => $speech,
            'speech_account_user_id' => $speech === self::PROVIDER ? $accountUserId : null,
            'translation_means' => $translation,
            'translation_account_user_id' => $translation === self::PROVIDER ? $accountUserId : null,
            'private_rooms_outside' => (bool) ($with['private_rooms_outside'] ?? $row?->private_rooms_outside ?? false),
            'translate_incoming' => $incoming && (bool) ($with['translate_incoming'] ?? $row?->translate_incoming ?? false),
            'decided_by_user_id' => $accountUserId, 'updated_at' => now(),
        ];
        $this->write($level, $ownerId, $values);

        return $this->of($level, $ownerId);
    }

    private function write(string $level, string $ownerId, array $values): void
    {
        $changed = DB::table('transcript_service_choices')->where('level', $level)->where('owner_id', $ownerId)->update($values);
        if ($changed === 0 && DB::table('transcript_service_choices')->where('level', $level)->where('owner_id', $ownerId)->doesntExist()) {
            DB::table('transcript_service_choices')->insert(['id' => (string) Str::uuid(), 'level' => $level, 'owner_id' => $ownerId, 'created_at' => now()] + $values);
        }
    }

    /** True when the person chose to have all incoming text translated into their language. */
    public function translateIncoming(?string $userId): bool
    {
        return (bool) ($this->of(self::PERSON, $userId)->translate_incoming ?? false);
    }

    // =========================================================================
    // The choice of a community: a volunteer offers, the community decides
    // =========================================================================

    /** A volunteer offers an own outside account to a community, or takes the offer back. */
    public function offer(User $volunteer, string $jurisdictionId, string $kind, bool $on): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new RuntimeException(__('Choose speech to text or translation.'));
        }
        $uid = (string) $volunteer->getKey();
        $mine = fn () => DB::table('transcript_service_offers')->where('jurisdiction_id', $jurisdictionId)->where('user_id', $uid)->where('kind', $kind);
        if (! $on) {
            $mine()->delete();

            return;
        }
        if (! $this->accounts->saved($uid, $kind)) {
            throw new RuntimeException($kind === TranscriptAccounts::SPEECH
                ? __('Add a "Speech to text account" under Connections first. With no account the box uses its built-in speech to text.')
                : __('Add a "Translation account" under Connections first. Then you can offer it.'));
        }
        if ($mine()->doesntExist()) {
            DB::table('transcript_service_offers')->insert([
                'id' => (string) Str::uuid(), 'jurisdiction_id' => $jurisdictionId, 'user_id' => $uid, 'kind' => $kind, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function offered(string $jurisdictionId, string $userId, string $kind): bool
    {
        return (bool) rescue(fn () => DB::table('transcript_service_offers')->where('jurisdiction_id', $jurisdictionId)->where('user_id', $userId)->where('kind', $kind)->exists(), false, false);
    }

    /** @return list<array{id: string, kind: string, user_id: string}> the offers a community holds */
    public function offers(string $jurisdictionId): array
    {
        return rescue(fn () => DB::table('transcript_service_offers')->where('jurisdiction_id', $jurisdictionId)->orderBy('created_at')->orderBy('id')->limit(100)
            ->get(['id', 'kind', 'user_id'])->map(fn ($o) => ['id' => (string) $o->id, 'kind' => (string) $o->kind, 'user_id' => (string) $o->user_id])->all(), [], false);
    }

    /**
     * The offers a service motion names, checked against the community of the chamber.
     *
     * @param  array{speech_offer_id?: ?string, translation_offer_id?: ?string}  $named
     * @return array{speech_offer_id: ?string, translation_offer_id: ?string}
     */
    public function checkMotion(string $jurisdictionId, array $named): array
    {
        $out = [];
        foreach (['speech_offer_id' => TranscriptAccounts::SPEECH, 'translation_offer_id' => TranscriptAccounts::TRANSLATION] as $key => $kind) {
            $id = $named[$key] ?? null;
            $id = $id === null || $id === '' ? null : (string) $id;
            if ($id !== null && DB::table('transcript_service_offers')->where('id', $id)->where('jurisdiction_id', $jurisdictionId)->where('kind', $kind)->doesntExist()) {
                throw new RuntimeException(__('This motion names an account that a volunteer offered to this community.'));
            }
            $out[$key] = $id;
        }

        return $out;
    }

    /** An adopted motion of the legislature of a community sets the services of its public bodies. */
    public function decideByMotion(Motion $motion): void
    {
        $place = DB::table('legislature_sessions as s')->join('legislatures as l', 'l.id', '=', 's.legislature_id')->where('s.id', $motion->session_id)->value('l.jurisdiction_id');
        if ($place === null) {
            return;
        }
        $named = json_decode((string) $motion->rule_payload, true);
        $named = is_array($named) ? $named : [];
        $volunteer = fn (string $key, string $kind) => empty($named[$key]) ? null
            : DB::table('transcript_service_offers')->where('id', $named[$key])->where('jurisdiction_id', $place)->where('kind', $kind)->value('user_id');
        $speech = $volunteer('speech_offer_id', TranscriptAccounts::SPEECH);
        $translation = $volunteer('translation_offer_id', TranscriptAccounts::TRANSLATION);
        $this->write(self::COMMUNITY, (string) $place, [
            'speech_means' => $speech === null ? self::BUILT_IN : self::PROVIDER,
            'speech_account_user_id' => $speech,
            'translation_means' => $translation === null ? self::BUILT_IN : self::PROVIDER,
            'translation_account_user_id' => $translation,
            'private_rooms_outside' => false, 'translate_incoming' => false,
            'source_type' => 'motions', 'source_id' => (string) $motion->id, 'decided_by_user_id' => null, 'updated_at' => now(),
        ]);
    }

    // =========================================================================
    // What the Connections page shows
    // =========================================================================

    /** @return array<string, mixed> the person's own choice, the households the person heads, the communities the person may offer to */
    public function mine(User $me): array
    {
        $uid = (string) $me->getKey();
        $view = fn (?object $row) => [
            'speech_means' => $row->speech_means ?? self::BUILT_IN,
            'translation_means' => $row->translation_means ?? self::BUILT_IN,
            'private_rooms_outside' => (bool) ($row->private_rooms_outside ?? false),
            'translate_incoming' => (bool) ($row->translate_incoming ?? false),
        ];
        $households = rescue(fn () => DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $uid)->where('m.status', 'active')->where('m.role', 'head')->orderBy('h.name')->limit(20)->get(['h.id', 'h.name'])->all(), [], false);
        $places = rescue(fn () => DB::table('residency_confirmations as r')->join('jurisdictions as j', 'j.id', '=', 'r.jurisdiction_id')
            ->where('r.user_id', $uid)->where('r.is_active', true)->orderBy('j.name')->limit(40)->get(['j.id', 'j.name'])->all(), [], false);
        $offered = rescue(fn () => DB::table('transcript_service_offers')->where('user_id', $uid)->limit(200)->get(['jurisdiction_id', 'kind'])->all(), [], false);

        return [
            'accounts' => [
                'speech' => $this->accounts->saved($uid, TranscriptAccounts::SPEECH),
                'translation' => $this->accounts->saved($uid, TranscriptAccounts::TRANSLATION) || $this->accounts->saved($uid, 'model'),
            ],
            'person' => $view($this->of(self::PERSON, $uid)),
            'households' => array_map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name] + $view($this->of(self::HOUSEHOLD, (string) $h->id)), $households),
            'communities' => array_map(function ($j) use ($offered) {
                $kinds = array_values(array_map(fn ($o) => (string) $o->kind, array_filter($offered, fn ($o) => (string) $o->jurisdiction_id === (string) $j->id)));

                return ['id' => (string) $j->id, 'name' => (string) $j->name, 'speech' => in_array(TranscriptAccounts::SPEECH, $kinds, true), 'translation' => in_array(TranscriptAccounts::TRANSLATION, $kinds, true)];
            }, $places),
        ];
    }
}
