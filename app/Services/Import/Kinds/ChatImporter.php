<?php

namespace App\Services\Import\Kinds;

use App\Http\Controllers\Personal\Api\ConversationsApiController;
use App\Models\User;
use App\Services\Assistant\TurnRedactor;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane import-tools (W-0665). Chat or assistant history from a JSON lines file (.jsonl, .ndjson).
 *
 * The simple form: one message on each line, as one JSON object.
 *
 *     {"conversation": "Trip planning", "role": "user", "text": "Where should we stay?", "at": "2025-03-01T10:00:00Z"}
 *     {"conversation": "Trip planning", "role": "assistant", "text": "Near the old town.", "at": "2025-03-01T10:00:05Z"}
 *
 *   conversation  the name of the conversation. Lines with the same name in one file go together.
 *                 With no name the lines go to "Imported conversation".
 *   role          "user" or "assistant" ("human", "me", "ai", "bot" are read too).
 *   text          the message, at most 20000 characters.
 *   at            when it was said (optional). Without it the time of the import is used, in the order of the file.
 *
 * Each conversation becomes a saved conversation of the person, named "Imported: <name>", made
 * the way the assistant makes one (ConversationsApiController::create). Each message is kept in
 * the shape the assistant keeps a turn, marked "imported" in its channel. The assistant never
 * acts on an imported message. Nothing in the file runs.
 */
class ChatImporter implements FileImporter
{
    private const TEXT_MAX = 20000;

    private const ROLES = ['user' => 'user', 'human' => 'user', 'me' => 'user', 'assistant' => 'assistant', 'ai' => 'assistant', 'bot' => 'assistant', 'model' => 'assistant'];

    public function kind(): string
    {
        return 'chat';
    }

    public function endings(): array
    {
        return ['jsonl', 'ndjson'];
    }

    public function maxBytes(): int
    {
        return 52428800;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        if (! Schema::hasTable('assistant_conversations') || ! Schema::hasTable('assistant_messages')) {
            return __('this box has no assistant conversations yet. Run: php artisan migrate');
        }
        // One schema read for the file, not one for each message.
        $hasChannel = Schema::hasColumn('assistant_messages', 'channel');
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text));
        $read = 0;
        $seen = [];
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $label = __(':file line :number', ['file' => $rel, 'number' => $i + 1]);
            try {
                $row = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $ctx->refuse(__(':label: the line is not JSON.', ['label' => $label]));

                continue;
            }
            $role = is_array($row) ? (self::ROLES[strtolower(trim((string) ($row['role'] ?? '')))] ?? null) : null;
            $body = is_array($row) && is_string($row['text'] ?? null) ? trim($row['text']) : '';
            if ($role === null || $body === '') {
                $ctx->refuse(__(':label: a line needs a role ("user" or "assistant") and a text.', ['label' => $label]));

                continue;
            }
            $read++;
            $title = mb_substr(trim(is_string($row['conversation'] ?? null) ? $row['conversation'] : ''), 0, 100) ?: __('Imported conversation');
            // A message with no time gets one second for each line, so the messages keep the order of the file.
            $at = self::when($row['at'] ?? null) ?? now()->subSeconds(count($lines) - $i)->utc()->format('Y-m-d H:i:s');
            $n = $seen[$line] = ($seen[$line] ?? 0) + 1;
            $ctx->item(LocalSource::key($rel, $n.':'.$line), $label, function () use ($user, $rel, $title, $role, $body, $at, $ctx, $hasChannel) {
                $conversation = $this->conversation($user, $rel, $title, $ctx);
                $id = (string) Str::uuid();
                $row = ['id' => $id, 'conversation_id' => $conversation, 'user_id' => $user->getKey(), 'role' => $role,
                    // A conversation keeps no password, key or token, also when it comes from a file.
                    'body' => mb_substr(TurnRedactor::text($body), 0, self::TEXT_MAX), 'mode' => null, 'tool' => null, 'created_at' => $at];
                if ($hasChannel) {
                    $row['channel'] = 'imported';
                }
                DB::table('assistant_messages')->insert($row);
                DB::table('assistant_conversations')->where('id', $conversation)->update(['updated_at' => now()]);

                return ['id' => $id];
            });
        }

        return $read === 0 && $ctx->refused === 0 ? __('the file holds no message.') : null;
    }

    /** The id of the conversation of this file and name. It is made the first time. */
    private function conversation(User $user, string $rel, string $title, ImportContext $ctx): string
    {
        $key = hash('sha256', $rel."\0".$title);
        $id = $ctx->memo['conv:'.$key] ?? $ctx->itemOf($key, 'chat_conv');
        if ($id !== null && DB::table('assistant_conversations')->where('id', $id)->where('user_id', $user->getKey())->whereNull('deleted_at')->exists()) {
            return $ctx->memo['conv:'.$key] = (string) $id;
        }
        $id = ConversationsApiController::create((string) $user->getKey(), mb_substr(__('Imported: :title', ['title' => $title]), 0, 120), 'chat');
        DB::table('import_items')->where('user_id', $user->getKey())->where('kind', 'chat_conv')->where('source_key', $key)->delete();
        $ctx->remember($key, $id, null, 'chat_conv');

        return $ctx->memo['conv:'.$key] = $id;
    }

    /** A time from the file as a UTC time, or null when there is none or it cannot be read. */
    private static function when(mixed $at): ?string
    {
        if (! is_string($at) || trim($at) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($at)->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
