<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\FirstRun;
use App\Services\Satellite\NodeKind;
use App\Services\Setup\Steps\S1_2;
use App\Support\LightInstall;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lane S5, step "start" (Start point): start new, join a box of the household, or bring back a backup.
 *
 * "new" and "join" make this box a full box through the one owner of that choice, setup step S1.2
 * (S1_2::save with node_kind full). A joined box is linked to the household box by the find step
 * (StartJoin); making it a helper box of that household stays on the existing satellite step.
 * "restore" changes nothing here: the restore step brings the people back.
 * The kind is chosen once. A box that already has its kind keeps it.
 */
class StartStep implements FirstStartStep
{
    public const CHOICES = ['new', 'join', 'restore'];

    public function data(FirstStartContext $ctx): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return ['choices' => self::CHOICES, 'kind_chosen' => $settings !== null && ! empty(FirstRun::record($settings)['kind_at']),
            // A box with little memory shows both sizes, and why Full cannot be chosen on it.
            'light' => LightInstall::lightProfile(), 'full_gb' => LightInstall::wakeGb()];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['choice' => ['required', 'string', Rule::in(self::CHOICES)]];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $choice = in_array($values['choice'] ?? null, self::CHOICES, true) ? (string) $values['choice'] : 'new';
        if ($choice !== 'restore' && $ctx->setsBox() && FirstRun::available() && ! FirstRun::wizardRunning()) {
            $settings = FirstRun::peek();
            if ($settings !== null && FirstRun::open($settings) && empty(FirstRun::record($settings)['kind_at'])) {
                $request = $ctx->request ?? Request::create('/');
                app(S1_2::class)->save($request, ['node_kind' => NodeKind::FULL], []);
            }
        }

        return ['choice' => $choice];
    }
}
