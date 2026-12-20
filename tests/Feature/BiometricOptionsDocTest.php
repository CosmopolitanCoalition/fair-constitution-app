<?php

namespace Tests\Feature;

use App\Domain\Engine\ConfirmedBy;
use App\Services\Assistant\Approvals;
use App\Services\Auth\Passkeys;
use App\Services\Display\SpeakerGate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Work row W-0977 (research): the written comparison of a second biometric check for confirmation,
 * docs/architecture/BIOMETRIC_CONFIRMATION_OPTIONS.md.
 *
 * The product of the row is the document. This test holds two things:
 *   1. the document has every part the row asks for: the three options, and for each the hardware,
 *      the cost, what is stored and where, and how it joins the voice check; one option named for
 *      the build; the screen as the fallback;
 *   2. each fact the document states about the code is true in the code, so the document and the
 *      code do not drift apart.
 *
 * No table is read.
 */
class BiometricOptionsDocTest extends TestCase
{
    private function doc(): string
    {
        return (string) file_get_contents(base_path('docs/architecture/BIOMETRIC_CONFIRMATION_OPTIONS.md'));
    }

    public function test_the_document_compares_the_three_options_names_one_and_keeps_the_screen(): void
    {
        $doc = $this->doc();
        $parts = preg_split('/^### /m', $doc);
        $this->assertCount(4, $parts, 'three options, each under its own heading');
        foreach ([1 => 'A passkey on the person\'s phone or watch', 2 => 'A fingerprint reader on the box', 3 => 'A face check by the camera of the box'] as $n => $title) {
            $part = $parts[$n];
            $this->assertStringStartsWith($n.'. '.$title, $part);
            foreach (['| Hardware |', '| Cost |', '| What is stored on', '| Cloud |', 'How it joins the voice check:'] as $point) {
                $this->assertStringContainsString($point, $part, $title.': '.$point);
            }
        }
        // The passkey: the fingerprint or the face is checked on that device, and the node never has it.
        $this->assertStringContainsString('| What the node never has | The fingerprint. The face. The private key. |', $parts[1]);
        // One option is named for the build.
        $this->assertSame(1, preg_match('/^## The option for the build\s+\*\*(.+?)\*\*/m', $doc, $m));
        $this->assertSame("The passkey on the person's own phone, with the check of the person required.", $m[1]);
        // The screen stays the fallback.
        $this->assertStringContainsString("## The screen stays the fallback\n", $doc);
        $this->assertStringContainsString("No option\nabove removes it.", str_replace("\r", '', $doc));
        // The document is listed at the entry point of the documents.
        $this->assertStringContainsString('architecture/BIOMETRIC_CONFIRMATION_OPTIONS.md', (string) file_get_contents(base_path('docs/README.md')));
        // No price is stated as a fact: each cost line that names a purchase says it was not checked.
        $this->assertSame(0, preg_match('/[$€£]\s?\d|\d+\s?(USD|EUR|dollars|euros)/i', $doc));
    }

    public function test_the_facts_the_document_states_about_the_code_are_true(): void
    {
        $doc = $this->doc();
        // Every file the document names exists.
        preg_match_all('/`((?:app|resources|routes)\/[A-Za-z0-9_\/.]+)`/', $doc, $files);
        $this->assertGreaterThanOrEqual(6, count(array_unique($files[1])));
        foreach (array_unique($files[1]) as $file) {
            $this->assertFileExists(base_path($file), $file);
        }
        // The levels of a record, and the ballot that takes no mark.
        $this->assertSame(['screen', 'voice', 'voice_print', 'biometric'], [ConfirmedBy::SCREEN, ConfirmedBy::VOICE, ConfirmedBy::VOICE_PRINT, ConfirmedBy::BIOMETRIC]);
        $this->assertNotEmpty(ConfirmedBy::BALLOT_FORMS);
        // The acts a shared display refuses by voice.
        foreach (['locked', 'payment', 'vote'] as $act) {
            $this->assertContains($act, SpeakerGate::ACTS);
        }
        // The passkey step: the route, the demand that the device checked the person, and the level it records.
        $this->assertNotNull(Route::getRoutes()->getByName('workspace.overlay.decide.passkey'));
        $this->assertNotNull(Route::getRoutes()->getByName('workspace.overlay.decide.passkey.options'));
        $this->assertTrue(method_exists(Passkeys::class, 'userVerified'));
        $passkeys = (string) file_get_contents(app_path('Services/Auth/Passkeys.php'));
        $this->assertStringContainsString("'userVerification' => \$verify ? 'required' : 'preferred'", $passkeys);
        $overlay = (string) file_get_contents(app_path('Http/Controllers/Personal/OverlayController.php'));
        $this->assertStringContainsString('Approvals::VIA_BIOMETRIC', $overlay);
        $this->assertSame('bio', Approvals::VIA_BIOMETRIC);
        $this->assertStringContainsString('export async function approveWithPasskey(', (string) file_get_contents(resource_path('js/lib/passkeys.js')));
        // The node keeps the public key of a passkey, never a fingerprint or a face. The box has no reader and no face code.
        $this->assertStringContainsString("DB::table('user_passkeys')", $passkeys);
        $this->assertStringContainsString('public_key_pem', $passkeys);
        foreach (['fprint', 'fingerprint_template', 'face_print'] as $word) {
            $this->assertStringNotContainsString($word, $passkeys.$overlay.(string) file_get_contents(app_path('Services/Display/SpeakerGate.php')));
        }
    }
}
