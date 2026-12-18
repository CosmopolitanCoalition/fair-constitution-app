<?php

namespace App\Services\FirstStart;

use App\Models\User;
use App\Services\Node\FirstRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane S1: the one back-end owner of the first start (the full-screen welcome at /first-start).
 *
 * The step list and the branch logic live in the front end (resources/js/firstStart/steps.js). This
 * class keeps, per box and per person, the answers and the position, so a reload or a power cut
 * resumes at the same step. Table first_start_runs: holder 'box' for the box run, 'person:<id>' for a
 * person run.
 *
 * When it starts:
 *   - a box with no account and no finished setup: every page address leads here (forced());
 *   - a new person on a box that has an owner: the sign-up lands here, short version (mode 'person');
 *   - the owner runs it again from Settings (/first-start?again=1, mode 'owner');
 *   - a box that already has an owner and data is never forced here.
 * After the box run, the box continues on the existing setup path (/setup: kind, account, finish).
 */
class FirstStart
{
    public const PATH = '/first-start';

    public const MODE_BOX = 'box';

    public const MODE_OWNER = 'owner';

    public const MODE_PERSON = 'person';

    public const MODES = [self::MODE_BOX, self::MODE_OWNER, self::MODE_PERSON];

    /** A step id: the same pattern the front end uses. */
    public const STEP_ID = '/^[a-z][a-z0-9-]{0,39}$/';

    /** The largest answer kept for one step, in bytes of JSON. */
    public const MAX_ANSWER_BYTES = 8192;

    /**
     * The step classes that make a choice real. The key is the step id of steps.js.
     * A later step lane adds its class here.
     *
     * @var array<string, class-string<FirstStartStep>>
     */
    public const HANDLERS = [
        'language' => Steps\LanguageStep::class,
        'look' => Steps\AppearanceStep::class,
        'colours' => Steps\AppearanceStep::class,
        'size' => Steps\AppearanceStep::class,
        'hearing' => Steps\HearingStep::class,
        'assistant' => Steps\AssistantStep::class,
        'voice' => Steps\VoiceStep::class,
        // The two sound buttons in the corner of every screen (all sound, music).
        'sound' => Steps\SoundStep::class,
        // Lane S5: the steps after the assistant.
        'start' => Steps\StartStep::class,
        'ready' => Steps\ReadyStep::class,
        'accounts' => Steps\AccountsStep::class,
        'people' => Steps\PeopleStep::class,
        'orgstart' => Steps\OrgStartStep::class,
        'community' => Steps\CommunityStep::class,
    ];

    /**
     * The space home each answer of "What you want" opens at the end, in this order of preference.
     * A route that does not exist on this box is passed over; with none, the present home page.
     */
    public const SPACE_HOMES = [
        'household' => 'spaces.household',
        'org' => 'spaces.organizations',
        'business' => 'spaces.organizations',
        'community' => 'spaces.community',
        'trade' => 'spaces.community',
        'host' => 'spaces.community',
    ];

    /** Page addresses that stay open while the box run is forced. */
    private const OPEN_PATHS = ['first-start', 'login', 'logout', 'setup/bootstrap'];

    private static ?bool $tableReady = null;

    /** True when this box has the runs table. */
    public static function available(): bool
    {
        try {
            return self::$tableReady ??= Schema::hasTable('first_start_runs');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Forgets the cached table check. Tests call it after they make the table. */
    public static function forget(): void
    {
        self::$tableReady = null;
    }

    /**
     * True when this guest request must go to the first start: the box has no account, setup is not
     * finished and is not running the community wizard, and the box run is not finished.
     * A signed-in request is never forced.
     */
    public static function forced(Request $request): bool
    {
        if ($request->user() !== null || ! self::available() || ! self::boxOpen()) {
            return false;
        }

        return ! self::boxFinished();
    }

    /** True when the page address of the request stays open while the box run is forced. */
    public static function openPath(Request $request): bool
    {
        $path = trim($request->path(), '/');
        foreach (self::OPEN_PATHS as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /** True when the box has no account and setup is open on the personal path. */
    public static function boxOpen(): bool
    {
        if (FirstRun::anyAccount()) {
            return false;
        }
        $settings = FirstRun::peek();
        if ($settings === null) {
            return true;
        }

        return ! $settings->isSetupComplete() && FirstRun::open($settings);
    }

    /** True when the box run has reached its end. */
    public static function boxFinished(): bool
    {
        if (! self::available()) {
            return true;
        }
        try {
            return DB::table('first_start_runs')->where('holder', self::MODE_BOX)->whereNotNull('finished_at')->exists();
        } catch (\Throwable) {
            return true;
        }
    }

    /** The mode for this request, or null when the request may not run the first start. */
    public static function mode(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null) {
            return self::boxOpen() ? self::MODE_BOX : null;
        }

        return self::isOwner($user) ? self::MODE_OWNER : self::MODE_PERSON;
    }

    public static function isOwner(User $user): bool
    {
        if ((bool) $user->is_operator) {
            return true;
        }
        $settings = FirstRun::peek();

        return $settings !== null && (string) ($settings->first_run_owner_id ?? '') === (string) $user->id;
    }

    public static function context(Request $request): ?FirstStartContext
    {
        $mode = self::mode($request);

        return $mode === null ? null : new FirstStartContext($mode, $request->user(), $request);
    }

    public static function holder(FirstStartContext $ctx): string
    {
        return $ctx->mode === self::MODE_BOX ? self::MODE_BOX : 'person:'.$ctx->userId();
    }

    /** The handler of a step id, or null. */
    public static function handler(string $step): ?FirstStartStep
    {
        $class = self::HANDLERS[$step] ?? null;

        return $class === null ? null : app($class);
    }

    /**
     * The run of this context: mode, position, answers, finished. A person run that does not exist
     * yet is made. The owner's first run starts from the answers of the box run.
     *
     * @return array{mode: string, at: ?string, answers: array<string, mixed>, finished: bool}
     */
    public function run(FirstStartContext $ctx): array
    {
        $row = $this->row($ctx);

        return [
            'mode' => $ctx->mode,
            // The step list to follow. The owner made in the middle of the box run goes on with the box list.
            'flow' => $this->continuesBoxRun($ctx, $row) ? self::MODE_BOX : $ctx->mode,
            'at' => $row->at,
            'answers' => self::decode($row->answers),
            'finished' => $row->finished_at !== null,
        ];
    }

    /** Keeps the answer of one step. */
    public function saveAnswer(FirstStartContext $ctx, string $step, array $answer): array
    {
        $this->assertStep($step);
        $json = json_encode($answer, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_ANSWER_BYTES) {
            throw new \InvalidArgumentException('The answer is too large.');
        }
        $row = $this->row($ctx);
        $answers = self::decode($row->answers);
        $answers[$step] = $answer;
        $this->write($row->id, ['answers' => json_encode($answers, JSON_UNESCAPED_UNICODE)]);
        // Lane S7: one setup story. The answer closes the setup steps it covers (SetupClosure::CLOSES).
        app(SetupClosure::class)->close($ctx, $step, $answer);

        return $this->run($ctx);
    }

    /** Keeps the position: the step on screen now. */
    public function moveTo(FirstStartContext $ctx, string $step): array
    {
        $this->assertStep($step);
        $row = $this->row($ctx);
        if ($row->at !== $step) {
            $this->write($row->id, ['at' => $step]);
        }

        return $this->run($ctx);
    }

    /**
     * Ends the run. Answers the address to open next:
     *   - a box run with no person yet continues on the setup path (/setup);
     *   - a new person goes to getting to know the assistant when the box offers it;
     *   - else the home of the space that fits the answers of "What you want" (SPACE_HOMES),
     *     or the present home page.
     * The owner who finishes the run that began as the box run ends the box run too.
     */
    public function finish(FirstStartContext $ctx): string
    {
        $row = $this->row($ctx);
        $continued = $this->continuesBoxRun($ctx, $row);
        $this->write($row->id, ['finished_at' => now()]);
        if ($continued) {
            DB::table('first_start_runs')->where('holder', self::MODE_BOX)->whereNull('finished_at')->update(['finished_at' => now(), 'updated_at' => now()]);
        }
        if ($ctx->mode === self::MODE_BOX) {
            return '/setup';
        }
        if ($ctx->mode === self::MODE_PERSON) {
            try {
                if (app(\App\Services\Assistant\NodeAssistant::class)->offersFirstStep()) {
                    return \App\Support\SetupRun::STEP_PATH.'S1.5';
                }
            } catch (\Throwable) {
                // No assistant setting: the home page.
            }
        }

        return self::homeFor(self::decode($row->answers));
    }

    /** The home to open at the end, from the answers of "What you want". */
    public static function homeFor(array $answers): string
    {
        $uses = (array) ($answers['uses']['uses'] ?? FirstStartUses::stored());
        foreach (self::SPACE_HOMES as $use => $route) {
            if (in_array($use, $uses, true) && \Illuminate\Support\Facades\Route::has($route)) {
                return route($route, [], false);
            }
        }

        return \App\Support\HomePage::PATH;
    }

    /**
     * True when this is the owner's run that goes on from the box run: the box run exists and is not
     * finished, and this owner run is not finished either.
     */
    private function continuesBoxRun(FirstStartContext $ctx, object $row): bool
    {
        if ($ctx->mode !== self::MODE_OWNER || $row->finished_at !== null) {
            return false;
        }

        return DB::table('first_start_runs')->where('holder', self::MODE_BOX)->whereNull('finished_at')->exists();
    }

    /** Starts the run again from the first step. The answers stay, so each step shows the earlier choice. */
    public function restart(FirstStartContext $ctx): array
    {
        $row = $this->row($ctx);
        $this->write($row->id, ['at' => null, 'finished_at' => null]);

        return $this->run($ctx);
    }

    /**
     * The first person of the box (the owner) takes the answers of the box run: each step with a
     * handler applies its kept answer again as the person's own. Safe to call twice.
     */
    public function adopt(User $user): void
    {
        if (! self::available()) {
            return;
        }
        $box = DB::table('first_start_runs')->where('holder', self::MODE_BOX)->first();
        if ($box === null) {
            return;
        }
        $answers = self::decode($box->answers);
        $ctx = new FirstStartContext(self::isOwner($user) ? self::MODE_OWNER : self::MODE_PERSON, $user, null);
        $closure = app(SetupClosure::class);
        foreach ($answers as $step => $answer) {
            $handler = is_array($answer) ? self::handler((string) $step) : null;
            if ($handler !== null) {
                rescue(fn () => $handler->apply($ctx, $answer), null, false);
            }
            if (is_array($answer)) {
                $closure->close($ctx, (string) $step, $answer);
            }
        }
        $holder = self::holder($ctx);
        if (! DB::table('first_start_runs')->where('holder', $holder)->exists()) {
            // The position goes over too: the owner made in the middle of the box run (the Who screen,
            // or a restore that brought the people back) resumes on the same screen after a reload.
            DB::table('first_start_runs')->insert([
                'id' => (string) Str::uuid(), 'holder' => $holder, 'user_id' => (string) $user->id, 'mode' => $ctx->mode,
                'at' => $box->at, 'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
                'finished_at' => $box->finished_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Lane S7: a restore on a new box brought the people of the backup back. The box run keeps the
     * answer of the restore screen and ends: the people sign in with their earlier accounts, and the
     * owner who opens the first start again sees the restore as done. Safe to call twice.
     */
    public function restoredBox(): void
    {
        if (! self::available()) {
            return;
        }
        $box = DB::table('first_start_runs')->where('holder', self::MODE_BOX)->first();
        if ($box === null) {
            $id = (string) Str::uuid();
            DB::table('first_start_runs')->insertOrIgnore([
                'id' => $id, 'holder' => self::MODE_BOX, 'user_id' => null, 'mode' => self::MODE_BOX,
                'at' => 'restore', 'answers' => json_encode([]), 'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $box = DB::table('first_start_runs')->where('holder', self::MODE_BOX)->first();
        }
        $answers = self::decode($box->answers);
        $answers['start'] ??= ['choice' => 'restore'];
        $answers['restore'] = ['restored' => true] + (is_array($answers['restore'] ?? null) ? $answers['restore'] : []);
        $answers['restore']['restored'] = true;
        $this->write($box->id, ['answers' => json_encode($answers, JSON_UNESCAPED_UNICODE), 'at' => 'restore', 'finished_at' => $box->finished_at ?? now()]);
    }

    private function row(FirstStartContext $ctx): object
    {
        $holder = self::holder($ctx);
        $row = DB::table('first_start_runs')->where('holder', $holder)->first();
        if ($row !== null) {
            return $row;
        }
        if ($ctx->mode === self::MODE_OWNER && $ctx->user !== null) {
            $this->adopt($ctx->user);
            $row = DB::table('first_start_runs')->where('holder', $holder)->first();
            if ($row !== null) {
                return $row;
            }
        }
        $id = (string) Str::uuid();
        DB::table('first_start_runs')->insertOrIgnore([
            'id' => $id, 'holder' => $holder, 'user_id' => $ctx->userId(), 'mode' => $ctx->mode,
            'at' => null, 'answers' => json_encode([]), 'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('first_start_runs')->where('holder', $holder)->first();
    }

    private function write(string $id, array $values): void
    {
        DB::table('first_start_runs')->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    private function assertStep(string $step): void
    {
        if (! preg_match(self::STEP_ID, $step)) {
            throw new \InvalidArgumentException('Unknown step.');
        }
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $v = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($v) ? $v : [];
    }
}
