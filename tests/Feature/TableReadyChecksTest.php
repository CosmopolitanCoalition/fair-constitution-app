<?php

namespace Tests\Feature;

use App\Jobs\SimWorkerJob;
use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\Locked\TableLockedItems;
use App\Services\Assistant\Modes\RoomModes;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Offers\FlowProgress;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\Flows\Offers\OfferFacts;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Services\Legislature\BillReadings;
use App\Services\Monitoring\MonitorSources;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use App\Services\Notifier\NotifierSettings;
use App\Services\Settings\SettingReach;
use App\Services\Watches\Watches;
use App\Support\ShortLinks;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A class that asks whether a table or a column exists keeps only a yes for the life of the process. A no is
 * read again on the next call. A long-running worker that started before a database update then sees the
 * update without a restart, and one test that has no table does not hide the table from the next test.
 *
 * Each case runs in one process with the environment set to a box (not "testing"), so no class takes its
 * test-only path: the check says no before the table is made and yes after it is made.
 */
class TableReadyChecksTest extends TestCase
{
    private string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = (string) $this->app['env'];
        $this->app['env'] = 'local';
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->env;
        parent::tearDown();
    }

    /** Calls a static method, private or public. */
    private static function invokeCheck(string $class, string $method, array $args = []): bool
    {
        $m = new \ReflectionMethod($class, $method);

        return (bool) $m->invokeArgs(null, $args);
    }

    /** Puts every static property of the class back to its default value. */
    private static function fresh(string $class): void
    {
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $p) {
            if ($p->hasDefaultValue()) {
                $p->setValue(null, $p->getDefaultValue());
            }
        }
    }

    /** Makes a table with an id and the named columns. */
    private static function makeTable(string $name, array $columns = []): void
    {
        Schema::create($name, function ($t) use ($columns) {
            $t->string('id')->nullable();
            foreach ($columns as $c) {
                $t->string($c)->nullable();
            }
        });
    }

    /** @return array<string, array{string, \Closure(): bool, \Closure(): void}> */
    public static function checks(): array
    {
        return [
            'OneConversation' => [OneConversation::class, fn () => app(OneConversation::class)->ready(), function () {
                self::makeTable('assistant_messages', ['seq']);
                self::makeTable('assistant_conversations', ['revision']);
            }],
            'ConversationUpkeep' => [ConversationUpkeep::class, fn () => app(ConversationUpkeep::class)->ready(), function () {
                self::makeTable('assistant_conversation_summaries');
                self::makeTable('assistant_conversations', ['summary_seq']);
                self::makeTable('assistant_messages', ['seq']);
            }],
            'SimWorkerJob counters' => [SimWorkerJob::class, fn () => self::invokeCheck(SimWorkerJob::class, 'countersPresent'), fn () => self::makeTable('sim_runs', ['people_founded'])],
            'SimWorkerJob inactive counters' => [SimWorkerJob::class, fn () => self::invokeCheck(SimWorkerJob::class, 'inactiveCountersPresent'), fn () => self::makeTable('sim_runs', ['places_too_few_residents'])],
            'BrainRoster table' => [BrainRoster::class, fn () => self::invokeCheck(BrainRoster::class, 'table', ['probe_items']), fn () => self::makeTable('probe_items')],
            'BrainRoster column' => [BrainRoster::class, fn () => self::invokeCheck(BrainRoster::class, 'column', ['probe_items', 'kind']), fn () => self::makeTable('probe_items', ['kind'])],
            'TableLockedItems' => [TableLockedItems::class, function () {
                $m = new \ReflectionMethod(TableLockedItems::class, 'hasTable');

                return (bool) $m->invoke((new \ReflectionClass(TableLockedItems::class))->newInstanceWithoutConstructor());
            }, fn () => self::makeTable('locked_items')],
            'RoomModes' => [RoomModes::class, fn () => RoomModes::ready(), function () {
                self::makeTable('home_rooms', ['default_mode']);
                self::makeTable('home_room_devices');
                self::makeTable('device_pairings');
            }],
            'NetworkTools' => [NetworkTools::class, fn () => self::invokeCheck(NetworkTools::class, 'ackColumns'), fn () => self::makeTable('monitor_problems', ['acknowledged_at', 'acknowledged_by'])],
            'SpeechStyle' => [SpeechStyle::class, fn () => SpeechStyle::roomsReady(), fn () => self::makeTable('home_rooms', ['speech_speed'])],
            'VoiceConfirm' => [VoiceConfirm::class, fn () => VoiceConfirm::roomsReady(), fn () => self::makeTable('home_rooms', ['speak_confirmations'])],
            'FlowRuns' => [FlowRuns::class, fn () => FlowRuns::available(), fn () => self::makeTable(FlowRuns::TABLE)],
            'FlowProgress' => [FlowProgress::class, fn () => FlowProgress::firstTry(), fn () => self::makeTable(PracticeCompletions::TABLE, ['first_question_count'])],
            'LessonPractice' => [LessonPractice::class, fn () => LessonPractice::column(), fn () => self::makeTable('education_modules', ['practice_flow'])],
            'OfferFacts' => [OfferFacts::class, fn () => OfferFacts::has('probe_items'), fn () => self::makeTable('probe_items')],
            'BillReadings' => [BillReadings::class, fn () => BillReadings::available(), function () {
                self::makeTable(BillReadings::TABLE);
                self::makeTable(BillReadings::OBJECTIONS);
            }],
            'MonitorSources' => [MonitorSources::class, fn () => MonitorSources::ready(), function () {
                foreach (['monitor_sources', 'monitor_problems', 'monitor_devices', 'monitor_clients'] as $t) {
                    self::makeTable($t);
                }
            }],
            'NotificationSettings' => [NotificationSettings::class, fn () => self::invokeCheck(NotificationSettings::class, 'ready'), fn () => self::makeTable('notification_settings')],
            'WebPushService' => [WebPushService::class, fn () => self::invokeCheck(WebPushService::class, 'vaultReady'), function () {
                self::makeTable('credential_owner_keys');
                self::makeTable('web_push_keys', ['sealed_key']);
            }],
            'Notifier' => [Notifier::class, fn () => Notifier::ready(), function () {
                self::makeTable('notifier_signals');
                self::makeTable('notifier_deliveries');
            }],
            'Notifier routes' => [Notifier::class, fn () => self::invokeCheck(Notifier::class, 'routesReady'), fn () => self::makeTable('notifier_signals', ['route'])],
            'Notifier sounds' => [Notifier::class, fn () => self::invokeCheck(Notifier::class, 'soundsReady'), fn () => self::makeTable('display_alerts', ['sound'])],
            'NotifierJoinSettings' => [NotifierJoinSettings::class, fn () => NotifierJoinSettings::ready(), fn () => self::makeTable('notifier_settings', ['presence_entity'])],
            'NotifierSettings' => [NotifierSettings::class, fn () => NotifierSettings::ready(), fn () => self::makeTable('notifier_settings')],
            'Watches' => [Watches::class, fn () => Watches::ready(), fn () => self::makeTable(Watches::TABLE)],
            'SettingReach' => [SettingReach::class, fn () => SettingReach::active(), fn () => self::makeTable(SettingReach::TABLE)],
            'ShortLinks' => [ShortLinks::class, fn () => ShortLinks::ready('bill'), fn () => self::makeTable('bills', [ShortLinks::COLUMN])],
        ];
    }

    #[DataProvider('checks')]
    public function test_a_no_is_read_again_and_a_yes_is_kept(string $class, \Closure $check, \Closure $make): void
    {
        $this->assertFalse($this->app->runningUnitTests(), 'The class takes the path of a box, not the test-only path.');
        self::fresh($class);

        $this->assertFalse($check(), 'No before the table is made.');
        $this->assertFalse($check(), 'Still no while the table is missing.');
        $make();
        $this->assertTrue($check(), 'Yes after the table is made, in the same process, with no reset.');
        $this->assertTrue($check(), 'The yes is kept.');

        self::fresh($class);
    }
}
