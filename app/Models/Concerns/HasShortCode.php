<?php

namespace App\Models\Concerns;

use App\Support\ShortLinks;

/**
 * Lane qr-short-links (W-0698): a model of a shareable page gets its short code when it is made.
 * The kind comes from the model's table (ShortLinks::KINDS). A table without the column, for
 * example in a test fixture, is left as it is.
 */
trait HasShortCode
{
    public static function bootHasShortCode(): void
    {
        static::creating(function ($model) {
            $kind = ShortLinks::kindOfTable($model->getTable());
            if ($kind === null || ! empty($model->getAttribute(ShortLinks::COLUMN)) || ! ShortLinks::ready($kind)) {
                return;
            }
            $model->setAttribute(ShortLinks::COLUMN, ShortLinks::fresh($kind));
        });
    }

    /** The address of this row's page: the short form when it has a code. */
    public function shortPath(): string
    {
        $kind = ShortLinks::kindOfTable($this->getTable());

        return $kind !== null
            ? ShortLinks::path($kind, (string) $this->getKey(), $this->getAttribute(ShortLinks::COLUMN))
            : '/'.$this->getTable().'/'.$this->getKey();
    }
}
