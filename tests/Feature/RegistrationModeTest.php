<?php

namespace Tests\Feature;

use App\Support\BoxChoices;
use App\Support\RegistrationGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Setup flow wave V2, lane connect (W-0781): who may make an account on this box is a stored box
 * choice. RegistrationGate reads the stored choice first, then the settings file. The refusals are
 * the same words as before. Runs on the sqlite fixture connection with the new migration file.
 */
class RegistrationModeTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function request(?string $invite = null): Request
    {
        $request = Request::create('/register', 'POST');
        $session = app('session')->driver('array');
        $session->start();
        if ($invite !== null) {
            $session->put('pending_invite', $invite);
        }
        $request->setLaravelSession($session);

        return $request;
    }

    public function test_the_migration_adds_two_empty_columns_and_runs_twice(): void
    {
        $this->migrate();
        $this->migrate();
        $this->assertTrue(Schema::hasColumn('instance_settings', 'registration_mode'));
        $this->assertTrue(Schema::hasColumn('instance_settings', 'box_choices'));
        $row = DB::table('instance_settings')->first();
        $this->assertNull($row->registration_mode);
        $this->assertNull($row->box_choices);

        (require base_path(self::MIGRATION))->down();
        $this->assertFalse(Schema::hasColumn('instance_settings', 'registration_mode'));
        $this->assertFalse(Schema::hasColumn('instance_settings', 'box_choices'));
    }

    public function test_without_a_stored_choice_the_settings_file_decides(): void
    {
        $this->migrate();
        config(['cga.registration' => 'closed']);
        $this->assertSame('closed', RegistrationGate::mode());
        $this->assertSame('file', RegistrationGate::source());

        config(['cga.registration' => 'something else']);
        $this->assertSame('open', RegistrationGate::mode());
    }

    public function test_the_stored_choice_comes_before_the_settings_file(): void
    {
        $this->migrate();
        config(['cga.registration' => 'open']);
        $this->assertTrue(RegistrationGate::set('closed'));
        $this->assertSame('closed', RegistrationGate::mode());
        $this->assertSame('stored', RegistrationGate::source());
        $this->assertSame('closed', DB::table('instance_settings')->value('registration_mode'));

        // An unknown mode is refused and changes nothing.
        $this->assertFalse(RegistrationGate::set('everyone'));
        $this->assertSame('closed', RegistrationGate::mode());

        // Clearing the choice gives the decision back to the settings file.
        $this->assertTrue(RegistrationGate::set(null));
        $this->assertSame('open', RegistrationGate::mode());
        $this->assertSame('file', RegistrationGate::source());
    }

    public function test_a_box_without_the_columns_reads_the_file_and_refuses_to_store(): void
    {
        config(['cga.registration' => 'invite']);
        $this->assertSame('invite', RegistrationGate::mode());
        $this->assertFalse(RegistrationGate::set('closed'));
        $this->assertSame('invite', RegistrationGate::mode());
    }

    public function test_the_refusals_are_unchanged(): void
    {
        $this->migrate();
        config(['cga.registration' => 'open']);
        $this->assertNull(RegistrationGate::refusal($this->request()));

        RegistrationGate::set('closed');
        $this->assertSame('New accounts are created by the operator of this node.', RegistrationGate::refusal($this->request()));

        RegistrationGate::set('invite');
        $this->assertSame('This node takes new accounts by invite. Open your invite link first.', RegistrationGate::refusal($this->request()));

        // The file says closed and the box chose open: the box choice wins.
        config(['cga.registration' => 'closed']);
        RegistrationGate::set('open');
        $this->assertNull(RegistrationGate::refusal($this->request()));
    }

    public function test_box_choices_keep_screen_guests_per_household(): void
    {
        $this->migrate();
        $this->assertTrue(BoxChoices::screenGuests('h1'));
        $this->assertTrue(BoxChoices::setScreenGuests('h1', false));
        $this->assertFalse(BoxChoices::screenGuests('h1'));
        $this->assertTrue(BoxChoices::screenGuests('h2'));
        $this->assertTrue(BoxChoices::put('folders', ['bind_address' => '192.168.1.20']));
        $this->assertSame(['bind_address' => '192.168.1.20'], BoxChoices::get('folders'));
        $this->assertFalse(BoxChoices::screenGuests('h1'));
        $this->assertTrue(BoxChoices::put('folders', null));
        $this->assertNull(BoxChoices::get('folders'));
    }
}
