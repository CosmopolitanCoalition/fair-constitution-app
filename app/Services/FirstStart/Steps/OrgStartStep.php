<?php

namespace App\Services\FirstStart\Steps;

use App\Http\Controllers\Organizations\OrganizationController;
use App\Models\Organization;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * Lane S5, step "orgstart" (Start an organization). Optional. Shows for organization or business.
 *
 * The person types the name and picks the shape of the design page. The organization is registered
 * through the one path the setup card uses, OrganizationController::startFromCard (F-IND-012 in the
 * person's home place). With no home place yet the plan is kept and starts later from the Finish
 * card; the answer says so.
 *
 * The shapes and the registration they make:
 *   trad   owners, with workers on the board   business, stock (co-determination seats come with size)
 *   coop   worker co-operative                 business, worker_owned
 *   esop   employee owned                      business, employee_owned; a share company, the
 *                                              founder holds the founding stake and gives the
 *                                              staff shares on the share page after it starts
 *   civic  civic or nonprofit                  nonprofit, nonprofit
 */
class OrgStartStep implements FirstStartStep
{
    public const SHAPES = [
        'trad' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_STOCK],
        'coop' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_WORKER_OWNED],
        'esop' => [Organization::TYPE_BUSINESS, Organization::STRUCTURE_EMPLOYEE_OWNED],
        'civic' => [Organization::TYPE_NONPROFIT, Organization::STRUCTURE_NONPROFIT],
    ];

    public function data(FirstStartContext $ctx): array
    {
        $card = OrganizationController::startCard($ctx->user);

        return ['shapes' => array_keys(self::SHAPES), 'mine' => $card['mine'] ?? [], 'plans' => $card['plans'] ?? []];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'shape' => ['required', Rule::in(array_keys(self::SHAPES))],
        ];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        if (! $ctx->hasPerson()) {
            throw new HttpResponseException(response()->json(['message' => __('Sign in first.')], 403));
        }
        $name = trim((string) $values['name']);
        if ($name === '') {
            throw new HttpResponseException(response()->json(['message' => __('Type a name first.')], 422));
        }
        $shape = (string) $values['shape'];
        [$type, $structure] = self::SHAPES[$shape];
        try {
            $out = app(OrganizationController::class)->startFromCard($ctx->user, $name, $type, [], $structure);
        } catch (\Throwable $e) {
            throw new HttpResponseException(response()->json(['message' => $e->getMessage() ?: __('The organization was not registered.')], 422));
        }
        if (! empty($out['refused'])) {
            throw new HttpResponseException(response()->json(['message' => (string) $out['message']], 422));
        }

        return ['name' => $name, 'shape' => $shape, 'organization_id' => $out['organization_id'] ?? null,
            'parked' => (bool) ($out['parked'] ?? false), 'message' => $out['message'] ?? null];
    }
}
