<?php

namespace App\Services\Assistant\Brain;

use Illuminate\Support\Facades\Http;

/**
 * The model brain: a model endpoint in the OpenAI chat-completions format answers the turn.
 * The model asks for tools, the tools run through $runTool, and the model reads the results,
 * for a fixed number of rounds.
 */
class ModelBrain implements AssistantBrain
{
    /** @param  array{endpoint: string, model: string, key: string}  $llm */
    public function __construct(private readonly array $llm) {}

    public function answer(array $turn, callable $runTool): array
    {
        $messages = [['role' => 'system', 'content' => (string) $turn['system']]];
        foreach ($turn['history'] as $h) {
            $messages[] = $h;
        }
        $messages[] = ['role' => 'user', 'content' => (string) $turn['message']];

        $tools = $turn['tools'];
        $usage = ['in' => 0, 'out' => 0];
        $lastTool = null;
        $denied = null;
        $approval = null;
        for ($round = 0; $round <= (int) config('assistant.max_tool_rounds', 4); $round++) {
            try {
                $res = Http::timeout((int) config('assistant.timeout', 60))
                    ->withToken($this->llm['key'])
                    ->post(rtrim($this->llm['endpoint'], '/').'/chat/completions', array_filter([
                        'model' => $this->llm['model'],
                        'messages' => $messages,
                        'tools' => $tools ?: null,
                    ]));
            } catch (\Throwable $e) {
                return ['text' => 'The assistant model did not answer. Try again in a moment.', 'mode' => 'error', 'tool' => null, 'denied' => null];
            }
            if (! $res->successful()) {
                return ['text' => 'The assistant model returned an error.', 'mode' => 'error', 'tool' => null, 'denied' => null];
            }
            $msg = $res->json('choices.0.message') ?? [];
            $calls = $msg['tool_calls'] ?? [];
            // The model's own count when it gives one. Otherwise an estimate: four characters a token.
            $usage['in'] += (int) ($res->json('usage.prompt_tokens') ?? intdiv(strlen((string) json_encode($messages)), 4));
            $usage['out'] += (int) ($res->json('usage.completion_tokens') ?? intdiv(strlen((string) json_encode($msg)), 4));
            if (! $calls) {
                return ['text' => trim((string) ($msg['content'] ?? '')) ?: 'I have nothing to add.', 'mode' => 'model', 'tool' => $lastTool, 'denied' => $denied, 'approval' => $approval, 'usage' => $usage];
            }
            $messages[] = ['role' => 'assistant', 'content' => $msg['content'] ?? null, 'tool_calls' => $calls];
            foreach ($calls as $call) {
                $name = (string) ($call['function']['name'] ?? '');
                $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true) ?: [];
                $r = $runTool($name, $args);
                $lastTool = $name;
                $denied = $r['denied'] ?? $denied;
                $approval = $r['approval'] ?? $approval;
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? $name, 'content' => $r['text']];
            }
        }

        return ['text' => 'I could not finish that. Please ask in a simpler way.', 'mode' => 'model', 'tool' => $lastTool, 'denied' => $denied, 'approval' => $approval, 'usage' => $usage];
    }
}
