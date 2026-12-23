<?php

namespace App\Console\Commands;

use App\Http\Controllers\Personal\ServicesController;
use App\Http\Controllers\Personal\SetupRecipesController;
use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupCheck;
use App\Services\Integrations\SetupRecipes;
use App\Support\SecretInput;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * W-0543 - stores the values of a connected service for one person, the same as the guided setup
 * page /connections/services/<recipe>/setup, without a page. One JSON object comes on standard
 * input by a pipe: field name to value. The key of the service is the field "secret":
 *
 *   ssh other-machine 'the command that prints the JSON object and nothing else' \
 *     | docker compose exec -T app php artisan connect:service-in telegram --user=me@example.org
 *
 * The save, the check and the removal are the acts of the page itself (ServicesController and
 * SetupRecipesController), so there is one store and one set of rules. No value is printed, logged
 * or given as an argument.
 */
class ConnectServiceInCommand extends Command
{
    /** The field name of the key, as the recipes name it. */
    private const SECRET = 'secret';

    protected $signature = 'connect:service-in {recipe : The service, for example telegram. A second account is telegram.work}
        {--user= : The email or the id of the person who owns the connection}
        {--fields : Print the field names of the service and which one is secret}
        {--check : Test the stored connection and print the result}
        {--forget : Remove the stored connection. Copied calendar and contact items stay}';

    protected $description = 'Store the values of a connected service from standard input, or check or remove the stored ones';

    public function handle(SecretInput $input): int
    {
        $key = trim((string) $this->argument('recipe'));
        if (SetupRecipes::node($key) !== null) {
            return $this->refuse(__('This setup belongs to the box and stores no values of a connected service. Use its page: :page.', ['page' => '/connections/setup/'.$key]));
        }
        if (! Integrations::validKey($key) || SetupRecipes::service($key) === null) {
            return $this->refuse(__('No service has this name. The names are: :names.', ['names' => implode(', ', array_keys(SetupRecipes::data()['services']))]));
        }
        $service = (array) Integrations::provider($key);
        $fields = $this->fieldsOf($service);
        if ($fields === []) {
            return $this->refuse(__(':name has no values to store. The person signs in with a browser on the page :page.', ['name' => $service['name'], 'page' => $this->page($key)]));
        }

        $acts = array_filter(['fields', 'check', 'forget'], fn ($o) => (bool) $this->option($o));
        if (count($acts) > 1) {
            return $this->refuse(__('Use one of --fields, --check and --forget at a time.'));
        }
        if ($this->option('fields')) {
            foreach ($fields as $name => $f) {
                $this->line($name.': '.($f['required'] ? __('required') : __('optional')).', '.($name === self::SECRET ? __('secret') : __('not secret')));
            }

            return self::SUCCESS;
        }

        $user = $this->person(trim((string) $this->option('user')));
        if ($user === null) {
            return $this->refuse(__('No person was found. Name one with --user, by email or by id.'));
        }

        try {
            return match (true) {
                (bool) $this->option('check') => $this->check($user, $key, $service),
                (bool) $this->option('forget') => $this->forget($user, $key, $service),
                default => $this->store($user, $key, $service, $fields, $input),
            };
        } catch (ValidationException $e) {
            return $this->refuse((string) collect($e->errors())->flatten()->first());
        } catch (HttpExceptionInterface $e) {
            return $this->refuse($e->getMessage() !== '' ? $e->getMessage() : __('The page refused this act.'));
        } catch (Throwable $e) {
            // The text of a database fault can hold the values, so only the kind of the fault is shown.
            return $this->refuse(__('The act failed: :kind.', ['kind' => class_basename($e)]));
        }
    }

    /** @param  array<string, array{required: bool}>  $fields */
    private function store(User $user, string $key, array $service, array $fields, SecretInput $input): int
    {
        // The page offers a service of the box to the owner of the box only.
        if (! empty(SetupRecipes::service($key)['operator_only']) && ! $user->is_operator) {
            return $this->refuse(__('Only an operator of this box connects :name.', ['name' => $service['name']]));
        }
        if ($input->isTerminal()) {
            return $this->refuse(__('Send the values by a pipe on standard input. They are not typed here and they are never an argument.'));
        }
        $json = json_decode($input->read());
        if (! $json instanceof \stdClass) {
            return $this->refuse(__('Standard input must hold one JSON object of at most :bytes bytes: field name to value.', ['bytes' => SecretInput::MAX_BYTES]));
        }
        $given = get_object_vars($json);
        // The unknown name is not repeated: it can be a value in the wrong place.
        if (array_diff_key($given, $fields) !== []) {
            return $this->refuse(__('A name in the JSON object is not a field of :name. The fields are: :fields.', ['name' => $service['name'], 'fields' => implode(', ', array_keys($fields))]));
        }
        foreach ($given as $name => $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return $this->refuse(__('The field :field must be a text or a number.', ['field' => $name]));
            }
            $given[$name] = trim((string) $value);
        }
        $missing = array_keys(array_filter($fields, fn ($f, $name) => $f['required'] && ($given[$name] ?? '') === '', ARRAY_FILTER_USE_BOTH));
        if ($missing !== []) {
            return $this->refuse(__('These required fields are missing: :fields.', ['fields' => implode(', ', $missing)]));
        }

        // The page opens with the stored values filled in. So an optional field that is left out keeps its stored value.
        $row = $this->row($user, $key);
        $stored = array_intersect_key(json_decode((string) ($row->config ?? ''), true) ?: [], $fields);
        app(ServicesController::class)->save($this->request($user, 'PUT', [
            'config' => array_diff_key($given, [self::SECRET => 1]) + $stored,
            'secret_id' => array_key_exists(self::SECRET, $given) ? null : ($row->secret_id ?? null),
            'secret_value' => ($given[self::SECRET] ?? '') !== '' ? $given[self::SECRET] : null,
        ]), $key);

        $this->info(__('The values of :name are stored for this person. The key is sealed in their vault. Fields: :fields.', ['name' => $service['name'], 'fields' => implode(', ', array_keys($given))]));
        if (isset($service['oauth'])) {
            $this->line(__('The person still signs in with a browser on the page :page.', ['page' => $this->page($key)]));
        }

        return self::SUCCESS;
    }

    private function check(User $user, string $key, array $service): int
    {
        if ($this->row($user, $key) === null) {
            return $this->refuse(__('No connection of :name is stored for this person.', ['name' => $service['name']]));
        }
        $r = app(SetupRecipesController::class)->serviceCheck($this->request($user, 'POST'), $key, app(SetupCheck::class))->getData(true);
        $line = $service['name'].': '.$r['message'];
        $r['ok'] ? $this->info($line) : $this->error($line);

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function forget(User $user, string $key, array $service): int
    {
        if ($this->row($user, $key) === null) {
            $this->info(__('No connection of :name is stored for this person.', ['name' => $service['name']]));

            return self::SUCCESS;
        }
        // A large account is removed in parts: 202 means that items are left, and the page calls again.
        do {
            $status = app(ServicesController::class)->remove($this->request($user, 'DELETE', ['keep_items' => true]), $key)->getStatusCode();
        } while ($status === 202);
        $this->info(__('The connection of :name is removed. Its key stays in the vault of the person, and the person removes it on the page :page.', ['name' => $service['name'], 'page' => '/connections']));

        return self::SUCCESS;
    }

    /** @return array<string, array{required: bool}> the fields of the form of the page, the key last */
    private function fieldsOf(array $service): array
    {
        $out = [];
        foreach ($service['fields'] as $f) {
            $out[(string) $f['key']] = ['required' => (bool) $f['required']];
        }
        if ($service['secret'] !== null) {
            $out[self::SECRET] = ['required' => empty($service['secret_optional'])];
        }

        return $out;
    }

    private function person(string $who): ?User
    {
        if ($who === '') {
            return null;
        }
        if (Str::isUuid($who)) {
            return User::query()->find($who);
        }
        // The same reading of an email as the sign-in page.
        $email = mb_strtolower($who);

        return User::query()->where('email', $email)->first() ?? User::query()->whereRaw('lower(email) = ?', [$email])->first();
    }

    private function row(User $user, string $key): ?object
    {
        return DB::table('user_integrations')->where(['user_id' => (string) $user->id, 'provider' => $key])->first();
    }

    /** The request the page sends, as this person. It stays inside this process. */
    private function request(User $user, string $method, array $data = []): Request
    {
        $request = Request::create('/', $method, $data);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function page(string $key): string
    {
        return '/connections/services/'.$key.'/setup';
    }

    private function refuse(string $sentence): int
    {
        $this->error($sentence);

        return self::FAILURE;
    }
}
