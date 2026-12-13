<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Drafts\Drafts;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The shared ground of the leak test set (W-0609).
 *
 * One person plants items that only they may see. Each planted item holds a word and a title that
 * exist nowhere else. A test then reads a surface as another person, as a guest, or as the box
 * itself, and asserts that neither the word nor the title is there.
 *
 * Every test of the set runs on the sqlite fixture connection with a minimal users table. Each
 * test class loads the migration files its surface needs.
 *
 * To add a kind of item to every test of the set (for example an item of the locked area), add
 * one line to PLANTS.
 */
abstract class LeakTestWorld extends TestCase
{
    /**
     * Kind => the method that plants it, the table it needs, and extra column values for its row.
     * A kind whose table is not in the fixture of a test class is skipped there.
     *
     * A locked item is one more line, for example:
     *   'locked_note' => ['plantNote', 'personal_notes', ['locked' => true], '2026_12_24_170000_the_locked_migration'],
     * with the column the locked area uses to mark a row. The fourth value is optional: the migration
     * file that adds the column. plant() runs it in a fixture that has the table and not the column.
     * A kind whose column is still absent is skipped there, so the line breaks no test class.
     */
    protected const PLANTS = [
        'note' => ['plantNote', 'personal_notes', []],
        'task' => ['plantTask', 'personal_tasks', []],
        'contact' => ['plantContact', 'crm_contacts', []],
        'event' => ['plantEvent', 'personal_events', []],
        'draft' => ['plantDraft', 'personal_drafts', []],
        'post' => ['plantPost', 'feed_posts', []],
    ];

    /** Makes the minimal users table every fixture of the set starts from. */
    protected function makeUsersTable(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    /**
     * Runs the named migration files, in the order given.
     *
     * @param  list<string>  $files  file names without ".php"
     */
    protected function loadMigrations(array $files): void
    {
        foreach ($files as $file) {
            (require base_path("database/migrations/$file.php"))->up();
        }
    }

    /** Turns off the three middleware classes that need a full installed box. */
    protected function quietMiddleware(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => ucfirst((string) strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** The household of $head with $member joined as an adult. Returns the household id. */
    protected function sameHousehold(User $head, User $member): string
    {
        $households = app(Households::class);
        $id = (string) $households->home((string) $head->id)->id;
        $this->assertNull($households->invite((string) $head->id, $id, (string) $member->email, 'adult', null));
        $this->assertTrue($households->respond((string) $member->id, $id, true));

        return $id;
    }

    /** Ends the signed-in session, so the next request comes from nobody. */
    protected function signOut(): void
    {
        $this->flushSession();
        app('auth')->forgetGuards();
    }

    /**
     * Plants one private item of each kind for one person and returns them.
     *
     * Each item is the owner's own: no household, no shared list, no audience, no post scope wider
     * than "me". A kind whose table is not in this fixture is skipped.
     *
     * @param  list<string>|null  $only  plant these kinds only; null means every kind
     * @param  array<string, mixed>  $more  extra column values for the planted rows of this call
     * @return array<string, array{kind: string, id: string, word: string, title: string}> by kind
     */
    protected function plant(User $owner, ?array $only = null, array $more = []): array
    {
        $out = [];
        foreach (static::PLANTS as $kind => $plan) {
            [$method, $table, $extra] = $plan;
            if (($only !== null && ! in_array($kind, $only, true)) || ! Schema::hasTable($table)) {
                continue;
            }
            // The extra columns of a kind (the mark of a locked row) come from the migration the line names.
            if ($extra !== [] && ! Schema::hasColumns($table, array_keys($extra)) && isset($plan[3])) {
                $this->loadMigrations([(string) $plan[3]]);
            }
            if ($extra !== [] && ! Schema::hasColumns($table, array_keys($extra))) {
                continue;
            }
            $item = $this->marks($kind);
            $item['id'] = (string) ($this->{$method}($owner, $item, $extra + $more) ?? $item['id']);
            $out[$kind] = $item;
        }
        $this->assertNotSame([], $out, 'This fixture holds no table a private item can be planted in.');

        return $out;
    }

    /**
     * A new id, word and title for one item. The word and the title are letters and digits only,
     * so they read the same in JSON, in a file and in a sentence.
     *
     * @return array{kind: string, id: string, word: string, title: string}
     */
    protected function marks(string $kind): array
    {
        $mark = bin2hex(random_bytes(4));

        return ['kind' => $kind, 'id' => (string) Str::uuid(), 'word' => 'leakword'.$mark.'w', 'title' => 'Leaktitle'.$mark.'t'];
    }

    protected function plantNote(User $owner, array $item, array $more): ?string
    {
        DB::table('personal_notes')->insert($more + [
            'id' => $item['id'], 'user_id' => (string) $owner->id, 'title' => $item['title'],
            'body' => 'A private note that holds '.$item['word'].' and nothing else.', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    protected function plantTask(User $owner, array $item, array $more): ?string
    {
        DB::table('personal_tasks')->insert($more + [
            'id' => $item['id'], 'user_id' => (string) $owner->id, 'title' => $item['title'], 'notes' => 'Private: '.$item['word'],
            'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    protected function plantContact(User $owner, array $item, array $more): ?string
    {
        DB::table('crm_contacts')->insert($more + [
            'id' => $item['id'], 'user_id' => (string) $owner->id, 'name' => $item['title'], 'organization' => $item['word'],
            'email' => $item['word'].'@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** An event of today on the owner's own calendar, so "what is on today" would find it. */
    protected function plantEvent(User $owner, array $item, array $more): ?string
    {
        $calendar = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $calendar, 'user_id' => (string) $owner->id, 'name' => 'Own', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert($more + [
            'id' => $item['id'], 'user_id' => (string) $owner->id, 'calendar_id' => $calendar, 'title' => $item['title'],
            'notes' => 'Private: '.$item['word'], 'location' => $item['word'],
            'starts_at' => now()->endOfDay()->subMinutes(30)->format('Y-m-d H:i:s'), 'ends_at' => now()->endOfDay()->subMinutes(5)->format('Y-m-d H:i:s'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** An unsent mail. The draft store seals it, so the planter goes through the store. Returns the draft key. */
    protected function plantDraft(User $owner, array $item, array $more): ?string
    {
        $key = 'mail:leak-'.substr($item['id'], 0, 8);
        $saved = app(Drafts::class)->save((string) $owner->id, $key, 'Dear all, '.$item['word'], ['subject' => $item['title']]);
        $this->assertTrue($saved['saved'] ?? false, 'The draft store kept the planted draft.');
        if ($more !== []) {
            DB::table('personal_drafts')->where('user_id', (string) $owner->id)->where('draft_key', $key)->update($more);
        }

        return $key;
    }

    /** A post only its author reads (scope "me"). */
    protected function plantPost(User $owner, array $item, array $more): ?string
    {
        DB::table('feed_posts')->insert($more + [
            'id' => $item['id'], 'author_id' => (string) $owner->id, 'scope' => 'me', 'body' => $item['title'].' '.$item['word'],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** What a surface gave, as one text: the body of an answer, a JSON form of data, or the text itself. */
    protected function seen(mixed $from): string
    {
        if ($from instanceof TestResponse) {
            return (string) $from->getContent();
        }

        return is_string($from) ? $from : (string) json_encode($from, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Asserts that no planted item shows in what a surface gave. With $wordAsked the asker sent
     * the word as the search text, and an answer may repeat the asker's own text: then only the
     * title is checked.
     *
     * @param  array<string, array{kind: string, id: string, word: string, title: string}>  $items
     */
    protected function assertNoLeak(array $items, mixed $from, string $where, bool $wordAsked = false): void
    {
        $text = $this->seen($from);
        foreach ($items as $item) {
            $this->assertStringNotContainsStringIgnoringCase($item['title'], $text, "The title of a private {$item['kind']} shows in: $where.");
            if (! $wordAsked) {
                $this->assertStringNotContainsStringIgnoringCase($item['word'], $text, "The word of a private {$item['kind']} shows in: $where.");
            }
        }
    }

    /** Asserts that the owner does see the item on a surface, so an empty answer cannot pass for a safe one. */
    protected function assertShown(array $item, mixed $from, string $where): void
    {
        $this->assertStringContainsStringIgnoringCase($item['title'], $this->seen($from), "The owner of a private {$item['kind']} sees it in: $where.");
    }
}
