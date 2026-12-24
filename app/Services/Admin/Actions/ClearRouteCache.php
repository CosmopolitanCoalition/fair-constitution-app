<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use Illuminate\Support\Facades\Artisan;

/** Removes the stored copy of the route list. The node reads its routes fresh after that. */
class ClearRouteCache extends AdminAction
{
    public function id(): string
    {
        return 'clear_route_cache';
    }

    public function name(): string
    {
        return __('Clear the route cache');
    }

    public function description(): string
    {
        return __('Removes the stored copy of the list of pages. The box builds the list again on the next request.');
    }

    public function changes(): bool
    {
        return true;
    }

    public function preview(array $args): string
    {
        return 'php artisan route:clear';
    }

    public function phrases(): array
    {
        return ['clear route cache', 'clear the route cache'];
    }

    public function run(array $args): string
    {
        Artisan::call('route:clear');

        return trim(Artisan::output()) ?: __('The route cache is cleared.');
    }
}
