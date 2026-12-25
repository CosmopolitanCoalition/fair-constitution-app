<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Conversations;
use App\Services\Assistant\Sessions\SharedSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1113 - the public record of the assistants of one community.
 *
 * GET /jurisdictions/{slug}/assistants  Public, and read only. The conversations of a community are
 * public record, so a reader needs no account. AssistantRights decides each row with no person given:
 * a sensitive matter shows that it exists and nothing else, also to a signed-in person who is part of
 * it. The page of the assistants serves that person. Every read is bounded: one place by its slug, a
 * list of at most SharedSessions::LIST rows and one page of messages.
 */
class AssistantRecordController extends Controller
{
    public function show(Request $r, string $slug, SharedSessions $sessions, Conversations $conversations): Response
    {
        $place = DB::table('jurisdictions')->where('slug', $slug)->whereNull('deleted_at')->first(['id', 'name', 'slug']);
        abort_if($place === null, 404);
        [$assistant, $conversation, $before] = array_map(fn ($k) => Str::isUuid($r->query($k)) ? (string) $r->query($k) : null, ['assistant', 'conversation', 'before']);

        $open = $assistant === null ? null : $sessions->open($assistant, null);
        // The address names a place. An assistant of another owner is not found under it.
        abort_if($assistant !== null && ($open === null || $open[0]->owner_kind !== 'community' || (string) $open[0]->owner_id !== (string) $place->id), 404);
        $c = $open === null || $conversation === null ? null : $sessions->conversation($conversation, null);
        abort_if($conversation !== null && ($c === null || (string) $c[0]->id !== $assistant), 404);
        $page = $c === null ? null : $conversations->page($c[1], $before);

        return Inertia::render('Jurisdictions/AssistantRecord', [
            'place' => ['id' => (string) $place->id, 'name' => (string) $place->name, 'slug' => (string) $place->slug],
            'assistants' => array_map(self::card(...), $sessions->list(null, 'community', (string) $place->id)),
            'open' => $open === null ? null : self::card($sessions->present(...$open)) + [
                'conversations' => array_map(fn ($l) => ['id' => $l['id'], 'readable' => $l['can_read'], 'title' => $l['title'] ?? null, 'updated_at' => $l['updated_at'] ?? null], $sessions->conversations($open[0], null)),
            ],
            'conversation' => $c === null ? null : ['id' => (string) $c[1]->id, 'title' => (string) $c[1]->title, 'older' => $page['older'], 'newest' => $before === null,
                'messages' => array_map(fn ($m) => ['id' => $m['id'], 'role' => $m['role'], 'text' => $m['text'], 'speaker' => $m['speaker'], 'at' => $m['created_at']], $sessions->shownMessages($page['messages']))],
        ]);
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    private static function card(array $a): array
    {
        return ['id' => $a['id'], 'name' => $a['name'], 'subject' => $a['subject'], 'directive' => $a['directive']];
    }
}
