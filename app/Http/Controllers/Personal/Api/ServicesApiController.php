<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Integrations;
use App\Services\Outside\PhoneLine;
use App\Services\Outside\Softphone;
use Illuminate\Http\Request;

/**
 * Reads and actions on the services a person has connected. Each call acts as the signed-in person,
 * through their own saved settings. A service that is not connected answers 409 with a plain reason.
 * Only the owner acts here: the assistant has no handler for these routes.
 */
class ServicesApiController extends Controller
{
    public function __construct(private readonly Integrations $integrations) {}

    private function client(Request $r, string $provider)
    {
        $c = $this->integrations->client((string) $r->user()->id, $provider);
        abort_unless($c, 409, __('This service is not connected. Connect it under Connected services.'));

        return $c;
    }

    /** Workflows with their latest run. */
    public function workflows(Request $r)
    {
        $c = $this->client($r, 'n8n');
        $wf = $c->get('/api/v1/workflows', ['limit' => 100]);
        abort_unless($wf->successful(), 502, __('The workflow service did not answer.'));
        $runs = $c->get('/api/v1/executions', ['limit' => 40]);
        $last = [];
        foreach ($runs->successful() ? ($runs->json('data') ?? []) : [] as $e) {
            $last[$e['workflowId'] ?? ''] ??= ['status' => $e['status'] ?? ($e['finished'] ?? false ? 'success' : 'error'), 'at' => $e['startedAt'] ?? null];
        }

        return ['data' => collect($wf->json('data') ?? [])->map(fn ($w) => [
            'id' => $w['id'], 'name' => $w['name'] ?? '', 'active' => (bool) ($w['active'] ?? false), 'nodes' => count($w['nodes'] ?? []), 'last' => $last[$w['id']] ?? null,
        ])->values()];
    }

    /** The shape of one workflow: step names, kinds, places and links. No step settings, so no secrets. */
    public function workflow(Request $r, string $id)
    {
        abort_unless(preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $id), 404);
        $res = $this->client($r, 'n8n')->get('/api/v1/workflows/'.$id);
        abort_unless($res->successful(), 502, __('The workflow service did not answer.'));
        $w = $res->json();
        $links = [];
        foreach ($w['connections'] ?? [] as $from => $outs) {
            foreach ($outs as $branches) {
                foreach ((array) $branches as $branch) {
                    foreach ((array) $branch as $to) {
                        $links[] = ['from' => $from, 'to' => $to['node'] ?? ''];
                    }
                }
            }
        }

        return ['data' => ['name' => $w['name'] ?? '', 'links' => $links, 'nodes' => collect($w['nodes'] ?? [])->map(fn ($n) => [
            'name' => $n['name'] ?? '', 'kind' => \Illuminate\Support\Str::afterLast((string) ($n['type'] ?? ''), '.'),
            'x' => (float) ($n['position'][0] ?? 0), 'y' => (float) ($n['position'][1] ?? 0), 'off' => (bool) ($n['disabled'] ?? false),
        ])->values()]];
    }

    public function executions(Request $r)
    {
        $c = $this->client($r, 'n8n');
        $runs = $c->get('/api/v1/executions', ['limit' => 25]);
        abort_unless($runs->successful(), 502, __('The workflow service did not answer.'));

        return ['data' => collect($runs->json('data') ?? [])->map(fn ($e) => ['id' => $e['id'] ?? null, 'workflow' => $e['workflowId'] ?? null, 'status' => $e['status'] ?? null, 'started' => $e['startedAt'] ?? null, 'stopped' => $e['stoppedAt'] ?? null])->values()];
    }

    private const DOMAINS = ['light', 'switch', 'climate', 'media_player', 'lock', 'cover', 'fan', 'scene'];

    private const ACTIONS = [
        'light' => ['turn_on', 'turn_off', 'toggle'], 'switch' => ['turn_on', 'turn_off', 'toggle'], 'fan' => ['turn_on', 'turn_off'],
        'climate' => ['set_temperature', 'turn_on', 'turn_off'], 'cover' => ['open_cover', 'close_cover'], 'scene' => ['turn_on'],
        'media_player' => ['turn_on', 'turn_off', 'volume_up', 'volume_down', 'volume_mute', 'volume_set', 'media_play', 'media_pause', 'media_stop', 'media_next_track', 'media_previous_track', 'select_source'],
        'lock' => ['lock'],
    ];

    public function devices(Request $r)
    {
        $res = $this->client($r, 'home_assistant')->get('/api/states');
        abort_unless($res->successful(), 502, __('Home Assistant did not answer.'));

        return ['data' => collect($res->json())->filter(fn ($s) => in_array(explode('.', (string) ($s['entity_id'] ?? ''))[0], self::DOMAINS, true))
            ->map(fn ($s) => ['entity_id' => $s['entity_id'], 'state' => $s['state'], 'name' => $s['attributes']['friendly_name'] ?? $s['entity_id'], 'attributes' => array_intersect_key($s['attributes'] ?? [], array_flip(['brightness', 'temperature', 'current_temperature', 'volume_level', 'is_volume_muted', 'source', 'source_list']))])->values()];
    }

    /** One allow-listed action on one device. Unlocking is not offered. */
    public function act(Request $r)
    {
        $d = $r->validate(['entity_id' => ['required', 'string', 'max:120', 'regex:/^[a-z_]+\.[a-z0-9_]+$/'], 'service' => 'required|string|max:40', 'data' => 'nullable|array']);
        $domain = explode('.', $d['entity_id'])[0];
        abort_unless(in_array($d['service'], self::ACTIONS[$domain] ?? [], true), 422, __('That action is not allowed for this device.'));
        $payload = ['entity_id' => $d['entity_id']] + array_intersect_key($d['data'] ?? [], array_flip(['temperature', 'volume_level', 'is_volume_muted', 'source', 'brightness_pct']));
        $res = $this->client($r, 'home_assistant')->post("/api/services/{$domain}/{$d['service']}", $payload);
        abort_unless($res->successful(), 502, __('Home Assistant refused that action.'));

        return response()->noContent();
    }

    public function texts(Request $r)
    {
        $cfg = $this->integrations->load((string) $r->user()->id, 'texts');
        abort_unless($cfg, 409, __('This service is not connected. Connect it under Connected services.'));
        $res = $this->client($r, 'texts')->get('/Messages.json', ['PageSize' => 60]);
        abort_unless($res->successful(), 502, __('The text service did not answer.'));
        $me = (string) ($cfg['config']['from_number'] ?? '');
        $threads = [];
        foreach ($res->json('messages') ?? [] as $m) {
            $other = ($m['from'] ?? '') === $me ? ($m['to'] ?? '') : ($m['from'] ?? '');
            $threads[$other][] = ['direction' => ($m['from'] ?? '') === $me ? 'out' : 'in', 'body' => $m['body'] ?? '', 'at' => $m['date_sent'] ?? $m['date_created'] ?? null];
        }

        return ['data' => collect($threads)->map(fn ($msgs, $who) => ['with' => $who, 'messages' => array_reverse($msgs)])->values()];
    }

    /** Sends one text. Only the signed-in person's own button press reaches here. */
    public function sendText(Request $r)
    {
        $d = $r->validate(['to' => ['required', 'string', 'regex:/^\+[1-9][0-9]{6,14}$/'], 'body' => 'required|string|max:1600']);
        $cfg = $this->integrations->load((string) $r->user()->id, 'texts');
        abort_unless($cfg, 409, __('This service is not connected. Connect it under Connected services.'));
        $res = $this->client($r, 'texts')->asForm()->post('/Messages.json', ['To' => $d['to'], 'From' => $cfg['config']['from_number'] ?? '', 'Body' => $d['body']]);
        abort_unless($res->successful(), 502, __('The text service refused the message.'));

        return response()->noContent(201);
    }

    public function phoneStatus(Request $r)
    {
        // W-0548: with no softphone the person's own number places the call. It rings their own phone first, so there is no line state here.
        if ($this->byNumber((string) $r->user()->id)) {
            return ['state' => 'own number', 'by_number' => true, 'peer' => '', 'muted' => false, 'held' => false];
        }
        $res = $this->client($r, 'phone')->get('/status');
        abort_unless($res->successful(), 502, __('The softphone service did not answer.'));

        $j = $res->json() ?: [];

        return ['state' => ! empty($j['call']) ? (! empty($j['held']) ? 'on hold' : 'in a call') : (! empty($j['registered']) ? 'ready' : 'not registered'), 'peer' => $j['peer'] ?? '', 'muted' => (bool) ($j['muted'] ?? false), 'held' => (bool) ($j['held'] ?? false)];
    }

    public function dial(Request $r)
    {
        $d = $r->validate(['number' => ['required', 'string', 'regex:/^\+?[0-9]{3,16}$/']]);
        $uid = (string) $r->user()->id;
        if ($this->byNumber($uid)) {
            [$placed, $say] = app(PhoneLine::class)->call($uid, $d['number'], $d['number']);
            abort_unless($placed, 422, $say);

            return ['ok' => true, 'said' => $say];
        }
        $phone = app(Softphone::class);
        abort_unless($phone->connected($uid), 409, __('This service is not connected. Connect it under Connected services.'));
        $state = $phone->dial($uid, $d['number']);
        abort_if($state === 'setup', 409, __('Set the SIP domain under Connected services.'));
        abort_unless($state === 'ok', 502, $state === 'silent' ? __('The softphone service did not answer.') : __('The softphone service refused the call.'));

        return ['ok' => true];
    }

    /** True when no softphone is connected and the person has a telephone number of their own on this box. */
    private function byNumber(string $uid): bool
    {
        return ! app(Softphone::class)->connected($uid) && app(PhoneLine::class)->ready($uid);
    }

    public function phoneAction(Request $r, string $action)
    {
        abort_unless(in_array($action, ['hangup', 'hold', 'resume', 'mute', 'answer'], true), 404);
        $res = $this->client($r, 'phone')->post('/'.$action);
        abort_unless($res->successful(), 502, __('The softphone service refused that.'));

        return $res->json() ?: ['ok' => true];
    }
}
