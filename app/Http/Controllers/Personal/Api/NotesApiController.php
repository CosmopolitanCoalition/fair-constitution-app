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
        ]);
        $q = DB::table('personal_notes')->where('user_id', $r->user()->id)->whereNull('deleted_at')
            ->where('status', $d['status'] ?? 'active')
            ->when($d['section'] ?? null, fn ($q, $v) => $q->where('section', $v))
            ->when($d['q'] ?? null, function ($q, $v) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%';
                $q->where(fn ($w) => $w->where('body', 'ilike', $like)->orWhere('title', 'ilike', $like));
            });

        return ['data' => $q->orderByDesc('pinned')->orderByDesc('updated_at')->limit($d['limit'] ?? 200)->get()];
    }

    public function store(Request $r)
    {
        $d = $this->rules($r, true);
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => DB::table('personal_notes')->find($id)], 201);
    }

    public function update(Request $r, string $id)
    {
        $n = $this->own($r, $id);
        $d = $this->rules($r, false);
        DB::table('personal_notes')->where('id', $n->id)->update($d + ['updated_at' => now()]);

        return ['data' => DB::table('personal_notes')->find($n->id)];
    }

    public function destroy(Request $r, string $id)
    {
        $n = $this->own($r, $id);
        DB::table('personal_notes')->where('id', $n->id)->update(['deleted_at' => now()]);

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
        ]);
    }

    private function own(Request $r, string $id): object
    {
        $n = DB::table('personal_notes')->where('id', $id)->where('user_id', $r->user()->id)->whereNull('deleted_at')->first();
        abort_unless($n, 404, 'Note not found.');

        return $n;
    }
}
