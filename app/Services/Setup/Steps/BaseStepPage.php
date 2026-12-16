<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Support\SetupSteps;
use Illuminate\Http\Request;

/**
 * Setup flow wave V1: the defaults of a step handler.
 *
 * id() comes from the class name (S1_2 -> S1.2). component() and part() come from the page of the
 * step row. authorize() admits a signed-in person. rules() and sample() are empty. probe() is null.
 * A handler writes props() and save().
 */
abstract class BaseStepPage implements StepPage
{
    public function id(): string
    {
        $slug = class_basename(static::class);
        $at = strpos($slug, '_');

        return $at === false ? $slug : substr_replace($slug, '.', $at, 1);
    }

    public function component(): string
    {
        return (string) (SetupSteps::find($this->id())['page']['component'] ?? '');
    }

    public function part(): string
    {
        return (string) (SetupSteps::find($this->id())['page']['part'] ?? '');
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $request->user() !== null;
    }

    public function sample(array $ctx): array
    {
        return [];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [];
    }

    public function probe(?User $user): ?string
    {
        return null;
    }

    abstract public function props(Request $request, array $ctx): array;

    abstract public function save(Request $request, array $data, array $ctx): array;
}
