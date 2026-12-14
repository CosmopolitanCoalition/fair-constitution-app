<?php

namespace App\Console\Commands;

use App\Services\Auth\SecretTries;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Lane sec-signin (W-0655): the operator ends a hold on wrong tries at once.
 *
 *   php artisan signin:release password ann@example.test
 *   php artisan signin:release operator_password admin
 *
 * Every hold also ends by itself after the time in config/signin.php. The act is recorded in sign_in_tries.
 */
class SignInReleaseCommand extends Command
{
    protected $signature = 'signin:release {kind : The place, for example password, operator_password, second_factor, app_password} {subject : The account email, user name or id that is held}';

    protected $description = 'End the hold on wrong sign-in tries for one account';

    public function handle(SecretTries $tries): int
    {
        $kind = (string) $this->argument('kind');
        $subject = (string) $this->argument('subject');
        $tries->release($kind, $subject);
        $tries->record($kind, 'released', $subject, Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
        $this->info('The hold is ended. The person can try again now.');

        return self::SUCCESS;
    }
}
