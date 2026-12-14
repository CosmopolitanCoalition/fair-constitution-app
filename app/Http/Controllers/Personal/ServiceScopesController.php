<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\ServiceScopes;
use Illuminate\Http\Request;

/**
 * W-0509. The services part of the connections page: every outside service with its owner, its
 * permissions at the provider, its named uses inside Statecraft, what uses it and when, and the stop
 * control. Session auth only. Every answer is about the signed-in person and carries no secret.
 */
class ServiceScopesController extends Controller
{
    public function __construct(private readonly ServiceScopes $scopes) {}

    public function index(Request $request)
    {
        return response()->json([
            'services' => $this->scopes->rows((string) $request->user()->id),
            'uses' => array_map(fn ($u) => ['id' => $u, 'label' => ServiceUses::label($u)], ServiceUses::NAMED),
        ]);
    }

    /** The escape hatch: stop one service now. It has no throttle and never waits for a copy that is running. */
    public function stop(Request $request, string $provider)
    {
        abort_unless(Integrations::validKey($provider), 404);
        abort_unless($this->scopes->stop((string) $request->user()->id, $provider), 404);

        return response()->json(['stopped' => true]);
    }

    public function start(Request $request, string $provider)
    {
        abort_unless(Integrations::validKey($provider), 404);
        abort_unless($this->scopes->start((string) $request->user()->id, $provider), 404);

        return response()->json(['stopped' => false]);
    }

    /** Save which named uses one connection allows. */
    public function uses(Request $request, string $provider)
    {
        abort_unless(Integrations::validKey($provider), 404);
        $d = $request->validate(['uses' => 'present|array|max:5', 'uses.*' => 'string|in:'.implode(',', ServiceUses::NAMED)]);
        $problem = $this->scopes->setUses((string) $request->user()->id, $provider, $d['uses']);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->noContent();
    }
}
