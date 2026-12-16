<?php

namespace Tests\Feature;

use App\Http\Middleware\SetupRehearsal;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use App\Support\SetupTerminalText;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Setup flow wave V1 (W-0766): the step list of the setup flow, read by the server and the page.
 *
 * Runs on the sqlite fixture connection and reads no table. The JS twin of the order rules is
 * pinned in tests/js/setupFlow.test.mjs on the same cases.
 */
class SetupStepsParityTest extends TestCase
{
    private const FIELDS = ['asked', 'box_kinds', 'choices', 'devices', 'id', 'kind', 'light', 'page', 'person', 'repeat', 'stage', 'terminal'];

    private function file(): array
    {
        return json_decode((string) file_get_contents(resource_path('js/registry/setupSteps.json')), true);
    }

    public function test_the_config_is_the_json_file(): void
    {
        $this->assertSame($this->file(), config('cga.setup_steps'));
        $this->assertSame(['S0', 'S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'G', 'R', 'S9'], SetupSteps::stages());
        $this->assertSame(SetupContext::VARIANTS, $this->file()['variants']);
        $this->assertSame(SetupContext::DEVICES, $this->file()['devices']);
    }

    public function test_every_row_has_every_field_with_allowed_values(): void
    {
        $rows = $this->file()['steps'];
        $this->assertCount(78, $rows);
        $ids = array_column($rows, 'id');
        $this->assertSame($ids, array_values(array_unique($ids)), 'two rows share an id');
        $this->assertSame($ids, array_keys(SetupSteps::all()));

        $stages = SetupSteps::stages();
        $last = 0;
        foreach ($rows as $row) {
            $id = $row['id'];
            $keys = array_keys($row);
            sort($keys);
            $this->assertSame(self::FIELDS, $keys, $id);
            $at = array_search($row['stage'], $stages, true);
            $this->assertNotFalse($at, $id);
            $this->assertGreaterThanOrEqual($last, $at, $id.' is out of stage order');
            $last = $at;
            $this->assertStringStartsWith($row['stage'], $id);
            $this->assertContains($row['kind'], ['required', 'offered', 'deeper', 'fixed'], $id);
            $this->assertNotEmpty($row['asked'], $id);
            $this->assertSame([], array_diff($row['asked'], ['box', 'person', 'head', 'host', 'call_host', 'guest', 'nobody']), $id);
            $this->assertNotEmpty($row['box_kinds'], $id);
            $this->assertSame([], array_diff($row['box_kinds'], ['full', 'satellite']), $id);
            $this->assertIsBool($row['light'], $id);
            $this->assertNotEmpty($row['devices'], $id);
            $this->assertSame([], array_diff($row['devices'], SetupContext::DEVICES), $id);
            $this->assertContains($row['repeat'], ['yes', 'once', 'long'], $id);
            $this->assertSame(in_array($id, ['S0.0', 'S0.1'], true), $row['terminal'], $id);
            $this->assertTrue($row['person'] === null || preg_match('/^P([1-9]|10)$/', $row['person']) === 1, $id);
            $this->assertIsInt($row['choices'], $id);
            if ($row['page'] !== null) {
                $this->assertSame('Setup/PersonalFirstRun', $row['page']['component'], $id);
            }
        }

        $s34 = SetupSteps::find('S3.4');
        $this->assertSame(['full'], $s34['box_kinds']);
        $this->assertFalse($s34['light']);
        $this->assertSame('once', SetupSteps::find('S1.2')['repeat']);
        $this->assertSame('kind', SetupSteps::find('S1.2')['page']['part']);
        $this->assertNull(SetupSteps::find('NO.1'));
    }

    public function test_every_step_has_its_english_words(): void
    {
        $text = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_setupflow.json')), true);
        foreach (SetupSteps::stages() as $stage) {
            $this->assertArrayHasKey('stage_'.$stage, $text);
        }
        foreach (SetupSteps::all() as $id => $row) {
            $slug = SetupSteps::slug($id);
            $keys = [$slug.'_title', $slug.'_sees'];
            for ($i = 1; $i <= $row['choices']; $i++) {
                $keys[] = $slug.'_c'.$i;
            }
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $text, 'missing c_setupflow.'.$key);
                $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}@|{}]/u', $text[$key], $key);
            }
        }
        $this->assertSame('S7_4a', SetupSteps::slug('S7.4a'));
        $this->assertSame('S9_10', SetupSteps::slug('S9.10'));
        $this->assertSame('G1', SetupSteps::slug('G1'));
    }

    public function test_the_visible_steps_of_each_variant(): void
    {
        $owner = SetupContext::forVariant('owner_full');
        $this->assertTrue($owner['operator']);
        $shown = SetupSteps::visible($owner);
        foreach (['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S3.4', 'S4.1', 'S8.2', 'G1', 'R1'] as $id) {
            $this->assertContains($id, $shown);
        }
        foreach (['S0.0', 'S0.1', 'S2.5', 'G2', 'G9', 'R0'] as $id) {
            $this->assertNotContains($id, $shown);
        }
        $this->assertSame('rehearsal_only', SetupSteps::hiddenReason('S0.0', $owner));
        $this->assertSame('box_kind', SetupSteps::hiddenReason('S2.5', $owner));
        $this->assertSame('asked', SetupSteps::hiddenReason('G2', $owner));
        $this->assertSame('S0.2', SetupSteps::first($owner));
        $this->assertSame('S2.6', SetupSteps::next('S2.4', $owner));
        $this->assertSame('S2.4', SetupSteps::back('S2.6', $owner));
        $this->assertSame('S3.1', SetupSteps::first($owner, 'S3'));
        $this->assertNull(SetupSteps::next('S9.12', $owner));

        $rehearsal = array_merge($owner, ['rehearsal' => true]);
        $this->assertSame('S0.0', SetupSteps::first($rehearsal));
        $this->assertContains('R0', SetupSteps::visible($rehearsal));

        $satellite = SetupSteps::visible(SetupContext::forVariant('satellite'));
        $this->assertNotContains('S3.4', $satellite);
        $this->assertNotContains('S4.1', $satellite);
        $this->assertContains('S2.5', $satellite);
        $this->assertSame('S4.2', SetupSteps::first(SetupContext::forVariant('satellite'), 'S4'));

        $light = SetupContext::forVariant('light');
        $this->assertNotContains('S3.4', SetupSteps::visible($light));
        $this->assertSame('light', SetupSteps::hiddenReason('S3.4', $light));

        $person = SetupContext::forVariant('invited');
        $this->assertFalse($person['operator']);
        $shownPerson = SetupSteps::visible($person);
        foreach ($shownPerson as $id) {
            $this->assertContains('person', SetupSteps::find($id)['asked'], $id.' is a box step for a later person');
        }
        foreach (['S1.2', 'S3.4', 'S5.1', 'S6.2', 'S7.1'] as $id) {
            $this->assertNotContains($id, $shownPerson);
        }
        $this->assertSame('S1.1', SetupSteps::first($person));
        $this->assertSame('S1.3', SetupSteps::next('S1.1', $person));

        $this->assertSame(['G2', 'G3', 'G4', 'G5', 'G7', 'G10', 'G11'], SetupSteps::visible(SetupContext::forVariant('call_guest')));
        $this->assertSame('device', SetupSteps::hiddenReason('S2.7', array_merge($person, ['device' => 'tv'])));
    }

    public function test_the_contexts_have_the_same_keys(): void
    {
        $keys = ['box_kind', 'device', 'light', 'model_key', 'online', 'operator', 'rehearsal', 'role', 'secure', 'variant'];
        foreach (SetupContext::VARIANTS as $variant) {
            $ctx = SetupContext::forVariant($variant);
            $got = array_keys($ctx);
            sort($got);
            $this->assertSame($keys, $got, $variant);
            $this->assertContains($ctx['role'], SetupContext::ROLES);
        }
        $this->assertSame('owner_full', SetupContext::forVariant('nope')['variant']);

        $request = Request::create('/setup/rehearsal/S1.2?variant=satellite&device=phone&secure=1&model=0&online=0');
        $ctx = SetupContext::rehearsal($request);
        $this->assertSame('satellite', $ctx['variant']);
        $this->assertSame('satellite', $ctx['box_kind']);
        $this->assertSame('phone', $ctx['device']);
        $this->assertTrue($ctx['secure']);
        $this->assertFalse($ctx['model_key']);
        $this->assertFalse($ctx['online']);
        $this->assertTrue($ctx['rehearsal']);
        $this->assertSame('owner_full', SetupContext::rehearsal(Request::create('/setup/rehearsal?variant=bad&device=fridge'))['variant']);

        $this->assertTrue(SetupContext::secure(Request::create('http://localhost:8080/setup')));
        $this->assertTrue(SetupContext::secure(Request::create('https://box.example.org/setup')));
        $this->assertFalse(SetupContext::secure(Request::create('http://192.168.1.20:8080/setup')));
    }

    public function test_the_setup_prop(): void
    {
        $ctx = array_merge(SetupContext::forVariant('invited'), ['rehearsal' => true, 'device' => 'phone']);
        $props = SetupRun::props(SetupRun::REHEARSAL, 'S1.1', $ctx);
        $this->assertSame(['mode', 'step', 'part', 'save_url', 'check_url', 'next_url', 'back_url', 'context', 'repeat', 'locked'], array_keys($props));
        $this->assertSame('language', $props['part']);
        $this->assertSame('/api/setup/step/S1.1', $props['save_url']);
        $this->assertSame('/api/setup/rehearsal/check/S1.1', $props['check_url']);
        $this->assertStringStartsWith('/setup/rehearsal/S1.3?', $props['next_url']);
        $this->assertStringContainsString('variant=invited', $props['next_url']);
        $this->assertStringContainsString('device=phone', $props['next_url']);
        $this->assertFalse($props['locked']);

        $again = SetupRun::props(SetupRun::AGAIN, 'S1.2', SetupContext::forVariant('owner_full'));
        $this->assertTrue($again['locked']);
        $this->assertSame('once', $again['repeat']);
        $this->assertSame('/setup/stage/S1.3', $again['next_url']);
        $this->assertSame('/setup/stage/S1.1', $again['back_url']);

        $real = SetupRun::props(SetupRun::REAL, 'S1.2', SetupContext::forVariant('owner_full'), ['next_url' => '/setup/personal/account', 'locked' => false]);
        $this->assertSame('/setup/personal/account', $real['next_url']);
        $this->assertFalse($real['locked']);

        $this->assertSame(SetupRun::REAL, SetupRun::mode(Request::create('/')));
        $r = Request::create('/');
        $r->attributes->set(SetupRun::ATTRIBUTE, SetupRun::REHEARSAL);
        $this->assertTrue(SetupRun::isRehearsal($r));
    }

    public function test_the_write_filter_of_the_rehearsal(): void
    {
        $this->assertTrue(SetupRehearsal::isWrite('insert into "users" ("id") values (?)'));
        $this->assertTrue(SetupRehearsal::isWrite('  UPDATE instance_settings set x = ?'));
        $this->assertTrue(SetupRehearsal::isWrite('delete from "households" where id = ?'));
        $this->assertTrue(SetupRehearsal::isWrite('create table "x" ("id" integer)'));
        $this->assertTrue(SetupRehearsal::isWrite('drop table x'));
        $this->assertTrue(SetupRehearsal::isWrite('insert into "cache_entries" ("k") values (?)'));
        $this->assertFalse(SetupRehearsal::isWrite('select * from "users"'));
        $this->assertFalse(SetupRehearsal::isWrite('insert into "sessions" ("id") values (?)'));
        $this->assertFalse(SetupRehearsal::isWrite('update "cache" set "value" = ?'));
        $this->assertFalse(SetupRehearsal::isWrite('delete from `cache_locks` where key = ?'));
    }

    public function test_the_terminal_text_and_the_sample_answers(): void
    {
        $lines = SetupTerminalText::lines('S0.1');
        $this->assertArrayHasKey('S0_1_step1', $lines);
        $this->assertSame('[1/5] Checking Docker...', $lines['S0_1_step1']);
        $this->assertArrayHasKey('S0_1_lan', $lines);
        foreach (array_keys($lines) as $key) {
            $this->assertStringStartsWith('S0_1_', $key);
        }
        $this->assertArrayHasKey('S0_0_question', SetupTerminalText::lines('S0.0'));
        $this->assertSame([], SetupTerminalText::lines('S1.1'));

        $this->assertSame(['name' => 'Sam Rivera', 'email' => 'sam@example.org', 'timezone' => 'Europe/Warsaw', 'locale' => 'en'], SampleAnswers::person());
        $this->assertSame(['name' => 'Rivera home', 'link_name' => 'home.rivera'], SampleAnswers::box());
        $this->assertCount(4, SampleAnswers::household());
        $this->assertCount(2, SampleAnswers::communities());
        foreach (SampleAnswers::communities() as $box) {
            $this->assertStringEndsWith('.example.org', parse_url($box['address'], PHP_URL_HOST));
        }
    }
}
