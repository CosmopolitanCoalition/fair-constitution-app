<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * The accounts registered on this node, for the node operator. One page of 50 at a time, found by
 * name or email. The sign-in facts beside each account are counted for that page only.
 *
 * Simulation people (email under the reserved `.invalid` domain) are left out: a demo box holds
 * millions of them. The predicate below is the one the partial index `users_real_accounts_idx` is
 * built on, so the list and its count never scan the whole table.
 */
class PeopleController extends Controller
{
    private const PAGE = 50;

    public function show(Request $request)
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $d = $request->validate(['q' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1|max:100000']);
        $q = mb_strtolower(trim((string) ($d['q'] ?? '')));
        $page = (int) ($d['page'] ?? 1);
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
        $base = DB::table('users')->whereNull('deleted_at')->whereRaw("email NOT LIKE '%.invalid'")
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw("lower(email) like ? escape '!'", [$like])->orWhereRaw("lower(name) like ? escape '!'", [$like])));
        $rows = (clone $base)->orderBy('created_at')->orderBy('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['id', 'name', 'email', 'status', 'is_operator', 'created_at']);
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $ids = $rows->pluck('id')->all();
        $count = fn (string $table, string $column = 'user_id') => Schema::hasTable($table)
            ? DB::table($table)->whereIn($column, $ids)->groupBy($column)->selectRaw("$column as k, count(*) as n")->pluck('n', 'k') : collect();
        $twoFactor = Schema::hasTable('user_two_factor') ? DB::table('user_two_factor')->whereIn('user_id', $ids)->whereNotNull('confirmed_at')->pluck('user_id')->flip() : collect();
        $seen = Schema::hasTable('user_sessions') ? DB::table('user_sessions')->whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('user_id as k, max(last_seen_at) as t')->pluck('t', 'k') : collect();
        $passkeys = $count('user_passkeys');
        $identities = $count('user_identities');
        $secrets = $count('user_secrets');
        $services = $count('user_integrations');

        return Inertia::render('Node/People', [
            'people' => $rows->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status, 'operator' => (bool) $u->is_operator, 'joined' => $u->created_at,
                'two_factor' => $twoFactor->has($u->id), 'passkeys' => (int) ($passkeys[$u->id] ?? 0), 'linked' => (int) ($identities[$u->id] ?? 0),
                'secrets' => (int) ($secrets[$u->id] ?? 0), 'services' => (int) ($services[$u->id] ?? 0), 'last_seen' => $seen[$u->id] ?? null,
            ])->values(),
            'total' => (clone $base)->count(),
            'q' => $q, 'page' => $page, 'more' => $more,
            'registration' => (string) config('cga.registration', 'open'),
        ]);
    }
}
