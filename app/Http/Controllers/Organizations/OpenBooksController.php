<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\Organizations\Books\CostReader;
use App\Services\Organizations\Books\OpenBooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1120: the open accounts of an organization. Everybody reads them, signed in or not, while they are
 * open. A person who manages the organization writes them on the same page.
 */
class OpenBooksController extends Controller
{
    public function __construct(private readonly OpenBooks $books) {}

    public function show(Request $r, string $organization): Response|JsonResponse
    {
        $view = $this->view($r, $organization);
        abort_if($view === null, 404);

        return $r->wantsJson() ? response()->json($view) : Inertia::render('Organizations/OpenAccounts', ['books' => $view]);
    }

    public function save(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['open' => ['required', 'boolean'], 'intro' => ['nullable', 'string', 'max:500'], 'button_id' => ['nullable', 'uuid']]);

        return $this->answer($r, $organization, $this->books->save($r->user(), $organization, (bool) $d['open'], (string) ($d['intro'] ?? ''), $d['button_id'] ?? null));
    }

    public function add(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['kind' => ['required', 'string', 'max:8'], 'title' => ['required', 'string', 'max:120'], 'amount' => ['required', 'string', 'max:12'],
            'currency' => ['required', 'string', 'size:3'], 'day' => ['required', 'string', 'max:10'], 'note' => ['nullable', 'string', 'max:300']]);
        $out = $this->books->add($r->user(), $organization, $d['kind'], $d['title'], $d['amount'], $d['currency'], $d['day'], (string) ($d['note'] ?? ''));

        return $this->answer($r, $organization, is_string($out) ? $out : null);
    }

    public function takeBack(Request $r, string $organization, string $entry): JsonResponse
    {
        return $this->answer($r, $organization, $this->books->takeBack($r->user(), $organization, $entry));
    }

    /** Read the costs of the connected services now. */
    public function read(Request $r, string $organization, CostReader $reader): JsonResponse
    {
        if (($no = $this->books->refused($r->user(), $organization)) !== null) {
            return $this->answer($r, $organization, $no);
        }

        return response()->json(['said' => $reader->read($organization, $r->user()), 'books' => $this->view($r, $organization)]);
    }

    private function answer(Request $r, string $organization, ?string $no): JsonResponse
    {
        abort_if($no !== null, $this->books->mayManage($r->user(), $organization) ? 422 : 403, (string) $no);

        return response()->json(['books' => $this->view($r, $organization)]);
    }

    private function view(Request $r, string $organization): ?array
    {
        $number = fn (string $key) => ctype_digit((string) $r->query($key)) && strlen((string) $r->query($key)) < 6 ? (int) $r->query($key) : null;

        $view = $this->books->view($r->user(), $organization, $number('year'), ['receipts' => $number('receipts') ?? 1, 'costs' => $number('costs') ?? 1]);
        if ($view !== null) {
            // The row of sections (OrganizationNav) links a common good corporation to its own home.
            $view['organization']['is_cgc'] = (bool) Organization::query()->whereKey($view['organization']['id'])->value('is_cgc');
        }

        return $view;
    }
}
