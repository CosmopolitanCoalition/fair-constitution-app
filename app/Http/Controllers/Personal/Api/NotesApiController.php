<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Native notes in sections: note, backlog, idea, scratch, decision. */
class NotesApiController extends Controller
{
    private const SECTIONS = 'note,backlog,idea,scratch,decision,guide';

    public function index(Request $r)
    {
        $d = $r->validate([
            'section' => 'nullable|in:'.self::SECTIONS,
            'status' => 'nullable|in:active,done,archived',
            'q' => 'nullable|string|max:120',
            'limit' => 'nullable|integer|min:1|max:500',
            'grouping' => 'nullable|string|max:36', // folders-books lane (W-0605): all, default, or the id of one folder
        ]);
        // Own notes, the notes of the person's households, and single notes opened to the person (W-0504).
        $audience = app(\App\Services\Sharing\Audience::class);
        $households = $audience->households((string) $r->user()->id);
        $single = $audience->readable((string) $r->user()->id, 'note');
        $q = DB::table('personal_notes')->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('household_id', $households)->orWhereIn('id', $single))->whereNull('deleted_at')
            ->where('status', $d['status'] ?? 'active')
            ->when($d['section'] ?? null, fn ($q, $v) => $q->where('section', $v))
            ->when($d['q'] ?? null, function ($q, $v) {
                // Lane leak-tests (W-0609): the match ignores letter case with lower(), which every database this code runs on accepts.
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($v)).'%';
                $q->where(fn ($w) => $w->whereRaw('lower(body) like ?', [$like])->orWhereRaw('lower(title) like ?', [$like]));
            });
        // Lane locked-area (W-0607): a locked note is left out in the query until its owner unlocks in this session.
        // The answer says only that a locked area exists.
        $q = \App\Support\LockedArea::exclude($q, $r, (string) $r->user()->id, 'note', 'personal_notes.id', 'personal_notes.user_id');
        $lockedArea = ['exists' => \App\Support\LockedArea::exists((string) $r->user()->id), 'open' => \App\Support\LockedArea::isOpen($r, false)];

        // Lane labels-projects (W-0604): the label filter of this list. The owner rule above stays in the query.
        app(\App\Services\Labels\Labels::class)->narrow($q, (string) $r->user()->id, $r->query('label_id'), 'note');
        // folders-books lane (W-0605): one folder, the notes with no folder, or all when nothing is asked.
        $q = app(\App\Services\Personal\Groupings::class)->scope($q, (string) $r->user()->id, 'note_folder', $d['grouping'] ?? null);

        return ['data' => $q->orderByDesc('pinned')->orderByDesc('updated_at')->limit($d['limit'] ?? 200)->get(), 'locked_area' => $lockedArea];
    }

    public function store(Request $r)
    {
        $d = $this->rules($r, true);
        $this->checkHousehold($r, $d);
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        // Tell the person's other screens that a note was added (ids only, W-0590).
        // Every member of a household that owns the note sees it appear on their screens too.
        $feed = app(\App\Services\Personal\ChangeFeed::class);
        $feed->recordFor([$r->user()->id, ...$feed->householdMembers($d['household_id'] ?? null)], 'note', $id, 'added');

        return response()->json(['data' => DB::table('personal_notes')->find($id)], 201);
    }

    public function update(Request $r, string $id)
    {
        $n = $this->own($r, $id);
        $d = $this->rules($r, false);
        $this->checkHousehold($r, $d);
        DB::table('personal_notes')->where('id', $n->id)->update($d + ['updated_at' => now()]);
        // The members of the household before and after the change both load the note again.
        $feed = app(\App\Services\Personal\ChangeFeed::class);
        $feed->recordFor([$r->user()->id, $n->user_id, ...$feed->householdMembers($n->household_id ?? null),
            ...$feed->householdMembers(array_key_exists('household_id', $d) ? $d['household_id'] : null)], 'note', (string) $n->id, 'changed');

        return ['data' => DB::table('personal_notes')->find($n->id)];
    }

    public function destroy(Request $r, string $id)
    {
        $n = $this->own($r, $id);
        DB::table('personal_notes')->where('id', $n->id)->update(['deleted_at' => now()]);
        $feed = app(\App\Services\Personal\ChangeFeed::class);
        $feed->recordFor([$r->user()->id, $n->user_id, ...$feed->householdMembers($n->household_id ?? null)], 'note', (string) $n->id, 'removed');

        return response()->noContent();
    }

    private function rules(Request $r, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $r->validate([
            'section' => 'sometimes|in:'.self::SECTIONS,
            'title' => 'sometimes|nullable|string|max:200',
            'body' => $req.'|string|max:20000',
            'pinned' => 'sometimes|boolean',
            'status' => 'sometimes|in:active,done,archived',
            'household_id' => 'sometimes|nullable|uuid', // set: every member of that household reads the note
        ]);
    }

    private function checkHousehold(Request $r, array $d): void
    {
        if (! empty($d['household_id'])) {
            abort_unless(in_array($d['household_id'], app(\App\Services\Household\Households::class)->ids((string) $r->user()->id, true), true), 422, __('You cannot share with that household.'));
        }
    }

    private function own(Request $r, string $id): object
    {
        $households = app(\App\Services\Household\Households::class)->ids((string) $r->user()->id, true);
        $n = DB::table('personal_notes')->where('id', $id)->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('household_id', $households))->whereNull('deleted_at')
            // Lane locked-area (W-0607): a locked note is not found until its owner unlocks in this session.
            ->tap(fn ($q) => \App\Support\LockedArea::exclude($q, $r, (string) $r->user()->id, 'note', 'personal_notes.id', 'personal_notes.user_id'))
            ->first();
        abort_unless($n, 404, __('Note not found.'));

        return $n;
    }
}
