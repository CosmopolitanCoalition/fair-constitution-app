<?php

namespace Tests\Unit;

use App\Domain\Engine\ConfirmedBy;
use PHPUnit\Framework\TestCase;

/** Ruling voice-mark-public (2026-12-19, work row W-1010): the one owner of how a record was confirmed. */
class ConfirmedByTest extends TestCase
{
    public function test_the_engine_mark_of_a_filing(): void
    {
        $this->assertSame('screen', ConfirmedBy::forFiling('F-IND-010', true, true));
        $this->assertNull(ConfirmedBy::forFiling('F-IND-010', true, false), 'a command or a job has no known level');
        $this->assertNull(ConfirmedBy::forFiling('F-IND-010', false, true), 'a system filing takes no mark');
        $this->assertSame('voice', ConfirmedBy::voice(fn () => ConfirmedBy::forFiling('F-IND-010', true, false)));
        $this->assertSame('voice_print', ConfirmedBy::by(ConfirmedBy::VOICE_PRINT, fn () => ConfirmedBy::forFiling('F-IND-010', true, true)));
        $this->assertSame('biometric', ConfirmedBy::by(ConfirmedBy::BIOMETRIC, fn () => ConfirmedBy::forFiling('F-IND-010', true, true)));
        $this->assertSame('screen', ConfirmedBy::by('thumb', fn () => ConfirmedBy::forFiling('F-IND-010', true, true)), 'a level name this code does not know sets no level');
        $this->assertNull(ConfirmedBy::current(), 'the level ends with its filing');
    }

    /** Work row W-1080: the callers of the levels voice print and other biometric. */
    public function test_a_spoken_yes_and_an_approval_set_their_level(): void
    {
        $this->assertSame('voice_print', ConfirmedBy::spoken(true, fn () => ConfirmedBy::forFiling('F-IND-010', true, true)));
        $this->assertSame('voice', ConfirmedBy::spoken(false, fn () => ConfirmedBy::forFiling('F-IND-010', true, true)));
        $this->assertNull(ConfirmedBy::spoken(true, fn () => ConfirmedBy::forFiling('F-IND-007', true, true)), 'a ballot takes no mark');
        $this->assertSame('biometric', ConfirmedBy::forApproval('bio'));
        $this->assertSame('voice_print', ConfirmedBy::forApproval('voice', true));
        $this->assertSame('voice', ConfirmedBy::forApproval('voice'));
        $this->assertSame('screen', ConfirmedBy::forApproval('screen'));
        $this->assertNull(ConfirmedBy::forApproval('replaced'));
        $this->assertNull(ConfirmedBy::current());

        // The "user verified" bit of the flags byte of a passkey answer (32 bytes of site hash, flags, 4 bytes of count).
        $auth = fn (int $flags) => \App\Services\Auth\OidcClient::b64url(str_repeat("\0", 32).chr($flags)."\0\0\0\1");
        $this->assertTrue(\App\Services\Auth\Passkeys::userVerified($auth(0x05)), 'person present and verified');
        $this->assertFalse(\App\Services\Auth\Passkeys::userVerified($auth(0x01)), 'person present, not verified');
        $this->assertFalse(\App\Services\Auth\Passkeys::userVerified(\App\Services\Auth\OidcClient::b64url('short')));
    }

    public function test_a_ballot_takes_no_mark_and_shows_none(): void
    {
        foreach (ConfirmedBy::BALLOT_FORMS as $form) {
            $this->assertNull(ConfirmedBy::voice(fn () => ConfirmedBy::forFiling($form, true, true)));
            $this->assertNull(ConfirmedBy::forFiling($form, true, true));
            $this->assertNull(ConfirmedBy::of('voice', $form, true));
            $this->assertNull(ConfirmedBy::of(null, $form, true));
        }
    }

    public function test_the_read_of_a_record(): void
    {
        foreach (['screen', 'voice', 'voice_print', 'biometric', 'unknown'] as $level) {
            $this->assertSame($level, ConfirmedBy::of($level, 'F-LEG-004', true));
        }
        $this->assertSame('unknown', ConfirmedBy::of(null, 'F-LEG-004', true), 'a record made before the value was kept');
        $this->assertSame('unknown', ConfirmedBy::of('retina-9', 'F-LEG-004', true));
        $this->assertSame('unknown', ConfirmedBy::of(['voice'], null, true));
        $this->assertNull(ConfirmedBy::of('voice', 'F-LEG-004', false), 'a record of the system shows no value');
    }
}
