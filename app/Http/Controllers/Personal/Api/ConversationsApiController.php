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
        // A guest on a shared display saves no conversation.
        \App\Support\DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['title' => 'nullable|string|max:120']);
        $id = self::create((string) $r->user()->id, $d['title'] ?? 'New conversation', 'chat');

        return response()->json(['data' => DB::table('assistant_conversations')->find($id)], 201);
    }

    public function rename(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        $d = $r->validate(['title' => 'sometimes|required|string|max:120', 'role_text' => 'sometimes|nullable|string|max:2000', 'brain' => 'sometimes|nullable|in:main,local,agent']);
        if ($d !== []) {
            DB::table('assistant_conversations')->where('id', $c->id)->update($d + ['updated_at' => now()]);
        }

        return ['data' => DB::table('assistant_conversations')->find($c->id)];
    }

    public function destroy(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        DB::table('assistant_conversations')->where('id', $c->id)->update(['deleted_at' => now()]);

        return response()->noContent();
    }

    /** Fold the older messages of a conversation into its summary now. */
    public function compact(Request $r, string $id, \App\Services\Assistant\Conversations $conversations)
    {
        $c = $this->own($r, $id);
        $refused = $conversations->compact($c, (string) $r->user()->id);
        abort_if($refused !== null, 422, (string) $refused);

        return ['data' => DB::table('assistant_conversations')->find($c->id)];
    }

    public function send(Request $r, string $id, \App\Services\Assistant\Conversations $conversations)
    {
        \App\Support\DisplaySession::refuseGuestWrite($r);
        $c = $this->own($r, $id);
        $d = $r->validate(['message' => 'required|string|max:2000']);
        // Lane wj-typed-acts: a typed Talk message runs the fixed commands first, as a spoken turn does.
        $reply = $conversations->turn($c, (string) $r->user()->id, $d['message'], true);
        // W-0602: a ballot choice never becomes the title of a conversation.
        $ballot = \App\Services\Assistant\TurnRedactor::isBallot($d['message'], is_string($reply['tool'] ?? null) ? $reply['tool'] : null);
        if (str_starts_with($c->title, 'New conversation') && ! $ballot) {
            DB::table('assistant_conversations')->where('id', $c->id)->update(['title' => Str::limit($d['message'], 60, '')]);
        }

        return ['reply' => $reply, 'data' => DB::table('assistant_conversations')->find($c->id), 'messages' => DB::table('assistant_messages')->where('conversation_id', $c->id)->orderBy('created_at')->limit(500)->get()];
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
        // W-0602: a ballot choice is stored as the fixed sentence on both sides.
        $ballot = \App\Services\Assistant\TurnRedactor::isBallot($said, is_string($reply['tool'] ?? null) ? $reply['tool'] : null);
        $mark = __(\App\Services\Assistant\TurnRedactor::BALLOT);
        // Lane wb-turn-model: the answer keeps what answered it, where the box has the meta column.
        $meta = \App\Services\Assistant\Conversations::answeredMeta($reply);
        DB::table('assistant_messages')->insert([
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => $userId, 'role' => 'user', 'body' => $ballot ? $mark : $said, 'mode' => null, 'tool' => null, 'created_at' => $now] + ($meta === null ? [] : ['meta' => null]),
            ['id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => $userId, 'role' => 'assistant', 'body' => $ballot ? $mark : (string) ($reply['text'] ?? ''), 'mode' => $reply['mode'] ?? null, 'tool' => $reply['tool'] ?? null, 'created_at' => $now->copy()->addSecond()] + ($meta === null ? [] : ['meta' => $meta]),
        ]);
        DB::table('assistant_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);
    }

    private function own(Request $r, string $id): object
    {
        $c = DB::table('assistant_conversations')->where('id', $id)->where('user_id', $r->user()->id)->whereNull('deleted_at')->first();
        abort_unless($c, 404, __('Conversation not found.'));

        return $c;
    }
}
