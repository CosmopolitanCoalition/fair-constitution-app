<?php

namespace App\Services\Flows;

use Illuminate\Http\Request;

/**
 * Lane GF7: the host of a flow. Most flows need none: a signed-in person holds the run, the steps
 * are built-in kinds or own screens, and the finished flow opens the page its file names (`done`).
 *
 * A flow that needs more names a host in its file ("host": "<id>", a key of FlowHosts::MAP). The
 * host is the server side of that one flow, and the engine asks it at fixed points:
 *
 *   holder()      who holds the run of a request. Only a host may answer the box before any account
 *                 (FlowHolder::box); the engine then binds that run to one device (BoxClaim).
 *   variant()     the variant of the flow a new run follows (flow file: `variants`). A run keeps
 *                 its variant until it is finished and started again.
 *   opening()     runs before the engine makes a run that does not exist yet. The host may hand
 *                 an earlier run over to this holder (the box run to the first person).
 *   redirect()    a page address to open in place of the flow page (a finished run), or null.
 *   again()       whether ?again=1 starts this run again now.
 *   stepData()    the data of a server step (flow file: `server: true` on an own step).
 *   stepAnswer()  makes the answer of a server step real and answers what the run keeps.
 *   kept()        runs after an answer was kept.
 *   done()        the page the finished run opens, or null for the flow file's `done`.
 *   props()       more props for the flow page.
 *   path()        the page address of the flow when it is not /flows/<id>.
 *
 * This class is the host of every flow that names none.
 */
class FlowHost
{
    public function holder(Request $request, array $def): ?FlowHolder
    {
        $user = $request->user();

        return $user !== null && in_array('person', (array) ($def['holders'] ?? []), true) ? FlowHolder::person($user) : null;
    }

    public function variant(array $def, FlowHolder $holder): ?string
    {
        return null;
    }

    public function opening(array $def, FlowHolder $holder, string $mode, string $subject): void {}

    public function redirect(Request $request, array $def, FlowHolder $holder, object $row): ?string
    {
        return null;
    }

    public function again(array $def, FlowHolder $holder, object $row): bool
    {
        return $row->finished_at !== null;
    }

    /** True when the host makes the answers of this step real. */
    public function serves(array $def, string $step): bool
    {
        return false;
    }

    /** @return array<string, mixed>|null null: the step has no data of its own */
    public function stepData(array $def, object $row, FlowHolder $holder, string $step): ?array
    {
        return null;
    }

    /** @return array<string, mixed>|null the answer to keep, or null when the host does not serve the step */
    public function stepAnswer(array $def, object $row, FlowHolder $holder, string $step, array $answer): ?array
    {
        return null;
    }

    public function kept(array $def, object $row, FlowHolder $holder, string $step, array $answer): void {}

    public function done(array $def, object $row, FlowHolder $holder): ?string
    {
        return null;
    }

    /** @return array<string, mixed> */
    public function props(Request $request, array $def, FlowHolder $holder, object $row): array
    {
        return [];
    }

    public function path(array $def): ?string
    {
        return null;
    }
}
