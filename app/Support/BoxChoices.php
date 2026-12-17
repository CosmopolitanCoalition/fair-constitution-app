<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V2, lane connect (W-0781): the box choices of stages 5 to 7 on the one settings
 * row (instance_settings.registration_mode and instance_settings.box_choices).
 *
 * Every read guards the table and the column and never throws: an older box reads 'not chosen'.
 * A write on a box without the columns does nothing and answers false.
 */
class BoxChoices
{
    /** The stored registration mode, or null when the box has not chosen one. */
    public static function registrationMode(): ?string
    {
        $value = self::column('registration_mode');

        return is_string($value) && in_array($value, RegistrationGate::MODES, true) ? $value : null;
    }

    /** Stores the registration mode. Null clears it, so the settings file decides again. */
    public static function setRegistrationMode(?string $mode): bool
    {
        if ($mode !== null && ! in_array($mode, RegistrationGate::MODES, true)) {
            return false;
        }

        return self::write(['registration_mode' => $mode]);
    }

    /** @return array<string, mixed> the stored box choices, an empty array when none */
    public static function all(): array
    {
        $raw = self::column('box_choices');
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    /** Stores one box choice. Null removes it. */
    public static function put(string $key, mixed $value): bool
    {
        $all = self::all();
        if ($value === null) {
            unset($all[$key]);
        } else {
            $all[$key] = $value;
        }

        return self::write(['box_choices' => $all === [] ? null : json_encode($all)]);
    }

    /** True when a shared screen of this household takes screen guests. A household that did not choose takes them. */
    public static function screenGuests(string $householdId): bool
    {
        $map = (array) self::get('screen_guests', []);

        return ! array_key_exists($householdId, $map) || (bool) $map[$householdId];
    }

    public static function setScreenGuests(string $householdId, bool $allowed): bool
    {
        $map = (array) self::get('screen_guests', []);
        $map[$householdId] = $allowed;

        return self::put('screen_guests', $map);
    }

    private static function column(string $column): mixed
    {
        return rescue(function () use ($column) {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', $column)) {
                return null;
            }

            return self::row()?->{$column};
        }, null, false);
    }

    private static function row(): ?object
    {
        $query = DB::table('instance_settings');
        if (Schema::hasColumn('instance_settings', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        // The table holds one row.
        return $query->first();
    }

    /** Writes to the one settings row. A box with no row gets none made here: setup makes it. */
    private static function write(array $values): bool
    {
        return (bool) rescue(function () use ($values) {
            if (! Schema::hasTable('instance_settings')) {
                return false;
            }
            foreach (array_keys($values) as $column) {
                if (! Schema::hasColumn('instance_settings', $column)) {
                    return false;
                }
            }
            $row = self::row();
            if ($row === null) {
                return false;
            }
            if (Schema::hasColumn('instance_settings', 'updated_at')) {
                $values['updated_at'] = now();
            }
            DB::table('instance_settings')->where('id', $row->id)->update($values);

            return true;
        }, false, false);
    }
}
