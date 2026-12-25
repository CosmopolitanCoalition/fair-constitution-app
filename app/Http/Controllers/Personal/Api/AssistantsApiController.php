<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Conversations;
use App\Services\Assistant\OneConversation;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\AssistantRights;
use App\Services\Assistant\Sessions\AssistantShelf;
use App\Services\Assistant\Sessions\AssistantTemplates;
use App\Services\Assistant\Sessions\ConversationRows;
use App\Services\Assistant\Sessions\SessionMemories;
use App\Services\Assistant\Sessions\SharedSessions;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-1113 - the named assistants of a person and the shared ones of a household, an
 * organization or a community. SharedSessions and AssistantRights decide. This class checks the form
 * of what was sent. A thing the person may not read answers 404, as a thing that does not exist.
 */
class AssistantsApiController extends Controller
{
    public function __construct(private readonly SharedSessions $sessions, private readonly SessionMemories $memories, private readonly AssistantShelf $shelf) {}

    /** The assistants this person can use. With owner_kind and owner_id, the ones of that owner the person may read. */
    public function index(Request $r)
    {
        $d = $r->validate(['owner_kind' => ['nullable', 'required_with:owner_id', Rule::in(AssistantBook::OWNER_KINDS)], 'owner_id' => ['nullable', 'required_with:owner_kind', 'uuid']]);

        return ['data' => $this->sessions->list($this->uid($r), $d['owner_kind'] ?? null, $d['owner_id'] ?? null),
            'tool_groups' => array_keys(ToolCatalog::TOOLKITS), 'shared_brains' => SharedSessions::BRAINS];
    }

    /** The list of the Assistants page: pinned first, searched on request, with everything the form of a new one needs. */
    public function shelf(Request $r, AssistantTemplates $templates, Conversations $conversations, OneConversation $one)
    {
        $d = $r->validate(['q' => ['nullable', 'string', 'max:120'], 'archived' => ['nullable', 'boolean']]);
        $uid = $this->uid($r);
        $main = $one->current($uid);

        return $this->shelf->list($uid, (string) ($d['q'] ?? ''), (bool) ($d['archived'] ?? false)) + [
            // The conversation of the assistant drawer. It has no assistant of its own.
            'main' => $main === null ? null : ['id' => (string) $main->id, 'title' => (string) $main->title, 'updated_at' => (string) $main->updated_at],
            'ready' => $this->sessions->ready(), 'owners' => $this->shelf->owners($uid), 'templates' => $templates->all(),
            'toolkits' => array_map(fn ($id, $k) => ['id' => $id, 'name' => __($k['name']), 'note' => __($k['note'])], array_keys(ToolCatalog::TOOLKITS), ToolCatalog::TOOLKITS),
            'brains' => $conversations->brains($uid), 'shared_brains' => SharedSessions::BRAINS,
            'groups' => collect(AssistantBook::OWNER_KINDS)->mapWithKeys(fn ($k) => [$k => AssistantRights::choices($k)])->all(),
        ];
    }

    /** Pin an assistant or put it away. The mark is of this person alone, so reading it is enough. */
    public function mark(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a] = $this->open($r, $id);
        $d = $r->validate(['pinned' => ['sometimes', 'boolean'], 'archived' => ['sometimes', 'boolean']]);
        $this->shelf->mark($this->uid($r), (string) $a->id, isset($d['pinned']) ? (bool) $d['pinned'] : null, isset($d['archived']) ? (bool) $d['archived'] : null);

        return $this->shown($r, $id);
    }

    public function people(Request $r, string $id)
    {
        [$a] = $this->open($r, $id);

        return ['data' => $this->shelf->people($a, $this->uid($r))];
    }

    public function store(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $this->needsStorage();
        $personal = in_array($r->input('owner_kind'), [null, AssistantBook::PERSON], true);
        $d = $r->validate(['owner_kind' => ['nullable', Rule::in(AssistantBook::OWNER_KINDS)], 'owner_id' => [$personal ? 'nullable' : 'required', 'uuid'], 'name' => ['required', 'string', 'max:120'],
            'template' => ['sometimes', 'nullable', Rule::in(array_column(app(AssistantTemplates::class)->all(), 'id'))],
            'keep' => ['sometimes', Rule::in([AssistantBook::KEPT, AssistantBook::THROWAWAY])]] + $this->rules($r, $personal ? AssistantBook::PERSON : (string) $r->string('owner_kind')));
        $kind = $d['owner_kind'] ?? AssistantBook::PERSON;
        $owner = $kind === AssistantBook::PERSON ? $this->uid($r) : (string) ($d['owner_id'] ?? '');
        $id = $this->say(fn () => $this->sessions->create($this->uid($r), $kind, $owner, array_diff_key($d, ['owner_kind' => 1, 'owner_id' => 1])));

        return response()->json($this->shown($r, $id), 201);
    }

    public function show(Request $r, string $id)
    {
        return $this->shown($r, $id);
    }

    public function update(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a] = $this->open($r, $id);
        $d = $r->validate(['name' => ['sometimes', 'required', 'string', 'max:120'], 'keep' => ['sometimes', Rule::in([AssistantBook::KEPT])]] + $this->rules($r, (string) $a->owner_kind));
        if ($d !== []) {
            $this->say(fn () => $this->sessions->update($a, $this->uid($r), $d));
        }

        return $this->shown($r, $id);
    }

    public function destroy(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a] = $this->open($r, $id);
        $this->say(fn () => $this->sessions->delete($a, $this->uid($r)));

        return response()->noContent();
    }

    // -- Conversations ----------------------------------------------------------------------------

    public function conversations(Request $r, string $id)
    {
        [$a] = $this->open($r, $id);

        return ['data' => $this->sessions->conversations($a, $this->uid($r))];
    }

    public function start(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a] = $this->open($r, $id);
        $d = $r->validate(['title' => ['nullable', 'string', 'max:120'], 'sensitive' => ['sometimes', 'boolean']] + $this->peopleRules());
        $cid = $this->say(fn () => $this->sessions->start($a, $this->uid($r), $d['title'] ?? null, (bool) ($d['sensitive'] ?? false), $d['charged'] ?? null, $d['involved'] ?? []));

        return response()->json($this->conversation($r, $cid), 201);
    }

    /** One conversation with its newest messages. With "before", the id of a message, only the page before that one. */
    public function read(Request $r, string $id)
    {
        $d = $r->validate(['before' => ['nullable', 'uuid']]);

        return $this->conversation($r, $id, $d['before'] ?? null);
    }

    public function send(Request $r, string $id, Conversations $conversations, OneConversation $one)
    {
        DisplaySession::refuseGuestWrite($r);
        [, $c, $rights] = $this->openConversation($r, $id);
        $d = $r->validate(['message' => ['required', 'string', 'max:2000'], 'device' => ['nullable', 'array'], 'device.id' => ['nullable', 'string', 'max:64'], 'device.kind' => ['nullable', 'string', 'max:16']]);
        abort_unless($rights['talk'], 403, __('You can read this assistant. You cannot write to it.'));
        // A member who took a shared display over: the household's tool switches for the display apply too, as in the drawer.
        $kiosk = DisplaySession::isKiosk($r);
        $device = $kiosk ? $one->device(null, 'display', DisplaySession::key($r)) : $one->device($d['device'] ?? null);
        $household = $kiosk ? rescue(fn () => app(SharedDisplay::class)->household($r), null, false) : null;
        $reply = $conversations->turn($c, $this->uid($r), $d['message'], ! ConversationRows::shared($c), $device, ['display_household' => $household]);

        return ['reply' => $reply] + $this->conversation($r, $id);
    }

    public function rename(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $c] = $this->openConversation($r, $id);
        $d = $r->validate(['title' => ['required', 'string', 'max:120']]);
        $this->say(fn () => $this->sessions->rename($a, $c, $this->uid($r), $d['title']));

        return $this->conversation($r, $id);
    }

    /** Fold the older messages into a summary now. The messages stay. */
    public function compact(Request $r, string $id, Conversations $conversations)
    {
        DisplaySession::refuseGuestWrite($r);
        [, $c, $rights] = $this->openConversation($r, $id);
        abort_unless($rights['talk'], 403, __('You can read this assistant. You cannot write to it.'));
        $refused = $conversations->compact($c, $this->uid($r));
        abort_if($refused !== null, 422, (string) $refused);

        return $this->conversation($r, $id);
    }

    public function remove(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $c] = $this->openConversation($r, $id);
        $this->say(fn () => $this->sessions->remove($a, $c, $this->uid($r)));

        return response()->noContent();
    }

    /** Declare the matter of a conversation sensitive. */
    public function declare(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $c] = $this->openConversation($r, $id);
        $d = $r->validate($this->peopleRules());
        $this->say(fn () => $this->sessions->declare($a, $c, $this->uid($r), $d['charged'] ?? null, $d['involved'] ?? []));

        return $this->conversation($r, $id);
    }

    public function involve(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $c] = $this->openConversation($r, $id);
        $d = $r->validate(['person' => ['required', 'uuid']]);
        $this->say(fn () => $this->sessions->involve($a, $c, $this->uid($r), $d['person']));

        return $this->conversation($r, $id);
    }

    public function release(Request $r, string $id, string $person)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $c] = $this->openConversation($r, $id);
        $this->say(fn () => $this->sessions->release($a, $c, $this->uid($r), $person));

        return $this->conversation($r, $id);
    }

    /** Hand a sensitive matter on. The assistant is named in the address: a manager who fills an empty place cannot read the conversation. */
    public function charge(Request $r, string $id, string $conversation)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a] = $this->open($r, $id);
        $d = $r->validate(['person' => ['required', 'uuid']]);
        $this->say(fn () => $this->sessions->charge($a, $conversation, $this->uid($r), $d['person']));

        return ['data' => $this->sessions->conversations($a, $this->uid($r))];
    }

    // -- Memories ---------------------------------------------------------------------------------

    /** The memories of the assistant. A waiting one is shown to the people who decide about it and to the person who said it. */
    public function memories(Request $r, string $id)
    {
        [$a, $rights] = $this->open($r, $id);
        $uid = $this->uid($r);

        return ['data' => array_values(array_filter($this->memories->all((string) $a->id), fn ($m) => $m['status'] === 'kept' || $rights['manage'] || $m['made_by'] === $uid))];
    }

    public function remember(Request $r, string $id)
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $rights] = $this->open($r, $id);
        abort_unless($rights['talk'] || $rights['manage'], 403, __('You can read this assistant. You cannot write to it.'));
        $d = $r->validate(['text' => ['required', 'string', 'max:500'], 'kind' => ['nullable', 'string', 'max:16']]);
        $m = $this->say(fn () => $this->memories->keep($a, $this->uid($r), $d['text'], $d['kind'] ?? null, $rights['manage'], DisplaySession::isKiosk($r)));
        $this->sessions->audit($a, $m['status'] === 'kept' ? 'assistant.memory_kept' : 'assistant.memory_proposed', $this->uid($r), ['memory_id' => $m['id']]);

        return response()->json(['data' => $m], 201);
    }

    public function decide(Request $r, string $id, string $memory)
    {
        $a = $this->managed($r, $id);
        $d = $r->validate(['keep' => ['sometimes', 'accepted'], 'pinned' => ['sometimes', 'boolean']]);
        $done = isset($d['keep']) && $this->memories->confirm((string) $a->id, $memory);
        $done = (isset($d['pinned']) && $this->memories->pin((string) $a->id, $memory, (bool) $d['pinned'])) || $done;
        abort_unless($done, 404, __('Memory not found.'));
        $this->sessions->audit($a, 'assistant.memory_changed', $this->uid($r), ['memory_id' => $memory]);

        return $this->memories($r, $id);
    }

    public function forget(Request $r, string $id, string $memory)
    {
        $a = $this->managed($r, $id);
        abort_unless($this->memories->delete((string) $a->id, $memory), 404, __('Memory not found.'));
        $this->sessions->audit($a, 'assistant.memory_deleted', $this->uid($r), ['memory_id' => $memory]);

        return response()->noContent();
    }

    // -- Inside -----------------------------------------------------------------------------------

    private function uid(Request $r): string
    {
        return (string) $r->user()->id;
    }

    /** @return array{0: object, 1: array<string, mixed>} */
    private function open(Request $r, string $id): array
    {
        $found = $this->sessions->open($id, $this->uid($r));
        abort_if($found === null, 404, __('Assistant not found.'));

        return $found;
    }

    private function managed(Request $r, string $id): object
    {
        DisplaySession::refuseGuestWrite($r);
        [$a, $rights] = $this->open($r, $id);
        abort_unless($rights['manage'], 403, __('Only somebody who manages this assistant changes it.'));

        return $a;
    }

    /** @return array{0: object, 1: object, 2: array<string, mixed>} */
    private function openConversation(Request $r, string $id): array
    {
        $found = $this->sessions->conversation($id, $this->uid($r));
        abort_if($found === null, 404, __('Conversation not found.'));

        return $found;
    }

    /** @return array{data: array<string, mixed>} */
    private function shown(Request $r, string $id): array
    {
        [$a, $rights] = $this->open($r, $id);

        return ['data' => $this->sessions->present($a, $rights) + $this->shelf->marked($this->uid($r), $id)];
    }

    /** @return array<string, mixed> */
    private function conversation(Request $r, string $id, ?string $before = null): array
    {
        [$a, $c, $rights] = $this->openConversation($r, $id);
        $uid = $this->uid($r);
        $page = app(Conversations::class)->page($c, $before);
        $messages = ['messages' => $this->sessions->shownMessages($page['messages']), 'older' => $page['older']];
        if ($before !== null) {
            return $messages;
        }
        // The size and the summaries are for the people who write here. A reader of a public record reads the messages.
        $meter = $rights['talk'] || $rights['manage'] ? app(ConversationUpkeep::class)->meter($uid, $c) : null;

        return ['data' => $this->sessions->line($a, $c, $uid), 'assistant' => $this->sessions->present($a, $rights) + $this->shelf->marked($uid, (string) $a->id)] + $messages + ['meter' => $meter]
            // The model that answers a personal conversation now. A switch said in it comes before the saved choice.
            + ($a->owner_kind === AssistantBook::PERSON ? ['brain' => app(Conversations::class)->shown($c, $uid)->brain] : []);
    }

    /** @return array<string, mixed> */
    private function rules(Request $r, string $kind): array
    {
        $choices = AssistantRights::choices(in_array($kind, AssistantBook::OWNER_KINDS, true) ? $kind : AssistantBook::PERSON);

        return [
            'subject' => ['sometimes', 'nullable', 'string', 'max:200'],
            'directive' => ['sometimes', 'nullable', 'string', 'max:'.AssistantBook::DIRECTIVE_MAX],
            // Null takes the list away: every tool the speaking person may use. An empty list leaves no tool.
            'tool_groups' => ['sometimes', 'nullable', 'array', 'max:'.count(ToolCatalog::TOOLKITS)],
            'tool_groups.*' => ['string', Rule::in(array_keys(ToolCatalog::TOOLKITS))],
            'brain' => ['sometimes', 'nullable', 'string', 'max:80', function (string $field, mixed $value, \Closure $fail) use ($r, $kind): void {
                if ($kind === AssistantBook::PERSON && ! app(Conversations::class)->takesBrain($this->uid($r), (string) $value)) {
                    $fail(__('You have no such model connection. Choose one from the list.'));
                }
            }],
        ] + ($kind === AssistantBook::PERSON ? [] : ['may_read' => ['sometimes', Rule::in($choices['may_read'])], 'may_talk' => ['sometimes', Rule::in($choices['may_talk'])]]);
    }

    /** @return array<string, mixed> */
    private function peopleRules(): array
    {
        return ['charged' => ['nullable', 'uuid'], 'involved' => ['sometimes', 'array', 'max:'.SharedSessions::PEOPLE], 'involved.*' => ['uuid']];
    }

    private function needsStorage(): void
    {
        abort_unless($this->sessions->ready(), 503, __('This box needs a database update before that can be saved.'));
    }

    /** Run an act. A refusal answers with its plain sentence. */
    private function say(callable $act): mixed
    {
        try {
            return $act();
        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }
    }
}
