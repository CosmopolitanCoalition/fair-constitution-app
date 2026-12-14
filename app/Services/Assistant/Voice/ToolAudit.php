<?php

namespace App\Services\Assistant\Voice;

use App\Services\AuditService;

/**
 * Lane voice-join - the one assistant audit entry of a tool run.
 *
 * The typed and model path (AssistantService) and the spoken commands that run a catalog tool
 * through the permission check (for example the network tools) write the same entry: module
 * "assistant", event "tool.run", the tool id, and the person. Nothing the person said is written.
 */
class ToolAudit
{
    public static function ran(string $userId, string $toolId): void
    {
        try {
            app(AuditService::class)->append('assistant', 'tool.run', ['tool' => $toolId], 'users', $userId);
        } catch (\Throwable) {
            // The tool ran. A missing audit sink does not undo it.
        }
    }
}
