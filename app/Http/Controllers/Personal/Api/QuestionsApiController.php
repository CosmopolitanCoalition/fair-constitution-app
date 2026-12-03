<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Questions with options that an assistant puts to the owner. An answer becomes a Decisions note. */
class QuestionsApiController extends Controller
{
    public function index(Request $r)
    {
        $d = $r->validate(['status' => 'nullable|in:open,answered,deferred']);
        $rows = DB::table('assistant_questions')->where('user_id', $r->user()->id)->where('status', $d['status'] ?? 'open')
            ->orderByDesc('created_at')->limit(200)->get()->map(function ($q) {
                $q->options = json_decode($q->options ?? 'null', true) ?: [];

                return $q;
            });

        return ['data' => $rows];
    }

    public function store(Request $r)
    {
        $d = $r->validate(['question' => 'required|string|max:400', 'options' => 'nullable|array|max:6', 'options.*' => 'string|max:200']);
        $id = (string) Str::uuid();
        DB::table('assistant_questions')->insert([
            'id' => $id, 'user_id' => $r->user()->id, 'question' => $d['question'],
            'options' => json_encode(array_values($d['options'] ?? [])), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['data' => DB::table('assistant_questions')->find($id)], 201);
    }

    public function answer(Request $r, string $id)
    {
        $q = DB::table('assistant_questions')->where('id', $id)->where('user_id', $r->user()->id)->first();
        abort_unless($q, 404, 'Question not found.');
        $d = $r->validate(['answer' => 'nullable|string|max:4000', 'defer' => 'nullable|boolean']);
        if (! empty($d['defer'])) {
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'deferred', 'updated_at' => now()]);

            return ['data' => DB::table('assistant_questions')->find($q->id)];
        }
        abort_if(trim((string) ($d['answer'] ?? '')) === '', 422, 'Give an answer or defer the question.');
        DB::transaction(function () use ($q, $d, $r) {
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'answered', 'answer' => $d['answer'], 'answered_at' => now(), 'updated_at' => now()]);
            DB::table('personal_notes')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $r->user()->id, 'section' => 'decision', 'title' => Str::limit($q->question, 200, ''),
                'body' => $d['answer'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return ['data' => DB::table('assistant_questions')->find($q->id)];
    }
}
