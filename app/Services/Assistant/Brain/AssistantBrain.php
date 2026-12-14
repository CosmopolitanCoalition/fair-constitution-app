<?php

namespace App\Services\Assistant\Brain;

/**
 * W-0564 - a brain answers one assistant turn with the tools it is given.
 *
 * AssistantService builds the turn: who asks, the standing instructions, the recent messages and
 * the tools the person allows. The brain decides what to say and which tools to ask for. It never
 * runs a tool itself. It calls $runTool, and AssistantService applies the access check and the
 * approval card there.
 */
interface AssistantBrain
{
    /**
     * @param  array{user_id: string, system: string, history: list<array{role: string, content: string}>, message: string, tools: list<array<string, mixed>>, run_id?: string, picture?: ?array{type: string, data: string}}  $turn  picture is one picture of the person's screen. A brain that takes no pictures leaves it out.
     * @param  callable(string, array<string, mixed>, bool=): array{text: string, denied?: ?string, approval?: ?array<string, mixed>}  $runTool  runs one tool by name, as the person. The third value is true when outside text (a tool result, text on the screen) was in the context when the brain asked for the call: a call that changes something then waits for a card (lane sec-injection, W-0657). $turn['outside'] says whether such text is there from the start
     * @return array{text: string, mode: string, tool: ?string, denied: ?string, approval?: ?array<string, mixed>, usage?: array{in: int, out: int}}
     */
    public function answer(array $turn, callable $runTool): array;
}
