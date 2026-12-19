<?php

namespace Tests\Constitutional;

use App\Services\ConstitutionalVersionService;
use Tests\TestCase;

/**
 * The fingerprint of the hardened surface, and the reviewed steps between its
 * recorded values (ConstitutionalVersionService).
 *
 * FINGERPRINT RECORD (2026-12-18). The current value moved twice after
 * cv1.35f8a64e (D021, the tiny-chamber ruling of 2026-09-20):
 *  1. cv1.86dfbbed: commit fb1a33928 (2026-11-01, "Keep the district layer
 *     across a reboot") changed four cache-flush lines of DistrictingService.
 *     The pin was not updated with that commit and failed from then on.
 *  2. cv1.4aefb74f: the namespace-level __() at the top of
 *     ConstitutionalValidator, so a refusal is thrown with or without a
 *     translator (ChamberOpsRulesTest).
 * Neither step changed a rule. The second test proves it: it reverses exactly
 * those lines and reproduces each earlier fingerprint.
 *
 * FINGERPRINT RECORD (2026-12-19, operator rulings fingerprint-election-lifecycle
 * and bill-readings). The current value moved once more:
 *  3. cv1.6fe53b77: the surface list named ElectionTriggerService, a file that no
 *     longer exists; it names ElectionLifecycleService now, so that file is in
 *     the fingerprint. ConstitutionalValidator gained the bound of the new
 *     setting bill_readings. No rule changed: the second test takes the file
 *     out, takes the three bound lines out, and reproduces cv1.4aefb74f.
 * An election that carries an earlier mark still certifies (the first test).
 */
class ElectionVersionCompatibilityTest extends TestCase
{
    private const SHIM_START = "/*\n * THE RULE NEVER WAITS ON THE TRANSLATOR";
    private const SHIM_END = "/**\n * \u{2554}";

    public function test_only_the_reviewed_transitions_are_compatible(): void
    {
        $preD021 = ConstitutionalVersionService::FINGERPRINT_PRE_D021;
        $d021 = ConstitutionalVersionService::FINGERPRINT_D021;
        $cacheFlush = ConstitutionalVersionService::FINGERPRINT_CACHE_FLUSH;
        $translatorSafe = ConstitutionalVersionService::FINGERPRINT_TRANSLATOR_SAFE;
        $new = ConstitutionalVersionService::FINGERPRINT_ELECTION_LIFECYCLE;
        self::assertSame('cv1.ac7230fe88c24e2fcd8f323f5e160b78', $preD021);
        self::assertSame('cv1.35f8a64e89b09eda7046ff11a3d94f6c', $d021);
        self::assertSame('cv1.86dfbbed5eaaeb3a85790a535c508616', $cacheFlush);
        self::assertSame('cv1.4aefb74ffb400d052f72a79b45477338', $translatorSafe);
        self::assertSame('cv1.6fe53b77f901e0eb0267b1dfad6612b5', $new);
        self::assertSame($new, ConstitutionalVersionService::FINGERPRINT_CURRENT);

        // The list names the service that exists, and every entry of the list exists.
        self::assertContains('app/Services/ElectionLifecycleService.php', ConstitutionalVersionService::HARDENED_SURFACE);
        self::assertNotContains('app/Services/ElectionTriggerService.php', ConstitutionalVersionService::HARDENED_SURFACE);
        foreach (ConstitutionalVersionService::HARDENED_SURFACE as $entry) {
            self::assertTrue(file_exists(base_path($entry)), $entry.' is in the list and does not exist');
        }
        self::assertContains('app/Services/ElectionLifecycleService.php', (new ConstitutionalVersionService())->surfaceFiles());

        $service = new ConstitutionalVersionService();
        self::assertSame($new, $service->derive());

        // Across D021: only an unchanged STV general or special election.
        foreach (['general','special'] as $kind) {
            self::assertTrue($service->permitsElectionCertification($preD021, $kind, 'stv_droop'));
            self::assertFalse($service->permitsElectionCertification('cv1.unknown', $kind, 'stv_droop'));
            self::assertFalse($service->permitsElectionCertification($preD021, $kind, 'approval'));
        }
        foreach (['referendum','org_board_owner','judicial','executive'] as $kind) {
            self::assertFalse($service->permitsElectionCertification($preD021, $kind, 'stv_droop'));
        }

        // After D021 no rule changed, so every kind pinned there certifies.
        foreach ([$d021, $cacheFlush, $translatorSafe] as $pinned) {
            foreach (['general','special','referendum','org_board_owner','judicial','executive'] as $kind) {
                self::assertTrue($service->permitsElectionCertification($pinned, $kind, 'stv_droop'));
            }
        }

        $future = new class extends ConstitutionalVersionService { public function derive(): string { return 'cv1.future'; } };
        foreach ([$preD021, $d021, $cacheFlush, $translatorSafe, $new] as $pinned) {
            self::assertFalse($future->permitsElectionCertification($pinned, 'general', 'stv_droop'));
        }
        self::assertTrue($service->permitsElectionCertification($new, 'general', 'stv_droop'));
        self::assertTrue($service->permitsElectionCertification(null, 'general', 'stv_droop'));
    }

    public function test_the_entire_prior_surface_is_identical_except_the_reviewed_lines(): void
    {
        // Proves no counting/finalist/apportionment/other hardened rule changed.
        // Each call reverses one more reviewed step and reproduces the
        // fingerprint recorded before it.
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_ELECTION_LIFECYCLE, $this->surface(false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_TRANSLATOR_SAFE, $this->surface(true, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_CACHE_FLUSH, $this->surface(true, true, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_D021, $this->surface(true, true, true, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_PRE_D021, $this->surface(true, true, true, true));
    }

    private function surface(bool $withoutLifecycleStep, bool $withoutTranslatorShim, bool $withoutCacheFlush, bool $withoutTinyThreshold): string
    {
        $hash = hash_init('sha256');
        foreach ((new ConstitutionalVersionService())->surfaceFiles() as $file) {
            // 2026-12-19: before this step the list named a file that did not exist, so the
            // election lifecycle service was not part of the fingerprint.
            if ($withoutLifecycleStep && $file === 'app/Services/ElectionLifecycleService.php') {
                continue;
            }
            $body = str_replace("\r\n", "\n", file_get_contents(base_path($file)));
            if ($file === 'app/Services/ConstitutionalValidator.php') {
                if ($withoutLifecycleStep) {
                    // The bound of the new setting bill_readings: three lines, no other line.
                    $bound = "        // Operator ruling 2026-12-19 (rubric bill-readings): the readings of a bill. The first\n"
                        ."        // reading at introduction always happens; a body may set two or three (the default).\n"
                        ."        'bill_readings' => ['min' => 1, 'max' => 3, 'citation' => 'Art. II \u{A7}2 \u{B7} as implemented'],\n";
                    self::assertSame(1, substr_count($body, $bound));
                    self::assertSame(1, substr_count($body, 'bill_readings'));
                    $body = str_replace($bound, '', $body);
                }
                if ($withoutTranslatorShim) {
                    // The whole block between the use line and the class header.
                    self::assertSame(1, substr_count($body, self::SHIM_START));
                    $from = strpos($body, self::SHIM_START);
                    $to = strpos($body, self::SHIM_END);
                    self::assertTrue($from !== false && $to !== false && $to > $from);
                    $shim = substr($body, $from, $to - $from);
                    self::assertSame(1, substr_count($shim, 'function __('), 'the reversed block holds the one helper and nothing else');
                    self::assertStringNotContainsString('class ', preg_replace('!/\*.*?\*/!s', '', $shim));
                    $body = substr($body, 0, $from).substr($body, $to);
                }
                if ($withoutTinyThreshold) {
                    $comment = "     * Operator ruling 2026-09-20: one/two serving members require unanimity;\n     * a threshold may not demand a nonexistent extra member in those bodies.\n";
                    $branch = "        if (\$serving === 1 || \$serving === 2) {\n            return \$serving;\n        }\n";
                    self::assertSame(1, substr_count($body, $comment));
                    self::assertSame(1, substr_count($body, $branch));
                    $body = str_replace([$comment,$branch], '', $body);
                }
            }
            if ($file === 'app/Services/DistrictingService.php' && $withoutCacheFlush) {
                // fb1a33928: the four flushes of the cached district layer.
                $snake = '\App\Services\GeojsonDurableCache::flushLegislature((string) $legislature_id);';
                $camel = '\App\Services\GeojsonDurableCache::flushLegislature((string) $legislatureId);';
                self::assertSame(3, substr_count($body, $snake));
                self::assertSame(1, substr_count($body, $camel));
                self::assertSame(4, substr_count($body, 'GeojsonDurableCache'));
                $body = str_replace(
                    [$snake, $camel],
                    ['Cache::tags(["revealed.{$legislature_id}"])->flush();', 'Cache::tags(["revealed.{$legislatureId}"])->flush();'],
                    $body
                );
            }
            hash_update($hash, $file."\n".$body."\0");
        }

        return 'cv1.'.substr(hash_final($hash), 0, 32);
    }
}
