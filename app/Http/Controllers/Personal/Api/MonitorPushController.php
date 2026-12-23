<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Monitoring\MonitorProblems;
use App\Services\Monitoring\MonitorSources;
use App\Services\Monitoring\ZabbixAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane monitoring (W-0724): the inbound address a Zabbix server pushes problems to.
 *
 * The address names one source. The caller presents the secret the node made for that source,
 * in the X-Monitor-Secret header or as a bearer token. A wrong or missing secret, or a source with
 * no secret, gets the same "not found" answer, so the address tells a stranger nothing. A pushed
 * problem is handled exactly as a polled one: one signal and one task, and the task closes when a
 * push says the problem is resolved.
 */
class MonitorPushController extends Controller
{
    public function push(Request $r, string $source, MonitorProblems $problems)
    {
        $row = MonitorSources::ready() && Str::isUuid($source) ? DB::table('monitor_sources')->where('id', $source)->first() : null;
        $given = (string) ($r->header('X-Monitor-Secret') ?: $r->bearerToken() ?: '');
        abort_unless($row && $row->kind === 'zabbix' && MonitorSources::pushAllowed($row, $given), 404);
        $p = ZabbixAdapter::fromPush((array) $r->json()->all());
        abort_unless($p !== null, 422, __('The body needs an event id.'));
        $changed = $p['resolved'] ? $problems->ended($row, $p['id']) : $problems->seen($row, $p, 'push');

        return response()->json(['ok' => true, 'changed' => $changed]);
    }
}
