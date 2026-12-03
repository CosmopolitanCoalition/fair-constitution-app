<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Saved assistant conversations. A turn is stored for the person it belongs to and answered as them. */
class ConversationsApiController extends Controller
{
    public function index(Request $r)
    {
        return ['data' => DB::table('assistant_conversations')->where('user_id', $r->user()->id)->whereNull('deleted_at')
            ->orderByDesc('updated_at')->limit(100)->get(['id', 'title', 'channel', 'updated_at'])];
    }

    public function show(Request $r, string $id)
    {
        $c = $this->own($r, $id);

        return ['data' => $c, 'messages' => DB::table('assistant_messages')->where('conversation_id', $c->id)->orderBy('created_at')->limit(500)->get()];
    }

    public function store(Request $r)
    {
        $d = $r->validate(['title' => 'nullable|string|max:120']);
        $id = self::create((string) $r->user()->id, $d['title'] ?? 'New conversation', 'chat');

        return response()->json(['data' => DB::table('assistant_conversations')->find($id)], 201);
    }

    public function rename(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        $d = $r->validate(['title' => 'required|string|max:120']);
        DB::table('assistant_conversations')->where('id', $c->id)->update(['title' => $d['title'], 'updated_at' => now()]);

        return ['data' => DB::table('assistant_conversations')->find($c->id)];
    }

    public function destroy(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        DB::table('assistant_conversations')->where('id', $c->id)->update(['deleted_at' => now()]);

        return response()->noContent();
    }

    public function send(Request $r, string $id, AssistantService $assistant)
    {
        $c = $this->own($r, $id);
        $d = $r->validate(['message' => 'required|string|max:2000']);
        $history = DB::table('assistant_messages')->where('conversation_id', $c->id)->orderByDesc('created_at')->limit(12)->get(['role', 'body'])
            ->reverse()->map(fn ($m) => ['role' => $m->role, 'text' => $m->body])->values()->all();
        $reply = $assistant->reply((string) $r->user()->id, $d['message'], $history);
        self::record($c->id, (string) $r->user()->id, $d['message'], $reply);
        if (str_starts_with($c->title, 'New conversation')) {
            DB::table('assistant_conversations')->where('id', $c->id)->update(['title' => Str::limit($d['message'], 60, '')]);
        }

        return ['reply' => $reply, 'messages' => DB::table('assistant_messages')->where('conversation_id', $c->id)->orderBy('created_at')->limit(500)->get()];
    }

    public static function create(string $userId, string $title, string $channel): string
    {
        $id = (string) Str::uuid();
        DB::table('assistant_conversations')->insert(['id' => $id, 'user_id' => $userId, 'title' => $title, 'channel' => $channel, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Store one question and its answer in a conversation. */
    public static function record(string $conversationId, string $userId, string $said, array $reply): void
    {
        $now = now();
        DB::table('assistant_messages')->insert([
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => $userId, 'role' => 'user', 'body' => $said, 'mode' => null, 'tool' => null, 'created_at' => $now],
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => $userId, 'role' => 'assistant', 'body' => (string) ($reply['text'] ?? ''), 'mode' => $reply['mode'] ?? null, 'tool' => $reply['tool'] ?? null, 'created_at' => $now->copy()->addSecond()],
        ]);
        DB::table('assistant_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);
    }

    private function own(Request $r, string $id): object
    {
        $c = DB::table('assistant_conversations')->where('id', $id)->where('user_id', $r->user()->id)->whereNull('deleted_at')->first();
        abort_unless($c, 404, 'Conversation not found.');

        return $c;
    }
}
