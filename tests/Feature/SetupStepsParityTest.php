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
    private const FIELDS = ['asked', 'box_kinds', 'choices', 'devices', 'flow', 'hidden_for', 'id', 'kind', 'later_devices', 'light', 'needs_online', 'page', 'person', 'repeat', 'scope', 'stage', 'terminal'];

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
            $this->assertContains($row['scope'], ['box', 'person', 'both', 'none'], $id);
            $this->assertContains($row['flow'], ['setup', 'fallback', 'guest', 'tool', 'about'], $id);
            $this->assertNotEmpty($row['later_devices'], $id);
            $this->assertSame([], array_diff($row['later_devices'], $row['devices']), $id);
            $this->assertSame([], array_diff($row['hidden_for'], ['child', 'house_guest']), $id);
            $this->assertIsBool($row['needs_online'], $id);
            // Wave V7: the page of a row is the page of its handler, and a step with a handler
            // names its page. A row with no handler names no page (the rehearsal shows its card).
            $handler = SetupSteps::handler($id);
            if ($handler === null) {
                $this->assertNull($row['page'], $id.' names a page and has no handler');
            } else {
                $this->assertSame(['component' => $handler->component(), 'part' => $handler->part()], $row['page'], $id);
                $this->assertFileExists(resource_path('js/Pages/'.$row['page']['component'].'.vue'), $id);
            }
        }

        $s34 = SetupSteps::find('S3.4');
        $this->assertSame(['full'], $s34['box_kinds']);
        $this->assertFalse($s34['light']);
        $this->assertSame('once', SetupSteps::find('S1.2')['repeat']);
        $this->assertSame('kind', SetupSteps::find('S1.2')['page']['part']);
        $this->assertNull(SetupSteps::find('NO.1'));
        $this->assertSame('fallback', SetupSteps::find('S0.2')['flow']);
        $this->assertSame('both', SetupSteps::find('S1.3')['scope']);
        $this->assertSame(['resident_public' => ['S1.1', 'S1.3', 'S8.4', 'S1.5', 'S8.4a']], $this->file()['lead']);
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
        foreach (['S1.1', 'S1.2', 'S1.3', 'S1.4', 'S3.4', 'S4.1', 'S8.2', 'G1'] as $id) {
            $this->assertContains($id, $shown);
        }
        foreach (['S0.0', 'S0.1', 'S0.2', 'S2.5', 'G2', 'G9', 'R0', 'R1', 'S9.1'] as $id) {
            $this->assertNotContains($id, $shown);
        }
        $this->assertSame('rehearsal_only', SetupSteps::hiddenReason('S0.0', $owner));
        $this->assertSame('rehearsal_only', SetupSteps::hiddenReason('R1', $owner));
        $this->assertSame('rehearsal_only', SetupSteps::hiddenReason('S9.2', $owner));
        $this->assertSame('fallback', SetupSteps::hiddenReason('S0.2', $owner));
        $this->assertSame('box_kind', SetupSteps::hiddenReason('S2.5', $owner));
        $this->assertSame('asked', SetupSteps::hiddenReason('G2', $owner));
        $this->assertSame('S1.1', SetupSteps::first($owner));
        // The setup walk ends at S8.6; stage G, R and S9 are walks of their own.
        $this->assertNull(SetupSteps::next('S8.6', $owner));
        $this->assertSame('S8.6', array_slice(SetupSteps::visible($owner, 'setup'), -1)[0]);
        $this->assertSame(['G1', 'G3', 'G6', 'G8', 'G11'], SetupSteps::visible($owner, 'guest'));
        $this->assertSame($shown, SetupSteps::visible(SetupContext::forVariant('large_host')));
        $this->assertSame('S2.6', SetupSteps::next('S2.4', $owner));
        $this->assertSame('S2.4', SetupSteps::back('S2.6', $owner));
        $this->assertSame('S3.1', SetupSteps::first($owner, 'S3'));
        $this->assertNull(SetupSteps::next('S9.12', $owner));

        $rehearsal = array_merge($owner, ['rehearsal' => true]);
        $this->assertSame('S0.0', SetupSteps::first($rehearsal));
        $this->assertContains('R0', SetupSteps::visible($rehearsal));
        $this->assertSame('S0.2', SetupSteps::next('S0.1', $rehearsal));
        $this->assertNull(SetupSteps::next('S8.6', $rehearsal));
        $this->assertSame('R2', SetupSteps::next('R1', $rehearsal));
        $this->assertNull(SetupSteps::next('R10', $rehearsal));

        $offline = SetupContext::forVariant('offline');
        foreach (['S5.1', 'S5.3', 'S5.4'] as $id) {
            $this->assertSame('online', SetupSteps::hiddenReason($id, $offline), $id);
        }

        $satellite = SetupSteps::visible(SetupContext::forVariant('satellite'));
        $this->assertNotContains('S3.4', $satellite);
        $this->assertNotContains('S4.1', $satellite);
        $this->assertContains('S2.5', $satellite);
        $this->assertSame('S4.2', SetupSteps::first(SetupContext::forVariant('satellite'), 'S4'));

        $light = SetupContext::forVariant('light');
        $this->assertNotContains('S3.4', SetupSteps::visible($light));
        $this->assertSame('light', SetupSteps::hiddenReason('S3.4', $light));

        $person = SetupContext::forVariant('invited');
        $this->assertSame('head', $person['role']);
        $this->assertFalse($person['operator']);
        $shownPerson = SetupSteps::visible($person);
        foreach ($shownPerson as $id) {
            $this->assertNotSame('box', SetupSteps::find($id)['scope'], $id.' is a box step for a later person');
            $this->assertNotSame([], array_intersect(['person', 'head', 'call_host'], SetupSteps::find($id)['asked']), $id);
        }
        foreach (['S1.2', 'S3.4', 'S5.1', 'S6.2', 'S7.1'] as $id) {
            $this->assertNotContains($id, $shownPerson);
        }
        foreach (['S2.2', 'S2.6'] as $id) {
            $this->assertContains($id, $shownPerson, $id.' is in P4 of a later person');
        }
        $this->assertSame('S1.1', SetupSteps::first($person));
        $this->assertSame('S1.3', SetupSteps::next('S1.1', $person));

        $this->assertSame(['G2', 'G3', 'G4', 'G5', 'G7', 'G10', 'G11'], SetupSteps::visible(SetupContext::forVariant('call_guest')));
        $this->assertSame('device', SetupSteps::hiddenReason('S2.7', array_merge($person, ['device' => 'tv'])));
        foreach (['invited', 'household_adult', 'child', 'house_guest'] as $variant) {
            foreach (['tv', 'car'] as $device) {
                $this->assertSame(['S1.1', 'S1.5'], SetupSteps::visible(array_merge(SetupContext::forVariant($variant), ['device' => $device])), $variant.' '.$device);
            }
        }
        $this->assertContains('S1.2', SetupSteps::visible(array_merge($owner, ['device' => 'tv'])));

        $child = SetupContext::forVariant('child');
        foreach (['S2.7', 'S5.4', 'S8.4a'] as $id) {
            $this->assertSame('role', SetupSteps::hiddenReason($id, $child), $id);
        }
        $this->assertSame(['S1.1', 'S1.3', 'S1.4', 'S1.5', 'S2.1', 'S5.2', 'S5.2a', 'S6.1'], SetupSteps::visible(SetupContext::forVariant('house_guest')));
        $this->assertNotContains('S2.2', SetupSteps::visible(SetupContext::forVariant('household_adult')));

        $resident = SetupContext::forVariant('resident_public');
        $this->assertSame(['S1.1', 'S1.3', 'S8.4', 'S1.5', 'S8.4a', 'S1.4'], array_slice(SetupSteps::visible($resident), 0, 6));
        $this->assertSame('S8.4', SetupSteps::next('S1.3', $resident));
        $this->assertSame('S8.4a', SetupSteps::back('S1.4', $resident));

        $this->assertSame(['box', 'person'], SetupSteps::scopes('S1.3', $owner));
        $this->assertSame(['person'], SetupSteps::scopes('S1.3', $person));
        $this->assertSame(['person'], SetupSteps::scopes('S2.2', $person));
        $this->assertSame(['box'], SetupSteps::scopes('S8.1', $owner));
        $this->assertSame([], SetupSteps::scopes('R0', $owner));
        $this->assertSame([], SetupSteps::scopes('NO.1', $owner));
    }

    public function test_the_contexts_have_the_same_keys(): void
    {
        $keys = ['box_kind', 'device', 'light', 'model_key', 'online', 'operator', 'rehearsal', 'role', 'secure', 'shown', 'variant'];
        foreach (SetupContext::VARIANTS as $variant) {
            $ctx = SetupContext::forVariant($variant);
            $got = array_keys($ctx);
            sort($got);
            $this->assertSame($keys, $got, $variant);
            $this->assertContains($ctx['role'], SetupContext::ROLES);
            $this->assertSame([], $ctx['shown'], $variant);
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
        // The check address carries the rehearsal query, so the check runs the rules of the same context.
        $this->assertStringStartsWith('/api/setup/rehearsal/check/S1.1?', $props['check_url']);
        $this->assertStringContainsString('variant=invited', $props['check_url']);
        $this->assertStringContainsString('device=phone', $props['check_url']);
        $checked = SetupContext::rehearsal(Request::create($props['check_url'], 'POST'));
        $this->assertSame($ctx['variant'], $checked['variant']);
        $this->assertSame('phone', $checked['device']);
        $this->assertStringStartsWith('/setup/rehearsal/S1.3?', $props['next_url']);
        $this->assertStringContainsString('variant=invited', $props['next_url']);
        $this->assertStringContainsString('device=phone', $props['next_url']);
        $this->assertFalse($props['locked']);

        // A step address is /setup/walk/{step}; /setup/stage/{id} names a stage only.
        $again = SetupRun::props(SetupRun::AGAIN, 'S1.2', SetupContext::forVariant('owner_full'));
        $this->assertTrue($again['locked']);
        $this->assertSame('once', $again['repeat']);
        $this->assertSame('/setup/walk/S1.3?run=again', $again['next_url']);
        $this->assertSame('/setup/walk/S1.1?run=again', $again['back_url']);
        $this->assertSame('/api/setup/rehearsal/check/S1.2', $again['check_url']);
        // Run again stays inside its stage: after S1.5 comes the home page, not S2.1.
        $last = SetupRun::props(SetupRun::AGAIN, 'S1.5', SetupContext::forVariant('owner_full'));
        $this->assertSame(SetupRun::DONE_URL, $last['next_url']);
        $first = SetupRun::props(SetupRun::AGAIN, 'S2.1', SetupContext::forVariant('owner_full'));
        $this->assertNull($first['back_url']);

        $walk = SetupRun::props(SetupRun::REAL, 'S1.1', SetupContext::forVariant('owner_full'));
        $this->assertSame('/setup/walk/S1.2', $walk['next_url']);
        $this->assertNull($walk['back_url']);
        $this->assertSame('/workspace', SetupRun::props(SetupRun::REAL, 'S8.6', SetupContext::forVariant('owner_full'))['next_url']);
        $this->assertNull(SetupRun::props(SetupRun::REHEARSAL, 'S8.6', array_merge(SetupContext::forVariant('owner_full'), ['rehearsal' => true]))['next_url']);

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

    /** Lane people (W-0778): a partial context reads the same defaults in PHP and JS (box_kind full, shown none). */
    public function test_a_partial_context_reads_the_defaults(): void
    {
        $partial = ['role' => 'head'];
        $this->assertSame(SetupSteps::visible(SetupContext::forVariant('invited')), SetupSteps::visible($partial));
        $this->assertNotSame([], SetupSteps::visible($partial));
        $this->assertNull(SetupSteps::hiddenReason('S1.1', $partial));
        $this->assertSame('box_kind', SetupSteps::hiddenReason('S2.5', ['role' => 'owner']));
        $this->assertSame('role', SetupSteps::hiddenReason('S2.7', ['role' => 'child']));
        $this->assertSame('S1.1', SetupSteps::first($partial));
        $this->assertSame('S1.3', SetupSteps::next('S1.1', $partial));
        $this->assertSame('asked', SetupSteps::hiddenReason('S1.1', []));
    }

    /** Lane people (W-0778, S9.5): the head switch shows a step the step list hides from a child. */
    public function test_the_head_switch_shows_a_hidden_step_for_a_child(): void
    {
        $child = SetupContext::forVariant('child');
        $this->assertSame('role', SetupSteps::hiddenReason('S2.7', $child));
        $switched = array_merge($child, ['shown' => ['S2.7']]);
        $this->assertNull(SetupSteps::hiddenReason('S2.7', $switched));
        $this->assertContains('S2.7', SetupSteps::visible($switched));
        $this->assertSame('role', SetupSteps::hiddenReason('S5.4', $switched));
        $this->assertSame('role', SetupSteps::hiddenReason('S8.4a', $switched));
        $this->assertSame('asked', SetupSteps::hiddenReason('S1.2', array_merge($child, ['shown' => ['S1.2']])));
        $this->assertSame('box_kind', SetupSteps::hiddenReason('S2.5', array_merge($child, ['shown' => ['S2.5']])));
        $this->assertSame(['S2.7', 'S5.4', 'S8.4a'], SetupSteps::childSwitchable());
        // The role groups stay as they are.
        $this->assertSame(['person'], SetupSteps::ROLE_ASKED['child']);
        // W-0789: a person record with no account reads the role of its record role.
        $this->assertSame('child', SetupContext::forRecord('child')['role']);
        $this->assertSame('house_guest', SetupContext::forRecord('guest')['role']);
        $this->assertSame('person', SetupContext::forRecord('adult')['role']);
        $this->assertSame('role', SetupSteps::hiddenReason('S8.4a', SetupContext::forRecord('child')));
    }
}
