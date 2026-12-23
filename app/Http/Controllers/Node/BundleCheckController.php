<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BundleCheck\BundleChecks;
use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane bundle-check (W-0747). The check before a bundle, a bundle program or a host package is added
 * or removed. Everyone signed in reads a check. A guest on a shared display reads it and saves nothing.
 * The decision is recorded on the check. A held install goes on only after the node operator confirms it.
 */
class BundleCheckController extends Controller
{
    /** The largest declaration a person may paste, in bytes. Nothing else is fetched before the check. */
    private const MAX_DECLARATION = 20000;

    public function __construct(private readonly BundleChecks $checks) {}

    /** The check before an install: a catalogue program, a bundle, or a pasted declaration. */
    public function install(Request $request): JsonResponse
    {
        $data = $request->validate([
            'program' => ['nullable', 'string', 'max:40'],
            'bundle' => ['nullable', 'string', 'max:40'],
            'declaration' => ['nullable', 'string', 'max:'.self::MAX_DECLARATION],
        ]);
        if (! empty($data['program'])) {
            abort_if(BundlePrograms::find($data['program']) === null, 404);
            $result = $this->checks->forProgram($data['program']);
            abort_if($result === null, 404, __('This program has no declaration in the catalogue.'));
            [$kind, $subject, $declaration] = ['program', $data['program'], null];
        } elseif (! empty($data['bundle'])) {
            abort_if(Bundles::find($data['bundle']) === null, 404);
            $result = $this->checks->forBundle($data['bundle']);
            [$kind, $subject, $declaration] = ['bundle', $data['bundle'], null];
        } elseif (! empty($data['declaration'])) {
            $parsed = json_decode($data['declaration'], true);
            abort_unless(is_array($parsed) && $parsed !== [] && ! array_is_list($parsed), 422, __('The description is not readable. Paste it as JSON with fields such as name, image, ports and volumes.'));
            $result = $this->checks->forDeclaration($parsed);
            // A pasted declaration, a host package or a program from elsewhere, is kept apart from
            // the catalogue: it is stored as a package and its subject carries a prefix. The declaration
            // is stored as the check read it, so the values of its settings (possible secrets) are never kept.
            [$kind, $subject, $declaration] = ['package', 'declared:'.$result['declaration']['id'], $result['declaration']];
        } else {
            abort(422, __('Choose a program, a bundle, or paste a description.'));
        }

        return response()->json(['check' => $result, 'id' => $this->store($request, 'install', $kind, $subject, (string) $result['name'], $declaration, $result)] + $this->who($request));
    }

    /** The check before a removal: what breaks and what data stays. */
    public function removal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'program' => ['nullable', 'string', 'max:40'],
            'bundle' => ['nullable', 'string', 'max:40'],
        ]);
        $userId = (string) $request->user()->id;
        $operator = DisplaySession::operator($request);
        if (! empty($data['program'])) {
            $result = $this->checks->removal('program', $data['program'], $userId, $operator);
            [$kind, $subject] = ['program', $data['program']];
        } elseif (! empty($data['bundle'])) {
            $result = $this->checks->removal('bundle', $data['bundle'], $userId, $operator);
            [$kind, $subject] = ['bundle', $data['bundle']];
        } else {
            abort(422, __('Choose a program or a bundle.'));
        }
        abort_if($result === null, 404);

        return response()->json(['check' => $result, 'id' => $this->store($request, 'remove', $kind, $subject, (string) $result['name'], null, $result)] + $this->who($request));
    }

    /**
     * A decision on a shown check: stop, proceed, or confirm a held install.
     * Going on with a program's install or removal asks the host to start or stop it.
     */
    public function decide(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['action' => ['required', 'string', 'in:stop,proceed,confirm']]);
        abort_unless($this->checks->ready(), 422, __('This box needs a database update before that can be saved.'));
        $check = $this->checks->find($id);
        abort_if($check === null, 404);
        $userId = (string) $request->user()->id;
        $operator = DisplaySession::operator($request) && ! DisplaySession::isKiosk($request);

        $problem = $this->checks->decide($check, $data['action'], $userId, $operator);
        abort_if($problem !== null, $problem[0] ?? 422, $problem[1] ?? '');

        $message = $data['action'] === 'stop' ? __('Stopped at the check. Nothing was changed.') : __('The decision is saved.');
        if ($data['action'] !== 'stop' && $check->subject_kind === 'program') {
            $action = $check->kind === 'install' ? 'start' : 'stop';
            $programs = app(BundlePrograms::class);
            // A start passes the same gate as the start button: the check confirmed here must be of the
            // declaration the catalogue holds now. A confirmation of an older declaration files nothing.
            $filed = match (true) {
                ! $programs->ready() => __('This box needs a database update before that can be saved.'),
                $action === 'start' && ! $this->checks->cleared((string) $check->subject) => __('The decision is saved. The program has changed since this check. Run the check again before it starts.'),
                default => $programs->request((string) $check->subject, $action, $userId, 'check'),
            };
            $message = $filed ?? ($action === 'start'
                ? __('The decision is saved. A request to start it waits for the host step.')
                : __('The decision is saved. A request to stop it waits for the host step. Its data stays.'));
        } elseif ($data['action'] !== 'stop' && $check->subject_kind === 'package') {
            $message = __('The decision is saved. This box installs no package from outside its catalogue by itself. The box operator installs it on the box.');
        }

        return response()->json(['decision' => \App\Services\Node\BundleCheck\BundleChecks::DECISIONS[$data['action']], 'message' => $message, 'recent' => $this->checks->recent($userId, $operator)]);
    }

    /** The separate act of removing the data that stays. The operator types the name to confirm. */
    public function removeData(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        abort_unless($this->checks->ready(), 422, __('This box needs a database update before that can be saved.'));
        $check = $this->checks->find($id);
        abort_if($check === null, 404);
        $operator = DisplaySession::operator($request) && ! DisplaySession::isKiosk($request);
        $result = $this->checks->removeData($check, $data['name'], (string) $request->user()->id, $operator);
        abort_unless(isset($result['id']), $result[0] ?? 422, $result[1] ?? '');

        return response()->json(['removed' => $result, 'recent' => $this->checks->recent((string) $request->user()->id, $operator)]);
    }

    /**
     * Stores a shown check and returns its id. A guest display, or a node before its database update,
     * stores nothing and gets no id: the check is shown, and no decision can be taken on it.
     *
     * @param  array<string, mixed>|null  $declaration
     * @param  array<string, mixed>  $result
     */
    private function store(Request $request, string $kind, string $subjectKind, string $subject, string $name, ?array $declaration, array $result): ?string
    {
        if (DisplaySession::mode($request) !== null || ! $this->checks->ready()) {
            return null;
        }

        return $this->checks->record($kind, $subjectKind, $subject, $name, $declaration, $result, (string) $request->user()->id);
    }

    /** @return array{can_confirm: bool} whether this person may confirm a held install */
    private function who(Request $request): array
    {
        return ['can_confirm' => DisplaySession::operator($request) && ! DisplaySession::isKiosk($request)];
    }
}
