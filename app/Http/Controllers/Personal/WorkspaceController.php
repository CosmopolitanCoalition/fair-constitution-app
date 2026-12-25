<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\Households;
use App\Services\Organizations\OrgAssets;
use App\Services\Tasks\TaskBook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/** The four workspace screens. Each page loads its own data from the workspace API. */
class WorkspaceController extends Controller
{
    public function calendar()
    {
        return Inertia::render('Personal/Calendar');
    }

    public function tasks()
    {
        return Inertia::render('Personal/Tasks');
    }

    /** W-1109: the task lists of the person, the household and the organizations. */
    public function taskLists(Request $request)
    {
        return Inertia::render('Personal/TaskLists', ['owners' => $this->listOwners($request)]);
    }

    /** W-1109: one task list. A list the person may not read is not found. */
    public function taskList(Request $request, string $list)
    {
        abort_unless(Str::isUuid($list) && app(TaskBook::class)->list((string) $request->user()->getKey(), $list) !== null, 404);

        return Inertia::render('Personal/WorkList', ['listId' => strtolower($list)]);
    }

    /** W-1109: a task list from a file. */
    public function taskImport(Request $request)
    {
        return Inertia::render('Personal/WorkListImport', ['owners' => $this->listOwners($request)]);
    }

    /** The households and organizations the person may make a list for. */
    private function listOwners(Request $request): array
    {
        $user = $request->user();
        $homes = app(Households::class)->ids((string) $user->getKey(), true);
        $orgs = app(OrgAssets::class);
        $ids = array_values(array_filter($orgs->orgsOf((string) $user->getKey()), fn ($id) => $orgs->mayManage($user, (string) $id)));

        return DB::table('households')->whereIn('id', $homes)->orderBy('name')->get(['id', 'name'])->map(fn ($h) => ['type' => 'household', 'id' => (string) $h->id, 'name' => (string) $h->name])
            ->concat($ids === [] ? [] : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn ($o) => ['type' => 'organization', 'id' => (string) $o->id, 'name' => (string) $o->name]))->all();
    }

    public function contacts()
    {
        return Inertia::render('Personal/Contacts');
    }

    public function pipelines()
    {
        return Inertia::render('Personal/Pipelines');
    }

    public function devices()
    {
        return Inertia::render('Personal/Devices');
    }

    public function texts()
    {
        return Inertia::render('Personal/Texts');
    }

    public function phone()
    {
        return Inertia::render('Personal/Phone');
    }

    public function receptionist()
    {
        return Inertia::render('Personal/Receptionist');
    }

    /** W-1113: the Assistants page. The address can name an assistant, a conversation of it, or a new one. */
    public function jarvis(Request $request)
    {
        $id = fn (string $key) => Str::isUuid($request->query($key)) ? strtolower((string) $request->query($key)) : null;

        return Inertia::render('Personal/Jarvis', ['open' => ['assistant' => $id('assistant'), 'conversation' => $id('conversation'), 'make' => $request->query('new') === '1',
            'ownerKind' => is_string($request->query('owner_kind')) ? mb_substr($request->query('owner_kind'), 0, 16) : null, 'ownerId' => $id('owner_id')]]);
    }

    public function questions()
    {
        return Inertia::render('Personal/Questions');
    }

    public function notes()
    {
        return Inertia::render('Personal/Notes');
    }

    public function inbox()
    {
        return Inertia::render('Personal/Inbox');
    }
}
