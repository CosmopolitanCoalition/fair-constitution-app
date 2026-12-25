<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Conversations;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saved assistant conversations. A turn is stored for the person it belongs to and answered as them.
 * W-1113: each one belongs to an assistant, which holds the standing instruction, the model and the
 * keep rule. A shared display in guest mode or locked is refused before it reaches this class.
 */
class ConversationsApiController extends Controller
{
    public function __construct(private readonly Conversations $conversations, private readonly AssistantBook $book) {}

    public function index(Request $r)
    {
        $uid = (string) $r->user()->id;
        // A saved chat from before the assistants gets its own one here. Only new ones cost a write.
        $this->book->adoptAll($uid);
        $columns = ['id', 'title', 'channel', 'updated_at'];

        return ['data' => DB::table('assistant_conversations')->where('user_id', $uid)->whereNull('deleted_at')
            ->orderByDesc('updated_at')->limit(100)->get($this->book->ready() ? [...$columns, 'assistant_id'] : $columns)];
    }

    /** One conversation with its newest messages. With "before", the id of a message, only the page of messages before that one. */
    public function show(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        $d = $r->validate(['before' => ['nullable', 'uuid']]);
        $page = $this->conversations->page($c, $d['before'] ?? null);
        if (isset($d['before'])) {
            return $page;
        }

        return $this->answer($r, $c) + $page;
    }

    public function store(Request $r)
    {
        // A guest on a shared display saves no conversation.
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['title' => 'nullable|string|max:120'] + $this->rules($r));
        $uid = (string) $r->user()->id;
        $id = self::create($uid, $d['title'] ?? 'New conversation', 'chat', array_intersect_key($d, ['keep' => 1]));
        $c = DB::table('assistant_conversations')->find($id);
        $changes = array_intersect_key($d, ['role_text' => 1, 'brain' => 1]);
        if ($changes !== []) {
            $this->conversations->change($c, $uid, $changes);
        }

        return response()->json($this->answer($r, $c), 201);
    }

    public function rename(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        // A throwaway conversation can be kept. A kept one stays kept, so nothing a person kept can expire.
        $d = $r->validate(['title' => 'sometimes|required|string|max:120', 'keep' => 'sometimes|required|in:'.AssistantBook::KEPT] + $this->rules($r));
        if ($d !== []) {
            $this->conversations->change($c, (string) $r->user()->id, $d);
        }

        return $this->answer($r, $c);
    }

    public function destroy(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        DB::table('assistant_conversations')->where('id', $c->id)->update(['deleted_at' => now()]);
        $this->book->dropEmpty($c->assistant_id ?? null, (string) $r->user()->id);

        return response()->noContent();
    }

    /** Fold the older messages of a conversation into its summary now. */
    public function compact(Request $r, string $id)
    {
        $c = $this->own($r, $id);
        $refused = $this->conversations->compact($c, (string) $r->user()->id);
        abort_if($refused !== null, 422, (string) $refused);

        return $this->answer($r, $c);
    }

    public function send(Request $r, string $id, OneConversation $one)
    {
        DisplaySession::refuseGuestWrite($r);
        $c = $this->own($r, $id);
        $d = $r->validate(['message' => 'required|string|max:2000', 'device' => 'nullable|array', 'device.id' => 'nullable|string|max:64', 'device.kind' => 'nullable|string|max:16']);
        // A member who took a shared display over: the household's tool switches for the display apply too, as in the drawer.
        $kiosk = DisplaySession::isKiosk($r);
        $device = $kiosk ? $one->device(null, 'display', DisplaySession::key($r)) : $one->device($d['device'] ?? null);
        $household = $kiosk ? rescue(fn () => app(SharedDisplay::class)->household($r), null, false) : null;
        // Lane wj-typed-acts: a typed Talk message runs the fixed commands first, as a spoken turn does.
        $reply = $this->conversations->turn($c, (string) $r->user()->id, $d['message'], true, $device, ['display_household' => $household]);

        return ['reply' => $reply] + $this->answer($r, $c) + $this->conversations->page($c);
    }

    /** Make a saved conversation with its own personal assistant. @param array{keep?: string} $assistant */
    public static function create(string $userId, string $title, string $channel, array $assistant = []): string
    {
        $id = (string) Str::uuid();
        $book = app(AssistantBook::class);
        $link = $book->ready() ? ['assistant_id' => $book->create(AssistantBook::PERSON, $userId, $userId, $assistant)] : [];
        DB::table('assistant_conversations')->insert($link + ['id' => $id, 'user_id' => $userId, 'title' => $title, 'channel' => $channel, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function rules(Request $r): array
    {
        return [
            'role_text' => 'sometimes|nullable|string|max:'.AssistantBook::DIRECTIVE_MAX,
            'brain' => ['sometimes', 'nullable', 'string', 'max:80', function (string $field, mixed $value, \Closure $fail) use ($r): void {
                if (! is_string($value) || ! $this->conversations->takesBrain((string) $r->user()->id, $value)) {
                    $fail(__('You have no such model connection. Choose one from the list.'));
                }
            }],
            'keep' => 'sometimes|in:'.AssistantBook::KEPT.','.AssistantBook::THROWAWAY,
        ];
    }

    /** The conversation as it is now, with its meter and the model connections it can be set to. @return array{data: object, meter: array<string, mixed>, brains: list<array<string, mixed>>} */
    private function answer(Request $r, object $c): array
    {
        $uid = (string) $r->user()->id;
        $now = DB::table('assistant_conversations')->find($c->id);

        return ['data' => $this->conversations->shown($now, $uid), 'meter' => app(ConversationUpkeep::class)->meter($uid, $now), 'brains' => $this->conversations->brains($uid)];
    }

    private function own(Request $r, string $id): object
    {
        $c = Str::isUuid($id)
            ? DB::table('assistant_conversations')->where('id', $id)->where('user_id', $r->user()->id)->whereNull('deleted_at')->first() : null;
        abort_unless($c, 404, __('Conversation not found.'));

        return $c;
    }
}
