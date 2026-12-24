<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use Illuminate\Support\Facades\Artisan;
use InvalidArgumentException;

/** Puts one failed job back on the queue. */
class RetryFailedJob extends AdminAction
{
    public function id(): string
    {
        return 'retry_failed_job';
    }

    public function name(): string
    {
        return __('Retry a failed job');
    }

    public function description(): string
    {
        return __('Puts one failed background job back on the queue, so it runs again.');
    }

    public function changes(): bool
    {
        return true;
    }

    public function fields(): array
    {
        return ['job' => __('The id of the failed job, from the failed jobs list')];
    }

    public function check(array $args): array
    {
        $job = strtolower(trim((string) ($args['job'] ?? '')));
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $job)) {
            throw new InvalidArgumentException(__('Give the id of the failed job. Copy it from the failed jobs list.'));
        }

        return ['job' => $job];
    }

    public function preview(array $args): string
    {
        return 'php artisan queue:retry '.$args['job'];
    }

    public function phrases(): array
    {
        return ['retry failed job', 'retry the failed job', 'retry job'];
    }

    public function run(array $args): string
    {
        $query = FailedJobs::table();
        if ($query === null || ! $query->where('uuid', $args['job'])->exists()) {
            return __('There is no failed job with that id. Nothing was changed.');
        }
        Artisan::call('queue:retry', ['id' => [$args['job']]]);

        return trim(Artisan::output()) ?: __('The job is back on the queue.');
    }
}
