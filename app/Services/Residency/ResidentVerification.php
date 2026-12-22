<?php

namespace App\Services\Residency;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ResidencyClaim;
use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\ResidencyService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * WHO VERIFIES A RESIDENT (work rows W-1069 and W-1085; the operator's answer to the rubric
 * question residency-who-verifies, 2026-12-20). This class is the one owner of the policy.
 *
 * THE ANSWER. Residency is instant where a person declares their address, for now. Nobody
 * verifies yet. The waiting days and the identity check come back when outside identity services
 * of a jurisdiction are connected. The mode 'declared' is this answer and the default. The other
 * modes stay for the day the identity services are connected.
 *
 * WHAT A VERIFICATION IS. A verified person who states a home is a resident at once. A person
 * with no verification is confirmed by the check-ins over residency_confirmation_days, as before.
 * A verification removes the wait and nothing else. It is never a condition of the vote or of
 * candidacy (Art. I: no requirement beyond residency).
 *
 * THE MODE (config cga.residency_verification). Only this class reads it.
 *
 *   declared    a declared home is confirmed at once for every person. No path: nobody verifies,
 *               nobody vouches, and no other resident is shown a pending home.
 *   owner       1. The owner of the box verifies a person of the box (F-IND-030).
 *               2. A verified resident of a place vouches for a person who claims a home in the
 *                  same place (F-IND-031). The person is verified when the vouchers reach the
 *                  amendable setting residency_vouchers_required (default 2). A vouch counts
 *                  while its voucher is a resident of the place (work row W-1086). A vouch is one for
 *                  each voucher and person. The voucher may take it back until the number is
 *                  reached (F-IND-032). Nobody vouches for themselves.
 *               3. The first owner of a box is verified by first start (F-IND-030, proof
 *                  'first_start'): the box has no other person to ask.
 *   owner_only  paths 1 and 3.
 *   office      no path: no office of a community verifies yet. Everybody waits.
 *   wait        no path. Everybody waits.
 *
 * WHO THE OWNER IS. An account with users.is_operator. The first owner is the account in
 * instance_settings.first_run_owner_id (written once by FirstRun::claimOwner).
 *
 * THE RECORD. users.identity_verified_at and identity_verified_via hold the proof.
 * resident_verifications holds who verified. residency_vouches holds each vouch. Every act is a
 * form of the engine, so it is in the audit chain.
 */
class ResidentVerification
{
    public const MODE_DECLARED = 'declared';

    public const MODE_OWNER = 'owner';

    public const MODE_OWNER_ONLY = 'owner_only';

    public const MODE_OFFICE = 'office';

    public const MODE_WAIT = 'wait';

    public const MODES = [self::MODE_DECLARED, self::MODE_OWNER, self::MODE_OWNER_ONLY, self::MODE_OFFICE, self::MODE_WAIT];

    public const VIA_OWNER = 'owner';

    public const VIA_VOUCH = 'vouch';

    public const VIA_FIRST_START = 'first_start';

    /** The proofs from outside this class: an outside identity check and an attestation in person. */
    public const OUTSIDE_PROOFS = ['bridge', 'attestation'];

    public const SETTING = 'residency_vouchers_required';

    public const DEFAULT_VOUCHERS = 2;

    public const FORM_VERIFY = 'F-IND-030';

    public const FORM_VOUCH = 'F-IND-031';

    public const FORM_WITHDRAW = 'F-IND-032';

    private const CITATION = 'Art. I · residency verification';

    // ------------------------------------------------------------------ the policy

    /** The mode of this box. An unknown value reads as the default. */
    public static function mode(): string
    {
        $mode = (string) config('cga.residency_verification', self::MODE_DECLARED);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_DECLARED;
    }

    /** Is a home confirmed the moment a person declares it, with no verification (the answer of 2026-12-20). */
    public static function onDeclaration(): bool
    {
        return self::mode() === self::MODE_DECLARED;
    }

    public static function ownerPath(): bool
    {
        return in_array(self::mode(), [self::MODE_OWNER, self::MODE_OWNER_ONLY], true);
    }

    public static function vouchPath(): bool
    {
        return self::mode() === self::MODE_OWNER;
    }

    /**
     * The proofs that remove the wait under the mode of this box.
     *
     * @return list<string>
     */
    public static function acceptedProofs(): array
    {
        return [
            ...self::OUTSIDE_PROOFS,
            ...(self::ownerPath() ? [self::VIA_OWNER, self::VIA_FIRST_START] : []),
            ...(self::vouchPath() ? [self::VIA_VOUCH] : []),
        ];
    }

    /** Is this person verified. The one reader of the proof; ResidencyService asks here. */
    public static function verified(User|\stdClass|string|null $person): bool
    {
        if ($person === null || $person === '') {
            return false;
        }
        // A model or a row that holds the two proof columns is read as it is; an id is looked up.
        $row = is_object($person)
            ? $person
            : rescue(fn () => DB::table('users')->where('id', $person)->first(['identity_verified_at', 'identity_verified_via']), null, false);

        // A box whose users table has no proof columns holds no verified person.
        return $row !== null && data_get($row, 'identity_verified_at') !== null
            && in_array((string) data_get($row, 'identity_verified_via'), self::acceptedProofs(), true);
    }

    /** The owner of this box: an account with is_operator. */
    public static function isOwner(?User $person): bool
    {
        return $person !== null && (bool) $person->is_operator;
    }

    /** The first owner of this box: the account that first start made. */
    public static function isFirstOwner(User|string|null $person): bool
    {
        $id = $person instanceof User ? (string) $person->getKey() : (string) $person;
        if ($id === '') {
            return false;
        }
        $first = rescue(fn () => DB::table('instance_settings')->whereNull('deleted_at')->value('first_run_owner_id'), null, false);

        return $first !== null && (string) $first === $id;
    }

    /** The number of vouchers the place of a claim asks for: own row, nearest ancestor, default. */
    public function vouchersRequired(?string $jurisdictionId): int
    {
        $value = $jurisdictionId === null ? null
            : rescue(fn () => app(SettingsResolver::class)->resolve($jurisdictionId, self::SETTING), null, false);

        return $value === null ? self::DEFAULT_VOUCHERS : max(1, (int) $value);
    }

    // ------------------------------------------------------------------ path 1 and 3: the owner

    /**
     * F-IND-030. The owner of the box verifies a person of the box. The first owner may verify
     * their own account: that is the act of first start (proof 'first_start').
     *
     * @param  array{person_id?: string}  $payload
     */
    public function ownerVerifies(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A person files a verification. The system does not.'), self::CITATION);
        }
        if (self::onDeclaration()) {
            throw new ConstitutionalViolation(__('On this box nobody verifies a resident. A home is confirmed when a person declares it.'), self::CITATION);
        }
        if (! self::ownerPath()) {
            throw new ConstitutionalViolation(__('On this box nobody verifies a resident. A new resident waits the set days.'), self::CITATION);
        }
        if (! self::isOwner($actor)) {
            throw new ConstitutionalViolation(__('Only the owner of this box verifies a person of this box.'), self::CITATION);
        }

        $personId = (string) ($payload['person_id'] ?? '');
        $person = Str::isUuid($personId) ? User::query()->whereKey($personId)->lockForUpdate()->first() : null;
        if ($person === null || in_array((string) $person->status, ['closed', 'deceased'], true)) {
            throw new ConstitutionalViolation(__('A verification names a person with an open account on this box.'), self::CITATION);
        }
        $home = $person->home_server_id;
        if ($home !== null && (string) $home !== (string) rescue(fn () => app(InstanceIdentityService::class)->serverId(), '', false)) {
            throw new ConstitutionalViolation(__('This person belongs to another box. The owner of that box verifies them.'), self::CITATION);
        }

        $self = (string) $person->getKey() === (string) $actor->getKey();
        if ($self && ! self::isFirstOwner($actor)) {
            throw new ConstitutionalViolation(__('You cannot verify your own account. Ask the first owner of this box, or ask verified residents of your place to vouch for you.'), self::CITATION);
        }
        if (self::verified($person)) {
            throw new ConstitutionalViolation(__('This person is already verified.'), self::CITATION);
        }

        $via = $self ? self::VIA_FIRST_START : self::VIA_OWNER;
        $this->write($person, $via, (string) $actor->getKey(), null);

        return [
            'person_id' => (string) $person->getKey(),
            'via' => $via,
            'verified_by' => (string) $actor->getKey(),
        ];
    }

    /**
     * Path 3: first start verifies the first owner of a fresh box. Called by FirstRun::claimOwner
     * after the owner field is written. The act is F-IND-030, filed by the owner's own account,
     * so it is in the audit chain. A box in a mode with no owner path, or a box that has not run
     * the database update of this row, records nothing and the owner waits like every person.
     */
    public function firstOwner(string $userId): bool
    {
        if (! self::ownerPath() || ! self::ready()) {
            return false;
        }
        $owner = User::query()->whereKey($userId)->first();
        if ($owner === null || ! self::isOwner($owner) || ! self::isFirstOwner($owner) || self::verified($owner)) {
            return false;
        }
        app(ConstitutionalEngine::class)->file(self::FORM_VERIFY, $owner, ['person_id' => (string) $owner->getKey()]);

        return true;
    }

    // ------------------------------------------------------------------ path 2: the vouch

    /**
     * F-IND-031. A verified resident of a place vouches for a person who claims a home there.
     *
     * @param  array{person_id?: string}  $payload
     */
    public function vouch(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A person files a vouch. The system does not.'), self::CITATION);
        }
        if (! self::vouchPath()) {
            throw new ConstitutionalViolation(__('On this box residents do not vouch for a new resident.'), self::CITATION);
        }
        $personId = (string) ($payload['person_id'] ?? '');
        if (! Str::isUuid($personId)) {
            throw new ConstitutionalViolation(__('A vouch names the person it is for.'), self::CITATION);
        }
        if ($personId === (string) $actor->getKey()) {
            throw new ConstitutionalViolation(__('Nobody vouches for themselves.'), self::CITATION);
        }
        if (! self::verified($actor)) {
            throw new ConstitutionalViolation(__('Only a verified resident vouches for another person.'), self::CITATION);
        }
        if (self::verified($personId)) {
            throw new ConstitutionalViolation(__('This person is already verified.'), self::CITATION);
        }
        $claim = $this->pendingClaim($personId, true);
        if ($claim === null) {
            throw new ConstitutionalViolation(__('This person has no home that waits for confirmation.'), self::CITATION);
        }
        $place = (string) $claim->jurisdiction_id;
        if (! $this->residentOf((string) $actor->getKey(), $place)) {
            throw new ConstitutionalViolation(__('You vouch only for a person who claims a home in a place where you are a resident.'), self::CITATION);
        }

        $now = now();
        $existing = DB::table('residency_vouches')->where('subject_user_id', $personId)
            ->where('voucher_user_id', (string) $actor->getKey())->lockForUpdate()->first();
        if ($existing !== null && $existing->withdrawn_at === null && (string) $existing->jurisdiction_id === $place) {
            throw new ConstitutionalViolation(__('You already vouch for this person.'), self::CITATION);
        }
        if ($existing === null) {
            DB::table('residency_vouches')->insert([
                'id' => (string) Str::uuid(), 'subject_user_id' => $personId, 'voucher_user_id' => (string) $actor->getKey(),
                'jurisdiction_id' => $place, 'vouched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            // One row for each voucher and person: a vouch that was taken back, or one for an earlier home, is written again.
            DB::table('residency_vouches')->where('id', $existing->id)->update([
                'jurisdiction_id' => $place, 'vouched_at' => $now, 'withdrawn_at' => null, 'counted_at' => null, 'updated_at' => $now,
            ]);
        }

        $count = $this->standingVouches($personId, $place);
        $needed = $this->vouchersRequired($place);
        $verified = $count >= $needed;
        if ($verified) {
            // Only the vouches that count are marked as counted.
            DB::table('residency_vouches')->whereIn('id', $this->standing($personId, $place)->limit($needed + 64)->pluck('v.id')->all())
                ->update(['counted_at' => $now, 'updated_at' => $now]);
            $this->write(User::query()->whereKey($personId)->lockForUpdate()->firstOrFail(), self::VIA_VOUCH, null, $place);
        }

        return [
            'person_id' => $personId,
            'jurisdiction_id' => $place,
            'vouchers' => $count,
            'vouchers_required' => $needed,
            'verified' => $verified,
        ];
    }

    /**
     * F-IND-032. The voucher takes the vouch back. A vouch that was counted stays.
     *
     * @param  array{person_id?: string}  $payload
     */
    public function withdraw(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A person takes back a vouch. The system does not.'), self::CITATION);
        }
        $personId = (string) ($payload['person_id'] ?? '');
        $row = Str::isUuid($personId) ? DB::table('residency_vouches')->where('subject_user_id', $personId)
            ->where('voucher_user_id', (string) $actor->getKey())->lockForUpdate()->first() : null;
        if ($row === null || $row->withdrawn_at !== null) {
            throw new ConstitutionalViolation(__('You have no vouch for this person to take back.'), self::CITATION);
        }
        if ($row->counted_at !== null) {
            throw new ConstitutionalViolation(__('The vouchers reached the number and the person is verified. The vouch stays in the record.'), self::CITATION);
        }
        DB::table('residency_vouches')->where('id', $row->id)->update(['withdrawn_at' => now(), 'updated_at' => now()]);

        return [
            'person_id' => $personId,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'vouchers' => $this->standingVouches($personId, (string) $row->jurisdiction_id),
            'withdrawn' => true,
        ];
    }

    // ------------------------------------------------------------------ what the pages read

    /**
     * The status line of a person: verified and by what, or how long the wait is.
     *
     * @return array{mode: string, at_once: bool, verified: bool, via: ?string, by: ?string, at: ?string, vouchers: int, vouchers_required: int, vouch_path: bool, owner_path: bool}
     */
    public function status(User $person): array
    {
        $verified = self::verified($person);
        $row = $verified && self::ready() ? DB::table('resident_verifications as v')
            ->leftJoin('users as u', 'u.id', '=', 'v.verified_by_user_id')
            ->where('v.user_id', (string) $person->getKey())->orderByDesc('v.verified_at')
            ->first(['v.via', 'v.verified_at', 'u.name', 'u.display_name']) : null;
        $claim = $verified || ! self::ready() ? null : $this->pendingClaim((string) $person->getKey());
        $place = $claim === null ? null : (string) $claim->jurisdiction_id;

        return [
            'mode' => self::mode(),
            'at_once' => self::onDeclaration() || $verified,
            'verified' => $verified,
            'via' => $verified ? (string) $person->identity_verified_via : null,
            'by' => $row === null ? null : ((string) ($row->display_name ?: $row->name) ?: null),
            'at' => $verified ? optional($person->identity_verified_at)->toIso8601String() : null,
            'vouchers' => $place === null ? 0 : $this->standingVouches((string) $person->getKey(), $place),
            'vouchers_required' => $this->vouchersRequired($place),
            'vouch_path' => self::vouchPath(),
            'owner_path' => self::ownerPath(),
        ];
    }

    /**
     * The people a verified resident may vouch for: a home that waits for confirmation in a place
     * where the viewer is a resident. Bounded: the viewer's own places, 50 rows.
     *
     * @return list<array{id: string, name: string, place: string, vouchers: int, vouchers_required: int, vouched: bool}>
     */
    public function neighbours(User $viewer): array
    {
        if (! self::vouchPath() || ! self::ready() || ! self::verified($viewer)) {
            return [];
        }
        $me = (string) $viewer->getKey();
        $places = DB::table('residency_confirmations')->where('user_id', $me)->where('is_active', true)->limit(64)->pluck('jurisdiction_id')->all();
        if ($places === []) {
            return [];
        }
        $rows = DB::table('residency_claims as c')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->join('jurisdictions as j', 'j.id', '=', 'c.jurisdiction_id')
            ->whereIn('c.jurisdiction_id', $places)
            ->whereIn('c.status', ResidencyClaim::MONITORING_STATUSES)
            ->whereNull('c.deleted_at')->whereNull('u.deleted_at')
            ->where('c.user_id', '!=', $me)
            ->where(fn ($q) => $q->whereNull('u.identity_verified_at')->orWhereNull('u.identity_verified_via')->orWhereNotIn('u.identity_verified_via', self::acceptedProofs()))
            ->orderByDesc('c.declared_at')->limit(50)
            ->get(['u.id', 'u.name', 'u.display_name', 'j.name as place', 'c.jurisdiction_id']);

        return $rows->map(function ($r) use ($me) {
            $mine = DB::table('residency_vouches')->where('subject_user_id', $r->id)->where('voucher_user_id', $me)
                ->where('jurisdiction_id', $r->jurisdiction_id)->whereNull('withdrawn_at')->exists();

            return [
                'id' => (string) $r->id,
                'name' => (string) ($r->display_name ?: $r->name),
                'place' => (string) $r->place,
                'vouchers' => $this->standingVouches((string) $r->id, (string) $r->jurisdiction_id),
                'vouchers_required' => $this->vouchersRequired((string) $r->jurisdiction_id),
                'vouched' => $mine,
            ];
        })->all();
    }

    // ------------------------------------------------------------------ inside

    /** True when this box has run the database update of this row. */
    public static function ready(): bool
    {
        // Kept on the application container: asked once for each application, as SettingReach does.
        $key = 'residency.verification.ready:'.DB::getDefaultConnection();
        if (! app()->bound($key)) {
            app()->instance($key, (bool) rescue(fn () => Schema::hasTable('resident_verifications') && Schema::hasTable('residency_vouches')
                && Schema::hasColumn('users', 'identity_verified_via'), false, false));
        }

        return (bool) app($key);
    }

    /** Writes the proof on the account and the row that says who verified. */
    private function write(User $person, string $via, ?string $byUserId, ?string $jurisdictionId): void
    {
        $now = now();
        $person->forceFill(['identity_verified_at' => $now, 'identity_verified_via' => $via])->save();
        DB::table('resident_verifications')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) $person->getKey(), 'via' => $via,
            'verified_by_user_id' => $byUserId, 'jurisdiction_id' => $jurisdictionId,
            'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        app(RoleService::class)->flushUser((string) $person->getKey());

        // A home that waits is confirmed at once: the wait of a verified person is 0 days. The
        // confirmation is the same F-IND-006 the person's own button and the daily sweep file. It
        // runs after this act has committed; a refusal there leaves the claim for those two.
        $id = (string) $person->getKey();
        DB::afterCommit(function () use ($id) {
            rescue(function () use ($id) {
                $claim = $this->pendingClaim($id);
                if ($claim !== null) {
                    app(ResidencyService::class)->verify($claim);
                }
            });
        });
    }

    /** The home of a person that waits for confirmation, newest first. */
    private function pendingClaim(string $personId, bool $lock = false): ?ResidencyClaim
    {
        return ResidencyClaim::query()->where('user_id', $personId)
            ->whereIn('status', ResidencyClaim::MONITORING_STATUSES)
            ->orderByDesc('declared_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /** Is this person a confirmed resident of the place (the place itself or a place inside it). */
    private function residentOf(string $personId, string $jurisdictionId): bool
    {
        return DB::table('residency_confirmations')->where('user_id', $personId)
            ->where('jurisdiction_id', $jurisdictionId)->where('is_active', true)->exists();
    }

    /** The vouches for a person in a place that count: not taken back, and the voucher is a resident of the place today. */
    private function standingVouches(string $personId, string $jurisdictionId): int
    {
        return $this->standing($personId, $jurisdictionId)->count();
    }

    /**
     * Work row W-1086: a vouch counts while its voucher is a resident of the place. A voucher who
     * left the place before the number is reached no longer counts; the row of the vouch stays.
     * A vouch that was counted (the person is verified) is not read again.
     */
    private function standing(string $personId, string $jurisdictionId): \Illuminate\Database\Query\Builder
    {
        return DB::table('residency_vouches as v')->where('v.subject_user_id', $personId)
            ->where('v.jurisdiction_id', $jurisdictionId)->whereNull('v.withdrawn_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('residency_confirmations as r')
                ->whereColumn('r.user_id', 'v.voucher_user_id')->where('r.jurisdiction_id', $jurisdictionId)->where('r.is_active', true));
    }
}
