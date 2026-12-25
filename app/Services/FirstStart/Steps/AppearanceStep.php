<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Support\Appearance;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lane S1, steps "look" (light or dark, high contrast), "colours" (colour scheme) and "size" (text size).
 * The front end applies each choice at once through useAppearance. This class keeps it on the server:
 * the person's own choice when a person exists, and the box default before any person exists and for
 * the owner (App\Support\Appearance, the one owner of these values).
 */
class AppearanceStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        return [
            'options' => Appearance::FIELDS,
            'values' => $ctx->hasPerson() ? Appearance::effective($ctx->userId()) : array_merge(Appearance::DEFAULTS, Appearance::box()),
        ];
    }

    public function rules(FirstStartContext $ctx): array
    {
        $rules = [];
        foreach (Appearance::FIELDS as $field => $options) {
            $rules[$field] = ['sometimes', 'string', Rule::in($options)];
        }

        return $rules;
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $values = Appearance::clean($values);
        if ($values === []) {
            throw ValidationException::withMessages(['theme' => __('Send at least one of: :fields.', ['fields' => ReaderLanguage::list(array_keys(Appearance::FIELDS))])]);
        }
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            Appearance::savePersonal((string) $ctx->userId(), $values);
        }
        if ($ctx->setsBox()) {
            Appearance::saveBox($values); // false on a box with no settings row yet: the answer is still kept
        }

        return $values;
    }
}
