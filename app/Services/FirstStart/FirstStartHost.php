<?php

namespace App\Services\FirstStart;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowHost;
use App\Services\Flows\FlowRuns;
use App\Services\Node\FirstRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Lane GF7: the first start on the guided-flow engine. This class joins the flow
 * resources/flows/first-start.json to what only the first start knows (FirstStart).
 *
 *   holder    a signed-in person holds their own run. A guest holds the box run, only while the
 *             box has no account (FirstStart::boxOpen). The engine binds that run to one device.
 *   variant   box (before any account) | owner | person. The owner made in the middle of the box
 *             run keeps the box list: the run is handed over, not made again (FirstStart::adopt).
 *   steps     a `server` step makes its choice real through its class in FirstStart::HANDLERS:
 *             rules() checks the answer, apply() writes the real setting and says what to keep.
 *   kept      every kept answer closes the setup steps it covers (SetupClosure).
 *   done      the box run goes on to /setup; a new person meets the assistant when the box offers
 *             it; else the home that fits the answers (FirstStart::nextFor).
 */
final class FirstStartHost extends FlowHost
{
    public function __construct(private readonly FirstStart $first) {}

    public function holder(Request $request, array $def): ?FlowHolder
    {
        $user = $request->user();
        if ($user !== null) {
            return FlowHolder::person($user);
        }

        return FirstStart::boxOpen() ? FlowHolder::box() : null;
    }

    public function variant(array $def, FlowHolder $holder): ?string
    {
        return $holder->user === null ? FirstStart::MODE_BOX : FirstStart::variantOf($holder->user);
    }

    /** The first person of the box takes the run the box held, with its answers and its position. */
    public function opening(array $def, FlowHolder $holder, string $mode, string $subject): void
    {
        if ($mode === 'real' && $subject === '' && $holder->user !== null && FirstStart::isOwner($holder->user)) {
            $this->first->adopt($holder->user);
        }
    }

    public function redirect(Request $request, array $def, FlowHolder $holder, object $row): ?string
    {
        if ($row->finished_at === null) {
            return null;
        }

        return $holder->user === null ? '/setup' : FirstStart::homeFor(FlowRuns::decode($row->answers));
    }

    /** A signed-in person starts again from Settings (/first-start?again=1). The box run never starts again. */
    public function again(array $def, FlowHolder $holder, object $row): bool
    {
        return $holder->isPerson();
    }

    public function serves(array $def, string $step): bool
    {
        return isset(FirstStart::HANDLERS[$step]);
    }

    public function stepData(array $def, object $row, FlowHolder $holder, string $step): ?array
    {
        $handler = FirstStart::handler($step);

        return $handler?->data($this->context($holder));
    }

    public function stepAnswer(array $def, object $row, FlowHolder $holder, string $step, array $answer): ?array
    {
        $handler = FirstStart::handler($step);
        if ($handler === null) {
            return null;
        }
        $ctx = $this->context($holder);
        // A refused value answers 422 with the field, as every form of the app does.
        $values = Validator::make($answer, $handler->rules($ctx))->validate();

        return $handler->apply($ctx, $values);
    }

    /** One setup story: the answer closes the setup steps it covers (SetupClosure::CLOSES). */
    public function kept(array $def, object $row, FlowHolder $holder, string $step, array $answer): void
    {
        app(SetupClosure::class)->close($this->context($holder), $step, $answer);
    }

    public function done(array $def, object $row, FlowHolder $holder): ?string
    {
        // The box run ended with no person to hand it to: the device claim ends with it, so another
        // device in the home is the first visitor again (BoxClaim).
        if ($holder->user === null && $row->finished_at !== null) {
            \App\Services\Flows\BoxClaim::clear((string) $row->id);
        }

        return FirstStart::nextFor($holder->user, FlowRuns::decode($row->answers));
    }

    public function props(Request $request, array $def, FlowHolder $holder, object $row): array
    {
        $settings = FirstRun::peek();

        // The language of the installer is not asked again: the opening screen shows it with "Change".
        $language = $holder->user === null ? FirstStart::installerLanguage() : null;

        return [
            'box_name' => $settings !== null && FirstRun::named($settings) ? (string) $settings->instance_name : null,
            'box_language' => $language === null ? null
                : ['code' => $language, 'name' => (string) (config('locales.locales.'.$language.'.endonym') ?: $language)],
        ];
    }

    public function path(array $def): ?string
    {
        return FirstStart::PATH;
    }

    private function context(FlowHolder $holder): FirstStartContext
    {
        $mode = $holder->user === null ? FirstStart::MODE_BOX : FirstStart::variantOf($holder->user);

        return new FirstStartContext($mode, $holder->user, app()->bound('request') ? request() : null);
    }
}
