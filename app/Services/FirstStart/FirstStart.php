<?php

namespace App\Services\FirstStart;

use App\Models\User;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRuns;
use App\Services\Node\FirstRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane S1: the one back-end owner of the first start (the full-screen welcome at /first-start).
 *
 * Lane GF7: the first start is a guided flow. Its step list is resources/flows/first-start.json, its
 * page is the flow page (Pages/Flows/Run.vue, presentation "welcome"), its runs are rows of
 * flow_runs (flow_id 'first-start'), and the engine keeps the position and decides Next and Back
 * (App\Services\Flows\FlowRuns). FirstStartHost joins this class to the engine. This class holds
 * what only the first start knows: when it must show, who the owner is, the step classes that make
 * a choice real, the hand-over of the box run to the first person, and the home opened at the end.
 *
 * When it starts:
 *   - a box with no account and no finished setup: every page address leads here (forced());
 *   - a new person on a box that has an owner: the sign-up lands here, short version (variant 'person');
 *   - the owner runs it again from Settings (/first-start?again=1, variant 'owner');
 *   - a box that already has an owner and data is never forced here.
 * After the box run, the box continues on the existing setup path (/setup: kind, account, finish).
 *
 * The run before sign-in: holder 'box', variant 'box', bound to the one device that started it
 * (App\Services\Flows\BoxClaim). When the first person is made, the run is handed to that person
 * (adopt): the same row, now keyed to the person, with the claim cleared.
 */
class FirstStart
{
    public const PATH = '/first-start';

    public const MODE_BOX = 'box';

    public const MODE_OWNER = 'owner';

    public const MODE_PERSON = 'person';

    public const MODES = [self::MODE_BOX, self::MODE_OWNER, self::MODE_PERSON];

    /** The id of the flow file: resources/flows/first-start.json. */
    public const FLOW = 'first-start';

    /**
     * The step classes that make a choice real. The key is the step id of the flow file.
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

    /** True when this box has the runs table. */
    public static function available(): bool
    {
        return FlowRuns::available();
    }

    /** Forgets the cached table check. Tests call it after they make the table. */
    public static function forget(): void
    {
        FlowRuns::forget();
    }

    /** The runs of the first start: real runs of the flow, with no subject. */
    public static function runs(): \Illuminate\Database\Query\Builder
    {
        return DB::table(FlowRuns::TABLE)->where('flow_id', self::FLOW)->where('mode', 'real')->where('subject_ref', '');
    }

    /** The run the box holds before any account, or null. */
    public static function boxRun(): ?object
    {
        return self::available() ? self::runs()->where('holder', FlowHolder::BOX)->first() : null;
    }

    /** The first-start run of a person, or null. */
    public static function runOf(string $userId): ?object
    {
        return self::available() ? self::runs()->where('holder', 'person:'.$userId)->first() : null;
    }

    /** The answers of a person's first-start run, by step id. */
    public static function answersOf(?string $userId): array
    {
        $row = $userId === null ? self::boxRun() : self::runOf($userId);

        return $row === null ? [] : FlowRuns::decode($row->answers);
    }

    /**
     * True when this request may do what only the device that runs the box's setup may do (make the
     * owner, join, restore): no device has the box run, or this one has it, or its claim is old.
     */
    public static function deviceFree(Request $request): bool
    {
        try {
            return BoxClaim::mayRead($request, self::boxRun());
        } catch (\Throwable) {
            return true;
        }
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

    /**
     * True when the owner of the box is still in the middle of the first start. Another page (a wrong click, a
     * restart of the box) then leads back to it, and not to the older setup pages.
     */
    public static function midRun(?User $user): bool
    {
        if ($user === null || ! self::available() || ! self::isOwner($user)) {
            return false;
        }
        $run = self::runOf((string) $user->id) ?? self::boxRun();

        return $run !== null && $run->finished_at === null;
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

    /** The language chosen in the installer of this box (.env CGA_SETUP_LANG), or null. */
    public static function installerLanguage(): ?string
    {
        $set = config('app.setup_locale');

        return is_string($set) && in_array($set, \App\Http\Middleware\SetLocale::supported(), true) ? $set : null;
    }

    /**
     * The language of a box that has no account yet: the one kept in the first start, else the one of
     * the installer. Null on any other box, so a visitor there gets the language of their browser.
     */
    public static function openLanguage(): ?string
    {
        $set = self::installerLanguage();
        if ($set === null) {
            return null;
        }
        try {
            if (! self::boxOpen()) {
                return null;
            }
            $settings = FirstRun::available() ? FirstRun::peek() : null;
            $kept = $settings === null ? null : (FirstRun::record($settings)['language'] ?? null);

            return is_string($kept) && in_array($kept, \App\Http\Middleware\SetLocale::supported(), true) ? $kept : $set;
        } catch (\Throwable) {
            return $set; // no database yet: this box is in its first start
        }
    }

    /** True when the box run has reached its end. */
    public static function boxFinished(): bool
    {
        if (! self::available()) {
            return true;
        }
        try {
            return self::runs()->where('holder', FlowHolder::BOX)->whereNotNull('finished_at')->exists();
        } catch (\Throwable) {
            return true;
        }
    }

    /** The variant of the flow a person follows: the owner of the box, or another person. */
    public static function variantOf(User $user): string
    {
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

    /** The handler of a step id, or null. */
    public static function handler(string $step): ?FirstStartStep
    {
        $class = self::HANDLERS[$step] ?? null;

        return $class === null ? null : app($class);
    }

    /**
     * The address a finished run opens:
     *   - a box run with no person yet continues on the setup path (/setup);
     *   - a new person goes to getting to know the assistant when the box offers it;
     *   - else the home of the space that fits the answers of "What you want" (SPACE_HOMES),
     *     or the present home page.
     */
    public static function nextFor(?User $user, array $answers): string
    {
        if ($user === null) {
            return '/setup';
        }
        if (! self::isOwner($user)) {
            try {
                if (app(\App\Services\Assistant\NodeAssistant::class)->offersFirstStep()) {
                    return \App\Support\SetupRun::STEP_PATH.'S1.5';
                }
            } catch (\Throwable) {
                // No assistant setting: the home page.
            }
        }

        return self::homeFor($answers);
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
     * The hand-over. The first person of the box (the owner) takes the run the box held: each step
     * with a handler applies its kept answer again as the person's own, and the run itself (answers,
     * position, the list it follows) becomes the person's run. The claim of the device is cleared:
     * from here the run is keyed to the person. Safe to call twice.
     */
    public function adopt(User $user): void
    {
        if (! self::available()) {
            return;
        }
        $box = self::boxRun();
        if ($box === null) {
            return;
        }
        $answers = FlowRuns::decode($box->answers);
        $ctx = new FirstStartContext(self::variantOf($user), $user, null);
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
        if (self::runOf((string) $user->id) !== null) {
            return;
        }
        // The position goes over too: the owner made in the middle of the box run (the Who screen,
        // or a restore that brought the people back) resumes on the same screen after a reload. An
        // The run keeps the box list; a finished one follows the person's own list when it starts again
        // (FlowRuns::restart).
        self::runs()->where('id', $box->id)->where('holder', FlowHolder::BOX)->update([
            'holder' => 'person:'.$user->id, 'user_id' => (string) $user->id,
            'variant' => self::MODE_BOX,
            'updated_at' => now(),
        ] + BoxClaim::handedOver($box));
    }

    /**
     * Lane S7: a restore on a new box brought the people of the backup back. The box run keeps the
     * answer of the restore screen and ends: the people sign in with their earlier accounts, and the
     * owner who opens the first start again sees the restore as done. Safe to call twice.
     *
     * W-0837: the restore also finishes the box setup (finishRestoredSetup). The person rows of the
     * setup progress come back with the backup (PeopleBackup::PARENTS, setup_progress).
     */
    public function restoredBox(): void
    {
        $this->finishRestoredSetup();
        if (! self::available()) {
            return;
        }
        $box = self::boxRun();
        if ($box === null) {
            // Lane GF10: the owner took the restored box run already (takeBoxRun). It is the same run,
            // with the restore in its answers: a second call makes no new box run and changes nothing.
            foreach (self::runs()->where('variant', self::MODE_BOX)->where('holder', 'like', 'person:%')->limit(20)->pluck('answers') as $a) {
                if ((FlowRuns::decode($a)['restore']['restored'] ?? false) === true) {
                    return;
                }
            }
        }
        if ($box === null) {
            DB::table(FlowRuns::TABLE)->insertOrIgnore([
                'id' => (string) Str::uuid(), 'flow_id' => self::FLOW, 'flow_version' => 1, 'holder' => FlowHolder::BOX, 'user_id' => null,
                'mode' => 'real', 'subject_ref' => '', 'variant' => self::MODE_BOX, 'at' => 'restore',
                'answers' => json_encode(new \stdClass), 'acts' => json_encode(new \stdClass), 'pass' => 1,
                'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $box = self::boxRun();
        }
        $answers = FlowRuns::decode($box->answers);
        $answers['start'] ??= ['choice' => 'restore'];
        $answers['restore'] = ['restored' => true] + (is_array($answers['restore'] ?? null) ? $answers['restore'] : []);
        $answers['restore']['restored'] = true;
        DB::table(FlowRuns::TABLE)->where('id', $box->id)->update(['answers' => FlowRuns::encode($answers), 'at' => 'restore',
            'finished_at' => $box->finished_at ?? now(), 'updated_at' => now()]);
    }

    /**
     * W-0837: a restore on a new box finishes the box setup, not only the sign-in. The box half of
     * the first run is what the restored box is: its kind (S1.2, the kind the box was installed as),
     * its owner (S1.3, the restored operator, else the first restored person) and the end of the
     * setup (S1.4, FirstRun::finish). Each part is written only when it is empty, so a second call
     * changes nothing. A box with no restored person is left as it is. Never throws.
     */
    private function finishRestoredSetup(): void
    {
        if (! FirstRun::available() || FirstRun::wizardRunning()) {
            return;
        }
        rescue(function () {
            $people = User::query()->orderBy('created_at')->orderBy('id');
            $owner = (\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_operator')
                ? (clone $people)->where('is_operator', true)->first() : null) ?? $people->first();
            if ($owner === null) {
                return;
            }
            $settings = \App\Models\InstanceSettings::current();
            if ($settings->isSetupComplete()) {
                return;
            }
            if ($settings->first_run_owner_id === null) {
                DB::table('instance_settings')->where('id', $settings->id)->whereNull('first_run_owner_id')
                    ->update(['first_run_owner_id' => (string) $owner->id]);
            }
            $firstRun = app(FirstRun::class);
            $settings = $firstRun->choose(\App\Services\Satellite\NodeKind::current(), (string) $owner->id);
            if (empty(FirstRun::record($settings)['restored_at'])) {
                $settings = $firstRun->remember(['restored_at' => now()->toIso8601String()]);
            }
            $firstRun->profileDone($settings);
            $firstRun->finish(\App\Models\InstanceSettings::current());
        }, null, false);
    }
}
