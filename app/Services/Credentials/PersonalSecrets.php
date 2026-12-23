<?php

namespace App\Services\Credentials;

use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Keep one named secret in a person's own vault: store it, or replace the one of the same name. */
class PersonalSecrets
{
    /** @return string the credential id */
    public static function keep(string $uid, string $name, string $provider, string $value): string
    {
        // W-1107: a name that ends in " · connection" belongs to that connection. The name of the service before it is in the
        // language of the page that stored it, so a key pasted in another language replaces the same secret.
        $tail = str_contains($name, ' · ') ? substr($name, (int) strrpos($name, ' · ')) : null;
        if ($tail !== null) {
            $held = DB::table('user_secrets')->where(['user_id' => $uid, 'owner_type' => 'user', 'owner_id' => $uid, 'provider' => $provider])->limit(100)->pluck('name');
            $name = $held->first(fn ($n) => str_ends_with((string) $n, $tail)) ?? $name;
        }
        $existing = DB::table('user_secrets')->where(['user_id' => $uid, 'owner_type' => 'user', 'owner_id' => $uid, 'name' => $name])->first();
        $id = $existing->id ?? (string) Str::uuid();
        $sealed = CredentialVault::seal('user', $uid, (string) $id, $value) + ['provider' => $provider, 'hint' => SecretVault::hint($value), 'updated_at' => now()];
        if ($existing) {
            DB::table('user_secrets')->where('id', $id)->update($sealed);
        } else {
            abort_if(DB::table('user_secrets')->where('user_id', $uid)->count() >= 100, 422, __('Too many stored secrets.'));
            DB::table('user_secrets')->insert($sealed + ['id' => $id, 'user_id' => $uid, 'name' => $name, 'owner_type' => 'user', 'owner_id' => $uid, 'created_at' => now()]);
        }

        return (string) $id;
    }
}
