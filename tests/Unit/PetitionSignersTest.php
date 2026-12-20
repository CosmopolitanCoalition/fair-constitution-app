<?php

namespace Tests\Unit;

use App\Http\Presenters\PetitionSigners;
use App\Models\Petition;
use App\Models\PetitionSignature;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric petition-signature-public, row W-0948): the list of the
 * people who signed a petition is public. The petition page reads the names of the live signers,
 * one page at a time. A signature that a person took back is not listed.
 *
 * A private in-memory SQLite fixture. No live world.
 */
final class PetitionSignersTest extends TestCase
{
    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.signers_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('signers_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());

        foreach ([Petition::class, PetitionSignature::class, User::class] as $class) {
            $model = new $class;
            DB::connection()->getSchemaBuilder()->create($model->getTable(), function (Blueprint $t) use ($model) {
                foreach (array_unique([...$model->getFillable(), 'id', 'name', 'display_name', 'created_at', 'updated_at', 'deleted_at']) as $column) {
                    $column === 'id' ? $t->string('id')->unique() : $t->text($column)->nullable();
                }
            });
        }
    }

    protected function tearDown(): void
    {
        DB::purge('signers_fixture');
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    private function id(int $n): string
    {
        return sprintf('7f000000-0000-4000-8000-%012d', $n);
    }

    private function petition(): Petition
    {
        $p = (new Petition)->forceFill(['id' => $this->id(1), 'title' => 'A park for the town', 'status' => 'gathering']);
        $p->save();

        return $p;
    }

    private function signer(int $n, string $name, bool $revoked = false): void
    {
        (new User)->forceFill(['id' => $this->id($n), 'name' => $name, 'display_name' => $name])->save();
        PetitionSignature::create(['id' => $this->id(1000 + $n), 'petition_id' => $this->id(1), 'user_id' => $this->id($n),
            'signed_at' => now()->subDays(2), 'revoked_at' => $revoked ? now()->subDay() : null]);
    }

    public function test_the_page_of_a_petition_with_two_signers_shows_both_names_and_not_a_revoked_one(): void
    {
        $petition = $this->petition();
        $this->signer(11, 'Amara Okafor');
        $this->signer(12, 'Lior Ben-David');
        $this->signer(13, 'Tomas Vrba', revoked: true);

        $page = PetitionSigners::page($petition, 1);
        $names = array_column($page['items'], 'name');

        self::assertContains('Amara Okafor', $names);
        self::assertContains('Lior Ben-David', $names);
        self::assertNotContains('Tomas Vrba', $names, 'A signature that a person took back is not on the list.');
        self::assertSame(2, $page['total']);
        self::assertSame(1, $page['pages']);
        self::assertSame(now()->subDays(2)->toDateString(), $page['items'][0]['signed_on']);
    }

    public function test_the_names_come_in_pages_and_each_live_signer_is_on_one_page(): void
    {
        $petition = $this->petition();
        $count = PetitionSigners::PER_PAGE + 3;
        for ($i = 1; $i <= $count; $i++) {
            $this->signer(100 + $i, 'Signer '.$i);
        }

        $first = PetitionSigners::page($petition, 1);
        $second = PetitionSigners::page($petition, 2);

        self::assertSame(2, $first['pages']);
        self::assertCount(PetitionSigners::PER_PAGE, $first['items']);
        self::assertCount(3, $second['items']);
        $all = array_merge(array_column($first['items'], 'name'), array_column($second['items'], 'name'));
        self::assertCount($count, array_unique($all), 'No name is on two pages and no name is left out.');
        // A page number past the end reads the last page.
        self::assertSame(2, PetitionSigners::page($petition, 99)['page']);
    }

    /** Ruling petition-signer-order (row W-1018): the list sorts on the server, by the columns the table lists. */
    public function test_the_list_sorts_on_the_server_by_a_listed_column_and_never_by_a_name_from_the_request(): void
    {
        $petition = $this->petition();
        foreach ([[21, 'cora', 3], [22, 'Abel', 1], [23, 'Bo', 2]] as [$n, $name, $days]) {
            $this->signer($n, $name);
            PetitionSignature::query()->where('user_id', $this->id($n))->update(['signed_at' => now()->subDays($days)]);
        }
        $names = fn (mixed $sort) => array_column(PetitionSigners::page($petition, 1, null, $sort)['items'], 'name');

        self::assertSame(['Abel', 'Bo', 'cora'], $names('name'), 'By name, with no regard for capital letters.');
        self::assertSame(['cora', 'Bo', 'Abel'], $names('-name'));
        self::assertSame(['cora', 'Bo', 'Abel'], $names('signed_on'), 'The first signer first.');
        self::assertSame(['Abel', 'Bo', 'cora'], $names('-signed_on'));
        self::assertSame('-signed_on', PetitionSigners::page($petition, 1, null, '-signed_on')['sort']);

        // A key that is not a column of the table is left out: the list has its first order and the answer names no sort.
        $first = $names(null);
        foreach (['user_id', 'petition_signatures.user_id', 'signed_at', 'name;drop table users', '1', ['name'], str_repeat('name,', 80)] as $bad) {
            $page = PetitionSigners::page($petition, 1, null, $bad);
            self::assertSame($first, array_column($page['items'], 'name'), json_encode($bad));
            self::assertSame('', $page['sort'], json_encode($bad));
        }
        // A listed key beside a key that is not listed still sorts. The list holds at most three columns.
        self::assertSame('name', PetitionSigners::page($petition, 1, null, 'email,name,name')['sort']);
        self::assertSame([['key' => 'a', 'dir' => 'asc'], ['key' => 'b', 'dir' => 'desc'], ['key' => 'c', 'dir' => 'asc']],
            \App\Support\TableSort::read('a,-b,c,d', ['a' => 'x', 'b' => 'x', 'c' => 'x', 'd' => 'x']));

        // Pages of a sorted list: each live signer is on one page.
        for ($i = 1; $i <= PetitionSigners::PER_PAGE; $i++) {
            $this->signer(200 + $i, 'Same Name');
        }
        $all = [];
        foreach ([1, 2] as $n) {
            $all = array_merge($all, PetitionSigners::page($petition, $n, null, 'name')['items']);
        }
        self::assertCount(PetitionSigners::PER_PAGE + 3, $all);
        self::assertSame('Abel', $all[0]['name']);
    }

    public function test_the_petition_page_and_the_guide_tell_the_person_before_signing_that_the_name_is_public(): void
    {
        $page = (string) file_get_contents(resource_path('js/Pages/Civic/PetitionDetail.vue'));
        self::assertStringContainsString("t('c_civic_leg.pd_name_public')", $page, 'The notice is beside the sign control.');
        self::assertStringContainsString('petition.signable && !petition.signed_by_me', $page, 'It shows before the person signs.');

        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_civic_leg.json')), true);
        self::assertStringContainsString('your name goes on the list of signers', $words['pd_name_public']);

        $guide = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_leg.json')), true);
        $guide = $guide['flow'] ?? $guide;
        $flat = json_encode($guide);
        self::assertStringContainsString('Your name goes on the public list of signers.', $flat, 'The sign step of the guide says it.');
        self::assertStringContainsString('shows your name in the public list of signers', $flat, 'The step before signing says it.');
    }
}
