<?php

namespace App\Console\Commands;

use App\Services\Household\Households;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * The node operator names a head for a household that has none, or whose head's account is closed.
 * The registration with the community, when there is one, passes to that person.
 */
class HouseholdAppointHeadCommand extends Command
{
    protected $signature = 'household:appoint-head
                            {household : The id of the household}
                            {email : The email address of an adult member}';

    protected $description = 'Name a new head for a household that has no head, or whose head\'s account is closed.';

    public function handle(Households $households): int
    {
        $person = RealPeople::byEmail((string) $this->argument('email'));
        if (! $person) {
            $this->error('No account on this node has that email address.');

            return self::FAILURE;
        }
        $problem = $households->appointHead((string) $this->argument('household'), (string) $person->id);
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->info('This person is now the head of the household.');

        return self::SUCCESS;
    }
}
