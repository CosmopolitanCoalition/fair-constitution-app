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
 *  3. cv1.e7394a4e (2026-12-19, operator ruling floor-vote-closing): one new
 *     amendable setting in ConstitutionalValidator::SETTING_BOUNDS,
 *     floor_vote_hours. No count, threshold or existing bound changed.
 *  4. cv1.21746034 (2026-12-19, operator rulings fingerprint-election-lifecycle and
 *     bill-readings): the surface list named ElectionTriggerService, a file that no
 *     longer exists; it names ElectionLifecycleService now, so that file is in the
 *     fingerprint. ConstitutionalValidator gained the bound of the new setting
 *     bill_readings. The second test takes the file out, takes the three bound
 *     lines out, and reproduces cv1.e7394a4e.
 *  5. cv1.8d1286a4 (2026-12-19, operator ruling appeal-time-limit):
 *     ConstitutionalValidator gained the bound of the new setting appeal_period_days.
 *     The second test takes the four bound lines out and reproduces cv1.21746034.
 *  6. cv1.735ecaf3 (2026-12-19, night, operator rulings vote-closing-committee-board,
 *     speaker-early-close, waiting-question-timer): ConstitutionalValidator gained the
 *     bounds of four new settings (body_vote_hours, speaker_open_vote_power,
 *     waiting_question_days, waiting_question_minority_pct). The second test takes the nine
 *     lines out and reproduces cv1.8d1286a4.
 *  7. cv1.30a5c9e2 (2026-12-19, night, operator ruling appeal-period-shortest): the
 *     bound of appeal_period_days gained 'shortest' => 7 and checkSettingChange gained
 *     the check that reads it. The second test puts the earlier bound lines back, takes
 *     the check out, and reproduces cv1.8d1286a4.
 *  8. The join of wave Q (2026-12-19, night): the surface holds step 6 and step 7 together.
 *     The two steps were made on two branches from cv1.8d1286a4. The second test reverses
 *     step 6 alone and reproduces cv1.30a5c9e2, reverses step 7 alone and reproduces
 *     cv1.735ecaf3, and reverses both and reproduces cv1.8d1286a4.
 *  9. cv1.0f4dd58a (2026-12-19, night, operator ruling mesh-handback-unreachable):
 *     ConstitutionalValidator gained the bound of the new setting
 *     mesh_unreachable_wait_days. The second test takes the five bound lines out and
 *     reproduces cv1.8d1286a4.
 * 10. The join of all lanes of wave Q: the surface holds steps 6, 7 and 9 together. The second
 *     test reverses step 9 alone and reproduces the mark of step 8, and reverses steps 6 and 7
 *     and reproduces cv1.0f4dd58a.
 * 11. cv1.d1525ce8 (2026-12-20, work row W-1059): ConstitutionalValidator gained the bound of the new
 *     setting jury_vote_default_days. The second test takes the four bound lines out and
 *     reproduces the mark of step 10.
 * 12. cv1.80194be8 (2026-12-19, night, operator ruling box-settings-constitutional):
 *     ConstitutionalValidator gained the bounds of six new settings (five population breakpoints
 *     and election_board_min_members), and ElectionLifecycleService no longer reads the box value
 *     that shortened the phases of an election. The second test takes the bound lines out, puts
 *     the earlier text of the lifecycle service back, and reproduces the mark of step 10.
 * 13. The join of all lanes of wave R: the surface holds steps 11 and 12 together. The second
 *     test reverses step 12 alone and reproduces the mark of step 11, reverses step 11 alone
 *     and reproduces the mark of step 12, and reverses both and reproduces the mark of step 10.
 * 14. cv1.3e20e1e6 (2026-12-20, work row W-1069): ConstitutionalValidator gained the bound of the new
 *     setting residency_vouchers_required. The second test takes the five bound lines out and
 *     reproduces the mark of step 13.
 * 15. cv1.4099f53e (2026-12-22, work row W-0712): ElectionLifecycleService::racePlan gives no Type B
 *     race to a place that chose no Type B seats. The second test takes the block out and
 *     reproduces the mark of cv1.1b6be733.
 * 16. ROW_READERS (2026-12-22, work row W-0670, commit 3b648cc26): three row reads of
 *     DistrictingService moved into three protected methods with the same statements. The second
 *     test takes the three methods out, puts the three reads back in their places, and
 *     reproduces the mark of cv1.1b6be733.
 * 17. cv1.5959f215, the join of waves X and Y (2026-12-22): the surface holds steps 15 and 16
 *     together. The two steps were made on two branches from cv1.1b6be733. The second test
 *     reverses step 16 alone and reproduces cv1.4099f53e, reverses step 15 alone and reproduces
 *     the mark of step 16, and reverses both and reproduces cv1.1b6be733.
 * 18. cv1.0d5f79ca (commit 8108dd2e5, 2026-12-23, recorded 2026-12-24): the refusal of a monopoly
 *     acquisition below the fair-market floor writes its two amounts in the number format of the
 *     reader. The comparison did not change. The second test puts the one line back and
 *     reproduces the mark of step 17.
 * No step changed an election rule. The second test proves it: it reverses exactly
 * those lines and reproduces each earlier fingerprint.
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
        $floorVoteHours = ConstitutionalVersionService::FINGERPRINT_FLOOR_VOTE_HOURS;
        $lifecycle = ConstitutionalVersionService::FINGERPRINT_ELECTION_LIFECYCLE;
        $appealPeriod = ConstitutionalVersionService::FINGERPRINT_APPEAL_PERIOD;
        $votesAndBodies = ConstitutionalVersionService::FINGERPRINT_VOTES_AND_BODIES;
        $appealShortest = ConstitutionalVersionService::FINGERPRINT_APPEAL_SHORTEST;
        $votesBodiesAndAppeal = ConstitutionalVersionService::FINGERPRINT_VOTES_BODIES_AND_APPEAL;
        $meshWait = ConstitutionalVersionService::FINGERPRINT_MESH_WAIT;
        $waveQ = ConstitutionalVersionService::FINGERPRINT_WAVE_Q;
        $juryTime = ConstitutionalVersionService::FINGERPRINT_JURY_TIME;
        $institutions = ConstitutionalVersionService::FINGERPRINT_INSTITUTIONS;
        $waveR = ConstitutionalVersionService::FINGERPRINT_WAVE_R;
        $residentVerification = ConstitutionalVersionService::FINGERPRINT_RESIDENT_VERIFICATION;
        $waveV = ConstitutionalVersionService::FINGERPRINT_WAVE_V;
        $typeBZero = ConstitutionalVersionService::FINGERPRINT_TYPE_B_ZERO;
        $panelSeatsEnd = ConstitutionalVersionService::FINGERPRINT_PANEL_SEATS_END;
        $rowReaders = ConstitutionalVersionService::FINGERPRINT_ROW_READERS;
        $waveXy = ConstitutionalVersionService::FINGERPRINT_WAVE_XY;
        $new = ConstitutionalVersionService::FINGERPRINT_READER_NUMBERS;
        self::assertSame('cv1.ac7230fe88c24e2fcd8f323f5e160b78', $preD021);
        self::assertSame('cv1.35f8a64e89b09eda7046ff11a3d94f6c', $d021);
        self::assertSame('cv1.86dfbbed5eaaeb3a85790a535c508616', $cacheFlush);
        self::assertSame('cv1.4aefb74ffb400d052f72a79b45477338', $translatorSafe);
        self::assertSame('cv1.e7394a4e3a53a5a68786540d13c9fff3', $floorVoteHours);
        self::assertSame('cv1.21746034a0105238e83e908187c8ed43', $lifecycle);
        self::assertSame('cv1.8d1286a4948c7b741e4d715a2b8754b0', $appealPeriod);
        self::assertSame('cv1.735ecaf3635f667fa0e5a2bc5a197b73', $votesAndBodies);
        self::assertSame('cv1.30a5c9e2ba4a9c90b9a8df25046d115d', $appealShortest);
        self::assertSame('cv1.5e43503712547a8da964a73444a87fcf', $votesBodiesAndAppeal);
        self::assertSame('cv1.0f4dd58a9e41b2e5db8b1170dc1770cf', $meshWait);
        self::assertSame('cv1.69d806cf3b087492c1893e1f18be0c75', $waveQ);
        self::assertSame('cv1.d1525ce88a23a380ac32a51cc62bb6b7', $juryTime);
        self::assertSame('cv1.80194be8d87bd1733d1a21c80c2b5aee', $institutions);
        self::assertSame('cv1.61ed98d16b9a2eed116389e3b19f4990', $waveR);
        self::assertSame('cv1.3e20e1e63b000c56b12b88e620e55e26', $residentVerification);
        self::assertSame('cv1.1a2de01cf87909026221f685a815ef14', $waveV);
        self::assertSame('cv1.1b6be733ea942591ffc2a7939b42492c', $typeBZero);
        self::assertSame('cv1.4099f53ed3e1b0519b331fcbd3e27c88', $panelSeatsEnd);
        self::assertSame('cv1.8b52feec96e68d64cb8ef731b03a30f5', $rowReaders);
        self::assertSame('cv1.5959f2154daa5f9c0a27af99d92c678e', $waveXy);
        self::assertSame('cv1.0d5f79ca29da76caac115ea2a6aac81b', $new);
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
        foreach ([$d021, $cacheFlush, $translatorSafe, $floorVoteHours, $lifecycle, $appealPeriod, $votesAndBodies, $appealShortest, $votesBodiesAndAppeal, $meshWait, $waveQ, $juryTime, $institutions, $waveR, $residentVerification, $waveV, $typeBZero, $panelSeatsEnd, $rowReaders, $waveXy] as $pinned) {
            foreach (['general','special','referendum','org_board_owner','judicial','executive'] as $kind) {
                self::assertTrue($service->permitsElectionCertification($pinned, $kind, 'stv_droop'));
            }
        }

        $future = new class extends ConstitutionalVersionService { public function derive(): string { return 'cv1.future'; } };
        foreach ([$preD021, $d021, $cacheFlush, $translatorSafe, $floorVoteHours, $lifecycle, $appealPeriod, $votesAndBodies, $appealShortest, $votesBodiesAndAppeal, $meshWait, $waveQ, $juryTime, $institutions, $waveR, $residentVerification, $waveV, $typeBZero, $panelSeatsEnd, $rowReaders, $waveXy, $new] as $pinned) {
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
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_READER_NUMBERS, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_WAVE_XY, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_PANEL_SEATS_END, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false, false, false, true));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_ROW_READERS, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false, false, true, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_TYPE_B_ZERO, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_WAVE_V, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_RESIDENT_VERIFICATION, $this->surface(false, false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_WAVE_R, $this->surface(false, false, false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_JURY_TIME, $this->surface(false, false, false, false, false, false, false, false, false, false, true));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_INSTITUTIONS, $this->surface(false, false, false, false, false, false, false, false, false, true, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_WAVE_Q, $this->surface(false, false, false, false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_VOTES_BODIES_AND_APPEAL, $this->surface(false, false, false, false, false, false, false, false, true));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_MESH_WAIT, $this->surface(false, false, false, false, false, false, true, true, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_APPEAL_SHORTEST, $this->surface(false, false, false, false, false, false, false, true, true));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_VOTES_AND_BODIES, $this->surface(false, false, false, false, false, false, true, false, true));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_APPEAL_PERIOD, $this->surface(false, false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_ELECTION_LIFECYCLE, $this->surface(false, false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_FLOOR_VOTE_HOURS, $this->surface(false, false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_TRANSLATOR_SAFE, $this->surface(false, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_CACHE_FLUSH, $this->surface(true, false, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_D021, $this->surface(true, true, false));
        self::assertSame(ConstitutionalVersionService::FINGERPRINT_PRE_D021, $this->surface(true, true, true));
    }

    /** The one setting bound of the operator ruling floor-vote-closing (2026-12-19), with its comment. */
    private const FLOOR_VOTE_HOURS = "        // Ruling floor-vote-closing (operator, 2026-12-19): a floor vote closes at a set\n"
        ."        // time. The hours from opening to closing, default 24 (ChamberVoteService). The\n"
        ."        // Speaker may set a time per vote inside the same range. One hour is the floor so\n"
        ."        // that no vote can be closed at once; one week is the ceiling. The Template names\n"
        ."        // no number, so the range is 'as implemented'.\n"
        ."        'floor_vote_hours' => ['min' => 1, 'max' => 168, 'citation' => 'Art. II §2 · as implemented'],\n";

    /** The one setting bound of the operator ruling bill-readings (2026-12-19), with its comment. */
    private const BILL_READINGS = "        // Operator ruling 2026-12-19 (rubric bill-readings): the readings of a bill. The first\n"
        ."        // reading at introduction always happens; a body may set two or three (the default).\n"
        ."        'bill_readings' => ['min' => 1, 'max' => 3, 'citation' => 'Art. II \u{A7}2 \u{B7} as implemented'],\n";

    /** The one setting bound of the operator ruling appeal-time-limit (2026-12-19), with its comment. */
    private const APPEAL_PERIOD = "        // Operator ruling 2026-12-19 (rubric appeal-time-limit): the days a party has to appeal a\n"
        ."        // closed case. 0 means no limit, which is also the reading of an empty value (the default).\n"
        ."        // Ten years is the ceiling, the longest term of a judge.\n"
        ."        'appeal_period_days' => ['min' => 0, 'max' => 3650, 'citation' => 'Art. II \u{A7}8 \u{B7} as implemented'],\n";

    /** The four setting bounds of the operator rulings of 2026-12-19, night, with their comment. */
    private const VOTES_AND_BODIES = "        // Operator rulings 2026-12-19, night (rubric vote-closing-committee-board, speaker-early-close,\n"
        ."        // waiting-question-timer). The hours a vote of a committee or a board stays open (default 72).\n"
        ."        // The power of the Speaker over an open floor vote: 2 ends or moves it (the default), 1 moves\n"
        ."        // its closing time only, 0 none. The days a waiting question stays (default 30), and the\n"
        ."        // share of the serving members, in percent, that requires that it be put (default 20).\n"
        ."        'body_vote_hours' => ['min' => 1, 'max' => 720, 'citation' => 'Art. II \u{A7}2 \u{B7} as implemented'],\n"
        ."        'speaker_open_vote_power' => ['min' => 0, 'max' => 2, 'citation' => 'Art. II \u{A7}3 \u{B7} as implemented'],\n"
        ."        'waiting_question_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. II \u{A7}2 \u{B7} as implemented'],\n"
        ."        'waiting_question_minority_pct' => ['min' => 1, 'max' => 50, 'citation' => 'Art. II \u{A7}2 \u{B7} as implemented'],\n";

    /** The bound of appeal_period_days after the ruling appeal-period-shortest (2026-12-19, night). */
    private const APPEAL_SHORTEST_BOUND = "        // Operator ruling 2026-12-19 (rubric appeal-time-limit): the days a party has to appeal a\n"
        ."        // closed case. 0 means no limit, which is also the reading of an empty value (the default).\n"
        ."        // Ten years is the ceiling, the longest term of a judge. Operator ruling 2026-12-19, night\n"
        ."        // (rubric appeal-period-shortest): a limit that is set is 7 days or more ('shortest').\n"
        ."        'appeal_period_days' => ['min' => 0, 'max' => 3650, 'shortest' => 7, 'citation' => 'Art. II \u{A7}8 \u{B7} as implemented'],\n";

    /** The one check of the same ruling in checkSettingChange. */
    private const APPEAL_SHORTEST_CHECK = "        // A bound with 'shortest': 0 means no limit; a limit that is set is not below 'shortest'.\n"
        ."        if (isset(\$bounds['shortest']) && \$value > 0 && \$value < \$bounds['shortest']) {\n"
        ."            throw new ConstitutionalViolation(__(':key = :value is too short. Set 0 for no limit, or a number of days from :shortest to :max.', ['key' => \$key, 'value' => \$value, 'shortest' => \$bounds['shortest'], 'max' => \$bounds['max']]),\n"
        ."                \$citation\n"
        ."            );\n"
        ."        }\n"
        ."\n";

    /** The one setting bound of the operator ruling mesh-handback-unreachable (2026-12-19, night), with its comment. */
    private const MESH_WAIT = "        // Ruling mesh-handback-unreachable (operator, 2026-12-19, night): the days a box waits\n"
        ."        // for a node that does not answer. The node operators agree on the value of the mesh\n"
        ."        // (MeshSettings, 7 days from the desk); a seated legislature may set another value for\n"
        ."        // its place here. Zero means no wait. The Template names no number.\n"
        ."        'mesh_unreachable_wait_days' => ['min' => 0, 'max' => 365, 'citation' => 'Art. V \u{A7}2 \u{B7} as implemented'],\n";

    /** The one setting bound of work row W-1059 (2026-12-20), with its comment. */
    private const JURY_TIME = "        // Work row W-1059 (desk, 2026-12-20): the days a jury has to vote when the judge sets no\n"
        ."        // time. The default is 7 (JuryVotes). The judge may set another time for a case. One day\n"
        ."        // is the floor; one year is the ceiling. The Template names no number.\n"
        ."        'jury_vote_default_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. IV \u{A7}4 \u{B7} as implemented'],\n";

    /** The bounds of the six settings of the operator ruling box-settings-constitutional (2026-12-19, night), with their comment. */
    private const INSTITUTION_BOUNDS = "        // Operator ruling 2026-12-19, night (rubric box-settings-constitutional): institutions start\n        // at once and scale with the real population. Each key is the count of confirmed residents at\n        // which the institution opens by itself (InstitutionBreakpoints holds the defaults; the sources\n        // are in docs/architecture/INSTITUTION_BREAKPOINTS.md). A legislature may create one earlier by\n        // an act. The last key is the smallest election board that takes over from the first board\n        // (default 3; a board is three people or more). The Template names no number.\n        'breakpoint_committees' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §2 · as implemented'],\n        'breakpoint_executive' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. III §1 · as implemented'],\n        'breakpoint_court' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. IV §1 · as implemented'],\n        'breakpoint_departments' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §9 · as implemented'],\n        'breakpoint_election_board' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §8 · as implemented'],\n        'election_board_min_members' => ['min' => 3, 'max' => 99, 'citation' => 'Art. II §8 · as implemented'],\n";

    /** The same ruling in ElectionLifecycleService: each pair is the text now and the text before (the box value that shortened an election). */
    private const NO_SHORT_ELECTION = [
        [" * The periods of an election are the constitutional settings on every box\n * (operator ruling 2026-12-19, night, rubric box-settings-constitutional).\n * No value of the box shortens them. A practice world and a tour keep\n * their own clock inside their own boundary.\n",
            " * Dev compression: config('cga.election_demo_compression') (minutes, > 0)\n * shrinks the default phase windows for demos — config, never data; the\n * approval_min_days floor is only ever bypassed via config.\n"],
        ["     * cutoff ≥ opens + approval_min_days floor is always enforced.\n",
            "     * cutoff ≥ opens + approval_min_days floor is enforced unless dev\n     * compression is configured.\n"],
        ["     * the approval_min_days floor always binds.\n     */\n    private function applySchedule(Election \$election, array \$dates): void\n    {\n        \$jid         = \$election->jurisdiction_id;\n",
            "     * the approval_min_days floor binds unless dev compression is\n     * configured (config, never data).\n     */\n    private function applySchedule(Election \$election, array \$dates): void\n    {\n        \$jid         = \$election->jurisdiction_id;\n        \$compression = (int) config('cga.election_demo_compression', 0);\n"],
        ["        \$approvalMinDays = \$this->approvalMinDays(\$jid);\n\n        if (\$cutoff->lt(\$opens->copy()->addDays(\$approvalMinDays))) {\n            throw new ConstitutionalViolation(\n                __('Finalist cutoff must fall at least :approvalMinDays days after the approval phase opens.', ['approvalMinDays' => \$approvalMinDays]),\n                'Art. II §2 · CGA open-ballot spec'\n            );\n        }\n",
            "        if (\$compression <= 0) {\n            \$approvalMinDays = \$this->approvalMinDays(\$jid);\n\n            if (\$cutoff->lt(\$opens->copy()->addDays(\$approvalMinDays))) {\n                throw new ConstitutionalViolation(\n                    __('Finalist cutoff must fall at least :approvalMinDays days after the approval phase opens.', ['approvalMinDays' => \$approvalMinDays]),\n                    'Art. II §2 · CGA open-ballot spec'\n                );\n            }\n        }\n"],
        ["     * one-day gap and runs ranked_window_days.\n",
            "     * one-day gap and runs ranked_window_days. Under dev compression every\n     * step is N minutes from now instead (config, never data).\n"],
        ["        \$opens  = \$opensAt !== null ? Carbon::instance(\$opensAt) : now();\n        \$base   = \$opens->isFuture() ? \$opens->copy() : now();\n        \$cutoff = \$base->copy()->addDays(\$this->approvalMinDays(\$jurisdictionId));\n        \$rOpen  = \$cutoff->copy()->addDays(self::RANKED_GAP_DAYS);\n        \$rClose = \$rOpen->copy()->addDays(\$this->rankedWindowDays(\$jurisdictionId));\n",
            "        \$compression = (int) config('cga.election_demo_compression', 0);\n        \$opens       = \$opensAt !== null ? Carbon::instance(\$opensAt) : now();\n\n        if (\$compression > 0) {\n            \$cutoff = now()->addMinutes(\$compression);\n            \$rOpen  = \$cutoff->copy()->addMinutes(\$compression);\n            \$rClose = \$rOpen->copy()->addMinutes(\$compression);\n        } else {\n            \$base   = \$opens->isFuture() ? \$opens->copy() : now();\n            \$cutoff = \$base->copy()->addDays(\$this->approvalMinDays(\$jurisdictionId));\n            \$rOpen  = \$cutoff->copy()->addDays(self::RANKED_GAP_DAYS);\n            \$rClose = \$rOpen->copy()->addDays(\$this->rankedWindowDays(\$jurisdictionId));\n        }\n"],
    ];

    /** The one setting bound of work row W-1069 (2026-12-20), with its comment. */
    private const RESIDENT_VERIFICATION = "        // Work row W-1069 (desk, 2026-12-20, rubric residency-who-verifies): the number of verified\n"
        ."        // residents who vouch for a person before that person is verified (default 2,\n"
        ."        // ResidentVerification). A verification removes the wait above and nothing else: it is\n"
        ."        // never a condition of the vote or of candidacy (Art. I). The Template names no number.\n"
        ."        'residency_vouchers_required' => ['min' => 1, 'max' => 20, 'citation' => 'Art. I \u{B7} as implemented'],\n";

    /** The two unmarked changes of waves U and V (work rows W-0714 and W-0918): [text now, text before]. */
    private const WAVE_V_COMMENT = [
        "     * currency's identity, not a lever, and they change through a currency\n     * definition act of the root (CurrencyService::define) rather than F-LEG-031. SETTING_BOUNDS\n",
        "     * currency's identity, not a lever, and they change through F-LEG-040\n     * (Currency Definition, root-only) rather than F-LEG-031. SETTING_BOUNDS\n",
    ];

    private const WAVE_V_SIGNAL = "            // Work row W-0918: a ballot window that opens reaches the residents who may vote, after the commit.\n"
        ."            if (in_array(\$to, [Election::STATUS_APPROVAL_OPEN, Election::STATUS_RANKED_OPEN], true)) {\n"
        ."                \\App\\Services\\Notifier\\CivicSignals::after('ballotOpened', (string) \$fresh->id);\n"
        ."            }\n"
        ."\n";

    /** The one block of work row W-0712 (2026-12-20) in checkSettingChange, with its comment. */
    private const TYPE_B_ZERO = "        // Work row W-0712 (operator ruling C5): a place may choose no Type B seats at all. The\n"
        ."        // value 0 passes only with the consent of the constituent places (the two-door\n"
        ."        // amendment). A filing without that consent is refused. The ladder of 5 to 2 is unchanged.\n"
        ."        if (\$key === 'type_b_seats_per_child' && (\$value === 0 || \$value === 0.0)) {\n"
        ."            if ((\$payload['requires_constituent_consent'] ?? false) !== true) {\n"
        ."                throw new ConstitutionalViolation(__('Zero Type B seats needs the consent of a supermajority of the constituent places. A single legislature cannot set it alone.'),\n"
        ."                    'Art. V \u{A7}3'\n"
        ."                );\n"
        ."            }\n"
        ."\n"
        ."            return;\n"
        ."        }\n"
        ."\n";

    /** The one block of the operator ruling zero-panel-seats-serving-members (2026-12-20) in racePlan, with its comment. */
    private const PANEL_SEATS_END = "        // Work row W-0712, operator ruling 2026-12-20 (rubric zero-panel-seats-serving-members):\n"
        ."        // a place that chose no Type B seats elects none, also while its panel members still\n"
        ."        // serve. Their seats end at the next general election (PanelSeatsEnd).\n"
        ."        if (\$typeB > 0 && \\App\\Services\\Legislature\\TypeBResize::choseZero((string) \$legislature->jurisdiction_id)) {\n"
        ."            \$typeB = 0;\n"
        ."        }\n"
        ."\n";

    /** The two amounts of the refusal of a monopoly acquisition: [text now, text before]. */
    private const READER_NUMBERS = [
        ["'compensation' => \\App\\Support\\ReaderLanguage::number(\$compensation, 2)", "'compensation' => number_format(\$compensation, 2)"],
        ["'floor' => \\App\\Support\\ReaderLanguage::number(\$floor, 2)", "'floor' => number_format(\$floor, 2)"],
    ];

    /** The three methods of work row W-0670 (2026-12-22) in DistrictingService, with their comments. */
    private const ROW_READER_METHODS = <<<'PHP'
    /**
     * The three row reads of the seat cascade, each in one method, so the districts map page can
     * answer the same questions from indexes (Districting\DistrictPageSeats, W-0670). The rows are
     * the contract: a reader changes where a row is read from, never which rows or values it holds.
     */
    protected function cascadeChildRows(string $scopeId): \Illuminate\Support\Collection
    {
        return DB::table('jurisdictions')
            ->where('parent_id', $scopeId)
            ->whereNull('deleted_at')
            ->get(['id', 'population', DB::raw('(geom IS NOT NULL) AS has_geom')]);
    }

    /** The live row (id, parent_id, population) of one jurisdiction, or null. */
    protected function seatSelfRow(string $jurisdictionId): ?object
    {
        return DB::table('jurisdictions')
            ->where('id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->first(['id', 'parent_id', 'population']);
    }

    /** The lawful seats (bonus left out) of the district that holds this jurisdiction, or null. */
    protected function memberSeatRow(string $jurisdictionId, string $legislatureId, ?string $mapId): ?object
    {
        $sql = "
            SELECT (ld.seats - COALESCE(ld.bonus_seats, 0)) AS seats
              FROM legislature_districts ld
              JOIN legislature_district_jurisdictions ldj
                ON ldj.district_id = ld.id
              LEFT JOIN legislature_district_maps m
                ON m.id = ld.map_id
             WHERE ldj.jurisdiction_id = ?
               AND ld.legislature_id  = ?
               AND ld.deleted_at IS NULL
               AND " . ($mapId !== null
                    ? 'ld.map_id = ?'
                    // LEFT JOIN, and map-less districts still count: a district
                    // with no map_id predates the versioned-map era (and is what
                    // the reflection fixtures build). Excluding it would not fix
                    // a stale budget, it would erase a live one.
                    : "(m.id IS NULL OR (m.deleted_at IS NULL AND m.status <> 'archived'))") . "
             ORDER BY ld.seats DESC LIMIT 1
        ";
        $bindings = $mapId !== null
            ? [$jurisdictionId, $legislatureId, $mapId]
            : [$jurisdictionId, $legislatureId];

        return DB::selectOne($sql, $bindings);
    }


PHP;

    /** The three calls of the methods, each with the read that stood in its place before. */
    private const ROW_READER_CALLS = [
        [
            "        \$self = \$this->seatSelfRow(\$jurisdictionId);\n",
            "        \$self = DB::table('jurisdictions')\n"
            ."            ->where('id', \$jurisdictionId)\n"
            ."            ->whereNull('deleted_at')\n"
            ."            ->first(['id', 'parent_id', 'population']);\n",
        ],
        [
            "        \$children = \$this->cascadeChildRows(\$scopeId);\n",
            "        \$children = DB::table('jurisdictions')\n"
            ."            ->where('parent_id', \$scopeId)\n"
            ."            ->whereNull('deleted_at')\n"
            ."            ->get(['id', 'population', DB::raw('(geom IS NOT NULL) AS has_geom')]);\n",
        ],
    ];

    private function surface(bool $withoutTranslatorShim, bool $withoutCacheFlush, bool $withoutTinyThreshold, bool $withoutFloorVoteHours = true, bool $withoutLifecycleStep = true, bool $withoutAppealPeriod = true, bool $withoutAppealShortest = true, bool $withoutVotesAndBodies = true, bool $withoutMeshWait = true, bool $withoutJuryTime = true, bool $withoutInstitutions = true, bool $withoutResidentVerification = true, bool $withoutWaveV = true, bool $withoutTypeBZero = true, bool $withoutPanelSeatsEnd = true, bool $withoutRowReaders = true, bool $withoutReaderNumbers = true): string
    {
        $hash = hash_init('sha256');
        foreach ((new ConstitutionalVersionService())->surfaceFiles() as $file) {
            // 2026-12-19: before this step the list named a file that did not exist, so the
            // election lifecycle service was not part of the fingerprint.
            if ($withoutLifecycleStep && $file === 'app/Services/ElectionLifecycleService.php') {
                continue;
            }
            $body = str_replace("\r\n", "\n", file_get_contents(base_path($file)));
            if ($withoutInstitutions && $file === 'app/Services/ElectionLifecycleService.php') {
                // The earlier text comes back: the box value that shortened an election. No other line.
                foreach (self::NO_SHORT_ELECTION as [$now, $before]) {
                    self::assertSame(1, substr_count($body, $now));
                    $body = str_replace($now, $before, $body);
                }
                self::assertSame(3, substr_count($body, "config('cga.election_demo_compression'"));
            }
            if ($withoutPanelSeatsEnd && $file === 'app/Services/ElectionLifecycleService.php') {
                // The one block of racePlan for a place with no Type B seats: seven lines, no other line.
                self::assertSame(1, substr_count($body, self::PANEL_SEATS_END));
                self::assertSame(1, substr_count($body, 'choseZero'));
                $body = str_replace(self::PANEL_SEATS_END, '', $body);
            }
            if ($withoutWaveV && $file === 'app/Services/ElectionLifecycleService.php') {
                // The one signal of work row W-0918: five lines, no other line.
                self::assertSame(1, substr_count($body, self::WAVE_V_SIGNAL));
                self::assertSame(1, substr_count($body, 'CivicSignals'));
                $body = str_replace(self::WAVE_V_SIGNAL, '', $body);
            }
            if ($file === 'app/Services/ConstitutionalValidator.php') {
                if ($withoutReaderNumbers) {
                    // The two amounts of one refusal: one line, no other line.
                    foreach (self::READER_NUMBERS as [$now, $before]) {
                        self::assertSame(1, substr_count($body, $now));
                        $body = str_replace($now, $before, $body);
                    }
                    self::assertSame(0, substr_count($body, 'ReaderLanguage'));
                }
                if ($withoutWaveV) {
                    // Two comment lines of work row W-0714. No line of code.
                    self::assertSame(1, substr_count($body, self::WAVE_V_COMMENT[0]));
                    $body = str_replace(self::WAVE_V_COMMENT[0], self::WAVE_V_COMMENT[1], $body);
                }
                if ($withoutTypeBZero) {
                    // The one block for the value 0 of type_b_seats_per_child: thirteen lines, no other line.
                    self::assertSame(1, substr_count($body, self::TYPE_B_ZERO));
                    self::assertSame(0, substr_count(str_replace(self::TYPE_B_ZERO, '', $body), 'Zero Type B seats'));
                    $body = str_replace(self::TYPE_B_ZERO, '', $body);
                }
                if ($withoutResidentVerification) {
                    // The bound of the new setting residency_vouchers_required: five lines, no other line.
                    self::assertSame(1, substr_count($body, self::RESIDENT_VERIFICATION));
                    self::assertSame(1, substr_count($body, 'residency_vouchers_required'));
                    $body = str_replace(self::RESIDENT_VERIFICATION, '', $body);
                }
                if ($withoutJuryTime) {
                    // The bound of the new setting jury_vote_default_days: four lines, no other line.
                    self::assertSame(1, substr_count($body, self::JURY_TIME));
                    self::assertSame(1, substr_count($body, 'jury_vote_default_days'));
                    $body = str_replace(self::JURY_TIME, '', $body);
                }
                if ($withoutInstitutions) {
                    // The bounds of the six new settings: twelve lines, no other line.
                    self::assertSame(1, substr_count($body, self::INSTITUTION_BOUNDS));
                    foreach (['breakpoint_committees', 'breakpoint_executive', 'breakpoint_court', 'breakpoint_departments', 'breakpoint_election_board', 'election_board_min_members'] as $key) {
                        self::assertSame(1, substr_count($body, $key));
                    }
                    $body = str_replace(self::INSTITUTION_BOUNDS, '', $body);
                }
                if ($withoutMeshWait) {
                    // The bound of the new setting mesh_unreachable_wait_days: five lines, no other line.
                    self::assertSame(1, substr_count($body, self::MESH_WAIT));
                    self::assertSame(1, substr_count($body, 'mesh_unreachable_wait_days'));
                    $body = str_replace(self::MESH_WAIT, '', $body);
                }
                if ($withoutVotesAndBodies) {
                    // The bounds of the four new settings: nine lines, no other line.
                    self::assertSame(1, substr_count($body, self::VOTES_AND_BODIES));
                    foreach (['body_vote_hours', 'speaker_open_vote_power', 'waiting_question_days', 'waiting_question_minority_pct'] as $key) {
                        self::assertSame(1, substr_count($body, $key));
                    }
                    $body = str_replace(self::VOTES_AND_BODIES, '', $body);
                }
                if ($withoutAppealShortest) {
                    // The earlier bound lines come back and the one check goes out. No other line.
                    self::assertSame(1, substr_count($body, self::APPEAL_SHORTEST_BOUND));
                    self::assertSame(1, substr_count($body, self::APPEAL_SHORTEST_CHECK));
                    $body = str_replace([self::APPEAL_SHORTEST_BOUND, self::APPEAL_SHORTEST_CHECK], [self::APPEAL_PERIOD, ''], $body);
                    self::assertSame(0, substr_count($body, 'shortest'), 'no other line of the file reads the new key');
                }
                if ($withoutAppealPeriod) {
                    // The bound of the new setting appeal_period_days: four lines, no other line.
                    self::assertSame(1, substr_count($body, self::APPEAL_PERIOD));
                    self::assertSame(1, substr_count($body, 'appeal_period_days'));
                    $body = str_replace(self::APPEAL_PERIOD, '', $body);
                }
                if ($withoutLifecycleStep) {
                    // The bound of the new setting bill_readings: three lines, no other line.
                    self::assertSame(1, substr_count($body, self::BILL_READINGS));
                    self::assertSame(1, substr_count($body, 'bill_readings'));
                    $body = str_replace(self::BILL_READINGS, '', $body);
                }
                if ($withoutFloorVoteHours) {
                    // The one added setting bound. Nothing else of the file differs.
                    self::assertSame(1, substr_count($body, self::FLOOR_VOTE_HOURS));
                    self::assertSame(1, substr_count($body, 'floor_vote_hours'));
                    $body = str_replace(self::FLOOR_VOTE_HOURS, '', $body);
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
            if ($file === 'app/Services/DistrictingService.php' && $withoutRowReaders) {
                // 3b648cc26 (W-0670): three methods go out and the three reads come back in
                // their places, each with the statement the method holds. No other line.
                self::assertSame(1, substr_count($body, self::ROW_READER_METHODS));
                $methods = self::ROW_READER_METHODS;
                $body = str_replace($methods, '', $body);
                foreach (self::ROW_READER_CALLS as [$now, $before]) {
                    self::assertSame(1, substr_count($body, $now));
                    // The read that comes back is the statement of the method, word for word.
                    self::assertSame(1, substr_count($methods, str_replace(['$self = ', '$children = '], 'return ', $before)));
                    $body = str_replace($now, $before, $body);
                }
                // The third read: the statement of memberSeatRow, with its result kept in $row.
                $from = strpos($methods, '        $sql = "');
                $to = strpos($methods, "\n        return DB::selectOne(\$sql, \$bindings);");
                self::assertTrue($from !== false && $to !== false && $to > $from);
                $call = "        \$row = \$this->memberSeatRow(\$jurisdictionId, \$legislatureId, \$mapId);\n";
                self::assertSame(1, substr_count($body, $call));
                $body = str_replace($call, substr($methods, $from, $to - $from)."        \$row = DB::selectOne(\$sql, \$bindings);\n", $body);
                foreach (['cascadeChildRows', 'seatSelfRow', 'memberSeatRow', 'W-0670'] as $word) {
                    self::assertSame(0, substr_count($body, $word), 'no other line of the file names '.$word);
                }
            }
            hash_update($hash, $file."\n".$body."\0");
        }

        return 'cv1.'.substr(hash_final($hash), 0, 32);
    }
}
