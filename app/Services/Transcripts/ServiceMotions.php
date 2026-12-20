<?php

namespace App\Services\Transcripts;

use App\Models\Motion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Work row W-1020: the motion path of the service choice of a community. A motion of the
 * legislature names the accounts that volunteers offered, and its adoption writes the choice of
 * the community. ServiceChoices reads that choice for each room.
 *
 * This class reads and writes the database only. It names no account store and no transcript
 * engine, because the motion form reaches it and a rehearsal of a motion must reach no file and
 * no network call. The kinds and the means below hold the same values as the account store and
 * the transcript rows.
 */
final class ServiceMotions
{
    private const KINDS = ['speech_offer_id' => 'speech_to_text', 'translation_offer_id' => 'translation'];

    private const BUILT_IN = 'built_in';

    private const PROVIDER = 'provider';

    /**
     * The offers a service motion names, checked against the community of the chamber.
     *
     * @param  array{speech_offer_id?: ?string, translation_offer_id?: ?string}  $named
     * @return array{speech_offer_id: ?string, translation_offer_id: ?string}
     */
    public function check(string $jurisdictionId, array $named): array
    {
        $out = [];
        foreach (self::KINDS as $key => $kind) {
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
    public function decide(Motion $motion): void
    {
        $place = DB::table('legislature_sessions as s')->join('legislatures as l', 'l.id', '=', 's.legislature_id')->where('s.id', $motion->session_id)->value('l.jurisdiction_id');
        if ($place === null) {
            return;
        }
        $named = json_decode((string) $motion->rule_payload, true);
        $named = is_array($named) ? $named : [];
        $volunteer = fn (string $key) => empty($named[$key]) ? null
            : DB::table('transcript_service_offers')->where('id', $named[$key])->where('jurisdiction_id', $place)->where('kind', self::KINDS[$key])->value('user_id');
        $speech = $volunteer('speech_offer_id');
        $translation = $volunteer('translation_offer_id');
        $values = [
            'speech_means' => $speech === null ? self::BUILT_IN : self::PROVIDER,
            'speech_account_user_id' => $speech,
            'translation_means' => $translation === null ? self::BUILT_IN : self::PROVIDER,
            'translation_account_user_id' => $translation,
            'private_rooms_outside' => false, 'translate_incoming' => false,
            'source_type' => 'motions', 'source_id' => (string) $motion->id, 'decided_by_user_id' => null, 'updated_at' => now(),
        ];
        $row = DB::table('transcript_service_choices')->where('level', 'community')->where('owner_id', (string) $place);
        if ((clone $row)->update($values) === 0 && (clone $row)->doesntExist()) {
            DB::table('transcript_service_choices')->insert(['id' => (string) Str::uuid(), 'level' => 'community', 'owner_id' => (string) $place, 'created_at' => now()] + $values);
        }
    }
}
