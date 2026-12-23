<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\RefusedPayload;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\Backup\PeopleRestore;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Devices\DevicePairing;
use App\Services\Drafts\Drafts;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Services\Replication\ReplicationStores;
use App\Support\CredentialVault;
use App\Support\LockedArea;
use App\Support\SecretVault;
use App\Support\Totp;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Security run, data at rest (W-0660, lane sec-rest). Runs on the sqlite fixture connection.
 *
 * 1. Every column that holds a secret or private text, with its storage form (COLUMNS). Each kind
 *    is written through the app and the raw row is read back: no clear value, and a value that only
 *    needs checking is a hash.
 * 2. A sealed value does not open under another application key, and a changed one is refused.
 * 3. No secret reaches the log, a refused filing's audit payload, an exception page, a queued job
 *    or another person's response.
 * 4. A people backup made by the command is sealed and holds no clear text. A restore into empty
 *    tables gives the same people, memberships and rows, refuses a changed backup, and takes its
 *    key from the operator or the box, never from the backup folder.
 * 5. The copy of a person's data holds that person's rows only.
 */
class SecurityAtRestTest extends TestCase
{
    /**
     * Every column that holds a secret or private text, and how it is stored, as read from the
     * code in fleet 15. The forms:
     *   envelope  CredentialVault: node key (from APP_KEY) wraps an owner key, which wraps a data key per row
     *   vault     SecretVault "v1.": AES-256-GCM, key from APP_KEY and a per-row id
     *   crypt     Laravel Crypt (APP_KEY)
     *   kek       wrapped by a key made from APP_KEY by its own service
     *   sha256    one-way hash of a random value; bcrypt: one-way hash of a chosen value
     *   plain     kept as clear text; the reason is in the note
     */
    public const COLUMNS = [
        ['user_secrets', 'ciphertext', 'envelope', 'tokens, keys, app passwords, stream keys, hook and payment secrets, certificate keys'],
        ['user_secrets', 'wrapped_key', 'envelope', 'the data key of the row'],
        ['user_secrets', 'hint', 'plain', 'last 4 characters of a value of 12 or more, so the owner can tell keys apart'],
        ['credential_owner_keys', 'wrapped_key', 'envelope', 'owner key under the node key'],
        ['assistant_memories', 'ciphertext', 'envelope', 'what the assistant keeps of a person'],
        ['voice_prints', 'ciphertext', 'envelope', 'a voice print'],
        ['web_push_keys', 'sealed_key', 'envelope', 'the push signing key (older rows: private_key under crypt)'],
        ['web_push_subscriptions', 'subscription', 'crypt', 'a device push address'],
        ['user_two_factor', 'secret_encrypted', 'crypt', 'second-factor seed'],
        ['user_two_factor', 'recovery_codes', 'sha256', 'each recovery code'],
        ['api_keys', 'key_hash', 'sha256', 'personal API keys and device keys'],
        ['device_pairings', 'code_hash', 'sha256', 'the pairing code'],
        ['device_pairings', 'poll_hash', 'sha256', 'the device poll secret'],
        ['account_reset_links', 'token_hash', 'sha256', 'a reset link'],
        ['room_broadcasts', 'push_token_hash', 'sha256', 'a stream push token'],
        ['room_broadcasts', 'sealed_addresses', 'crypt', 'stream addresses with their keys'],
        ['users', 'password', 'bcrypt', 'the sign-in password'],
        ['display_pins', 'pin_hash', 'bcrypt', 'the shared display PIN'],
        ['locked_area_pins', 'pin_hash', 'bcrypt', 'the locked-area PIN'],
        ['users', 'remember_token', 'plain', 'framework remember token; the cookie that carries it is encrypted with APP_KEY'],
        ['personal_drafts', 'sealed', 'vault', 'unsent draft text'],
        ['dm_messages', 'body_sealed', 'vault', 'a direct message'],
        ['dm_reports', 'copy_sealed', 'vault', 'the copy of a reported message'],
        ['message_translations', 'translated_sealed', 'vault', 'a translated message'],
        ['assistant_approvals', 'sealed', 'kek', 'a ballot choice waiting for the person'],
        ['elections', 'ballot_key_wrapped', 'kek', 'the ballot wrap key of an election'],
        ['instance_settings', 'private_key_encrypted', 'crypt', 'the node signing key'],
        ['oidc_signing_keys', 'private_pem_encrypted', 'crypt', 'the sign-in signing key'],
        ['article_mail_readers', 'email', 'crypt', 'a reader address (email_hash for lookup)'],
        ['outside_channels', 'hook_token', 'plain', 'part of a webhook address; the signing secret in user_secrets is the guard'],
        ['payment_connections', 'notice_token', 'plain', 'part of a notice address; the provider signature is the guard'],
        ['sites', 'verify_token', 'plain', 'published in DNS by design'],
        ['personal_notes', 'body', 'plain', 'note text; a locked note is a read gate, not sealed at rest'],
        ['matrix_identities', 'device_master_key', 'plain', 'no code writes this column'],
    ];

    private const FORMS = ['envelope', 'vault', 'crypt', 'kek', 'sha256', 'bcrypt', 'plain'];

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_14_140000_create_display_pins_table',
            '2026_12_17_120000_create_device_pairings', '2026_12_22_140000_create_personal_drafts',
            '2026_12_24_140000_create_locked_areas',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->assertNotSame('', (string) config('app.key'), 'The fixture needs an application key.');
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/srs-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp, 0700, true);
        config(['backup.seal_key' => null, 'backup.root' => $this->tmp.'/backups', 'backup.people_dir' => $this->tmp.'/backups/people', 'backup.batch_rows' => 2]);
    }

    protected function tearDown(): void
    {
        (new BackupStore)->remove($this->tmp);
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw-'.$email), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A value that looks like a secret and is made of joined pieces, so no scanner takes it for a real key. */
    private function clear(string $kind): string
    {
        return implode('-', ['srs', $kind, Str::random(12), Str::random(12)]);
    }

    /** The raw row as the database holds it, as one text. */
    private function raw(string $table, string $column, string $value): string
    {
        return (string) json_encode((array) DB::table($table)->where($column, $value)->first());
    }

    // ── 1. The inventory, and each kind written through the app ─────────────

    public function test_the_inventory_names_a_known_storage_form_for_every_secret_column(): void
    {
        $seen = [];
        foreach (self::COLUMNS as [$table, $column, $form, $note]) {
            $this->assertContains($form, self::FORMS, "$table.$column");
            $this->assertNotSame('', $note, "$table.$column needs a note");
            $this->assertArrayNotHasKey("$table.$column", $seen, "$table.$column is listed twice");
            $seen["$table.$column"] = true;
        }
        // Each column of this fixture that the inventory names exists, so the list follows the schema.
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table)) {
                $this->assertTrue(Schema::hasColumn($table, $column), "$table.$column is in the inventory but not in the table");
            }
        }
    }

    public function test_each_kind_of_secret_is_stored_sealed_or_hashed_and_never_clear(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);

        // An owned credential, through the Connections page.
        $value = $this->clear('cred');
        $this->postJson('/connections/secrets', ['name' => 'mail login', 'provider' => 'x', 'value' => $value])->assertCreated();
        $row = DB::table('user_secrets')->where('user_id', $ann->id)->where('name', 'mail login')->first();
        $this->assertStringStartsWith('v2.', (string) $row->ciphertext);
        $this->assertStringNotContainsString($value, $this->raw('user_secrets', 'id', (string) $row->id));
        $this->assertSame('…'.substr($value, -4), $row->hint);
        $this->assertSame($value, CredentialVault::open($row));
        $owner = DB::table('credential_owner_keys')->where('owner_type', 'user')->where('owner_id', $ann->id)->first();
        $this->assertNotNull($owner);
        $this->assertNotSame(32, strlen((string) $owner->wrapped_key), 'the owner key is wrapped, not stored raw');

        // A personal API key: only its SHA-256 is kept.
        $key = (string) $this->postJson('/connections/keys', ['name' => 'automation', 'scopes' => ['notes:read']])->assertCreated()->json('key');
        $this->assertNotSame('', $key);
        $this->assertStringNotContainsString($key, (string) json_encode(DB::table('api_keys')->where('user_id', $ann->id)->get()));
        $this->assertSame(1, DB::table('api_keys')->where('key_hash', hash('sha256', $key))->count());

        // The second factor: the seed is encrypted, the recovery codes are hashed.
        $twoFactor = app(TwoFactor::class);
        $seed = $twoFactor->start((string) $ann->id, $ann->email)['secret'];
        $codes = $twoFactor->confirm((string) $ann->id, Totp::code($seed, Totp::step()));
        $this->assertIsArray($codes);
        $tf = $this->raw('user_two_factor', 'user_id', (string) $ann->id);
        $this->assertStringNotContainsString($seed, $tf);
        $this->assertSame($seed, Crypt::decryptString((string) DB::table('user_two_factor')->where('user_id', $ann->id)->value('secret_encrypted')));
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $tf);
            $this->assertStringContainsString(hash('sha256', $code), $tf);
        }

        // An unsent draft is sealed.
        $words = 'srs private draft words '.Str::random(10);
        $this->assertTrue(app(Drafts::class)->save((string) $ann->id, 'mail:new', $words)['saved']);
        $draft = $this->raw('personal_drafts', 'user_id', (string) $ann->id);
        $this->assertStringNotContainsString($words, $draft);
        $this->assertStringContainsString('v1.', $draft);
        $this->assertSame($words, app(Drafts::class)->read((string) $ann->id, 'mail:new')['text'] ?? null);

        // A device pairing keeps hashes of the code and of the poll secret.
        $pairing = app(DevicePairing::class)->start('Kitchen screen', 'tv');
        $pairRow = (array) DB::table('device_pairings')->where('code_hash', DevicePairing::hashCode($pairing['code']))->first();
        $this->assertNotSame([], $pairRow);
        $this->assertSame(hash('sha256', $pairing['poll_token']), $pairRow['poll_hash']);
        $this->assertStringNotContainsString($pairing['poll_token'], (string) json_encode($pairRow));
        $this->assertStringNotContainsString(DevicePairing::normalize($pairing['code']), (string) json_encode($pairRow));

        // The PINs are stored as password hashes.
        LockedArea::setPin((string) $ann->id, '482619');
        $pin = (string) DB::table('locked_area_pins')->where('user_id', $ann->id)->value('pin_hash');
        $this->assertStringNotContainsString('482619', $pin);
        $this->assertTrue(Hash::check('482619', $pin));
        app(SharedDisplay::class)->setPin((string) $ann->id, '5937');
        $displayPin = (string) DB::table('display_pins')->where('user_id', $ann->id)->value('pin_hash');
        $this->assertStringNotContainsString('5937', $displayPin);
        $this->assertTrue(Hash::check('5937', $displayPin));

        // The password is a hash.
        $this->assertTrue(Hash::check('pw-ann@example.test', (string) DB::table('users')->where('id', $ann->id)->value('password')));
    }

    // ── 2. Another key, a changed value ──────────────────────────────────────

    public function test_a_sealed_value_does_not_open_with_another_key_and_a_changed_value_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $value = $this->clear('vault');
        $id = PersonalSecrets::keep((string) $ann->id, 'stream key', 'x', $value);
        $row = DB::table('user_secrets')->where('id', $id)->first();
        $this->assertSame($value, CredentialVault::open($row));

        // A changed byte in the sealed value: refused, never garbage.
        $body = base64_decode(substr((string) $row->ciphertext, 3), true);
        $body[strlen($body) - 1] = chr(ord($body[strlen($body) - 1]) ^ 1);
        $this->assertNull(CredentialVault::open((object) (['ciphertext' => 'v2.'.base64_encode($body)] + (array) $row)));
        // The sealed value moved to another row id does not open.
        $this->assertNull(CredentialVault::open((object) (['id' => (string) Str::uuid()] + (array) $row)));

        $first = SecretVault::seal('person-one', $value);
        $this->assertSame($value, SecretVault::open('person-one', $first));
        $this->assertNull(SecretVault::open('person-two', $first), 'a sealed value copied to another person does not open');
        $changed = 'v1.'.base64_encode(strrev((string) base64_decode(substr($first, 3), true)));
        $this->assertNull(SecretVault::open('person-one', $changed));

        $crypted = Crypt::encryptString($value);
        $appKey = (string) config('app.key');
        $other = 'base64:'.base64_encode(random_bytes(32));
        try {
            // A copy of the database on a box with another application key.
            config(['app.key' => $other]);
            try {
                $opened = CredentialVault::open($row);
            } catch (\RuntimeException) {
                $opened = null;
            }
            $this->assertNull($opened, 'the envelope does not open under another application key');
            $this->assertNull(SecretVault::open('person-one', $first));
        } finally {
            config(['app.key' => $appKey]);
        }
        $this->assertSame($value, CredentialVault::open($row), 'the right key still opens it');

        $foreign = new Encrypter(random_bytes(32), (string) config('app.cipher', 'AES-256-CBC'));
        try {
            $foreign->decryptString($crypted);
            $this->fail('A Crypt value opened under another key.');
        } catch (DecryptException) {
        }
        try {
            Crypt::decryptString(substr($crypted, 0, -4).'AAAA');
            $this->fail('A changed Crypt value was returned.');
        } catch (DecryptException) {
        }
    }

    public function test_a_key_rotation_re_seals_drafts_and_credentials(): void
    {
        $ann = $this->person('ann@example.test');
        $words = 'srs draft before rotation '.Str::random(8);
        app(Drafts::class)->save((string) $ann->id, 'mail:new', $words);
        $value = $this->clear('rotate');
        $id = PersonalSecrets::keep((string) $ann->id, 'stream key', 'x', $value);
        $env = $this->tmp.'/rotate.env';
        file_put_contents($env, "APP_NAME=test\nAPP_KEY=".config('app.key')."\n");
        $appKey = (string) config('app.key');
        // W-0489: the command runs as root in the container and the new file keeps the owner and the mode.
        chmod($env, 0640);
        @chown($env, 33);
        clearstatcache();
        $was = [fileowner($env), filegroup($env), fileperms($env)];

        $this->artisan('security:rotate-app-key', ['--env-path' => $env])->assertSuccessful();
        clearstatcache();
        $this->assertSame($was, [fileowner($env), filegroup($env), fileperms($env)]);
        preg_match('/^APP_KEY=(.*)$/m', (string) file_get_contents($env), $hit);
        $this->assertNotSame($appKey, $hit[1] ?? $appKey);
        try {
            config(['app.key' => $hit[1]]);
            $this->assertSame($words, app(Drafts::class)->read((string) $ann->id, 'mail:new')['text'] ?? null);
            $this->assertSame($value, CredentialVault::open(DB::table('user_secrets')->where('id', $id)->first()));
        } finally {
            config(['app.key' => $appKey]);
        }
    }

    // ── 3. Logs, refused filings, exception pages, queued jobs, other people ──

    public function test_no_secret_reaches_the_log_or_another_persons_response(): void
    {
        $logged = [];
        app('events')->listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $value = $this->clear('log');
        $this->actingAs($ann)->postJson('/connections/secrets', ['name' => 'hook', 'provider' => 'x', 'value' => $value])->assertCreated();
        $id = (string) DB::table('user_secrets')->where('user_id', $ann->id)->where('name', 'hook')->value('id');

        // A wrong password is refused and gives nothing.
        $wrong = $this->actingAs($ann)->postJson("/connections/secrets/$id/reveal", ['password' => 'not-it']);
        $wrong->assertStatus(422);
        $this->assertStringNotContainsString($value, (string) $wrong->getContent());
        // Another person, with their own right password, gets nothing of Ann's credential.
        foreach (["/connections/secrets/$id/reveal", "/connections/secrets/$id/grants", "/connections/secrets/$id/transfer"] as $path) {
            $out = $this->actingAs($bo)->postJson($path, ['password' => 'pw-bo@example.test', 'email' => 'bo@example.test']);
            $this->assertContains($out->status(), [403, 404, 422], $path);
            $this->assertStringNotContainsString($value, (string) $out->getContent(), $path);
        }
        $out = $this->actingAs($bo)->getJson("/connections/secrets/$id/access");
        $out->assertStatus(404);
        $this->assertSame((string) $ann->id, (string) DB::table('user_secrets')->where('id', $id)->value('owner_id'));
        // The owner, with the right password, reads it. The reveal is recorded.
        $this->assertSame($value, $this->actingAs($ann)->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-ann@example.test'])->assertOk()->json('value'));
        $this->assertSame(1, DB::table('credential_uses')->where('credential_id', $id)->where('use', 'reveal')->count());

        foreach ($logged as $line) {
            $this->assertStringNotContainsString($value, $line);
        }
    }

    public function test_a_refused_filing_keeps_no_secret_and_no_private_text_in_its_audit_payload(): void
    {
        $motion = 'The defendant asks the court to set aside the order because '.str_repeat('of private facts ', 20);
        $statement = 'my neighbour owes me money';
        $payload = [
            'case_id' => (string) Str::uuid(),
            'form_choice' => 'dismiss',
            'motion_text' => $motion,
            'dispute_statement' => $statement,
            'client_secret' => 'cs-'.Str::random(20),
            'access_token' => 'at-'.Str::random(20),
            'Private_Key' => 'pk-'.Str::random(20),
            'rankings' => ['a', 'b'],
            'parties' => [['name' => 'Bo', 'notes' => 'a short private note', 'api_key' => 'ak-'.Str::random(20)]],
            'secretary_id' => 'kept',
        ];
        // The engine's own refusal step, as ConstitutionalEngine::file() calls it on a refusal.
        $engine = (new \ReflectionClass(ConstitutionalEngine::class))->newInstanceWithoutConstructor();
        $out = (new \ReflectionMethod(ConstitutionalEngine::class, 'sanitize'))->invoke($engine, $payload);
        $text = (string) json_encode($out);

        foreach ([$motion, $statement, $payload['client_secret'], $payload['access_token'], $payload['Private_Key'], 'a short private note', $payload['parties'][0]['api_key']] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
        $this->assertSame(['digest' => hash('sha256', $motion), 'length' => mb_strlen($motion)], $out['motion_text']);
        $this->assertSame(['digest' => hash('sha256', $statement), 'length' => mb_strlen($statement)], $out['dispute_statement']);
        $this->assertSame($payload['case_id'], $out['case_id']);
        $this->assertSame('dismiss', $out['form_choice']);
        $this->assertSame('kept', $out['secretary_id']);
        $this->assertArrayNotHasKey('rankings', $out);
        $this->assertArrayNotHasKey('client_secret', $out);
        $this->assertSame('Bo', $out['parties'][0]['name']);
        $this->assertTrue(RefusedPayload::isSecretName('webhook_signing_secret'));
        $this->assertFalse(RefusedPayload::isSecretName('secretary'));
    }

    public function test_an_exception_page_and_a_queued_job_carry_no_secret(): void
    {
        $value = $this->clear('boom');
        config(['app.debug' => false]);
        Route::get('/srs-boom', fn () => throw new \RuntimeException('failed with '.$value));
        $json = $this->getJson('/srs-boom');
        $json->assertStatus(500);
        $this->assertStringNotContainsString($value, (string) $json->getContent());
        $page = $this->get('/srs-boom');
        $page->assertStatus(500);
        $this->assertStringNotContainsString($value, (string) $page->getContent());

        // No queued job or mail takes a secret as an argument: a job payload is written to the queue in clear.
        $found = [];
        foreach (['Jobs', 'Mail'] as $folder) {
            $base = app_path($folder);
            if (! is_dir($base)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $class = 'App\\'.$folder.'\\'.str_replace(['/', '.php'], ['\\', ''], substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $base)) + 1));
                try {
                    // A job that implements ShouldBeEncrypted is written to the queue encrypted, not in clear
                    // (RestoreBackupJob, commit 5585de1b1: its payload may carry the backup key).
                    $ctor = class_exists($class) && ! is_subclass_of($class, \Illuminate\Contracts\Queue\ShouldBeEncrypted::class)
                        ? (new \ReflectionClass($class))->getConstructor() : null;
                } catch (\Throwable) {
                    $ctor = null;
                }
                foreach ($ctor?->getParameters() ?? [] as $param) {
                    if (RefusedPayload::isSecretName(Str::snake($param->getName()))) {
                        $found[] = $class.'::$'.$param->getName();
                    }
                }
            }
        }
        $this->assertSame([], $found, 'A queued class takes a secret as an argument.');
    }

    // ── 4. Backup and restore ────────────────────────────────────────────────

    /** Two real people in one household, with a credential, a second factor, tasks and notes, and one simulated person. */
    private function world(): array
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $sim = $this->person('sim-000001@world.invalid');
        $value = $this->clear('backup');
        PersonalSecrets::keep((string) $ann->id, 'stream key', 'x', $value);
        $seed = app(TwoFactor::class)->start((string) $ann->id, $ann->email)['secret'];
        $note = 'srs note body '.Str::random(12);
        foreach ([$ann, $bo, $sim] as $i => $p) {
            DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $p->id, 'title' => "task of {$p->email}", 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $p->id, 'title' => 'n', 'body' => $note.$i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $home = app(Households::class)->home((string) $ann->id);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home->id, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active',
            'invited_by' => $ann->id, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return compact('ann', 'bo', 'sim', 'value', 'seed', 'note');
    }

    /** @return array<string, list<array<string, mixed>>> the rows of real people that a restore must bring back */
    private function snapshot(): array
    {
        $real = DB::table('users')->where('email', 'not like', '%.invalid')->pluck('id')->all();
        $out = ['users' => DB::table('users')->whereIn('id', $real)->orderBy('id')->get()];
        foreach (['personal_tasks', 'personal_notes', 'household_members', 'user_secrets', 'user_two_factor'] as $t) {
            $out[$t] = DB::table($t)->whereIn('user_id', $real)->orderBy($t === 'user_two_factor' ? 'user_id' : 'id')->get();
        }
        $out['households'] = DB::table('households')->orderBy('id')->get();
        $out['credential_owner_keys'] = DB::table('credential_owner_keys')->where('owner_type', 'user')->whereIn('owner_id', $real)->orderBy('id')->get();

        return array_map(fn ($rows) => $rows->map(fn ($r) => (array) $r)->all(), $out);
    }

    private function makeBackup(): string
    {
        $this->artisan('backup:people')->assertSuccessful();
        $dir = app(BackupStore::class)->newest('people');
        $this->assertNotNull($dir);

        return (string) $dir;
    }

    public function test_a_backup_is_sealed_and_holds_no_clear_text_or_key(): void
    {
        $w = $this->world();
        $dir = $this->makeBackup();
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true);
        $this->assertTrue(BackupSeal::isSealed($manifest));
        $this->assertNull(BackupSeal::checkManifest($manifest, (string) BackupSeal::configuredKey()));
        foreach (['users', 'households', 'credential_owner_keys', 'household_members', 'personal_notes', 'user_secrets', 'user_two_factor'] as $t) {
            $this->assertArrayHasKey($t, $manifest['tables'], "$t is in the backup");
        }

        $appKey = (string) config('app.key');
        $keyBytes = str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
        foreach (glob("$dir/*") ?: [] as $file) {
            $bytes = (string) file_get_contents($file);
            foreach ([$w['value'], $w['seed'], $w['note'], 'ann@example.test', substr($appKey, 7), $keyBytes, (string) BackupSeal::configuredKey()] as $hidden) {
                $this->assertStringNotContainsString($hidden, $bytes, basename($file).' holds a clear value or the key');
            }
            if (str_ends_with($file, '.jsonl.gz')) {
                $this->assertStringStartsWith(BackupSeal::MAGIC, $bytes, basename($file).' is sealed');
            }
        }
        // Only the backup's own files are in the folder.
        $listed = array_merge(['manifest.json'], array_map(fn ($t) => "$t.jsonl.gz", array_keys($manifest['tables'])));
        $this->assertEqualsCanonicalizing($listed, array_map('basename', glob("$dir/*") ?: []));
        // The simulated person is not in it.
        $users = implode("\n", iterator_to_array(BackupSeal::tableLines($dir, 'users', $manifest, BackupSeal::configuredKey()), false));
        $this->assertStringContainsString('ann@example.test', $users);
        $this->assertStringNotContainsString('world.invalid', $users);
    }

    public function test_a_restore_into_empty_tables_gives_the_same_people_memberships_and_rows(): void
    {
        $w = $this->world();
        $before = $this->snapshot();
        $dir = $this->makeBackup();
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true);

        // The tables are emptied, as on a blank machine. The children go first.
        foreach (array_reverse(array_keys($manifest['tables'])) as $table) {
            DB::table($table)->delete();
        }
        DB::table('users')->delete();
        $this->assertSame(0, DB::table('users')->count());

        $this->artisan('backup:restore-people', ['--from' => $dir, '--live' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertEquals($before, $this->snapshot());

        // The node runs with the same data: the credential opens and the second factor answers.
        $row = DB::table('user_secrets')->where('user_id', $w['ann']->id)->where('name', 'stream key')->first();
        $this->assertSame($w['value'], CredentialVault::open($row));
        $this->assertSame($w['seed'], Crypt::decryptString((string) DB::table('user_two_factor')->where('user_id', $w['ann']->id)->value('secret_encrypted')));
        $this->assertSame(2, DB::table('household_members')->where('household_id', DB::table('households')->value('id'))->where('status', 'active')->count());
    }

    public function test_a_changed_backup_is_refused_before_any_row_is_written(): void
    {
        $this->world();
        $dir = $this->makeBackup();
        $manifestText = (string) file_get_contents("$dir/manifest.json");
        $manifest = json_decode($manifestText, true);
        $restore = fn () => app(PeopleRestore::class);
        DB::table('personal_tasks')->delete();

        // A changed file with its new hash written into the list: the signed list no longer matches.
        $file = "$dir/personal_tasks.jsonl.gz";
        $original = (string) file_get_contents($file);
        $changed = $original;
        $changed[strlen($changed) - 1] = chr(ord($changed[strlen($changed) - 1]) ^ 1);
        file_put_contents($file, $changed);
        $forged = $manifest;
        $forged['tables']['personal_tasks']['sha256'] = hash('sha256', $changed);
        file_put_contents("$dir/manifest.json", json_encode($forged));
        $out = $restore()->toLive($dir, 'overwrite');
        $this->assertStringContainsString('was changed', implode(' ', $out['problems']));
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->artisan('backup:restore-people', ['--from' => $dir, '--live' => true, '--no-interaction' => true])->assertFailed();
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // The frame itself refuses a changed byte, a cut file and a file moved from another table.
        $key = (string) BackupSeal::configuredKey();
        $label = BackupSeal::label($manifest['seal']['backup_id'], 'personal_tasks');
        foreach (['changed' => $changed, 'cut' => substr($original, 0, -20)] as $name => $bytes) {
            file_put_contents($file, $bytes);
            try {
                iterator_to_array(BackupSeal::lines($file, $key, $label), false);
                $this->fail("A $name file was read.");
            } catch (\RuntimeException) {
            }
        }
        try {
            iterator_to_array(BackupSeal::lines("$dir/users.jsonl.gz", $key, $label), false);
            $this->fail('A file of another table was read as this table.');
        } catch (\RuntimeException) {
        }
        file_put_contents($file, $original);
        file_put_contents("$dir/manifest.json", $manifestText);
        $this->assertSame([], $restore()->verify($dir));

        // A backup without a seal is refused unless the operator says it is his.
        $plain = $this->tmp.'/plain';
        mkdir($plain, 0700, true);
        file_put_contents("$plain/personal_tasks.jsonl.gz", gzencode(json_encode(['id' => (string) Str::uuid(), 'title' => 'forged'])."\n"));
        file_put_contents("$plain/manifest.json", json_encode(['tables' => ['personal_tasks' => ['rows' => 1, 'sha256' => hash_file('sha256', "$plain/personal_tasks.jsonl.gz")]]]));
        $this->assertStringContainsString('no seal', implode(' ', $restore()->verify($plain)));
        $this->assertSame([], $restore()->useKey(null, true)->verify($plain));
        $this->artisan('backup:restore-people', ['--from' => $plain, '--into' => 'srs_plain', '--no-interaction' => true])->assertFailed();
    }

    public function test_a_restore_takes_its_key_from_the_operator_never_from_the_backup_folder(): void
    {
        $this->world();
        $dir = $this->makeBackup();
        $appKey = (string) config('app.key');
        try {
            // A blank machine: its own new application key.
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
            $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'srs_one', '--drop' => true, '--no-interaction' => true])->assertFailed();
            $this->assertSame([], app(PeopleRestore::class)->scratchTables('srs_one'));

            // A key file kept inside the backup folder is refused.
            file_put_contents("$dir/key.txt", $appKey);
            $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'srs_one', '--key-file' => "$dir/key.txt", '--no-interaction' => true])
                ->expectsOutputToContain('inside the backup folder')->assertFailed();
            unlink("$dir/key.txt");

            // A wrong key given at the prompt is refused. The right one opens the backup.
            $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'srs_one', '--drop' => true])
                ->expectsQuestion('The backup key', 'base64:'.base64_encode(random_bytes(32)))->assertFailed();
            $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'srs_one', '--drop' => true])
                ->expectsQuestion('The backup key', $appKey)->assertSuccessful();

            // A key file kept apart from the backup opens it too.
            file_put_contents($this->tmp.'/backup.key', $appKey);
            $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'srs_one', '--drop' => true, '--key-file' => $this->tmp.'/backup.key', '--no-interaction' => true])->assertSuccessful();
        } finally {
            config(['app.key' => $appKey]);
        }
        // A key of its own (BACKUP_SEAL_KEY) seals the next backup; the application key then does not open it.
        config(['backup.seal_key' => 'base64:'.base64_encode(random_bytes(32))]);
        $other = app(BackupStore::class)->root('people').'/20270105T150000Z';
        app(\App\Services\Backup\PeopleBackup::class)->dump($other);
        $this->assertSame([], app(PeopleRestore::class)->verify($other));
        $this->assertStringContainsString('does not belong', implode(' ', app(PeopleRestore::class)->useKey(BackupSeal::keyFromText($appKey))->verify($other)));
    }

    // ── 5. The copy of a person's data ───────────────────────────────────────

    public function test_the_copy_of_a_persons_data_holds_that_persons_rows_only(): void
    {
        $w = $this->world();
        $stores = app(ReplicationStores::class);
        $this->assertNotSame([], $stores->available('person'));
        $seen = 0;
        foreach ($stores->available('person') as $store) {
            foreach ($stores->units('person', (string) $w['ann']->id, $store, 4096, 2) as $unit) {
                foreach (array_filter(explode("\n", $unit['plain'])) as $line) {
                    $row = json_decode($line, true);
                    $this->assertSame((string) $w['ann']->id, (string) ($row['user_id'] ?? ''), "$store holds a row of another person");
                    $seen++;
                }
                $this->assertStringNotContainsString('bo@example.test', $unit['plain']);
                $this->assertStringNotContainsString('world.invalid', $unit['plain']);
            }
        }
        $this->assertGreaterThanOrEqual(2, $seen, 'Ann has a task and a note to copy');
    }
}
