<?php

namespace App\Services;

/**
 * G-VER — the DERIVED `constitutional_version`: a hash of the hardened-compute
 * surface (the files whose change alters HOW the constitution COUNTS — STV/Droop/
 * Gregory transfers, RCV, the supermajority formula, the nearest-rounding seat
 * apportionment, the Art. III §6 co-determination math, the finalist cutoff).
 * Because it is derived,
 * it can NEVER drift from reality: any change to that surface changes the version
 * automatically, so a real vote-math change cannot ship as a mere app_release and
 * slip past the upgrade-agreement + freeze (G-VER's whole reason to exist).
 *
 * Two instances with the same constitutional_version provably count identically;
 * a different value means a hardened rule moved and demands agreement (Meters A/B/C).
 *
 * Cross-platform determinism is load-bearing: Box A (Windows host) and a Linux Pi
 * must derive the SAME hash from identical code, so contents are CRLF→LF-normalized
 * and the file list is sorted by a forward-slash relative path before hashing.
 */
class ConstitutionalVersionService
{
    /**
     * The hardened-compute surface. Directories expand to their *.php files.
     * Extend this as new hardened compute lands — the derived version follows.
     */
    public const HARDENED_SURFACE = [
        'app/Domain/Counting',
        'app/Services/VoteCountingService.php',
        'app/Services/ConstitutionalValidator.php',
        'app/Services/DistrictingService.php',
        // The service of election triggers and cycles. It replaced ElectionTriggerService, which
        // no longer exists (operator ruling 2026-12-19, rubric fingerprint-election-lifecycle).
        'app/Services/ElectionLifecycleService.php',
        'app/Services/ApprovalService.php',
        'app/Services/Organizations/CoDeterminationService.php',
    ];

    private static ?string $cached = null;

    /**
     * The reviewed fingerprints of the hardened surface, oldest first. A change
     * to the surface that is not in this list fails closed.
     *
     *  - PRE_D021: before the tiny-chamber ruling.
     *  - D021 (2026-09-20): changed ONLY supermajority(1/2), not STV, candidacy,
     *    seat allocation, or certification math.
     *  - CACHE_FLUSH (fb1a33928, 2026-11-01): four lines of DistrictingService
     *    that clear the cached district layer call GeojsonDurableCache
     *    ::flushLegislature in place of Cache::tags(...)->flush(). No seat, count
     *    or threshold line changed. The fingerprint was not recorded with that
     *    commit; it is recorded here (2026-12-18).
     *  - TRANSLATOR_SAFE (2026-12-18): ConstitutionalValidator gained the
     *    namespace-level __() at the top of the file, so a refusal is thrown
     *    with or without a translator. No rule, bound or threshold changed.
     *  - FLOOR_VOTE_HOURS (2026-12-19, operator ruling floor-vote-closing):
     *    ConstitutionalValidator::SETTING_BOUNDS gained one amendable setting,
     *    floor_vote_hours (the hours a floor vote stays open). No count,
     *    threshold or existing bound changed, so every election counts as before.
     *  - ELECTION_LIFECYCLE (2026-12-19, operator ruling fingerprint-election-lifecycle):
     *    two changes, no changed rule. (1) The list above named ElectionTriggerService,
     *    a file that no longer exists and so added nothing to the fingerprint; it now
     *    names its replacement, ElectionLifecycleService, and that file is part of the
     *    fingerprint from this step on. (2) ConstitutionalValidator gained the bound
     *    of one NEW setting, bill_readings (ruling bill-readings); no existing bound,
     *    count or threshold moved.
     *  - APPEAL_PERIOD (2026-12-19, operator ruling appeal-time-limit):
     *    ConstitutionalValidator::SETTING_BOUNDS gained the bound of one NEW setting,
     *    appeal_period_days (the days to appeal a closed case). No existing bound,
     *    count or threshold moved, so every election counts as before.
     *  - VOTES_AND_BODIES (2026-12-19, night, operator rulings vote-closing-committee-board,
     *    speaker-early-close and waiting-question-timer): ConstitutionalValidator::SETTING_BOUNDS
     *    gained the bounds of four NEW settings (body_vote_hours, speaker_open_vote_power,
     *    waiting_question_days, waiting_question_minority_pct). No existing bound, count or
     *    threshold moved, so every election counts as before.
     *  - APPEAL_SHORTEST (2026-12-19, night, operator ruling appeal-period-shortest):
     *    the bound of appeal_period_days gained 'shortest' => 7, and checkSettingChange
     *    gained the one check that reads it: a limit that is set is 7 days or more, and
     *    0 (no limit) stays lawful and stays the default. No count or threshold of an
     *    election moved, so every election counts as before.
     *  - VOTES_BODIES_AND_APPEAL (2026-12-19, night, the join of wave Q): the surface holds the
     *    VOTES_AND_BODIES step and the APPEAL_SHORTEST step together. The two steps were made
     *    on two branches from APPEAL_PERIOD, so each has its own mark, and both stay compatible.
     *  - MESH_WAIT (2026-12-19, night, operator ruling mesh-handback-unreachable):
     *    ConstitutionalValidator gained the bound of the new setting
     *    mesh_unreachable_wait_days (the days a place waits for a node that does
     *    not answer). No existing bound, count or threshold moved.
     *  - WAVE_Q (2026-12-19, night, the join of wave Q): the surface holds the steps
     *    VOTES_AND_BODIES, APPEAL_SHORTEST and MESH_WAIT together. Each was made on its own
     *    branch from APPEAL_PERIOD, so each has its own mark, and all stay compatible.
     *  - JURY_TIME (2026-12-20, work row W-1059): ConstitutionalValidator::SETTING_BOUNDS gained
     *    the bound of one NEW setting, jury_vote_default_days (the days a jury has to vote when
     *    the judge sets no time). No existing bound, count or threshold moved, so every election
     *    counts as before.
     *  - INSTITUTIONS (2026-12-19, night, operator ruling box-settings-constitutional): two changes.
     *    (1) ConstitutionalValidator::SETTING_BOUNDS gained the bounds of six NEW settings (the five
     *    population breakpoints of the institutions and election_board_min_members). No existing
     *    bound moved. (2) ElectionLifecycleService no longer reads the box value that shortened
     *    the phases of an election: the periods are the constitutional settings on every box. No
     *    count, quota or threshold of an election moved, so every election counts as before.
     *  - WAVE_R (2026-12-20, the join of wave R): the surface holds the steps JURY_TIME and
     *    INSTITUTIONS together. Each was made on its own branch from WAVE_Q, so each has its
     *    own mark, and both stay compatible.
     *  - RESIDENT_VERIFICATION (2026-12-20, work row W-1069): ConstitutionalValidator::SETTING_BOUNDS
     *    gained the bound of one NEW setting, residency_vouchers_required (the vouchers that verify
     *    a resident). No existing bound, count or threshold moved, so every election counts as before.
     *  - WAVE_V (2026-12-20, recorded with work row W-0712): the surface as the joins of waves U
     *    and V left it. Two changes were made without a recorded mark, and no rule changed.
     *    (1) A comment of ConstitutionalValidator names CurrencyService::define in place of the
     *    form F-LEG-040 (work row W-0714). (2) ElectionLifecycleService::transition raises one
     *    signal to the residents after the commit when a ballot window opens (work row W-0918).
     *    No count, quota, bound or threshold moved, so every election counts as before.
     *  - TYPE_B_ZERO (2026-12-20, work row W-0712, operator ruling C5): checkSettingChange of
     *    ConstitutionalValidator gained one block. The value 0 of type_b_seats_per_child passes
     *    only with the consent of the constituent places and is refused without it. No bound,
     *    count or threshold of an election moved, so every election counts as before.
     *  - PANEL_SEATS_END (2026-12-22, work row W-0712, operator ruling
     *    zero-panel-seats-serving-members): ElectionLifecycleService::racePlan gained one block. A
     *    place that chose no Type B seats gets no Type B race, also while its panel members serve
     *    to the next general election. No count, quota, bound or threshold moved.
     *  - ROW_READERS (2026-12-22, work row W-0670): three row reads of DistrictingService moved
     *    into three protected methods (cascadeChildRows, seatSelfRow, memberSeatRow) with the
     *    same statements, so the districts map page can answer them from indexes.
     *    computeSeatBudget and giantChildrenForScope call the methods and read the same rows.
     *    No seat, count, quota, bound or threshold moved. The fingerprint was not recorded
     *    with that commit (3b648cc26); it is recorded here.
     *  - WAVE_XY (2026-12-22, the join of waves X and Y): the surface holds the steps
     *    PANEL_SEATS_END and ROW_READERS together. Each was made on its own branch from
     *    TYPE_B_ZERO, so each has its own mark, and both stay compatible.
     *
     * ElectionVersionCompatibilityTest proves each step: it reverses the named
     * lines and reproduces the fingerprint before them.
     *  - READER_NUMBERS (commit 8108dd2e5, 2026-12-23, recorded 2026-12-24): one refusal of
     *    ConstitutionalValidator writes its two amounts in the number format of the reader. The
     *    comparison of the two amounts did not change. No seat, count or threshold line changed.
     */
    public const FINGERPRINT_PRE_D021 = 'cv1.ac7230fe88c24e2fcd8f323f5e160b78';
    public const FINGERPRINT_D021 = 'cv1.35f8a64e89b09eda7046ff11a3d94f6c';
    public const FINGERPRINT_CACHE_FLUSH = 'cv1.86dfbbed5eaaeb3a85790a535c508616';
    public const FINGERPRINT_TRANSLATOR_SAFE = 'cv1.4aefb74ffb400d052f72a79b45477338';
    public const FINGERPRINT_FLOOR_VOTE_HOURS = 'cv1.e7394a4e3a53a5a68786540d13c9fff3';
    public const FINGERPRINT_ELECTION_LIFECYCLE = 'cv1.21746034a0105238e83e908187c8ed43';
    public const FINGERPRINT_APPEAL_PERIOD = 'cv1.8d1286a4948c7b741e4d715a2b8754b0';
    public const FINGERPRINT_VOTES_AND_BODIES = 'cv1.735ecaf3635f667fa0e5a2bc5a197b73';
    public const FINGERPRINT_APPEAL_SHORTEST = 'cv1.30a5c9e2ba4a9c90b9a8df25046d115d';
    public const FINGERPRINT_VOTES_BODIES_AND_APPEAL = 'cv1.5e43503712547a8da964a73444a87fcf';
    public const FINGERPRINT_MESH_WAIT = 'cv1.0f4dd58a9e41b2e5db8b1170dc1770cf';
    public const FINGERPRINT_WAVE_Q = 'cv1.69d806cf3b087492c1893e1f18be0c75';
    public const FINGERPRINT_JURY_TIME = 'cv1.d1525ce88a23a380ac32a51cc62bb6b7';
    public const FINGERPRINT_INSTITUTIONS = 'cv1.80194be8d87bd1733d1a21c80c2b5aee';
    public const FINGERPRINT_WAVE_R = 'cv1.61ed98d16b9a2eed116389e3b19f4990';
    public const FINGERPRINT_RESIDENT_VERIFICATION = 'cv1.3e20e1e63b000c56b12b88e620e55e26';
    public const FINGERPRINT_WAVE_V = 'cv1.1a2de01cf87909026221f685a815ef14';
    public const FINGERPRINT_TYPE_B_ZERO = 'cv1.1b6be733ea942591ffc2a7939b42492c';
    public const FINGERPRINT_PANEL_SEATS_END = 'cv1.4099f53ed3e1b0519b331fcbd3e27c88';
    public const FINGERPRINT_ROW_READERS = 'cv1.8b52feec96e68d64cb8ef731b03a30f5';
    public const FINGERPRINT_WAVE_XY = 'cv1.5959f2154daa5f9c0a27af99d92c678e';
    public const FINGERPRINT_READER_NUMBERS = 'cv1.0d5f79ca29da76caac115ea2a6aac81b';

    /** The reviewed fingerprint of the surface as it is now. */
    public const FINGERPRINT_CURRENT = self::FINGERPRINT_READER_NUMBERS;

    /**
     * May an election pinned at $pinned certify under the current surface.
     * The complete hardened-surface fingerprints pin the reviewed transitions;
     * any further surface edit fails closed.
     * This does NOT declare federation or legislative-vote compatibility.
     */
    public function permitsElectionCertification(?string $pinned, string $kind, string $method): bool
    {
        $current = $this->derive();
        if ($pinned === null || $pinned === $current) { return true; }
        if ($current !== self::FINGERPRINT_CURRENT) { return false; }

        // D021 and the steps after it hold the same election rules as the
        // current surface: the later steps changed no count and no threshold.
        // An election that carries one of these earlier marks therefore certifies.
        if (in_array($pinned, [self::FINGERPRINT_D021, self::FINGERPRINT_CACHE_FLUSH, self::FINGERPRINT_TRANSLATOR_SAFE, self::FINGERPRINT_FLOOR_VOTE_HOURS, self::FINGERPRINT_ELECTION_LIFECYCLE, self::FINGERPRINT_APPEAL_PERIOD, self::FINGERPRINT_VOTES_AND_BODIES, self::FINGERPRINT_APPEAL_SHORTEST, self::FINGERPRINT_VOTES_BODIES_AND_APPEAL, self::FINGERPRINT_MESH_WAIT, self::FINGERPRINT_WAVE_Q, self::FINGERPRINT_JURY_TIME, self::FINGERPRINT_INSTITUTIONS, self::FINGERPRINT_WAVE_R, self::FINGERPRINT_RESIDENT_VERIFICATION, self::FINGERPRINT_WAVE_V, self::FINGERPRINT_TYPE_B_ZERO, self::FINGERPRINT_PANEL_SEATS_END, self::FINGERPRINT_ROW_READERS, self::FINGERPRINT_WAVE_XY], true)) { return true; }

        // Across D021 itself only an STV general or special election is
        // unchanged (the tiny-chamber threshold is not part of its count).
        return $pinned === self::FINGERPRINT_PRE_D021
            && in_array($kind, ['general', 'special'], true)
            && $method === 'stv_droop';
    }

    /** The derived constitutional_version, e.g. `cv1.<32 hex>`. Memoized per process. */
    public function derive(): string
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $h = hash_init('sha256');
        foreach ($this->surfaceFiles() as $rel) {
            $contents = (string) @file_get_contents(base_path($rel));
            // Platform-independent: a Windows CRLF checkout must hash like a Linux LF one.
            $contents = str_replace("\r\n", "\n", $contents);
            hash_update($h, $rel."\n".$contents."\0");
        }

        return self::$cached = 'cv1.'.substr(hash_final($h), 0, 32);
    }

    /** Forget the memoized value (tests that mutate the surface on disk). */
    public function forget(): void
    {
        self::$cached = null;
    }

    /**
     * The hardened-surface files, as forward-slash relative paths, sorted +
     * de-duplicated (directories expanded to their *.php files).
     *
     * @return array<int,string>
     */
    public function surfaceFiles(): array
    {
        $files = [];

        foreach (self::HARDENED_SURFACE as $entry) {
            $abs = base_path($entry);

            if (is_dir($abs)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $files[] = $this->relative($file->getPathname());
                    }
                }
            } elseif (is_file($abs)) {
                $files[] = str_replace('\\', '/', $entry);
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    private function relative(string $absolute): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        return ltrim(str_replace($base, '', str_replace('\\', '/', $absolute)), '/');
    }
}
