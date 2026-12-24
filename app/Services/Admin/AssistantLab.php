<?php

namespace App\Services\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0553 - the owner's private list of ideas and faults for the assistant.
 *
 * The owner writes a note, can attach one of their own assistant turns to it by id, sets its
 * status, and exports the list as a plain text file for a developer. This class stores and reads
 * the notes. It does not change code, prompts or settings, and nothing else reads the notes.
 */
class AssistantLab
{
    public const KINDS = ['idea', 'fault'];

    public const STATUSES = ['open', 'sent', 'done', 'dropped'];

    /** The most notes the page and the file hold. */
    private const LIST_ROWS = 200;

    public function ready(): bool
    {
        return Schema::hasTable('assistant_lab_notes');
    }

    /**
     * Saves a note. A turn id must be one of this person's own assistant messages.
     * Returns null when the turn id is not theirs, and nothing is saved.
     */
    public function add(string $userId, string $kind, string $body, ?string $turnId): ?string
    {
        $turnText = null;
        if ($turnId !== null) {
            $turn = Schema::hasTable('assistant_messages')
                ? DB::table('assistant_messages')->where('id', $turnId)->where('user_id', $userId)->first(['body'])
                : null;
            if (! $turn) {
                return null;
            }
            // The words are copied, so the note still reads well after the conversation is deleted.
            $turnText = mb_substr((string) $turn->body, 0, 2000);
        }
        $id = (string) Str::uuid();
        DB::table('assistant_lab_notes')->insert(['id' => $id, 'user_id' => $userId, 'kind' => $kind, 'body' => mb_substr($body, 0, 4000),
            'turn_id' => $turnId, 'turn_text' => $turnText, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** True when the note was this person's and now has the new status. */
    public function setStatus(string $userId, string $id, string $status): bool
    {
        return DB::table('assistant_lab_notes')->where('id', $id)->where('user_id', $userId)->update(['status' => $status, 'updated_at' => now()]) === 1;
    }

    /**
     * The person's notes, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('assistant_lab_notes')->where('user_id', $userId)->orderByDesc('created_at')->limit(self::LIST_ROWS)
            ->get(['id', 'kind', 'body', 'turn_id', 'turn_text', 'status', 'created_at'])
            ->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'body' => $n->body, 'turn_id' => $n->turn_id, 'turn_text' => $n->turn_text,
                'status' => $n->status, 'at' => (string) $n->created_at])->all();
    }

    /**
     * The newest assistant answers in the person's saved conversations, so a fault can point at one.
     *
     * @return list<array{id: string, text: string, at: string}>
     */
    public function recentTurns(string $userId): array
    {
        if (! Schema::hasTable('assistant_messages') || ! Schema::hasTable('assistant_conversations')) {
            return [];
        }
        $conversations = DB::table('assistant_conversations')->where('user_id', $userId)->whereNull('deleted_at')->orderByDesc('updated_at')->limit(5)->pluck('id')->all();
        if ($conversations === []) {
            return [];
        }

        return DB::table('assistant_messages')->whereIn('conversation_id', $conversations)->where('user_id', $userId)->where('role', 'assistant')
            ->orderByDesc('created_at')->limit(20)->get(['id', 'body', 'created_at'])
            ->map(fn ($m) => ['id' => (string) $m->id, 'text' => mb_substr((string) $m->body, 0, 160), 'at' => (string) $m->created_at])->all();
    }

    /** The notes as one plain text file. Dropped notes are left out. */
    public function export(string $userId): string
    {
        $out = [__('Assistant lab notes'), __('Written by the box owner for a developer. Exported :date UTC.', ['date' => now()->utc()->format('Y-m-d H:i')]), ''];
        $n = 0;
        foreach ($this->notes($userId) as $note) {
            if ($note['status'] === 'dropped') {
                continue;
            }
            $n++;
            $out[] = '--- '.$n.'. '.($note['kind'] === 'fault' ? __('Fault') : __('Idea')).' | '.__('status: :status', ['status' => $note['status']]).' | '.$note['at'].' ---';
            $out[] = (string) $note['body'];
            if ($note['turn_id']) {
                $out[] = __('Turn id: :turn_id', ['turn_id' => $note['turn_id']]);
                $out[] = __('The assistant said: :turn_text', ['turn_text' => (string) $note['turn_text']]);
            }
            $out[] = '';
        }
        if ($n === 0) {
            $out[] = __('There are no notes.');
        }

        return implode("\n", $out)."\n";
    }
}
