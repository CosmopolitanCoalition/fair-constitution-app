<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The front page of Settings: one tile per area, each with its present state, so a person sees what is set up and what is not. */
class SettingsController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $uid = (string) $user->id;
        // A missing table on an older box reads as "nothing yet" and never breaks the page.
        $count = fn (string $table, ?callable $where = null) => (int) rescue(function () use ($table, $uid, $where) {
            $q = DB::table($table)->where('user_id', $uid);

            return ($where ? $where($q) : $q)->count();
        }, 0, false);

        return Inertia::render('Personal/Settings', [
            'person' => ['name' => $user->display_name ?? $user->name, 'email' => $user->email],
            // W-0774: the owner also gets the tile 'Rehearse setup'.
            'is_owner' => DisplaySession::operator($request),
            'state' => [
                'two_factor' => $count('user_two_factor', fn ($q) => $q->whereNotNull('confirmed_at')) > 0,
                'passkeys' => $count('user_passkeys'),
                'sessions' => $count('user_sessions', fn ($q) => $q->whereNull('revoked_at')),
                'services' => $count('user_integrations'),
                'secrets' => $count('user_secrets', fn ($q) => $q->where('kind', '!=', 'oauth')),
                'keys' => $count('api_keys', fn ($q) => $q->whereNull('revoked_at')),
                'devices' => $count('device_pairings', fn ($q) => $q->where('status', 'paired')),
            ],
        ]);
    }
}
