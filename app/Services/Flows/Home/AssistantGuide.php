<?php

namespace App\Services\Flows\Home;

use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\AssistantTemplates;
use App\Services\Assistant\Sessions\SharedSessions;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * W-1113: the services of the make-assistant flow (resources/flows/make-assistant.json).
 *
 *   assistants.make  makes one assistant of the person through SharedSessions, the one write path of the
 *                    Assistants page. A start gives the subject, the directive and the tools.
 *   assistants.read  (read) the assistant made last by that name: what it is for and how to speak to it.
 */
final class AssistantGuide
{
    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'assistants.make' => $this->make($holder, $payload),
            'assistants.read' => $this->read($holder, $payload),
        };
    }

    private function make(FlowHolder $holder, array $p): array
    {
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '') {
            return ['status' => 'refused', 'reason' => __('Give the assistant a name.')];
        }
        $sessions = app(SharedSessions::class);
        if (! $sessions->ready()) {
            return ['status' => 'refused', 'reason' => __('This box needs its database update first.')];
        }
        $uid = (string) $holder->userId();
        $keep = ($p['keep'] ?? '') === AssistantBook::THROWAWAY ? AssistantBook::THROWAWAY : AssistantBook::KEPT;
        try {
            $sessions->create($uid, AssistantBook::PERSON, $uid, ['name' => mb_substr($name, 0, 120), 'keep' => $keep] + (app(AssistantTemplates::class)->values((string) ($p['start'] ?? '')) ?? []));
        } catch (\DomainException $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage()];
        }

        return ['status' => 'accepted', 'words' => __('The assistant :name is made.', ['name' => $name])];
    }

    private function read(FlowHolder $holder, array $p): array
    {
        $name = trim((string) ($p['answers']['name']['name'] ?? ''));
        $a = app(SharedSessions::class)->ready() ? DB::table('assistants')->where('owner_kind', AssistantBook::PERSON)->where('owner_id', (string) $holder->userId())
            ->where('name', $name)->whereNull('deleted_at')->orderByDesc('created_at')->first() : null;
        if ($a === null) {
            return ['status' => 'read', 'words' => __('That assistant was not found.')];
        }

        return ['status' => 'read', 'words' => trim($a->name.($a->subject ? ': '.$a->subject : '').'. ').' '.($a->keep === AssistantBook::THROWAWAY ? __('It is a throwaway assistant.') : __('It keeps its own memories.'))];
    }
}
